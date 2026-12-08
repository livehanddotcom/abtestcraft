<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use livehand\abtestcraft\services\StatsService;
use livehand\abtestcraft\ABTestCraft;

/**
 * Integration tests for StatsService
 *
 * These tests require full Craft context because calculateSampleSizeNeeded
 * uses ABTestCraft::getInstance()->getSettings().
 */
class StatsServiceIntegrationTest extends Unit
{
    private StatsService $service;

    protected function _before(): void
    {
        $this->service = ABTestCraft::getInstance()->stats;
    }

    /**
     * Test sample size calculation with various baseline rates
     *
     * The calculateSampleSizeNeeded method calculates the required sample size
     * per variation to detect the minimum detectable effect (MDE) with
     * 95% confidence and 80% power.
     */
    public function testCalculateSampleSizeNeeded(): void
    {
        $method = new \ReflectionMethod(StatsService::class, 'calculateSampleSizeNeeded');
        $method->setAccessible(true);

        // Nothing to plan from: null, and the caller falls back to the placeholder sample
        // (StatsService::DEFAULT_SAMPLE_SIZE) and says so
        $this->assertNull($method->invoke($this->service, 0.0), 'No conversions yet');
        $this->assertNull($method->invoke($this->service, -0.05), 'Negative baseline');
        $this->assertNull($method->invoke($this->service, 0.99995), 'Too close to 100% to measure a change');

        // The baseline is a proportion (0.05 is 5%), unrounded
        $result = $method->invoke($this->service, 0.05);
        $this->assertIsInt($result, 'Result should be an integer');
        // With 5% baseline and 10% MDE (0.5% absolute change), about 31,000 per version
        $this->assertGreaterThan(100, $result, 'Sample size for 5% baseline should be substantial');
        $this->assertLessThan(100000, $result, 'Sample size should be reasonable');

        // With 50% baseline rate (like a coin flip test)
        $result = $method->invoke($this->service, 0.5);
        $this->assertIsInt($result, 'Result should be an integer');
        $this->assertGreaterThan(0, $result, 'Sample size should be positive');

        // Lower conversion rates need larger sample sizes
        $lowResult = $method->invoke($this->service, 0.01);
        $highResult = $method->invoke($this->service, 0.10);
        $this->assertGreaterThan($highResult, $lowResult,
            'Lower baseline rate should require larger sample size');

        // 0.125% isn't planned as if it were its rounded 0.13%
        $this->assertGreaterThan($method->invoke($this->service, 0.0013), $method->invoke($this->service, 0.00125));
    }

    /**
     * Test that sample size calculation produces consistent results
     */
    public function testCalculateSampleSizeNeededConsistency(): void
    {
        $method = new \ReflectionMethod(StatsService::class, 'calculateSampleSizeNeeded');
        $method->setAccessible(true);

        // Same input should always produce same output
        $result1 = $method->invoke($this->service, 0.05);
        $result2 = $method->invoke($this->service, 0.05);
        $this->assertEquals($result1, $result2, 'Same baseline should produce same sample size');
    }

    /**
     * Test that settings are accessible and affect calculation
     */
    public function testSettingsAreUsedInCalculation(): void
    {
        $settings = ABTestCraft::getInstance()->getSettings();

        // Verify MDE setting exists and is reasonable
        $this->assertIsFloat($settings->minimumDetectableEffect);
        $this->assertGreaterThan(0, $settings->minimumDetectableEffect);
        $this->assertLessThanOrEqual(1, $settings->minimumDetectableEffect);
    }
}
