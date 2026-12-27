<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

/**
 * Craft keeps times to the second, and its merge of a page into its drafts goes by them
 */
final class Clock
{
    /** What's done after this is later than what was done before it, by Craft's reckoning */
    public static function nextSecond(): void
    {
        // (a little more, so it's never in the past by the time PHP looks at it. And again if the clock was put back
        // meanwhile, as a virtual machine's is now and then: by 14 ms, when that was measured)
        $next = floor(microtime(true)) + 1.02;
        while (($left = $next - microtime(true)) > 0) {
            usleep((int) ceil($left * 1e6));
        }
    }
}
