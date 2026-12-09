<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\helpers\PrivatePage;

/**
 * Pages whose URL carries a secret token drop other referrer meta tags (an SEO
 * plugin's would send the URL to other sites), keeping every other tag
 */
class PrivatePageTest extends Unit
{
    public function testReferrerTagsAreDropped(): void
    {
        $tags = [
            0 => '<meta name="referrer" content="no-referrer-when-downgrade">',
            1 => "<meta content='origin' name='referrer'>",
            'seo' => '<meta name=referrer content=unsafe-url>',
            2 => '<meta name="REFERRER" content="always">',
            3 => '<meta name="description" content="Says referrer in its text">',
            4 => '<meta name="referrer-policy-note" content="not a referrer tag">',
            5 => '<meta property="og:title" content="Report">',
        ];

        $kept = PrivatePage::withoutReferrerTags($tags);

        $this->assertSame([3, 4, 5], array_keys($kept));
        $this->assertSame($tags[3], $kept[3]);
    }

    public function testNoTags(): void
    {
        $this->assertSame([], PrivatePage::withoutReferrerTags(null));
        $this->assertSame([], PrivatePage::withoutReferrerTags([]));
    }
}
