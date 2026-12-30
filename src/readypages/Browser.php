<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

/**
 * What a visitor's browser says about itself, as far as a site makes pages for it
 */
final class Browser
{
    /** The kind of device; an iPhone's and iPad's with its version of iOS */
    public static function platform(string $agent): string
    {
        return match (true) {
            preg_match('/(iPad|iPhone|iPod).*?(?: OS (\d+)|$)/', $agent, $m) === 1 => trim($m[1] . ' ' . ($m[2] ?? '')),
            str_contains($agent, 'Android') && str_contains($agent, 'Mobile') => 'Android phone',
            str_contains($agent, 'Android') => 'Android tablet',
            preg_match('/Windows Phone|Windows|Macintosh|CrOS|Linux|X11/', $agent, $m) === 1 => $m[0],
            default => 'other',
        };
    }

    /**
     * The kind of device with its browser or app: every name the user agent gives, without most version numbers. An
     * app's own name stays (a site can leave out its header in its own app), and so does a crawler's.
     */
    public static function device(string $agent): string
    {
        preg_match_all('/\((?:[^()]++|\([^()]*+\))*+\)|\[[^\]]*+\]/', $agent, $notes);
        $names = str_replace($notes[0], ' ', $agent);
        foreach ($notes[0] as $note) {
            if ($note[0] === '[') {
                $names .= ' ' . strtok($note, '/;]');
            } elseif (preg_match('/compatible|\+?http|bot|crawl|spider/i', $note) === 1) {
                $names .= " $note";
            }
        }
        $names = trim((string) preg_replace(['~/[^\s;)]+~', '/[\d._]+/', '/\s+/'], ['', '', ' '], $names));

        // Safari's by the number, others by tens (a page made for old browsers draws the line somewhere)
        $version = '';
        if (preg_match('~Version/(\d+)[\d.]*(?: Mobile/\w+)? Safari~', $agent, $m) === 1) {
            $version = $m[1];
        } elseif (preg_match('~(?:SamsungBrowser|FxiOS|CriOS|Firefox|Chrome|MSIE|rv)[/ :](\d+)~', $agent, $m) === 1) {
            $version = intdiv((int) $m[1], 10) . 'x';
        }

        return self::platform($agent) . " $names $version";
    }

    /**
     * The language the visitor asks for first, and the order they put an install's languages in
     *
     * @param string $accepted The header Accept-Language
     * @param string[] $ofInstall
     */
    public static function language(string $accepted, array $ofInstall): string
    {
        $weights = [];
        foreach (explode(',', strtolower($accepted)) as $part) {
            [$tag, $weight] = array_pad(explode(';q=', str_replace(' ', '', $part), 2), 2, '1');
            if ($tag !== '') {
                $weights[$tag] ??= (float) $weight;
            }
        }
        arsort($weights);
        $languages = array_map('strval', array_keys($weights));
        $primary = static fn(string $tag): string => explode('-', strtolower($tag))[0];
        $order = array_intersect(array_map($primary, $languages), array_map($primary, $ofInstall));

        return ($languages[0] ?? '') . ' ' . implode('>', array_unique($order));
    }
}
