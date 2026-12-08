<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\elements\Entry;
use craft\helpers\Html;
use craft\web\Response;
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

        $controlUrl = $controlEntry->getUrl();

        // noindex/canonical only apply while the test runs, so don't let a
        // page cache keep this response around after the test stops
        ABTestCraft::getInstance()->pageCache->excludeCurrentRequest();

        // Only to a live control page (a disabled or scheduled control would make it point at a 404)
        $canonicalUrl = $controlUrl && $controlEntry->getStatus() === Entry::STATUS_LIVE ? $controlUrl : null;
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

    /**
     * Find a test where the given entry is the variant
     * Uses direct query to avoid N+1 problem
     */
    private function findTestWhereEntryIsVariant(Entry $entry): ?Test
    {
        // Direct query instead of iterating all tests
        // While a test runs, and while its winning variant is shown on the
        // original URL, the variant's own URL is a duplicate of that page
        $record = TestRecord::find()
            ->where([
                'siteId' => $entry->siteId,
                'dateDeleted' => null,
            ])
            ->andWhere(self::isAVariantCondition((int) $entry->id))
            ->andWhere(['or',
                ['status' => Test::STATUS_RUNNING],
                ['status' => Test::STATUS_COMPLETED, 'serveWinner' => true, 'winnerVariant' => Variant::KEYS],
            ])
            ->one();

        if (!$record) {
            return null;
        }

        return ABTestCraft::getInstance()->tests->getTestById($record->id);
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
