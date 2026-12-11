<?php

declare(strict_types=1);

namespace livehand\abtestcraft\widgets;

use Craft;
use craft\elements\User;
use craft\base\Widget;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Test;

/**
 * Dashboard widget: running and paused tests, with tests that have found a
 * winner (and are waiting for someone to act on it) first
 */
class TestsWidget extends Widget
{
    /** Most tests listed; the rest are summed up with a link to the Tests page */
    private const LIMIT = 8;

    public static function displayName(): string
    {
        return Craft::t('abtestcraft', 'A/B Tests');
    }

    public static function icon(): ?string
    {
        return dirname(__DIR__) . '/icon.svg';
    }

    public static function isSelectable(): bool
    {
        return parent::isSelectable() && ABTestCraft::canViewResults(Craft::$app->getUser()->getIdentity());
    }

    public function getBodyHtml(): ?string
    {
        if (!ABTestCraft::canViewResults(Craft::$app->getUser()->getIdentity())) {
            return null;
        }

        $plugin = ABTestCraft::getInstance();
        $tests = array_values(array_filter(
            $plugin->tests->getTestsByStatus('active'),
            fn(Test $test) => in_array($test->status, [Test::STATUS_RUNNING, Test::STATUS_PAUSED], true),
        ));
        $stats = $plugin->stats->getBatchTestStats($tests);

        $rows = array_map(fn(Test $test) => ['test' => $test, 'stats' => $stats[$test->id] ?? []], $tests);
        // Then by name, ignoring case ("apple" before "Zebra")
        usort($rows, fn(array $a, array $b) => (self::rank($a) <=> self::rank($b))
            ?: strnatcasecmp((string) $a['test']->name, (string) $b['test']->name));

        $user = Craft::$app->getUser()->getIdentity();

        return Craft::$app->getView()->renderTemplate('abtestcraft/_widgets/tests', [
            'rows' => array_slice($rows, 0, self::LIMIT),
            'more' => max(0, count($rows) - self::LIMIT),
            'showSite' => Craft::$app->getIsMultiSite(),
            'canManage' => ABTestCraft::canManageTests(Craft::$app->getUser()->getIdentity()),
            // Resuming needs the test's page (as the Resume button on the results page does)
            'resumable' => array_values(array_map(fn(Test $test) => (int) $test->id, array_filter(
                $tests,
                fn(Test $test) => $test->status === Test::STATUS_PAUSED
                    && ABTestCraft::pageAccessProblems($test, $user instanceof User ? $user : null) === [],
            ))),
        ]);
    }

    /**
     * Order: winner found, running, paused by the guardrail, paused
     *
     * @param array{test: Test, stats: array<string, mixed>} $row
     */
    private static function rank(array $row): int
    {
        $test = $row['test'];
        if ($test->isRunning()) {
            return !empty($row['stats']['isSignificant']) ? 0 : 1;
        }

        return $test->guardrailTriggeredAt ? 2 : 3;
    }
}
