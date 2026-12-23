<?php

declare(strict_types=1);

namespace livehand\abtestcraft\console\controllers;

use Craft;
use craft\console\Controller;
use craft\helpers\App;
use craft\helpers\Console;
use craft\helpers\Json;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\edge\CloudflareApi;
use livehand\abtestcraft\edge\CloudflareException;
use livehand\abtestcraft\edge\EdgeRules;
use livehand\abtestcraft\edge\EdgeSetup;
use yii\console\ExitCode;

/**
 * Lets Cloudflare hand out the copies of tested pages: adds its two rules, and checks whether they work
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
     */
    public function actionCheck(): int
    {
        $check = ABTestCraft::getInstance()->edgeCheck;
        $passed = $check->runAll(EdgeSetup::hosts());
        foreach ($check->hosts() as $host => $last) {
            $this->stdout("$host: ", Console::BOLD);
            $this->stdout(($last['text'] ?? 'Not checked.') . "\n", ($passed[$host] ?? false)
                ? Console::FG_GREEN
                : Console::FG_RED);
        }
        if ($passed === []) {
            $this->stderr("None of the sites has a base URL with its own host, like https://example.com/.\n");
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
        $isDone = $this->inEachZone(
            static fn(EdgeSetup $setup, string $host) => $setup->connect($host),
            'Both rules are in',
        );

        return $isDone ? $this->actionCheck() : ExitCode::UNSPECIFIED_ERROR;
    }

    /**
     * Removes the two rules from the sites' zones in Cloudflare with an API token
     */
    public function actionDisconnect(): int
    {
        $isDone = $this->inEachZone(
            static fn(EdgeSetup $setup, string $host) => $setup->disconnect($host),
            'The rules are gone from',
        );
        ABTestCraft::getInstance()->edgeCheck->forget();

        return $isDone ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
    }

    /**
     * Shows the two rules, to add them by hand
     */
    public function actionRules(): int
    {
        if ($this->json) {
            // By the phase each belongs to
            $this->stdout(Json::encode([
                EdgeSetup::REWRITE => EdgeRules::rewrite(),
                EdgeSetup::CACHE => EdgeRules::cache(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

            return ExitCode::OK;
        }
        $this->stdout("1. Rules > Overview > Create rule > URL Rewrite Rule\n", Console::BOLD);
        $this->stdout("Custom filter expression > Edit expression:\n\n" . EdgeRules::rewriteWhen() . "\n\n");
        $this->stdout("Path: Preserve. Query: Rewrite to > Dynamic:\n\n" . EdgeRules::rewriteTo() . "\n\n");
        $this->stdout("2. Caching > Cache Rules > Create rule\n", Console::BOLD);
        $this->stdout("Custom filter expression > Edit expression:\n\n" . EdgeRules::cacheWhen() . "\n\n");
        $this->stdout("Cache eligibility: Eligible for cache\n");
        $this->stdout("Edge TTL: Use cache control-header if present, bypass cache if not\n");
        $this->stdout("Browser TTL: Respect origin\nPlace at: Last\n");

        return ExitCode::OK;
    }

    /** @param \Closure(EdgeSetup, string): string $work Returns the zone's name */
    private function inEachZone(\Closure $work, string $done): bool
    {
        $token = trim((string) App::env(self::TOKEN));
        if ($token === '' && $this->interactive) {
            $token = $this->passwordPrompt(['label' => 'Cloudflare API token:', 'confirm' => false]);
        }
        if ($token === '') {
            $this->stderr('Set ' . self::TOKEN . " to a Cloudflare API token first.\n", Console::FG_RED);

            return false;
        }
        $setup = new EdgeSetup(Craft::createObject(CloudflareApi::class, [$token]));
        $isDone = true;
        foreach (array_keys(EdgeSetup::hosts()) as $host) {
            $this->stdout("$host: ", Console::BOLD);
            try {
                $this->stdout("$done " . $work($setup, $host) . ".\n");
            } catch (CloudflareException $e) {
                $this->stdout($e->getMessage() . "\n", Console::FG_RED);
                $isDone = false;
            }
        }

        return $isDone;
    }
}
