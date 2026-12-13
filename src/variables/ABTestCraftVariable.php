<?php

declare(strict_types=1);

namespace livehand\abtestcraft\variables;

use Craft;
use craft\elements\Entry;
use craft\i18n\Locale;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use livehand\abtestcraft\helpers\Percent;
use livehand\abtestcraft\helpers\SiteTime;
use livehand\abtestcraft\helpers\Statistics;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Settings;

/**
 * ABTestCraft Twig variable class
 *
 * Provides access to plugin services in Twig templates via craft.abtestcraft
 */
class ABTestCraftVariable
{
    // =========================================================================
    // CASCADE / NESTED ENTRY HELPERS
    // =========================================================================

    /**
     * Get the effective parent for an entry, accounting for split test cascade
     *
     * If the current page is a cascaded child of a tested parent, and the visitor
     * is assigned to the variant, this returns the variant parent instead of
     * the original parent.
     *
     * Usage: {% set parent = craft.abtestcraft.getParent(entry) %}
     */
    public function getParent(Entry $entry): ?Entry
    {
        return $this->failOpen(
            'craft.abtestcraft.getParent()',
            fn() => $this->effectiveParent($entry),
            fn() => $entry->getParent(),
        );
    }

    private function effectiveParent(Entry $entry): ?Entry
    {
        $routing = ABTestCraft::getInstance()->routing;

        // The page itself, when it's a child page of the tested page and the visitor sees a variant. Not a
        // grandchild (whose parent is a child page) nor any other entry passed in (R13-A7).
        $info = $routing->getCascadeInfo();
        if (
            $routing->isCascaded() && $routing->isShowingVariant()
            && $info !== null && (int) $info['depth'] === 1 && (int) $info['descendantEntryId'] === (int) $entry->id
        ) {
            $variantParent = $routing->getVariantParent();
            if ($variantParent) {
                return $variantParent;
            }
        }

        // Return normal parent
        return $entry->getParent();
    }

    /**
     * Get children for an entry, accounting for split test variant borrowing
     *
     * If the entry is a variant in a running test, this returns the control
     * entry's children so navigation works properly.
     *
     * Usage: {% set children = craft.abtestcraft.getChildren(entry) %}
     */
    public function getChildren(Entry $entry): array
    {
        return $this->failOpen(
            'craft.abtestcraft.getChildren()',
            fn() => $this->effectiveChildren($entry),
            fn() => $entry->getChildren()->all(),
        );
    }

    private function effectiveChildren(Entry $entry): array
    {
        $cascade = ABTestCraft::getInstance()->cascade;

        // Check if this entry is a variant in a running test
        $test = $cascade->isVariantEntry($entry->id, $entry->siteId);

        if ($test) {
            // Return the control entry's children instead
            return $cascade->getControlChildren($entry);
        }

        // Return normal children
        return $entry->getChildren()->all();
    }

    /**
     * Check if the current page is a cascaded descendant of a tested entry
     *
     * Usage: {% if craft.abtestcraft.isCascaded() %}...{% endif %}
     */
    public function isCascaded(): bool
    {
        return ABTestCraft::getInstance()->routing->isCascaded();
    }

    /**
     * The page an entry stands for: for a visitor shown a variant at the page's address ("Use a different entry",
     * or a variant draft), the original page; otherwise the entry itself. Use it where a template looks things
     * up by, or records things against, the page (R14-A2, A3).
     *
     * Usage: {% set page = craft.abtestcraft.page(entry) %} {{ page.id }} {{ page.getPrev(query).url }}
     */
    public function page(Entry $entry): Entry
    {
        return ABTestCraft::getInstance()->routing->getPageOf($entry) ?? $entry;
    }

    /**
     * Check if an entry is a variant entry in a running test
     *
     * Usage: {% if craft.abtestcraft.isVariantEntry(entry) %}...{% endif %}
     */
    public function isVariantEntry(Entry $entry): bool
    {
        return $this->failOpen(
            'craft.abtestcraft.isVariantEntry()',
            fn() => ABTestCraft::getInstance()->cascade->isVariantEntry($entry->id, $entry->siteId) !== null,
            fn() => false,
        );
    }

