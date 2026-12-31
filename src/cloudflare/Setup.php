<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use Craft;
use craft\elements\Entry;
use craft\helpers\App;
use livehand\abtestcraft\ABTestCraft;

/**
 * Connects the sites' hosts: adds the rules (Rules, NewVisitorRules) to their zones, puts them right, or takes them
 * away. The zones' other rules stay as they are.
 *
 * The token is used for this and isn't kept. Only the third rule ever changes, as it lists the tested pages (PageList).
 * Where a token is in the environment, it's renewed whenever it has to be; otherwise by connecting again.
 */
final class Setup
{
    /** The phases of a request, in Cloudflare's own words, that the rules belong to */
    public const REWRITE = 'http_request_transform';
    public const CACHE = 'http_request_cache_settings';
    public const HEADERS = 'http_request_late_transform';

    /** Where a token can be, for a deploy: an environment variable */
    public const TOKEN = 'ABTESTCRAFT_CLOUDFLARE_TOKEN';

    /** What each rule is for (purposeOf()); the third for one host */
    private const RETURNING = 'returning';
    private const COPIES = 'copies';
    private const NEW = 'new ';
    private const QUERY = 'query';

    private const LOCK = 'abtestcraft-cloudflare-rules';
    /** Seconds to wait for it: what somebody else is doing with the rules takes a few */
    private const WAIT = 30;

    public function __construct(private readonly Api $api)
    {
    }

    /** The token in the environment, or '' */
    public static function token(): string
    {
        return trim((string) App::env(self::TOKEN));
    }

    /**
     * The hosts the sites are on, each with an address to check: a page with a running test, or else the home page
     *
     * @return array<string, string>
     */
    public static function hosts(): array
    {
        $sites = Craft::$app->getSites()->getAllSiteIds(false);
        $homePages = array_map(static fn(int $siteId) => Address::ofPage($siteId, ''), $sites);
        $hosts = [];
        foreach ([...self::testedPages(), ...array_filter($homePages)] as $address) {
            $hosts[Address::host($address)] ??= $address;
        }

        return $hosts;
    }

    /** @return string[] The addresses of running tests' own pages */
    private static function testedPages(): array
    {
        // Not on a site that's switched off: outside of the front end, Craft lists those too unless it's told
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

        return array_values(array_unique(array_filter($addresses)));
    }

