<?php

declare(strict_types=1);

namespace backend\components;

/**
 * CSV for spreadsheets, safe against formula injection: a cell that a spreadsheet
 * would evaluate (starting with = + - @, tab or carriage return) gets a leading
 * apostrophe, then RFC 4180 quoting. Values like reasons and scopes are typed by
 * admins or come from requests, so they are untrusted.
 */
final class Csv
{
    /** @param array<int,mixed> $cells */
    public static function line(array $cells): string
    {
        return implode(',', array_map([self::class, 'cell'], $cells)) . "\r\n";
    }

    /** @param mixed $value */
    public static function cell($value): string
    {
        $v = (string) $value;
        if ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) {
            $v = "'" . $v;
        }

        return '"' . str_replace('"', '""', $v) . '"';
    }
}