    /**
     * The template helpers run while a site page renders, outside the plugin's own render handlers: a failure in the
     * plugin's database work (a table lost in a partial restore, a lock wait timeout) mustn't give visitors an error
     * page (R14-F2). The page gets Craft's own answer, is kept out of page caches, and the error is logged.
     *
     * @template T
     * @param callable(): T $work
     * @param callable(): T $fallback
     * @return T
     */
    private function failOpen(string $what, callable $work, callable $fallback): mixed
    {
        $failed = new \stdClass();
        $result = FailOpen::run($what, $work, $failed);
        if ($result !== $failed) {
            return $result;
        }
        try {
            ABTestCraft::getInstance()->pageCache->excludeCurrentRequest();
        } catch (\Throwable) {
        }

        return $fallback();
    }

    /**
     * Get the currently active variant assignment ('control' or 'variant')
     *
     * Usage: {% set variant = craft.abtestcraft.getActiveVariant() %}
     */
    public function getActiveVariant(): ?string
    {
        return ABTestCraft::getInstance()->routing->getTemplateVersion();
    }

    /**
     * The name of the version the visitor sees: "Original", "Variant", or
     * with several variants "Variant A", "Variant B"... (null when there's no
     * test on the page)
     */
    public function getActiveVariantLabel(): ?string
    {
        $routing = ABTestCraft::getInstance()->routing;
        $version = $routing->getTemplateVersion();

        return $version !== null ? $routing->getTemplateTest()?->getVersionLabel($version) : null;
    }

    /**
     * What the new-test form's "How long will this take?" estimate needs: the
     * settings, and the z-values for 1-3 variants at the confidence the
     * results use (corrected for the number of comparisons), so the form's
     * figures match the planned sample the results page will show
     *
     * @return array{mde: float, confidence: float, minimumDays: int, zBeta: float, zAlpha: array<int, float>}
     */
    public function getEstimatorSettings(): array
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        $zAlpha = [];
        foreach ([1, 2, 3] as $variants) {
            $confidence = 1 - (1 - $settings->significanceThreshold) / $variants;
            $zAlpha[$variants] = Statistics::normalQuantile(1 - (1 - $confidence) / 2);
        }