    /**
     * The rules, by the phase each belongs to
     *
     * @param array<string, string[]> $pages The tested pages' paths (PageList) by host
     * @return array<string, list<array<string, mixed>>>
     */
    public static function rules(array $pages): array
    {
        $numberFor = static fn(string $host) => NewVisitorRules::number($host, $pages[$host]);

        return [
            self::REWRITE => [Rules::rewrite(), ...array_map($numberFor, array_keys($pages))],
            self::CACHE => [Rules::cache()],
            self::HEADERS => [NewVisitorRules::query()],
        ];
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
     * @param \Closure(self, string): array{0: string, 1: string|null} $do Is given a host, and returns its zone's name
     *        and what went wrong although it's done
     * @return array{0: array<string, string>, 1: array<string, string>} By host: the zones it's done in, and what went
     *         wrong
     */
    public static function inEachZone(#[\SensitiveParameter] string $token, \Closure $do): array
    {
        $zones = $problems = [];
        $setup = new self(Craft::createObject(Api::class, [$token]));
        foreach (array_keys(self::hosts()) as $host) {
            try {
                [$zones[$host], $problems[$host]] = $do($setup, $host);
            } catch (CloudflareException $e) {
                $problems[$host] = $e->getMessage();
            }
        }

        return [$zones, array_filter($problems)];
    }

    /**
     * Check a page of each host now. A host that passes is connected, whoever added its rules, and its other tested
     * pages are checked in the background.
     *
     * @param string $token For taking the third rule out again if it does harm
     * @param bool $isAnew Whether what's known about pages that work is out of date too: anything can have changed
     * @param string[]|null $changed Hosts whose rules were just changed, if that's known (Check::runAll())
     * @return array<string, bool> Host => whether it passed
     */
    public static function check(
        #[\SensitiveParameter] string $token = '',
        bool $isAnew = false,
        ?array $changed = null,
    ): array {
        $check = ABTestCraft::getInstance()->cloudflareCheck;
        if ($isAnew) {
            $check->forget();
        }
        $hosts = self::hosts();
        $passed = $check->runAll($hosts, $changed);
        array_map(static fn(string $host) => Connection::begin($host), array_keys(array_filter($passed)));
        // (Not on a host that has just failed: queue())
        foreach (array_diff(self::testedPages(), $hosts) as $address) {
            if (!$check->hasPassed($address)) {
                $check->queue($address);
            }
        }
        foreach ($token === '' ? [] : $hosts as $host => $address) {
            // What an ad adds to a page's address doesn't get here
            if (($check->last($address)['forNew'] ?? null) === Probe::QUERY_LOST) {
                (new self(Craft::createObject(Api::class, [$token])))->unlist($host);
            }
        }

        return $passed;
    }

    /**
     * With a token in the environment: put the list of pages at Cloudflare right, if it isn't
     *
     * @return bool Whether it was changed
     */
    public static function renewList(string $host): bool
    {
        if (self::token() === '' || PageList::isCurrent($host)) {
            return false;
        }
        try {
            [, $problem] = (new self(Craft::createObject(Api::class, [self::token()])))->connect($host);
        } catch (CloudflareException $e) {
            $problem = $e->getMessage();
            Connection::setProblem($host, $problem);
        }
        if ($problem !== null) {
            Craft::warning("Couldn’t renew the rules in Cloudflare for $host. $problem", 'abtestcraft');
        }

        return $problem === null;
    }

    /**
     * Add the rules to the host's zone, or put right the ones that are there
     *
     * @return array{0: string, 1: string|null} The zone's name, and what went wrong with the ones for new visitors: the
     *         others do without them
     */
    public function connect(string $host): array
    {
        $zone = $this->zone($host);
        $this->change($zone['id'], [self::REWRITE, self::CACHE], static function (array $rules) use ($zone): array {
            // Another site in the zone can have its own name for the session cookie
            $cookies = Rules::cookiesIn(implode(' ', array_column(
                self::ours(self::REWRITE, $rules[self::REWRITE][1], self::RETURNING),
                'expression',
            )));

            return [
                ...self::changes($zone['id'], self::REWRITE, $rules, self::RETURNING, Rules::rewrite($cookies)),
                ...self::changes($zone['id'], self::CACHE, $rules, self::COPIES, Rules::cache()),
            ];
        });
        Connection::begin($host);
        try {
            $this->list($zone['id'], $host, PageList::of($host));
        } catch (CloudflareException $e) {
            Connection::setProblem($host, $e->getMessage());

            return [$zone['name'], 'New visitors still get their first page from this server. ' . $e->getMessage()];
        }

        return [$zone['name'], null];
    }

    /** Have new visitors get every page from the server again */
    private function unlist(string $host): void
    {
        try {
            $this->list($this->zone($host)['id'], $host, []);
        } catch (CloudflareException $e) {
            Craft::warning("Couldn’t take the third rule out of Cloudflare: {$e->getMessage()}", 'abtestcraft');
        }
        // (Or it would be put in again)
        Connection::setPages($host, null);
        Connection::setProblem($host, ucfirst(Status::explainForNew(Probe::QUERY_LOST)) . '.');
    }

    /**
     * The rules for new visitors to these pages. The fourth goes in first: with only the third, the site wouldn't know
     * what ads add to a page's address. Without any pages the third is switched off, and stays: it says that this host
     * uses the others (removeRules()).
     *
     * @param string[] $paths
     */
    private function list(string $zone, string $host, array $paths): void
    {
        $this->change($zone, [self::HEADERS, self::REWRITE], static fn(array $rules) => [
            ...self::changes($zone, self::HEADERS, $rules, self::QUERY, NewVisitorRules::query()),
            ...self::changes($zone, self::REWRITE, $rules, self::NEW . $host, NewVisitorRules::number($host, $paths)),
        ]);
        Connection::setPages($host, $paths);
    }

    /**
     * Take the rules out of the host's zone, for all of this install's sites. The ones that every site needs stay if
     * another install is connected there: a live site, say, and this is the one for trying things out.
     *
     * @return array{0: string, 1: null} The zone's name, and whose rules stay there
     */
    public function removeRules(string $host): array
    {
        ['id' => $id, 'name' => $name] = $this->zone($host);
        // (One that doesn't say whose it is has been changed by hand: it's of no use to anybody)
        $own = array_map(static fn(string $of) => self::NEW . $of, ['', $host, ...array_keys(self::hosts())]);
        $theirs = [];
        $remove = static function (array $phases) use ($id, $own, &$theirs): array {
            foreach (self::ours(self::REWRITE, $phases[self::REWRITE][1]) as $rule) {
                $purpose = (string) self::purposeOf(self::REWRITE, $rule);
                if (str_starts_with($purpose, self::NEW) && !in_array($purpose, $own, true)) {
                    $theirs[$purpose] = substr($purpose, strlen(self::NEW));
                }
            }
            $changes = [];
            foreach ($phases as $phase => [$set, $rules]) {
                foreach (self::ours($phase, $rules) as $rule) {
                    if ($theirs === [] || in_array(self::purposeOf($phase, $rule), $own, true)) {
                        $changes[] = static fn(Api $api) => $api->deleteRule($id, (string) $set, $rule['id']);
                    }
                }
            }

            return $changes;
        };
        $this->change($id, [self::REWRITE, self::CACHE, self::HEADERS], $remove);

        return [$theirs === [] ? $name : "$name (apart from those for " . implode(', ', $theirs) . ')', null];
    }

    /**
     * What has to change for a rule to be there, once, as it should be, and after the owner's: a later rule about the
     * same thing would win
     *
     * @param array<string, array{0: string|null, 1: list<array<string, mixed>>}> $phases As change() has them
     * @param array<string, mixed> $rule
     * @return list<\Closure(Api): void>
     */
    private static function changes(string $zone, string $phase, array $phases, string $purpose, array $rule): array
    {
        [$set, $rules] = $phases[$phase];
        $ours = self::ours($phase, $rules, $purpose);
        $kept = array_pop($ours);
        if ($kept === null) {
            return [static fn(Api $api) => $api->addRule($zone, $phase, $set, $rule)];
        }
        $changes = array_map(
            static fn(array $extra) => static fn(Api $api) => $api->deleteRule($zone, (string) $set, $extra['id']),
            $ours,
        );
        $after = array_slice($rules, (int) array_search($kept, $rules, true) + 1);
        if (count(self::ours($phase, $after)) < count($after) || !self::isSame($kept, $rule)) {
            $id = $kept['id'];
            $changes[] = static fn(Api $api) => $api->replaceRule($zone, (string) $set, $id, $rule, $after === []);
        }

        return $changes;
    }

    /**
     * Read the rules, and make the changes that follow from them. One at a time: two administrators who connect at the
     * same moment would both find none there, and add them twice.
     *
     * All of the phases are read before anything is changed: a token that can see only one changes nothing. And all of
     * the changes are made or none: one that Cloudflare would refuse (no permission, no room for another rule) comes
     * out in the trial, before the first is made.
     *
     * @param string[] $phases
     * @param \Closure(array<string, array<mixed>>): list<\Closure(Api): void> $changes Is given the rules by phase, as
     *        Api::rules() has them
     */
    private function change(string $zone, array $phases, \Closure $changes): void
    {
        $mutex = Craft::$app->getMutex();
        if (!$mutex->acquire(self::LOCK, self::WAIT)) {
            throw new CloudflareException(
                'Somebody else is changing ABTestCraft’s rules at Cloudflare right now. Try again in a minute.',
            );
        }
        try {
            $rules = array_map(fn(string $phase) => $this->api->rules($zone, $phase), $phases);
            $needed = $changes(array_combine($phases, $rules));
            foreach ([$this->api->trial(), $this->api] as $api) {
                foreach ($needed as $change) {
                    $change($api);
                }
            }
        } finally {
            $mutex->release(self::LOCK);
        }
    }

    /** @return array{id: string, name: string} The one a host is in */
    private function zone(string $host): array
    {
        $host = (string) preg_replace('/:\d+$/', '', $host);

        return $this->api->zone($host) ?? throw new CloudflareException(
            "Cloudflare shows no active domain for $host. A token’s permissions have to be for that domain. When you "
            . 'sign in, choose the account it’s in.'
        );
    }

    /**
     * Our rules among a phase's, whoever added them
     *
     * @param list<array<string, mixed>> $rules
     * @param string|null $purpose Only those for this
     * @return list<array<string, mixed>>
     */
    private static function ours(string $phase, array $rules, ?string $purpose = null): array
    {
        return array_values(array_filter($rules, static function (array $rule) use ($phase, $purpose): bool {
            $itsPurpose = self::purposeOf($phase, $rule);

            return $itsPurpose !== null && ($purpose === null || $itsPurpose === $purpose);
        }));
    }

    /**
     * What a rule of ours is for, by what it does; null for any other. (An owner's rule can name our copies too, to
     * leave them alone.)
     *
     * @param array<string, mixed> $rule
     */
    private static function purposeOf(string $phase, array $rule): ?string
    {
        // Cloudflare's own form can add brackets and spaces
        $plain = static fn(string $expression) => preg_replace('/[\s()]+/', '', $expression);
        $when = (string) ($rule['expression'] ?? '');
        // Nobody else puts a copy's name in the address
        $query = (string) ($rule['action_parameters']['uri']['query']['expression'] ?? '');
        $isCache = ($rule['description'] ?? '') === Rules::cache()['description']
            || $plain($when) === $plain(Rules::cacheWhen());

        return match (true) {
            $phase === self::CACHE => $isCache ? self::COPIES : null,
            $phase === self::HEADERS => isset($rule['action_parameters']['headers'][NewVisitorRules::QUERY_HEADER])
                ? self::QUERY : null,
            str_contains($query, Rules::COOKIE) => self::RETURNING,
            str_contains($query, Rules::PARAM . '=') => self::NEW . (preg_match(
                '/' . str_replace('HOST', '([^"]+)', preg_quote(NewVisitorRules::ofHost('HOST'), '/')) . '/',
                $when,
                $match,
            ) === 1 ? $match[1] : ''),
            default => null,
        };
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
