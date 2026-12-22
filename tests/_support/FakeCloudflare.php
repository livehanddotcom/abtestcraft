<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/** Cloudflare's zones, Workers and routes in memory, answering as the real API did on staging (22 December 2026) */
final class FakeCloudflare
{
    public array $routes = [];
    /** @var array<string, string> Worker name => the upload's body */
    public array $workers = [];
    /** @var list<string> "METHOD path" of each change */
    public array $changes = [];
    public int $requests = 0;
    public bool $forgetsFailOpen = false;
    public int $limit = 1000;
    /** @var \Closure(RequestInterface): ?Response|null Answers instead of the rest when it returns something */
    public ?\Closure $before = null;
    private int $next = 1;
    /** @var array<string, string> Sign-in: code => its challenge */
    public array $codes = [];
    /** @var list<string> Refresh tokens that work, access tokens that work */
    public array $refresh = [];
    public array $access = ['good-token'];
    /** Whether a refresh replaces the refresh token, which ends the previous one */
    public bool $rotates = true;
    /** @var list<array> What the sign-in was asked, in order */
    public array $signIns = [];

    public function __construct(public string $zone = 'edge.test')
    {
    }

    public function client(): Client
    {
        return new Client(['handler' => fn(RequestInterface $request) => Create::promiseFor($this->answer($request))]);
    }

    /** @return list<string> Addresses that point to a Worker (to this one, if named), without the scheme */
    public function patterns(?string $worker = null): array
    {
        $routes = array_filter($this->routes, static fn($route) => $route['script'] !== null
            && ($worker === null || $route['script'] === $worker));
        $patterns = str_replace('https://', '', array_column($routes, 'pattern'));
        sort($patterns);
        return $patterns;
    }

    public function add(string $pattern, ?string $script, bool $open = true): void
    {
        $id = 'r' . $this->next++;
        $this->routes[$id] = ['id' => $id, 'pattern' => $pattern, 'script' => $script, 'request_limit_fail_open' => $open];
    }

    private function answer(RequestInterface $request): Response
    {
        $this->requests++;
        $path = str_replace('/client/v4', '', $request->getUri()->getPath());
        $method = $request->getMethod();
        $early = $this->before ? ($this->before)($request) : null;
        if ($early) {
            return $early;
        }
        if (str_starts_with($path, '/oauth2/')) {
            parse_str((string)$request->getBody(), $fields);
            return $this->signIn(substr($path, 8), $fields);
        }
        if (!in_array(substr($request->getHeaderLine('Authorization'), 7), $this->access, true)) {
            return self::error(403, 9109, 'Invalid access token');
        }
        if ($path === '/zones') {
            parse_str($request->getUri()->getQuery(), $query);
            return self::ok($query['name'] === $this->zone
                ? [['id' => 'z1', 'name' => $this->zone, 'status' => 'active', 'account' => ['id' => 'a1']]] : []);
        }
        if ($method !== 'GET') {
            $this->changes[] = "$method $path";
        }
        if (preg_match('~^/accounts/a1/workers/scripts/([\w-]+)$~', $path, $m)) {
            if ($method === 'PUT') {
                $this->workers[$m[1]] = (string)$request->getBody();
                return self::ok(['id' => $m[1]]);
            }
            if (!isset($this->workers[$m[1]])) {
                return self::error(404, 10007, 'This Worker does not exist on your account.');
            }
            unset($this->workers[$m[1]]);
            $this->routes = array_filter($this->routes, static fn($route) => $route['script'] !== $m[1]);
            return self::ok(null);
        }
        if (preg_match('~^/zones/z1/workers/routes(?:/(\w+))?$~', $path, $m)) {
            $id = $m[1] ?? '';
            if ($method === 'GET') {
                return self::ok(array_values($this->routes));
            }
            if ($method === 'DELETE') {
                unset($this->routes[$id]);
                return self::ok(['id' => $id]);
            }
            $body = json_decode((string)$request->getBody(), true);
            if (!isset($this->workers[$body['script']])) {
                return self::error(400, 10019, 'Cannot configure a route for a Worker which does not exist.');
            }
            if (!$id && count($this->routes) >= $this->limit) {
                return self::error(400, 10021, 'Too many routes.');
            }
            if (!$id && in_array($body['pattern'], array_column($this->routes, 'pattern'), true)) {
                return self::error(409, 10020, 'A route with the same pattern already exists.');
            }
            $id = $id ?: 'r' . $this->next++;
            $open = !$this->forgetsFailOpen && ($body['request_limit_fail_open'] ?? false);
            return self::ok($this->routes[$id] = ['id' => $id, 'request_limit_fail_open' => $open] + $body);
        }
        return self::error(404, 7003, 'No route for that URI');
    }

    private function signIn(string $what, array $fields): Response
    {
        $this->signIns[] = ['what' => $what] + $fields;
        if ($what === 'revoke') {
            $this->refresh = array_values(array_diff($this->refresh, [$fields['token']]));
            return new Response(200);
        }
        $isRefresh = $fields['grant_type'] === 'refresh_token';
        if ($isRefresh) {
            $isRight = in_array($fields['refresh_token'], $this->refresh, true);
        } else {
            $challenge = rtrim(strtr(base64_encode(hash('sha256', $fields['code_verifier'], true)), '+/', '-_'), '=');
            $isRight = ($this->codes[$fields['code']] ?? null) === $challenge;
            unset($this->codes[$fields['code']]);
        }
        if (!$isRight) {
            return new Response(400, [], '{"error":"invalid_grant"}');
        }
        $answer = ['access_token' => 'access-' . $this->next++, 'expires_in' => 3600];
        $this->access = [$answer['access_token']];
        if (!$isRefresh || $this->rotates) {
            $answer['refresh_token'] = 'refresh-' . $this->next++;
            $this->refresh = [$answer['refresh_token']];
        }
        return new Response(200, [], json_encode($answer));
    }

    private static function ok(mixed $result): Response
    {
        return new Response(200, [], json_encode(['success' => true, 'errors' => [], 'result' => $result]));
    }

    public static function error(int $status, int $code, string $message, array $headers = []): Response
    {
        $errors = [['code' => $code, 'message' => $message]];
        return new Response($status, $headers, json_encode(['success' => false, 'errors' => $errors, 'result' => null]));
    }
}
