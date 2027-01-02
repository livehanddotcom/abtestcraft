<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\helpers\App;
use DateTime;
use livehand\abtestcraft\helpers\SiteTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\log\RecentProblemsTarget;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\readypages\Report;
use livehand\abtestcraft\records\TestRecord;

/**
 * "Copy diagnostics": a plain-text summary to paste into a support email or a
 * GitHub issue, with enough to set up the same test and see the problem:
 * versions, related plugins, the plugin's settings, the test's setup and
 * numbers, its recent history, and the plugin's recent warnings and errors.
 *
 * Never included: visitor IDs, cookies, notification email addresses, license
 * keys or passwords. With $hideNames, test names, site names, page addresses,
 * URLs and email addresses are replaced too (GitHub issues are public).
 */
class DiagnosticsService extends Component
{
    public const DOCS_URL = 'https://abtestcraft.com/docs';
    public const NEW_ISSUE_URL = 'https://github.com/livehanddotcom/abtestcraft/issues/new?template=bug_report.yml';

    /** Settings shown as a count, never their values */
    private const PRIVATE_SETTINGS = ['notificationEmails'];

    public function build(?Test $test = null, bool $hideNames = false): string
    {
        $plugin = ABTestCraft::getInstance();
        $lines = [];
        $lines[] = 'ABTestCraft diagnostics, ' . gmdate('Y-m-d H:i') . ' UTC';
        $lines[] = 'Names, addresses and URLs ' . ($hideNames ? 'hidden' : 'included');
        $lines[] = '';

        // Environment
        $db = Craft::$app->getDb();
        $sites = Craft::$app->getSites()->getAllSites();
        $lines[] = '## Environment';
        $lines[] = '- ABTestCraft ' . $plugin->getVersion() . ' (schema ' . $plugin->schemaVersion . ')';
        $lines[] = '- Craft CMS ' . Craft::$app->getVersion() . ' ' . $this->editionName();
        $lines[] = '- PHP ' . PHP_VERSION;
        $lines[] = '- Database: ' . $db->getDriverName() . ' ' . $this->safe(fn() => $db->getServerVersion());
        $lines[] = '- Sites: ' . count($sites) . ($hideNames ? '' : ' (' . implode(', ', array_map(
            fn($site) => $site->handle . ' ' . $site->language,
            $sites
        )) . ')');
        // The site's, and the person's own if they've chosen another in their account
        $siteZone = SiteTime::zone()->getName();
        $ownZone = Craft::$app->getTimeZone();
        $lines[] = '- Time zone: ' . $siteZone . ($ownZone !== $siteZone ? " (yours: {$ownZone})" : '');
        $lines[] = '- Dev mode: ' . (Craft::$app->getConfig()->getGeneral()->devMode ? 'on' : 'off')
            . ', environment: ' . (App::env('CRAFT_ENVIRONMENT') ?: 'not set');
        $lines[] = '- Logs: ' . (App::parseBooleanEnv('$CRAFT_STREAM_LOG')
            ? 'with Craft\'s own, sent to stdout (the host keeps them)'
            : 'storage/logs/abtestcraft-*.log');
        $lines[] = '- Cache: ' . $this->cacheName();
        $others = [];
        foreach (Craft::$app->getPlugins()->getAllPlugins() as $handle => $other) {
            if ($handle !== 'abtestcraft') {
                $others[] = $handle . ' ' . $other->getVersion();
            }
        }
        $lines[] = '- Other plugins: ' . ($others ? implode(', ', $others) : 'none');
        $lines[] = '';

        // Settings
        $lines[] = '## Settings';
        $settings = $plugin->getSettings();
        $invalid = $settings->getInvalidSettings();
        // Where a value comes from when it isn't the settings page (config/abtestcraft.php), and any that
        // couldn't be used
        $fromFile = function (string $key) use ($settings, $invalid): string {
            $why = rtrim($invalid[$key]['reason'] ?? '', '.');

            return match (true) {
                !empty($invalid[$key]['kept']) => " (this value isn't valid: {$why})"
                    . ($settings->isSetInConfigFile($key) ? ' (from config/abtestcraft.php)' : ''),
                $why === 'no value' => ' (config/abtestcraft.php gives no value, so the default is used: '
                    . 'is its environment variable set?)',
                ($invalid[$key]['source'] ?? null) === 'file' => ' (config/abtestcraft.php gives an invalid value: '
                    . "{$why}; the default is used)",
                isset($invalid[$key]) => " (the saved value isn't valid: {$why}; the default is used)",
                $settings->isSetInConfigFile($key) => ' (from config/abtestcraft.php)',
                default => '',
            };
        };
        foreach ($settings->toArray() as $key => $value) {
            if (in_array($key, self::PRIVATE_SETTINGS, true)) {
                // The addresses that get email (an environment variable is resolved), never the addresses
                $count = count($settings->getNotificationEmailsArray());
                $lines[] = "- {$key}: {$count} address" . ($count === 1 ? '' : 'es')
                    . ($settings->usesEnvironmentVariable() ? ' (from an environment variable)' : '') . $fromFile($key);
                continue;
            }
            $lines[] = "- {$key}: " . $this->value($value) . $fromFile($key)
                // Only a default once the Emails page's switch is saved (see "Weekly summary" below)
                . ($key === 'sendWeeklySummary' && $plugin->recipients->weeklySummarySwitchDecides()
                    ? ' (not used: the Emails page\'s switch decides)'
                    : '');
        }
        $lines[] = '';

        // Who gets emails (the Emails page): counts, never addresses
        $recipients = $plugin->recipients;
        $entries = $recipients->getListEntries();
        $people = count(array_filter($entries, fn($entry) => $entry['userId'] !== null));
        $notSent = count(array_filter($entries, fn($entry) => !$entry['sends']));
        $lines[] = '## Emails';
        $lines[] = '- Email list: ' . (count($entries) - $people) . ' typed, ' . $people . ' "Email me"'
            . ($notSent ? ", {$notSent} not emailed (account deleted or not active, or can't open ABTestCraft"
                . ' or view results)' : '');
        $lines[] = '- This site: ' . ($recipients->isProductionSite() ? 'live' : 'development or staging')
            . ' (' . $recipients->siteKindReason() . '); the list is '
            . ($recipients->usesListHere() ? 'emailed' : 'not emailed') . ' from here';
        $lastRun = $plugin->notifications->weeklySummaryLastRun();
        $lines[] = '- Weekly summary: ' . ($recipients->weeklySummaryOn() ? 'on' : 'off')
            . '; last due ' . ($lastRun ?? 'never');
        $count = count($recipients->getRecipients());
        $lines[] = "- Emails go to: {$count} address" . ($count === 1 ? '' : 'es');
        $lines[] = '- Sent with: ' . $this->mailTransportName();
        $failure = $plugin->notifications->lastDeliveryFailure();
        $lines[] = '- Last email: ' . ($failure !== null
            ? "couldn't be delivered to anyone ({$failure['email']}, " . $failure['at']->format('Y-m-d H:i') . ' UTC)'
            : 'delivered, or none sent yet');
        $lines[] = '- Waiting in the queue: ' . $this->waitingEmails();
        $lines[] = '';

        // All tests, by status
        $counts = TestRecord::find()->select(['status', 'count' => 'COUNT(*)'])->where(['dateDeleted' => null])
            ->groupBy(['status'])->asArray()->all();
        $lines[] = '## Tests';
        $lines[] = '- ' . ($counts
            ? implode(', ', array_map(fn($row) => $row['count'] . ' ' . $row['status'], $counts))
            : 'none');
        $lines[] = '';

        $lines[] = '## Ready pages';
        $ready = $this->safe(fn() => Report::lines($test, $hideNames), ['- could not be read']);
        array_push($lines, ...array_map(static fn(string $line) => self::maskPersonalData($line), $ready));
        $lines[] = '';

        // Craft Commerce (1.9.0): counts only, never customers or orders
        $lines[] = '## Craft Commerce';
        array_push($lines, ...$this->safe(fn() => $plugin->commerce->getDiagnosticLines(), ['- could not be read']));
        $lines[] = '';

        if ($test !== null) {
            array_push($lines, ...$this->testLines($test, $hideNames));
        }

        // Recent problems
        $problems = array_slice(RecentProblemsTarget::read(), -25);
        $lines[] = '## Recent plugin warnings and errors'
            . ($problems ? ' (last ' . count($problems) . ', newest last)' : '');
        if ($problems === []) {
            $lines[] = '- none recorded';
        }
        foreach ($problems as $problem) {
            $message = self::maskPersonalData((string) $problem['message']);
            $lines[] = "- {$problem['time']} {$problem['level']} [{$problem['category']}] {$message}";
        }

        $text = implode("\n", $lines) . "\n";

        return $hideNames ? $this->hide($text) : $text;
    }

