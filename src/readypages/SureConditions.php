<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

/**
 * What has to be true for every row that a statement reads, by its text: `a.elementId = 5`, `b.id = a.elementId`. For
 * the simple ones that sites write: what isn't understood counts for nothing, so it's never thought to be true.
 */
final class SureConditions
{
    /** Among a table's columns: the only one that says who's told to have changed when one of its rows does */
    public const TOLD_BY = 'toldBy';

    /** A number (1) or another text (2), a name or, with MySQL, a text (3), and remarks */
    private const TEXTS = "~'(\d+)'|('(?:[^'\\\\]++|\\\\.|'')*+')|\"((?:[^\"\\\\]++|\\\\.|\"\")*+)\"|--(?=\s|$)[^\n]*"
        . '|/\*.*?\*/~s';

    /** What's in parentheses (2) with what's before them (1); and nothing after them that they're only a part of (3) */
    private const PARENTHESES = '/(\w+|[^\s\w])?\s*\(([^()]*)\)(?=(\s*(?:$|[);]|(?:and|x?or|on|where|group|order|having'
        . '|limit|offset|for|union|natural|inner|cross|left|right|full|join)\b))?)/i';

    /** What the statement's parts begin with. (After a point, it's a column that's called so) */
    private const PARTS = '/(?<!\.)\b((?:(?:natural|inner|cross|left|right|full)\s+)*(?:outer\s+)?join|where|having'
        . '|group\s+by|order\s+by|limit|offset|for\s+\w+)\b/i';

    /** A table, the name it's given, and what it's joined by */
    private const TABLE = '/^(?:only\s+)?(?:\w+\.)?(\w+)(?:\s+(?:as\s+)?(?!on\b)(\w+))?(?:\s+on\b(.*))?$/is';

    /** In parentheses after one of these is something that has to be true like the rest */
    private const BEFORE_CONDITIONS = ['', '(', 'and', 'on', 'where'];

    /** With one of these, not all of a part has to be true. (A quote or remark: the texts were taken for something else) */
    private const UNCLEAR = '~\b(?:x?or|case)\b|\|\||[\'"#]|--|/\*|\*/~i';

    private const SAME = '/^(\w+\.\w+)\s*=\s*(\w+\.\w+)$/';
    private const NUMBERS = '/^\s*(?::\w+|\d+)(?:\s*,\s*(?::\w+|\d+))*\s*$/';
    private const VALUE = '/^(?:(\w+)\.)?(\w+)\s*(?:=\s*([^\s.]+)|\bin\s*\[([^\]]*)\])$/i';

    /** @var array<string, string> Its tables, by the names they have in it */
    private array $tables = [];

    /** @var array<string, array<string, true>> What a column has to be, as the statement puts it: `5`, `:qp0, :qp1` */
    private array $values = [];

    /** @var list<array{string, string}> Two columns: when it's known what the first is, the second is the same */
    private array $links = [];

    private function __construct()
    {
    }

    /** Null for a statement that can't be told anything of */
    public static function of(string $sql): ?self
    {
        $sql = self::withoutParentheses($sql);
        $parts = self::parts($sql);
        $isSimple = $parts !== []
            && preg_match_all('/\bselect\b/i', $sql) === 1
            && preg_match(self::UNCLEAR, $sql) !== 1;
        if (!$isSimple) {
            return null;
        }

        $conditions = new self();
        foreach ($parts as [$word, $text]) {
            if (!$conditions->add($word, $text)) {
                return null;
            }
        }

        return $conditions;
    }

    /**
     * What's sure about the tables that a SELECT reads, one by one: whatever else it does needn't be understood
     *
     * @param string $select With nothing but conditions in parentheses (Sql::selects())
     */
    public static function ofTablesIn(string $select): self
    {
        $conditions = new self();
        $sql = self::withoutParentheses($select);
        // (Of `SELECT ... UNION SELECT ...` it isn't known which condition is for which of them)
        $parts = preg_match_all('/\bselect\b/i', $sql) === 1 ? self::parts($sql) : [];
        foreach ($parts as [$word, $text]) {
            if (preg_match(self::UNCLEAR, $text) !== 1) {
                $conditions->add($word, $text);
            }
        }

        return $conditions;
    }

