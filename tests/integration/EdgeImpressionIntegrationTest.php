<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Craft;
use livehand\abtestcraft\tests\Support\EdgeCase;
use craft\db\Table;
use livehand\abtestcraft\controllers\TrackController;
use livehand\abtestcraft\edge\EdgeImpression;
use livehand\abtestcraft\edge\EdgeMap;
use livehand\abtestcraft\edge\EdgeProtocol;
use livehand\abtestcraft\records\DailyStatsRecord;
use livehand\abtestcraft\records\VisitorRecord;
use livehand\abtestcraft\services\StatsService;

final class EdgeImpressionIntegrationTest extends EdgeCase
{
    private function url(int $index = 0): string
    {
        return 'https://' . $this->host . EdgeMap::path(EdgeProtocol::site(), $this->page($index)->uri);
    }

    private function beacon(mixed $flag): void
    {
        $this->web('/fr/actions/abtestcraft/track/page', 'POST');
        $this->request->setBodyParams(['url' => $this->url(), 'edgeView' => $flag]);
        $cookies = $_COOKIE;
        $response = (new TrackController('track', $this->plugin))->actionPage();
        self::assertTrue($response->data['success']);
        self::assertCount(0, $response->cookies);
        self::assertSame($cookies, $_COOKIE);
    }

    /** @group needs-blitz */
    public function testOnlyMarkedBeaconAddsOneViewWithoutChangingResults(): void
    {
        $this->requireBlitz();
        $test = $this->experiment();
        $this->member($test, 'variant');
        foreach (['control' => 3, 'variant' => 7] as $label => $converted) {
            $row = new DailyStatsRecord();
            $row->testId = $test->id;
            $row->variant = $label;
            $row->date = date('Y-m-d');
            $row->visitors = 40;
            $row->impressions = 50;
            $row->conversions = $row->convertedVisitors = $converted;
            self::assertTrue($row->save(false));
        }
        // Use a fresh service on every read to bypass its per-request results memo.
        $stats = fn() => (new StatsService())->getTestStats($test);
        $before = $stats();
        self::assertSame(80, $before['totalVisitors']);
        self::assertSame(7, $before['conversions']['variant']);
        foreach ([null, '0', 'yes', 1] as $flag) {
            $this->beacon($flag);
        }
        $this->settings->edgeMode = false;
        $this->beacon('1');
        self::assertSame($before['pageViews'], $stats()['pageViews']);
        $this->settings->edgeMode = true;
        $this->beacon('1');
        $after = $stats();
        self::assertSame(['control' => 50, 'variant' => 51], $after['pageViews']);
        foreach (['visitors', 'convertedVisitors', 'conversions', 'conversionRates', 'comparisons',
            'confidenceIntervals', 'confidence', 'pValue', 'winner', 'isSignificant', 'improvement'] as $key) {
            self::assertSame($before[$key], $after[$key], $key);
        }
        self::assertSame(1, (int)VisitorRecord::find()->where(['testId' => $test->id])->count());
    }

    /** @group needs-blitz */
    public function testOnlyCurrentOwnerAtCanonicalLiveUrlWithMatchingRow(): void
    {
        $this->requireBlitz();
        $test = $this->experiment();
        $other = $this->experiment(2);
        $this->member($test);
        $url = $this->url();
        $cookies = $_COOKIE;
        $none = function() use ($test, $other) {
            self::assertFalse(DailyStatsRecord::find()->where(['testId' => [$test->id, $other->id]])->exists());
        };
        foreach ([$this->url(2), $this->url(1), str_replace('edge.test', 'other.test', $url),
            str_replace('/fr/', '/de/', $url), $url . '?x=1', $url . '/wrong'] as $bad) {
            EdgeImpression::accept($this->plugin, $bad);
            $none();
        }
        $this->settings->edgeMode = false;
        EdgeImpression::accept($this->plugin, $url);
        $none();
        $this->settings->edgeMode = true;
        $_COOKIE[$this->assignment($test)] = str_replace('control', 'variant', $cookies[$this->assignment($test)]);
        EdgeImpression::accept($this->plugin, $url);
        $none();
        $_COOKIE = $cookies;
        Craft::$app->db->createCommand()->update(Table::ELEMENTS, ['enabled' => false], ['id' => $test->controlEntryId])->execute();
        EdgeImpression::accept($this->plugin, $url);
        $none();
        Craft::$app->db->createCommand()->update(Table::ELEMENTS, ['enabled' => true], ['id' => $test->controlEntryId])->execute();
        VisitorRecord::deleteAll(['testId' => $test->id]);
        EdgeImpression::accept($this->plugin, $url);
        $none();
        self::assertFalse(VisitorRecord::find()->where(['visitorId' => $cookies['_abtestcraft_vid']])->exists());
        self::assertSame($cookies, $_COOKIE);
        self::assertCount(0, $this->response->cookies);
    }
}
