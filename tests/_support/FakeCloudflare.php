<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/** Cloudflare's zones and their rules in memory, behind the calls its API documents */
final class FakeCloudflare
{
    public const TOKEN = 'a-token-with-the-three-permissions';

    /** @var array<string, list<array>> Phase => its rules in order. A phase that isn't here has no ruleset yet. */
    public array $rules = [];
    /** @var list<string> "METHOD path" of each change */
    public array $changes = [];
    /** @var string[] The same for changes that were only tried (`dry_run=true`) */
    public array $trials = [];
    /** @var string[] Phases the token has no permission for */
    public array $hidden = [];
    /** @var string[] Phases it can read, but not change */
    public array $readOnly = [];
    /** Rules a phase has room for on this zone's plan */
    public int $most = 10;
    /** @var \Closure(RequestInterface): ?Response|null Answers instead when it returns something */
    public ?\Closure $before = null;
    private int $next = 1;
    /** @var string[] Tokens that work */
    public array $tokens = [self::TOKEN];
    /** @var array<string, string> Approvals given at Cloudflare: one-time code => the challenge it was given for */
    public array $codes = [];
    /** @var list<array<string, string>> What the sign-in server was asked, in order */
    public array $signIns = [];

    /** @param array<string, string> $zones Name => status */
    public function __construct(private readonly array $zones = ['example.com' => 'active'])
    {
    }

    public function client(): Client
    {
        return new Client(['handler' => fn(RequestInterface $request) => Create::promiseFor($this->answer($request))]);
    }

    /** Add a rule as its owner would. Returns its ID. */
    public function add(string $phase, array $rule): string
    {
        $id = 'rule' . $this->next++;
        $this->rules[$phase][] = ['id' => $id, 'version' => '1', 'last_updated' => '2026-12-22T00:00:00Z'] + $rule;

        return $id;
    }

    /** @return string[] The IDs of a phase's rules, in order */
    public function ids(string $phase): array
    {
        return array_column($this->rules[$phase] ?? [], 'id');
    }

    /** @return string[] The IDs of those that are switched on: the others don't count towards what a plan allows */
    public function active(string $phase): array
    {
        $isOn = static fn(array $rule) => $rule['enabled'] ?? true;

        return array_column(array_filter($this->rules[$phase] ?? [], $isOn), 'id');
    }

    private function answer(RequestInterface $request): Response
    {
        $early = $this->before ? ($this->before)($request) : null;
        if ($early) {
            return $early;
        }
        if ($request->getUri()->getHost() === 'dash.cloudflare.com') {
            parse_str((string) $request->getBody(), $fields);

            return $this->signIn(basename($request->getUri()->getPath()), $fields);
        }
        if (!in_array(substr($request->getHeaderLine('Authorization'), strlen('Bearer ')), $this->tokens, true)) {
            return self::error(403, 9109, 'Invalid access token');
        }
        $method = $request->getMethod();
        $path = str_replace('/client/v4', '', $request->getUri()->getPath());
        parse_str($request->getUri()->getQuery(), $query);
        if ($path === '/zones') {
            $status = $this->zones[$query['name']] ?? null;

            return self::ok($status ? [['id' => "zone-{$query['name']}", 'name' => $query['name'], 'status' => $status]] : []);
        }
        $body = (array) json_decode((string) $request->getBody(), true);
        $isTrial = ($query['dry_run'] ?? 'false') === 'true';
        if ($method !== 'GET' && $isTrial) {
            $this->trials[] = "$method $path";
        } elseif ($method !== 'GET') {
            $this->changes[] = "$method $path";
        }
        if (preg_match('~^/zones/[^/]+/rulesets(?:/phases/(\w+)/entrypoint|/set-(\w+)/rules(?:/(\w+))?)?$~', $path, $match) !== 1) {
            return self::error(404, 7003, 'Could not route to that path');
        }
        $phase = ($match[1] ?? '') ?: ($match[2] ?? '') ?: ($body['phase'] ?? '');
        if (in_array($phase, [...$this->hidden, ...($method === 'GET' ? [] : $this->readOnly)], true)) {
            return self::error(403, 10000, 'Authentication error');
        }
        $id = $match[3] ?? '';
        $at = array_search($id, $this->ids($phase), true);
        [$rules, $next] = [$this->rules, $this->next];
        $response = $this->run($method, $phase, ($match[2] ?? '') !== '', $id, $at, $body);
        $active = count($this->active($phase));
        if (in_array($method, ['POST', 'PATCH'], true) && $active > $this->most) {
            [$this->rules, $this->next] = [$rules, $next];
            $message = 'exceeded the maximum number of rules in the phase %s: %d out of %d';

            return self::error(400, 50001, sprintf($message, $phase, $active, $this->most));
        }
        if ($isTrial && $response->getStatusCode() === 200) {
            [$this->rules, $this->next] = [$rules, $next];

            return self::ok(null);
        }

        return $response;
    }

