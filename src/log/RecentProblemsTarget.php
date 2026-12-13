<?php

declare(strict_types=1);

namespace livehand\abtestcraft\log;

use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\services\DiagnosticsService;
use yii\helpers\Json;
use yii\log\Logger;
use yii\log\Target;

/**
 * Keeps the plugin's last warnings and errors in its state table, so "Copy
 * diagnostics" can include them on any host (Craft Cloud and other container
 * hosts send logs to stdout, where the plugin can't read them back).
 */
class RecentProblemsTarget extends Target
{
    public const STATE_KEY = 'recentProblems';

    /** How many to keep */
    public const LIMIT = 50;

    /** Longest message kept */
    private const MAX_LENGTH = 600;

    /** Set while saving, so a problem saving them isn't logged into itself */
    private static bool $saving = false;

    public function init(): void
    {
        parent::init();
        $this->setLevels(['error', 'warning']);
        $this->categories = ['abtestcraft', 'abtestcraft*', 'livehand\\abtestcraft\\*'];
        $this->logVars = [];
        // Save at the end of the request, not for every message
        $this->exportInterval = 1000;
    }

    public function export(): void
    {
        if (self::$saving || $this->messages === []) {
            return;
        }

        self::$saving = true;
        try {
            $state = ABTestCraft::getInstance()?->state;
            if ($state === null) {
                return;
            }
            // The logger flushes at any point, usually inside someone else's transaction (an entry or order save):
            // the write runs in a savepoint, so a failure can't abort that transaction on Postgres (R14-F3)
            FailOpen::run('saving the plugin\'s recent problems', fn() => $this->save($state));
        } catch (\Throwable) {
            // Logging must never break the request (the database may be the problem)
        } finally {
            self::$saving = false;
        }
    }

    private function save(\livehand\abtestcraft\services\StateService $state): void
    {
        // Read or fail: when the read times out (the plugin's tables are locked), writing would replace the
        // problems kept so far with only this request's, losing the ones that explain the outage (R15-F2)
        $kept = self::decode(ABTestCraft::getInstance()?->state->get(self::STATE_KEY));
        foreach ($this->messages as [$text, $level, $category, $timestamp]) {
            if (!is_string($text)) {
                $text = $text instanceof \Throwable ? $text->getMessage() : Json::encode($text);
            }
            $problem = [
                'time' => gmdate('Y-m-d H:i:s', (int) $timestamp) . ' UTC',
                'level' => Logger::getLevelName($level),
                'category' => (string) $category,
                // Masked before shortening, so a cut can't leave part of an address
                'message' => mb_substr(
                    DiagnosticsService::maskSecrets(DiagnosticsService::maskVisitorIds(
                        DiagnosticsService::maskEmailAddresses(DiagnosticsService::maskIpAddresses(trim($text)))
                    )),
                    0,
                    self::MAX_LENGTH
                ),
            ];
            // The same one again (a setting that isn't valid is logged on every request) takes its earlier place, or
            // it pushed all the others out
            $kept = array_filter($kept, fn(array $other) => ($other['message'] ?? null) !== $problem['message']);
            $kept[] = $problem;
        }
        $state->set(self::STATE_KEY, Json::encode(array_slice($kept, -self::LIMIT)));
    }

    /**
     * The kept problems, oldest first
     *
     * @return array<int, array{time: string, level: string, category: string, message: string}>
     */
    public static function read(): array
    {
        try {
            return self::decode(ABTestCraft::getInstance()?->state->get(self::STATE_KEY));
        } catch (\Throwable) {
            return [];
        }
    }

    private static function decode(?string $json): array
    {
        try {
            $kept = $json ? Json::decode($json) : [];
        } catch (\Throwable) {
            return [];
        }

        return is_array($kept) ? array_values($kept) : [];
    }
}
