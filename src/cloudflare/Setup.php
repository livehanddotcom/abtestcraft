<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use Craft;
use craft\elements\Entry;
use livehand\abtestcraft\ABTestCraft;

/**
 * Connects the sites' hosts: adds the two rules (Rules) to their zones, puts them right, or takes them away. The zones'
 * other rules stay as they are.
 *
 * Rules that never change need no lasting connection: the token is used for this and isn't kept.
 */
final class Setup
{
    /** The phases of a request, in Cloudflare's own words, that the first and the second rule belong to */
    public const REWRITE = 'http_request_transform';
    public const CACHE = 'http_request_cache_settings';

    public function __construct(private readonly Api $api)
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
                : Address::ofPage((int) $test->siteId, $uri === Entry::HOMEPAGE_URI ? '' : $uri);
        }
        foreach ($sites as $siteId) {
            $addresses[] = Address::ofPage($siteId, '');
        }
        $hosts = [];
        foreach (array_filter($addresses) as $address) {
            $hosts[Address::host($address)] ??= $address;
        }

        return $hosts;
    }

    /** Copies are made of ready pages: has those kept, if it can be switched on here. Whether they are now. */
    public static function keepPagesReady(): bool
    {
        $settings = ABTestCraft::getInstance()->getSettings();
        $isOpen = Craft::$app->getConfig()->getGeneral()->allowAdminChanges;
        if (!$settings->versionCache && $isOpen && !$settings->isSetInConfigFile('versionCache')) {
            // (Craft's savePluginSettings() saves the settings it's given and drops the others)
            Craft::$app->getProjectConfig()->set(
                'plugins.abtestcraft.settings.versionCache',
                true,
                'Keep tested pages ready, for Cloudflare',
            );
            $settings->versionCache = true;
        }

        return $settings->versionCache;
    }

    /**
     * Do something in the zone of each host
     *
     * @param \Closure(self, string): string $do Is given a host, and returns its zone's name
     * @return array{0: array<string, string>, 1: array<string, string>} By host: the zones it's done in, and what went
     *         wrong
     */
    public static function inEachZone(#[\SensitiveParameter] string $token, \Closure $do): array
    {
        $zones = $problems = [];
        $setup = new self(Craft::createObject(Api::class, [$token]));
        foreach (array_keys(self::hosts()) as $host) {
            try {
                $zones[$host] = $do($setup, $host);
            } catch (CloudflareException $e) {
                $problems[$host] = $e->getMessage();
            }
        }

        return [$zones, $problems];
    }

    /**
     * Check a page of each host now. A host that passes is connected, whoever added its rules.
     *
     * @return array<string, bool> Host => whether it passed
     */
    public static function check(): array
    {
        $passed = ABTestCraft::getInstance()->cloudflareCheck->runAll(self::hosts());
        array_map(static fn(string $host) => Connection::begin($host), array_keys(array_filter($passed)));

        return $passed;
    }

    /** Add both rules to the host's zone, or put right the ones that are there. Returns the zone's name. */
    public function connect(string $host): string
    {
        [['id' => $id, 'name' => $name], $phases] = $this->read($host);
        $changes = [];
        foreach ($phases as $phase => [$set, $rules]) {
            $ours = self::ours($phase, $rules);
            // Another site in the zone can have its own name for the session cookie
            $cookies = Rules::cookiesIn(implode(' ', array_column($ours, 'expression')));
            $rule = $phase === self::CACHE ? Rules::cache() : Rules::rewrite($cookies);
            $kept = array_pop($ours);
            foreach ($ours as $extra) {
                $changes[] = static fn(Api $api) => $api->deleteRule($id, (string) $set, $extra['id']);
            }
            if ($kept === null) {
                $changes[] = static fn(Api $api) => $api->addRule($id, $phase, $set, $rule);
            } elseif ($kept !== end($rules) || !self::isSame($kept, $rule)) {
                // Last, as a later rule about the same thing would win
                $changes[] = static fn(Api $api) => $api->replaceRule($id, (string) $set, $kept['id'], $rule);
            }
        }
        $this->make($changes);
        Connection::begin($host);

        return $name;
    }

    /** Take both rules out of the host's zone, for every site in it. Returns the zone's name. */
    public function removeRules(string $host): string
    {
        [['id' => $id, 'name' => $name], $phases] = $this->read($host);
        $changes = [];
        foreach ($phases as $phase => [$set, $rules]) {
            foreach (self::ours($phase, $rules) as $rule) {
                $changes[] = static fn(Api $api) => $api->deleteRule($id, (string) $set, $rule['id']);
            }
        }
        $this->make($changes);

        return $name;
    }

    /**
     * All of the changes or none: one that Cloudflare would refuse (no permission, no room for another rule) comes out
     * in the trial, before the first is made
     *
     * @param list<\Closure(Api): void> $changes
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
     * @return array{
     *     0: array{id: string, name: string}, 1: array<string, array{0: string|null, 1: list<array<string, mixed>>}>
     * }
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
     * @param list<array<string, mixed>> $rules
     * @return list<array<string, mixed>>
     */
    private static function ours(string $phase, array $rules): array
    {
        // Cloudflare's own form can add brackets and spaces
        $plain = static fn(string $expression) => preg_replace('/[\s()]+/', '', $expression);
        $cache = Rules::cache();

        return array_values(array_filter($rules, static fn(array $rule) => $phase === self::REWRITE
            // Nobody else puts a copy's name in the address
            ? str_contains($rule['action_parameters']['uri']['query']['expression'] ?? '', Rules::PARAM . '=')
            : ($rule['description'] ?? '') === $cache['description']
                || $plain($rule['expression'] ?? '') === $plain($cache['expression'])));
    }

    /**
     * @param array<string, mixed> $theirs
     * @param array<string, mixed> $ours
     */
    private static function isSame(array $theirs, array $ours): bool
    {
        // The description is only for people
        unset($ours['description']);

        return array_intersect_key($theirs, $ours) == $ours;
    }
}
