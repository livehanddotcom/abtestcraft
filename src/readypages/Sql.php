<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

/**
 * What a database statement does, by its text. Craft and Yii build most of them; a plugin's or a site's own can look
 * any way.
 */
final class Sql
{
    /** What can stand before a statement's first word: a remark, the parenthesis of a UNION's first part */
    private const BEFORE = '^(?:[\s(]++|/\*.*?\*/|(?:--|#)[^\n]*+)*+';

    private const READING = '/^(?:(?:select|show|set|savepoint|release|rollback|begin|start|commit|explain|describe'
        . '|values|table)\b|\z)/i';

    /** A name in quotes, or a word that isn't a number. (Both databases take letters of any language for a name) */
    private const WORD = '(?:`[^`]+`|"[^"]+"|(?!\d+\b)[\w$\x80-\xff]+)';
    private const NAME = '(?:' . self::WORD . '\s*\.\s*){0,2}' . self::WORD;

    /** What the database itself keeps there: nothing of a site's */
    private const OF_DATABASE = '/^(?:information_schema|pg_catalog|performance_schema|mysql|sys)$/i';

    /** What tables come after. (Not a column that's called so: `"from"`. And `TABLE forms` is short for a SELECT) */
    private const FROM = '(?<![\w`"$.])(?:from|table)(?![\w$])';
    private const JOIN = '(?<![\w`"$.])(?:straight_)?join(?![\w$])';

    /** What can stand before a table's name. (A statement in parentheses has a FROM of its own) */
    private const TO_NAME = '(?:(?:only|lateral)\b[\s(]*+)?(?!(?:only|lateral|select|with|values)\b)';

    /** A table, with the name the statement gives it */
    private const TABLE = self::TO_NAME . self::NAME
        . '(?:\s+(?:as\s+)?(?!(?:from|(?:straight_)?join)\b)' . self::WORD . ')?';

    private const READ = '/(?:' . self::FROM . '|' . self::JOIN . ')[\s(]*+(' . self::TABLE
        . '(?:\s*,\s*' . self::TABLE . ')*)/i';

    /** What can come after a table that isn't given another name */
    private const GOES_ON = '(?:on|using|where|set|natural|inner|cross|left|right|full|outer|join|straight_join|group'
        . '|order|having|limit|offset|fetch|for|union|except|intersect|window|returning|use|force|ignore|partition'
        . '|tablesample)\b';

    /** What comes between FROM and the statement's next part, if there's nothing in parentheses */
    private const LIST = '/' . self::FROM . '([^;]*?)(?=(?<![\w`"$.])(?:from|where|group|order|having|limit|offset'
        . '|fetch|union|except|intersect|window|for|set|returning)(?![\w`"$])|;|\z)/i';

    private const TEXT = "'(?:[^'\\\\]++|\\\\.)*+'";
    private const REMARK = '/\*.*?\*/|--[^\n]*+';

    /** One of them that both databases take for one, and what's left when they weren't told apart */
    private const SURE_REMARK = '/\*.*?\*/|--(?=\s|\z)[^\n]*+';
    private const UNSURE = "~'|#|--|/\*|\*/~";

    /** What can change tables without saying which, or in a way that isn't looked into */
    private const CHANGING_ANY = '/^(?:(?:alter|call|copy|create\s+or\s+replace|drop|execute|exec|load|refresh'
        . '|rename)\b(?!\s+temp(?:orary)?\b)|do\b(?!\s+(?:sleep|\w+_locks?)\s*\())/i';

    /** What can stand between a verb and its table */
    private const HOW = '(?:(?:ignore|low_priority|high_priority|delayed|quick|only|or\s+\w+)\s+)*+';

    private const ADDED = '(?:insert|replace|merge)\s+' . self::HOW . 'into\s+(?:only\s+)?(' . self::NAME . ')';
    private const ADDED_SHORT = '(?:insert|replace)\s+' . self::HOW . '(?!into\b)(' . self::NAME . ')';
    private const DELETED = 'delete\s+' . self::HOW . 'from\s+(?:only\s+)?(' . self::NAME . ')';
    private const TRUNCATED = 'truncate\s+(?:table\s+)?(' . self::TABLE . '(?:\s*,\s*' . self::TABLE . ')*)';

    /** (`UPDATE a JOIN b ON ... SET b.price = a.price`: any of them) */
    private const UPDATED = 'update\s+' . self::HOW . '([^;]{1,5000}?)\s+set\s';