    /** OAuth for an app without a secret (RFC 6749, 7009 and 7636) */
    private function signIn(string $what, array $fields): Response
    {
        $this->signIns[] = ['what' => $what] + $fields;
        if ($what === 'revoke') {
            $this->tokens = array_values(array_diff($this->tokens, [$fields['token']]));

            return new Response(200);
        }
        $challenge = $this->codes[$fields['code']] ?? null;
        unset($this->codes[$fields['code']]);
        $answer = rtrim(strtr(base64_encode(hash('sha256', $fields['code_verifier'], true)), '+/', '-_'), '=');
        if ($challenge !== $answer || $fields['grant_type'] !== 'authorization_code') {
            return new Response(400, [], '{"error":"invalid_grant"}');
        }
        $this->tokens[] = $token = 'access.' . bin2hex(random_bytes(16));

        return new Response(200, [], (string) json_encode(['access_token' => $token, 'expires_in' => 3600]));
    }

    private function run(string $method, string $phase, bool $isRule, string $id, int|false $at, array $body): Response
    {
        return match (true) {
            $method === 'GET' && !isset($this->rules[$phase]) => self::error(404, 10003, 'could not find entrypoint ruleset'),
            $method === 'GET' => $this->ruleset($phase),
            $method === 'POST' && !$isRule => $this->create($phase, $body),
            !isset($this->rules[$phase]) || ($id !== '' && $at === false) => self::error(404, 10014, 'could not find rule'),
            $method === 'POST' => $this->append($phase, $body),
            $method === 'PATCH' => $this->change($phase, (int) $at, $body),
            $method === 'DELETE' => $this->delete($phase, (int) $at),
            default => self::error(405, 10000, 'Method not allowed'),
        };
    }

    private function create(string $phase, array $body): Response
    {
        if (isset($this->rules[$phase]) || ($body['kind'] ?? '') !== 'zone') {
            return self::error(400, 20217, 'A similar configuration with rules already exists');
        }
        $this->rules[$phase] = [];
        array_map(fn(array $rule) => $this->add($phase, $rule), $body['rules']);

        return $this->ruleset($phase);
    }

    private function append(string $phase, array $rule): Response
    {
        $this->add($phase, $rule);

        return $this->ruleset($phase);
    }

    private function change(string $phase, int $at, array $rule): Response
    {
        $position = $rule['position'] ?? null;
        unset($rule['position']);
        $rules = $this->rules[$phase];
        // (Its documentation doesn't say so)
        if ($position === ['after' => ''] && $at === array_key_last($rules)) {
            $message = "'' is not a valid value for after because the rule is already at the bottom";

            return self::error(400, 20011, $message);
        }
        $changed = ['id' => $rules[$at]['id']] + $rule;
        $rules[$at] = $changed;
        if ($position === ['after' => '']) {
            unset($rules[$at]);
            $rules[] = $changed;
        }
        $this->rules[$phase] = array_values($rules);

        return $this->ruleset($phase);
    }

    private function delete(string $phase, int $at): Response
    {
        array_splice($this->rules[$phase], $at, 1);

        return $this->ruleset($phase);
    }

    private function ruleset(string $phase): Response
    {
        $set = ['id' => "set-$phase", 'name' => 'default', 'kind' => 'zone', 'phase' => $phase];

        // An empty ruleset has no "rules" at all
        return self::ok($set + ($this->rules[$phase] === [] ? [] : ['rules' => $this->rules[$phase]]));
    }

    private static function ok(mixed $result): Response
    {
        return new Response(200, [], (string) json_encode(['success' => true, 'errors' => [], 'result' => $result]));
    }

    public static function error(int $status, int $code, string $message): Response
    {
        $errors = [['code' => $code, 'message' => $message]];

        return new Response($status, [], (string) json_encode(['success' => false, 'errors' => $errors, 'result' => null]));
    }
}
