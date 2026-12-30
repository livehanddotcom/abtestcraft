<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages\own;

use Craft;
use craft\web\Request;
use yii\base\InvalidArgumentException;

/**
 * Craft's form token (`csrfInput()`, `craft.app.request.csrfToken`), however it's written
 */
final class CsrfToken implements OwnValue
{
    public function find(string $html): array
    {
        $token = self::usedToken($html);
        if ($token === null) {
            return [];
        }
        // As it is, in JavaScript (\u002D), in an attribute (&#x3D;) or in an address (%3D)
        $pattern = strtr(preg_quote($token, '~'), [
            '\-' => '(?:-|\\\\u002d|&\#x2d;|%2d)',
            '\=' => '(?:=|\\\\u003d|&\#x3d;|%3d)',
        ]);
        preg_match_all("~$pattern~i", $html, $found, PREG_OFFSET_CAPTURE);

        $marks = [];
        foreach ($found[0] as [$text, $at]) {
            $form = array_search($text, self::written($token), true);
            if ($form !== false) {
                $marks[] = new Mark($at, $text, "form token $form", [$form]);
            }
        }

        return $marks;
    }

    public function make(array $recipe): string
    {
        // (Sets their cookie if they have none, and Craft's headers for a page with a token, as rendering it does)
        $request = Craft::$app->getRequest();
        $token = $request instanceof Request ? $request->getCsrfToken() : '';

        return self::written($token)[$recipe[0]] ?? throw new InvalidArgumentException('Unknown way to write a token');
    }

    /**
     * Whether a page asked for a token: Craft then sends headers that keep it out of every cache
     */
    public static function isIn(string $html): bool
    {
        return self::usedToken($html) !== null;
    }

    /** The token this request made, if it made one: asking for it would make one, and set a cookie */
    private static function usedToken(string $html): ?string
    {
        $request = Craft::$app->getRequest();
        if (!$request instanceof Request) {
            return null;
        }
        if (property_exists(Request::class, '_craftCsrfToken')) {
            return (new \ReflectionProperty(Request::class, '_craftCsrfToken'))->getValue($request);
        }

        // Another Craft than those known: with the token's own field in the page there's one
        return str_contains($html, "name=\"$request->csrfParam\"") ? $request->getCsrfToken() : null;
    }

    /** @return array<string, string> */
    private static function written(string $token): array
    {
        return [
            'plain' => $token,
            'script' => strtr($token, ['-' => '\u002D', '=' => '\u003D']),
            'attribute' => strtr($token, ['=' => '&#x3D;']),
            'address' => rawurlencode($token),
        ];
    }
}
