<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

/**
 * A statement a page was made with. Craft collects cache tags for what an element query finds, but not for what's
 * looked up without one: `SELECT title FROM elements_sites WHERE elementId = 5` in a template, or in Craft's own
 * getElementUriForSite(). When that element changes, Craft tells by its ID. So its tag is all the page needs, if
 * nothing that the statement reads can be about another element.
 */
final class ReadStatement
{
    /** In every element query's statement, apart from those that only count or look whether there are any */
    private const OF_QUERY = 'siteSettingsId';
    private const LIKE_A_QUERY = '/\bfrom\s+[`"]?\w*elements[`"]?\s.*\bjoin\s+[`"]?\w*elements_sites\b/is';

    private const GIVEN = '[`"]?\s*(?:=\s*(:\w+|\d+)|in\s*\(([^()]*)\))/i';

    /** In an element query: whose blocks it looks for, and whose links or authors (`relatedTo({sourceElement: 5})`) */
    private const OWNED = '/\b(?:primaryOwnerId|ownerId)' . self::GIVEN;
    private const LINKED = '/\b(?:primaryOwnerId|ownerId|sourceId|entryId)' . self::GIVEN;

    /** Whether an element query sent it. (Craft's cache tags say what that can find.) */
    public readonly bool $isOfQuery;

    /** What that element query reads besides the elements it finds */
    public readonly ?JoinedTables $joined;

    /** How old what it gave can be, in seconds: a site can keep it in Craft's cache (`craft.query()…cache(60)`) */
    public int $age = 0;

    /** @var list<array<int|string, mixed>>|null The values it was sent with, each time; null if they say nothing */
    private ?array $values;

    /** @var string[]|null */
    private ?array $tables = null;

    /** @param string $sql If it's being sent just now, made meanwhile: who sends it is looked at */
    public function __construct(public readonly string $sql)
    {
        $this->isOfQuery = str_contains($sql, self::OF_QUERY)
            || (preg_match(self::LIKE_A_QUERY, $sql) === 1 && Sender::isElementQuery());
        $this->joined = $this->isOfQuery ? new JoinedTables($sql, preg_match(self::OWNED, $sql) === 1) : null;
        $this->values = $this->isOfQuery && preg_match(self::LINKED, $sql) !== 1 ? null : [];
    }

    /** @return string[] The tables it reads (Sql::readTables()) */
    public function tables(): array
    {
        return $this->tables ??= Sql::readTables($this->sql, $this->isOfQuery);
    }

    /** @param array<int|string, mixed> $values */
    public function sentWith(array $values, int $age = 0): void
    {
        if ($this->values !== null) {
            // (Not as references: with bindParam(), one command can be sent again and again for the next one)
            $this->values[] = array_map(static fn(mixed $value) => $value, $values);
        }
        $this->age = max($this->age, $age);
    }

    /**
     * The elements it asked for by their IDs, that Craft may have collected no cache tag for
     *
     * @param array<string, array<int|string, string>> $columns The tables about elements that it reads, and which of
     *        their columns say whose a row is (SureConditions::valuesOf())
     * @return int[]|null Null if what it read there can be about any element
     */
    public function elementIds(array $columns): ?array
    {
        if ($this->isOfQuery) {
            preg_match_all(self::LINKED, $this->values === null ? '' : $this->sql, $found);

            return array_filter($this->numbersFor([...$found[1], ...$found[2]]), is_int(...));
        }
        $asked = $columns === [] ? [] : SureConditions::of($this->sql)?->valuesOf($columns);
        $ids = $asked === null ? [null] : $this->numbersFor($asked);

        return in_array(null, $ids, true) ? null : $ids;
    }

    /**
     * @param string[] $asked What the statement says instead: `5`, `:qp0`, `:qp1, :qp2`
     * @return array<int|null> Null for what isn't a number
     */
    private function numbersFor(array $asked): array
    {
        $names = preg_split('/[\s,]+/', implode(',', $asked), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $numbers = [];
        foreach ($this->values ?: [[]] as $values) {
            foreach ($names as $name) {
                $value = $name[0] === ':' ? $values[$name] ?? $values[substr($name, 1)] ?? null : $name;
                $numbers[] = is_numeric($value) ? (int) $value : null;
            }
        }

        return array_values(array_unique($numbers));
    }
}
