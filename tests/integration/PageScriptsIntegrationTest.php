<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\JoinScript;
use livehand\abtestcraft\cloudflare\Mark;
use livehand\abtestcraft\models\Test;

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

    /** The server hasn't heard of them: their browser puts them in the test, first thing on the page */
    public function testACopyForSomeoneNewPutsThemInItsTestAndReportsThem(): void
    {
        $result = $this->run_(['/one' => ['one'], '/two' => ['two']], [
            ['page', '/one', ['joins' => true]],
            ['event', 'signup'],
            ['page', '/two', ['how' => 'turbo']],
            ['event', 'signup'],
        ]);

        $this->assertSame(['_abtestcraft_1_hero', '_abtestcraft_on', '_abtestcraft_vid'], array_slice(
            array_keys($result['cookies']),
            0,
            3,
        ));
        // (Its ending tells the server who made it, and when)
        $this->assertSame(['variant.0123456789ab.<now>', '1'], array_slice(array_values($result['cookies']), 0, 2));
        $this->assertMatchesRegularExpression(
            '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D',
            $result['cookies']['_abtestcraft_vid'],
        );
        $this->assertSame(['/one', '/two'], $result['reports'], 'Once: the script at the end goes on with the answer');
        $this->assertStringStartsWith('https://www.example.com/', $result['sentTo'][0], 'Whatever <base> the page has');
        $this->assertCount(1, $result['marks']);
        [$mark, $isView] = $result['marks'][0];
        $mark = Mark::read($mark, '');
        $this->assertSame([Mark::FIRST, 7, 'variant', '', 'https://www.example.com/one', true], [
            $mark?->kind, $mark?->testId, $mark?->label, $mark?->copy, $mark?->address, $isView,
        ]);
        $this->assertSame(['one: custom', 'two: custom'], $result['conversions']);
    }

    /** ... and it only counts what they do once it has */
    public function testAConversionWaitsUntilTheServerKnowsSomeoneNew(): void
    {
        $steps = [
            ['held', true], ['page', '/one', ['joins' => true]], ['inline', '/one', ['consent' => true]], ['event', 'signup'],
        ];
        $conversions = fn(array $more): array => $this->run_(['/one' => ['one']], [...$steps, ...$more])['conversions'];
        $this->assertSame([], $conversions([]));
        $this->assertSame(['one: custom'], $conversions([['held', false]]));
        $this->assertSame(['one: custom'], $conversions([['leave']]), 'It would never be sent otherwise');
        $this->assertSame(['one: custom'], $conversions([['leave'], ['held', false], ['leave']]), 'Once');
        // From then on, at once
        $this->assertSame(['one: custom'], $this->run_(['/one' => ['one']], [
            ['page', '/one', ['joins' => true]], ['held', true], ['event', 'signup'],
        ])['conversions']);
    }

    /** They'd be someone new on every page */
    public function testWithoutCookiesNobodyJoins(): void
    {
        $result = $this->run_(['/one' => ['one']], [['page', '/one', ['joins' => 'without cookies']]]);
        $this->assertSame([[], []], [$result['reports'], $result['cookies']]);
    }

    public function testWhoeverIsInTheTestAlreadyStaysWhoTheyAre(): void
    {
        $result = $this->run_([], [['page', '/one', ['joins' => 'again']]]);
        $this->assertSame([['/one'], []], [$result['reports'], $result['marks']], 'As on any page');
        $this->assertSame(['_abtestcraft_on', '_abtestcraft_first'], array_keys($result['cookies']));

        $steps = [['page', '/one', ['joins' => true]], ['page', '/one', ['joins' => 'back']]];
        $result = $this->run_([], $steps);
        $this->assertSame(['/one', '/one'], $result['reports']);
        $this->assertCount(1, $result['marks']);
    }

    /** Two pages of a search opened at once, each a copy with a test of its own: they're one person in both */
    public function testWhoeverIsInAnotherTestJoinsThisOneToo(): void
    {
        $result = $this->run_(['/one' => ['one']], [
            ['held', true], ['page', '/one', ['joins' => 'from another test']], ['event', 'signup'], ['held', false],
        ]);

        $this->assertSame([['/one'], 1], [$result['reports'], count($result['marks'])]);
        $this->assertSame(['one: custom'], $result['conversions']);
        $this->assertSame([
            '_abtestcraft_1_other' => 'control.ba9876543210',
            '_abtestcraft_on' => '1',
            '_abtestcraft_vid' => 'their-id',
            '_abtestcraft_1_hero' => 'variant.0123456789ab.<now>',
        ], array_slice($result['cookies'], 0, 4));
    }

    /** A page rendered ahead of a possible visit, which may never come */
    public function testNobodyJoinsBeforeThePageIsShown(): void
    {
        $steps = [['page', '/one', ['joins' => 'ahead']]];
        $result = $this->run_([], $steps);
        $this->assertSame([[], []], [$result['reports'], $result['cookies']]);
        $result = $this->run_([], [...$steps, ['shown']]);
        $this->assertSame(['/one'], $result['reports']);
        $this->assertCount(1, $result['marks']);
        $this->assertArrayHasKey('_abtestcraft_vid', $result['cookies']);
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
     *     reports: string[], conversions: string[], loads: int, analytics: string[],
     *     marks: list<array{string, bool}>, cookies: array<string, string>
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
        $test = new Test(['id' => 7, 'siteId' => 1, 'handle' => 'hero', 'uid' => '01234567-89ab-4cde-8f01-23456789abcd']);
        $copy = JoinScript::putIn(['html' => '', 'join' => 0], $test, 'variant', 'https://www.example.com/one');
        $process = proc_open(
            ['node', __DIR__ . '/../_support/js/page-scripts.js'],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes
        );
        fwrite($pipes[0], (string) json_encode([
            'queue' => $plugin->pageVisits->getQueueScript(),
            'beacon' => $plugin->pageVisits->getBeaconScript(),
            'tracking' => $plugin->getTrackingJs(),
            'join' => $copy['html'],
            'tests' => (object) array_map(fn(array $handles) => array_map($config, $handles), $tests),
            'steps' => $steps,
        ]));
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        proc_close($process);
        $result = json_decode((string) $out, true);
        $this->assertIsArray($result, (string) $err);
        // (What a copy's cookie ends in: when it was made)
        $result['cookies'] = preg_replace_callback(
            '/(?<=\.)\d{10}$/D',
            fn(array $time): string => abs(time() - (int) $time[0]) < 60 ? '<now>' : $time[0],
            $result['cookies'] ?? [],
        );

        return $result;
    }
}