    /**
     * @return string[]
     */
    private function testLines(Test $test, bool $hideNames): array
    {
        $plugin = ABTestCraft::getInstance();
        $lines = [];
        $lines[] = '## This test (#' . $test->id . ')';
        if (!$hideNames) {
            $lines[] = '- Name: ' . $test->name . ' (handle ' . $test->handle . ')';
        }
        $lines[] = '- Status: ' . $test->status
            . ($test->guardrailTriggeredAt
                ? ', the safety guardrail acted on ' . $this->date($test->guardrailTriggeredAt)
                : '');
        $lines[] = '- Site ID: ' . $test->siteId . ', original page entry ID: ' . $test->controlEntryId;
        $lines[] = '- Variants: ' . count($test->getVariants()) . ' as '
            . ($test->isDraftVariant()
                ? 'drafts of the page ("Change this page")'
                : 'other entries ("Use a different entry")');
        $wasPublished = $test->isDraftVariant() && $test->isCompleted() && $test->wasVariantPublished();
        foreach ($test->getVariants() as $variant) {
            $entry = $test->getVariantEntry($variant->key);
            $lines[] = '  - ' . $test->getVersionLabel($variant->key) . ' (' . $variant->key . '): '
                . ($test->isDraftVariant()
                    ? 'draft ID ' . ($variant->draftId ?? 'none')
                    : 'entry ID ' . ($variant->entryId ?? 'none'))
                . ($entry ? '' : ($wasPublished && $variant->draftId === null ? ', published' : ', MISSING'))
                . ', ' . $variant->trafficShare . '% of traffic'
                . ($variant->isDisabled() ? ', switched off by the guardrail' : '');
        }
        $lines[] = '- Traffic split: ' . implode(' / ', array_map(
            fn($share, $key) => $test->getVersionLabel($key) . ' ' . $share . '%',
            $test->getTrafficShares(),
            array_keys($test->getTrafficShares())
        ));
        $lines[] = '- Goals (primary: ' . ($test->primaryGoalType ?? 'any goal') . ', counted on: '
            . ($test->goalScope ?? Test::GOAL_SCOPE_ANY) . '):';
        foreach ($test->getGoals() as $goal) {
            $config = $goal->config ?? [];
            if ($hideNames && $goal->goalType === Goal::TYPE_PAGE) {
                $config['pageUrl'] = '[page]';
            }
            $lines[] = '  - ' . $goal->goalType . ($goal->isEnabled ? '' : ' (off)') . ': ' . $this->value($config);
        }
        $lines[] = '- Targeting: ' . ($test->isTargeted() ? $this->value($test->targeting) : 'everyone');
        $lines[] = '- Guardrail: ' . $this->value($test->getGuardrail());
        $lines[] = '- When a winner is found: ' . $test->whenWinnerFound;
        $lines[] = '- Started: ' . $this->date($test->startedAt) . ', ended: ' . $this->date($test->endedAt)
            . ', paused for ' . $test->pausedSeconds . 's'
            . ($test->scheduledStartAt ? ', scheduled start ' . $this->date($test->scheduledStartAt) : '')
            . ($test->scheduledEndAt ? ', scheduled end ' . $this->date($test->scheduledEndAt) : '');
        $lines[] = '- Winner: ' . ($test->winnerVariant ?? 'none')
            . ($test->isServingWinner()
                ? ', shown to ' . ($test->isServingWinnerToGroup() ? 'its group' : 'everyone')
                : '');
        $lines[] = '';

        $stats = $this->safe(fn() => $plugin->stats->getTestStats($test), null);
        $lines[] = '## Results';
        if (!is_array($stats)) {
            $lines[] = '- could not be calculated';
        } else {
            foreach ($stats['versions'] ?? [] as $version) {
                $lines[] = '- ' . ($stats['versionLabels'][$version] ?? $version) . ': '
                    . ($stats['visitors'][$version] ?? 0) . ' visitors, '
                    . ($stats['convertedVisitors'][$version] ?? 0) . ' converted ('
                    . ($stats['conversionRates'][$version] ?? 0) . '%)';
            }
            $lines[] = '- Planned sample ' . (!empty($stats['waitingForBaseline'])
                ? 'not known until the original has conversions'
                : ($stats['sampleSizeNeeded'] ?? '?') . ' per version, ' . ($stats['progressPercent'] ?? 0)
                    . '% reached') . ', day ' . ($stats['daysRunning'] ?? 0)
                . ' (minimum ' . ($stats['minimumDays'] ?? '?') . ')';
            $lines[] = '- Winner by the numbers: ' . ($stats['winner'] ?? 'none') . ', confidence '
                . number_format((float) ($stats['confidencePercent'] ?? 0), 1) . '%'
                . (($stats['verdictReady'] ?? false) ? '' : ' (provisional)')
                . (($stats['winnerCalledAt'] ?? null) !== null
                    ? ', called on ' . $stats['winnerCalledAt']->format('Y-m-d') . ' at '
                        . number_format((float) $stats['winnerCalledPercent'], 1) . '%'
                    : ', a winner needs ' . (($stats['needsOver999'] ?? false) ? 'over ' : '')
                        . ($stats['neededPercent'] ?? '?') . '%');
            if (!empty($stats['srm']['detected'])) {
                $lines[] = '- Visitors are NOT split as configured (sample ratio check failed)';
            }
            // (With tested pages from Cloudflare: TrackingService::recordMissedVisitor())
            if (array_sum($stats['missedVisitors'] ?? []) > 0) {
                $lines[] = '- Visitors whose first page was only known of later: ' . implode(' / ', array_map(
                    fn(string $version, int $count) => ($stats['versionLabels'][$version] ?? $version) . ' ' . $count,
                    array_keys($stats['missedVisitors']),
                    $stats['missedVisitors']
                )) . (isset($stats['lacksVisitors']) ? '. One lacks visitors: the result is doubted' : '');
            }
            // (StatsService::otherComparisons())
            foreach ($stats['crossChecks'] ?? [] as $check => $holds) {
                $lines[] = '- Compared by ' . ($check === 'split'
                    ? 'the conversions alone, with the split there was when each visitor came'
                    : 'the visitors who were counted when they came') . ': '
                    . ($holds ? 'the same result' : 'the result is NOT clear');
            }
            foreach ($stats['missingGoals'] ?? [] as $missing) {
                $lines[] = '- ' . ($stats['versionLabels'][$missing['version']] ?? $missing['version'])
                    . " has no {$missing['goal']} conversions (about {$missing['expected']} expected)";
            }
            $missed = $plugin->pageVisits->getMissedThankYouPages([$test])[$test->id] ?? null;
            if ($missed !== null) {
                $lines[] = "- The last {$missed['count']} visitors who sent the form didn't reach the goal's "
                    . 'thank-you page';
            }
            $lines[] = '- Guardrail: ' . ($stats['guardrail']['status'] ?? 'off');
            $revenue = $stats['revenue'] ?? null;
            if (is_array($revenue)) {
                $lines[] = '- Revenue (' . ($revenue['currency'] ?? 'no currency') . ', ' . $revenue['revenueCounts']
                    . ', judged on ' . ($stats['judgedOn'] ?? 'rate') . ', cap '
                    . ($revenue['cap'] ?? 'none') . ', ' . $revenue['cappedBuyers'] . ' buyers capped):';
                foreach ($stats['versions'] ?? [] as $version) {
                    $row = $revenue['versions'][$version] ?? null;
                    if ($row !== null) {
                        $lines[] = '  - ' . ($stats['versionLabels'][$version] ?? $version) . ': '
                            . $row['buyers'] . ' buyers, ' . $row['orders'] . ' orders, revenue ' . $row['revenue']
                            . ', ' . round($row['revenuePerVisitor'], 4) . ' per visitor';
                    }
                }
            }
        }
        $lines[] = '';

        $history = array_slice($plugin->activity->getForTest((int) $test->id), 0, 15);
        $lines[] = '## History (newest first)';
        if ($history === []) {
            $lines[] = '- nothing yet';
        }
        foreach ($history as $item) {
            $lines[] = '- ' . $this->date($item->eventAt) . ' ' . $item->getSummary();
        }
        $lines[] = '';

        return $lines;
    }

