<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use livehand\abtestcraft\ABTestCraft;

/**
 * The page-visit and tracking scripts with Turbo Drive and htmx's boosted links, which show page after page in one
 * document, run in Node (tests/_support/js/page-scripts.js)
 */
class PageScriptsIntegrationTest extends Unit
{
    protected function _before(): void
    {
        exec('command -v node', $out, $code);
        if ($code !== 0) {
            $this->markTestSkipped('Node.js is needed to run the page scripts');
        }
    }

    /**
     * R20-R2, L1: a page's own script reports a custom event as it arrives, before the page-visit script: it was the
     * last page's test that counted it, and the page's own never did
     *
     * @dataProvider hows
     */
    public function testAPagesCustomEventsAreItsOwn(string $how): void
    {
        $tests = ['/one' => ['one'], '/two' => ['two'], '/three' => ['three']];
        $result = $this->run_($tests, [
            ['page', '/one', ['events' => ['signup']]],
            ['page', '/two', ['how' => $how, 'events' => ['signup']]],
            ['page', '/three', ['how' => $how]],
        ]);
        $this->assertSame(['one: custom', 'two: custom'], $result['conversions']);
        $this->assertSame(['/one', '/two', '/three'], $result['reports']);
        $this->assertSame(1, $result['loads']);

        // After the page has arrived, as ever
        $result = $this->run_($tests, [
            ['page', '/one'],
            ['event', 'signup'],
            ['page', '/two', ['how' => $how]],
            ['event', 'signup'],
        ]);
        $this->assertSame(['one: custom', 'two: custom'], $result['conversions']);
    }

    public static function hows(): array
    {
        return ['Turbo' => ['turbo'], 'htmx' => ['htmx']];
    }

    /** One reported on a page nobody's tests were on yet isn't the next page's */
    public function testAnEventOfThePageBeforeIsntTheNextPages(): void
    {
        $result = $this->run_(['/two' => ['two']], [
            ['page', '/one'],
            ['event', 'signup'],
            ['page', '/two', ['how' => 'turbo']],
        ]);
        $this->assertSame([], $result['conversions']);
    }

    /** R20-L5: Turbo changes the address after the page's scripts when the link was redirected */
    public function testARedirectedLinksAddressIsThePagesOwn(): void
    {
        $result = $this->run_([], [
            ['page', '/one'],
            ['page', '/thank-you', ['how' => 'turbo', 'from' => '/go']],
            ['page', '/form-errors', ['how' => 'turbo', 'loads' => false]],
        ]);
        $this->assertSame(['/one', '/thank-you', '/form-errors'], $result['reports']);
    }

    /** R20-L7: the tracking script failed to load once, and no later page asked for it again */
    public function testTheTrackingScriptIsAskedForAgainAfterItFailed(): void
    {
        $result = $this->run_(['/one' => ['one'], '/two' => ['two']], [
            ['blocked', true],
            ['page', '/one'],
            ['blocked', false],
            ['page', '/two', ['how' => 'turbo']],
            ['event', 'signup'],
        ]);
        $this->assertSame([2, ['two: custom']], [$result['loads'], $result['conversions']]);
    }

    /** R20-R8: a page's whole HTML put in a popup stopped the tracking of the page around it */
    public function testAPopupWithAWholePageIsntANewPage(): void
    {
        $result = $this->run_(['/one' => ['one']], [['page', '/one'], ['popup'], ['event', 'signup']]);
        $this->assertSame([['/one'], ['one: custom']], [$result['reports'], $result['conversions']]);
    }

    /** A copy at Cloudflare: its view is counted when its script says so, and going back to it isn't another */
    public function testWhatAPageSaysOnItsScriptIsReportedOnceWithWhetherItIsAView(): void
    {
        $result = $this->run_([], [
            ['page', '/one', ['mark' => 'one']],
            ['popup'],
            ['page', '/plain'],
            ['page', '/two', ['mark' => 'two', 'how' => 'turbo']],
            ['page', '/kept', ['mark' => 'kept', 'navigation' => ['type' => 'back_forward', 'transferSize' => 0]]],
            ['page', '/asked', ['mark' => 'asked', 'navigation' => ['type' => 'back_forward', 'transferSize' => 300]]],
            ['page', '/again', ['mark' => 'again', 'navigation' => ['type' => 'reload', 'transferSize' => 300]]],
        ]);
        $this->assertSame(
            [['one', true], ['two', true], ['kept', false], ['asked', true], ['again', true]],
            $result['marks'],
        );
    }

    /** A page in a CDN from before the update queues an event's name on its own */
    public function testAnEventQueuedByAPageCachedBeforeTheUpdateCounts(): void
    {
        foreach ([[['old', 'signup'], ['page', '/one']], [['page', '/one'], ['old', 'signup'], ['page', '/one']]] as $steps) {
            $result = $this->run_(['/one' => ['one']], $steps);
            $this->assertContains('one: custom', $result['conversions']);
        }
    }

    public function testHandlesCanAlsoBeObjectPropertyNames(): void
    {
        $result = $this->run_(['/one' => ['constructor'], '/two' => ['toString']], [
            ['page', '/one'], ['event', 'signup'],
            ['page', '/two', ['how' => 'turbo']], ['event', 'signup'],
        ]);
        $this->assertSame(['constructor: custom', 'toString: custom'], $result['conversions']);
    }

    public function testWithdrawalBeforeTheTestStartsSuppressesAnalytics(): void
    {
        foreach ([true, false] as $granted) {
            $result = $this->run_(['/one' => ['hero']], [['inline', '/one', ['consent' => $granted]]]);
            $this->assertSame($granted ? ['abtestcraft_impression', 'experience_impression', 'clarity'] : [], $result['analytics']);
        }
    }

    public function testWithdrawalWhileThePageReplyIsPendingSuppressesAnalytics(): void
    {
        foreach ([true, false] as $granted) {
            $result = $this->run_(['/other' => ['hero']], [['page', '/other', ['onReply' => $granted]]]);
            $this->assertSame(['/other'], $result['reports']);
            $this->assertSame($granted ? ['abtestcraft_conversion', 'clarity'] : [], $result['analytics']);
        }
    }

    /**
     * @param array<string, string[]> $tests Handles of the visitor's tests per address
     * @param array<array<int, mixed>> $steps
     * @return array{
     *     reports: string[], conversions: string[], loads: int, analytics: string[], marks: list<array{string, bool}>
     * }
     */
    private function run_(array $tests, array $steps): array
    {
        $plugin = ABTestCraft::getInstance();
        $config = fn(string $handle) => [
            'testHandle' => $handle,
            'enableDataLayer' => true,
            'experienceVariant' => 'ABTestCraft-' . $handle . '-Variant',
            'variant' => 'variant',
            'trackingEndpoint' => '/convert',
            'goals' => ['custom' => ['id' => 1, 'enabled' => true, 'config' => ['eventNames' => ['signup']]]],
        ];
        $process = proc_open(
            ['node', __DIR__ . '/../_support/js/page-scripts.js'],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes
        );
        fwrite($pipes[0], (string) json_encode([
            'queue' => $plugin->pageVisits->getQueueScript(),
            'beacon' => $plugin->pageVisits->getBeaconScript(),
            'tracking' => $plugin->getTrackingJs(),
            'tests' => (object) array_map(fn(array $handles) => array_map($config, $handles), $tests),
            'steps' => $steps,
        ]));
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        proc_close($process);
        $result = json_decode((string) $out, true);
        $this->assertIsArray($result, (string) $err);

        return $result;
    }
}
