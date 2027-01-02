<?php

/**
 * For the site the tests visit: its config/abtestcraft.php loads this as the plugin starts (ReadyVisits::keepReady()).
 * Without dev mode, which would keep pages from being ready; in the tests' own cache, so they can tell the site what
 * changed; and at the time the test says it is.
 *
 * @var array{cachePath: string, keyPrefix: string} $cache
 */

declare(strict_types=1);

namespace livehand\abtestcraft\readypages {
    /** The time, as far as ready pages go by it: later by the seconds in a file */
    function time(): int
    {
        return \time() + (int) @file_get_contents(dirname(__DIR__, 2) . '/_output/later');
    }
}

namespace livehand\abtestcraft\cloudflare {
    /** ... and for what Cloudflare may keep of them */
    function time(): int
    {
        return \livehand\abtestcraft\readypages\time();
    }
}

namespace {
    use craft\services\Plugins;
    use livehand\abtestcraft\ABTestCraft;
    use livehand\abtestcraft\readypages\CommittedChanges;
    use livehand\abtestcraft\readypages\RenderWatch;

    Craft::$app->getConfig()->getGeneral()->devMode = false;
    Craft::configure(Craft::$app->getCache(), $cache);
    // (There's one server. Otherwise what a test just saved would have changed while its first visitor's page was made)
    RenderWatch::$clocksDiffer = 0;
    CommittedChanges::$toldFor = 0;
    // (In one page view of 100,000 Craft collects garbage and then drops everything in its cache. Ready pages too.)
    Craft::$app->getGc()->probability = 0;
    // (One in a hundred visitors gets the page made again, which would fail one in a hundred tests)
    Craft::$app->getPlugins()->on(Plugins::EVENT_AFTER_LOAD_PLUGINS, static function () {
        $isForEveryone = is_file(dirname(__DIR__, 2) . '/_output/check-everyone');
        ABTestCraft::getInstance()->readyPages->spotCheckEvery = $isForEveryone ? 1 : 0;
    });
}