    /**
     * Replace what could identify the site or its people: every test's name,
     * site names and addresses, URLs and email addresses
     */
    private function hide(string $text): string
    {
        // Longest first, so a name inside another isn't replaced first
        $replace = [];
        foreach (TestRecord::find()->select(['id', 'name', 'handle'])->asArray()->all() as $row) {
            $pairs = [(string) $row['name'] => 'Test #' . $row['id'], (string) $row['handle'] => 'test' . $row['id']];
            foreach ($pairs as $from => $to) {
                if (mb_strlen(trim($from)) > 2) {
                    $replace[$from] = $to;
                }
            }
        }
        uksort($replace, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $text = strtr($text, $replace);
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $host = $site->getBaseUrl() ? (string) parse_url((string) $site->getBaseUrl(), PHP_URL_HOST) : null;
            foreach (array_filter([$site->getName(), $host]) as $value) {
                if (mb_strlen($value) > 2) {
                    $text = str_ireplace($value, '[site]', $text);
                }
            }
        }
        $text = (string) preg_replace('#https?://[^\s"\'<>)]+#i', '[url]', $text);

        return self::maskEmailAddresses($text);
    }

    /**
     * Visitors' IP addresses (in rate limit warnings, say) are visitor data: never included. Email addresses (of
     * people who get emails) never either, nor secrets, whatever a message quotes.
     */
    private static function maskPersonalData(string $text): string
    {
        return self::maskSecrets(self::maskVisitorIds(self::maskEmailAddresses(self::maskIpAddresses($text))));
    }

