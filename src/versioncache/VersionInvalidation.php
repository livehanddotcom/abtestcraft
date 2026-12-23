<?php

declare(strict_types=1);

namespace livehand\abtestcraft\versioncache;

use Craft;
use craft\db\Query;
use craft\elements\Entry;
use craft\services\Drafts;
use craft\services\Elements;
use craft\services\Entries;
use craft\services\Plugins;
use craft\services\ProjectConfig;
use craft\services\Revisions;
use craft\services\Sites;
use craft\services\Structures;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\edge\EdgeCopies;
use livehand\abtestcraft\helpers\FailOpen;
use livehand\abtestcraft\jobs\RebuildCascadeJob;
use livehand\abtestcraft\records\GoalRecord;
use livehand\abtestcraft\records\TestDescendantRecord;
use livehand\abtestcraft\records\TestRecord;
use putyourlightson\blitz\drivers\purgers\BaseCachePurger;
use putyourlightson\blitz\helpers\SiteUriHelper;
use yii\base\Event;
use yii\queue\Queue;

/** Retire the key first. Purging only reclaims files that are no longer addressable. */
final class VersionInvalidation
{
    /** Config files and deployed scripts can change without a settings save. */
    public static function configurationIsCurrent(ABTestCraft $plugin): bool
    {
        $cache = Craft::$app->getCache();
        $key = 'abtestcraft.version.configuration';
        $fingerprint = hash('sha256', serialize([
            $plugin->version,
            $plugin->getSettings()->getAttributes(),
            Craft::$app->getConfig()->getGeneral()->actionTrigger,
            hash_file('sha256', dirname(__DIR__) . '/web/assets/tracking/tracking.js'),
            hash_file('sha256', dirname(__DIR__) . '/services/PageVisitService.php'),
            hash_file('sha256', dirname(__DIR__) . '/services/ConsentService.php'),
        ]));
        if ($cache->get($key) === $fingerprint) {
            return true;
        }
        Generations::rotate();
        return $cache->set($key, $fingerprint, 0);
    }

    public static function register(): void
    {
        $changes = [TestRecord::EVENT_AFTER_INSERT, TestRecord::EVENT_AFTER_UPDATE, TestRecord::EVENT_AFTER_DELETE];
        foreach ($changes as $on) {
            Event::on(TestRecord::class, $on, static fn($e) => self::invalidate((int)$e->sender->id));
            Event::on(GoalRecord::class, $on, static fn($e) => self::invalidate((int)$e->sender->testId));
        }

        // Read old owners before a move, deletion or draft publication severs the association.
        $elements = [
            Elements::EVENT_BEFORE_SAVE_ELEMENT,
            Elements::EVENT_BEFORE_DELETE_ELEMENT, Elements::EVENT_AFTER_DELETE_ELEMENT,
            Elements::EVENT_AFTER_RESTORE_ELEMENT, Elements::EVENT_AFTER_SAVE_ELEMENT,
            Elements::EVENT_BEFORE_UPDATE_SLUG_AND_URI, Elements::EVENT_AFTER_UPDATE_SLUG_AND_URI,
        ];
        foreach ($elements as $on) {
            Event::on(Elements::class, $on, static fn($e) => self::entryChanged($e->element));
        }
        Event::on(Drafts::class, Drafts::EVENT_BEFORE_APPLY_DRAFT, static fn($e) => self::entryChanged($e->draft));
        Event::on(Drafts::class, Drafts::EVENT_AFTER_APPLY_DRAFT, static fn($e) => self::entryChanged($e->canonical));
        Event::on(Revisions::class, Revisions::EVENT_AFTER_REVERT_TO_REVISION, static function ($event) {
            self::entryChanged($event->canonical);
        });
        $moves = ['beforeMoveElement', 'afterMoveElement', 'beforeUpdateElement', 'afterUpdateElement'];
        foreach ([...$moves, 'afterInsertElement'] as $on) {
            Event::on(Structures::class, $on, static fn($e) => self::entryChanged($e->element));
        }
        foreach (['beforeMoveToSection', 'afterMoveToSection'] as $on) {
            Event::on(Entries::class, $on, static fn($e) => self::entryChanged($e->entry ?? null));
        }
        foreach ([Sites::EVENT_AFTER_SAVE_SITE, Sites::EVENT_AFTER_DELETE_SITE] as $on) {
            Event::on(Sites::class, $on, static fn() => self::invalidate());
        }
        Event::on(Queue::class, Queue::EVENT_AFTER_EXEC, static function ($event) {
            if ($event->job instanceof RebuildCascadeJob) {
                self::invalidate($event->job->testId);
            }
        });
        foreach ([Plugins::EVENT_BEFORE_DISABLE_PLUGIN, Plugins::EVENT_AFTER_ENABLE_PLUGIN] as $on) {
            Event::on(Plugins::class, $on, static function ($event) {
                if (in_array($event->plugin->handle, ['abtestcraft', 'blitz'], true)) {
                    self::invalidate();
                }
            });
        }
        // With Blitz's Cloudflare purger, a change shows at once in the copies there too
        Event::on(BaseCachePurger::class, 'beforePurgeCache', static function ($event) {
            $event->siteUris = FailOpen::run(
                'Clearing version copies at Cloudflare',
                static fn() => ABTestCraft::getInstance()->edgeCopies->isOn()
                    ? EdgeCopies::purged($event->siteUris)
                    : $event->siteUris,
                $event->siteUris,
            );
        });
        $project = Craft::$app->getProjectConfig();
        foreach (['abtestcraft', 'blitz'] as $plugin) {
            foreach (['', '.settings', '.enabled'] as $suffix) {
                $path = ProjectConfig::PATH_PLUGINS . '.' . $plugin . $suffix;
                $project->onUpdate($path, self::configurationChanged(...));
            }
        }
    }

