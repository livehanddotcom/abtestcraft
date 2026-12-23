<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;

/**
 * Unit tests for Test model
 *
 * Tests model validation, status helpers, and business logic.
 */
class TestModelTest extends Unit
{
    /**
     * Test status constants are defined
     */
    public function testTheOriginalPageIsNamedAsTheFormNamesIt(): void
    {
        $test = new Test();
        $test->validate(['controlEntryId']);
        $this->assertSame('Original Page', $test->getAttributeLabel('controlEntryId'));
        $this->assertStringStartsWith('Original Page ', (string) $test->getFirstError('controlEntryId'));
    }

    public function testStatusConstantsExist(): void
    {
        $this->assertEquals('draft', Test::STATUS_DRAFT);
        $this->assertEquals('running', Test::STATUS_RUNNING);
        $this->assertEquals('paused', Test::STATUS_PAUSED);
        $this->assertEquals('completed', Test::STATUS_COMPLETED);
    }

    /**
     * Test variant constants are defined
     */
    public function testVariantConstantsExist(): void
    {
        $this->assertEquals('control', Test::VARIANT_CONTROL);
        $this->assertEquals('variant', Test::VARIANT_VARIANT);
    }

    /**
     * Test goal type constants are defined
     */
    public function testGoalTypeConstantsExist(): void
    {
        $this->assertEquals('phone', Test::GOAL_PHONE);
        $this->assertEquals('form', Test::GOAL_FORM);
        $this->assertEquals('page', Test::GOAL_PAGE);
        $this->assertEquals('email', Test::GOAL_EMAIL);
        $this->assertEquals('download', Test::GOAL_DOWNLOAD);
    }

    /**
     * Test isRunning helper
     */
    public function testIsRunning(): void
    {
        $test = new Test();

        $test->status = Test::STATUS_DRAFT;
        $this->assertFalse($test->isRunning());

        $test->status = Test::STATUS_RUNNING;
        $this->assertTrue($test->isRunning());

        $test->status = Test::STATUS_PAUSED;
        $this->assertFalse($test->isRunning());

        $test->status = Test::STATUS_COMPLETED;
        $this->assertFalse($test->isRunning());
    }

    /**
     * A trashed test is inert even if its status is still "running"
     */
    public function testIsRunningFalseWhenTrashed(): void
    {
        $test = new Test();
        $test->status = Test::STATUS_RUNNING;
        $test->dateDeleted = new \DateTime();

        $this->assertFalse($test->isRunning());
    }

    /**
     * Test isCompleted helper
     */
    public function testIsCompleted(): void
    {
        $test = new Test();

        $test->status = Test::STATUS_DRAFT;
        $this->assertFalse($test->isCompleted());

        $test->status = Test::STATUS_RUNNING;
        $this->assertFalse($test->isCompleted());

        $test->status = Test::STATUS_PAUSED;
        $this->assertFalse($test->isCompleted());

        $test->status = Test::STATUS_COMPLETED;
        $this->assertTrue($test->isCompleted());
    }

    /**
     * Test isTrashed helper
     */
    public function testIsTrashed(): void
    {
        $test = new Test();

        // Not trashed by default
        $this->assertFalse($test->isTrashed());

        // Set dateDeleted
        $test->dateDeleted = new \DateTime();
        $this->assertTrue($test->isTrashed());
    }

    /**
     * Test canStart helper
     */
    public function testCanStart(): void
    {
        $test = new Test();

        $test->status = Test::STATUS_DRAFT;
        $this->assertTrue($test->canStart());

        $test->status = Test::STATUS_PAUSED;
        $this->assertTrue($test->canStart());

        $test->status = Test::STATUS_RUNNING;
        $this->assertFalse($test->canStart());

        $test->status = Test::STATUS_COMPLETED;
        $this->assertFalse($test->canStart());
    }

    /**
     * Test canPause helper
     */
    public function testCanPause(): void
    {
        $test = new Test();

        $test->status = Test::STATUS_DRAFT;
        $this->assertFalse($test->canPause());

        $test->status = Test::STATUS_RUNNING;
        $this->assertTrue($test->canPause());

        $test->status = Test::STATUS_PAUSED;
        $this->assertFalse($test->canPause());

        $test->status = Test::STATUS_COMPLETED;
        $this->assertFalse($test->canPause());
    }

