<?php

declare(strict_types=1);

namespace livehand\abtestcraft\console\controllers;

use craft\console\Controller;
use craft\helpers\App;
use craft\helpers\Console;
use craft\helpers\Json;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\Connection;
use livehand\abtestcraft\cloudflare\Rules;
use livehand\abtestcraft\cloudflare\Setup;
use livehand\abtestcraft\cloudflare\Status;
use yii\console\ExitCode;

/**
 * Lets Cloudflare hand out copies of tested pages: adds its two rules, and checks whether they work
 */
class CloudflareController extends Controller
{
    /** Where the token can be, for a deploy. Otherwise it's asked for. */
    private const TOKEN = 'ABTESTCRAFT_CLOUDFLARE_TOKEN';

    /** @var bool Show the rules as JSON, the way Cloudflare's API and Terraform take them */
    public bool $json = false;

    public $defaultAction = 'check';

    public function options($actionID): array
    {
        return $actionID === 'rules' ? [...parent::options($actionID), 'json'] : parent::options($actionID);
    }

    /**
     * Checks whether Cloudflare keeps the copies of tested pages, and keeps their versions apart
     *
     * If it does, the site's visitors get them, whoever added the rules.
     */
    public function actionCheck(): int
    {
        $passed = Setup::check();
        foreach (Status::ofHosts() as $host => $status) {
            $isPassed = $passed[$host] ?? false;
            $this->stdout("$host: ", Console::BOLD);
            $this->stdout($status['text'] . "\n", $isPassed ? Console::FG_GREEN : Console::FG_RED);
        }
        if ($passed === []) {
            $this->stderr("None of the sites has a base URL with its own host, like https://example.com/.\n");
        }
        if (in_array(true, $passed, true) && !Setup::keepPagesReady()) {
            $this->stdout('Now switch on "Keep tested pages ready" (versionCache) where settings can be changed, and '
                . "deploy that.\n", Console::FG_YELLOW);
        }

        return $passed === [] || in_array(false, $passed, true) ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }

    /**
     * Adds the two rules to the sites' zones in Cloudflare with an API token, or puts them right, and checks them
     *
     * The token is used for this and isn't kept. It's read from ABTESTCRAFT_CLOUDFLARE_TOKEN, or asked for, and needs
     * Transform Rules: Edit, Cache Rules: Edit and Zone: Read for the sites' domains.
     */
    public function actionConnect(): int
    {
        $token = $this->token('Cloudflare API token:');
        if ($token === '') {
            $this->stderr('Set ' . self::TOKEN . " to a Cloudflare API token first.\n", Console::FG_RED);

            return ExitCode::UNSPECIFIED_ERROR;
        }
        $isDone = $this->inEachZone(
            $token,
            static fn(Setup $setup, string $host) => $setup->connect($host),
            'The two rules are in',
        );

        return $isDone ? $this->actionCheck() : ExitCode::UNSPECIFIED_ERROR;
    }

    /**
     * Has every page come from this server again, and removes the two rules from Cloudflare if there's a token
     */
    public function actionDisconnect(): int
    {
        array_map(static fn(string $host) => Connection::end($host), array_keys(Setup::hosts()));
        ABTestCraft::getInstance()->cloudflareCheck->forget();
        $this->stdout("Disconnected: every page comes from this server again.\n");
        $token = $this->token('Cloudflare API token, to remove the two rules there too (they do nothing now):');
        if ($token === '') {
            return ExitCode::OK;
        }
        $isDone = $this->inEachZone(
            $token,
            static fn(Setup $setup, string $host) => $setup->removeRules($host),
            'The two rules are gone from',
        );

        return $isDone ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
    }

    /**
     * Shows the two rules, to add them by hand. Then run abtestcraft/cloudflare/check.
     */
    public function actionRules(): int
    {
        if ($this->json) {
            // By the phase each belongs to
            $this->stdout(Json::encode([
                Setup::REWRITE => Rules::rewrite(),
                Setup::CACHE => Rules::cache(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

            return ExitCode::OK;
        }
        $this->stdout("1. Rules > Overview > Create rule > URL Rewrite Rule\n", Console::BOLD);
        $this->stdout("Custom filter expression > Edit expression:\n\n" . Rules::rewriteWhen() . "\n\n");
        $this->stdout("Path: Preserve. Query: Rewrite to > Dynamic:\n\n" . Rules::rewriteTo() . "\n\n");
        $this->stdout("2. Caching > Cache Rules > Create rule\n", Console::BOLD);
        $this->stdout("Custom filter expression > Edit expression:\n\n" . Rules::cacheWhen() . "\n\n");
        $this->stdout("Cache eligibility: Eligible for cache\n");
        $this->stdout("Edge TTL: Use cache control-header if present, bypass cache if not\n");
        $this->stdout("Browser TTL: Respect origin\nPlace at: Last\n");

        return ExitCode::OK;
    }

    private function token(string $question): string
    {
        $token = trim((string) App::env(self::TOKEN));

        return $token === '' && $this->interactive
            ? trim($this->passwordPrompt(['label' => $question, 'required' => false, 'confirm' => false]))
            : $token;
    }

    /** @param \Closure(Setup, string): string $do See Setup::inEachZone() */
    private function inEachZone(#[\SensitiveParameter] string $token, \Closure $do, string $done): bool
    {
        [$zones, $problems] = Setup::inEachZone($token, $do);
        foreach ($zones + $problems as $host => $zone) {
            $this->stdout("$host: ", Console::BOLD);
            isset($zones[$host])
                ? $this->stdout("$done $zone.\n")
                : $this->stdout($problems[$host] . "\n", Console::FG_RED);
        }

        return $problems === [];
    }
}
