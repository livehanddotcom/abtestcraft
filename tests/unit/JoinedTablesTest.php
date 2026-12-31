<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use craft\elements\db\ElementQuery;
use craft\elements\db\EntryQuery;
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
            $this->assertSame($whole($added), $tables->added());
            $this->assertSame($whole($ofOthers), $tables->ofOthers());
        }
    }

    /** @return array<string, array{0: string, 1: string, 2: string[], 3?: string[]}> */
    public static function queries(): array
    {
        $exists = static fn(string $from, string $where = '1 = 1'): string
            => "AND (EXISTS (SELECT * FROM $from WHERE $where))";
        $author = '"%entries_authors" "entries_authors"';
        $relations = '"%relations" "relations"';
        $owners = 'INNER JOIN "%elements" "owners" ON "owners"."id" = "entries"."primaryOwnerId"';

        $inField = static fn(string $field): array => [
            "with something in a field ($field)" => [
                '',
                $exists("\"%relations\" \"relations_{$field}_zqxjk\" INNER JOIN \"%elements\" \"elements_{$field}_zqxjk\""
                    . " ON 1 = 1 LEFT JOIN \"%elements_sites\" \"elements_sites_{$field}_zqxjk\" ON 1 = 1"),
                [],
                ['relations', 'elements', 'elements_sites'],
            ],
            "with blocks ($field)" => [
                '',
                $exists("\"%entries\" \"entries_{$field}_vbpwy\" INNER JOIN \"%elements_owners\""
                    . " \"elements_owners_{$field}_vbpwy\" ON 1 = 1"),
                [],
                ['entries', 'elements_owners'],
            ],
            "with something in a block of fields ($field)" => [
                '',
                $exists("\"%contentblocks\" \"contentblocks_{$field}_zqxjk\" INNER JOIN \"%elements_sites\""
                    . " \"elements_sites_{$field}_zqxjk\" ON 1 = 1", 'EXISTS (SELECT * FROM "%elements" "elements"'
                    . ' INNER JOIN "%elements_sites" "elements_sites" ON "elements_sites"."elementId" = "elements"."id"'
                    . " WHERE (\"elements_sites\".\"id\" = \"elements_sites_{$field}_zqxjk\".\"id\")"
                    . ' AND (("elements_sites"."content" IS NOT NULL) OR (1 = 0)))'),
                [],
                ['elements', 'elements_sites', 'contentblocks'],
            ],
        ];

        return [
            'nothing' => ['', '', []],
            // Craft's own
            'its place in a structure, its drafts' => [
                'LEFT JOIN "%structureelements" "structureelements" ON ("structureelements"."elementId" = "elements"."id")'
                    . ' AND (EXISTS (SELECT * FROM "%structures" WHERE ("id" = "structureelements"."structureId")))'
                    . ' LEFT JOIN "%drafts" "drafts" ON "drafts"."id" = "elements"."draftId"'
                    . ' LEFT JOIN "%revisions" "revisions" ON "revisions"."id" = "elements"."revisionId"',
                'AND (("elements"."draftId" IS NULL) OR ("drafts"."provisional"=FALSE))',
                [],
            ],
            'what it is in' => [
                'INNER JOIN "%elements_owners" "elements_owners" ON ("elements_owners"."elementId" = "elements"."id")'
                    . " AND (\"elements_owners\".\"ownerId\" = \"entries\".\"primaryOwnerId\") $owners",
                'AND ("owners"."draftId" IS NULL) AND ("owners"."revisionId" IS NULL)',
                [],
            ],
            'files' => [
                'INNER JOIN `%assets` `assets` ON `assets`.`id` = `elements`.`id`'
                    . ' LEFT JOIN `%assets_sites` `assets_sites` ON (`assets_sites`.`assetId` = `assets`.`id`)'
                    . ' AND (`assets_sites`.`siteId` = `elements_sites`.`siteId`)'
                    . ' INNER JOIN `%volumefolders` `volumeFolders` ON `volumeFolders`.`id` = `assets`.`folderId`',
                '',
                [],
            ],
            'by an author, or their group' => [
                '',
                $exists($author, '("entries"."id" = "entries_authors"."entryId") AND ("authorId"=5)')
                    . $exists('"%entries_authors" "entries_authors1" INNER JOIN "%usergroups_users" "usergroups_users1" ON 1 = 1'),
                [],
            ],
            'who wrote one of them' => [
                '',
                $exists($author, '("entryId"=:qp3) AND ("entries_authors"."authorId" = "users"."id")'),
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
            'with something in one of some fields' => [
                '',
                "AND (\"elements\".\"id\" IN (SELECT \"relations\".\"sourceId\" FROM $relations"
                    . ' INNER JOIN "%elements" "sources" ON "sources"."id" = "relations"."sourceId"'
                    . ' WHERE ("relations"."targetId" IN (5, 6)) AND ("sources"."fieldLayoutId"=7)))',
                [],
            ],
            'on one site only' => [
                '',
                'AND ("elements_sites"."id" = (SELECT "elements_sites"."id" FROM "%elements" "subElements"'
                    . ' INNER JOIN "%elements_sites" "elements_sites" ON "elements_sites"."elementId" = "subElements"."id"'
                    . ' INNER JOIN "%entries" "entries" ON "entries"."id" = "subElements"."id"'
                    . " WHERE (\"subElements\".\"enabled\"=TRUE) {$exists($author, '"entries"."id" = "entries_authors"."entryId"')}"
                    . ' AND ("subElements"."id" = "elements"."id")'
                    . ' ORDER BY case when "elements_sites"."siteId" = 1 then 0 else 1 end LIMIT 1))',
                [],
            ],
            '... since Craft 5.12.9' => [
                '',
                'AND ("elements_sites"."id" = (SELECT "uniqueSites"."id" FROM (SELECT "elements_sites"."id",'
                    . ' "elements_sites"."elementId", case when "elements_sites"."siteId" = 1 then 0 else 1 end'
                    . ' AS "sitePriority" FROM "%elements" "elements"'
                    . ' INNER JOIN "%elements_sites" "elements_sites" ON "elements_sites"."elementId" = "elements"."id"'
                    . ' INNER JOIN "%entries" "entries" ON "entries"."id" = "elements"."id"'
                    . " WHERE (\"elements\".\"enabled\"=TRUE) {$exists($author, '"entries"."id" = "entries_authors"."entryId"')})"
                    . ' "uniqueSites" WHERE "uniqueSites"."elementId" = "elements"."id"'
                    . ' ORDER BY "uniqueSites"."sitePriority", "uniqueSites"."id" LIMIT 1))',
                [],
            ],
            // ... that goes by others
            'with a block related to something' => [
                '',
                $exists('"%entries" "source_nestedelements2" INNER JOIN "%elements" "source_containerelements2"'
                    . ' ON 1 = 1 INNER JOIN "%relations" "nestedelement_targets2" ON 1 = 1'),
                [],
                ['entries', 'elements', 'relations'],
            ],
            // (With the field's handle, or its ID since Craft 5.12.9)
            ...$inField('page_tags'),
            ...$inField('12'),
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
                    . ' FROM "%elements" "elements") "subquery" INNER JOIN "%elements" "elements"'
                    . ' ON "elements"."id" = "subquery"."elementsId")',
                [],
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
            // ... by the names that the tables have
            'what it links to' => ['', $exists($relations, '"relations"."sourceId" = "elements"."id"'), []],
            '... in a list' => [
                '',
                "AND elements.id NOT IN (SELECT DISTINCT relations.sourceId FROM $relations WHERE \"targetId\" = 5)",
                [],
            ],
            'what links to it' => ['', $exists($relations, '"relations"."targetId" = "elements"."id"'), ['relations']],
            '... in a list of them' => [
                '',
                "AND elements.id IN (SELECT relations.targetId FROM $relations)",
                ['relations'],
            ],
            'what one of them links to' => [
                '',
                $exists($relations, '("relations"."sourceId"=:qp3) AND ("relations"."targetId" = "elements"."id")'),
                [],
            ],
            '... or some' => [
                '',
                $exists($relations, '("sourceId" IN (:qp3, :qp4)) AND ("relations"."targetId" = "elements"."id")'),
                [],
            ],
            '... or not that one' => [
                '',
                $exists($relations, '("sourceId" != 5) AND ("relations"."targetId" = "elements"."id")')
                    . $exists($relations, '("sourceId" NOT IN (5, 6)) AND ("relations"."targetId" = "elements"."id")'),
                ['relations'],
            ],
            '... or one like that' => [
                '',
                $exists($relations, '("sourceId" = "sortOrder") AND ("relations"."targetId" = "elements"."id")'),
                ['relations'],
            ],
            '... joined' => ["INNER JOIN $relations ON \"relations\".\"targetId\" = \"elements\".\"id\"", '', ['relations']],
            '... counted' => [
                '',
                "AND ((SELECT COUNT(*) FROM $relations WHERE \"relations\".\"targetId\" = \"elements\".\"id\") > 2)",
                ['relations'],
            ],
            'links either way' => [
                '',
                $exists($relations, '("relations"."sourceId" = "elements"."id") OR ("relations"."targetId" = "elements"."id")'),
                ['relations'],
            ],
            'with the most links' => [
                '',
                "AND elements.id IN (SELECT relations.sourceId FROM $relations GROUP BY relations.sourceId"
                    . ' ORDER BY COUNT(*) DESC LIMIT 5)',
                ['relations'],
            ],
            "something else that's in such a list" => [
                '',
                "AND entries.typeId IN (SELECT relations.sourceId FROM $relations)",
                ['relations'],
            ],
            'by an author, and who has written anything' => [
                '',
                $exists($author, '"entries"."id" = "entries_authors"."entryId"')
                    . $exists($author, '"entries_authors"."authorId" = "elements"."id"'),
                ['entries_authors'],
            ],
            'by an entry that it calls the same as its own' => [
                '',
                $exists("\"%entries\" \"entries\" INNER JOIN $author ON \"entries_authors\".\"entryId\" = \"entries\".\"id\""),
                ['entries', 'entries_authors'],
            ],
            'where it is' => [
                '',
                $exists('"%elements_owners" "elements_owners"', '"elements_owners"."elementId" = "elements"."id"'),
                ['elements_owners'],
            ],
            'whether what it is in is enabled' => [$owners, 'AND ("owners"."enabled"=TRUE)', ['elements']],
            "by a plugin's" => [
                '',
                $exists('"%shop_products" "shop_products"', '"shop_products"."topicId" = "elements"."id"'),
                ['shop_products'],
            ],
            'by what other elements are' => [
                '',
                'AND elements.id IN (SELECT "elements"."canonicalId" FROM "%elements" "elements")',
                [],
                ['elements'],
            ],
        ];
    }

    /**
     * Craft counts what a query finds, or looks whether there's any, without the outer one. A site's own statement
     * around one can look the same.
     */
    public function testWhatIsReadToCount(): void
    {
        $count = 'SELECT COUNT(*) FROM "elements" "elements"'
            . ' INNER JOIN "elements_sites" "elements_sites" ON "elements_sites"."elementId" = "elements"."id"';
        $others = "$count WHERE \"elements\".\"id\" IN (SELECT \"canonicalId\" FROM \"elements\" \"elements\")";
        $around = "$count WHERE EXISTS (" . sprintf(self::QUERY, '', '', '') . ')';
        $areThereAny = static fn(string $sql): string => "SELECT EXISTS($sql) AS `result`";
        $query = (new \ReflectionClass(EntryQuery::class))->newInstanceWithoutConstructor();
        $byCraft = static fn(string $sql): JoinedTables
            => (\Closure::bind(fn() => new JoinedTables($sql, false), $query))();
        foreach ([$count, $around, "SELECT EXISTS($count)", $areThereAny($count)] as $sql) {
            $this->assertSame([[], []], [$byCraft($sql)->added(), $byCraft($sql)->ofOthers()]);
        }
        foreach ([$others, $areThereAny($others)] as $sql) {
            $this->assertSame([[], ['elements']], [$byCraft($sql)->added(), $byCraft($sql)->ofOthers()]);
        }
        $bySite = new JoinedTables($around, false);
        $this->assertSame([['elements_sites'], ['elements']], [$bySite->added(), $bySite->ofOthers()]);
    }

    public function testWhatIsntCraftsIsTheSites(): void
    {
        $joined = 'LEFT JOIN "legacy"."venues" "v" ON 1 = 1 LEFT JOIN "users" "users" ON 1 = 1';
        $tables = new JoinedTables(sprintf(self::QUERY, 'craft_', $joined, ''), false);
        $this->assertSame(['venues', 'legacy.venues', 'users'], $tables->added());
        $this->assertSame([], $tables->ofOthers());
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
            $this->assertSame([], $tables->added());
            $this->assertSame(array_map(static fn($table) => $prefix . $table, $ofOthers), $tables->ofOthers());
        }
    }

    /** @return array<string, array{0: string, 1: string[], 2?: bool}> */
    public static function pluginsQueries(): array
    {
        $places = 'LEFT JOIN "%structureelements" "structureelements" ON "structureelements"."elementId" = "elements"."id"'
            . ' LEFT JOIN "%structures" ON 1 = 1 ';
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
