<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\db\Connection;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\models\Settings;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\services\StateService;
use yii\db\Exception as DbException;

/**
 * Servers that each have a cache of their own (Craft's default is files on the server), and commands that have none or
 * can't write to it. What changes there isn't told to the other caches, whose ready pages would go on showing what was
 * there before. But they all have the same database: the last change has a name there, and the caches that were told of
 * it know that name. One that doesn't know it missed something. What that was isn't said, so all its ready pages go.
 *
 * (So they do when the whole database is another one: a backup of it, say.)
 */
final class OtherCaches
{
    /** The name of the last change in the database (StateService), and the last one a cache knows */
    public const LAST_CHANGE = 'abtestcraft.lastChange';

    /**
     * A cache also knows each new name by itself, for as long as naming a change can take, in seconds: others can be
     * named at the same moment. (Not longer: a backup that's put back has the name of the change before the last one.)
     */
    private const NEW_CHANGE = 'abtestcraft.newChange.';
    private const NAMING = 10;

    /** The last change a cache missed, for Diagnostics */
    private const MISSED = 'abtestcraft.missedChange';
    private const MISSED_LIFE = 7 * 86400;

    /** Every ready page has this cache tag */
    public const TAG = 'abtestcraft.ready';

    /** ... and those that show orders. (Craft's own tag for these is in the cache of any shop.) */
    public const ORDERS_TAG = 'abtestcraft.orders';

    /** How often to try again when another change is named at the same moment */
    private const TRIES = 5;

    /** MySQL's error for any other table while the site has some locked (`LOCK TABLES`), and how long to wait for one */
    private const HAS_OTHERS_LOCKED = 1100;
    private const WAIT = 2;

    /** The ID of the name's row on Postgres: none that a row gets by itself */
    private const ROW_ID = -1;

    /** Something changed, and it's there for everyone. $isToldHere: whether this process's cache was told of it. */
    public static function tell(bool $isToldHere = true): void
    {
        $what = $isToldHere ? self::class : self::class . ' (also here)';
        if (!self::isOn() || !CommittedChanges::isNews($what)) {
            return;
        }
        $run = static fn(\Closure $name): bool => FailOpen::run(
            'Telling other servers that something changed',
            $name,
            false,
        );
        // (If this cache can't take the name, no cache knows it)
        $isNamed = static fn(): bool => ($isToldHere && $run(static fn() => self::name()))
            || $run(static fn() => self::nameForAll());
        SitesTurn::afterCommit(static function () use ($isNamed, $what): void {
            if (!$isNamed()) {
                // (The plugin's table can be out of reach only for now: while the site has others locked, say)
                SitesTurn::atTheEnd($what, $isNamed);
            }
        });
    }

    /**
     * Only drafts changed: visitors see those that are variants. (While an editor writes, Craft saves theirs every few
     * seconds.)
     *
     * @param int[] $ids
     */
    public static function tellOfDrafts(array $ids): void
    {
        if (!self::isOn() || !CommittedChanges::isNews(self::class . ' ' . implode(' ', $ids))) {
            return;
        }
        SitesTurn::afterCommit(static function () use ($ids): void {
            if (FailOpen::run('Looking for a changed variant', static fn() => self::areShown($ids), true)) {
                self::tell();
            }
        });
    }

    /**
     * Whether something that changes with every cart can be on their pages: when it's on one here, or when this cache
     * has none to tell by
     *
     * @param string $tag A cache tag that's only there if a page has it
     */
    public static function mayShow(string $tag): bool
    {
        return CacheTags::timeOf($tag) !== '' || CacheTags::timeOf(self::TAG) === '';
    }

    /**
     * Whether this cache missed a change. If so its ready pages are dropped, and those being made aren't kept.
     *
     * @param mixed $known What the cache had for LAST_CHANGE, a moment ago
     */
    public static function hasMissedOne(mixed $known): bool
    {
        $last = self::last();
        if (self::isKnown($last, $known)) {
            return false;
        }
        self::catchUp($last, $known);
        self::writeDown($last);

        return true;
    }

    /** Where a cache has a new name (two letters tell those of one moment apart, and there aren't many such entries) */
    public static function keyOfNew(string $name): string
    {
        return self::NEW_CHANGE . substr($name, 0, 2);
    }

    /** @return array{at: int, by: string}|null When this cache last missed a change, and the server that made it */
    public static function lastMissed(): ?array
    {
        $missed = Craft::$app->getCache()->get(self::MISSED);

        return is_array($missed) ? $missed : null;
    }

    private static function isOn(): bool
    {
        $settings = ABTestCraft::getInstance()?->getSettings();

        return $settings instanceof Settings && $settings->versionCache;
    }

