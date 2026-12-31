<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

use Craft;
use craft\helpers\App;
use craft\helpers\UrlHelper;
use GuzzleHttp\ClientInterface;

/**
 * The rules without a token to paste: an administrator signs in at Cloudflare and approves ABTestCraft (OAuth with
 * PKCE, so the plugin holds no secret). The access is used there and then and given back: nothing is stored.
 *
 * Cloudflare only returns to addresses registered in advance. That's a page on our own site, which asks "Connect
 * Cloudflare to example.com?" and passes the one-time code on. The code is no use without the verifier, which stays in
 * the administrator's session.
 */
final class Login
{
    private const SESSION = 'abtestcraft.cloudflareLogin';
    private const SERVER = 'https://dash.cloudflare.com/oauth2/';
    private const SCOPES = 'zone.read zone-transform-rules.write cache-settings.write';

    /** Our app at Cloudflare. Empty until it's public: then there's no button. */
    private const CLIENT = '';

    /** Our page there, to the letter as our app has it. No slash at the end: the website would redirect that. */
    private const RETURN_PAGE = 'https://abtestcraft.com/connect/cloudflare';

    /** How long an administrator has to approve it, in seconds */
    private const TIME = 600;

    private readonly ClientInterface $http;

    public function __construct(?ClientInterface $http = null)
    {
        $this->http = $http ?? Craft::createGuzzleClient();
    }

    public static function isOffered(): bool
    {
        return self::client() !== '';
    }

    /**
     * Where to send the administrator. What they approve is only accepted in the same session.
     *
     * @param bool $isRemoval Whether it's for removing the rules
     */
    public static function start(bool $isRemoval = false): string
    {
        $config = Craft::$app->getConfig()->getGeneral();
        $back = UrlHelper::cpUrl($config->actionTrigger . '/abtestcraft/cloudflare/connected');
        $problem = match (true) {
            !self::isOffered(), !str_starts_with($back, 'https://') => 'Signing in needs a control panel on https://.',
            // Browsers then leave the session cookie out on the way back
            strcasecmp((string) $config->sameSiteCookieValue, 'Strict') === 0
                => 'Signing in can’t work while sameSiteCookieValue is Strict.',
            default => null,
        };
        if ($problem !== null) {
            throw new CloudflareException("$problem Use a token instead.");
        }
        $verifier = self::encode(random_bytes(48));
        $state = self::encode(json_encode(
            ['to' => $back, 'id' => bin2hex(random_bytes(16))],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ));
        Craft::$app->getSession()->set(self::SESSION, [
            'state' => $state,
            'verifier' => $verifier,
            'time' => time(),
            'user' => Craft::$app->getUser()->getId(),
            'isRemoval' => $isRemoval,
        ]);

        return self::SERVER . 'auth?' . http_build_query([
            'response_type' => 'code',
            'client_id' => self::client(),
            'redirect_uri' => self::returnPage(),
            'scope' => self::SCOPES,
            'state' => $state,
            'code_challenge_method' => 'S256',
            'code_challenge' => self::encode(hash('sha256', $verifier, true)),
        ], encoding_type: PHP_QUERY_RFC3986);
    }

    /**
     * The access they approved, and whether it's for removing the rules. Works once, for the session and the
     * administrator that asked.
     *
     * @return array{0: string, 1: bool}
     */
    public function finish(#[\SensitiveParameter] string $code, string $state): array
    {
        $session = Craft::$app->getSession();
        $asked = $session->get(self::SESSION);
        $session->remove(self::SESSION);
        $isTheirs = is_array($asked) && hash_equals($asked['state'], $state)
            && $asked['time'] >= time() - self::TIME && $asked['user'] === Craft::$app->getUser()->getId();
        if (!$isTheirs) {
            throw new CloudflareException('This approval wasn’t asked for here, or took too long. Start again.');
        }
        $answer = $this->ask('token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => self::returnPage(),
            'code_verifier' => $asked['verifier'],
        ]);
        if (!is_string($answer['access_token'] ?? null)) {
            throw new CloudflareException('Cloudflare didn’t accept the approval. Start again.');
        }

        return [$answer['access_token'], $asked['isRemoval']];
    }

    /** It also ends by itself, and the administrator can end it in Cloudflare */
    public function giveBack(#[\SensitiveParameter] string $token): void
    {
        try {
            $this->ask('revoke', ['token' => $token]);
        } catch (CloudflareException $e) {
            Craft::warning('Couldn’t give the access to Cloudflare back: ' . $e->getMessage(), 'abtestcraft');
        }
    }

    /**
     * @param array<string, string> $fields
     * @return array<string, mixed> The answer, empty if Cloudflare refused what was sent
     */
    private function ask(string $what, #[\SensitiveParameter] array $fields): array
    {
        try {
            $response = $this->http->request('POST', self::SERVER . $what, [
                'form_params' => ['client_id' => self::client()] + $fields,
                'http_errors' => false,
                'allow_redirects' => false,
                'timeout' => 20,
                'connect_timeout' => 5,
            ]);
        } catch (\Throwable) {
            // (Its message can quote the request, code and verifier included)
            throw new CloudflareException('Couldn’t reach Cloudflare. Try again in a minute.');
        }
        $status = $response->getStatusCode();
        if ($status !== 200 && $status !== 400) {
            throw new CloudflareException("Cloudflare’s sign-in answered $status. Try again in a minute.");
        }

        return $status === 200 ? (array) json_decode((string) $response->getBody(), true) : [];
    }

    private static function encode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /** (From the environment while our app is private, for trying it out) */
    private static function client(): string
    {
        return (string) (App::env('ABTESTCRAFT_CLOUDFLARE_CLIENT') ?: self::CLIENT);
    }

    private static function returnPage(): string
    {
        return (string) (App::env('ABTESTCRAFT_CLOUDFLARE_RETURN') ?: self::RETURN_PAGE);
    }
}
