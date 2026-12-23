<?php

declare(strict_types=1);

namespace livehand\abtestcraft\edge;

/**
 * What the edge code sends with PHP's own functions, and what time it thinks it is. On the command line output has
 * started already, so nothing would be sent. Only while a test has called start().
 */
final class EdgeOutput
{
    public static bool $isOn = false;
    /** @var string[] Header lines */
    public static array $headers = [];
    /** @var list<array{name: string, value: string, options: array}> */
    public static array $cookies = [];
    /** What has been printed so far */
    public static string $printed = '';
    /** Seconds the clock is ahead */
    public static int $later = 0;

    public static function start(): void
    {
        self::$isOn = true;
        self::$headers = self::$cookies = [];
        self::$printed = '';
        self::$later = 0;
    }

    public static function stop(): void
    {
        self::$isOn = false;
        self::$later = 0;
    }
}

function time(): int
{
    return \time() + EdgeOutput::$later;
}

function headers_sent(): bool
{
    return EdgeOutput::$isOn ? false : \headers_sent();
}

function ob_get_contents(): string|false
{
    return EdgeOutput::$isOn ? EdgeOutput::$printed : \ob_get_contents();
}

function headers_list(): array
{
    return EdgeOutput::$isOn ? EdgeOutput::$headers : \headers_list();
}

function header(string $line): void
{
    if (EdgeOutput::$isOn) {
        EdgeOutput::$headers[] = $line;
    } else {
        \header($line);
    }
}

function header_remove(string $name): void
{
    if (EdgeOutput::$isOn) {
        EdgeOutput::$headers = array_values(array_filter(
            EdgeOutput::$headers,
            static fn(string $line) => strcasecmp(strtok($line, ':'), $name) !== 0,
        ));
    } else {
        \header_remove($name);
    }
}

function setcookie(string $name, string $value, array $options): bool
{
    if (!EdgeOutput::$isOn) {
        return \setcookie($name, $value, $options);
    }
    EdgeOutput::$cookies[] = ['name' => $name, 'value' => $value, 'options' => $options];

    return true;
}
