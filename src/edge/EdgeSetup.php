<?php

declare(strict_types=1);

namespace livehand\abtestcraft\edge;

use Craft;
use livehand\abtestcraft\ABTestCraft;

/**
 * Adds the two rules to a zone, puts them right, or takes them away. The zone's other rules stay as they are.
 *
 * Rules that never change need no lasting connection: the token is used for this and isn't kept.
 */
final class EdgeSetup
{
    /** The phases of a request, in Cloudflare's own words, that the first and the second rule belong to */
    public const REWRITE = 'http_request_transform';
    public const CACHE = 'http_request_cache_settings';

    public function __construct(private readonly CloudflareApi $api)
    {
    }

    /**
     * The hosts the sites are on, each with an address to check: a page with a running test, or else the home page
     *
     * @return array<string, string>
     */
    public static function hosts(): array
    {
        $addresses = [];
        foreach (ABTestCraft::getInstance()->tests->getActiveTests() as $test) {
            $uri = $test->getControlEntry()?->uri;
            $addresses[] = $uri === null
                ? null
                : EdgeCopies::address((int) $test->siteId, $uri === '__home__' ? '' : $uri);
        }
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $addresses[] = EdgeCopies::address((int) $site->id, '');
        }
        $hosts = [];
        foreach (array_filter($addresses) as $address) {
            $hosts[EdgeCopies::hostOf($address)] ??= $address;
        }

        return $hosts;
    }

    /** Add both rules to the host's zone, or put right the ones that are there. Returns the zone's name. */
    public function connect(string $host): string
    {
        [$zone, $phases] = $this->read($host);
        foreach ($phases as $phase => [$ruleset, $rules]) {
            $ours = array_values(array_filter($rules, self::isOurs(...)));
            // Another site in the zone can have its own name for the session cookie
            $cookies = EdgeRules::cookiesIn(implode(' ', array_column($ours, 'expression')));
            $rule = $phase === self::CACHE ? EdgeRules::cache() : EdgeRules::rewrite($cookies);
            $kept = array_pop($ours);
            foreach ($ours as $extra) {
                $this->api->deleteRule($zone['id'], (string) $ruleset, (string) $extra['id']);
            }
            if ($kept === null) {
                $this->api->addRule($zone['id'], $phase, $ruleset, $rule);
            } elseif ($kept !== end($rules) || !self::isSame($kept, $rule)) {
                // Last, as a later rule about the same thing would win
                $this->api->replaceRule($zone['id'], (string) $ruleset, (string) $kept['id'], $rule);
            }
        }

        return $zone['name'];
    }

    /** Take both rules out of the host's zone, for every site in it. Returns the zone's name. */
    public function disconnect(string $host): string
    {
        [$zone, $phases] = $this->read($host);
        foreach ($phases as [$ruleset, $rules]) {
            foreach (array_filter($rules, self::isOurs(...)) as $rule) {
                $this->api->deleteRule($zone['id'], (string) $ruleset, (string) $rule['id']);
            }
        }

        return $zone['name'];
    }

    /**
     * Both phases before anything is changed: a token that can see only one changes nothing
     *
     * @return array{0: array{id: string, name: string}, 1: array<string, array{0: string|null, 1: list<array>}>}
     */
    private function read(string $host): array
    {
        $host = (string) preg_replace('/:\d+$/', '', $host);
        $zone = $this->api->zone($host) ?? throw new CloudflareException(
            "The token can’t see a Cloudflare zone for $host. Under Zone Resources, it has to include that domain."
        );

        return [$zone, [
            self::REWRITE => $this->api->rules($zone['id'], self::REWRITE),
            self::CACHE => $this->api->rules($zone['id'], self::CACHE),
        ]];
    }

    /** One of the two rules, whoever added it: only they name a copy in the address */
    private static function isOurs(array $rule): bool
    {
        $texts = [$rule['expression'] ?? '', $rule['action_parameters']['uri']['query']['expression'] ?? ''];

        return str_contains(implode(' ', $texts), EdgeRules::PARAM . '=');
    }

    private static function isSame(array $theirs, array $ours): bool
    {
        // The description is only for people
        unset($ours['description']);

        return array_intersect_key($theirs, $ours) == $ours;
    }
}
