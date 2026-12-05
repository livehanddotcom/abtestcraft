<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\elements\Entry;
use craft\web\View;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\ABTestCraft;

/**
 * SEO service - handles noindex/canonical for variant pages
 */
class SeoService extends Component
{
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

        // Inject noindex meta tag
        Craft::$app->getView()->registerMetaTag([
            'name' => 'robots',
            'content' => 'noindex,follow',
        ], 'abtestcraft-robots');

        // Inject canonical link, only to a live control page (a disabled or
        // scheduled control would make it point at a 404)
        if ($controlUrl && $controlEntry->getStatus() === Entry::STATUS_LIVE) {
            Craft::$app->getView()->registerLinkTag([
                'rel' => 'canonical',
                'href' => $controlUrl,
            ], 'abtestcraft-canonical');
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
     * Tests where an entry is one of the variants (the first is also in the tests table)
     */
    private static function isAVariantCondition(int $entryId): array
    {
        return ['or',
            ['variantEntryId' => $entryId],
            ['id' => (new \craft\db\Query())
                ->select(['testId'])
                ->from(VariantsService::TABLE)
                ->where(['entryId' => $entryId])],
        ];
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