    /** `DELETE a, b FROM forms a JOIN answers b ...`, `DELETE FROM a USING forms a JOIN answers b ...` */
    private const DELETED_FROM_SOME = '/^delete\s++' . self::HOW
        . '(?:(?!from\b)|from\s[^;(]{1,1000}?(?:,|\busing\b))/i';

    /**
     * @return string[] The tables it writes to, each once; none if it only reads. An empty name is for what can't be
     *         told (`CREATE TABLE`, `CALL`), and for text in it that looks like the start of another statement.
     */
    public static function writtenTables(string $sql): array
    {
        $tables = [];
        foreach (self::statements($sql) as $statement) {
            if (preg_match(self::READING, $statement) === 1) {
                continue;
            }
            if (preg_match('~/\*|--~', $statement) === 1) {
                $remarks = '~(' . self::TEXT . ')|' . self::REMARK . '~s';
                $statement = preg_replace($remarks, '$1 ', $statement) ?? $statement;
            }
            array_push($tables, ...self::writtenIn($statement));
        }

        return array_values(array_unique($tables));
    }

    /** Whether it can change any table: a procedure in the database, say, or how a table is built */
    public static function changesAny(string $sql): bool
    {
        return preg_grep(self::CHANGING_ANY, self::statements($sql)) !== [];
    }

    /** Whether it can delete rows. (The database can delete those of another table with them: `ON DELETE CASCADE`.) */
    public static function canDelete(string $sql): bool
    {
        return preg_grep('/^(?:delete|truncate|replace|merge|with)\b/i', self::statements($sql)) !== [];
    }

    /** @return string[] Each from its first word on: a site's own code can send several at once */
    private static function statements(string $sql): array
    {
        $statements = str_contains($sql, ';') ? preg_split('~;\s*(?=[\w(/#-])~', self::withoutTexts($sql)) : null;

        return array_map(
            static fn(string $one): string => preg_replace('~' . self::BEFORE . '~s', '', $one) ?? $one,
            $statements ?: [$sql],
        );
    }

    /** ... without what's in quotes, where anything can be. (With it if that isn't sure.) */
    private static function withoutTexts(string $sql): string
    {
        $without = preg_replace('~' . self::TEXT . '|' . self::SURE_REMARK . '~s', ' ', $sql) ?? $sql;

        return preg_match(self::UNSURE, $without) === 1 ? $sql : $without;
    }

    /** @return string[] */
    private static function writtenIn(string $statement): array
    {
        if (preg_match('/^with\b/i', $statement) === 1) {
            // (Any of its parts can be one that writes)
            $verbs = '/\b(?:' . self::ADDED . '|' . self::DELETED . '|' . self::UPDATED . ')/i';
            preg_match_all($verbs, $statement, $found);

            return self::namesIn(array_filter([...$found[1], ...$found[2], ...$found[3]]));
        }
        if (preg_match(self::DELETED_FROM_SOME, $statement) === 1) {
            return self::readTables((string) preg_replace('/\busing\b/i', ', ', $statement));
        }

        $one = '/^(?:' . self::ADDED . '|' . self::ADDED_SHORT . '|' . self::DELETED . ')/i';

        return match (true) {
            preg_match($one, $statement, $found) === 1 => self::names((string) end($found)),
            preg_match('/^' . self::UPDATED . '/i', $statement, $found) === 1 => self::readTables("from $found[1]"),
            preg_match('/^' . self::TRUNCATED . '/i', $statement, $found) === 1 => self::namesIn([$found[1]]),
            default => [''],
        };
    }

    /**
     * @param bool $isBuilt Whether Craft built it, with nothing out of the ordinary
     * @return string[] The tables it reads rows of, and maybe a word more that isn't one
     */
    public static function readTables(string $sql, bool $isBuilt = false): array
    {
        // (`SHOW FULL COLUMNS FROM entries`: how it's built, which Craft keeps in its cache)
        if (self::verb($sql) === 'show') {
            return [];
        }
        $lists = $isBuilt ? [] : self::lists($sql);
        preg_match_all(self::READ, $sql, $found);

        return array_values(array_unique(self::namesIn([...$found[1], ...$lists])));
    }

