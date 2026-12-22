<?php

declare(strict_types=1);

namespace livehand\abtestcraft\edge;

use Craft;
use craft\helpers\App;
use craft\helpers\UrlHelper;
use GuzzleHttp\ClientInterface;
use livehand\abtestcraft\ABTestCraft;

/**
 * "Connect to Cloudflare" without a token: an administrator approves ABTestCraft at Cloudflare (OAuth with PKCE, so the
 * plugin holds no client secret).
 *
 * Cloudflare only returns to addresses registered in advance. That's a page on our own site, which asks "Connect
 * Cloudflare to example.com?" and passes the one-time code on. The code is no use without the verifier, which stays in
 * the administrator's session.
 */
final class CloudflareLogin
{
    public const STATE_KEY = 'cloudflareLogin';
    private const SESSION_KEY = 'abtestcraft.cloudflareLogin';
    private const SERVER = 'https://dash.cloudflare.com/oauth2/';
    private const SCOPES = 'workers-scripts.write workers-routes.write zone.read offline_access';
    /** Our app at Cloudflare. Empty until it's public: then there's no button, only the token. */
    private const CLIENT = '';
    private const RETURN_PAGE = 'https://abtestcraft.com/connect/cloudflare/';
    /** How long an administrator has to approve it */
    private const TIME = 600;

    private ClientInterface $http;
    /** A new sign-in, not kept until it's known to reach this site's domain */
    private ?array $new = null;
    /** Looked up once in a page view. A queue runner lives longer, so it looks each time. */
    private static ?bool $exists = null;

    public function __construct(?ClientInterface $http = null)
    {
        $this->http = $http ?? Craft::createGuzzleClient();
    }

    private static function client(): string
    {
        return (string)(App::env('ABTESTCRAFT_CLOUDFLARE_CLIENT') ?: self::CLIENT);
    }

    private static function returnPage(): string
    {
        return (string)(App::env('ABTESTCRAFT_CLOUDFLARE_RETURN') ?: self::RETURN_PAGE);
    }

    public static function isOffered(): bool
    {
        return self::client() !== '';
    }

    /** Whether this install was connected this way, even if Cloudflare has ended the access since */
    public static function exists(): bool
    {
        if (self::$exists === null || Craft::$app->getRequest()->getIsConsoleRequest()) {
            self::$exists = ABTestCraft::getInstance()->state->get(self::STATE_KEY) !== null;
        }
        return self::$exists;
    }

    /** Where to send the administrator. The answer is only accepted in the same session. */
    public static function start(): string
    {
        $config = Craft::$app->getConfig()->getGeneral();
        $back = UrlHelper::cpUrl($config->actionTrigger . '/abtestcraft/edge/connected');
        if (!self::isOffered() || !str_starts_with($back, 'https://')) {
            throw new CloudflareException('Connecting this way needs a control panel on HTTPS.');
        }
        if (strcasecmp((string)$config->sameSiteCookieValue, 'Strict') === 0) {
            // Browsers then leave out the session on the way back
            throw new CloudflareException('Connecting this way doesn\'t work while sameSiteCookieValue is Strict. '
                . 'Use a token.');
        }
        $verifier = EdgeProtocol::encode(random_bytes(48));
        $state = EdgeProtocol::encode(json_encode(
            ['to' => $back, 'id' => bin2hex(random_bytes(16))],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
        ));
        Craft::$app->getSession()->set(self::SESSION_KEY, [
            'state' => $state, 'verifier' => $verifier, 'at' => time(), 'user' => Craft::$app->getUser()->getId(),
        ]);
        return self::SERVER . 'auth?' . http_build_query([
            'response_type' => 'code', 'client_id' => self::client(), 'redirect_uri' => self::returnPage(),
            'scope' => self::SCOPES, 'state' => $state, 'code_challenge_method' => 'S256',
            'code_challenge' => EdgeProtocol::encode(hash('sha256', $verifier, true)),
        ], encoding_type: PHP_QUERY_RFC3986);
    }

    /**
     * The verifier for the approval that came back. Works once, for the session and administrator that asked.
     */
    public static function verifier(string $state): string
    {
        $session = Craft::$app->getSession();
        $asked = $session->get(self::SESSION_KEY);
        $session->remove(self::SESSION_KEY);
        if (
            !is_array($asked) || $state === '' || !hash_equals($asked['state'], $state)
            || $asked['at'] < time() - self::TIME || $asked['user'] !== Craft::$app->getUser()->getId()
        ) {
            throw new CloudflareException('This approval wasn\'t asked for here, or took too long. Start again.');
        }
        return $asked['verifier'];
    }

