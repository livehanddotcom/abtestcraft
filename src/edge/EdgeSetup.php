<?php

declare(strict_types=1);

namespace livehand\abtestcraft\edge;

use Craft;
use craft\elements\Entry;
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
        // Not one that's switched off: outside of the front end, Craft lists those too unless it's told
        $sites = Craft::$app->getSites()->getAllSiteIds(false);
        $addresses = [];
        foreach (ABTestCraft::getInstance()->tests->getActiveTests() as $test) {
            $page = in_array((int) $test->siteId, $sites, true) ? $test->getControlEntry() : null;
            // One that nobody can open yet says nothing about Cloudflare
            $uri = $page?->getStatus() === Entry::STATUS_LIVE ? $page->uri : null;
            $addresses[] = $uri === null
                ? null
                : EdgeCopies::address((int) $test->siteId, $uri === '__home__' ? '' : $uri);
        }
        foreach ($sites as $siteId) {
            $addresses[] = EdgeCopies::address($siteId, '');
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
        [['id' => $id, 'name' => $name], $phases] = $this->read($host);
        $changes = [];
        foreach ($phases as $phase => [$set, $rules]) {
            $ours = self::ours($phase, $rules);
            // Another site in the zone can have its own name for the session cookie
            $cookies = EdgeRules::cookiesIn(implode(' ', array_column($ours, 'expression')));
            $rule = $phase === self::CACHE ? EdgeRules::cache() : EdgeRules::rewrite($cookies);
            $kept = array_pop($ours);
            foreach ($ours as $extra) {
                $changes[] = static fn(CloudflareApi $api) => $api->deleteRule($id, (string) $set, $extra['id']);
            }
            if ($kept === null) {
                $changes[] = static fn(CloudflareApi $api) => $api->addRule($id, $phase, $set, $rule);
            } elseif ($kept !== end($rules) || !self::isSame($kept, $rule)) {
                // Last, as a later rule about the same thing would win
                $changes[] = static fn(CloudflareApi $api) => $api->replaceRule($id, (string) $set, $kept['id'], $rule);
            }
        }
        $this->make($changes);

        return $name;
    }

    /** Take both rules out of the host's zone, for every site in it. Returns the zone's name. */
    public function disconnect(string $host): string
    {
        [['id' => $id, 'name' => $name], $phases] = $this->read($host);
        $changes = [];
        foreach ($phases as $phase => [$set, $rules]) {
            foreach (self::ours($phase, $rules) as $rule) {
                $changes[] = static fn(CloudflareApi $api) => $api->deleteRule($id, (string) $set, $rule['id']);
            }
        }
        $this->make($changes);

        return $name;
    }

    /**
     * All of the changes or none: one that Cloudflare would refuse (no permission, no room for another rule) comes out
     * in the trial, before the first is made
     *
     * @param list<\Closure(CloudflareApi): void> $changes
     */
    private function make(array $changes): void
    {
        foreach ([$this->api->trial(), $this->api] as $api) {
            foreach ($changes as $change) {
                $change($api);
            }
        }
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
            "Cloudflare shows no active domain for $host. A token’s permissions have to be for that domain. When you "
            . 'sign in, choose the account it’s in.'
        );

        return [$zone, [
            self::REWRITE => $this->api->rules($zone['id'], self::REWRITE),
            self::CACHE => $this->api->rules($zone['id'], self::CACHE),
        ]];
    }

    /**
     * Our rules among a phase's, whoever added them. By what they do: an owner's rule can name our copies too, to
     * leave them alone.
     *
     * @param list<array> $rules
     * @return list<array>
     */
    private static function ours(string $phase, array $rules): array
    {
        // Cloudflare's own form can add brackets and spaces
        $plain = static fn(string $expression) => preg_replace('/[\s()]+/', '', $expression);
        $cache = EdgeRules::cache();

        return array_values(array_filter($rules, static fn(array $rule) => $phase === self::REWRITE
            // Nobody else puts a copy's name in the address
            ? str_contains($rule['action_parameters']['uri']['query']['expression'] ?? '', EdgeRules::PARAM . '=')
            : ($rule['description'] ?? '') === $cache['description']
                || $plain($rule['expression'] ?? '') === $plain($cache['expression'])));
    }

    private static function isSame(array $theirs, array $ours): bool
    {
        // The description is only for people
        unset($ours['description']);

        return array_intersect_key($theirs, $ours) == $ours;
    }
}