    /**
     * @return list<array{string, string}> What the statement reads, by the word before it: `from`, `left join`,
     *         `where`. None if that can't be told.
     */
    private static function parts(string $sql): array
    {
        $parts = preg_split(self::PARTS, $sql, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $first = preg_split('/(?<!\.)\bfrom\b/i', (string) array_shift($parts)) ?: [];

        return count($first) !== 2 ? [] : array_map(
            static fn(array $part) => [strtolower($part[0]), trim($part[1])],
            [['from', $first[1]], ...array_chunk($parts, 2)],
        );
    }

    /**
     * @param string[] $columns
     * @return string[] Those that have to be the same as one of these, with these
     */
    public function sameAs(array $columns): array
    {
        return array_keys(array_filter($this->withLinks(array_fill_keys($columns, ['' => true]))));
    }

    /** Whether the statement says by numbers what a column has to be */
    public function isGiven(string $column): bool
    {
        $values = array_keys($this->values[$column] ?? []);

        return $values !== [] && preg_grep(self::NUMBERS, $values, PREG_GREP_INVERT) === [];
    }

    /**
     * What some of its tables' columns have to be
     *
     * @param array<string, array<int|string, string>> $columns By table: the column with the ID asked for, then others
     *        that will do. With TOLD_BY, for the table itself only that one will.
     * @return string[]|null As the statement puts them; null if a row of any of these tables can have another
     */
    public function valuesOf(array $columns): ?array
    {
        $tables = array_filter($this->tables, static fn(string $table) => isset($columns[$table]));
        $known = $this->withLinks($this->values);
        // Whose they are will do as well. (But not whose those are in turn: only an element's own owner is told)
        $whose = [];
        foreach ($tables as $as => $table) {
            $owners = array_map(static fn(string $column) => $known["$as.$column"] ?? [], $columns[$table]);
            $whose["$as.{$columns[$table][0]}"] = array_replace(...array_values($owners));
        }
        $whose = $this->withLinks($whose);

        $values = [];
        foreach ($tables as $as => $table) {
            $id = "$as.{$columns[$table][0]}";
            $value = isset($columns[$table][self::TOLD_BY])
                ? $known["$as.{$columns[$table][self::TOLD_BY]}"] ?? []
                : (($known[$id] ?? []) ?: $whose[$id] ?? []);
            if ($value === []) {
                return null;
            }
            $values += $value;
        }

        return array_diff(array_keys($columns), $tables) === [] ? array_map('strval', array_keys($values)) : null;
    }

    /**
     * @param array<string, array<string, true>> $known What columns have to be
     * @return array<string, array<string, true>> And what others are then
     */
    private function withLinks(array $known): array
    {
        // (Each can follow from another)
        for ($i = count($this->links); $i > 0; $i--) {
            foreach ($this->links as [$one, $same]) {
                $known[$same] = ($known[$same] ?? []) + ($known[$one] ?? []);
            }
        }

        return $known;
    }

    /** @return bool False if a part isn't understood */
    private function add(string $word, string $text): bool
    {
        $as = '';
        if ($word === 'from' || str_ends_with($word, 'join')) {
            // (Of a RIGHT JOIN, nothing is sure for the rows that are joined)
            if (preg_match('/\b(?:right|full)\b/', $word) === 1 || preg_match(self::TABLE, $text, $found) !== 1) {
                return false;
            }
            $as = ($found[2] ?? '') ?: $found[1];
            $this->tables[$as] = $found[1];
            $text = $found[3] ?? '';
        } elseif ($word !== 'where') {
            return true;
        }

        // Of a LEFT JOIN, only what it says about the rows that are joined: the others are there without them
        $isLeft = str_contains($word, 'left');
        foreach (preg_split('/\band\b/i', $text) ?: [] as $condition) {
            $condition = trim($condition);
            if (preg_match(self::SAME, $condition, $found) === 1) {
                foreach ([[$found[1], $found[2]], [$found[2], $found[1]]] as [$one, $same]) {
                    if (!$isLeft || (str_starts_with($same, "$as.") && !str_starts_with($one, "$as."))) {
                        $this->links[] = [$one, $same];
                    }
                }
            } elseif (!$isLeft && preg_match(self::VALUE, $condition, $found) === 1) {
                $of = $found[1] === '' && count($this->tables) === 1 ? array_key_first($this->tables) : $found[1];
                $this->values["$of.$found[2]"][$found[4] ?? $found[3]] = true;
            }
        }

        return true;
    }

    /**
     * The statement without quotes, and without what's in parentheses unless it has to be true as well. A list of
     * values is in brackets then.
     */
    private static function withoutParentheses(string $sql): string
    {
        $sql = (string) preg_replace_callback(
            self::TEXTS,
            static fn(array $found) => match (true) {
                isset($found[1]) => " $found[1] ",
                isset($found[3]) && preg_match('/^\w+$/', $found[3]) === 1 => $found[3],
                default => isset($found[2]) || isset($found[3]) ? ' ? ' : ' ',
            },
            $sql,
            flags: PREG_UNMATCHED_AS_NULL,
        );
        $sql = strtr($sql, ['`' => '', '[' => '(', ']' => ')']);
        do {
            // From the inside out
            $sql = (string) preg_replace_callback(
                self::PARENTHESES,
                static function (array $found): string {
                    [, $before, $inside, $isWhole] = [...$found, false];
                    $isWhole = $isWhole !== false && in_array(strtolower($before), self::BEFORE_CONDITIONS, true);

                    return match (true) {
                        strtolower($before) === 'in' => "in [$inside]",
                        preg_match('/\bselect\b/i', $inside) === 1 => ' select select ',
                        $isWhole && preg_match('/\bx?or\b|\|\|/i', $inside) !== 1 => "$before $inside ",
                        default => "$before ? ",
                    };
                },
                $sql,
                -1,
                $count,
            );
        } while ($count > 0);

        return rtrim($sql, "; \n\r\t");
    }
}
