<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\log\RecentProblemsTarget;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestRecord;
use yii\log\Logger;
use livehand\abtestcraft\tests\Support\StoredResults;
use livehand\abtestcraft\tests\Support\TestVariants;

/**
 * "Get help": the diagnostics people paste into a support request, what they
 * leave out, and the plugin's own log of recent problems
 */
class DiagnosticsIntegrationTest extends Unit
{
    /** @var int[] */
    private array $testIds = [];

    private ?string $problemsBefore = null;

    private string $emailsBefore = '';

    protected function _before(): void
    {
        $this->problemsBefore = ABTestCraft::getInstance()->state->get(RecentProblemsTarget::STATE_KEY);
        $this->emailsBefore = ABTestCraft::getInstance()->getSettings()->notificationEmails;
    }

    protected function _after(): void
    {
        GoalRecord::deleteAll(['testId' => $this->testIds]);
        TestRecord::deleteAll(['id' => $this->testIds]);
        ABTestCraft::getInstance()->state->set(RecentProblemsTarget::STATE_KEY, $this->problemsBefore ?? '[]');
        ABTestCraft::getInstance()->getSettings()->notificationEmails = $this->emailsBefore;
    }

    public function testDiagnosticsDescribeTheSetupAndTheTest(): void
    {
        ABTestCraft::getInstance()->getSettings()->notificationEmails = 'owner@example.com, team@example.com';
        $test = $this->createTest('Pricing page for Acme Corp');

        $text = ABTestCraft::getInstance()->diagnostics->build($test);

        $this->assertStringContainsString('## Environment', $text);
        $this->assertStringContainsString('Craft CMS ' . Craft::$app->getVersion(), $text);
        $this->assertStringContainsString(
            '- Cache: ' . (new \ReflectionClass(Craft::$app->getCache()))->getShortName(),
            $text
        );
        $this->assertStringContainsString('PHP ' . PHP_VERSION, $text);
        $this->assertStringContainsString('## Settings', $text);
        $this->assertStringContainsString('- notificationEmails: 2 addresses', $text, 'Counted, never shown');
        $this->assertStringNotContainsString('owner@example.com', $text);
        $this->assertStringContainsString('## This test (#' . $test->id . ')', $text);
        $this->assertStringContainsString('Pricing page for Acme Corp', $text);
        $this->assertStringContainsString('Variant (variant): entry ID', $text);
        $this->assertStringContainsString('- phone', $text);
        $this->assertStringContainsString('## Results', $text);
        $this->assertStringContainsString('## History', $text);
        $this->assertStringContainsString('## Recent plugin warnings and errors', $text);
    }

    public function testDiagnosticsTellWhyAResultIsDoubted(): void
    {
        $test = $this->createTest('Missed');
        $dates = ['startedAt' => Db::prepareDateForDb(new DateTime('-30 days')), 'status' => Test::STATUS_RUNNING];
        TestRecord::updateAll($dates, ['id' => $test->id]);
        $test = ABTestCraft::getInstance()->tests->getTestById((int) $test->id);
        StoredResults::add($test, Test::VARIANT_CONTROL, [30000, 3000]);
        StoredResults::add($test, Test::VARIANT_VARIANT, [31000, 3800, 1000, 1000]);

        $text = ABTestCraft::getInstance()->diagnostics->build($test);

        $this->assertStringContainsString('first page was only known of later: Original 0 / Variant 1000. One lacks', $text);
        $counted = '- Compared by the visitors who were counted when they came: the result is NOT clear';
        $this->assertStringContainsString($counted, $text);
        $split = '- Compared by the conversions alone, with the split there was when each visitor came: the same result';
        $this->assertStringContainsString($split, $text);
    }

    public function testDiagnosticsCountAddressesFromAnEnvironmentVariable(): void
    {
        $_SERVER['ABTESTCRAFT_TEST_EMAILS'] = 'owner@example.com, team@example.com, ops@example.com';
        try {
            ABTestCraft::getInstance()->getSettings()->notificationEmails = '$ABTESTCRAFT_TEST_EMAILS';

            $text = ABTestCraft::getInstance()->diagnostics->build();

            $this->assertStringContainsString(
                '- notificationEmails: 3 addresses (from an environment variable)',
                $text
            );
            $this->assertStringNotContainsString('owner@example.com', $text);
        } finally {
            unset($_SERVER['ABTESTCRAFT_TEST_EMAILS']);
        }
    }

