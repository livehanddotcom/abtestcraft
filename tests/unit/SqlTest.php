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
            ['INSERT forms SET name = 1', ['forms']],
            ['REPLACE LOW_PRIORITY forms (name) VALUES (1)', ['forms']],
            ['TRUNCATE forms', ['forms']],
            ['TRUNCATE TABLE ONLY forms, answers RESTART IDENTITY', ['forms', 'answers']],
            ['/* the import */ INSERT INTO forms VALUES (1)', ['forms']],
            ["-- the import\n# of today\nINSERT INTO forms VALUES (1)", ['forms']],
            ["UPDATE forms SET note = 'insert into answers' WHERE id IN (SELECT form FROM answers)", ['forms']],
            ['DELETE  FROM answers WHERE form IN (SELECT id FROM forms, old)', ['answers']],
            // Several at once: each that could be meant
            ['UPDATE prices p JOIN offers o ON o.id = p.offer SET p.price = o.price', ['prices', 'offers']],
            ['UPDATE prices JOIN offers ON offers.id = prices.offer SET offers.used = 1', ['prices', 'offers']],
            ['UPDATE prices, offers SET prices.price = offers.price', ['prices', 'offers']],
            ['DELETE f, a FROM forms f JOIN answers a ON a.form = f.id', ['forms', 'answers']],
            ['DELETE answers FROM forms JOIN answers ON answers.form = forms.id', ['forms', 'answers']],
            ['DELETE FROM f USING forms AS f JOIN answers ON answers.form = f.id', ['f', 'forms', 'answers']],
            ['WITH gone AS (DELETE FROM forms RETURNING id) INSERT INTO old SELECT id FROM gone', ['old', 'forms']],
            ['WITH old AS (SELECT id FROM forms) DELETE FROM answers USING old WHERE old.id = form', ['answers']],
            ["SET NAMES utf8; UPDATE a SET b = 1;\nDELETE FROM c; /* and */ DELETE FROM d", ['a', 'c', 'd']],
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
            ['/* the list */ SELECT * FROM forms', []],
            ['TABLE forms', []],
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
            // What follows a table can be its name in the statement, or not
            ['SELECT * FROM forms JOIN answers ON answers.form = forms.id', ['forms', 'answers']],
            ['SELECT * FROM `forms` JOIN `answers` USING (`form`) JOIN questions', ['forms', 'answers', 'questions']],
            ["SELECT *\nFROM forms\nJOIN answers\nON 1", ['forms', 'answers']],
            ['SELECT * FROM forms f STRAIGHT_JOIN answers STRAIGHT_JOIN questions', ['forms', 'answers', 'questions']],
            ['SELECT * FROM forms f JOIN answers a ON a.form = f.id, questions', ['forms', 'answers', 'questions']],
            ['SELECT * FROM forms USE INDEX (name), answers', ['forms', 'answers']],
            ['SELECT * FROM forms AS f (a, b), ONLY (answers)', ['forms', 'answers']],
            // In parentheses, or after them
            ['SELECT * FROM (forms JOIN answers ON answers.form = forms.id)', ['forms', 'answers']],
            ['SELECT * FROM forms LEFT JOIN (answers a, questions q) ON 1', ['forms', 'answers', 'questions']],
            ['SELECT * FROM forms JOIN (answers JOIN questions ON 1) ON 1', ['forms', 'answers', 'questions']],
            ['SELECT * FROM (SELECT * FROM forms) f, answers', ['forms', 'answers']],
            ["SELECT * FROM (SELECT ')' FROM forms) f, LATERAL (SELECT 1) l, answers", ['forms', 'answers']],
            ["SELECT * FROM json_each('{}') AS j, forms", ['forms']],
            ['TABLE forms', ['forms']],
            ['SELECT id FROM forms UNION ALL TABLE answers', ['forms', 'answers']],
            // Remarks, and names that need quotes
            ["SELECT * FROM /* all */ forms -- of them, but\nJOIN -- the\n answers ON 1", ['forms', 'answers']],
            ['SELECT * FROM `my-shop`.`forms` JOIN "my answers" ON 1', ['forms', 'my answers']],
            ['SELECT "from", "id" FROM forms', ['forms']],
            ['SELECT "id", "from" FROM forms WHERE "id" = 1', ['forms']],
            ['SELECT EXTRACT(YEAR FROM "sent") FROM forms', ['forms']],
        ];
    }

    /** (Each word that isn't a table is one more to look up) */
    public function testNothingElseIsReadInAStatementOfCrafts(): void
    {
        $sql = 'SELECT "elements"."id", COUNT(*) AS "n", "title" FROM (SELECT "elements"."id" AS "elementsId", "es"."id"'
            . ' AS "siteSettingsId" FROM "elements" "elements" INNER JOIN "elements_sites" "es" ON "es"."elementId" ='
            . ' "elements"."id" WHERE ("es"."siteId"=:qp0) AND ("elements"."id" IN (:qp1, :qp2)) ORDER BY "es"."title",'
            . ' "elements"."id" LIMIT 5 OFFSET 2) "subquery" LEFT JOIN "users" "u" ON ("u"."id"="subquery"."id") AND'
            . ' ("u"."active"=TRUE) GROUP BY "elements"."id", "title" ORDER BY FIELD("elements"."id", 3, 2), "title"';
        foreach ([true, false] as $isBuilt) {
            $this->assertEqualsCanonicalizing(['elements', 'elements_sites', 'users'], Sql::readTables($sql, $isBuilt));
        }
    }

    public function testHowATableIsBuiltIsntWhatsInIt(): void
    {
        $this->assertSame([], Sql::readTables('SHOW FULL COLUMNS FROM `entries`'));
        $this->assertSame([], Sql::readTables('SELECT 1'));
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
        $this->assertSame(['c'], Sql::readTables('SELECT ' . str_repeat('(a), ', 100_000) . 'b FROM c'));
        $many = implode(', ', range(1, 50_000));
        $text = str_repeat("it\\'s (from d), ", 50_000);
        $this->assertSame(['c'], array_diff(Sql::readTables("SELECT * FROM c WHERE d IN ($many) OR e = '$text'"), ['d']));
        $this->assertSame([''], Sql::writtenTables(str_repeat('x ', 500_000)));
        $this->assertLessThan(1.0, microtime(true) - $started);
    }
}
