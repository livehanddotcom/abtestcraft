<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use Craft;
use GuzzleHttp\ClientInterface;

/** The few calls to Cloudflare's API that adding rules to a zone needs */
final class Api
{
    private const URL = 'https://api.cloudflare.com/client/v4';

    /** What Cloudflare answers with status 400 to something that isn't a token */
    private const MALFORMED = [6003, 6111];

    /** What it says when a plan has no room for another rule */
    private const FULL = '/exceeded the maximum number of rules in the phase (\w+): \d+ out of (\d+)/';
    /** What it calls a phase's rules on its own pages */
    private const NAMES = [
        Setup::REWRITE => 'URL Rewrite Rules',
        Setup::CACHE => 'Cache Rules',
        Setup::HEADERS => 'Request Header Transform Rules',
    ];

    private ClientInterface $http;
    private bool $isTrial = false;

    public function __construct(#[\SensitiveParameter] private readonly string $token, ?ClientInterface $http = null)
    {
        $this->http = $http ?? Craft::createGuzzleClient();
    }

    /** The same calls as a trial: Cloudflare checks each change (permission, limits, the rule) and doesn't make it */
    public function trial(): self
    {
        $trial = clone $this;
        $trial->isTrial = true;

        return $trial;
    }

    /**
     * The zone a host belongs to: its own name, or the nearest domain above it. Null if the token can't see one.
     *
     * @return array{id: string, name: string}|null
     */
    public function zone(string $host): ?array
    {
        $labels = explode('.', $host);
        while (count($labels) >= 2) {
            foreach ($this->call('GET', '/zones?name=' . rawurlencode(implode('.', $labels))) as $zone) {
                if (($zone['status'] ?? '') === 'active') {
                    return ['id' => (string) $zone['id'], 'name' => (string) $zone['name']];
                }
            }
            array_shift($labels);
        }

        return null;
    }

    /**
     * A phase's rules in the order they run, and the ruleset they're in (null if the zone has none yet)
     *
     * @return array{0: string|null, 1: list<array<string, mixed>>}
     */
    public function rules(string $zone, string $phase): array
    {
        $ruleset = $this->call('GET', "/zones/$zone/rulesets/phases/$phase/entrypoint", isMissingFine: true);

        return [$ruleset['id'] ?? null, array_values($ruleset['rules'] ?? [])];
    }

    /**
     * Add a rule after the others. Never by sending the whole list, which would undo a change made meanwhile.
     *
     * @param array<string, mixed> $rule
     */
    public function addRule(string $zone, string $phase, ?string $ruleset, array $rule): void
    {
        if ($ruleset === null) {
            $new = ['name' => 'default', 'kind' => 'zone', 'phase' => $phase, 'rules' => [$rule]];
            $this->call('POST', "/zones/$zone/rulesets", $new);
        } else {
            $this->call('POST', "/zones/$zone/rulesets/$ruleset/rules", $rule);
        }
    }

    /**
     * Replace a rule, and put it after the others
     *
     * @param array<string, mixed> $rule
     * @param bool $isLast Whether that's where it is: Cloudflare refuses to move it there then
     */
    public function replaceRule(string $zone, string $ruleset, string $id, array $rule, bool $isLast): void
    {
        $position = $isLast ? [] : ['position' => ['after' => '']];
        $this->call('PATCH', "/zones/$zone/rulesets/$ruleset/rules/$id", $rule + $position);
    }

    public function deleteRule(string $zone, string $ruleset, string $id): void
    {
        $this->call('DELETE', "/zones/$zone/rulesets/$ruleset/rules/$id", isMissingFine: true);
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<array-key, mixed> The answer's `result`
     */
    private function call(string $method, string $path, ?array $body = null, bool $isMissingFine = false): array
    {
        $path .= $this->isTrial && $method !== 'GET' ? '?dry_run=true' : '';
        try {
            $response = $this->http->request($method, self::URL . $path, [
                'headers' => ['Authorization' => 'Bearer ' . $this->token],
                'http_errors' => false,
                'allow_redirects' => false,
                'timeout' => 20,
                'connect_timeout' => 5,
            ] + ($body === null ? [] : ['json' => $body]));
        } catch (\Throwable) {
            // (Its message can quote the request, token included)
            throw new CloudflareException('Couldn’t reach Cloudflare. Try again in a minute.');
        }
        $status = $response->getStatusCode();
        if ($isMissingFine && $status === 404) {
            return [];
        }
        $data = json_decode((string) $response->getBody(), true);
        if ($status >= 200 && $status < 300 && ($data['success'] ?? $status === 204)) {
            return is_array($data['result'] ?? null) ? $data['result'] : [];
        }
        $code = (int) ($data['errors'][0]['code'] ?? 0);
        $detail = trim(mb_substr((string) ($data['errors'][0]['message'] ?? ''), 0, 300));
        if (in_array($status, [401, 403], true) || in_array($code, self::MALFORMED, true)) {
            throw new CloudflareException(
                'Cloudflare refused this. A token needs Transform Rules: Edit, Cache Rules: Edit and Zone: Read for '
                . 'this site’s domain, and may have expired. When you sign in, it has to be as someone who may change '
                . 'the domain’s rules.'
                . ($detail === '' ? '' : " Cloudflare’s answer: $detail")
            );
        }
        if (preg_match(self::FULL, $detail, $match) === 1) {
            throw new CloudflareException(sprintf(
                'The domain’s plan at Cloudflare allows %d active %s, and there’s no room for another. Switch one off '
                . 'there or delete it, then try again.',
                $match[2],
                self::NAMES[$match[1]] ?? 'rules of a kind',
            ));
        }
        throw new CloudflareException($status === 429
            ? 'Cloudflare is getting too many requests. Try again in a few minutes.'
            : trim("Cloudflare answered $status. $detail"));
    }
}
