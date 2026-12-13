<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\elements\Entry;
use craft\helpers\Html;
use craft\web\Response;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\ABTestCraft;
use yii\base\Event;

/**
 * SEO service - handles noindex/canonical for variant pages
 */
class SeoService extends Component
{
    /**
     * Set while the page being rendered is a test's variant entry at its own URL
     *
     * @var array{canonical: string|null}|null
     */
    private ?array $protection = null;

    /**
     * Inject SEO protection for variant entries
     * - Adds noindex to prevent variant from being indexed
     * - Adds canonical pointing to the control entry
     */
    public function injectSeoProtection(Entry $entry): void
    {
        // Check if this entry is a variant in any active test
        $test = $this->findTestWhereEntryIsVariant($entry);

        if (!$test) {
            return;
        }

        $controlEntry = $test->getControlEntry();

        if (!$controlEntry) {
            return;
        }

        // While an ended test's winner is shown, its own page is a copy of the original's. Not once the original
        // is switched off and this entry has taken its place: the live page stayed out of search engines until someone
        // thought of "Stop showing" (R23-H1)
        $isLive = $controlEntry->getStatus() === Entry::STATUS_LIVE;
        if ($test->isCompleted() && !$isLive) {
            return;
        }

        $controlUrl = $controlEntry->getUrl();

        // noindex/canonical only apply while the test runs, so don't let a
        // page cache keep this response around after the test stops
        ABTestCraft::getInstance()->pageCache->excludeCurrentRequest();

        // Only to a live control page (a disabled or scheduled control would make it point at a 404)
        $canonicalUrl = $controlUrl && $isLive ? $controlUrl : null;
        $this->protection = ['canonical' => $canonicalUrl];

        // In the headers too, once the response is final (SEO plugins set their own X-Robots-Tag and canonical
        // Link headers for every page)
        Event::on(Response::class, Response::EVENT_AFTER_PREPARE, function (Event $event) use ($canonicalUrl) {
            if ($event->sender instanceof Response) {
                self::applyToHeaders($event->sender, $canonicalUrl);
            }
        });
    }

    /**
     * The rendered page with noindex and the canonical link to the original, in place of any robots and canonical
     * tags it already has (SEO plugins such as SEOmatic, or the site's own template, write them for every page;
     * keeping both would say "noindex" and "all" at once, with two canonicals). Unchanged on other pages.
     */
    public function protectHtml(string $html): string
    {
        return $this->protection === null
            ? $html
            : self::replaceRobotsAndCanonical($html, $this->protection['canonical']);
    }

    /**
     * A page's HTML with its robots meta tags and canonical links (in the head) replaced by noindex and a canonical
     * link to the given URL (none when null). Unchanged without a closing head tag.
     */
    public static function replaceRobotsAndCanonical(string $html, ?string $canonicalUrl): string
    {
        $headEnd = stripos($html, '</head>');
        if ($headEnd === false) {
            return $html;
        }

        $head = (string) preg_replace(
            [
                '/<meta\b[^>]*\bname\s*=\s*(["\']?)robots\1(?=[\s\/>])[^>]*>\s*/i',
                '/<link\b[^>]*\brel\s*=\s*(["\']?)canonical\1(?=[\s\/>])[^>]*>\s*/i',
            ],
            '',
            substr($html, 0, $headEnd),
        );
        $tags = '<meta name="robots" content="noindex,follow">';
        if ($canonicalUrl !== null) {
            $tags .= '<link rel="canonical" href="' . Html::encode($canonicalUrl) . '">';
        }

        return $head . $tags . "\n" . substr($html, $headEnd);
    }

