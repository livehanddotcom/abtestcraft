<?php

declare(strict_types=1);

namespace livehand\abtestcraft\log;

use Craft;
use yii\log\Logger;
use yii\log\Target;

/**
 * Whether an error was logged, from a moment on until stop(). Craft's logger only has what wasn't written out yet: as a
 * rule that's done when the request ends, but a site can have it done at once (`flushInterval`).
 */
final class LoggedErrors extends Target
{
    private const NAME = 'abtestcraft-errors';

    private bool $isAny = false;

    /** @param float $since As microtime() gives it */
    public function __construct(private readonly float $since)
    {
        parent::__construct();
        $log = Craft::getLogger()->dispatcher;
        if ($log !== null) {
            $log->targets[self::NAME] = $this;
        }
    }

    public function isAny(): bool
    {
        $this->collect(Craft::getLogger()->messages, false);

        return $this->isAny;
    }

    /**
     * @param array<int|string, array<int, mixed>> $messages
     * @param bool $final
     */
    public function collect($messages, $final): void
    {
        foreach ($messages as [, $level, , $time]) {
            $this->isAny = $this->isAny || ($level === Logger::LEVEL_ERROR && $time >= $this->since);
        }
    }

    public function export(): void
    {
    }

    public function stop(): void
    {
        $log = Craft::getLogger()->dispatcher;
        if ($log !== null && ($log->targets[self::NAME] ?? null) === $this) {
            unset($log->targets[self::NAME]);
        }
    }
}
