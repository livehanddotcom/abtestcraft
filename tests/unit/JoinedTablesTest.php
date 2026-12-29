<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use craft\elements\db\ElementQuery;
use livehand\abtestcraft\readypages\JoinedTables;

/**
 * What an element query reads that isn't about the elements it finds, by the names tables have in it. One missed here,
 * and a list would stay as it was. One too many, and any change to the site would drop the page.
 */
final class JoinedTablesTest extends Unit
{
    /** As Craft sends it: %1$s before the names of the site's tables, and what's joined (2) and looked for (3) */
    private const QUERY = 'SELECT "elements"."id", "elements_sites"."title" FROM (SELECT "elements"."id" AS "elementsId",'
        . ' "elements_sites"."id" AS "siteSettingsId" FROM "%1$selements" "elements"'
        . ' INNER JOIN "%1$selements_sites" "elements_sites" ON "elements_sites"."elementId" = "elements"."id"'
        . ' INNER JOIN "%1$sentries" "entries" ON "entries"."id" = "elements"."id" %2$s'
        . ' WHERE ("elements"."enabled"=TRUE) %3$s ORDER BY "entries"."postDate" DESC LIMIT 10) "subquery"'
        . ' INNER JOIN "%1$selements" "elements" ON "elements"."id" = "subquery"."elementsId"'
        . ' INNER JOIN "%1$selements_sites" "elements_sites" ON "elements_sites"."id" = "subquery"."siteSettingsId"'
        . ' INNER JOIN "%1$sentries" "entries" ON "entries"."id" = "subquery"."elementsId" %2$s'
        . ' ORDER BY "entries"."postDate" DESC';

    /**
     * @dataProvider queries
     * @param string[] $added
     * @param string[] $ofOthers
     */
    public function testWhatIsJoined(string $joined, string $lookedFor, array $added, array $ofOthers = []): void
    {
        foreach (['', 'craft_'] as $prefix) {
            $whole = static fn(array $tables): array => array_map(static fn(string $table) => $prefix . $table, $tables);
            $parts = [strtr($joined, ['%' => $prefix]), strtr($lookedFor, ['%' => $prefix])];
            $tables = new JoinedTables(sprintf(self::QUERY, $prefix, ...$parts), false);
            $this->assertSame($whole($added), $tables->added);
            $this->assertSame($whole($ofOthers), $tables->ofOthers);
        }
    }

    /** @return array<string, array{0: string, 1: string, 2: string[], 3?: string[]}> */
    public static function queries(): array
    {
        $exists = static fn(string $from): string => "AND (EXISTS (SELECT * FROM $from WHERE 1 = 1))";

        return [
            'nothing' => ['', '', []],
            // Craft's own
            'its place in a structure, its drafts' => [
                'LEFT JOIN "%structureelements" "structureelements" ON 1 = 1 LEFT JOIN "%drafts" "drafts" ON 1 = 1'
                    . ' INNER JOIN "%elements_owners" "elements_owners" ON 1 = 1'
                    . ' INNER JOIN "%elements" "owners" ON 1 = 1',
                '',
                [],
            ],
            'files' => ['INNER JOIN `%volumefolders` `volumeFolders` ON 1 = 1', '', []],
            'by an author, or their group' => [
                '',
                $exists('"%entries_authors" "entries_authors1" INNER JOIN "%usergroups_users" "usergroups_users1" ON 1 = 1'),
                [],
            ],
            'users in some groups' => ['', $exists('"%usergroups_users" "ugu0"') . $exists('"%usergroups_users" "g_u"'), []],
            'related to something' => [
                '',
                $exists('"%relations" "sources1" INNER JOIN "%entries" "target_nestedelements1" ON 1 = 1'
                    . ' INNER JOIN "%elements" "target_containerelements1" ON 1 = 1')
                    . $exists('"%relations" "relations_zqxjkvbpwy"'),
                [],
            ],
            'on one site only' => ['', 'AND "elements_sites"."id" = (SELECT 1 FROM "%elements" "subElements")', []],
            // ... that goes by others
            'with a block related to something' => [
                '',
                $exists('"%entries" "source_nestedelements2" INNER JOIN "%elements" "source_containerelements2"'
                    . ' ON 1 = 1 INNER JOIN "%relations" "nestedelement_targets2" ON 1 = 1'),
                [],
                ['entries', 'elements', 'relations'],
            ],
            'with something in a field' => [
                '',
                $exists('"%relations" "relations_tags_zqxjk" INNER JOIN "%elements" "elements_tags_zqxjk" ON 1 = 1'
                    . ' LEFT JOIN "%elements_sites" "elements_sites_tags_zqxjk" ON 1 = 1'),
                [],
                ['relations', 'elements', 'elements_sites'],
            ],
            'with blocks' => [
                '',
                $exists('"%entries" "entries_page_blocks_vbpwy" INNER JOIN "%elements_owners"'
                    . ' "elements_owners_page_blocks_vbpwy" ON 1 = 1'),
                [],
                ['entries', 'elements_owners'],
            ],
            'whose owners are there' => [
                '',
                $exists('"%elements_owners" "public_owners_1" INNER JOIN "%elements" "public_owner_elements_1" ON 1 = 1'
                    . ' INNER JOIN "%elements_sites" "public_owner_sites_1" ON 1 = 1'),
                [],
                ['elements_owners', 'elements', 'elements_sites'],
            ],
            'by what another of them finds' => [
                '',
                'AND "elements"."id" IN (SELECT "elements"."id" FROM (SELECT "elements"."id" AS "elementsId"'
                    . ' FROM "%elements" "elements") "subquery" INNER JOIN "%elements" "elements" ON 1 = 1)',
                [],
            ],
            "by what a query of the site's own finds" => [
                '',
                'AND "elements"."id" IN (SELECT "elements"."id" FROM "%elements" "elements")',
                [],
                ['elements'],
            ],
            // The site's
            'by the title of another' => [
                'LEFT JOIN "%elements_sites" "venue" ON "venue"."elementId" = "entries"."id"',
                '',
                ['elements_sites'],
            ],
            'by a name like one of Craft\'s' => [
                'LEFT JOIN "%elements_sites" "elements_sites_venue" ON 1 = 1',
                '',
                ['elements_sites'],
            ],
            'without another name' => ['LEFT JOIN "%users" ON "users"."id" = 1', '', ['users']],
            'as text' => [
                'LEFT JOIN %elements_sites venue ON 1 = 1',
                'AND elements.id IN (SELECT r.targetId FROM %relations r)',
                ['elements_sites', 'relations'],
            ],
            "a plugin's" => ['LEFT JOIN "%shop_products" "p" ON 1 = 1', '', ['shop_products']],
        ];
    }

