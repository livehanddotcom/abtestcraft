<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

/**
 * Which tables an element query reads for nothing but what the elements themselves are: `relations.sourceId =
 * elements.id`. When one of those rows changes, Craft tells that the element did. A site can read the same tables, even
 * by the same names, for something else: who has written anything, what most articles link to. So it's the conditions
 * that count, and what isn't understood isn't taken to be about the elements.
 */
final class OwnRows
{
    /** A column, with its table's name: `"elements"."id"` */
    private const COLUMN = '[`"]?(\w+)[`"]?\.[`"]?(\w+)[`"]?';

    /**
     * What an element query's inner SELECT calls the elements' IDs, for the outer one. And, since Craft 5.12.9, what
     * another one inside it says of each site an element is on, so that only one of them is shown (`unique()`).
     */
    private const OF_QUERY = '/\bas\s+[`"]?(?:elementsId|sitePriority)\b/i';

    /** How it's asked whether an element query finds anything: of its inner SELECT alone (Sql::selects()) */
    private const IS_THERE_ANY = '/^\s*select\s+exists\s+\?(\d+)\?\s*(?:as\s+\S+\s*)?$/i';

    /** A SELECT inside another one, and what's looked for in it: `elements.id IN  ?0? ` */
    private const INSIDE = '/(?:' . self::COLUMN . '\s+(?:not\s+)?in\s+)?\?(\d+)\?/i';

    /** What a list like that is made of, unless other rows have a say in what's in it */
    private const LISTED = '/^\s*select\s+(?:distinct\s+)?' . self::COLUMN . '\s+from\b'
        . '(?!.*\b(?:group|having|limit|offset|fetch|window)\b)/is';

    /** What tables call the ID of the element that a row is about */
    private const ID = '/^(\w+)\.(?:id|elementId|elementsId)$/';

    /** What such a row says about another one by its ID: the element's draft, the folder a file is in, what it's in */
    private const LEADING_TO = [
        'elements_sites' => ['siteSettingsId'],
        'drafts' => ['draftId'],
        'revisions' => ['revisionId'],
        'volumefolders' => ['folderId'],
        'elements owners' => ['primaryOwnerId', 'ownerId'],
    ];

    /** ... and of which other element, if the statement names that one: then the page looks out for it by its ID */
    private const OF_GIVEN = ['relations' => 'sourceId', 'entries_authors' => 'entryId'];

    /**
     * @param string $sql An element query's statement
     * @param string $prefix What the site puts before the name of each table
     * @param bool $isAbout Whether the outermost SELECT is about the elements by itself, as one that counts them is
     * @param bool $isAllJoined Whether what's joined to the elements is all taken to be about them
     * @return list<array{string, string}> The tables, each time they're read so: the name, and the one it's given
     */
    public static function in(string $sql, string $prefix, bool $isAbout, bool $isAllJoined): array
    {
        $selects = Sql::selects($sql);
        $outermost = array_key_last($selects);
        if (preg_match(self::IS_THERE_ANY, $selects[$outermost], $found) === 1) {
            $outermost = (int) $found[1];
        }
        // By SELECT: the columns around it that are the element's ID, and whether one of them is looked for in it
        [$own, $around, $isLookedIn] = [[], [], []];
        foreach (array_reverse($selects, true) as $i => $select) {
            $tables = Sql::tablesOf($select);
            $conditions = SureConditions::ofTablesIn($select);
            $isQuerys = preg_match(self::OF_QUERY, $select) === 1 || ($isAbout && $i === $outermost);
            $isList = ($isLookedIn[$i] ?? false) && preg_match(self::LISTED, $select, $listed) === 1;
            $ids = $conditions->sameAs([
                ...self::seenAmong($tables, $around[$i] ?? []),
                'subquery.elementsId',
                ...$isQuerys ? ['elements.id'] : [],
                ...$isList ? ["$listed[1].$listed[2]"] : [],
            ]);
            $about = self::about($tables, $prefix, $ids, $conditions);
            if (!isset($about['elements'])) {
                // (When an element is moved into another one, only that is told to have changed: a query asks for that)
                unset($about['elements_owners']);
            } elseif ($isAllJoined) {
                $about = [$tables];
            }
            array_push($own, ...array_merge([], ...array_values($about)));

            preg_match_all(self::INSIDE, $select, $inside, PREG_SET_ORDER);
            foreach ($inside as [, $table, $column, $number]) {
                $around[$number] = $ids;
                $isLookedIn[$number] = in_array("$table.$column", $ids, true);
            }
        }

        return $own;
    }

    /**
     * @param list<array{string, string}> $tables Those of a SELECT
     * @param string[] $columns Of tables around it
     * @return string[] Those it can use: its own tables come first, if they're called the same
     */
    private static function seenAmong(array $tables, array $columns): array
    {
        $names = array_map(static fn(array $table) => $table[1] !== '' ? $table[1] : $table[0], $tables);

        return array_filter(
            $columns,
            static fn(string $column) => !in_array(strstr($column, '.', true), $names, true),
        );
    }

    /**
     * @param list<array{string, string}> $tables Those of a SELECT
     * @param string[] $ids The columns that are the element's ID there
     * @return array<string, list<array{string, string}>> Those with rows about the element, by what they're called
     *         without the prefix
     */
    private static function about(array $tables, string $prefix, array $ids, SureConditions $conditions): array
    {
        $about = [];
        foreach ($tables as [$table, $as]) {
            $name = JoinedTables::nameOf($table, $prefix);
            $called = $as !== '' ? $as : $table;
            $id = $name === 'structureelements' ? 'elementId' : OtherTables::OF_ELEMENTS[$name][0] ?? 'id';
            $leading = array_map(
                static fn(string $column): array => preg_filter(self::ID, "$1.$column", $ids),
                self::LEADING_TO[$name === 'elements' ? "$name $called" : $name] ?? [],
            );
            $isAbout = in_array("$called.$id", $ids, true)
                || in_array("$called.id", $conditions->sameAs(array_merge([], ...$leading)), true)
                || (isset(self::OF_GIVEN[$name]) && $conditions->isGiven("$called." . self::OF_GIVEN[$name]));
            if ($isAbout) {
                $about[$name][] = [$table, $as];
            }
        }

        return $about;
    }
}