    /**
     * Replace UUIDs (visitor IDs) with [id]
     */
    public static function maskVisitorIds(string $text): string
    {
        // Visitor IDs are UUIDs (in a database error's SQL, say)
        // (not \b, which misses one between underscores, as in a rate limit key)
        $uuid = '/(?<![0-9a-f])[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}(?![0-9a-f])/i';

        return (string) preg_replace($uuid, '[id]', $text);
    }

    /**
     * Replace email addresses with [email]
     */
    public static function maskEmailAddresses(string $text): string
    {
        // Letters and digits in any script (josé@exämple.de)
        return (string) preg_replace('/[\p{L}\p{N}._%+-]+@[\p{L}\p{N}.-]+\.\p{L}{2,}/iu', '[email]', $text);
    }

    /**
     * The transport the mailer actually uses (Sendmail, Esmtp…), which
     * config/app.php can set apart from Settings → Email
     */
    /**
     * Emails sent from a page view wait in Craft's queue (R13 J4): with no queue runner they wait until one runs
     */
    private function waitingEmails(): string
    {
        $queue = Craft::$app->getQueue();
        $runs = Craft::$app->getConfig()->getGeneral()->runQueueAutomatically
            ? 'Craft runs the queue on control panel requests'
            : 'runQueueAutomatically is off, so they wait for a queue runner';
        if (!$queue instanceof \craft\queue\Queue) {
            return 'unknown (not Craft\'s database queue); ' . $runs;
        }
        try {
            $waiting = (int) (new \craft\db\Query())->from(\craft\db\Table::QUEUE)
                ->where(['fail' => false])
                ->andWhere(['like', 'description', 'ABTestCraft email'])
                ->count();
        } catch (\Throwable) {
            return 'unknown; ' . $runs;
        }
        return ($waiting === 1 ? '1 email' : "{$waiting} emails") . '; ' . $runs;
    }

