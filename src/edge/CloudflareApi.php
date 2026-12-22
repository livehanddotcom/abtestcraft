<?php

declare(strict_types=1);

namespace livehand\abtestcraft\edge;

use Craft;
use GuzzleHttp\ClientInterface;

/** The few Cloudflare calls that setting up edge delivery needs */
final class CloudflareApi
{
    private const URL = 'https://api.cloudflare.com/client/v4';
    private const MODULE = 'worker.mjs';

    private ClientInterface $http;

    public function __construct(#[\SensitiveParameter] private readonly string $token, ?ClientInterface $http = null)
    {
        $this->http = $http ?? Craft::createGuzzleClient();
    }

    /**
     * The active zone a host belongs to: its own name or the nearest parent domain
     *
     * @return array{id: string, name: string, account: string}|null
     */
    public function zone(string $host): ?array
    {
        $labels = explode('.', $host);
        while (count($labels) >= 2) {
            foreach ($this->call('GET', '/zones?name=' . rawurlencode(implode('.', $labels))) as $zone) {
                if (($zone['status'] ?? '') === 'active' && isset($zone['account']['id'])) {
                    return ['id' => $zone['id'], 'name' => $zone['name'], 'account' => $zone['account']['id']];
                }
            }
            array_shift($labels);
        }
        return null;
    }

    /** @return list<array{id: string, pattern: string, script: ?string, open: bool}> */
    public function routes(string $zone): array
    {
        return array_map(static fn(array $route): array => [
            'id' => (string)$route['id'], 'pattern' => (string)$route['pattern'], 'script' => $route['script'] ?? null,
            'open' => ($route['request_limit_fail_open'] ?? false) === true,
        ], $this->call('GET', "/zones/$zone/workers/routes"));
    }

    /**
     * Add a route, or replace one of ours. HTTPS only, so that a route the owner has for http:// keeps working.
     * When the account's Worker requests for the day run out, a route that doesn't fail open shows visitors a
     * Cloudflare error. The setting isn't in Cloudflare's published schema, so one that didn't take is removed again.
     */
    public function putRoute(string $zone, string $address, string $worker, ?string $id = null): void
    {
        $path = "/zones/$zone/workers/routes";
        $route = $this->call($id ? 'PUT' : 'POST', $id ? "$path/$id" : $path, ['json' => [
            'pattern' => "https://$address", 'script' => $worker, 'request_limit_fail_open' => true,
        ]]);
        if (($route['request_limit_fail_open'] ?? false) !== true) {
            $this->deleteRoute($zone, (string)($route['id'] ?? $id));
            throw new CloudflareException("Cloudflare didn't set the route $address to fail open, so it was removed.");
        }
    }

    public function deleteRoute(string $zone, string $id): void
    {
        $this->call('DELETE', "/zones/$zone/workers/routes/$id", missingIsFine: true);
    }

    /** Create or replace the Worker. Its routes stay as they are. */
    public function putWorker(
        string $account,
        string $name,
        string $code,
        string $date,
        #[\SensitiveParameter] string $secret,
    ): void {
        $metadata = [
            'main_module' => self::MODULE, 'compatibility_date' => $date,
            'bindings' => [['type' => 'secret_text', 'name' => 'ABTC_EDGE_SECRET', 'text' => $secret]],
        ];
        $this->call('PUT', "/accounts/$account/workers/scripts/$name", ['multipart' => [
            [
                'name' => 'metadata', 'contents' => json_encode($metadata, JSON_THROW_ON_ERROR),
                'headers' => ['Content-Type' => 'application/json'],
            ],
            [
                'name' => self::MODULE, 'contents' => $code, 'filename' => self::MODULE,
                'headers' => ['Content-Type' => 'application/javascript+module'],
            ],
        ]]);
    }

    /** Delete the Worker. Cloudflare deletes its routes with it. */
    public function deleteWorker(string $account, string $name): void
    {
        $this->call('DELETE', "/accounts/$account/workers/scripts/$name", missingIsFine: true);
    }

    private function call(string $method, string $path, array $options = [], bool $missingIsFine = false): array
    {
        try {
            $response = $this->http->request($method, self::URL . $path, $options + [
                'headers' => ['Authorization' => 'Bearer ' . $this->token], 'http_errors' => false,
                'timeout' => 20, 'connect_timeout' => 5, 'allow_redirects' => false,
            ]);
        } catch (\Throwable) {
            // (its message can quote the request, token included)
            throw new CloudflareException("Couldn't reach Cloudflare.");
        }
        $status = $response->getStatusCode();
        if ($missingIsFine && $status === 404) {
            return [];
        }
        $data = json_decode((string)$response->getBody(), true);
        if ($status >= 200 && $status < 300 && ($data['success'] ?? $status === 204)) {
            return is_array($data['result'] ?? null) ? $data['result'] : [];
        }
        $error = $data['errors'][0] ?? [];
        $code = (int)($error['code'] ?? 0);
        $detail = mb_substr((string)($error['message'] ?? ''), 0, 200);
        throw match (true) {
            $status === 429 => new CloudflareException(
                'Cloudflare is limiting requests. ABTestCraft will try again.',
                $code,
                max(60, (int)$response->getHeaderLine('Retry-After')),
            ),
            $status === 401 || $status === 403 => new CloudflareException(
                "Cloudflare refused the token ($detail). It needs Workers Scripts: Edit, Workers Routes: Edit and "
                . 'Zone: Read for this domain, and may have expired.',
                $code,
                isOutOfReach: true,
            ),
            default => new CloudflareException(
                "Cloudflare answered $status. $detail",
                $code,
                isOutOfReach: $status === 404,
            ),
        };
    }
}
