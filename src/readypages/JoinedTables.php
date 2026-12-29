<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

use Craft;
use craft\elements\db\ElementQuery;

/**
 * What an element query reads besides the elements it finds. Craft's cache tags tell when one of those changes, but not
 * when another one does that only has a say in it: the venue whose title the list goes by, the topic an article has to
 * have (`.topics(':notempty:')`), a variant's product.
 */
final class JoinedTables
{
    /** What Craft (5.0 to 5.12) calls the tables it reads about the elements themselves */
    private const CRAFTS = '/^(?:elements(?:_sites|_owners)?|subElements|owners|structure(?:element)?s|drafts|revisions'
        . '|searchindex|g_u|ugu\d+|relations_[a-z]{10}|target_(?:nested|container)elements\d+'
        . '|sources|(?:sources|targets)\d+|(?:entries_authors|usergroups_users)\d*)$/';

    /** ... and about others: blocks that link to something, whether what a block is in is there */
    private const CRAFTS_OTHERS = '/^(?:source_(?:nested|container)elements\d+|nestedelement_targets\d+'
        . '|public_owner(?:s|_[a-z]+)_\d+)$/';

    /** ... and whether a field has something in it: after the table's name its handle, and five letters by chance */
    private const FOR_FIELD = '/^_[a-zA-Z]\w*_[a-z]{5}$/';

    private const CRAFTS_QUERIES = 'craft\\elements\\db\\';

    /** `events.id = elements.id`: what a plugin has about its elements */
    private const BY_ID = '~(?|\b(\w+)[`"]?\.[`"]?id[`"]?\s*=\s*[`"]?'
        . '(?:elements[`"]?\.[`"]?id|subquery[`"]?\.[`"]?elementsId)\b'
        . '|\belements[`"]?\.[`"]?id[`"]?\s*=\s*[`"]?(\w+)[`"]?\.[`"]?id\b)~';

    /** @var string[] Those the site's own code added. What's read there can be about anything. */
    public readonly array $added;

    /** @var string[] Those with something about other elements, which an option of Craft's or a plugin's goes by */
    public readonly array $ofOthers;

    /**
     * @param string $sql An element query's statement that's about to be sent
     * @param bool $hasOwners Whether it says whose elements it's about: when one of the owners changes is known then
     */
    public function __construct(string $sql, bool $hasOwners)
    {
        $query = Sender::elementQuery();
        $isCrafts = $query === null || str_starts_with($query::class, self::CRAFTS_QUERIES);
        $names = self::addedTo($query);
        preg_match_all(self::BY_ID, $sql, $byId);
        $tables = Sql::namedTables($sql);
        $prefix = self::prefixIn($tables);
        [$added, $ofOthers] = [[], []];
        foreach ($tables as [$table, $as]) {
            $crafts = str_starts_with($table, $prefix) ? substr($table, strlen($prefix)) : ".$table";
            $isOfOthers = preg_match(self::CRAFTS_OTHERS, $as) === 1 || self::isForField($as, $crafts);
            $isKnown = $isOfOthers || strcasecmp($as, $crafts) === 0 || preg_match(self::CRAFTS, $as) === 1;
            // (A plugin's own query can call the ones it reads anything)
            $isPlugins = !$isCrafts && !$hasOwners && !in_array($as ?: $table, $byId[1], true)
                && preg_match(self::CRAFTS, $as ?: $crafts) !== 1;
            if (in_array($as ?: $table, $names, true) || ($isCrafts && !$isKnown)) {
                $added[] = $table;
            } elseif ($isOfOthers || $isPlugins) {
                $ofOthers[] = $table;
            }
        }
        // (A query of the site's own inside it. One of Craft's has its cache tags.)
        $elements = $prefix . 'elements';
        if (count(array_keys($tables, [$elements, 'elements'], true)) > self::timesRead($sql)) {
            $ofOthers[] = $elements;
        }
        $this->added = array_values(array_unique($added));
        $this->ofOthers = array_values(array_unique($ofOthers));
    }

    /**
     * How often Craft's table of all elements is read by the element queries in a statement: twice by each, once to
     * find some, as `elementsId`, and once for all there is about them. One that only counts reads it once.
     */
    private static function timesRead(string $sql): int
    {
        preg_match('/\bfrom\s*(\(?)/i', $sql, $first);
        $isCounted = ($first[1] ?? '') === '';

        return 2 * (int) preg_match_all('/\bas\s+[`"]?elementsId\b/i', $sql) + (int) $isCounted;
    }

    /** @return string[] What the tables that were joined to a query are called in it. (It joins its own as it's sent.) */
    private static function addedTo(?ElementQuery $query): array
    {
        $names = [];
        foreach ($query->join ?? [] as [, $tables]) {
            foreach ((array) $tables as $as => $table) {
                // (`{venue: '{{%elements_sites}}'}`, `'{{%elements_sites}} venue'` or only the table)
                $name = is_string($as) || !is_string($table)
                    ? (string) $as
                    : Craft::$app->getDb()->getSchema()->getRawTableName($table);
                $names[] = trim((string) preg_replace('/^.*\s/s', '', $name), '`"[]');
            }
        }

        return $names;
    }

    /**
     * What the site puts before the name of each table: every element query reads Craft's of all elements
     *
     * @param list<array{string, string}> $tables
     */
    private static function prefixIn(array $tables): string
    {
        foreach ($tables as [$table, $name]) {
            if ($name === 'elements') {
                return substr($table, 0, -strlen($name));
            }
        }

        return '';
    }

    private static function isForField(string $name, string $table): bool
    {
        return str_starts_with($name, $table) && preg_match(self::FOR_FIELD, substr($name, strlen($table))) === 1;
    }
}