    /**
     * Make the response's X-Robots-Tag say noindex (unless it already keeps the page out), and its canonical Link
     * header point at the original page
     */
    public static function applyToHeaders(Response $response, ?string $canonicalUrl): void
    {
        $headers = $response->getHeaders();

        $robots = strtolower(implode(',', (array) $headers->get('X-Robots-Tag', [], false)));
        if (!str_contains($robots, 'noindex') && !str_contains($robots, 'none')) {
            $headers->set('X-Robots-Tag', 'noindex, follow');
        }

        $links = (array) $headers->get('Link', [], false);
        $kept = array_values(array_filter(
            $links,
            fn($link) => preg_match('/rel\s*=\s*["\']?canonical\b/i', (string) $link) !== 1,
        ));
        if ($canonicalUrl !== null) {
            $kept[] = '<' . $canonicalUrl . '>; rel="canonical"';
        }
        if ($kept !== $links) {
            $headers->remove('Link');
            foreach ($kept as $link) {
                $headers->add('Link', $link);
            }
        }
    }

    /** SEOmatic's sitemap helper and its event for each entry it's about to list */
    private const SEOMATIC_SITEMAP_CLASS = 'nystudio107\\seomatic\\helpers\\Sitemap';
    private const SEOMATIC_INCLUDE_ENTRY_EVENT = 'includeSitemapEntry';

    /**
     * Per site, the entries kept out of sitemaps (see keepsVariantsOutOfSitemaps())
     *
     * @var array<int, array<int, true>>
     */
    private array $unlistedEntryIds = [];

    /**
     * Keep tests' variant entries out of SEOmatic's sitemaps (a no-op without SEOmatic: the event never fires)
     */
    public function registerSitemapEvents(): void
    {
        Event::on(self::SEOMATIC_SITEMAP_CLASS, self::SEOMATIC_INCLUDE_ENTRY_EVENT, function (Event $event) {
            $element = $event->{'element'} ?? null;
            if (!empty($event->{'include'}) && $element instanceof Entry && $element->id && $element->siteId) {
                $unlisted = FailOpen::run(
                    'Checking whether an entry stays out of the sitemap',
                    fn() => $this->isUnlistedEntry((int) $element->id, (int) $element->siteId),
                    false
                );
                if ($unlisted) {
                    $event->{'include'} = false;
                }
            }
        });
    }

    /**
     * Whether a test keeps its variant entries out of sitemaps: an entry test that's running or paused, or that
     * shows its winning variant on the original page. The variant entry's own URL is then a copy of a page under
     * test (draft variants have no URL of their own).
     */
    public static function keepsVariantsOutOfSitemaps(Test $test): bool
    {
        return !$test->isDraftVariant()
            && !$test->isTrashed()
            && ($test->isRunning() || $test->status === Test::STATUS_PAUSED || $test->isServingWinner());
    }

    /**
     * Whether an entry is a variant entry of a test that keeps it out of sitemaps
     */
    public function isUnlistedEntry(int $entryId, int $siteId): bool
    {
        if (!isset($this->unlistedEntryIds[$siteId])) {
            $rows = (new \craft\db\Query())
                ->select(['v.entryId', 't.status', 't.controlEntryId'])
                ->from(['v' => VariantsService::TABLE])
                ->innerJoin(['t' => TestRecord::tableName()], '[[t.id]] = [[v.testId]]')
                ->where(['t.siteId' => $siteId, 't.dateDeleted' => null, 't.variantType' => Test::VARIANT_TYPE_ENTRY])
                ->andWhere(['not', ['v.entryId' => null]])
                ->andWhere(['or',
                    ['t.status' => [Test::STATUS_RUNNING, Test::STATUS_PAUSED]],
                    // (only the winner shown, not the variants that lost)
                    ['and',
                        ['t.status' => Test::STATUS_COMPLETED, 't.serveWinner' => true],
                        '[[t.winnerVariant]] = [[v.key]]',
                    ],
                ])
                ->all();
            // A shown winner's entry may have taken the place of an original that's no longer live (R23-H1)
            $served = array_filter($rows, fn(array $row) => $row['status'] === Test::STATUS_COMPLETED);
            $originals = array_unique(array_map('intval', array_column($served, 'controlEntryId')));
            $live = $originals === [] ? [] : Entry::find()->id($originals)->siteId($siteId)->ids();
            $ids = [];
            foreach ($rows as $row) {
                if (
                    $row['status'] !== Test::STATUS_COMPLETED
                    || in_array((int) $row['controlEntryId'], array_map('intval', $live), true)
                ) {
                    $ids[] = (int) $row['entryId'];
                }
            }
            $this->unlistedEntryIds[$siteId] = array_fill_keys($ids, true);
        }

        return isset($this->unlistedEntryIds[$siteId][$entryId]);
    }