    /**
     * The tables in a statement that Craft built
     *
     * @return list<array{string, string}> Each with the name it's given there, '' if none
     */
    public static function namedTables(string $sql): array
    {
        preg_match_all(self::READ, $sql, $found);

        return self::named($found[1]);
    }

    /**
     * ... and in one SELECT, without those inside it (selects())
     *
     * @return list<array{string, string}>
     */
    public static function tablesOf(string $select): array
    {
        return self::named(self::listsOf($select));
    }

    /**
     * What's between FROM and WHERE, without the statements in parentheses there: a table can come after that, too
     * (`FROM (SELECT ...) a, b`, `FROM a JOIN b ON b.id = a.b, c`)
     *
     * @return string[]
     */
    private static function lists(string $sql): array
    {
        $lists = array_map(static fn(string $select) => self::listsOf($select), self::selects($sql));

        return array_merge([], ...$lists);
    }

    /** @return string[] ... in one of them */
    private static function listsOf(string $select): array
    {
        preg_match_all(self::LIST, strtr($select, '()', '  '), $found);

        return $found[1];
    }

    /**
     * Each SELECT of a statement by itself, from the inside out, with no texts or remarks
     *
     * @return list<string> In place of one inside it, its number in this list: `elements.id IN  ?0? `
     */
    public static function selects(string $sql): array
    {
        $sql = preg_replace('~' . self::TEXT . '|' . self::REMARK . '~s', ' ', $sql) ?? $sql;
        $selects = [];
        $takeOut = static function (array $found) use (&$selects): string {
            if (preg_match('/^\s*(?:select|with|values)\b/i', $found[1]) !== 1) {
                // (Parentheses that have been looked at)
                return "\x01$found[1]\x02";
            }
            $selects[] = $found[1];

            return ' ?' . (count($selects) - 1) . '? ';
        };
        do {
            $sql = (string) preg_replace_callback('/\(([^()]*)\)/', $takeOut, $sql, -1, $count);
        } while ($count > 0);

        return array_map(static fn(string $select) => strtr($select, "\x01\x02", '()'), [...$selects, $sql]);
    }

    /**
     * @param string[] $lists `forms f, answers`, `forms f JOIN answers a ON a.form = f.id`
     * @return string[]
     */
    private static function namesIn(array $lists): array
    {
        return array_merge([], ...array_map(static fn(array $table) => self::names($table[0]), self::tablesIn($lists)));
    }

    /**
     * @param string[] $lists
     * @return list<array{string, string}> The name of each table (names()), and the one it's given
     */
    private static function named(array $lists): array
    {
        $named = [];
        foreach (self::tablesIn($lists) as [$table, $as]) {
            array_push($named, ...array_map(static fn(string $name) => [$name, $as], self::names($table)));
        }

        return $named;
    }

    /**
     * @param string[] $lists
     * @return list<array{string, string}> Each table, and the name it's given; '' if none
     */
    private static function tablesIn(array $lists): array
    {
        $tables = [];
        $one = '/^[\s(]*+' . self::TO_NAME . '(' . self::NAME . ')(?:\s+(?:as\s+)?(?!' . self::GOES_ON . ')('
            . self::WORD . '))?/i';
        foreach ($lists as $list) {
            foreach (preg_split('/,|' . self::JOIN . '/i', $list) ?: [] as $table) {
                if (preg_match($one, $table, $found) === 1) {
                    $tables[] = [$found[1], trim($found[2] ?? '', '`"')];
                }
            }
        }

        return $tables;
    }

    /** What it does, in a word: `create`, `call` */
    public static function verb(string $sql): string
    {
        return preg_match('~' . self::BEFORE . '(\w+)~s', $sql, $found) === 1 ? strtolower($found[1]) : '';
    }

    /** Whether it asks the database for rows in a random order, or for random numbers */
    public static function isByChance(string $sql): bool
    {
        return preg_match('/\brand(?:om)?\s*\(/i', $sql) === 1;
    }

    /**
     * @return string[] A table's name, and the one with the schema (with MySQL: the database) it says that it's in.
     *         That can be the site's own, or another next to it.
     */
    private static function names(string $quoted): array
    {
        $parts = array_map('trim', explode('.', strtr($quoted, ['`' => '', '"' => ''])));
        $name = (string) array_pop($parts);
        $schema = (string) array_pop($parts);

        return $schema === '' || preg_match(self::OF_DATABASE, $schema) === 1 ? [$name] : [$name, "$schema.$name"];
    }
}
