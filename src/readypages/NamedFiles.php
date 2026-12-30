<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;

/**
 * Files that go into a page without being its code: the ones the site's own code names
 * (`svg('@webroot/icons/logo.svg')`, a module's `__DIR__ . '/prices.json'`), and the site's lists of built files, which
 * plugins read too: they say that `app.css` is `app.4f3a.css` now. A name that's only put together as the page is made
 * can't be found this way.
 */
final class NamedFiles
{
    private const NAME = '/(["\'])([^"\'\n]{1,200}\.(?:css|csv|html?|js|json|md|svg|txt|xml|ya?ml))\1/i';

    /**
     * ... or of any kind, a picture or a font, if it's put into the page itself: `dataUrl('@webroot/logo.png')`. (Of
     * one that's only linked to, the page has nothing but its address.)
     */
    private const PUT_IN = '/(?:\bdataUrl\(\s*|\b__DIR__\s*\.\s*|(?=["\']@))(["\'])([^"\'\n]{1,200}\.\w{2,5})\1/i';

    /** What a name can start from, besides the folder its code is in, and the one above that */
    private const FOLDERS = ['@webroot', '@root', '@templates', '@config'];

    /** What the tools that build a site's files call those lists. They're in the web root, or in a folder there. */
    private const BUILT = [
        'manifest.json',
        '.vite/manifest.json',
        'mix-manifest.json',
        'rev-manifest.json',
        'asset-manifest.json',
        'entrypoints.json',
    ];

    /** Each is looked at for every ready page that's sent, and read when one is made */
    private const MAX_FILES = 100;
    private const MAX_SIZE = 1_000_000;

    /**
     * @param array<string, string> $code What's in the files of the site's own code
     * @return string[]
     */
    public static function in(array $code): array
    {
        $folders = array_map(static fn(string $alias) => (string) Craft::getAlias($alias, false), self::FOLDERS);
        $files = self::listsOfBuiltFiles();
        foreach ($code as $file => $text) {
            preg_match_all(self::NAME, $text, $found);
            preg_match_all(self::PUT_IN, $text, $putIn);
            foreach (array_unique([...$found[2], ...$putIn[2]]) as $name) {
                if (str_starts_with($name, '@')) {
                    $files[] = (string) Craft::getAlias($name, false);
                    continue;
                }
                foreach (['', ...$folders, dirname($file), dirname($file, 2)] as $folder) {
                    $files[] = "$folder/$name";
                }
            }
        }

        // (One can be outside of what PHP may look at: `open_basedir`)
        return array_slice(array_values(array_filter(
            array_unique($files),
            static fn(string $file) => @is_file($file) && @filesize($file) <= self::MAX_SIZE,
        )), 0, self::MAX_FILES);
    }

    /** @return string[] Where they'd be */
    private static function listsOfBuiltFiles(): array
    {
        $root = (string) Craft::getAlias('@webroot', false);
        // (A path can have brackets in it, which would be a pattern)
        $pattern = addcslashes($root, '*?[]{}\\');

        return array_merge(...array_map(
            static fn(string $name) => ["$root/$name", ...(glob("$pattern/*/$name") ?: [])],
            self::BUILT,
        ));
    }
}