    private function mailTransportName(): string
    {
        // The mailer's own transport, which follows a mailer replaced in
        // config/app.php. yii2-symfonymailer keeps getTransport() private, so
        // it's read by reflection (building it doesn't connect to anything).
        try {
            $mailer = Craft::$app->getMailer();
            $method = new \ReflectionMethod($mailer, 'getTransport');
            $transport = $method->invoke($mailer);
            if (is_object($transport)) {
                $name = (new \ReflectionClass($transport))->getShortName();
                $name = (string) preg_replace('/Transport$/', '', $name) ?: $name;

                // Symfony's SMTP transport is EsmtpTransport (Craft's SMTP and Gmail settings both use it)
                return in_array($name, ['Esmtp', 'Smtp'], true) ? 'SMTP' : $name;
            }
        } catch (\Throwable) {
        }
        // Otherwise Settings → Email
        try {
            return (new \ReflectionClass(App::mailSettings()->transportType))->getShortName();
        } catch (\Throwable) {
            return 'unknown';
        }
    }

    /**
     * Replace the site's secrets with [hidden], wherever a log line includes
     * one (an error message quoting a password, say): Craft's security key,
     * the database password, the mail transport's passwords and API keys,
     * license keys, and environment variables named like secrets
     */
    public static function maskSecrets(string $text): string
    {
        $secrets = self::secrets();

        return $secrets === [] ? $text : strtr($text, array_fill_keys($secrets, '[hidden]'));
    }

