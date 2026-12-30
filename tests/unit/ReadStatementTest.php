<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\readypages\ReadStatement;
use livehand\abtestcraft\readypages\Sql;
use livehand\abtestcraft\readypages\SureConditions;

/**
 * Whose rows a statement reads: only when it's certain that they're all about the elements it names, a page needs to
 * look out for no more than these
 */
class ReadStatementTest extends Unit
{
    /** The tables about elements, with the columns that say whose a row is */
    private const COLUMNS = [
        'elements' => ['id'],
        'elements_sites' => ['elementId'],
        'elements_owners' => ['elementId', 'ownerId', SureConditions::TOLD_BY => 'ownerId'],
        'entries' => ['id', 'primaryOwnerId'],
        'entries_authors' => ['entryId'],
        'relations' => ['sourceId'],
    ];

    /**
     * @dataProvider ofCertainElements
     * @param int[] $ids
     * @param array<int|string, mixed> $values
     */
    public function testWhichElementsAreAskedForByTheirIds(string $sql, array $ids, array $values = []): void
    {
        $this->assertSame($ids, self::idsIn($sql, $values), $sql);
    }

    /** @return array<string, array{0: string, 1: int[], 2?: array<int|string, mixed>}> */
    public static function ofCertainElements(): array
    {
        return [
            'one' => ['SELECT "title" FROM "elements_sites" WHERE "elementId"=:qp0', [5], [':qp0' => 5]],
            'as a text' => ["select title from elements_sites where elementId = '5' limit 1;", [5]],
            'several' => [
                'SELECT * FROM `elements_sites` `es` WHERE (`es`.`elementId` IN (:qp0, :qp1)) AND (`es`.`siteId`=:qp2)',
                [5, 6],
                [':qp0' => 5, ':qp1' => '6', ':qp2' => 1],
            ],
            'with other conditions' => [
                'SELECT title FROM elements_sites WHERE elementId = :id AND (slug IS NULL OR siteId = 1) ORDER BY title',
                [5],
                ['id' => '5'],
            ],
            'joined' => [
                "SELECT es.title FROM elements AS e\nINNER JOIN elements_sites AS es ON es.elementId = e.id AND es.siteId = 1"
                    . "\nWHERE (e.id = 5) AND (e.dateDeleted IS NULL)",
                [5],
            ],
            'one after the other' => [
                'SELECT * FROM entries e JOIN elements_sites es ON es.elementId = e.id'
                    . ' JOIN elements ON elements.id = es.elementId WHERE elements.id = 5',
                [5],
            ],
            'if there are any' => [
                'SELECT * FROM entries e LEFT JOIN elements_sites es ON (es.elementId = e.id) WHERE e.id = 5',
                [5],
            ],
            "joined with a table of the site's own" => [
                'SELECT es.title, r.stars FROM ratings r JOIN elements_sites es ON es.elementId = r.elementId'
                    . ' WHERE r.elementId = 5',
                [5],
            ],
            // Craft, for what's loaded in advance
            'the blocks of a page' => [
                'SELECT "elements_owners"."ownerId" AS "source", "entries"."id" AS "target" FROM "entries" "entries"'
                    . ' INNER JOIN "elements_owners" "elements_owners" ON ("elements_owners"."elementId" = "entries"."id")'
                    . ' AND ("elements_owners"."ownerId" IN (:qp0, :qp1)) WHERE "entries"."fieldId"=:qp2',
                [5, 6],
                [':qp0' => 5, ':qp1' => 6, ':qp2' => 7],
            ],
            'what a page links to' => [
                'SELECT "sourceId" AS "source", "targetId" AS "target" FROM "relations" WHERE ("fieldId"=:qp0)'
                    . ' AND ("sourceId" IN (5, 6)) AND (("sourceSiteId"=:qp1) OR ("sourceSiteId" IS NULL))',
                [5, 6],
                [':qp0' => 7, ':qp1' => 1],
            ],
            'authors' => [
                'SELECT "entryId", "authorId" FROM "entries_authors" WHERE "entryId" IN (5, 6) ORDER BY "sortOrder"',
                [5, 6],
            ],
            'words in a text, and a remark' => [
                "SELECT title FROM elements_sites WHERE slug <> 'this or (that -- it''s' AND elementId = 5 -- or any",
                [5],
            ],
            'the place of a block on its page' => [
                'SELECT sortOrder FROM elements_owners WHERE elementId = 6 AND ownerId = 5',
                [5],
            ],
            'the titles of the blocks of a page' => [
                'SELECT es.title FROM elements_owners o JOIN elements_sites es ON es.elementId = o.elementId WHERE o.ownerId = 5',
                [5],
            ],
            'in parentheses of its own' => ["select title from elements_sites where ((siteId = 1) and (elementId in (5)))", [5]],
            "a text in MySQL's other quotes" => ['SELECT title FROM elements_sites WHERE slug <> "this or it\'s" AND elementId = "5"', [5]],
            'none' => ['SELECT price FROM offers WHERE id = 5', []],
        ];
    }

