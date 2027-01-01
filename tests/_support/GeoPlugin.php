<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use craft\helpers\FileHelper;

/**
 * A plugin among the site's packages that finds out where a visitor is, by their IP address (ReadyVisits::visit(): 20
 * to 119, by who they are)
 */
trait GeoPlugin
{
    /** A folder next to the site's other packages */
    private const PACKAGE = CRAFT_ROOT_PATH . '/vendor/abtestcraft-tests';

    /** Something that runs before the site's own code. (Nobody looks for questions in Craft's storage folder.) */
    private const PROXY = CRAFT_ROOT_PATH . '/storage/runtime/abtestcraft-tests-proxy.php';

    /**
     * @param string $address How it finds the address
     * @return string The code that loads it: \abtestcraft\tests\Geo
     */
    private function geoPlugin(string $address): string
    {
        // (What a package's file asks is only looked up once)
        $file = self::PACKAGE . '/geo-' . md5($address) . '/src/Geo.php';
        FileHelper::writeToFile($file, <<<PHP
            <?php
            namespace abtestcraft\\tests;
            final class Geo
            {
                public function getCountry(): string
                {
                    return (int) ($address) < 60 ? 'France' : 'Germany';
                }
            }
            PHP);

        return 'require_once ' . var_export($file, true) . '; ';
    }

    /** @return string The code that has whoever is at the other end be the visitor, as many web servers do */
    private function behindAProxy(): string
    {
        FileHelper::writeToFile(self::PROXY, <<<'PHP'
            <?php
            $_SERVER["REMOTE_ADDR"] = $_SERVER["HTTP_X_FORWARDED_FOR"];
            putenv("HTTP_X_FORWARDED_FOR=$_SERVER[HTTP_X_FORWARDED_FOR]");
            PHP);

        return 'require ' . var_export(self::PROXY, true) . '; ';
    }

    private function removeGeoPlugin(): void
    {
        if (is_dir(self::PACKAGE)) {
            FileHelper::removeDirectory(self::PACKAGE);
        }
        @unlink(self::PROXY);
    }
}
