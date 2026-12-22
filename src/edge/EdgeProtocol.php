<?php

declare(strict_types=1);

namespace livehand\abtestcraft\edge;

use Craft;
use craft\helpers\App;
use craft\web\Request;

final class EdgeProtocol
{
    public const BUILD = 'abtc1.1';
    public const KID = '1';
    public const LIMIT = 524288;
    public const HEADER = 'X-ABTestCraft-Edge';

    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function available(): bool
    {
        return self::secret() !== null;
    }

    /** The secret as the Worker takes it. Only for the upload: never show or log it. */
    public static function forWorker(): ?string
    {
        $secret = self::secret();
        return $secret === null ? null : self::encode($secret);
    }

    private static function secret(): ?string
    {
        $value = App::env('ABTESTCRAFT_EDGE_SECRET');
        if (($value === null || $value === '') && EdgeSync::hasAccess()) {
            // The plugin uploads the Worker itself, so nobody has to handle a secret. Every server has the same key.
            $key = (string)Craft::$app->getConfig()->getGeneral()->securityKey;
            return $key === '' ? null : hash_hmac('sha256', 'abtestcraft-edge-secret-1', $key, true);
        }
        if (!is_string($value) || strlen($value) !== 43) {
            return null;
        }
        $raw = base64_decode(strtr($value, '-_', '+/'), true);
        return $raw !== false && strlen($raw) === 32 && self::encode($raw) === $value ? $raw : null;
    }

    public static function mac(array $fields): string
    {
        $key = self::secret() ?? throw new \RuntimeException('Edge key unavailable.');
        return self::encode(hash_hmac('sha256', implode("\n", $fields), $key, true));
    }

    public static function site(?\craft\models\Site $site = null): ?array
    {
        $site ??= Craft::$app->getSites()->getCurrentSite();
        $url = rtrim((string)$site->getBaseUrl(), '/') . '/';
        if (!preg_match('~^(https?)://([a-z0-9.-]+(?::[0-9]+)?)(/(?:[a-zA-Z0-9_-]+/)*)$~D', $url, $parts)) {
            return null;
        }
        [, $scheme, $host, $base] = $parts;
        if ($scheme !== 'https' && !preg_match('/^127\.0\.0\.1:\d+$/D', $host)) {
            return null;
        }
        return ['id' => (int)$site->id, 'host' => $host, 'base' => $base, 'scheme' => $scheme];
    }

    public static function verify(Request $request, string $purpose, string $wire, string $page = '-'): bool
    {
        $site = self::site();
        $header = (string)$request->headers->get(self::HEADER);
        if (
            !$site || !$request->getIsGet() || $_COOKIE || $request->headers->has('Authorization')
            || $request->headers->get('Cookie') || $request->getRawBody() !== ''
            || $request->getHostInfo() !== $site['scheme'] . '://' . $site['host']
            || !str_starts_with($wire, $site['base']) || $wire !== ($_SERVER['REQUEST_URI'] ?? '')
            || !preg_match('/^1\.1\.(\d{10})\.([A-Za-z0-9_-]{22})\.([A-Za-z0-9_-]{43})$/D', $header, $m)
            || abs(time() - (int)$m[1]) > 300 || !self::available()
        ) {
            return false;
        }
        $mac = self::mac([
            'ABTC1', $purpose, self::KID, $m[1], $m[2], 'GET', $site['scheme'], $site['host'],
            $site['id'], $site['base'], $wire, $page, self::BUILD,
        ]);
        return hash_equals($mac, $m[3]);
    }
}