    /** @var string[]|null */
    private static ?array $secrets = null;

    /**
     * The values maskSecrets hides, longest first (8 characters or more, so a
     * short value like "craft" doesn't blank out ordinary words)
     *
     * @return string[]
     */
    private static function secrets(): array
    {
        if (self::$secrets !== null) {
            return self::$secrets;
        }
        $values = [];
        $add = function (mixed $value) use (&$values): void {
            if (is_string($value) && mb_strlen($value) >= 8) {
                $values[] = $value;
            }
        };
        $collect = [
            fn() => $add(Craft::$app->getConfig()->getGeneral()->securityKey),
            fn() => $add(Craft::$app->getConfig()->getDb()->password),
            function () use ($add) {
                foreach ((array) (App::mailSettings()->transportSettings ?? []) as $key => $value) {
                    if (preg_match('/pass|secret|key|token/i', (string) $key) && is_string($value)) {
                        $add(App::parseEnv($value));
                    }
                }
            },
            fn() => $add(App::licenseKey()),
            function () use ($add) {
                foreach (Craft::$app->getPlugins()->getAllPluginInfo() as $handle => $info) {
                    $add(Craft::$app->getPlugins()->getPluginLicenseKey($handle));
                }
            },
            function () use ($add) {
                foreach (array_merge($_SERVER, $_ENV, getenv()) as $name => $value) {
                    if (is_string($name) && preg_match('/PASSWORD|SECRET|_KEY$|TOKEN/i', $name)) {
                        $add($value);
                    }
                }
            },
        ];
        foreach ($collect as $step) {
            try {
                $step();
            } catch (\Throwable) {
                // A value that can't be read can't be in a log line either
            }
        }
        $values = array_values(array_unique($values));
        usort($values, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        return self::$secrets = $values;
    }

    /**
     * Replace IPv4 and IPv6 addresses with [ip]
     */
    public static function maskIpAddresses(string $text): string
    {
        // Not \b: that misses an address between underscores, as in a rate limit key (abtestcraft_rate_1.2.3.4_…)
        $text = (string) preg_replace('/(?<!\d)(?<!\d\.)(?:\d{1,3}\.){3}\d{1,3}(?!\d|\.\d)/', '[ip]', $text);

        // IPv6: anything shaped like one that PHP accepts as one (so not a time like 10:30:59)
        return (string) preg_replace_callback(
            '/(?<![0-9a-f:])[0-9a-f]{0,4}(?::[0-9a-f]{0,4}){2,7}(?![0-9a-f:])/i',
            fn(array $m) => filter_var($m[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? '[ip]' : $m[0],
            $text,
        );
    }

    private function editionName(): string
    {
        $edition = Craft::$app->edition ?? null;

        return $edition instanceof \UnitEnum ? $edition->name : (string) $edition;
    }

    private function value(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'yes' : 'no',
            $value === null => 'none',
            is_array($value) => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '?',
            default => (string) $value,
        };
    }

    private function date(?DateTime $date): string
    {
        return $date ? $date->format('Y-m-d H:i T') : '-';
    }

    private function safe(callable $fn, mixed $fallback = '?'): mixed
    {
        try {
            return $fn();
        } catch (\Throwable) {
            return $fallback;
        }
    }

    /**
     * The cache's class (and the caches inside Craft Cloud's cascade cache),
     * as the once-a-minute check depends on how the cache handles expiry
     */
    private function cacheName(): string
    {
        $cache = Craft::$app->getCache();
        $name = (new \ReflectionClass($cache))->getShortName();
        if (method_exists($cache, 'getResolvedCaches')) {
            try {
                $inner = array_map(fn($c) => (new \ReflectionClass($c))->getShortName(), $cache->getResolvedCaches());
                $name .= ' (' . implode(', ', $inner) . ')';
            } catch (\Throwable) {
                // Leave out what can't be resolved
            }
        }

        return $name;
    }
}
