<?php

namespace Fleetbase\Pallet\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** Suppliers from a spreadsheet, by the names of its columns. One with a known code, else a known name, is changed; the others are added. */
class SupplierImport
{
    private const NAMES = [
        'name'           => ['name', 'supplier', 'supplier name', 'vendor', 'company'], 'code' => ['code', 'supplier code', 'internal id', 'id', 'vendor code'], 'type' => ['type'], 'status' => ['status'],
        'email'          => ['email', 'e mail', 'order email', 'contact email'], 'phone' => ['phone', 'telephone', 'contact phone', 'mobile'], 'contact_name' => ['contact', 'contact name'], 'country' => ['country', 'country code'],
        'tax_number'     => ['tax id', 'tax number', 'vat', 'gst no', 'uen', 'registration no'], 'currency' => ['currency', 'ccy'], 'payment_terms' => ['payment terms', 'terms', 'payment'], 'incoterms' => ['incoterms', 'incoterm'],
        'lead_time_days' => ['lead time', 'lead time days', 'lead days'], 'min_order' => ['minimum order', 'min order'], 'free_freight' => ['free freight over', 'free freight'], 'notes' => ['notes', 'note'],
    ];

    private const TERMS = ['currency', 'payment_terms', 'incoterms', 'lead_time_days', 'min_order', 'free_freight'];

    public static function run(UploadedFile $file, bool $apply): array
    {
        $read    = ProductImport::read($file);
        $columns = [];
        foreach ($read['headers'] as $index => $header) {
            $name  = trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($header)));
            $field = collect(self::NAMES)->search(fn ($names) => in_array($name, $names, true));
            if ($field && !in_array($field, $columns, true)) {
                $columns[$index] = $field;
            }
        }
        if (!in_array('name', $columns, true)) {
            throw new \RuntimeException('No column is called Name. Name the columns in the first row: Name, Code, Email, Phone, Country, Currency, Payment terms, Lead time.');
        }
        $known  = Suppliers::query()->get();
        $byCode = $known->filter(fn ($row) => $row->internal_id)->keyBy(fn ($row) => mb_strtolower($row->internal_id));
        $byName = $known->keyBy(fn ($row) => mb_strtolower((string) $row->name));
        $seen   = [];
        $rows   = collect($read['rows'])->map(function ($cells, $index) use ($columns, $byCode, $byName, &$seen) {
            $data = [];
            foreach ($columns as $column => $field) {
                if (($value = trim((string) ($cells[$column] ?? ''))) !== '') {
                    in_array($field, self::TERMS, true) ? $data['terms'][$field] = $value : $data[$field] = $value;
                }
            }
            $was     = $byCode[mb_strtolower($data['code'] ?? '')] ?? $byName[mb_strtolower($data['name'] ?? '')] ?? null;
            $problem = self::clean($data, $was);
            $key     = mb_strtolower($data['code'] ?? $data['name'] ?? '');
            $problem ??= isset($seen[$key]) ? "Also on row {$seen[$key]}." : null;
            $seen[$key] ??= $index + 2;

            return ['line' => $index + 2, 'name' => $data['name'] ?? null, 'code' => $data['code'] ?? $was?->internal_id, 'email' => $data['email'] ?? null, 'country' => $data['country'] ?? null, 'currency' => $data['terms']['currency'] ?? null, 'result' => $problem ? 'problem' : ($was ? 'changed' : 'new'), 'problem' => $problem, 'data' => $data, 'was' => $was];
        });
        $counts = ['new' => $rows->where('result', 'new')->count(), 'changed' => $rows->where('result', 'changed')->count(), 'problem' => $rows->where('result', 'problem')->count()];
        if ($apply) {
            DB::transaction(fn () => $rows->where('result', '!=', 'problem')->each(fn ($row) => Suppliers::save($row['was'], $row['data'])));
        }

        return ['file' => $file->getClientOriginalName(), 'is_applied' => $apply, 'counts' => $counts, 'ignored' => array_values(array_diff_key($read['headers'], $columns)), 'rows' => $rows->take(500)->map(fn ($row) => array_diff_key($row, ['data' => 1, 'was' => 1]))->values()];
    }

    /** Words into what is kept; answers what is wrong with the row. */
    private static function clean(array &$data, $was): ?string
    {
        foreach (['type' => Suppliers::TYPES, 'status' => Suppliers::STATUSES] as $key => $options) {
            if (isset($data[$key])) {
                $data[$key] = str_replace([' ', '-'], '_', strtolower($data[$key]));
                if (!in_array($data[$key], $options, true)) {
                    return "“{$data[$key]}” is not a {$key}.";
                }
            }
        }
        if (isset($data['country'])) {
            $code = strlen($data['country']) === 2 ? strtoupper($data['country']) : \Fleetbase\Support\Utils::getCountryCodeByName($data['country']);
            if (!$code) {
                return "“{$data['country']}” is not a country.";
            }
            $data['country'] = $code;
        }
        $currency = strtoupper($data['terms']['currency'] ?? '') ?: ($was ? Suppliers::currency($was) : PalletSettings::currency());
        foreach (['lead_time_days' => 1, 'min_order' => 10 ** ProductImport::decimals($currency), 'free_freight' => 10 ** ProductImport::decimals($currency)] as $key => $times) {
            if (isset($data['terms'][$key])) {
                $number = ProductImport::number($data['terms'][$key]);
                if ($number === null) {
                    return "“{$data['terms'][$key]}” is not a number.";
                }
                $data['terms'][$key] = $number * $times;
            }
        }

        return array_values(Suppliers::issues($data, $was))[0] ?? null;
    }
}
