<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

/**
 * What a database statement does, by its text. Craft and Yii build most of them; a plugin's or a site's own can look
 * any way.
 */
final class Sql
{
    private const READING = '/^[\s(]*+(?:(?:select|show|set|savepoint|release|rollback|begin|start|commit|explain'
        . '|describe|values)\b|\z)/i';

    private const NAME = '(?:[`"\w]+\.)?[`"\w]+';

    /** A table, with the name the statement gives it */
    private const TABLE = self::NAME . '(?:\s+(?:as\s+)?[`"\w]+)?';

    /** What can stand between a verb and its table */
    private const HOW = '(?:(?:ignore|low_priority|high_priority|delayed|quick|only|or\s+\w+)\s+)*+';

    private const WRITTEN = '/\b(?:(?:insert|replace|merge)\s+' . self::HOW . 'into'
        . '|delete\s+' . self::HOW . '(?:[`"\w.*,\s]+?\s+)?from|truncate(?:\s+table)?)\s+(?:only\s+)?(' . self::NAME
        . ')/i';

    /** (`UPDATE a JOIN b ON ... SET b.price = a.price`: any of them) */
    private const UPDATED = '/\bupdate\s+' . self::HOW . '([^;]+?)\s+set\s/i';

    private const READ = '/\b(?:from|join)\s+(?:only\s+)?(' . self::TABLE . '(?:\s*,\s*' . self::TABLE . ')*)/i';

    /** Columns with an element's ID (or that of a product's stock), asked for with a value */
    private const BY_ELEMENT = '/\b(?:id|(?:element|entry|asset|user|source|owner|primaryOwner|canonical|purchasable'
        . '|product|variant|inventoryItem)Id)[`"]?\s*(?:=|\bin\s*\()\s*(?::\w|\d|\')/i';

    /**
     * @return string[] The tables it writes to, each once; none if it only reads. An empty name is for what can't be
     *         told (`CREATE TABLE`, `CALL`), and for text in it that looks like the start of another statement.
     */
    public static function writtenTables(string $sql): array
    {
        $tables = [];
        // (A site's own code can send several at once)
        $statements = str_contains($sql, ';') ? preg_split('/;\s*(?=\w)/', $sql) : null;
        foreach ($statements ?: [$sql] as $statement) {
            if (preg_match(self::READING, $statement) === 1) {
                continue;
            }
            if (preg_match(self::WRITTEN, $statement, $found) === 1) {
                $tables[] = self::name($found[1]);
            } elseif (preg_match(self::UPDATED, $statement, $found) === 1) {
                array_push($tables, ...self::readTables("from $found[1]"));
            } elseif (preg_match('/^[\s(]*+with\b/i', $statement) !== 1) {
                $tables[] = '';
            }
        }

        return array_values(array_unique($tables));
    }

    /** @return string[] The tables it reads rows of, and maybe a word more that isn't one */
    public static function readTables(string $sql): array
    {
        // (`SHOW FULL COLUMNS FROM entries`: how it's built, which Craft keeps in its cache)
        if (self::verb($sql) === 'show') {
            return [];
        }
        preg_match_all(self::READ, $sql, $found);
        $tables = [];
        foreach ($found[1] as $list) {
            foreach (explode(',', $list) as $table) {
                $tables[] = self::name((string) preg_split('/\s+/', trim($table))[0]);
            }
        }

        return array_values(array_unique($tables));
    }

    /** What it does, in a word: `create`, `call` */
    public static function verb(string $sql): string
    {
        return strtolower(strtok(ltrim($sql, " \n\r\t("), " \n\r\t(") ?: '');
    }

    /** Whether it asks the database for rows in a random order, or for random numbers */
    public static function isByChance(string $sql): bool
    {
        return preg_match('/\brand(?:om)?\s*\(/i', $sql) === 1;
    }

    /** Whether it asks for certain elements by their IDs, not for whichever fit */
    public static function isByElement(string $sql): bool
    {
        return preg_match(self::BY_ELEMENT, $sql) === 1;
    }

    private static function name(string $quoted): string
    {
        $parts = explode('.', strtr($quoted, ['`' => '', '"' => '']));

        return (string) end($parts);
    }
}