    public function testHidingNamesLeavesNothingThatIdentifiesTheSite(): void
    {
        $test = $this->createTest('Pricing page for Acme Corp');
        $this->log([[
            "Test 'Pricing page for Acme Corp' ({$test->handle}) failed at https://acme.example/pricing for jane@acme.example",
            Logger::LEVEL_WARNING,
            'livehand\\abtestcraft\\services\\Diagnostics',
        ]]);

        $text = ABTestCraft::getInstance()->diagnostics->build($test, true);

        $this->assertStringContainsString('Names, addresses and URLs hidden', $text);
        $this->assertStringNotContainsString('Acme', $text);
        $this->assertStringNotContainsString($test->handle, $text);
        $this->assertStringNotContainsString('https://', $text);
        $this->assertStringNotContainsString('jane@', $text);
        $this->assertStringContainsString("Test 'Test #{$test->id}' (test{$test->id}) failed at [url] for [email]", $text);
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            if (mb_strlen($site->getName()) > 2) {
                $this->assertStringNotContainsString($site->getName(), $text);
            }
        }
    }

    public function testVisitorsIpAddressesAreNeverIncluded(): void
    {
        $this->log([
            ['Rate limit exceeded: IP 203.0.113.7 for test homeHero', Logger::LEVEL_WARNING, 'abtestcraft'],
            ['Rate limit exceeded: IP 2001:db8:85a3::8a2e:370:7334 for test homeHero', Logger::LEVEL_WARNING, 'abtestcraft'],
            ['Scheduled start at 10:30 went fine', Logger::LEVEL_WARNING, 'abtestcraft'],
            // A database error's SQL: the address and visitor ID sit between underscores in the key
            ["Rate limit check failed: Key (cacheKey)=(abtestcraft_rate_198.51.100.4_1b4e28ba-2fa1-41d2-883f-0016d3cca427_homeHero) already exists. VALUES ('k', 1, '2026-12-07 23:59:09')", Logger::LEVEL_ERROR, 'abtestcraft'],
        ]);

        // Hidden or not
        foreach ([false, true] as $hide) {
            $text = ABTestCraft::getInstance()->diagnostics->build(null, $hide);
            $this->assertStringNotContainsString('203.0.113.7', $text);
            $this->assertStringNotContainsString('2001:db8', $text);
            $this->assertStringContainsString('Rate limit exceeded: IP [ip] for test', $text);
            $this->assertStringContainsString('at 10:30 went fine', $text, 'Times stay');
            $this->assertStringNotContainsString('198.51.100.4', $text, 'Between underscores too');
            $this->assertStringNotContainsString('1b4e28ba-2fa1', $text, 'Visitor IDs between underscores too');
            $this->assertStringContainsString('abtestcraft_rate_[ip]_[id]_', $text);
            $this->assertStringContainsString("'2026-12-07 23:59:09'", $text, 'Times with seconds stay');
        }
    }

    public function testSecretsInALogLineAreHidden(): void
    {
        // Environment variables named like secrets (the test app has no security key)
        $securityKey = StringHelper::randomString(32);
        $token = StringHelper::randomString(24);
        putenv("ABTC_TEST_SIGNING_KEY={$securityKey}");
        putenv("ABTC_TEST_API_TOKEN={$token}");
        $forget = fn() => (new \ReflectionProperty(\livehand\abtestcraft\services\DiagnosticsService::class, 'secrets'))->setValue(null, null);
        $forget();

        try {
            ABTestCraft::getInstance()->state->set(RecentProblemsTarget::STATE_KEY, '[]');
            $this->log([
                ["Mailer failed with key {$securityKey} and token {$token}", Logger::LEVEL_ERROR, 'abtestcraft'],
                ['Craft CMS said the craft was fine', Logger::LEVEL_WARNING, 'abtestcraft'],
            ]);

            // Hidden when the line is kept...
            $messages = implode("\n", array_column(RecentProblemsTarget::read(), 'message'));
            $this->assertStringNotContainsString($securityKey, $messages);
            $this->assertStringNotContainsString($token, $messages);
            $this->assertStringContainsString('Mailer failed with key [hidden] and token [hidden]', $messages);
            $this->assertStringContainsString('Craft CMS said the craft was fine', $messages, 'Short values like "craft" aren\'t hidden');

            // ...and again in diagnostics, for a line kept before this release
            ABTestCraft::getInstance()->state->set(RecentProblemsTarget::STATE_KEY, json_encode([[
                'time' => gmdate('Y-m-d H:i:s') . ' UTC', 'level' => 'error', 'category' => 'abtestcraft', 'message' => "Old line with {$token}",
            ]]));
            $text = ABTestCraft::getInstance()->diagnostics->build(null, false);
            $this->assertStringNotContainsString($token, $text);
            $this->assertStringContainsString('Old line with [hidden]', $text);
        } finally {
            putenv('ABTC_TEST_SIGNING_KEY');
            putenv('ABTC_TEST_API_TOKEN');
            $forget();
        }
    }

    public function testThePluginKeepsItsRecentProblems(): void
    {
        ABTestCraft::getInstance()->state->set(RecentProblemsTarget::STATE_KEY, '[]');

        $this->log([
            ['First problem', Logger::LEVEL_WARNING, 'livehand\\abtestcraft\\services\\Diagnostics'],
            ['Second problem', Logger::LEVEL_ERROR, 'abtestcraft'],
            ['Not a problem', Logger::LEVEL_INFO, 'abtestcraft'],
            ['Another plugin\'s problem', Logger::LEVEL_WARNING, 'craft\\services\\Elements'],
        ]);

        $messages = array_column(RecentProblemsTarget::read(), 'message');
        $this->assertContains('First problem', $messages);
        $this->assertContains('Second problem', $messages);
        $this->assertNotContains('Not a problem', $messages, 'Warnings and errors only');
        $this->assertNotContains('Another plugin\'s problem', $messages, 'Only the plugin\'s own');

        // Only the last ones are kept
        $many = [];
        for ($i = 0; $i < RecentProblemsTarget::LIMIT + 5; $i++) {
            $many[] = ["Problem {$i}", Logger::LEVEL_WARNING, 'abtestcraft'];
        }
        $this->log($many);
        $kept = RecentProblemsTarget::read();
        $this->assertCount(RecentProblemsTarget::LIMIT, $kept);
        $this->assertSame('Problem ' . (RecentProblemsTarget::LIMIT + 4), end($kept)['message']);

        // The same one on every request doesn't push the others out
        for ($i = 0; $i < 3; $i++) {
            $this->log([['Again and again', Logger::LEVEL_WARNING, 'abtestcraft']]);
        }
        $messages = array_column(RecentProblemsTarget::read(), 'message');
        $this->assertSame(RecentProblemsTarget::LIMIT, count(array_unique($messages)));
        $this->assertSame('Again and again', end($messages));
    }

    public function testThePluginHasItsOwnLog(): void
    {
        // The test app has no log dispatcher of its own: register on a fresh one
        $dispatcher = new \yii\log\Dispatcher(['logger' => new Logger()]);
        ABTestCraft::getInstance()->registerLogTargets($dispatcher);
        $targets = $dispatcher->targets;
        $this->assertArrayHasKey('abtestcraft', $targets);
        $this->assertInstanceOf(\craft\log\MonologTarget::class, $targets['abtestcraft']);
        // Its file is storage/logs/abtestcraft-*.log (the name; no getName() before Craft 5.x)
        $this->assertSame('abtestcraft', (fn() => $this->name)->call($targets['abtestcraft']));
        $this->assertArrayHasKey('abtestcraft-recent', $targets);
    }

    public function testDiagnosticsNeedAControlPanelUser(): void
    {
        // The console has no signed-in user: the Twig helper gives nothing away
        $this->assertSame('', (new \livehand\abtestcraft\variables\ABTestCraftVariable())->getDiagnostics(null));
    }

    /**
     * Messages through the plugin's problem log, as Craft's logger hands them over
     *
     * @param array<int, array{string, int, string}> $messages text, level, category
     */
    private function log(array $messages): void
    {
        $target = new RecentProblemsTarget();
        $target->collect(array_map(fn($m) => [$m[0], $m[1], $m[2], microtime(true), [], 0], $messages), true);
    }

    private function createTest(string $name): Test
    {
        [$controlId, $variantId] = array_map('intval', (new Query())
            ->select(['id'])->from('{{%entries}}')->orderBy(['id' => SORT_ASC])->limit(2)->column());

        $record = new TestRecord();
        $record->siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $record->name = $name;
        $record->handle = 'diagnostics' . StringHelper::randomString(8);
        $record->status = Test::STATUS_DRAFT;
        $record->controlEntryId = $controlId;
        $record->goalType = Goal::TYPE_PHONE;
        $record->save(false);
        TestVariants::add($record->id, $variantId);
        $this->testIds[] = (int) $record->id;
        (new GoalRecord(['testId' => $record->id, 'goalType' => Goal::TYPE_PHONE, 'isEnabled' => true, 'config' => [], 'sortOrder' => 0]))->save(false);

        return ABTestCraft::getInstance()->tests->getTestById((int) $record->id);
    }

    /**
     * "Sent with" names the transport the mailer really uses (a site can
     * replace the mailer in config/app.php), not just Settings → Email
     */
    public function testDiagnosticsNameTheMailersOwnTransport(): void
    {
        $mailerBefore = Craft::$app->getMailer();
        try {
            Craft::$app->set('mailer', new \craft\mail\Mailer(['transport' => ['dsn' => 'null://null']]));
            $text = ABTestCraft::getInstance()->diagnostics->build(null, false);
            $this->assertStringContainsString('- Sent with: Null', $text);
        } finally {
            Craft::$app->set('mailer', $mailerBefore);
        }
    }
}
