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
    /**
     * Names that only Craft (5.0 to 5.12) gives to tables, for something about the elements themselves. (The last two
     * needn't be looked at: a structure is part of the site's setup, and every page looks out for the search index.)
     */
    private const CRAFTS = '/^(?:subElements|g_u|ugu\d+|relations_[a-z]{10}|target_(?:nested|container)elements\d+'
        . '|(?:sources|targets|entries_authors|usergroups_users)\d+|structures|searchindex)$/';

    /** ... and that a site can give, too, like the tables' own names. Then the conditions say what it's for (OwnRows). */
    private const ANYONES = ['owners', 'sources'];

    /** Craft only asks of what an element is in whether that's a draft or a revision */
    private const MORE_OF_OWNERS = '/\bowners[`"]?\.[`"]?+(?!(?:id|draftId|revisionId)\b)/i';

    /** ... and about others: blocks that link to something, whether what a block is in is there */
    private const CRAFTS_OTHERS = '/^(?:source_(?:nested|container)elements\d+|nestedelement_targets\d+'
        . '|public_owner(?:s|_[a-z]+)_\d+)$/';

    /** ... and whether a field has something in it: after the table's name its ID, and five letters by chance. (Before
        5.12.9 it was the field's handle.) */
    private const FOR_FIELD = '/^_\w+_[a-z]{5}$/';

    /** ... or what's in such a block of fields. Craft calls the block then what it calls the elements themselves. */
    private const IN_BLOCK = '/\belements_sites[`"]?\.[`"]?id[`"]?\s*=\s*[`"]?elements_sites_\w+_[a-z]{5}[`"]?\.'
        . '[`"]?id\b/';

    private const CRAFTS_QUERIES = 'craft\\elements\\db\\';

    /** Whether one of Craft's own queries sends it */
    private readonly bool $isCrafts;

    /** Whether it's an element query's as a whole. (One can be in a statement of the site's own, too.) */
    private readonly bool $isAbout;

    /** @var string[] What the tables that the site's own code joined are called in it */
    private readonly array $joined;

    /** @var array{string[], string[]}|null */
    private ?array $tables = null;

    /**
     * @param string $sql An element query's statement that's about to be sent
     * @param bool $hasOwners Whether it says whose elements it's about: when one of the owners changes is known then
     */
    public function __construct(private readonly string $sql, private readonly bool $hasOwners)
    {
        $query = Sender::elementQuery();
        $this->isCrafts = $query === null || str_starts_with($query::class, self::CRAFTS_QUERIES);
        $this->isAbout = $query !== null || !str_contains($sql, ReadStatement::OF_QUERY);
        $this->joined = self::addedTo($query);
    }

    /** @return string[] Those the site's own code added. What's read there can be about anything. */
    public function added(): array
    {
        return $this->tables()[0];
    }

    /** @return string[] Those with something about other elements, which an option of Craft's or a plugin's goes by */
    public function ofOthers(): array
    {
        return $this->tables()[1];
    }

    /** @return array{string[], string[]} Both, looked for when someone asks: by then, the visitor has their page */
    private function tables(): array
    {
        if ($this->tables !== null) {
            return $this->tables;
        }
        $tables = Sql::namedTables($this->sql);
        $prefix = self::prefixIn($tables);
        $own = OwnRows::in($this->sql, $prefix, $this->isAbout, !$this->isCrafts && $this->hasOwners);
        $asksMore = preg_match(self::MORE_OF_OWNERS, $this->sql) === 1;
        $inBlocks = preg_match_all(self::IN_BLOCK, $this->sql);
        [$added, $ofOthers] = [[], []];
        foreach (array_unique($tables, SORT_REGULAR) as [$table, $as]) {
            $name = self::nameOf($table, $prefix);
            // (Each time it's read by this name. A plugin's own query can call the tables anything.)
            $asked = count(array_keys($tables, [$table, $as], true)) - count(array_keys($own, [$table, $as], true));
            $isOwn = $asked <= 0
                && (!$this->isCrafts || strcasecmp($as, $name) === 0 || in_array($as, self::ANYONES, true))
                && ($as !== 'owners' || !$asksMore);
            if (in_array($as ?: $table, $this->joined, true)) {
                $added[] = $table;
            } elseif (preg_match(self::CRAFTS_OTHERS, $as) === 1 || self::isForField($as, $name)) {
                $ofOthers[] = $table;
            } elseif (!$isOwn && preg_match(self::CRAFTS, $as ?: $name) !== 1) {
                // (Elements: a query of the site's own inside it. One of Craft's has its cache tags.)
                $isOfOthers = !$this->isCrafts || ($name === $as
                    && ($name === 'elements' || ($name === 'elements_sites' && $asked <= $inBlocks)));
                $isOfOthers ? $ofOthers[] = $table : $added[] = $table;
            }
        }

        return $this->tables = [array_values(array_unique($added)), array_values(array_unique($ofOthers))];
    }

    /** What Craft or a plugin calls a table: another one with the same name has a point before it */
    public static function nameOf(string $table, string $prefix): string
    {
        return str_starts_with($table, $prefix) ? substr($table, strlen($prefix)) : ".$table";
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