    /**
     * Test getDurationDays with no start date
     */
    public function testGetDurationDaysWithNoStart(): void
    {
        $test = new Test();
        $this->assertNull($test->getDurationDays());
    }

    /**
     * Test getDurationDays for running test
     */
    public function testGetDurationDaysForRunningTest(): void
    {
        $test = new Test();
        $test->startedAt = new \DateTime('-5 days');
        $test->status = Test::STATUS_RUNNING;

        $days = $test->getDurationDays();
        $this->assertGreaterThanOrEqual(5, $days);
    }

    /**
     * Test getDurationDays for completed test
     */
    public function testGetDurationDaysForCompletedTest(): void
    {
        $test = new Test();
        $test->startedAt = new \DateTime('2024-01-01');
        $test->endedAt = new \DateTime('2024-01-11');
        $test->status = Test::STATUS_COMPLETED;

        $days = $test->getDurationDays();
        $this->assertEquals(10, $days);
    }

    /**
     * Test getDurationDays returns minimum 1 day
     */
    public function testGetDurationDaysMinimumOneDay(): void
    {
        $test = new Test();
        $test->startedAt = new \DateTime();
        $test->endedAt = new \DateTime();
        $test->status = Test::STATUS_COMPLETED;

        $days = $test->getDurationDays();
        $this->assertEquals(1, $days);
    }

