<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

/**
 * CSV cells that are safe to open in a spreadsheet
 */
final class Csv
{
    /**
     * A text cell starting with =, +, -, @, a tab or a carriage return is run
     * as a formula by Excel, LibreOffice and Google Sheets. Campaign and source
     * names come from visitors' links, so one could be "=HYPERLINK(…)". Such a
     * cell gets a leading apostrophe, which spreadsheets show as text. Numbers
     * (a negative difference) are left alone.
     */
    public static function cell(mixed $value): mixed
    {
        if (!is_string($value) || $value === '' || is_numeric($value)) {
            return $value;
        }

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
    }

    /**
     * @param array<int, mixed> $row
     * @return array<int, mixed>
     */
    public static function row(array $row): array
    {
        return array_map(self::cell(...), $row);
    }
}