    /** Trade the approval for access. It isn't kept until save(). Only on the live site: see EdgeSync. */
    public function finish(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier): void
    {
        $answer = $this->ask('token', [
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::returnPage(),
            'code_verifier' => $verifier,
        ]);
        if (!isset($answer['access_token'])) {
            throw new CloudflareException('Cloudflare didn\'t accept the approval. Start again.');
        }
        $this->new = self::login($answer);
    }

    public function save(): void
    {
        if ($this->new) {
            self::write($this->new);
            $this->new = null;
        }
    }

    /** Give up a new sign-in, and leave the kept one as it is */
    public function discard(): void
    {
        $login = $this->new;
        $this->new = null;
        if ($login) {
            $this->end($login);
        }
    }

    /**
     * An access token that still works, renewed first if it's about to end. A renewal can end the previous one, so
     * only the live site may ask, one process at a time: EdgeSync proves the first and holds a lock for the second.
     */
    public function token(): string
    {
        if ($this->new) {
            return $this->new['access'];
        }
        $login = self::read();
        if (($login['until'] ?? 0) > time() + 60) {
            return $login['access'];
        }
        if (empty($login['refresh'])) {
            throw self::ended();
        }
        $answer = $this->ask('token', ['grant_type' => 'refresh_token', 'refresh_token' => $login['refresh']]);
        if (!isset($answer['access_token'])) {
            // Another process can have renewed it a moment ago: Craft's lock isn't always shared by web and console
            $now = self::read();
            if (($now['refresh'] ?? '') !== $login['refresh'] && ($now['until'] ?? 0) > time() + 60) {
                return $now['access'];
            }
            // Refused for good. Kept without its keys, so the Worker and the site still share a secret.
            self::write(['ended' => time()]);
            throw self::ended();
        }
        $login = self::login($answer, $login['refresh']);
        self::write($login);
        return $login['access'];
    }

    /** End the access at Cloudflare. Leaves the kept copy: forget() removes that. */
    public function revoke(): void
    {
        $this->end(self::read());
    }

    private function end(#[\SensitiveParameter] array $login): void
    {
        $key = ($login['refresh'] ?? '') ?: ($login['access'] ?? '');
        if ($key) {
            try {
                $this->ask('revoke', ['token' => $key]);
            } catch (CloudflareException) {
                // It can also be removed in Cloudflare
            }
        }
    }

    public static function forget(): void
    {
        ABTestCraft::getInstance()->state->delete(self::STATE_KEY);
        self::$exists = null;
    }

    private static function ended(): CloudflareException
    {
        return new CloudflareException(
            'Cloudflare ended the access. Connect again on the settings page.',
            CloudflareException::NO_ACCESS,
            isOutOfReach: true,
        );
    }

    /** @return array{access: string, until: int, refresh: string} */
    private static function login(
        #[\SensitiveParameter] array $answer,
        #[\SensitiveParameter] string $refresh = '',
    ): array {
        return [
            'access' => (string)$answer['access_token'], 'until' => time() + (int)($answer['expires_in'] ?? 0),
            'refresh' => (string)($answer['refresh_token'] ?? $refresh),
        ];
    }

    private static function key(): string
    {
        return (string)Craft::$app->getConfig()->getGeneral()->securityKey;
    }

    private static function read(): array
    {
        $value = base64_decode((string)ABTestCraft::getInstance()->state->get(self::STATE_KEY), true);
        $plain = $value ? Craft::$app->getSecurity()->decryptByKey($value, self::key(), self::STATE_KEY) : false;
        // (unreadable after the security key changed)
        return $plain ? (array)json_decode($plain, true) : [];
    }

    private static function write(#[\SensitiveParameter] array $login): void
    {
        $plain = json_encode($login, JSON_THROW_ON_ERROR);
        ABTestCraft::getInstance()->state->set(
            self::STATE_KEY,
            base64_encode(Craft::$app->getSecurity()->encryptByKey($plain, self::key(), self::STATE_KEY))
        );
        self::$exists = null;
    }

    /** @return array The answer, empty if Cloudflare refused what was sent */
    private function ask(string $what, #[\SensitiveParameter] array $fields): array
    {
        try {
            $response = $this->http->request('POST', self::SERVER . $what, [
                'form_params' => ['client_id' => self::client()] + $fields, 'http_errors' => false,
                'timeout' => 20, 'connect_timeout' => 5, 'allow_redirects' => false,
            ]);
            $status = $response->getStatusCode();
            $answer = json_decode((string)$response->getBody(), true);
        } catch (\Throwable) {
            // (its message can quote the request, keys included)
            throw new CloudflareException("Couldn't reach Cloudflare.");
        }
        if ($status === 200) {
            return is_array($answer) ? $answer : [];
        }
        if ($status === 400 && ($answer['error'] ?? '') === 'invalid_grant') {
            return [];
        }
        // Anything else may pass, so the access is kept
        throw new CloudflareException("Cloudflare's sign-in answered $status.", 0, $status === 429 ? 300 : 0);
    }
}
