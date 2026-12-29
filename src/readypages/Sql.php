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

    /** A name in quotes, or a word that isn't a number */
    private const WORD = '(?:`[^`]+`|"[^"]+"|(?!\d+\b)[\w$]+)';
    private const NAME = '(?:' . self::WORD . '\s*\.\s*){0,2}' . self::WORD;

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

    /** What comes between FROM and the statement's next part, if there's nothing in parentheses */
    private const LIST = '/' . self::FROM . '([^;]*?)(?=(?<![\w`"$.])(?:from|where|group|order|having|limit|offset'
        . '|fetch|union|except|intersect|window|for|set|returning)(?![\w`"$])|;|\z)/i';

    private const TEXT = "'(?:[^'\\\\]++|\\\\.)*+'";
    private const REMARK = '/\*.*?\*/|--[^\n]*+';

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
        // (A site's own code can send several at once)
        $statements = str_contains($sql, ';') ? preg_split('~;\s*(?=[\w(/#-])~', $sql) : null;
        foreach ($statements ?: [$sql] as $statement) {
            $statement = preg_replace('~' . self::BEFORE . '~s', '', $statement) ?? $statement;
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
            preg_match($one, $statement, $found) === 1 => [self::name((string) end($found))],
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
     * What's between FROM and WHERE, without the statements in parentheses there: a table can come after that, too
     * (`FROM (SELECT ...) a, b`, `FROM a JOIN b ON b.id = a.b, c`)
     *
     * @return string[]
     */
    private static function lists(string $sql): array
    {
        $sql = preg_replace('~' . self::TEXT . '|' . self::REMARK . '~s', ' ', $sql) ?? $sql;
        $levels = [];
        $withoutParentheses = static function (array $found) use (&$levels): string {
            if (preg_match('/^\s*(?:select|with|values)\b/i', $found[1]) !== 1) {
                return " $found[1] ";
            }
            $levels[] = $found[1];

            return ' ? ';
        };
        do {
            // From the inside out
            $sql = (string) preg_replace_callback('/\(([^()]*)\)/', $withoutParentheses, $sql, -1, $count);
        } while ($count > 0);
        $lists = [];
        foreach ([...$levels, $sql] as $level) {
            preg_match_all(self::LIST, $level, $found);
            array_push($lists, ...$found[1]);
        }

        return $lists;
    }

    /**
     * @param string[] $lists `forms f, answers`, `forms f JOIN answers a ON a.form = f.id`
     * @return string[]
     */
    private static function namesIn(array $lists): array
    {
        $names = [];
        foreach ($lists as $list) {
            foreach (preg_split('/,|' . self::JOIN . '/i', $list) ?: [] as $table) {
                if (preg_match('/^[\s(]*+' . self::TO_NAME . '(' . self::NAME . ')/i', $table, $found) === 1) {
                    $names[] = self::name($found[1]);
                }
            }
        }

        return $names;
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

    private static function name(string $quoted): string
    {
        $parts = explode('.', strtr($quoted, ['`' => '', '"' => '']));

        return trim((string) end($parts));
    }
}
