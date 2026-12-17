<?php

namespace Fleetbase\Pallet\Support;

use Illuminate\Support\Carbon;

/** A GS1 label read into its parts: what it is, its lot, dates, serial and how many. */
class Gs1
{
    /** How long a part is; 0 ends at the separator. */
    private const PARTS = ['00' => 18, '01' => 14, '02' => 14, '10' => 0, '11' => 6, '13' => 6, '15' => 6, '17' => 6, '21' => 0, '30' => 0, '37' => 0];

    /** @return ?array{gtin: ?string, lot: ?string, serial: ?string, expires: ?string, made: ?string, count: ?int} null when it is no GS1 code */
    public static function read(string $code): ?array
    {
        $code  = trim(preg_replace('/^\](C1|d2|Q3|e0)/', '', trim($code), 1, $isMarked));
        $parts = [];
        if (preg_match_all('/\((\d{2})\)([^()]+)/', $code, $found, PREG_SET_ORDER) && str_starts_with($code, '(')) {
            foreach ($found as [, $key, $value]) {
                $parts[$key] = trim($value, " \x1d");
            }
        } elseif ($isMarked || str_contains($code, "\x1d") || preg_match('/^01\d{14}(10|11|13|15|17|21|30|37)/', $code)) {
            $parts = self::split($code);
        }
        $gtin = $parts['01'] ?? $parts['02'] ?? null;
        if (!$parts || (!$gtin && !isset($parts['10']) && !isset($parts['21']))) {
            return null;
        }

        return ['gtin' => $gtin, 'lot' => $parts['10'] ?? null, 'serial' => $parts['21'] ?? null, 'expires' => self::date($parts['17'] ?? $parts['15'] ?? null), 'made' => self::date($parts['11'] ?? $parts['13'] ?? null), 'count' => isset($parts['37']) || isset($parts['30']) ? max(1, (int) ($parts['37'] ?? $parts['30'])) : null];
    }

    private static function split(string $code): array
    {
        $parts = [];
        $rest  = ltrim($code, "\x1d");
        while ($rest !== '') {
            $key = substr($rest, 0, 2);
            if (!isset(self::PARTS[$key])) {
                return $parts;
            }
            $rest        = substr($rest, 2);
            $length      = self::PARTS[$key] ?: (($end = strpos($rest, "\x1d")) === false ? strlen($rest) : $end);
            $parts[$key] = substr($rest, 0, $length);
            $rest        = ltrim(substr($rest, $length), "\x1d");
        }

        return $parts;
    }

    /** YYMMDD; a day of 00 is the last of the month. */
    private static function date(?string $text): ?string
    {
        if (!$text || !preg_match('/^(\d{2})(\d{2})(\d{2})$/', $text, $part) || (int) $part[2] < 1 || (int) $part[2] > 12) {
            return null;
        }
        $month = Carbon::createFromDate(2000 + (int) $part[1], (int) $part[2], 1)->startOfDay();

        return ((int) $part[3] === 0 ? $month->endOfMonth() : $month->addDays((int) $part[3] - 1))->format('Y-m-d');
    }

    /** Every barcode a GTIN can be stored as, the single item's first when it is a case's. */
    public static function barcodes(string $gtin): array
    {
        $plain = ltrim($gtin, '0');

        return array_values(array_unique([$gtin, $plain, str_pad($plain, 12, '0', STR_PAD_LEFT), str_pad($plain, 13, '0', STR_PAD_LEFT), str_pad($plain, 14, '0', STR_PAD_LEFT)]));
    }
}
