<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\integration;

use Codeception\Test\Unit;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\services\AssignmentService;
use livehand\abtestcraft\ABTestCraft;

/**
 * Integration tests for AssignmentService
 *
 * These tests require full Craft context because validateCookieValue
 * uses Craft::warning() for logging.
 */
class AssignmentServiceIntegrationTest extends Unit
{
    private AssignmentService $service;

    protected function _before(): void
    {
        $this->service = ABTestCraft::getInstance()->assignment;
    }

    /**
     * Test cookie value validation for visitor ID
     *
     * The validateCookieValue method should:
     * - Accept valid UUID format for visitor ID cookies
     * - Reject invalid formats and log a warning
     */
    public function testValidateCookieValueForVisitorId(): void
    {
        $method = new \ReflectionMethod(AssignmentService::class, 'validateCookieValue');
        $method->setAccessible(true);

        // Valid UUID should pass
        $validUuid = '12345678-1234-1234-1234-123456789abc';
        $result = $method->invoke($this->service, '_abtestcraft_vid', $validUuid);
        $this->assertEquals($validUuid, $result, 'Valid UUID should be accepted');

        // Invalid UUID should return null
        $invalidUuid = 'not-a-valid-uuid';
        $result = $method->invoke($this->service, '_abtestcraft_vid', $invalidUuid);
        $this->assertNull($result, 'Invalid UUID should be rejected');

        // UUID with wrong case should still work (case insensitive)
        $upperCaseUuid = '12345678-ABCD-EFAB-CDEF-123456789ABC';
        $result = $method->invoke($this->service, '_abtestcraft_vid', $upperCaseUuid);
        $this->assertEquals($upperCaseUuid, $result, 'Uppercase UUID should be accepted');

        // Malicious input should be rejected
        $maliciousInput = '<script>alert("xss")</script>';
        $result = $method->invoke($this->service, '_abtestcraft_vid', $maliciousInput);
        $this->assertNull($result, 'Malicious input should be rejected');

        // SQL injection attempt should be rejected
        $sqlInjection = "'; DROP TABLE users; --";
        $result = $method->invoke($this->service, '_abtestcraft_vid', $sqlInjection);
        $this->assertNull($result, 'SQL injection attempt should be rejected');
    }

    /**
     * Test cookie value validation for variant cookies
     *
     * The validateCookieValue method should:
     * - Accept 'control' or 'variant' for variant cookies
     * - Reject any other values and log a warning
     */
    public function testValidateCookieValueForVariant(): void
    {
        $method = new \ReflectionMethod(AssignmentService::class, 'validateCookieValue');
        $method->setAccessible(true);

        // Valid 'control' value should pass
        $result = $method->invoke($this->service, '_abtestcraft_1_testhandle', Test::VARIANT_CONTROL);
        $this->assertEquals(Test::VARIANT_CONTROL, $result, "'control' should be accepted");

        // Valid 'variant' value should pass
        $result = $method->invoke($this->service, '_abtestcraft_1_testhandle', Test::VARIANT_VARIANT);
        $this->assertEquals(Test::VARIANT_VARIANT, $result, "'variant' should be accepted");

        // Invalid variant value should return null
        $result = $method->invoke($this->service, '_abtestcraft_1_testhandle', 'invalid');
        $this->assertNull($result, 'Invalid variant value should be rejected');

        // Malicious input should be rejected
        $result = $method->invoke($this->service, '_abtestcraft_1_testhandle', '<script>alert(1)</script>');
        $this->assertNull($result, 'Malicious input in variant cookie should be rejected');

        // Empty string should be rejected
        $result = $method->invoke($this->service, '_abtestcraft_1_testhandle', '');
        $this->assertNull($result, 'Empty string should be rejected');

        // Since 1.10.0: the version, a dot, and 12 hex characters of the test's UID. If their browser made the cookie,
        // another dot and the time the page's copy was made
        foreach (['variant2.0a1b2c3d4e5f', 'variant2.0a1b2c3d4e5f.1798862400'] as $value) {
            $this->assertSame($value, $method->invoke($this->service, '_abtestcraft_1_testhandle', $value));
        }
        $code = 'variant.0a1b2c3d4e5f';
        $times = ["{$code}.", "{$code}.1", "{$code}.soon", "{$code}.1798862400.1", 'variant.1798862400', 'variant..1798862400'];
        foreach (['variant.', 'variant.0a1b2c3d4e5', 'variant.0A1B2C3D4E5F', 'nope.0a1b2c3d4e5f', ...$times] as $bad) {
            $this->assertNull($method->invoke($this->service, '_abtestcraft_1_testhandle', $bad), $bad);
        }
    }

    /**
     * The "in a test" marker read by the page-visit beacon only accepts "1".
     * It shares the variant cookies' prefix, so it must not be treated as one.
     */
    public function testValidateCookieValueForMarker(): void
    {
        $method = new \ReflectionMethod(AssignmentService::class, 'validateCookieValue');
        $method->setAccessible(true);
        $marker = AssignmentService::MARKER_COOKIE;

        $this->assertSame('1', $method->invoke($this->service, $marker, '1'));
        $this->assertNull($method->invoke($this->service, $marker, '0'));
        $this->assertNull($method->invoke($this->service, $marker, Test::VARIANT_CONTROL));
        $this->assertNull($method->invoke($this->service, $marker, '<script>alert(1)</script>'));
    }

    /**
     * getVisitorId() reads the cookie but never creates a visitor, so the
     * beacon and form handlers can't add visitors to tests.
     */
    public function testGetVisitorIdNeverCreatesOne(): void
    {
        $original = $_COOKIE['_abtestcraft_vid'] ?? null;
        unset($_COOKIE['_abtestcraft_vid']);

        try {
            $this->assertNull($this->service->getVisitorId());
            $this->assertArrayNotHasKey('_abtestcraft_vid', $_COOKIE);

            $_COOKIE['_abtestcraft_vid'] = 'not-a-uuid';
            $this->assertNull($this->service->getVisitorId(), 'Invalid IDs are ignored');

            // A cookie named `_abtestcraft_vid[]` reaches PHP as an array
            $_COOKIE['_abtestcraft_vid'] = ['12345678-1234-1234-1234-123456789abc'];
            $this->assertNull($this->service->getVisitorId(), 'Array cookies are ignored');

            $_COOKIE['_abtestcraft_vid'] = '12345678-1234-1234-1234-123456789abc';
            $this->assertSame('12345678-1234-1234-1234-123456789abc', $this->service->getVisitorId());
        } finally {
            unset($_COOKIE['_abtestcraft_vid']);
            if ($original !== null) {
                $_COOKIE['_abtestcraft_vid'] = $original;
            }
        }
    }
}
