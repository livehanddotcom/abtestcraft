<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\models\Settings;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\services\StateService;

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
    /** The name of the last change in the database (StateService), and the names a cache knows */
    public const LAST_CHANGE = 'abtestcraft.lastChange';

    /** The last change a cache missed, for Diagnostics */
    private const MISSED = 'abtestcraft.missedChange';
    private const MISSED_LIFE = 7 * 86400;

    /** Every ready page has this cache tag */
    public const TAG = 'abtestcraft.ready';

    /** ... and those that show orders. (Craft's own tag for these is in the cache of any shop.) */
    public const ORDERS_TAG = 'abtestcraft.orders';

    /** How often to try again when another change is named at the same moment */
    private const TRIES = 5;

    /** While a change is being named, in seconds, a cache that knows the new name goes by the one before it as well */
    private const NAMING = 10;

    /** Something changed, and it's there for everyone. $isToldHere: whether this process's cache was told of it. */
    public static function tell(bool $isToldHere = true): void
    {
        if (self::isOn() && CommittedChanges::isNews($isToldHere ? self::class : self::class . ' (also here)')) {
            FailOpen::run('Telling other servers that something changed', static fn() => self::name($isToldHere));
        }
    }

    /**
     * Only drafts changed: visitors see those that are variants. (While an editor writes, Craft saves theirs every few
     * seconds.)
     *
     * @param int[] $ids
     */
    public static function tellOfDrafts(array $ids): void
    {
        $isNews = self::isOn() && CommittedChanges::isNews(self::class . ' ' . implode(' ', $ids));
        if ($isNews && FailOpen::run('Looking for a changed variant', static fn() => self::areShown($ids), true)) {
            self::tell();
        }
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
     * @param mixed $known What the cache has for LAST_CHANGE
     */
    public static function hasMissedOne(mixed $known): bool
    {
        $last = self::last();
        if (self::isKnown($last, $known)) {
            return false;
        }
        self::catchUp($last, $known);
        Craft::$app->getCache()->set(self::LAST_CHANGE, [$last], 0);

        return true;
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

    /** @param mixed $known What a cache has for LAST_CHANGE: a name, or two and when the second was new */
    private static function isKnown(string $last, mixed $known): bool
    {
        [$name, $newer, $since] = (is_array($known) ? $known : ['']) + ['', null, 0];

        // (Later than that it's a backup from before the newer change that was put back)
        return $last === ($newer ?? $name) || ($last === $name && time() - $since <= self::NAMING);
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

    private static function name(bool $isToldHere): void
    {
        $cache = Craft::$app->getCache();
        for ($try = 0; $try < self::TRIES; $try++) {
            $last = self::last();
            $name = self::newName();
            if ($isToldHere) {
                $known = $cache->get(self::LAST_CHANGE);
                if (!self::isKnown($last, $known)) {
                    // (It was told of this one, but not of an earlier one)
                    self::catchUp($last, $known);
                }
                // It knows the name before anyone can ask for it
                $cache->set(self::LAST_CHANGE, [$last, $name, time()], 0);
            }
            if (self::replace($last, $name)) {
                return;
            }
        }
        // Someone else is quicker each time: then no cache knows it
        ABTestCraft::getInstance()->state->set(self::LAST_CHANGE, self::newName());
    }

    private static function newName(): string
    {
        return StringHelper::randomString(12) . ' ' . gethostname() . ' (' . PHP_SAPI . ')';
    }

    /** Whether nothing else was named since */
    private static function replace(string $last, string $name): bool
    {
        if ($last === '' && ABTestCraft::getInstance()->state->add(self::LAST_CHANGE, $name)) {
            return true;
        }

        return Db::update(
            StateService::TABLE,
            ['value' => $name, 'dateUpdated' => Db::prepareDateForDb(new \DateTime())],
            ['key' => self::LAST_CHANGE, 'value' => $last],
            [],
            false,
        ) > 0;
    }
}
