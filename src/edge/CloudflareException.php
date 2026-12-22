<?php

declare(strict_types=1);

namespace livehand\abtestcraft\edge;

/** Cloudflare refused or couldn't be reached. The message is safe to show: it never holds the token or the secret. */
final class CloudflareException extends \RuntimeException
{
    public const ROUTE_EXISTS = 10020;
    public const WORKER_MISSING = 10019;
    /** Ours, not Cloudflare's: the connection belongs to another copy of the site */
    public const NOT_THIS_INSTALL = -1;
    /** Ours: there's no token, or Cloudflare ended the access */
    public const NO_ACCESS = -2;

    /** @param bool $isOutOfReach The token can't see what was asked for, or it's gone */
    public function __construct(
        string $message,
        int $code = 0,
        public readonly int $retryAfter = 0,
        public readonly bool $isOutOfReach = false,
    ) {
        parent::__construct($message, $code);
    }
}