    /**
     * @dataProvider ofAnyElement
     * @param array<int|string, mixed> $values
     */
    public function testWhenItCanBeAnyElement(string $sql, array $values = []): void
    {
        $this->assertNull(self::idsIn($sql, $values), $sql);
    }

    /** @return array<string, array{0: string, 1?: array<int|string, mixed>}> */
    public static function ofAnyElement(): array
    {
        $title = 'SELECT title FROM elements_sites WHERE';
        $titles = 'SELECT es.title FROM entries e JOIN elements_sites es';

        return [
            'all' => ['SELECT COUNT(*) FROM "entries"'],
            'by something else' => ["$title siteId = 5"],
            'by the number of the row' => ["$title id = 5"],
            'others' => ["$title elementId <> 5"],
            'all but one' => ["$title NOT (elementId = 5)"],
            'all but one, without parentheses' => ["$title not elementId = 5"],
            'all but some' => ["$title elementId NOT IN (5, 6)"],
            'or others' => ["$title elementId = 5 OR slug = 'news'"],
            'or others, in parentheses' => ["$title siteId = 1 AND (elementId = 5 OR slug = 'news')"],
            'one or the other' => ["$title siteId = 1 XOR siteId = 2 AND elementId = 5"],
            'in a case' => ["$title CASE WHEN siteId = 1 AND elementId = 5 AND slug = 'a' THEN 1 ELSE siteId END = 1"],
            'by a calculation' => ["$title elementId = 5 + 1"],
            'by a function' => ["$title elementId = GREATEST(5, siteId)"],
            'by another column' => ["$title elementId = siteId"],
            'by another statement' => ["$title elementId IN (SELECT id FROM entries WHERE id = 5)"],
            'two statements' => ["$title elementId = 5 UNION SELECT title FROM elements_sites"],
            'all but one, compared' => ["$title (elementId = 5 AND siteId = 1) = 0"],
            'all but one, the other way round' => ["$title 0 = (siteId = 1 AND elementId = 5)"],
            'all but one, in words' => ["$title (siteId = 1 AND elementId = 5) IS NOT TRUE"],
            "all but one, with MySQL's sign" => ["$title siteId = 1 AND !(siteId = 1 AND elementId = 5)"],
            // (Only MySQL takes the backslash for part of what comes next, so there this isn't a statement)
            'or others, after a backslash' => ["$title elementId = 5 AND uri = 'a\\' OR slug = 'news'"],
            "or others, between apostrophes in MySQL's other quotes" => [
                "$title elementId = 5 AND slug <> \"it's\" OR slug = \"that's\"",
            ],
            'or others, after what MySQL takes for a sum' => ["$title elementId = 5 AND siteId = 2--1 OR slug = 'news'"],
            "only in one of MySQL's remarks" => ["$title siteId = 1 # AND elementId = 5"],
            'the blocks in the blocks of a page' => [
                'SELECT es.title FROM elements_owners o JOIN elements_owners inside ON inside.ownerId = o.elementId'
                    . ' JOIN elements_sites es ON es.elementId = inside.elementId WHERE o.ownerId = 5',
            ],
            'only in a remark' => ["SELECT title FROM elements_sites -- WHERE elementId = 5"],
            'only in a remark, further on' => ["$title siteId = 1 /* AND elementId = 5 */"],
            'by a value it was sent without' => ["$title elementId = :id", ['other' => 5]],
            "by a value that isn't a number" => ["$title elementId = :id", ['id' => 'news']],
            'another with the same address' => [
                'SELECT b.title FROM elements_sites a JOIN elements_sites b ON b.uri = a.uri WHERE a.elementId = 5',
            ],
            'not joined by their IDs' => ["$titles ON es.elementId = e.sectionId WHERE e.id = 5"],
            'not said how they are joined' => ['SELECT * FROM entries e, elements_sites es WHERE e.id = 5'],
            'by columns of the same name' => ["$titles USING (id) WHERE e.id = 5"],
            'also those without' => ['SELECT * FROM entries e RIGHT JOIN elements_sites es ON es.elementId = e.id WHERE e.id = 5'],
            'all, and more about one' => [
                'SELECT * FROM entries e LEFT JOIN elements_sites es ON es.elementId = e.id AND es.elementId = 5',
            ],
            'all, and more about those joined with one' => [
                'SELECT * FROM entries e JOIN elements b ON b.uid = e.uid'
                    . ' LEFT JOIN elements_sites es ON es.elementId = e.id AND es.elementId = b.id WHERE e.id = 5',
            ],
            'the ones that one links to' => [
                'SELECT es.title FROM relations r JOIN elements_sites es ON es.elementId = r.targetId WHERE r.sourceId = 5',
            ],
            'the one that links to it' => ['SELECT * FROM relations WHERE targetId = 5'],
            'the place of a block, whatever page it is on' => ['SELECT sortOrder FROM elements_owners WHERE elementId = 5'],
            'the page that a block is on' => [
                'SELECT es.title FROM elements_owners o JOIN elements_sites es ON es.elementId = o.ownerId'
                    . ' WHERE o.elementId = 5',
            ],
            "someone's favourites" => [
                'SELECT es.title FROM favourites f JOIN elements_sites es ON es.elementId = f.elementId WHERE f.userId = 5',
            ],
            'the reviewed one' => [
                'SELECT es.title FROM entries r JOIN elements_sites es ON es.elementId = r.elementId WHERE r.id = 5',
            ],
        ];
    }