        return [
            'mde' => $settings->minimumDetectableEffect,
            'confidence' => $settings->significanceThreshold,
            'minimumDays' => $settings->minimumTestDays,
            'zBeta' => Statistics::normalQuantile(0.80),
            'zAlpha' => $zAlpha,
        ];
    }

    /** The smallest change tests are planned to find, in percent (10.0) */
    public function getMinimumDetectablePercent(): float
    {
        return round(ABTestCraft::getInstance()->getSettings()->minimumDetectableEffect * 100, 1);
    }

    /**
     * The site's time zone name, for dates that go with the day count and the
     * chart's days: those follow the site's clock, not the person's own zone
     */
    public function getSiteTimeZone(): string
    {
        return SiteTime::zone()->getName();
    }

    /**
     * Whether Craft Commerce is installed and enabled (the Purchases and
     * Added to cart goals, and the settings' Commerce section)
     */
    public function isCommerceInstalled(): bool
    {
        return ABTestCraft::getInstance()->commerce->isCommerceInstalled();
    }

    /**
     * Whether the settings have a kind of goal switched off for the whole site: no test counts it then, and neither the
     * test's form nor its results said why (R21-JR-F9)
     */
    public function isGoalSwitchedOff(string $goalType): bool
    {
        $settings = ABTestCraft::getInstance()->getSettings();

        return match ($goalType) {
            Goal::TYPE_PHONE => !$settings->trackPhoneClicks,
            Goal::TYPE_EMAIL => !$settings->trackEmailClicks,
            Goal::TYPE_FORM => !$settings->trackFormSubmissions,
            Goal::TYPE_DOWNLOAD => !$settings->trackFileDownloads,
            default => false,
        };
    }

    /**
     * The thank-you page a test's form goal waits for and the page its visitors arrive on instead, or null
     *
     * @return array{address: string, count: int, page: string}|null
     */
    public function getMissedThankYouPage(\livehand\abtestcraft\models\Test $test): ?array
    {
        return ABTestCraft::getInstance()->pageVisits->getMissedThankYouPages([$test])[$test->id] ?? null;
    }

    /**
     * "Craft Commerce is switched off" or "Craft Commerce isn't installed"
     */
    public function commerceMissingReason(): string
    {
        return ABTestCraft::getInstance()->commerce->missingReason();
    }

    /**
     * For the form's estimate: what the site's store's buyers spent over the
     * last 90 days (see CommerceService::getBuyerSpend)
     *
     * @return array{currency: string, orders: int, buyers: int, mean: ?float, sd: ?float}|null
     */
    public function getBuyerSpend(int $siteId): ?array
    {
        return ABTestCraft::getInstance()->commerce->getBuyerSpend($siteId);
    }

    /**
     * For the results' "no orders reach the test" alert: completed orders in
     * the site's store since a date
     */
    public function countStoreOrdersSince(int $siteId, ?\DateTime $since): int
    {
        return $since !== null ? ABTestCraft::getInstance()->commerce->countStoreOrdersSince($siteId, $since) : 0;
    }

    /**
     * For the settings page: Commerce's stores with their sites, currency and
     * order statuses
     *
     * @return array<int, array{name: string, currency: string, sites: string[],
     *     statuses: array<int, array{uid: string, name: string, color: string}>}>
     */
    public function getCommerceStores(): array
    {
        return ABTestCraft::getInstance()->commerce->getStoresForSettings();
    }

    /**
     * An amount in a currency, formatted the English way like the plugin's pages and emails (whose words
     * are English), not in the person's or site's locale: "$1,234.50" rather than "1 234,50 $US" beside
     * "35.84%".
     */
    public function money(float|int|string $value, string $currency, bool $whole = false): string
    {
        $formatter = (new Locale(Craft::$app->sourceLanguage))->getFormatter();
        $options = $whole ? [\NumberFormatter::MAX_FRACTION_DIGITS => 0] : [];

        return $formatter->asCurrency((float) $value, $currency, $options);
    }

    /**
     * The two ends of a range on a change, as shown ("+3%", "+31%"); null when they'd be the same
     *
     * @param array{lower: float, upper: float}|null $range
     * @return array{0: string, 1: string}|null
     */
    public function percentRange(?array $range): ?array
    {
        return Percent::range($range);
    }

    /**
     * Worked examples for the settings page: for each "smallest change worth
     * detecting", the visitors each version needs and the time it takes, with
     * one and three variants, for a page with this conversion rate and daily
     * traffic (at the current confidence and minimum days)
     *
     * @return array<int, array{
     *     mde: float,
     *     perVersion: array<int, int>,
     *     days: array<int, int>,
     *     time: array<int, string>,
     * }>
     */
    public function getSampleSizeExamples(float $conversionRate = 0.05, int $dailyVisitors = 1000): array
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        // After a refused save the page is shown again with what was typed: a confidence the settings refuse
        // (outside 80% to 99%) gives the examples at the default instead
        $threshold = $settings->significanceThreshold;
        if ($settings->hasErrors('significanceThreshold') || $threshold < 0.8 || $threshold > 0.99) {
            $threshold = (new Settings())->significanceThreshold;
        }
        $rows = [];
        foreach ([0.05, 0.10, 0.15, 0.20, 0.25, 0.30, 0.40, 0.50] as $mde) {
            $row = ['mde' => $mde, 'perVersion' => [], 'days' => [], 'time' => []];
            foreach ([1, 3] as $variants) {
                $confidence = 1 - (1 - $threshold) / $variants;
                $need = Statistics::sampleSizePerGroup($conversionRate, $mde, $confidence);
                $row['perVersion'][$variants] = $need;
                $days = max($settings->minimumTestDays, (int) ceil($need * ($variants + 1) / $dailyVisitors));
                $row['days'][$variants] = $days;
                $row['time'][$variants] = match (true) {
                    $days > 365 => 'over a year',
                    $days >= 14 => (int) ceil($days / 7) . ' weeks',
                    default => $days . ($days === 1 ? ' day' : ' days'),
                };
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * "Copy diagnostics" text for a support request (control panel only)
     */
    public function getDiagnostics(?\livehand\abtestcraft\models\Test $test = null, bool $hideNames = false): string
    {
        $user = \Craft::$app->getUser()->getIdentity();
        if (!ABTestCraft::canViewResults($user)) {
            return '';
        }

        return ABTestCraft::getInstance()->diagnostics->build($test, $hideNames);
    }

    /**
     * Whether the signed-in user gets ABTestCraft emails, for "Email me" (control
     * panel): 'settings' (their address is in the plugin's settings), 'list'
     * (on the email list), or null
     */
    public function emailMeStatus(): ?string
    {
        $user = \Craft::$app->getUser()->getIdentity();

        return $user instanceof \craft\elements\User
            ? ABTestCraft::getInstance()->recipients->emailStatus($user)
            : null;
    }

    /**
     * Check if there's an active test on the current page: a running one, or an ended one whose winner is shown
     *
     * Usage: {% if craft.abtestcraft.hasActiveTest() %}...{% endif %}
     */
    public function hasActiveTest(): bool
    {
        return ABTestCraft::getInstance()->routing->getTemplateTest() !== null;
    }

    /**
     * Check if visitor is seeing the variant
     *
     * Usage: {% if craft.abtestcraft.isShowingVariant() %}...{% endif %}
     */
    public function isShowingVariant(): bool
    {
        return Variant::isVariantKey(ABTestCraft::getInstance()->routing->getTemplateVersion());
    }

    /**
     * Check if visitor is seeing the control
     *
     * Usage: {% if craft.abtestcraft.isShowingControl() %}...{% endif %}
     */
    public function isShowingControl(): bool
    {
        return ABTestCraft::getInstance()->routing->getTemplateVersion() === Test::VARIANT_CONTROL;
    }

    /**
     * Whether a template asks which version of this test is shown (the control panel says what publishing leaves out)
     */
    public function isUsedInTemplates(Test $test): bool
    {
        return ABTestCraft::getInstance()->routing->isUsedInTemplates($test);
    }

    // =========================================================================
    // FORM PLUGIN DETECTION
    // =========================================================================

    /**
     * Get form plugin detection info for the goal configuration UI
     */
    public function getFormPlugins(): array
    {
        $detector = ABTestCraft::getInstance()->formPluginDetector;

        return [
            'installed' => $detector->getInstalledFormPlugins(),
            'allForms' => $detector->getAllAvailableForms(),
            'hasPlugin' => $detector->hasFormPlugin(),
        ];
    }

    /**
     * Get all available forms from installed form plugins
     */
    public function getAvailableForms(): array
    {
        return ABTestCraft::getInstance()->formPluginDetector->getAllAvailableForms();
    }

    /**
     * Check if any form plugin is installed
     */
    public function hasFormPlugin(): bool
    {
        return ABTestCraft::getInstance()->formPluginDetector->hasFormPlugin();
    }

    /**
     * Get installed form plugins
     */
    public function getInstalledFormPlugins(): array
    {
        return ABTestCraft::getInstance()->formPluginDetector->getInstalledFormPlugins();
    }

    /**
     * Build a form selector for a specific plugin and form handle
     */
    public function buildFormSelector(string $plugin, string $handle): string
    {
        return ABTestCraft::getInstance()->formPluginDetector->buildFormSelector($plugin, $handle);
    }

    /**
     * Get success selectors for a plugin
     */
    public function getSuccessSelectors(string $plugin): array
    {
        return ABTestCraft::getInstance()->formPluginDetector->getSuccessSelectors($plugin);
    }
}
