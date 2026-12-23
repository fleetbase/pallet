<?php

namespace Fleetbase\Pallet\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * The next number of a document by the pattern in the settings (`numbers.transfer`, `numbers.cycle_count`):
 * `{yyyy}`, `{yy}`, `{mm}` and `{dd}` are the day it is made, `{seq:4}` counts up within what comes before it.
 * Purchase and sales orders keep their own (Purchasing::nextNumber, Selling), which lock the rows they count.
 */
class Numbers
{
    public static function next(string $key, Model $model, string $column, ?Carbon $at = null): string
    {
        $company = $model->company_uuid ?: session('company');
        $pattern = trim((string) PalletSettings::get("numbers.{$key}", null, $company)) ?: (string) PalletSettings::DEFAULTS['numbers'][$key];
        $at ??= now();
        $text  = strtr($pattern, ['{yyyy}' => $at->format('Y'), '{yy}' => $at->format('y'), '{mm}' => $at->format('m'), '{dd}' => $at->format('d')]);
        $taken = fn (string $number) => $model->newQueryWithoutScopes()->where($column, $number)->exists();

        if (!preg_match('/\{seq(?::(\d+))?\}/', $text, $found)) {
            do {
                $number = $text . '-' . strtoupper(Str::random(6));
            } while ($taken($number));

            return $number;
        }

        [$before, $after] = explode($found[0], $text, 2);
        $last             = $model->newQueryWithoutScopes()->where('company_uuid', $company)->where($column, 'like', addcslashes($before, '%_\\') . '%')->toBase()->pluck($column)
            ->map(fn ($number) => preg_match('/^' . preg_quote($before, '/') . '(\d+)' . preg_quote($after, '/') . '$/', (string) $number, $part) ? (int) $part[1] : 0)->max() ?? 0;

        // the column is unique for everybody, so a number another organization has is passed over
        do {
            $number = $before . str_pad((string) (++$last), (int) ($found[1] ?? 1), '0', STR_PAD_LEFT) . $after;
        } while ($taken($number));

        return $number;
    }
}