    private static function configurationChanged(): void
    {
        self::invalidate();
    }

    private static function entryChanged(mixed $entry): void
    {
        if (!$entry instanceof Entry || !$entry->id) {
            return;
        }
        FailOpen::run('Refreshing version copies for an entry', static function () use ($entry) {
            $variants = ABTestCraft::getInstance()->variants;
            $ids = [];
            $seen = [];
            while ($entry instanceof Entry && !isset($seen[$entry->id])) {
                $seen[$entry->id] = true;
                if ($entry->draftId) {
                    array_push($ids, ...$variants->getTestIdsByDraftId((int)$entry->draftId));
                }
                $id = (int)$entry->getCanonicalId();
                array_push($ids, ...$variants->getTestIdsByEntryId($id));
                $tests = (new Query())->select('id')->from(TestRecord::tableName())
                    ->where(['controlEntryId' => $id])->column();
                $ancestors = (new Query())->select('testId')->from(TestDescendantRecord::tableName())
                    ->where(['descendantEntryId' => $id])->column();
                array_push($ids, ...$tests, ...$ancestors);
                $entry = $entry->getPrimaryOwnerId() ? $entry->getPrimaryOwner() : null;
            }
            foreach (array_unique($ids) as $testId) {
                self::invalidate((int)$testId);
            }
        });
    }

    public static function invalidate(int $id = 0): void
    {
        if (Craft::$app->getDb()->getTransaction() !== null) {
            FailOpen::run('Retiring version copies', static fn() => Generations::rotate($id));
        }
        FailOpen::afterCommit('Clearing version copies', static function () use ($id) {
            Generations::rotate($id);
            $blitz = Craft::$app->getPlugins()->getPlugin('blitz');
            if (!$blitz || !class_exists(SiteUriHelper::class)) {
                return;
            }
            $tag = $id ? VersionKey::tag($id) : 'abtc-versions';
            $uris = array_filter(SiteUriHelper::getSiteUrisFromTags([$tag]), static function ($uri) use ($id) {
                $path = explode('?', $uri->uri, 2)[0];
                return str_starts_with(basename($path), VersionKey::PREFIX . ($id ? $id . '-' : ''));
            });
            if ($uris) {
                $blitz->clearCache->clearUris($uris);
                $blitz->cachePurger->purgeUris($uris);
                $blitz->flushCache->flushUris($uris);
            }
        });
    }
}
