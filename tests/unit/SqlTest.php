<?php

declare(strict_types=1);

namespace livehand\abtestcraft\tests\unit;

use Codeception\Test\Unit;
use livehand\abtestcraft\readypages\Sql;

/**
 * What a statement reads and writes: a table missed here, and a page would go on showing what was in it before.
 */
final class SqlTest extends Unit
{
    /**
     * @dataProvider writes
     * @param string[] $tables
     */
    public function testWhatAStatementWritesTo(string $sql, array $tables): void
    {
        $this->assertSame($tables, Sql::writtenTables($sql), $sql);
    }

    /** @return array<int, array{string, string[]}> */
    public static function writes(): array
    {
        return [
            // As Craft writes them
            ['INSERT INTO "forms" ("name") VALUES (:qp0)', ['forms']],
            ['INSERT INTO `craft_forms` (`name`) VALUES (:qp0) ON DUPLICATE KEY UPDATE `name`=VALUES(`name`)', ['craft_forms']],
            ['UPDATE "forms" SET "name"=:qp0 WHERE "id"=:qp1', ['forms']],
            ['DELETE FROM `forms` WHERE `id`=1', ['forms']],
            ['TRUNCATE TABLE "public"."forms"', ['forms']],
            ['WITH "EXCLUDED" AS (SELECT 1) INSERT INTO "forms" ("id") SELECT * FROM "EXCLUDED"', ['forms']],
            // As people do
            ["update forms\n  set name = 'x'", ['forms']],
            ['UPDATE LOW_PRIORITY IGNORE forms f SET f.name = 1', ['forms']],
            ['UPDATE ONLY forms SET name = 1', ['forms']],
            ['INSERT IGNORE INTO shop.forms VALUES (1)', ['forms']],
            ['REPLACE INTO forms VALUES (1)', ['forms']],
            ['DELETE f, a FROM forms f JOIN answers a ON a.form = f.id', ['forms']],
            ['TRUNCATE forms', ['forms']],
            ['/* the import */ INSERT INTO forms VALUES (1)', ['forms']],
            ['UPDATE prices p JOIN offers o ON o.id = p.offer SET p.price = o.price', ['prices', 'offers']],
            ['UPDATE prices, offers SET prices.price = offers.price', ['prices', 'offers']],
            ['WITH old AS (SELECT id FROM forms) DELETE FROM answers USING old WHERE old.id = form', ['answers']],
            ["SET NAMES utf8; UPDATE a SET b = 1;\nDELETE FROM c", ['a', 'c']],
            // Which ones can't be told
            ['CREATE TABLE forms (id int)', ['']],
            ['ALTER TABLE forms ADD name text', ['']],
            ['CALL work_out_prices()', ['']],
            // Nothing
            ['SELECT * FROM forms', []],
            ['(SELECT * FROM forms) UNION (SELECT * FROM answers)', []],
            ["  select name from forms where note = 'please update it'", []],
            ['WITH some AS (SELECT * FROM forms) SELECT * FROM some', []],
            ['SHOW FULL COLUMNS FROM `forms`', []],
            ["SET time_zone='+00:00'", []],
            ['SAVEPOINT LEVEL1', []],
            ['EXPLAIN SELECT 1', []],
            ['', []],
            [" \n", []],
        ];
    }

    /**
     * @dataProvider reads
     * @param string[] $tables
     */
    public function testWhatAStatementReads(string $sql, array $tables): void
    {
        $this->assertSame([], array_diff($tables, Sql::readTables($sql)), $sql);
    }

    /** @return array<int, array{string, string[]}> */
    public static function reads(): array
    {
        return [
            ['SELECT * FROM "forms" "f" WHERE "f"."id"=1', ['forms']],
            ['SELECT * FROM `craft_forms`', ['craft_forms']],
            [
                'SELECT "a"."id" FROM (SELECT "id" FROM "elements" "e" INNER JOIN "forms" "f" ON "f"."id" = "e"."id") "sub"'
                . ' LEFT JOIN "public"."answers" "a" ON "a"."form" = "sub"."id"',
                ['elements', 'forms', 'answers'],
            ],
            ['select name from forms, answers a,questions as q where 1', ['forms', 'answers', 'questions']],
            ['SELECT (SELECT COUNT(*) FROM answers WHERE form = f.id) FROM forms f', ['answers', 'forms']],
            ['WITH some AS (SELECT * FROM forms) SELECT * FROM some', ['forms']],
            ["SELECT *\nFROM\n\tforms\nNATURAL JOIN answers", ['forms', 'answers']],
        ];
    }

    public function testHowATableIsBuiltIsntWhatsInIt(): void
    {
        $this->assertSame([], Sql::readTables('SHOW FULL COLUMNS FROM `entries`'));
        $this->assertSame([], Sql::readTables('SELECT 1'));
    }

    public function testWhetherElementsAreAskedForByTheirIds(): void
    {
        foreach ([
            'SELECT * FROM "relations" WHERE "sourceId"=:qp0',
            'SELECT * FROM `entries` WHERE `id` IN (1, 2)',
            'SELECT * FROM "entries" WHERE ("entries"."id"=12)',
            // Commerce, for a product's stock
            'SELECT SUM("it"."quantity") FROM "commerce_inventoryitems" "ii" LEFT JOIN "elements" ON "ii"."purchasableId"'
                . ' = "elements"."id" WHERE ("elements"."dateDeleted" IS NULL) AND (("inventoryLocationId"=:qp0) AND'
                . ' ("inventoryItemId"=:qp1))',
        ] as $sql) {
            $this->assertTrue(Sql::isByElement($sql), $sql);
        }
        foreach ([
            'SELECT COUNT(*) FROM "entries"',
            'SELECT * FROM "entries" INNER JOIN "elements" ON "elements"."id" = "entries"."id"',
            'SELECT * FROM "entries" WHERE "sectionId"=3 AND "postDate" < :qp0',
        ] as $sql) {
            $this->assertFalse(Sql::isByElement($sql), $sql);
        }
    }

    public function testWhetherTheDatabasePicksByChance(): void
    {
        $this->assertTrue(Sql::isByChance('SELECT * FROM `entries` ORDER BY RAND() LIMIT 3'));
        $this->assertTrue(Sql::isByChance('select * from entries order by random()'));
        $this->assertFalse(Sql::isByChance('SELECT "randomize", "brand" FROM "forms" WHERE "brand" (1)'));
    }

    public function testItsVerb(): void
    {
        $this->assertSame('create', Sql::verb(" (CREATE\tTABLE a"));
        $this->assertSame('', Sql::verb(''));
    }

    /** An import can send megabytes at once. (What follows is done for each table: so each is named once.) */
    public function testALongStatementIsQuick(): void
    {
        $long = 'INSERT INTO "forms" ("name") VALUES ' . str_repeat("('Some text; update it from here'), ", 50_000) . "('x')";
        $started = microtime(true);
        $this->assertSame(['forms', ''], Sql::writtenTables($long));
        $this->assertSame([], Sql::writtenTables('SELECT ' . str_repeat('a, ', 300_000) . 'b FROM c'));
        $this->assertSame([''], Sql::writtenTables(str_repeat('x ', 500_000)));
        $this->assertLessThan(1.0, microtime(true) - $started);
    }
}