    /**
     * Have SEOmatic rebuild the sitemaps that list (or should list again) the tests' variant entries: called when
     * a test starts or stops keeping them out
     */
    public function clearSitemaps(Test ...$tests): void
    {
        $this->unlistedEntryIds = [];
        $seomatic = self::seomatic();
        if ($seomatic === null) {
            return;
        }

        $cleared = [];
        foreach ($tests as $test) {
            if ($test->isDraftVariant()) {
                continue;
            }
            foreach ($test->getVariants() as $variant) {
                $entry = $variant->entryId
                    ? Entry::find()->id($variant->entryId)->siteId($test->siteId)->status(null)->one()
                    : null;
                $handle = $entry?->getSection()?->handle;
                if ($handle === null || isset($cleared[$handle . ':' . $test->siteId])) {
                    continue;
                }
                $cleared[$handle . ':' . $test->siteId] = true;
                try {
                    $seomatic->sitemaps->invalidateSitemapCache($handle, (int) $test->siteId, 'section');
                } catch (\Throwable $e) {
                    Craft::warning('Could not clear the SEOmatic sitemap: ' . $e->getMessage(), __METHOD__);
                }
            }
        }
    }

    /**
     * SEOmatic, when it's installed and enabled
     */
    private static function seomatic(): ?object
    {
        $plugin = Craft::$app->getPlugins()->getPlugin('seomatic');

        return $plugin !== null && isset($plugin->sitemaps) ? $plugin : null;
    }

    /**
     * Find a test where the given entry is the variant
     * Uses direct query to avoid N+1 problem
     */
    private function findTestWhereEntryIsVariant(Entry $entry): ?Test
    {
        // Direct query instead of iterating all tests
        // While a test runs, and while its winning variant is shown on the
        // original URL, the variant's own URL is a duplicate of that page
        $ids = TestRecord::find()
            ->select(['id'])
            ->where([
                'siteId' => $entry->siteId,
                'dateDeleted' => null,
            ])
            ->andWhere(self::isAVariantCondition((int) $entry->id))
            ->andWhere(['or',
                ['status' => Test::STATUS_RUNNING],
                ['status' => Test::STATUS_COMPLETED, 'serveWinner' => true, 'winnerVariant' => Variant::KEYS],
            ])
            // A running test's first
            ->orderBy(['status' => SORT_DESC, 'id' => SORT_DESC])
            ->column();

        foreach ($ids as $id) {
            $test = ABTestCraft::getInstance()->tests->getTestById((int) $id);
            // Only the winner is shown at the original's address: the variants that lost are pages like any other (H6)
            $isShown = $test?->isCompleted() === false
                || (int) $test?->getVariant((string) $test->winnerVariant)?->entryId === (int) $entry->id;
            if ($test && $isShown) {
                return $test;
            }
        }

        return null;
    }

    /**
     * Check if an entry is a variant in any active test
     */
    public function isVariantEntry(Entry $entry): bool
    {
        // Direct query for existence check
        return TestRecord::find()
            ->where([
                'siteId' => $entry->siteId,
                'status' => Test::STATUS_RUNNING,
                'dateDeleted' => null,
            ])
            ->andWhere(self::isAVariantCondition((int) $entry->id))
            ->exists();
    }

    /**
     * Tests where an entry is one of the variants
     */
    private static function isAVariantCondition(int $entryId): array
    {
        return ['id' => (new \craft\db\Query())
            ->select(['testId'])
            ->from(VariantsService::TABLE)
            ->where(['entryId' => $entryId])];
    }

    /**
     * Check if an entry is a control in any active test
     */
    public function isControlEntry(Entry $entry): bool
    {
        // Direct query for existence check
        return TestRecord::find()
            ->where([
                'controlEntryId' => $entry->id,
                'siteId' => $entry->siteId,
                'status' => Test::STATUS_RUNNING,
                'dateDeleted' => null,
            ])
            ->exists();
    }
}
