<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use DateTime;
use livehand\abtestcraft\jobs\CheckTestRulesJob;
use livehand\abtestcraft\records\TestRecord;

/**
 * Small key/value store for plugin state that isn't a setting, such as when
 * the weekly summary was last sent (table abtestcraft_state)
 */
class StateService extends Component
{
    public const TABLE = '{{%abtestcraft_state}}';

    /** Keys that end in a test's ID */
    private const TEST_PREFIXES = [
        CheckTestRulesJob::STATE_PREFIX,
        TrackingService::RULES_CHECKED_KEY,
        TestRulesService::START_RETRY_STATE_KEY,
        CascadeService::QUEUED_REBUILD_KEY,
        StatsService::LOOKS_KEY,
        StatsService::PAGE_CHANGES_KEY,
        StatsService::CROSS_CHECKS_KEY,
        PageVisitService::LANDINGS_KEY,
        NotificationService::DOUBT_SENT_KEY,
        RoutingService::TEMPLATE_USE_KEY,
    ];

    public function get(string $key): ?string
    {
        $value = (new Query())->select(['value'])->from(self::TABLE)->where(['key' => $key])->scalar();

        return $value === false || $value === null ? null : (string) $value;
    }

    public function set(string $key, string $value): void
    {
        // Audit columns set explicitly, so this doesn't depend on the
        // connection using Craft's command class (which adds them)
        $now = Db::prepareDateForDb(new DateTime());
        Db::upsert(
            self::TABLE,
            [
                'key' => $key,
                'value' => $value,
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => StringHelper::UUID(),
            ],
            ['value' => $value, 'dateUpdated' => $now],
            [],
            false
        );
    }

    /**
     * Set it unless it's there already (set by another request a moment ago, say)
     */
    public function add(string $key, string $value): bool
    {
        $now = Db::prepareDateForDb(new DateTime());

        return Db::upsert(self::TABLE, [
            'key' => $key,
            'value' => $value,
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => StringHelper::UUID(),
        ], false, [], false) > 0;
    }

    /**
     * Change it if it's still what it was: of several who do that at once, one does
     */
    public function replace(string $key, string $was, string $value): bool
    {
        return Db::update(
            self::TABLE,
            ['value' => $value, 'dateUpdated' => Db::prepareDateForDb(new DateTime())],
            ['key' => $key, 'value' => $was],
            [],
            false
        ) > 0;
    }

    /**
     * @param string[] $keys
     * @return array<string, string> Those that are set
     */
    public function getMany(array $keys): array
    {
        return $keys === [] ? [] : array_map('strval', (new Query())
            ->select(['key', 'value'])
            ->from(self::TABLE)
            ->where(['key' => $keys])
            ->pairs());
    }

    public function delete(string $key): void
    {
        Db::delete(self::TABLE, ['key' => $key]);
    }

    /** What begins with this and hasn't been set for so long, in seconds */
    public function deleteOld(string $prefix, int $age): int
    {
        return Db::delete(self::TABLE, ['and',
            ['like', 'key', "$prefix%", false],
            ['<', 'dateUpdated', Db::prepareDateForDb(new DateTime("-$age seconds"))],
        ]);
    }

    /**
     * What's remembered about one test ("rulesQueued.12"), for tests that no longer exist (R19-JG-7)
     */
    public function deleteForDeletedTests(): int
    {
        $ids = [];
        foreach ((new Query())->select(['key'])->from(self::TABLE)->column() as $key) {
            $isMatch = preg_match('/^(\w+\.)(\d+)$/', (string) $key, $match);
            if ($isMatch && in_array($match[1], self::TEST_PREFIXES, true)) {
                $ids[(string) $key] = (int) $match[2];
            }
        }
        if ($ids === []) {
            return 0;
        }
        $existing = TestRecord::find()->select(['id'])->where(['id' => array_values(array_unique($ids))])->column();
        $gone = array_keys(array_diff($ids, array_map('intval', $existing)));

        return $gone === [] ? 0 : Db::delete(self::TABLE, ['key' => array_map('strval', $gone)]);
    }
}
