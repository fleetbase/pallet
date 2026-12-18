<?php

namespace Fleetbase\Pallet\Support;

/**
 * Labels as ZPL, the language of Zebra and compatible label printers, laid out as the labels
 * the browser draws: the same lines, the same code, in the same places. Sizes are in
 * millimetres; a printer's dots per millimetre (6, 8, 12 or 24) turns them into dots.
 *
 * - `product`: `{ name, sku, lot, expires, location, price, barcode }`
 * - `location` and `lot`: `{ top, corner, code, sub, lines: [], value }`
 *
 * Text is printed with the printer's own scalable font, which has Latin letters only.
 */
class Zpl
{
    public const KINDS = ['product', 'location', 'lot'];
    public const DOTS  = [6, 8, 12, 24];
    public const MOST  = 2000;

    /**
     * @param array{width: int|float, height: int|float} $size
     * @param array<int, array<string, mixed>>            $labels each may carry `copies`
     */
    public static function labels(string $kind, array $size, array $labels, int $dpmm = 8): string
    {
        return implode("\n", array_map(fn ($label) => self::label($kind, $size, (array) $label, $dpmm, (int) ($label['copies'] ?? 1)), $labels)) . "\n";
    }

    public static function label(string $kind, array $size, array $label, int $dpmm = 8, int $copies = 1): string
    {
        $dpmm   = in_array($dpmm, self::DOTS, true) ? $dpmm : 8;
        $width  = max(10, min(300, (float) ($size['width'] ?? 100)));
        $height = max(10, min(400, (float) ($size['height'] ?? 50)));
        $dots   = fn (float $mm) => (int) round($mm * $dpmm);
        $body   = $kind === 'product' ? self::product($label, $width, $height, $dots) : self::sign($label, $width, $height, $dots);

        return implode("\n", ['^XA', '^CI28', '^PW' . $dots($width), '^LL' . $dots($height), '^LH0,0', ...$body, '^PQ' . max(1, min(self::MOST, $copies)), '^XZ']);
    }

    /** One label that says which printer it came out of, to see that the server reaches it. */
    public static function test(array $printer): string
    {
        $size = ['width' => $printer['width'] ?? 100, 'height' => $printer['height'] ?? 50];

        return self::label('lot', $size, ['top' => 'Pallet test label', 'corner' => ($printer['dpmm'] ?? 8) . ' dpmm', 'code' => 'TEST', 'sub' => (string) ($printer['name'] ?? ''), 'value' => 'PALLET-TEST'], (int) ($printer['dpmm'] ?? 8)) . "\n";
    }

    /** What a barcode is called: EAN-13 and UPC-A when the digits end in their check digit, else Code 128. */
    public static function symbology(string $code): string
    {
        if (!preg_match('/^(\d{12}|\d{13})$/', $code)) {
            return 'code128';
        }
        $sum = 0;
        foreach (array_reverse(str_split(substr($code, 0, -1))) as $index => $digit) {
            $sum += (int) $digit * ($index % 2 ? 1 : 3);
        }

        return (string) ((10 - $sum % 10) % 10) === substr($code, -1) ? (strlen($code) === 13 ? 'ean13' : 'upca') : 'code128';
    }

    /* ── The two layouts ──────────────────────────────────────────────── */

    /** As `labelSvg` draws a product label: the name, two lines of facts, the code along the foot. */
    private static function product(array $label, float $width, float $height, \Closure $dots): array
    {
        $isTall = $height > $width;
        $unit   = $isTall ? $width / 60 : min($height / 50, $width / 80);
        $pad    = 4 * $unit;
        $room   = $width - 2 * $pad;
        $out    = [];
        $y      = $pad;
        $write  = function (string $text, float $size) use (&$out, &$y, $pad, $room, $dots) {
            $out[] = self::text($dots($pad), $dots($y), $dots($size), self::fit($text, $room, $size));
            $y += $size * 1.35;
        };
        if (self::has($label, 'name')) {
            $write((string) $label['name'], 4.8 * $unit);
        }
        $rows = [
            [self::has($label, 'sku') ? (string) $label['sku'] : null, self::has($label, 'lot') ? 'Lot ' . $label['lot'] : null],
            [self::has($label, 'expires') ? 'Exp ' . $label['expires'] : null, self::has($label, 'location') ? (string) $label['location'] : null, self::has($label, 'price') ? (string) $label['price'] : null],
        ];
        foreach ($rows as $row) {
            if ($text = implode(' - ', array_filter($row, 'strlen'))) {
                $write($text, 3.6 * $unit);
            }
        }
        if (self::has($label, 'barcode') && self::isPrintable((string) $label['barcode'])) {
            $foot   = 3.4 * $unit;
            $bottom = $height - $pad - $foot - $unit;
            $tall   = max(4 * $unit, min($bottom - ($y + 2 * $unit), $isTall ? 45 * $unit : 18 * $unit));
            array_push($out, ...self::barcode(trim((string) $label['barcode']), $dots($pad), $dots($bottom - $tall), $dots($tall), $dots($room), max(1, $dots(0.6 * $unit))));
        }

        return $out;
    }

