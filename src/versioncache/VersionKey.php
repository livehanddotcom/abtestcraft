<?php

declare(strict_types=1);

namespace livehand\abtestcraft\versioncache;

use livehand\abtestcraft\models\Decision;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use putyourlightson\blitz\models\SiteUriModel;

final readonly class VersionKey
{
    public const PREFIX = '__abtestcraft-';

    private function __construct(
        public int $siteId,
        public int $testId,
        public string $uri,
        public string $label,
    ) {
    }

    public static function fromDecision(Decision $decision, int $siteId, string $uri, string $generation): ?self
    {
        $test = $decision->test;
        if (
            !$test || !$test->isRunning() || !$test->id || $test->siteId !== $siteId
            || $decision->previewLink !== null || $decision->isFramePrefetch || $decision->isFormAnswer
            || $decision->varyByDevice || self::reserved($uri) || !preg_match('/^[a-f0-9]{32}$/D', $generation)
        ) {
            return null;
        }
        $label = match ($decision->kind) {
            Decision::IN_TEST => $decision->counted ? $decision->version : null,
            Decision::EXCLUDED, Decision::NOT_JOINING, Decision::SWITCHED_OFF => 'control-u',
            default => null,
        };
        if (
            $label === null || ($label !== 'control-u' && (
                ($label !== Test::VARIANT_CONTROL && !Variant::isVariantKey($label)) || !$test->isVersionActive($label)
            )) || ($decision->kind === Decision::IN_TEST && $label === 'control-u')
        ) {
            return null;
        }

        return self::forVersion($test, $label, $uri, $generation);
    }

    /** Where a version of one of a running test's pages is stored, as the test was last saved */
    public static function forVersion(Test $test, string $label, string $uri, string $generation): ?self
    {
        // AssignmentService::getTestCode(), including the code length of existing cookies.
        $code = substr(str_replace('-', '', strtolower((string)$test->uid)), 0, 12);
        // Every save of a test or of its variants, split or goals moves its update time, hooks or not: a test
        // changed while the switch was off in a config file still gets new addresses once it's back on.
        $saved = $test->dateUpdated?->getTimestamp();
        if (!preg_match('/^[0-9a-f]{12}$/D', $code) || !$saved) {
            return null;
        }
        [$path, $query] = array_pad(explode('?', $uri, 2), 2, '');
        $prefix = $path === '' ? '' : rtrim($path, '/') . '/';
        $address = $prefix . self::PREFIX . "{$test->id}-$label-$code-g$generation-" . dechex($saved);
        return new self((int)$test->siteId, (int)$test->id, $address . ($query === '' ? '' : '?' . $query), $label);
    }

    /** The page's own URI, from where a version of it is stored ('' for the home page). Null for any other URI. */
    public static function pageOf(string $uri): ?string
    {
        $isStored = preg_match('~^(?:([^?]*)/)?' . self::PREFIX . '\d+-[^/?]+$~D', $uri, $match) === 1;

        return $isStored ? $match[1] ?? '' : null;
    }

    public static function reserved(string $uri): bool
    {
        $path = explode('?', $uri, 2)[0];
        return str_contains(strtolower(rawurldecode(rawurldecode($path))), self::PREFIX);
    }

    public function model(): SiteUriModel
    {
        return new SiteUriModel(['siteId' => $this->siteId, 'uri' => $this->uri]);
    }

    public function matches(object $uri): bool
    {
        return $uri->siteId === $this->siteId && $uri->uri === $this->uri;
    }

    public static function tag(int $testId): string
    {
        return 'abtc-test-' . $testId;
    }
}