    /** Craft counts what a query finds without the outer one */
    public function testWhatIsReadToCount(): void
    {
        $count = 'SELECT COUNT(*) FROM "elements" "elements" INNER JOIN "elements_sites" "elements_sites" ON 1 = 1';
        $this->assertSame([], (new JoinedTables($count, false))->ofOthers);
        $sql = "$count WHERE \"elements\".\"id\" IN (SELECT \"id\" FROM \"elements\" \"elements\")";
        $this->assertSame(['elements'], (new JoinedTables($sql, false))->ofOthers);
        $query = sprintf(self::QUERY, '', '', '');
        $this->assertSame([], (new JoinedTables("$count WHERE EXISTS ($query)", false))->ofOthers);
    }

    public function testWhatIsntCraftsIsTheSites(): void
    {
        $joined = 'LEFT JOIN "legacy"."venues" "v" ON 1 = 1 LEFT JOIN "users" "users" ON 1 = 1';
        $tables = new JoinedTables(sprintf(self::QUERY, 'craft_', $joined, ''), false);
        $this->assertSame(['venues', 'legacy.venues', 'users'], $tables->added);
        $this->assertSame([], $tables->ofOthers);
    }

    /**
     * A plugin's own query calls its tables what it likes, and says how they're joined
     *
     * @dataProvider pluginsQueries
     * @param string[] $ofOthers
     */
    public function testWhatAPluginsQueryReads(string $joined, array $ofOthers, bool $hasOwners = false): void
    {
        $query = (new \ReflectionClass(PluginsQuery::class))->newInstanceWithoutConstructor();
        foreach (['', 'craft_'] as $prefix) {
            $sql = sprintf(self::QUERY, $prefix, strtr($joined, ['%' => $prefix]), '');
            $tables = $query->read($sql, $hasOwners);
            $this->assertSame([], $tables->added);
            $this->assertSame(array_map(static fn($table) => $prefix . $table, $ofOthers), $tables->ofOthers);
        }
    }

    /** @return array<string, array{0: string, 1: string[], 2?: bool}> */
    public static function pluginsQueries(): array
    {
        $places = 'LEFT JOIN "%structureelements" "structureelements" ON 1 = 1 LEFT JOIN "%structures" ON 1 = 1 ';
        $ticket = 'INNER JOIN "%tickets" "tickets" ON "tickets"."id" = "elements"."id" ';
        $event = 'LEFT JOIN "%events" "events" ON "events"."id" = "tickets"."eventId"'
            . ' LEFT JOIN `%elements_sites` `event_sites` ON `event_sites`.`elementId` = `events`.`id`';

        return [
            'about what it finds' => [$places . $ticket . 'INNER JOIN `%prices` `prices` ON `elements`.`id` = `prices`.`id`', []],
            "and something they're for" => [$places . $ticket . $event, ['events', 'elements_sites']],
            "and it's known what that is" => [$ticket . $event, [], true],
            'and who' => [$ticket . 'LEFT JOIN "%users" "users" ON "users"."id" = "tickets"."buyerId"', ['users']],
        ];
    }
}

final class PluginsQuery extends ElementQuery
{
    public function read(string $sql, bool $hasOwners): JoinedTables
    {
        return new JoinedTables($sql, $hasOwners);
    }
}
