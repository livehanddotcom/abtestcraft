<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use craft\web\Request;
use livehand\abtestcraft\services\AssignmentService;

/**
 * Someone who's new to the site, with the number Cloudflare drew for them (NewVisitorRules). It says which version they
 * get, whoever answers: Cloudflare with the copy it has under that number, or the server.
 */
final class FirstVisit
{
    /**
     * How many numbers there are. Four can be shared out as most tests are: 50/50, 75/25, three or four alike. With
     * more there'd be more copies, each asked for less often, and so more often gone.
     */
    public const NUMBERS = 4;

    /** Versions get their visitors from Cloudflare equally often: no further apart than this share of them */
    private const APART = 0.05;

    /** @param string $query What the visitor's own address has after its question mark: nothing, or what an ad added */
    private function __construct(public readonly int $number, public readonly string $query)
    {
    }

    /**
     * What Cloudflare says about this request, or null if that's nothing. A number in the visitor's own address isn't
     * Cloudflare's: everyone who followed the same link would get the same version.
     *
     * Asked once, before anything else reads the request: nothing on the page can depend on it then.
     */
    public static function of(Request $request): ?self
    {
        $query = $request->getHeaders()->get(NewVisitorRules::QUERY_HEADER);
        $request->getHeaders()->remove(NewVisitorRules::QUERY_HEADER);
        unset($_SERVER['HTTP_' . strtoupper(strtr(NewVisitorRules::QUERY_HEADER, '-', '_'))]);
        $name = $_GET[Rules::PARAM] ?? null;
        $isDrawn = is_string($name) && preg_match('/^ra?([0-' . (self::NUMBERS - 1) . '])$/D', $name, $match) === 1
            && is_string($query) && str_starts_with($query, '?') && !str_contains($query, Rules::PARAM)
            && $request->getIsGet() && $_COOKIE === [];

        return $isDrawn ? new self((int) $match[1], substr($query, 1)) : null;
    }

    /**
     * The version this visitor gets, or null if the numbers can't be shared out as the test's visitors are
     *
     * @param array<string, int> $shares Which share of the visitors each version gets
     */
    public function version(array $shares): ?string
    {
        $versions = self::versions($shares);
        if ($versions === [] || $this->isShared($shares)) {
            return $versions[$this->number] ?? null;
        }
        // A number that's left over: drawn, so that the split comes out exactly
        [$all, $counts, $left] = [array_sum($shares), array_count_values($versions), []];
        foreach ($shares as $version => $share) {
            $left[$version] = self::NUMBERS * $share - $counts[$version] * $all;
        }

        return AssignmentService::pickWeighted($left, random_int(1, array_sum($left)));
    }

    /**
     * Whether everyone with this number gets the same version: only then can Cloudflare have a copy for them
     *
     * @param array<string, int> $shares See version()
     */
    public function isShared(array $shares): bool
    {
        return isset(self::versions($shares)[$this->number]);
    }

    /**
     * The version of each number: two and two at 50/50, one each for three alike. None at all if one version's
     * visitors would get theirs from Cloudflare more often than another's: how long a page takes changes what people
     * do on it.
     *
     * @param array<string, int> $shares See version()
     * @return string[] By number. The ones left over aren't in it.
     */
    public static function versions(array $shares): array
    {
        $all = array_sum($shares);
        $versions = $served = [];
        foreach ($shares as $version => $share) {
            $numbers = intdiv(self::NUMBERS * $share, $all);
            $served[] = $numbers * $all / (self::NUMBERS * $share);
            array_push($versions, ...array_fill(0, $numbers, $version));
        }

        return $served !== [] && min($served) > 0 && max($served) - min($served) <= self::APART ? $versions : [];
    }
}
