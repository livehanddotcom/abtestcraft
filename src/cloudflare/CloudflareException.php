<?php

declare(strict_types=1);

namespace livehand\abtestcraft\cloudflare;

/** Cloudflare refused, or couldn't be reached. The message is safe to show: it never holds the token. */
final class CloudflareException extends \RuntimeException
{
}
