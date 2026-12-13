<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\services\UserPermissions;
use DateTime;
use yii\db\IntegrityException;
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

    /** CRAFT_ENVIRONMENT values that mean a live site: these, or starting with one ("production-eu") */
    private const PRODUCTION_NAMES = ['production', 'prod', 'prd', 'live'];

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
        // Checked on every plugin page: the settings first, without reading the list
        return ABTestCraft::getInstance()->getSettings()->getNotificationEmailsArray() !== []
            || $this->getRecipients() !== [];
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
            // Trashed users too, so their entries still show who they were
            foreach (User::find()->id($userIds)->status(null)->trashed(null)->all() as $user) {
                $users[(int) $user->id] = $user;
            }
        }

        // Permissions read fresh, not from Craft's copy for this process: a queue
        // worker or daemon runs for days, and access taken away in the control
        // panel meanwhile must stop the emails at once. (A new service has no
        // copy; UserPermissions::reset() is only in Craft 5.8.13 and later.)
        $permissions = new UserPermissions();

        $entries = [];
        foreach ($rows as $row) {
            $user = $row['userId'] !== null ? ($users[(int) $row['userId']] ?? null) : null;
            $email = $row['userId'] !== null ? ($user?->email ?: null) : (string) $row['email'];
            $reason = null;
            if ($row['userId'] !== null) {
                if ($user === null || $email === null) {
                    $reason = 'no account';
                } elseif ($user->trashed) {
                    $reason = 'account deleted';
                } elseif ($user->getStatus() !== User::STATUS_ACTIVE) {
                    $reason = 'account not active';
                } elseif (!$this->canOpenPlugin($user, $permissions)) {
                    $reason = "can't open ABTestCraft";
                } elseif (!$this->canViewResults($user, $permissions)) {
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
        if ($this->isInSettings($email)) {
            return 'That address is in the plugin’s settings, so it already gets every email.';
        }
        foreach ($this->getListEntries() as $entry) {
            if ($entry['email'] !== null && mb_strtolower($entry['email']) === $email) {
                return 'That address is already on the list.';
            }
        }

        if (!$this->insert(['email' => $email, 'addedById' => $addedById])) {
            return 'That address is already on the list.';
        }

        return null;
    }

    /**
     * "Email me": add a user, emailed at their current address (replacing a
     * typed entry with the same address, so one "stop" link covers it)
     */
    public function addUser(User $user): void
    {
        if ($this->hasUser((int) $user->id)) {
            return;
        }
        if ($user->email) {
            $this->removeAddress($user->email);
        }
        $this->insert(['userId' => (int) $user->id, 'addedById' => (int) $user->id]);
    }

    /**
     * "Stop emailing me": the user's entry, and any typed entry with their address
     */
    public function removeUser(User $user): void
    {
        Db::delete(self::TABLE, ['userId' => (int) $user->id]);
        if ($user->email) {
            $this->removeAddress($user->email);
        }
    }

    /**
     * Whether a user gets ABTestCraft emails, and from where
     *
     * @return string|null self::SOURCE_SETTINGS (only a developer can stop it), self::SOURCE_LIST
     *     (their "Email me" entry or a typed entry with their address), or null
     */
    public function emailStatus(User $user): ?string
    {
        $email = mb_strtolower((string) $user->email);
        if ($email !== '' && $this->isInSettings($email)) {
            return self::SOURCE_SETTINGS;
        }
        foreach ($this->getListEntries() as $entry) {
            $sameAddress = $entry['email'] !== null && mb_strtolower($entry['email']) === $email;
            if ($entry['userId'] === (int) $user->id || $sameAddress) {
                return self::SOURCE_LIST;
            }
        }

        return null;
    }

    /**
     * Whether an address is in the Notification Emails setting (case ignored)
     */
    public function isInSettings(string $email): bool
    {
        $email = mb_strtolower(trim($email));
        foreach (ABTestCraft::getInstance()->getSettings()->getNotificationEmailsArray() as $address) {
            if (mb_strtolower($address) === $email) {
                return true;
            }
        }

        return false;
    }

    /**
     * Take an address off the list: a typed entry and any user entry emailed at it
     */
    private function removeAddress(string $email): void
    {
        $email = mb_strtolower($email);
        $ids = [];
        foreach ($this->getListEntries() as $entry) {
            if ($entry['email'] !== null && mb_strtolower($entry['email']) === $email) {
                $ids[] = $entry['id'];
            }
        }
        if ($ids !== []) {
            Db::delete(self::TABLE, ['id' => $ids]);
        }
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
        $row = $this->rowByToken($token);
        if ($row === null) {
            return null;
        }
        if ($row['userId'] !== null) {
            $user = User::find()->id((int) $row['userId'])->status(null)->trashed(null)->one();
            return $user?->email ?: '';
        }

        return (string) $row['email'];
    }

    /**
     * Leave the list from an email's link
     *
     * @return bool Whether an entry was removed
     */
    public function removeByToken(?string $token): bool
    {
        $row = $this->rowByToken($token);
        if ($row === null) {
            return false;
        }
        // The same address can be on the list twice (typed, and "Email me"): stop both
        $email = $this->findEmailByToken($token);
        $removed = Db::delete(self::TABLE, ['id' => (int) $row['id']]) > 0;
        if ($removed && $email) {
            $this->removeAddress($email);
        }

        return $removed;
    }

    /**
     * The list entry with this token: found by its index (the stop page needs
     * no login, so it doesn't read the whole list), then compared exactly, as
     * MySQL's usual collation ignores case
     *
     * @return array{id: int|string, email: string|null, userId: int|string|null, token: string}|null
     */
    private function rowByToken(?string $token): ?array
    {
        if (!is_string($token) || $token === '' || strlen($token) > 64) {
            return null;
        }
        $row = (new Query())
            ->select(['id', 'email', 'userId', 'token'])
            ->from(self::TABLE)
            ->where(['token' => $token])
            ->one();

        return is_array($row) && hash_equals((string) $row['token'], $token) ? $row : null;
    }

    /**
     * Whether this is the live site: `productionSite` in config/abtestcraft.php
     * if set, otherwise dev mode off and CRAFT_ENVIRONMENT unset or production, prod,
     * prd or live (or starting with one, such as "production-eu")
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
        $fromFile = $this->weeklySummaryFromConfigFile();
        if ($fromFile !== null) {
            return $fromFile;
        }
        $stored = ABTestCraft::getInstance()->state->get(self::WEEKLY_SUMMARY_KEY);

        return $stored !== null ? $stored === '1' : ABTestCraft::getInstance()->getSettings()->sendWeeklySummary;
    }

    /**
     * Whether the Emails page's saved switch (or the config file) decides,
     * rather than the Send Weekly Summary setting
     */
    public function weeklySummarySwitchDecides(): bool
    {
        return $this->weeklySummaryFromConfigFile() === null
            && ABTestCraft::getInstance()->state->get(self::WEEKLY_SUMMARY_KEY) !== null;
    }

    /**
     * `sendWeeklySummary` in config/abtestcraft.php, which wins over the Emails
     * page's switch (so a per-environment value still works on a copy of the
     * live database), or null when the file doesn't set it
     */
    public function weeklySummaryFromConfigFile(): ?bool
    {
        $config = Craft::$app->getConfig()->getConfigFromFile('abtestcraft');
        if (!is_array($config) || !array_key_exists('sendWeeklySummary', $config)) {
            return null;
        }

        return (bool) $config['sendWeeklySummary'];
    }

    public function setWeeklySummary(bool $on): void
    {
        ABTestCraft::getInstance()->state->set(self::WEEKLY_SUMMARY_KEY, $on ? '1' : '0');
    }

    /**
     * User::can() for viewing results, with permissions read fresh
     */
    private function canViewResults(User $user, UserPermissions $permissions): bool
    {
        if ($user->admin || Craft::$app->edition === CmsEdition::Solo) {
            return true;
        }

        // Managing tests includes seeing their results
        return $this->canOpenPlugin($user, $permissions)
            && ($permissions->doesUserHavePermission((int) $user->id, 'abtestcraft:viewResults')
                || $permissions->doesUserHavePermission((int) $user->id, 'abtestcraft:manageTests'));
    }

    /**
     * Craft's "Access the control panel" and "Access ABTestCraft" (as
     * ABTestCraft::canAccessPlugin(), from fresh permissions): someone whose
     * control panel access was taken away stops getting results by email too
     */
    private function canOpenPlugin(User $user, UserPermissions $permissions): bool
    {
        return $user->admin || Craft::$app->edition === CmsEdition::Solo
            || ($permissions->doesUserHavePermission((int) $user->id, 'accessCp')
                && $permissions->doesUserHavePermission((int) $user->id, 'accessPlugin-abtestcraft'));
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
            $name = mb_strtolower($environment);
            $isProduction = false;
            foreach (self::PRODUCTION_NAMES as $productionName) {
                if (str_starts_with($name, $productionName)) {
                    $isProduction = true;
                }
            }

            return [$isProduction, "CRAFT_ENVIRONMENT is “{$environment}”"];
        }

        return [true, 'dev mode is off and CRAFT_ENVIRONMENT isn’t set'];
    }

    /**
     * @param array<string, mixed> $columns
     * @return bool Whether it was added (false: someone added the same address or user just before)
     */
    private function insert(array $columns): bool
    {
        // Audit columns set explicitly, like StateService
        $now = Db::prepareDateForDb(new DateTime());
        try {
            Db::insert(self::TABLE, $columns + [
                'token' => Craft::$app->getSecurity()->generateRandomString(40),
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => StringHelper::UUID(),
            ]);
        } catch (IntegrityException) {
            return false;
        }

        return true;
    }
}
