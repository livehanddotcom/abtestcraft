<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\ShareLink;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\services\PageCacheService;
use livehand\abtestcraft\services\ShareLinksService;
use livehand\abtestcraft\tests\Support\TestVariants;

/**
 * Preview and results links for people without control panel access
 */
class ShareLinksIntegrationTest extends Unit
{
    private const TABLE = '{{%abtestcraft_share_links}}';

    /** @var int[] */
    private array $testIds = [];

    protected function _after(): void
    {
        foreach ($this->testIds as $id) {
            TestRecord::deleteAll(['id' => $id]);
        }
    }

    public function testCreatingLinks(): void
    {
        $shareLinks = ABTestCraft::getInstance()->shareLinks;
        $test = $this->createTest();

        $preview = $shareLinks->create($test, ShareLink::TYPE_PREVIEW, 7, '  Acme marketing  ');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $preview->token, 'Long, URL-safe token');
        $this->assertSame('Acme marketing', $preview->label);
        $this->assertNotNull($preview->expiresAt);
        $this->assertEqualsWithDelta((new DateTime('+7 days'))->getTimestamp(), $preview->expiresAt->getTimestamp(), 60);
        $this->assertNull($preview->lastUsedAt);

        $report = $shareLinks->create($test, ShareLink::TYPE_REPORT, null, '');
        $this->assertNull($report->expiresAt, 'Never expires');
        $this->assertNull($report->label);
        $this->assertNotSame($preview->token, $report->token);

