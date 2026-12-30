<?php

declare(strict_types=1);

namespace livehand\abtestcraft\readypages;

/**
 * Finds a visitor's own values in a page: their IP address, an ad's click ID, their ID with an analytics tool. Such a
 * page is theirs alone.
 */
final class Secrets
{
    /** What's in IDs besides letters and digits. A page can show these as they are: it has no need to clean them up. */
    private const USUAL = '/^[\w.:*|+\/=@~-]+$/D';

    /** How much of an ID's part is looked for */
    private const PIECE = 12;

    public static function isUsual(string $value): bool
    {
        return preg_match(self::USUAL, $value) === 1;
    }

    /** Whether an ID can be left out of what's compared, because a page with it in it would be noticed */
    public static function canBeFound(string $id): bool
    {
        return self::isUsual($id) && self::pieces($id) !== [];
    }

    /**
     * Whether any of them is in the page, however it's written there
     *
     * @param string[] $secrets
     */
    public static function areIn(string $page, array $secrets): bool
    {
        $page = strtolower($page);
        foreach ($secrets as $secret) {
            $ways = [
                $secret,
                htmlspecialchars($secret, ENT_QUOTES | ENT_SUBSTITUTE),
                rawurlencode($secret),
                urlencode($secret),
                trim((string) json_encode($secret), '"'),
                ...self::pieces($secret),
            ];
            foreach (array_unique($ways) as $way) {
                if ($way !== '' && str_contains($page, strtolower($way))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * What's left of an ID in a page that cuts it off, or only keeps its letters and digits: the beginnings of its
     * longer parts, unless they could be words
     *
     * @return string[]
     */
    private static function pieces(string $id): array
    {
        preg_match_all('/[a-z\d]{8,}/i', $id, $parts);
        $isGenerated = static fn(string $part) => preg_match('/\d/', $part) === 1
            || preg_match_all('/[a-z](?=[A-Z])/', $part) > 2;

        return array_map(
            static fn(string $part) => substr($part, 0, self::PIECE),
            array_filter($parts[0], $isGenerated),
        );
    }
}
