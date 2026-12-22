<?php

declare(strict_types=1);

namespace livehand\abtestcraft\edge;

/** Cloudflare refused or couldn't be reached. The message is safe to show: it never holds the token or the secret. */
final class CloudflareException extends \RuntimeException
{
    public const ROUTE_EXISTS = 10020;
    public const WORKER_MISSING = 10019;

    public function __construct(string $message, int $code = 0, public readonly int $retryAfter = 0)
    {
        parent::__construct($message, $code);
    }
}
