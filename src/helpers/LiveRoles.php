<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use craft\db\Query;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\models\Variant;
use livehand\abtestcraft\records\TestRecord;
use livehand\abtestcraft\services\AssignmentService;
use livehand\abtestcraft\services\VariantsService;
use yii\db\Expression;

/**
 * How pages take part in tests that are running or showing their winning variant to everyone: as a test's original
 * page, as a page below one ("Use a different entry"), or as a variant's own page.
 *
 * Each part is at least as wide as the lookup it stands in for (the running and served-winner lookups by original page,
 * by page below, and by variant page), so a false part means that lookup finds nothing.
 *
 * @phpstan-type Roles array{control: bool, descendant: bool, variant: bool}
 * @phpstan-type SiteRoles array{pages: array<int, int>, isWhole: bool, handles: array<string, true>}
 */
final class LiveRoles
{
    private const CONTROL = 1;
    private const DESCENDANT = 2;
    private const VARIANT = 4;

    /**
     * One page's, from the database, in one query
     *
     * @return Roles
     */
    public static function ofPage(int $entryId, int $siteId): array
    {
        $control = self::originals($siteId, self::CONTROL)->andWhere(['t.controlEntryId' => $entryId]);
        $descendant = self::pagesBelow($siteId, self::DESCENDANT)->andWhere(['td.descendantEntryId' => $entryId]);
        $variant = self::variants($siteId, self::VARIANT)->andWhere(['v.entryId' => $entryId]);

        return self::fromBits(array_reduce(
            $control->union($descendant, true)->union($variant, true)->column(),
            static fn(int $all, mixed $role): int => $all | (int) $role,
            0,
        ));
    }

    /**
     * All of a site's pages in live tests, from the database: for a map kept in Craft's cache (PageCacheService), as
     * most pages are in none
     *
     * @param int $limit At most this many pages below tested ones
     * @return SiteRoles The pages' roles by entry ID, whether that's all of them, and the handles of the tests that are
     *         known not to be running in any other way: live ones, and ones that have ended
     */
    public static function ofSite(int $siteId, int $limit): array
    {
        $below = self::pagesBelow($siteId, 'td.descendantEntryId')->distinct()->limit($limit + 1)->column();
        $found = [
            self::CONTROL => self::originals($siteId, 't.controlEntryId')->column(),
            self::DESCENDANT => array_slice($below, 0, $limit),
            self::VARIANT => self::variants($siteId, 'v.entryId')->andWhere(['not', ['v.entryId' => null]])->column(),
        ];
        $pages = [];
        foreach ($found as $role => $ids) {
            foreach ($ids as $id) {
                $pages[(int) $id] = ($pages[(int) $id] ?? 0) | $role;
            }
        }
        $handles = (new Query())
            ->select(['handle'])
            ->from([TestRecord::tableName()])
            ->where(['siteId' => $siteId, 'dateDeleted' => null])
            ->andWhere(['status' => [Test::STATUS_RUNNING, Test::STATUS_COMPLETED]])
            ->column();

        return [
            'pages' => $pages,
            'isWhole' => count($below) <= $limit,
            'handles' => array_fill_keys(array_map('strval', $handles), true),
        ];
    }

    /**
     * One page's, by what ofSite() found. Null when that can't say: it's only part of the site's pages, or this visitor
     * is in a test that wasn't there yet. (Changes to tests are told through Craft's cache. A site whose servers don't
     * share it learns of them a few minutes late, and someone who's in a new test already must keep their version.)
     *
     * @param SiteRoles $site
     * @return Roles|null
     */
    public static function known(array $site, int $entryId, int $siteId): ?array
    {
        $bits = $site['pages'][$entryId] ?? 0;
        if (!$site['isWhole'] && ($bits & self::DESCENDANT) === 0) {
            return null;
        }
        $prefix = AssignmentService::testCookiePrefix($siteId);
        foreach (array_keys($_COOKIE) as $name) {
            $name = (string) $name;
            if (str_starts_with($name, $prefix) && !isset($site['handles'][substr($name, strlen($prefix))])) {
                return null;
            }
        }

        return self::fromBits($bits);
    }

    /** @param int|string $select The column to select, or the role */
    private static function originals(int $siteId, int|string $select): Query
    {
        return self::live($select)->andWhere(['t.siteId' => $siteId]);
    }

    /** (Not by the test's site: the lookup for pages below doesn't filter on it either) */
    private static function pagesBelow(int $siteId, int|string $select): Query
    {
        return self::live($select)
            ->innerJoin(['td' => '{{%abtestcraft_test_descendants}}'], '[[td.testId]] = [[t.id]]')
            ->andWhere(['td.siteId' => $siteId]);
    }

    private static function variants(int $siteId, int|string $select): Query
    {
        return self::live($select)
            ->innerJoin(['v' => VariantsService::TABLE], '[[v.testId]] = [[t.id]]')
            ->andWhere(['t.siteId' => $siteId]);
    }

    private static function live(int|string $select): Query
    {
        return (new Query())
            ->select([is_int($select) ? new Expression((string) $select) : $select])
            ->from(['t' => TestRecord::tableName()])
            ->where(['t.dateDeleted' => null])
            ->andWhere(['or',
                ['t.status' => Test::STATUS_RUNNING],
                ['t.status' => Test::STATUS_COMPLETED, 't.serveWinner' => true, 't.winnerVariant' => Variant::KEYS],
            ]);
    }

    /** @return Roles */
    private static function fromBits(int $bits): array
    {
        return [
            'control' => ($bits & self::CONTROL) !== 0,
            'descendant' => ($bits & self::DESCENDANT) !== 0,
            'variant' => ($bits & self::VARIANT) !== 0,
        ];
    }
}
