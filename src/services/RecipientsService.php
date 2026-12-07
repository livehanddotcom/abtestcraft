<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;
use livehand\abtestcraft\ABTestCraft;

/**
 * Who gets ABTestCraft emails, from three places:
 *
 * - The Notification Emails setting (project config, or an environment
 *   variable): set by a developer, used on every environment
 * - The email list on the Emails page (database): addresses typed by anyone
 *   allowed to choose who gets emails, and users who clicked "Email me"
 *   (emailed at their current address while they can view results)
 * - Both combined, each address once
 *
 * The list is copied with the database, so on development and staging sites
 * it's only used when switched on there (off by default), so a copy of the
 * live site doesn't email real people. The weekly summary's on/off switch is
 * kept here too, so it can be changed on a live site.
 */
class RecipientsService extends Component
{
    public const TABLE = '{{%abtestcraft_recipients}}';

    /** Where an address comes from */
    public const SOURCE_SETTINGS = 'settings';
    public const SOURCE_LIST = 'list';
    public const SOURCE_USER = 'user';

    /** State keys for the Emails page's switches ('1' or '0') */
    private const WEEKLY_SUMMARY_KEY = 'emailWeeklySummary';
    private const DEVELOPMENT_SITES_KEY = 'emailListOnDevelopmentSites';

    /** CRAFT_ENVIRONMENT values that mean a live site */
    private const PRODUCTION_NAMES = ['production', 'prod', 'live'];

    /**
     * Everyone who gets ABTestCraft emails on this site, each address once
     * (an address in the settings first: its owner can't leave from an email)
     *
     * @return array<int, array{email: string, source: string, token: string|null}>
     */
    public function getRecipients(): array
    {
        $candidates = [];
        foreach (ABTestCraft::getInstance()->getSettings()->getNotificationEmailsArray() as $email) {
            $candidates[] = ['email' => $email, 'source' => self::SOURCE_SETTINGS, 'token' => null];
        }
        if ($this->usesListHere()) {
            foreach ($this->getListEntries() as $entry) {
                if ($entry['sends'] && $entry['email'] !== null) {
                    $candidates[] = [
                        'email' => $entry['email'],
                        'source' => $entry['userId'] !== null ? self::SOURCE_USER : self::SOURCE_LIST,
                        'token' => $entry['token'],
                    ];
                }
            }
        }

        // Each address once, the first it appears
        $recipients = [];
        $seen = [];
        foreach ($candidates as $candidate) {
            $key = mb_strtolower($candidate['email']);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $recipients[] = $candidate;
            }
        }

