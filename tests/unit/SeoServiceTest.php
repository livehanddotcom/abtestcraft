<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\services\SeoService;

/**
 * A variant entry's own URL says noindex, with a canonical link to the original, in place of the robots and
 * canonical tags the site's SEO plugin or template wrote (SeoService::replaceRobotsAndCanonical())
 */
class SeoServiceTest extends Unit
{
    private const ORIGINAL = 'https://example.com/original';

    public function testSeoPluginTagsAreReplaced(): void
    {
        // As SEOmatic writes them
        $html = '<html><head><title>Variant</title>'
            . "<meta name=\"robots\" content=\"all\">\n"
            . '<meta content="https://example.com/variant" property="og:url">'
            . "<link href=\"https://example.com/variant\" rel=\"canonical\">\n"
            . '<link href="https://example.com/fr/variant" rel="alternate" hreflang="fr">'
            . '</head><body><meta name="robots" content="kept in the body"></body></html>';

        $out = SeoService::replaceRobotsAndCanonical($html, self::ORIGINAL);

        $this->assertSame(1, preg_match_all('/name="robots"/', explode('</head>', $out)[0]));
        $this->assertStringContainsString('<meta name="robots" content="noindex,follow">', $out);
        $this->assertSame(1, substr_count($out, 'rel="canonical"'));
        $this->assertStringContainsString('<link rel="canonical" href="' . self::ORIGINAL . '">', $out);
        $this->assertStringNotContainsString('content="all"', $out);
        // Everything else stays
        $this->assertStringContainsString('property="og:url"', $out);
        $this->assertStringContainsString('hreflang="fr"', $out);
        $this->assertStringContainsString('<title>Variant</title>', $out);
        $this->assertStringContainsString('content="kept in the body"', $out);
    }

    public function testOtherSpellingsOfTheTags(): void
    {
        $html = "<head><META NAME='robots' CONTENT='index, follow' /><link rel=canonical href=/variant>"
            . '<meta name="robots-extra" content="x"><link rel="canonical-ish" href="/y"></head><body></body>';

        $out = SeoService::replaceRobotsAndCanonical($html, self::ORIGINAL);

        $this->assertStringNotContainsString('index, follow', $out);
        $this->assertStringNotContainsString('href=/variant', $out);
        $this->assertStringContainsString('name="robots-extra"', $out);
        $this->assertStringContainsString('rel="canonical-ish"', $out);
    }

    public function testNoCanonicalWithoutALiveOriginal(): void
    {
        $out = SeoService::replaceRobotsAndCanonical(
            '<head><link href="/variant" rel="canonical"></head>',
            null,
        );

        $this->assertStringContainsString('noindex,follow', $out);
        $this->assertStringNotContainsString('canonical', $out);
    }

    public function testAPageWithoutAHeadIsLeftAlone(): void
    {
        $this->assertSame('<p>Fragment</p>', SeoService::replaceRobotsAndCanonical('<p>Fragment</p>', self::ORIGINAL));
    }
}