    /** As `Warehouse::Label` draws a location or a lot: a line above, the code large, lines under it, the bars along the foot. */
    private static function sign(array $label, float $width, float $height, \Closure $dots): array
    {
        $pad    = max(2, min($width, $height) * 0.06);
        $small  = max(2.2, min(5, $height * 0.075)) * ($width > 200 ? 2.2 : 1);
        $room   = $width - 2 * $pad;
        $code   = (string) ($label['code'] ?? '');
        $lines  = array_values(array_filter(array_map('strval', (array) ($label['lines'] ?? [])), 'strlen'));
        $value  = self::has($label, 'value') && self::isPrintable((string) $label['value']) ? trim((string) $label['value']) : null;
        $big    = min($room / (max(4, mb_strlen($code)) * 0.64), $height * ($value ? 0.34 : 0.4));
        $middle = $lines ? $pad + $small * 2 + $big * 0.8 : ($value ? $height * 0.52 : $height * 0.62);
        $out    = [];
        $corner = self::has($label, 'corner') ? (string) $label['corner'] : '';
        if (self::has($label, 'top')) {
            $out[] = self::text($dots($pad), $dots($pad), $dots($small), self::fit((string) $label['top'], $room - ($corner !== '' ? (mb_strlen($corner) + 2) * $small * 0.56 : 0), $small));
        }
        if ($corner !== '') {
            // a block as wide as the label, with the words pushed to its right edge
            $out[] = '^FO' . $dots($pad) . ',' . $dots($pad) . '^A0N,' . $dots($small) . ',' . $dots($small) . '^FB' . $dots($room) . ',1,0,R^FH^FD' . self::escape(self::plain($corner)) . '^FS';
        }
        if ($code !== '') {
            $out[] = self::text($dots($pad), $dots($middle - $big * 0.8), $dots($big), $code);
        }
        if (self::has($label, 'sub')) {
            $out[] = self::text($dots($pad), $dots($middle + $small * 0.9), $dots($small), self::fit((string) $label['sub'], $room, $small));
        }
        foreach ($lines as $index => $line) {
            $out[] = self::text($dots($pad), $dots($middle + $small * (1.2 + $index * 1.7)), $dots($small), self::fit($line, $room, $small));
        }
        if ($value !== null) {
            $tall = $height * 0.24;
            array_push($out, ...self::barcode($value, $dots($pad), $dots($height - $pad - $tall), $dots($tall * 0.8), $dots($room), max(1, $dots(0.5))));
        }

        return $out;
    }

    /* ── Pieces ───────────────────────────────────────────────────────── */

    private static function has(array $label, string $key): bool
    {
        return isset($label[$key]) && is_scalar($label[$key]) && trim((string) $label[$key]) !== '';
    }

    /** Code 128 holds letters, digits and signs of plain ASCII, as on the drawn label. */
    private static function isPrintable(string $code): bool
    {
        return trim($code) !== '' && !preg_match('/[^ -~]/', trim($code));
    }

    private static function text(int $x, int $y, int $size, string $text): string
    {
        $size = max(10, $size);

        return "^FO{$x},{$y}^A0N,{$size},{$size}^FH^FD" . self::escape(self::plain($text)) . '^FS';
    }

    /** One line, cut to the room it has. */
    private static function fit(string $text, float $room, float $size): string
    {
        $text = self::plain($text);
        $most = max(4, (int) floor($room / ($size * 0.56)));

        return mb_strlen($text) > $most ? rtrim(mb_substr($text, 0, $most - 3)) . '...' : $text;
    }

    private static function plain(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', str_replace(['·', '…', '↑', '↓'], ['-', '...', '^', 'v'], $text))));
    }

    /** With ^FH an underscore starts a hex code, so the signs ZPL reads as commands can be printed. */
    private static function escape(string $text): string
    {
        return strtr($text, ['_' => '_5F', '^' => '_5E', '~' => '_7E', '\\' => '_5C']);
    }

    /** The bars with the code under them, as narrow as it takes to fit the room. */
    private static function barcode(string $code, int $x, int $y, int $tall, int $room, int $widest): array
    {
        $kind    = self::symbology($code);
        $isPairs = (bool) preg_match('/^(\d\d){2,}$/', $code);
        $modules = match ($kind) {
            'ean13', 'upca' => 95,
            default         => ($isPairs ? strlen($code) / 2 : strlen($code)) * 11 + 35,
        };
        $module = max(1, min($widest, intdiv($room, (int) $modules)));
        $bars   = match ($kind) {
            'ean13' => '^BEN,' . $tall . ',Y,N^FD' . substr($code, 0, 12),
            'upca'  => '^BUN,' . $tall . ',Y,N,Y^FD' . substr($code, 0, 11),
            // `>;` starts in the digit-pair set, as the drawn label does; a `>` in the code itself is written `>0`
            default => '^BCN,' . $tall . ',Y,N,N^FH^FD' . ($isPairs ? '>;' . $code : self::escape(str_replace('>', '>0', $code))),
        };

        return ["^BY{$module},3,{$tall}", "^FO{$x},{$y}{$bars}^FS"];
    }
}