        return $recipients;
    }

    public function hasRecipients(): bool
    {
        return $this->getRecipients() !== [];
    }

    /**
     * The email list, oldest first, with the address each entry is emailed at
     * and whether it is (a user's entry needs an active account that can view results)
     *
     * @return array<int, array{id: int, email: string|null, userId: int|null, user: User|null, token: string,
     *     addedBy: User|null, dateCreated: DateTime|null, sends: bool, reason: string|null}>
     */
    public function getListEntries(): array
    {
        $rows = (new Query())
            ->select(['id', 'email', 'userId', 'token', 'addedById', 'dateCreated'])
            ->from(self::TABLE)
            ->orderBy(['dateCreated' => SORT_ASC, 'id' => SORT_ASC])
            ->all();
        if ($rows === []) {
            return [];
        }

        $userIds = array_values(array_unique(array_filter(array_merge(
            array_column($rows, 'userId'),
            array_column($rows, 'addedById')
        ))));
        $users = [];
        if ($userIds !== []) {
            foreach (User::find()->id($userIds)->status(null)->all() as $user) {
                $users[(int) $user->id] = $user;
            }
        }

        $entries = [];
        foreach ($rows as $row) {
            $user = $row['userId'] !== null ? ($users[(int) $row['userId']] ?? null) : null;
            $email = $row['userId'] !== null ? ($user?->email ?: null) : (string) $row['email'];
            $reason = null;
            if ($row['userId'] !== null) {
                if ($user === null || $email === null) {
                    $reason = 'no account';
                } elseif ($user->getStatus() !== User::STATUS_ACTIVE) {
                    $reason = 'account not active';
                } elseif (!$user->can('abtestcraft:viewResults')) {
                    $reason = "can't view results";
                }
            }
            $entries[] = [
                'id' => (int) $row['id'],
                'email' => $email,
                'userId' => $row['userId'] !== null ? (int) $row['userId'] : null,
                'user' => $user,
                'token' => (string) $row['token'],
                'addedBy' => $row['addedById'] !== null ? ($users[(int) $row['addedById']] ?? null) : null,
                'dateCreated' => $row['dateCreated'] ? new DateTime($row['dateCreated'] . ' UTC') : null,
                'sends' => $reason === null && $email !== null,
                'reason' => $reason,
            ];
        }

        return $entries;
    }

    /**
     * Add a typed address to the list
     *
     * @return string|null Why it couldn't be added
     */
    public function addAddress(string $email, ?int $addedById = null): ?string
    {
        $email = mb_strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'Enter a valid email address.';
        }
        foreach ($this->getListEntries() as $entry) {
            if ($entry['email'] !== null && mb_strtolower($entry['email']) === $email) {
                return 'That address is already on the list.';
            }
        }

        $this->insert(['email' => $email, 'addedById' => $addedById]);

        return null;
    }

    /**
     * "Email me": add a user, emailed at their current address
     */
    public function addUser(User $user): void
    {
        if (!$this->hasUser((int) $user->id)) {
            $this->insert(['userId' => (int) $user->id, 'addedById' => (int) $user->id]);
        }
    }

    public function removeUser(int $userId): void
    {
        Db::delete(self::TABLE, ['userId' => $userId]);
    }

    public function hasUser(int $userId): bool
    {
        return (new Query())->from(self::TABLE)->where(['userId' => $userId])->exists();
    }

    public function remove(int $id): void
    {
        Db::delete(self::TABLE, ['id' => $id]);
    }

    /**
     * The address a "stop getting these emails" link is for, or null if it's no longer on the list
     */
    public function findEmailByToken(?string $token): ?string
    {
        if (!is_string($token) || $token === '') {
            return null;
        }
        foreach ($this->getListEntries() as $entry) {
            if (hash_equals($entry['token'], $token)) {
                return $entry['email'] ?? '';
            }
        }

        return null;
    }

    /**
     * Leave the list from an email's link
     *
     * @return bool Whether an entry was removed
     */
    public function removeByToken(?string $token): bool
    {
        if (!is_string($token) || $token === '') {
            return false;
        }

        return Db::delete(self::TABLE, ['token' => $token]) > 0;
    }

    /**
     * Whether this is the live site: `productionSite` in config/abtestcraft.php
     * if set, otherwise dev mode off and CRAFT_ENVIRONMENT unset or production/prod/live
     */
    public function isProductionSite(): bool
    {
        return $this->siteKind()[0];
    }

    /**
     * Why this site counts as live or not, for the Emails page
     */
    public function siteKindReason(): string
    {
        return $this->siteKind()[1];
    }

    /**
     * Whether the email list is used on this site
     */
    public function usesListHere(): bool
    {
        return $this->isProductionSite() || $this->listOnDevelopmentSites();
    }

    public function listOnDevelopmentSites(): bool
    {
        return ABTestCraft::getInstance()->state->get(self::DEVELOPMENT_SITES_KEY) === '1';
    }

    public function setListOnDevelopmentSites(bool $on): void
    {
        ABTestCraft::getInstance()->state->set(self::DEVELOPMENT_SITES_KEY, $on ? '1' : '0');
    }

    /**
     * Whether the weekly summary is on: the Emails page's switch once it's been
     * saved, otherwise the Send Weekly Summary setting (1.8.0 and before)
     */
    public function weeklySummaryOn(): bool
    {
        $stored = ABTestCraft::getInstance()->state->get(self::WEEKLY_SUMMARY_KEY);

        return $stored !== null ? $stored === '1' : ABTestCraft::getInstance()->getSettings()->sendWeeklySummary;
    }

    public function setWeeklySummary(bool $on): void
    {
        ABTestCraft::getInstance()->state->set(self::WEEKLY_SUMMARY_KEY, $on ? '1' : '0');
    }

    /**
     * @return array{0: bool, 1: string} Whether this is the live site, and why
     */
    private function siteKind(): array
    {
        $override = ABTestCraft::getInstance()->getSettings()->productionSite;
        if ($override !== null) {
            return [$override, 'set by productionSite in config/abtestcraft.php'];
        }
        if (Craft::$app->getConfig()->getGeneral()->devMode) {
            return [false, 'dev mode is on'];
        }
        $environment = App::env('CRAFT_ENVIRONMENT');
        if (is_string($environment) && $environment !== '') {
            $isProduction = in_array(mb_strtolower($environment), self::PRODUCTION_NAMES, true);

            return [$isProduction, "CRAFT_ENVIRONMENT is “{$environment}”"];
        }

        return [true, 'dev mode is off and CRAFT_ENVIRONMENT isn’t set'];
    }

    /**
     * @param array<string, mixed> $columns
     */
    private function insert(array $columns): void
    {
        // Audit columns set explicitly, like StateService
        $now = Db::prepareDateForDb(new DateTime());
        Db::insert(self::TABLE, $columns + [
            'token' => Craft::$app->getSecurity()->generateRandomString(40),
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => StringHelper::UUID(),
        ]);
    }
}
