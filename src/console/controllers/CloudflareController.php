<?php

declare(strict_types=1);

namespace livehand\abtestcraft\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use craft\helpers\Json;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\cloudflare\CloudflareException;
use livehand\abtestcraft\cloudflare\Connection;
use livehand\abtestcraft\cloudflare\NewVisitorRules;
use livehand\abtestcraft\cloudflare\PageList;
use livehand\abtestcraft\cloudflare\Rules;
use livehand\abtestcraft\cloudflare\Setup;
use livehand\abtestcraft\cloudflare\Status;
use yii\console\ExitCode;

/**
 * Lets Cloudflare hand out copies of tested pages: adds its rules, and checks whether they work
 */
class CloudflareController extends Controller
{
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
        return $this->check(isAnew: true);
    }

    /**
     * @param string[]|null $changed Hosts whose rules were just changed
     * @param array<string, string|null>|null $marks Connection::marks() from before that
     */
    private function check(
        #[\SensitiveParameter] string $token = '',
        bool $isAnew = false,
        ?array $changed = null,
        ?array $marks = null,
    ): int {
        try {
            $passed = Setup::check($token, $isAnew, $changed, $marks);
        } catch (CloudflareException $e) {
            $this->stderr($e->getMessage() . "\n", Console::FG_RED);

            return ExitCode::UNSPECIFIED_ERROR;
        }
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
     * Adds the rules to the sites' zones in Cloudflare with an API token, or puts them right, and checks them
     *
     * The token is read from ABTESTCRAFT_CLOUDFLARE_TOKEN, or asked for, and needs Transform Rules: Edit, Cache Rules:
     * Edit and Zone: Read for the sites' domains. It isn't kept. If it stays in the environment, the rules' list of
     * tested pages is renewed by itself from then on.
     */
    public function actionConnect(): int
    {
        $token = $this->token('Cloudflare API token:');
        if ($token === '') {
            $this->stderr('Set ' . Setup::TOKEN . " to a Cloudflare API token first.\n", Console::FG_RED);

            return ExitCode::UNSPECIFIED_ERROR;
        }
        $marks = Connection::marks(array_keys(Setup::hosts()));
        [$zones, $problems] = $this->inEachZone(
            $token,
            static fn(Setup $setup, string $host) => $setup->connect($host, $marks),
            'The rules are in',
        );
        $checked = $zones === []
            ? ExitCode::UNSPECIFIED_ERROR
            : $this->check($token, changed: array_keys($zones), marks: $marks);

        return $problems === [] ? $checked : ExitCode::UNSPECIFIED_ERROR;
    }

    /**
     * Has every page come from this server again, and removes the rules from Cloudflare if there's a token
     */
    public function actionDisconnect(): int
    {
        array_map(static fn(string $host) => Connection::end($host), array_keys(Setup::hosts()));
        ABTestCraft::getInstance()->cloudflareCheck->forget();
        $this->stdout(Status::DISCONNECTED . "\n");
        $token = $this->token('Cloudflare API token, to remove the rules there too:');
        if ($token === '') {
            $this->stdout('The rules are still at Cloudflare. To remove them too, run this again with a token in '
                . Setup::TOKEN . ", or delete them there, unless another site needs them.\n");

            return ExitCode::OK;
        }
        [, $problems] = $this->inEachZone(
            $token,
            static fn(Setup $setup, string $host) => $setup->removeRules($host),
            'The rules are gone from',
        );

        return $problems === [] ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
    }

    /**
     * Shows the rules, to add them by hand. Then run abtestcraft/cloudflare/check.
     */
    public function actionRules(): int
    {
        $pages = [];
        foreach (array_keys(Setup::hosts()) as $host) {
            $pages[$host] = PageList::of($host);
        }
        $pages = array_filter($pages);
        if ($this->json) {
            $this->stdout(Json::encode(Setup::rules($pages), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

            return ExitCode::OK;
        }
        $this->stdout("For visitors who come back:\n\n");
        $this->stdout("1. Rules > Overview > Create rule > URL Rewrite Rule\n", Console::BOLD);
        $this->stdout("Rule name: ABTestCraft 1\n");
        $this->stdout("Custom filter expression > Edit expression:\n\n" . Rules::rewriteWhen() . "\n\n");
        $this->stdout("Path: Preserve. Query: Rewrite to > Dynamic:\n\n" . Rules::rewriteTo() . "\n\n");
        $this->stdout("2. Caching > Cache Rules > Create rule\n", Console::BOLD);
        $this->stdout("Rule name: ABTestCraft 2\n");
        $this->stdout("Custom filter expression > Edit expression:\n\n" . Rules::cacheWhen() . "\n\n");
        $this->stdout("Cache eligibility: Eligible for cache\n");
        $this->stdout("Edge TTL: Use cache control-header if present, bypass cache if not\n");
        $this->stdout("Browser TTL: Respect origin\nPlace at: Last\n\n");
        if ($pages === []) {
            $this->stdout("New visitors need two more, once there's a test whose first visits can come from there.\n");

            return ExitCode::OK;
        }
        $this->stdout("For new visitors, 4 before 3. The third lists the tested pages, so it changes with them, and it "
            . "ends after six months:\n\n");
        foreach ($pages as $host => $paths) {
            $this->stdout("3. Rules > Overview > Create rule > URL Rewrite Rule\n", Console::BOLD);
            $this->stdout("Rule name: ABTestCraft 3 for $host\n");
            $this->stdout("Custom filter expression > Edit expression:\n\n"
                . NewVisitorRules::numberWhen($host, $paths) . "\n\n");
            $this->stdout("Path: Preserve. Query: Rewrite to > Dynamic:\n\n" . NewVisitorRules::numberTo() . "\n\n");
        }
        $this->stdout("4. Rules > Overview > Create rule > Request Header Transform Rule\n", Console::BOLD);
        $this->stdout("Rule name: ABTestCraft 4\n");
        $this->stdout("Custom filter expression > Edit expression:\n\n" . NewVisitorRules::queryWhen() . "\n\n");
        $this->stdout('Set dynamic > ' . NewVisitorRules::QUERY_HEADER . ":\n\n" . NewVisitorRules::queryTo() . "\n");

        return ExitCode::OK;
    }

    private function token(string $question): string
    {
        $token = Setup::token();

        return $token === '' && $this->interactive
            ? trim($this->passwordPrompt(['label' => $question, 'required' => false, 'confirm' => false]))
            : $token;
    }

    /**
     * Setup::inEachZone(), and says what came of it
     *
     * @param \Closure(Setup, string): array{0: string, 1: string|null} $do
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    private function inEachZone(#[\SensitiveParameter] string $token, \Closure $do, string $done): array
    {
        [$zones, $problems] = Setup::inEachZone($token, $do);
        foreach (array_keys($zones + $problems) as $host) {
            $said = isset($zones[$host]) ? "$done {$zones[$host]}." : '';
            $problem = $problems[$host] ?? '';
            $this->stdout("$host: ", Console::BOLD);
            $this->stdout($said . ($said === '' || $problem === '' ? '' : ' '));
            $this->stdout("$problem\n", Console::FG_RED);
        }

        return [$zones, $problems];
    }
}
