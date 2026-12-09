<?php

namespace App\Support;

/**
 * Analitik ma'lumotlarni CSV ga: ichma-ich maydonlar «morning.present» kabi ustunga yoyiladi, ro'yxatlar «; » bilan,
 * UTF-8 BOM — Excel to'g'ri ochishi uchun. API (?format=csv) va kunlik eksport bir xil ko'rinishda.
 */
class AnalyticsCsv
{
    public static function make(array $rows): string
    {
        $flat = array_map(fn ($row) => self::flatten($row), $rows);
        $cols = array_values(array_unique(array_merge(...array_map('array_keys', $flat ?: [[]]))));
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $cols);
        foreach ($flat as $row) {
            fputcsv($out, array_map(fn ($c) => $row[$c] ?? '', $cols));
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    public static function flatten(array $row, string $prefix = ''): array
    {
        $out = [];
        foreach ($row as $k => $v) {
            if (is_array($v) && array_is_list($v)) {
                $out[$prefix.$k] = implode('; ', array_map('strval', $v));
            } elseif (is_array($v)) {
                $out += self::flatten($v, $prefix.$k.'.');
            } else {
                $out[$prefix.$k] = is_bool($v) ? ($v ? 'true' : 'false') : $v;
            }
        }

        return $out;
    }
}