    public function testAllItWasSentWithCount(): void
    {
        $statement = new ReadStatement('SELECT title FROM elements_sites WHERE elementId = :id');
        $statement->sentWith([':id' => 5]);
        $statement->sentWith([':id' => 6], 60);
        $statement->sentWith([':id' => 5]);
        $columns = ['elements_sites' => ['elementId']];
        $this->assertSame([5, 6], $statement->elementIds($columns));
        $this->assertSame(60, $statement->age);
        $statement->sentWith([]);
        $this->assertNull($statement->elementIds($columns));
    }

    /** `bindParam()`: the command is the same, and what's in the variable changes */
    public function testAValueThatChangesLaterCountsAsItWas(): void
    {
        $statement = new ReadStatement('SELECT title FROM elements_sites WHERE elementId = :id');
        $values = [':id' => &$id];
        foreach ([5, 6, 7] as $id) {
            $statement->sentWith($values);
        }
        $this->assertSame([5, 6, 7], $statement->elementIds(['elements_sites' => ['elementId']]));
    }

    /** What it finds has cache tags of its own; whose links it goes by has none */
    public function testWhoseLinksAnElementQueryGoesBy(): void
    {
        $query = 'SELECT "elements"."id" FROM (SELECT "elements_sites"."id" AS "siteSettingsId" FROM "elements" "elements"'
            . ' INNER JOIN "elements_sites" "elements_sites" ON "elements_sites"."elementId" = "elements"."id" WHERE %s) "s"';
        $statement = new ReadStatement(sprintf($query, '"elements"."id"=:qp0'));
        $statement->sentWith([':qp0' => 5]);
        $this->assertTrue($statement->isOfQuery);
        $this->assertSame([], $statement->elementIds([]));

        $statement = new ReadStatement(sprintf($query, '"elements"."id" IN (SELECT "sources"."targetId" FROM "relations"'
            . ' "sources" WHERE ("sources"."sourceId"=:qp0) AND ("sources"."fieldId"=:qp1)) OR "elements"."id" IN'
            . ' (SELECT "targetId" FROM "relations" WHERE "sourceId" IN (SELECT "id" FROM "entries"'
            . ' WHERE "primaryOwnerId" IN (:qp2, 7)))'));
        $statement->sentWith([':qp0' => 5, ':qp1' => 1, ':qp2' => 6]);
        $this->assertSame([5, 6, 7], $statement->elementIds([]));
    }

    public function testAStatementLikeAnElementQuerysIsLookedAt(): void
    {
        $sql = 'SELECT COUNT(*) FROM elements elements JOIN elements_sites elements_sites'
            . ' ON elements_sites.elementId = elements.id WHERE elements.type = 5';
        $this->assertFalse((new ReadStatement($sql))->isOfQuery);
        $this->assertNull(self::idsIn($sql, []));
    }

    public function testAVeryLongOneIsReadQuickly(): void
    {
        $begun = microtime(true);
        $many = implode(', ', range(1, 50_000));
        $ids = self::idsIn("SELECT title FROM elements_sites WHERE elementId IN ($many) AND (siteId = 1)", []);
        $this->assertCount(50_000, $ids ?? []);
        $this->assertNull(self::idsIn("SELECT title FROM elements_sites WHERE siteId IN ($many)", []));
        $deep = str_repeat('(', 200) . 'elementId = 5' . str_repeat(')', 200);
        $this->assertSame([5], self::idsIn("SELECT title FROM elements_sites WHERE $deep", []));
        $this->assertLessThan(1, microtime(true) - $begun);
    }

    /**
     * @param array<int|string, mixed> $values
     * @return int[]|null
     */
    private static function idsIn(string $sql, array $values): ?array
    {
        $statement = new ReadStatement($sql);
        $statement->sentWith($values);

        return $statement->elementIds(array_intersect_key(self::COLUMNS, array_flip(Sql::readTables($sql))));
    }
}
