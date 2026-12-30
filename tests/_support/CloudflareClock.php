<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support {
    /** How far the clock is ahead that the plugin's Cloudflare part goes by, in the tests' own process */
    final class CloudflareClock
    {
        public static int $later = 0;
    }
}

namespace livehand\abtestcraft\cloudflare {
    use livehand\abtestcraft\tests\Support\CloudflareClock;

    function time(): int
    {
        return \time() + CloudflareClock::$later;
    }
}
