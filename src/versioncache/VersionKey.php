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
        return self::compose($decision, $siteId, $uri, $generation, false);
    }

    public static function forEdgeCopy(Decision $decision, int $siteId, string $uri, string $generation): ?self
    {
        return self::compose($decision, $siteId, $uri, $generation, true);
    }

    private static function compose(Decision $decision, int $siteId, string $uri, string $generation, bool $edge): ?self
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
            Decision::IN_TEST => ($edge || $decision->counted) ? $decision->version : null,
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
        return new self($siteId, $test->id, $address . ($query === '' ? '' : '?' . $query), $label);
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
