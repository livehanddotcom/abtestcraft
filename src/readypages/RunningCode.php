<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

/**
 * Whether PHP already runs the site's files as they are now. Its OPcache keeps the code it has read. It looks for new
 * files every few seconds (`opcache.revalidate_freq`) or, on many live servers, only when it's started again
 * (`opcache.validate_timestamps` off): a deployment does that last, maybe minutes after it put the new files there.
 * Pages made in between are made by the old code.
 */
final class RunningCode
{
    /** Where the host doesn't tell when PHP was started: by then it was, after new files were put there */
    private const STARTED_AGAIN = 3600;

    /**
     * @param int|null $looksEvery How often PHP looks for new files, in seconds. Null: it doesn't.
     * @param int|null $startedAt When it was started, or its cache emptied. Null: it doesn't tell.
     */
    public function __construct(private readonly ?int $looksEvery, private readonly ?int $startedAt)
    {
    }

    public static function ofThisServer(): self
    {
        $isOn = static fn(string $name): bool => filter_var(ini_get("opcache.$name"), FILTER_VALIDATE_BOOL);
        if (!$isOn('enable')) {
            return new self(0, null);
        }
        // (Starting PHP again doesn't empty the cache it can have in files)
        $canTell = function_exists('opcache_get_status') && !ini_get('opcache.file_cache');
        $status = $canTell ? @opcache_get_status(false) : false;
        $times = $status['opcache_statistics'] ?? null;

        return new self(
            $isOn('validate_timestamps') ? (int) ini_get('opcache.revalidate_freq') : null,
            $times === null ? null : max($times['start_time'], $times['last_restart_time']),
        );
    }

    /**
     * Whether a page was made by these files as they are now
     *
     * @param string[] $files The files it was made from, the packages' too
     * @param float $since When its visitor asked for it, less what servers' clocks may differ by
     * @return bool|null Null: some had only just changed. False: PHP has to be started again first.
     */
    public function isOf(array $files, float $since): ?bool
    {
        clearstatcache();
        $last = $lastOfCode = 0;
        foreach ($files as $file) {
            $changedAt = self::changedAt($file);
            $last = max($last, $changedAt);
            $isPhp = str_ends_with($file, '.php');
            // (Twig has PHP forget a template that changed, if the host allows that)
            if ($this->startedAt === null || $isPhp) {
                // (Code that ran, and isn't there any more: PHP has it from before)
                $isGone = $isPhp && $changedAt === 0 && !@file_exists($file);
                $lastOfCode = $isGone ? PHP_INT_MAX : max($lastOfCode, $changedAt);
            }
        }

        return match (true) {
            $last >= $since => null,
            $this->startedAt !== null && $lastOfCode <= $this->startedAt => true,
            $this->looksEvery !== null => $lastOfCode + $this->looksEvery < $since ? true : null,
            default => $this->startedAt === null && $lastOfCode + self::STARTED_AGAIN < $since,
        };
    }

    /** When a file was put where it is: a copy can have its original's time, and any other */
    private static function changedAt(string $file): int
    {
        // (Windows has the time a file was first put there instead)
        $isWindows = PHP_OS_FAMILY === 'Windows';

        return max((int) @filectime($file), $isWindows ? (int) @filemtime($file) : 0);
    }
}
