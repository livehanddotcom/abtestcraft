<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\ABTestCraft;

/**
 * The tracking script is sent inline on tested pages without its comments, blank lines and indentation
 */
class TrackingScriptTest extends Unit
{
    public function testCommentsBlankLinesAndIndentationAreRemoved(): void
    {
        $js = "/**\n * Header\n */\n(function() {\n    'use strict';\n\n    // A comment\n    var a = 'http://x'; // kept\n"
            . "    /* one line */\n    /*\n     * Block\n     */\n    if (a) {\n        a = a + '/*';\n    }\n})();\n";

        $this->assertSame(
            "(function() {\n'use strict';\nvar a = 'http://x'; // kept\nif (a) {\na = a + '/*';\n}\n})();",
            ABTestCraft::compactJs($js)
        );
    }

    /**
     * The real script: about half the size, nothing but code left at the start of a line, and its code unchanged
     * (compared without whitespace and comments)
     */
    public function testTheTrackingScriptKeepsItsCode(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/web/assets/tracking/tracking.js');
        $compact = ABTestCraft::compactJs($source);

        $this->assertLessThan(strlen($source) * 0.65, strlen($compact));
        $this->assertDoesNotMatchRegularExpression('#^\s*(//|/\*|\*)#m', $compact);
        // No multi-line template literals the line trimming could change
        $this->assertStringNotContainsString('`', $compact);

        $code = fn(string $js) => (string) preg_replace(
            ['#/\*.*?\*/#s', '#^\s*//.*$#m', '/\s+/'],
            ['', '', ''],
            $js
        );
        $this->assertSame($code($source), $code($compact));
    }

    /**
     * Links are tracked on left clicks and on middle clicks (open in a new tab), which browsers send as auxclick
     */
    public function testMiddleClicksOnLinksAreTracked(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/web/assets/tracking/tracking.js');

        $this->assertStringContainsString("document.addEventListener('click', handleClick, true);", $source);
        $this->assertMatchesRegularExpression(
            "/addEventListener\('auxclick', function\(event\) \{\s*if \(event\.button === 1\) handleClick\(event\);/",
            $source
        );
    }
}
