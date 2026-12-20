<?php

declare(strict_types=1);

namespace livehand\abtestcraft\edge;

use Craft;
use craft\web\Request;
use craft\web\Response;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Decision;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\versioncache\VersionGuard;

/** Issued only after normal settlement. Consume the post-commit PHP cookie values, never assign here. */
final class EdgeGrant
{
    public const NAME = '_abtestcraft_vk';

    public static function membership(Test $test, string $label): ?string
    {
        $code = substr(str_replace('-', '', strtolower((string)$test->uid)), 0, 12);
        $cookie = "_abtestcraft_{$test->siteId}_{$test->handle}";
        if (
            !$test->isRunning() || !in_array($label, $test->getActiveVersionKeys(), true)
            || !preg_match('/^[a-f0-9]{12}$/D', $code) || ($_COOKIE[$cookie] ?? '') !== "$label.$code"
        ) {
            return null;
        }
        return "{$test->id}-$label-$code";
    }

    private static function evidence(Request $request, array $names): ?array
    {
        $raw = (string)$request->headers->get('Cookie');
        if (strlen($raw) > 8192) {
            return null;
        }
        $cookies = [];
        $aliases = [];
        foreach (explode(';', $raw) as $part) {
            if ($part === '') {
                continue;
            }
            [$name, $value] = array_pad(explode('=', ltrim($part), 2), 2, null);
            $alias = str_replace('.', '_', $name);
            if ($value === null || isset($aliases[$alias]) || !preg_match('/^[a-zA-Z0-9_.-]+$/D', $name)) {
                return null;
            }
            $aliases[$alias] = true;
            $cookies[$name] = $value;
        }
        $fields = [];
        foreach ($names as $name) {
            $fields[] = $name;
            $fields[] = isset($cookies[$name]) ? '1' . $cookies[$name] : '0';
        }
        return $fields;
    }

    public static function settle(ABTestCraft $plugin, Decision $choice, Response $response): void
    {
        $request = Craft::$app->getRequest();
        if (
            !$request instanceof Request || !$choice->test || !EdgePolicy::effective($plugin)
            || VersionGuard::refusal($response) || $request->getQueryStringWithoutPath() !== ''
            || $request->headers->get('Sec-Fetch-Mode') !== 'navigate'
            || $request->headers->get('Sec-Fetch-Dest') !== 'document'
            || Craft::$app->getSession()->getIsActive() || headers_sent()
        ) {
            return;
        }
        foreach (['Purpose', 'Sec-Purpose', 'X-Purpose', 'X-Moz', 'Turbo-Visit', 'Turbo-Referrer'] as $header) {
            if ($request->headers->has($header)) {
                return;
            }
        }
        $site = EdgeProtocol::site();
        $meta = EdgePolicy::metadata($plugin, $site);
        $policy = $meta['cookies'];
        if (isset($_COOKIE[$policy['session']]) || isset($_COOKIE[$policy['identity']])) {
            return;
        }
        $id = $_COOKIE['_abtestcraft_vid'] ?? '';
        $agent = (string)$request->getUserAgent();
        $evidence = self::evidence($request, $policy['consent']);
        if (
            !is_string($id) || !preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $id)
            || ($_COOKIE['_abtestcraft_on'] ?? null) !== '1' || $agent === '' || $evidence === null
            || !$plugin->consent->hasConsent()
        ) {
            return;
        }
        $items = [];
        if ($choice->counted && $choice->kind === Decision::IN_TEST) {
            foreach ($plugin->tests->getRunningTestsOfVisitor($id) as [$test, $label]) {
                if ($test->siteId === $site['id'] && ($item = self::membership($test, $label))) {
                    $items[$test->id] = $item;
                }
            }
        }
        $current = self::membership($choice->test, (string)$choice->version);
        $expires = time() + 60 * $policy['minutes'];
        $value = '';
        if ($current && ($items[$choice->test->id] ?? null) === $current && count($items) <= 32) {
            ksort($items, SORT_NUMERIC);
            $prefix = implode('.', ['1', EdgeProtocol::KID, $meta['site'], $expires, ...array_values($items)]);
            $fields = [
                $prefix, $meta['host'], $meta['base'], $meta['build'], $meta['policy'], $id, $agent, ...$evidence,
            ];
            $encoded = array_map(EdgeProtocol::encode(...), $fields);
            $value = $prefix . '.' . EdgeProtocol::mac(['ABTC1/grant', ...$encoded]);
            if (strlen($value) > 2048) {
                $value = '';
            }
        }
        if ($value === '' && !isset($_COOKIE[self::NAME])) {
            return;
        }
        VersionGuard::makePrivate($response);
        setcookie(self::NAME, $value, [
            'expires' => $value === '' ? 1 : $expires, 'path' => '/', 'secure' => $request->getIsSecureConnection(),
            'httponly' => true, 'samesite' => 'Lax',
        ]);
    }
}