    /** @param int[] $draftIds */
    private static function areShown(array $draftIds): bool
    {
        return (new Query())
            ->from(['v' => '{{%abtestcraft_variants}}'])
            ->innerJoin(['t' => '{{%abtestcraft_tests}}'], '[[t.id]] = [[v.testId]]')
            ->where(['v.draftId' => $draftIds, 't.status' => Test::STATUS_RUNNING])
            ->exists();
    }

    /** The last change's name; '' if there was none yet. (A copy of the database can be behind.) */
    private static function last(): string
    {
        $state = ABTestCraft::getInstance()->state;

        return (string) Craft::$app->getDb()->usePrimary(static fn() => $state->get(self::LAST_CHANGE));
    }

    /** @param mixed $known What this cache had for LAST_CHANGE before the last change was looked up */
    private static function isKnown(string $last, mixed $known): bool
    {
        return $last === (is_array($known) ? $known[0] : '') || self::isNew($last);
    }

    /** Whether this cache was told of a change just now */
    private static function isNew(string $name): bool
    {
        return Craft::$app->getCache()->get(self::keyOfNew($name)) === $name;
    }

    /** What this cache knows. (By now there can be a newer one that was written down before this.) */
    private static function writeDown(string $name): void
    {
        do {
            $written = $name;
            Craft::$app->getCache()->set(self::LAST_CHANGE, [$written], 0);
            $name = self::last();
        } while ($name !== $written && self::isNew($name));
    }

    /** This cache missed the last change, or was just emptied */
    private static function catchUp(string $last, mixed $known): void
    {
        if (is_array($known)) {
            $missed = ['at' => time(), 'by' => explode(' ', $last, 2)[1] ?? ''];
            Craft::$app->getCache()->set(self::MISSED, $missed, self::MISSED_LIFE);
        }
        CacheTags::drop([self::TAG]);
    }

    /** Give the last change a name that this cache knows */
    private static function name(): true
    {
        $cache = Craft::$app->getCache();
        for ($try = 0; $try < self::TRIES; $try++) {
            $known = $cache->get(self::LAST_CHANGE);
            $last = self::last();
            $name = self::newName();
            if (!self::isKnown($last, $known)) {
                // (It was told of this one, but not of an earlier one)
                self::catchUp($last, $known);
            }
            // It knows the name before anyone can ask for it
            $cache->set(self::keyOfNew($name), $name, self::NAMING);
            if (self::replace($last, $name)) {
                self::writeDown($name);

                return true;
            }
        }

        // Someone else is quicker each time
        return self::nameForAll();
    }

    /** Give it one that none knows */
    private static function nameForAll(): true
    {
        /** @var Connection $db */
        $db = Craft::$app->getDb();
        try {
            self::writeForAll($db);
        } catch (DbException $e) {
            if (($e->errorInfo[1] ?? null) !== self::HAS_OTHERS_LOCKED) {
                throw $e;
            }
            // On a connection without these locks: the site may never unlock its tables
            $db = clone $db;
            try {
                $db->createCommand(sprintf('SET SESSION lock_wait_timeout = %d', self::WAIT))->execute();
                self::writeForAll($db);
            } finally {
                $db->close();
            }
        }

        return true;
    }

    /** Takes no cache: that can be what's out of reach. (Craft keeps what it knows of the plugin's table in it.) */
    private static function writeForAll(Connection $db): void
    {
        $isCached = $db->enableSchemaCache;
        $db->enableSchemaCache = false;
        try {
            $name = self::newName();
            if (!self::update($name, db: $db) && !self::add($name, $db)) {
                // (Someone else added the first one at the same moment)
                self::update($name, db: $db);
            }
        } finally {
            $db->enableSchemaCache = $isCached;
        }
    }

    private static function newName(): string
    {
        return StringHelper::randomString(12) . ' ' . gethostname() . ' (' . PHP_SAPI . ')';
    }

    /** Whether nothing else was named since */
    private static function replace(string $last, string $name): bool
    {
        return ($last === '' && self::add($name)) || self::update($name, ['value' => $last]);
    }

    /**
     * Name the first change of all. Whoever made it may ask for "the last ID" next, without saying of which table: on
     * Postgres that's the last number any table took for a new row, so this one takes none.
     */
    private static function add(string $name, ?Connection $db = null): bool
    {
        $now = Db::prepareDateForDb(new \DateTime());
        $id = Craft::$app->getDb()->getIsPgsql() ? ['id' => self::ROW_ID] : [];

        return Db::upsert(StateService::TABLE, $id + [
            'key' => self::LAST_CHANGE,
            'value' => $name,
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => StringHelper::UUID(),
        ], false, [], false, $db) > 0;
    }

    /** @param array<string, string> $if */
    private static function update(string $name, array $if = [], ?Connection $db = null): bool
    {
        return Db::update(
            StateService::TABLE,
            ['value' => $name, 'dateUpdated' => Db::prepareDateForDb(new \DateTime())],
            ['key' => self::LAST_CHANGE] + $if,
            [],
            false,
            $db,
        ) > 0;
    }
}
