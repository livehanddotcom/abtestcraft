<?php

declare(strict_types=1);

namespace livehand\abtestcraft\edge;

/**
 * CLI has already sent output. Intercept only edge namespace calls, while an edge case is active.
 * The bundle test substitutes bytes on read so neither the shipped asset nor its manifest is edited.
 */
final class EdgeOutput
{
    public static ?array $cookies = null;
    public static bool $changeBundle = false;
}

function headers_sent(?string &$file = null, ?int &$line = null): bool
{
    return EdgeOutput::$cookies === null ? \headers_sent($file, $line) : false;
}

function setcookie(string $name, string $value, array $options): bool
{
    if (EdgeOutput::$cookies === null) {
        return \setcookie($name, $value, $options);
    }
    EdgeOutput::$cookies[] = [$name, $value, $options];
    return true;
}

function file_get_contents(string $path): string|false
{
    $bytes = \file_get_contents($path);
    return EdgeOutput::$changeBundle && basename($path) === 'worker.mjs' ? $bytes . "\n" : $bytes;
}
