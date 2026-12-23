<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductVariant;

/**
 * Barcodes and SKUs: the check digit a retail barcode must end in, whether a code is
 * free, and the next one a company can use.
 */
class Barcode
{
    /** The digit EAN-13, UPC-A, EAN-8 and ITF-14 codes end in. */
    public static function checkDigit(string $digits): int
    {
        $sum = 0;
        foreach (array_reverse(str_split($digits)) as $index => $digit) {
            $sum += (int) $digit * ($index % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10;
    }

    /**
     * Why a retail barcode cannot be right, or null. Codes that are not 8, 12, 13 or 14
     * digits are the company's own and are taken as they are.
     *
     * @return array{message: string, suggestion: string}|null
     */
    public static function problem(?string $code): ?array
    {
        if (!$code || !preg_match('/^(\d{8}|\d{12}|\d{13}|\d{14})$/', $code)) {
            return null;
        }
        $type     = [8 => 'EAN-8', 12 => 'UPC-A', 13 => 'EAN-13', 14 => 'ITF-14'][strlen($code)];
        $body     = substr($code, 0, -1);
        $expected = self::checkDigit($body);

        return (int) substr($code, -1) === $expected ? null : [
            'message'    => "Wrong check digit for {$type}: it should end in {$expected}.",
            'suggestion' => $body . $expected,
        ];
    }

    /** The product or variant already using a SKU or barcode, if any. */
    public static function owner(string $column, ?string $value, ?string $exceptUuid = null): Product|ProductVariant|null
    {
        if (!$value) {
            return null;
        }
        foreach ([Product::class, ProductVariant::class] as $class) {
            $owner = $class::where('company_uuid', session('company'))->where($column, $value)->when($exceptUuid, fn ($query) => $query->where('uuid', '!=', $exceptUuid))->first();
            if ($owner) {
                return $owner;
            }
        }

        return null;
    }

    /** The first free SKU after one that is taken: SSB-1001 → SSB-1002; PRB → PRB-2. */
    public static function nextSku(string $sku, array $alsoTaken = []): string
    {
        [$stem, $number, $width] = preg_match('/^(.*?)(\d+)$/', $sku, $parts) ? [$parts[1], (int) $parts[2], strlen($parts[2])] : [$sku . '-', 1, 1];
        $taken                   = array_flip($alsoTaken);
        foreach ([Product::class, ProductVariant::class] as $class) {
            $taken += $class::where('company_uuid', session('company'))->where('sku', 'like', addcslashes($stem, '%_\\') . '%')->pluck('sku')->flip()->all();
        }
        do {
            $next = $stem . str_pad((string) ++$number, $width, '0', STR_PAD_LEFT);
        } while (isset($taken[$next]));

        return $next;
    }

    /**
     * Unused EAN-13 codes from the company's prefix (settings, else the 200 range kept for
     * in-house use), numbered after the highest one already given out.
     *
     * @return array<int, string>
     */
    public static function generate(int $count = 1): array
    {
        $prefix  = substr(preg_replace('/\D/', '', (string) PalletSettings::get('labels.barcode_prefix')) ?: '200', 0, 11);
        $width   = 12 - strlen($prefix);
        $highest = collect([Product::class, ProductVariant::class])
            ->map(fn ($class) => $class::withTrashed()->where('company_uuid', session('company'))->where('barcode', 'like', $prefix . '%')->whereRaw('LENGTH(barcode) = 13')->max('barcode'))
            ->max();
        $sequence = $highest ? (int) substr($highest, strlen($prefix), $width) : 0;

        $codes = [];
        while (count($codes) < $count) {
            $body    = $prefix . str_pad((string) ++$sequence, $width, '0', STR_PAD_LEFT);
            $codes[] = $body . self::checkDigit($body);
        }

        return $codes;
    }
}
