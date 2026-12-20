<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\Support;

/** Independent wire encoder. Never use the production MAC function to check itself. */
trait EdgeSigning
{
    protected string $key;
    protected string $host = 'edge.test';
    protected string $base = '/fr/';
    protected int $siteId = 7;
    private array $globals;
    private string|false $previous;

    protected function startSigning(): void
    {
        $this->globals = [$_SERVER, $_COOKIE, $_GET, $_POST, $_REQUEST, $_ENV];
        $this->previous = getenv('ABTESTCRAFT_EDGE_SECRET');
        unset($_SERVER['ABTESTCRAFT_EDGE_SECRET'], $_ENV['ABTESTCRAFT_EDGE_SECRET']);
        $this->key = random_bytes(32);
        putenv('ABTESTCRAFT_EDGE_SECRET=' . self::encoded($this->key));
        $_GET = $_POST = $_COOKIE = $_REQUEST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
    }

    protected function stopSigning(): void
    {
        [$_SERVER, $_COOKIE, $_GET, $_POST, $_REQUEST, $_ENV] = $this->globals;
        putenv('ABTESTCRAFT_EDGE_SECRET' . ($this->previous === false ? '' : '=' . $this->previous));
        unset($this->key);
    }

    protected static function encoded(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    protected function mac(array $fields): string
    {
        return self::encoded(hash_hmac('sha256', implode("\n", $fields), $this->key, true));
    }

    protected function signature(string $purpose, string $wire, string $page = '-', int $offset = 0,
        string $build = 'abtc1.1', string $kid = '1', string $scheme = 'https'): string
    {
        $at = time() + $offset;
        $nonce = self::encoded(random_bytes(16));
        $proof = $this->mac(['ABTC1', $purpose, $kid, $at, $nonce, 'GET', $scheme, $this->host,
            $this->siteId, $this->base, $wire, $page, $build]);
        return "1.$kid.$at.$nonce.$proof";
    }
}