    /**
     * A week by the site's clock is 7 days, though the week the clocks go
     * forward is an hour short and the week they go back an hour long
     *
     * @dataProvider clockChangeWeeks
     */
    public function testDaysCountByTheSiteClockAcrossClockChanges(string $start, string $end, int $expected): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('America/Los_Angeles');
        try {
            $site = new \DateTimeZone('America/Los_Angeles');
            $test = new Test();
            $test->status = Test::STATUS_COMPLETED;
            $test->startedAt = new \DateTime($start, $site);
            $test->endedAt = new \DateTime($end, $site);

            $this->assertSame($expected, $test->getActiveDays());
            $this->assertSame(max(1, $expected), $test->getDurationDays());
        } finally {
            date_default_timezone_set($zone);
        }
    }

    /**
     * A pause over a clock change is counted by the site's clock, so the
     * clock change isn't taken off twice: paused noon to noon over Auckland's
     * April clock change, a test run from March 30 to April 13 ran 12 days
     *
     * @dataProvider pausesOverClockChanges
     */
    public function testAPauseOverAClockChangeIsCountedByTheSiteClock(
        string $zoneName,
        string $start,
        string $pause,
        string $resume,
        string $end,
        int $expected,
    ): void {
        $zone = date_default_timezone_get();
        date_default_timezone_set($zoneName);
        try {
            $site = new \DateTimeZone($zoneName);
            $test = new Test();
            $test->status = Test::STATUS_COMPLETED;
            $test->startedAt = new \DateTime($start, $site);
            $test->pausedSeconds = Test::siteClockSeconds(new \DateTime($pause, $site), new \DateTime($resume, $site));
            $test->endedAt = new \DateTime($end, $site);

            $this->assertSame(2 * 86400, $test->pausedSeconds);
            $this->assertSame($expected, $test->getActiveDays());

            // Still paused at the end: the pause so far counts the same way
            $test->status = Test::STATUS_PAUSED;
            $test->pausedSeconds = 0;
            $test->endedAt = null;
            $test->pausedAt = new \DateTime($pause, $site);
            $this->assertSame(2 * 86400, $test->getPausedSecondsTotal(new \DateTime($resume, $site)));
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public static function pausesOverClockChanges(): array
    {
        return [
            'Auckland, clocks go back' => [
                'Pacific/Auckland', '2026-03-30 10:00', '2026-04-04 12:00', '2026-04-06 12:00', '2026-04-13 10:00', 12,
            ],
            'Auckland, clocks go forward' => [
                'Pacific/Auckland', '2026-09-21 10:00', '2026-09-26 12:00', '2026-09-28 12:00', '2026-10-05 10:00', 12,
            ],
            'Los Angeles, clocks go forward' => [
                'America/Los_Angeles', '2026-03-02 10:00', '2026-03-07 12:00', '2026-03-09 12:00', '2026-03-16 10:00', 12,
            ],
            'Los Angeles, clocks go back' => [
                'America/Los_Angeles', '2026-10-26 10:00', '2026-10-31 12:00', '2026-11-02 12:00', '2026-11-09 10:00', 12,
            ],
            'UTC' => ['UTC', '2026-03-23 10:00', '2026-03-28 12:00', '2026-03-30 12:00', '2026-04-06 10:00', 12],
        ];
    }

    public static function clockChangeWeeks(): array
    {
        return [
            'clocks go forward' => ['2026-03-07 10:00', '2026-03-14 10:00', 7],
            'a minute short of the week' => ['2026-03-07 10:00', '2026-03-14 09:59', 6],
            'clocks go back' => ['2026-10-31 10:00', '2026-11-07 10:00', 7],
            'a minute short, clocks go back' => ['2026-10-31 10:00', '2026-11-07 09:59', 6],
            'no clock change' => ['2026-06-01 10:00', '2026-06-08 10:00', 7],
        ];
    }

    /**
     * Test generateHandle from name
     */
    public function testGenerateHandle(): void
    {
        $test = new Test();
        $test->name = 'My Test Name';
        $test->generateHandle();

        $this->assertEquals('my-test-name', $test->handle);
    }

    /**
     * Test generateHandle doesn't override existing handle
     */
    public function testGenerateHandlePreservesExisting(): void
    {
        $test = new Test();
        $test->name = 'My Test Name';
        $test->handle = 'custom-handle';
        $test->generateHandle();

        $this->assertEquals('custom-handle', $test->handle);
    }

    /**
     * Test getStatuses returns all statuses
     */
    public function testGetStatuses(): void
    {
        $statuses = Test::getStatuses();

        $this->assertIsArray($statuses);
        $this->assertArrayHasKey(Test::STATUS_DRAFT, $statuses);
        $this->assertArrayHasKey(Test::STATUS_RUNNING, $statuses);
        $this->assertArrayHasKey(Test::STATUS_PAUSED, $statuses);
        $this->assertArrayHasKey(Test::STATUS_COMPLETED, $statuses);
    }

    /**
     * Test getGoalTypes returns all goal types
     */
    public function testGetGoalTypes(): void
    {
        $types = Test::getGoalTypes();

        $this->assertIsArray($types);
        $this->assertArrayHasKey(Test::GOAL_PHONE, $types);
        $this->assertArrayHasKey(Test::GOAL_FORM, $types);
        $this->assertArrayHasKey(Test::GOAL_PAGE, $types);
        $this->assertArrayHasKey(Test::GOAL_EMAIL, $types);
        $this->assertArrayHasKey(Test::GOAL_DOWNLOAD, $types);
    }

    /**
     * Test validation requires essential fields
     */
    public function testValidationRequiredFields(): void
    {
        $test = new Test();
        $valid = $test->validate();

        $this->assertFalse($valid);
        $this->assertTrue($test->hasErrors('name'));
        $this->assertTrue($test->hasErrors('handle'));
        $this->assertTrue($test->hasErrors('controlEntryId'));
        $this->assertTrue($test->hasErrors('variantEntries_variant'));
    }

    /**
     * Test handle format validation
     */
    public function testHandleFormatValidation(): void
    {
        $test = new Test();
        $test->name = 'Test';
        $test->controlEntryId = 1;
        $test->setVariants([new Variant(['entryId' => 2])]);
        $test->goalType = Test::GOAL_FORM;

        // Valid handles
        $test->handle = 'my-test';
        $this->assertTrue($test->validate(['handle']));

        $test->handle = 'test123';
        $this->assertTrue($test->validate(['handle']));

        $test->handle = 'a';
        $this->assertTrue($test->validate(['handle']));

        // camelCase, as generated by Craft.HandleGenerator in the CP form (PR #4)
        $test->handle = 'homepageHero';
        $this->assertTrue($test->validate(['handle']));

        $test->handle = 'homepageHero-v2';
        $this->assertTrue($test->validate(['handle']));

        // Invalid handles
        $test->handle = 'My-Test'; // Uppercase
        $this->assertFalse($test->validate(['handle']));

        $test->handle = '123test'; // Starts with number
        $this->assertFalse($test->validate(['handle']));

        $test->handle = 'test_name'; // Underscore
        $this->assertFalse($test->validate(['handle']));
    }

    /**
     * Test traffic split validation
     */
    public function testTrafficSplitValidation(): void
    {
        $test = new Test();
        $test->name = 'Test';
        $test->handle = 'test';
        $test->controlEntryId = 1;
        $test->setVariants([new Variant(['entryId' => 2])]);
        $test->goalType = Test::GOAL_FORM;

        // A draft test: no entry to look up (no database here)
        $test->variantType = Test::VARIANT_TYPE_DRAFT;
        foreach ([0 => true, 50 => true, 100 => true, -1 => false, 101 => false] as $share => $valid) {
            $test->setVariants([new Variant(['trafficShare' => $share])]);
            $this->assertSame($valid, $test->validate(['trafficShares']), "A {$share}% share");
        }

        // Several variants: their shares can't add up to more than 100%
        $test->setVariants([new Variant(['trafficShare' => 60]), new Variant(['key' => 'variant2', 'trafficShare' => 50])]);
        $this->assertFalse($test->validate(['trafficShares']));
        $test->setVariants([new Variant(['trafficShare' => 50]), new Variant(['key' => 'variant2', 'trafficShare' => 50])]);
        $this->assertTrue($test->validate(['trafficShares']));
    }

    /**
     * Test status validation
     */
    public function testStatusValidation(): void
    {
        $test = new Test();
        $test->name = 'Test';
        $test->handle = 'test';
        $test->controlEntryId = 1;
        $test->setVariants([new Variant(['entryId' => 2])]);
        $test->goalType = Test::GOAL_FORM;

        // Valid statuses
        foreach ([Test::STATUS_DRAFT, Test::STATUS_RUNNING, Test::STATUS_PAUSED, Test::STATUS_COMPLETED] as $status) {
            $test->status = $status;
            $this->assertTrue($test->validate(['status']), "Status '{$status}' should be valid");
        }

        // Invalid status
        $test->status = 'invalid';
        $this->assertFalse($test->validate(['status']));
    }

    /**
     * Test winner variant validation
     */
    public function testWinnerVariantValidation(): void
    {
        $test = new Test();
        $test->name = 'Test';
        $test->handle = 'test';
        $test->controlEntryId = 1;
        $test->setVariants([new Variant(['entryId' => 2])]);
        $test->goalType = Test::GOAL_FORM;

        // Valid values
        $test->winnerVariant = Test::VARIANT_CONTROL;
        $this->assertTrue($test->validate(['winnerVariant']));

        $test->winnerVariant = Test::VARIANT_VARIANT;
        $this->assertTrue($test->validate(['winnerVariant']));

        $test->winnerVariant = null;
        $this->assertTrue($test->validate(['winnerVariant']));

        // Invalid value
        $test->winnerVariant = 'invalid';
        $this->assertFalse($test->validate(['winnerVariant']));
    }

    /**
     * A copy read earlier takes what others saved since, except the settings changed in it
     */
    public function testAnOlderCopyTakesTheSettingsItDidntChange(): void
    {
        $read = fn(array $settings = []): Test => new Test($settings + [
            'name' => 'Old name',
            'hypothesis' => 'Old hypothesis',
            'scheduledEndAt' => new \DateTime('2026-01-01 12:00'),
            'guardrail' => ['enabled' => true, 'drop' => 25],
        ]);
        $copy = $read();
        $copy->rememberStored();
        $copy->hypothesis = 'My hypothesis';
        $copy->scheduledEndAt->modify('+1 day');

        $copy->takeStoredSettings($read([
            'name' => 'New name',
            'hypothesis' => 'Their hypothesis',
            'scheduledEndAt' => new \DateTime('2026-03-01 12:00'),
            'guardrail' => ['enabled' => false, 'drop' => 25],
        ]));

        $this->assertSame(['New name', 'My hypothesis'], [$copy->name, $copy->hypothesis]);
        $this->assertSame('2026-01-02', $copy->scheduledEndAt->format('Y-m-d'), 'A date moved in place is a change too');
        $this->assertFalse($copy->guardrail['enabled']);

        // Its own changes stay its own until they're saved
        $copy->takeStoredSettings($read(['name' => 'Newest name', 'hypothesis' => 'Theirs again']));
        $this->assertSame(['Newest name', 'My hypothesis'], [$copy->name, $copy->hypothesis]);

        // Once saved, they're what's stored: others can change them again
        $copy->rememberStored();
        $copy->takeStoredSettings($read(['hypothesis' => 'Their newer hypothesis']));
        $this->assertSame('Their newer hypothesis', $copy->hypothesis);
    }

    /**
     * A test that wasn't read from the database is saved as it is
     */
    public function testATestNotReadFromTheDatabaseKeepsItsSettings(): void
    {
        $test = new Test(['name' => 'Mine']);
        $test->takeStoredSettings(new Test(['name' => 'Stored', 'hypothesis' => 'Stored']));

        $this->assertSame(['Mine', null], [$test->name, $test->hypothesis]);
    }

    public function testVariantsCountAsChangedOnceOneIs(): void
    {
        $test = new Test();
        $this->assertFalse($test->hasChangedVariants(), 'Not read yet');

        $test->setStoredVariants([new Variant(['key' => 'variant', 'trafficShare' => 50])]);
        $this->assertFalse($test->hasChangedVariants());

        $test->getVariant('variant')->trafficShare = 20;
        $this->assertTrue($test->hasChangedVariants());

        $test->rememberStored();
        $this->assertFalse($test->hasChangedVariants());

        $test->setVariants([new Variant(['key' => 'variant', 'trafficShare' => 20]), new Variant(['key' => 'variant2'])]);
        $this->assertTrue($test->hasChangedVariants());
    }

    /**
     * Direction overrides would reverse the text after a test's name (the rest of an email's line);
     * right-to-left names themselves, and the marks they may use, are kept
     */
    public function testNamesLoseDirectionOverrides(): void
    {
        $test = new Test();
        $test->name = "Pricing \u{202E}txt.exe\u{202C} \u{2067}isolated\u{2069}";
        $test->validate(['name']);
        $this->assertSame('Pricing txt.exe isolated', $test->name);

        $hebrew = "\u{05D1}\u{05D3}\u{05D9}\u{05E7}\u{05D4}\u{200F} 2";
        $this->assertSame($hebrew, Test::withoutDirectionOverrides($hebrew));
        $this->assertNull(Test::withoutDirectionOverrides(null));
    }

    /**
     * What the entry editor and Craft say about a test's held draft fits the test's state: a test that hasn't
     * started can't be ended, a trashed one has to be restored, and an ended one showing its winner is published
     * from its results page
     */
    public function testDraftReleaseAdviceFitsTheTestsState(): void
    {
        $test = new Test(['status' => Test::STATUS_RUNNING]);
        $this->assertStringContainsString('end the test and choose “Variant wins, publish it”', $test->getDraftReleaseAdvice());

        $test->status = Test::STATUS_DRAFT;
        $this->assertStringContainsString('hasn’t started', $test->getDraftReleaseAdvice());
        $this->assertStringNotContainsString('end the test', $test->getDraftReleaseAdvice());

        $test->status = Test::STATUS_COMPLETED;
        $this->assertStringContainsString('“Publish” on the test’s results page', $test->getDraftReleaseAdvice());

        $test->status = Test::STATUS_RUNNING;
        $test->dateDeleted = new \DateTime();
        $this->assertStringContainsString('restore the test from ABTestCraft’s trash', $test->getDraftReleaseAdvice());

        // Never started: there's nothing to end
        $test->status = Test::STATUS_DRAFT;
        $this->assertStringContainsString('delete the test there for good', $test->getDraftReleaseAdvice());
        $this->assertStringNotContainsString('end it', $test->getDraftReleaseAdvice());
    }
}