        $links = $shareLinks->getLinksForTest((int) $test->id);
        $this->assertSame([$report->id, $preview->id], array_map(fn(ShareLink $link) => $link->id, $links), 'Newest first');
    }

    public function testOnlyOfferedTypesAndExpiriesAreAccepted(): void
    {
        $shareLinks = ABTestCraft::getInstance()->shareLinks;
        $test = $this->createTest();

        foreach ([['admin', 7], [ShareLink::TYPE_PREVIEW, 5], [ShareLink::TYPE_REPORT, 0]] as [$type, $days]) {
            try {
                $shareLinks->create($test, $type, $days);
                $this->fail("Accepted {$type} for {$days} days");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], $shareLinks->getLinksForTest((int) $test->id));
    }

    public function testFindingValidLinks(): void
    {
        $shareLinks = ABTestCraft::getInstance()->shareLinks;
        $test = $this->createTest();
        $preview = $shareLinks->create($test, ShareLink::TYPE_PREVIEW, 30);

        $found = $shareLinks->findValid($preview->token, ShareLink::TYPE_PREVIEW);
        $this->assertNotNull($found);
        $this->assertSame($preview->id, $found[0]->id);
        $this->assertSame($test->id, $found[1]->id);

        $this->assertNull($shareLinks->findValid($preview->token, ShareLink::TYPE_REPORT), 'Only for its own type');
        foreach ([substr($preview->token, 0, -1) . '_', strtolower($preview->token), '', 'short', str_repeat('a', 65), "{$preview->token}'", ['x'], null] as $bad) {
            $this->assertNull($shareLinks->findValid($bad, ShareLink::TYPE_PREVIEW), 'Rejects ' . json_encode($bad));
        }

        // Expired
        Db::update(self::TABLE, ['expiresAt' => Db::prepareDateForDb(new DateTime('-1 second'))], ['id' => $preview->id]);
        $this->assertNull($shareLinks->findValid($preview->token, ShareLink::TYPE_PREVIEW), 'Expired');
        Db::update(self::TABLE, ['expiresAt' => null], ['id' => $preview->id]);
        $this->assertNotNull($shareLinks->findValid($preview->token, ShareLink::TYPE_PREVIEW));

        // The test in the trash
        Db::update('{{%abtestcraft_tests}}', ['dateDeleted' => Db::prepareDateForDb(new DateTime())], ['id' => $test->id]);
        $this->assertNull($shareLinks->findValid($preview->token, ShareLink::TYPE_PREVIEW), 'Test in the trash');
        Db::update('{{%abtestcraft_tests}}', ['dateDeleted' => null], ['id' => $test->id]);

        // Revoked
        $this->assertTrue($shareLinks->revoke($preview));
        $this->assertNull($shareLinks->findValid($preview->token, ShareLink::TYPE_PREVIEW), 'Revoked');
        $this->assertNull($shareLinks->getLinkById((int) $preview->id));
    }

    public function testLastOpenedIsRecordedWithoutWritingOnEveryView(): void
    {
        $shareLinks = ABTestCraft::getInstance()->shareLinks;
        $link = $shareLinks->create($this->createTest(), ShareLink::TYPE_REPORT, 7);

        $shareLinks->markUsed($link);
        $first = $this->lastUsedAt($link);
        $this->assertNotNull($first);

        // Within a few minutes: not written again
        Db::update(self::TABLE, ['lastUsedAt' => Db::prepareDateForDb(new DateTime('-1 minute'))], ['id' => $link->id]);
        $link = $shareLinks->getLinkById((int) $link->id);
        $shareLinks->markUsed($link);
        $this->assertLessThan(time() - 30, strtotime($this->lastUsedAt($link) . ' UTC'), 'Not updated within 5 minutes');

        Db::update(self::TABLE, ['lastUsedAt' => Db::prepareDateForDb(new DateTime('-10 minutes'))], ['id' => $link->id]);
        $link = $shareLinks->getLinkById((int) $link->id);
        $shareLinks->markUsed($link);
        $this->assertGreaterThan(time() - 30, strtotime($this->lastUsedAt($link) . ' UTC'), 'Updated after 5 minutes');
    }

    public function testLinkUrls(): void
    {
        $shareLinks = ABTestCraft::getInstance()->shareLinks;
        $test = $this->createTest();

        $preview = $shareLinks->create($test, ShareLink::TYPE_PREVIEW, 7);
        $url = (string) $shareLinks->getUrl($preview, $test);
        $pageUrl = (string) $test->getControlEntry()?->getUrl();
        $this->assertStringStartsWith($pageUrl, $url, 'On the original page');
        $this->assertStringContainsString(ShareLinksService::PREVIEW_PARAM . '=' . $preview->token, $url);
        $this->assertStringContainsString(
            ShareLinksService::VERSION_PARAM . '=control',
            (string) $shareLinks->getUrl($preview, $test, Test::VARIANT_CONTROL),
        );

        $report = $shareLinks->create($test, ShareLink::TYPE_REPORT, 7);
        $url = (string) $shareLinks->getUrl($report, $test);
        $this->assertStringContainsString('/abtestcraft/report', $url);
        $this->assertStringContainsString('link=' . $report->token, $url);
        $this->assertStringNotContainsString('token=', $url, "Not Craft's own token parameter");
        $this->assertStringNotContainsString('/' . Craft::$app->getConfig()->getGeneral()->cpTrigger . '/', $url, 'On the site, not the control panel');
    }

    public function testLinksAreDeletedWithTheirTest(): void
    {
        $test = $this->createTest();
        ABTestCraft::getInstance()->shareLinks->create($test, ShareLink::TYPE_PREVIEW, 7);
        ABTestCraft::getInstance()->shareLinks->create($test, ShareLink::TYPE_REPORT, null);

        TestRecord::deleteAll(['id' => $test->id]);
        $this->assertSame(0, (int) (new Query())->from(self::TABLE)->where(['testId' => $test->id])->count());
    }

    public function testPreviewLinkRequestsAreRecognised(): void
    {
        $request = Craft::$app->getRequest();
        if (!$request instanceof \craft\web\Request) {
            $this->assertFalse(PageCacheService::isPreviewLinkRequest(), 'Never for console requests');

            return;
        }

        $query = $request->getQueryParams();
        try {
            $request->setQueryParams([ShareLinksService::PREVIEW_PARAM => 'anything']);
            $this->assertTrue(PageCacheService::isPreviewLinkRequest(), 'Blitz is told not to serve a cached page');
            $request->setQueryParams(['page' => '2']);
            $this->assertFalse(PageCacheService::isPreviewLinkRequest());
        } finally {
            $request->setQueryParams($query);
        }
    }

    public function testSharingPermissionIsRegistered(): void
    {
        $flat = json_encode(Craft::$app->getUserPermissions()->getAllPermissions());
        $this->assertStringContainsString('abtestcraft:shareTests', (string) $flat);
        $this->assertStringContainsString('Share tests with clients', (string) $flat);
    }

    // ========================================
    // Helpers
    // ========================================

    private function createTest(): Test
    {
        $entries = Entry::find()->status(null)->uri(':notempty:')->limit(2)->all();
        if (count($entries) < 2) {
            $this->markTestSkipped('Needs two entries with URLs');
        }

        $record = new TestRecord();
        $record->siteId = (int) $entries[0]->siteId;
        $record->name = 'Share links test';
        $record->handle = 'shareLinks' . StringHelper::randomString(8);
        $record->status = Test::STATUS_DRAFT;
        $record->controlEntryId = (int) $entries[0]->id;
        $record->goalType = Goal::TYPE_FORM;
        $record->whenWinnerFound = Test::WINNER_NOTIFY;
        $record->save(false);
        TestVariants::add($record->id, (int) $entries[1]->id);
        $this->testIds[] = (int) $record->id;

        $test = ABTestCraft::getInstance()->tests->getTestById((int) $record->id);
        $this->assertNotNull($test);

        return $test;
    }

    private function lastUsedAt(ShareLink $link): ?string
    {
        $value = (new Query())->select(['lastUsedAt'])->from(self::TABLE)->where(['id' => $link->id])->scalar();

        return $value ? (string) $value : null;
    }
}
