<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Models\Setting;
use Fleetbase\Pallet\Models\Warehouse;
use Illuminate\Support\Str;

/**
 * The organization's printers for labels. A `browser` printer is one chosen in the print dialog
 * of whoever prints; a `network` printer takes ZPL on a raw TCP port (9100 on most), and the job
 * goes to it from this server, which therefore has to be able to reach it.
 */
class Printers
{
    public const KEY      = 'pallet.printers';
    public const KINDS    = ['browser', 'network'];
    public const PORT     = 9100;
    public const TIMEOUT  = 4;
    public const MANAGE   = 'update setting';

    /** @return array<int, array<string, mixed>> */
    public static function all(): array
    {
        $stored = Setting::lookupFromCompany(self::KEY, []);
        $houses = Warehouse::withOnly([])->where('company_uuid', session('company'))->whereIn('uuid', array_filter(array_column(is_array($stored) ? $stored : [], 'warehouse_uuid')))->pluck('name', 'uuid');

        return collect(is_array($stored) ? $stored : [])->filter(fn ($printer) => is_array($printer) && !empty($printer['id']))->map(fn ($printer) => self::shape($printer) + ['id' => $printer['id'], 'warehouse' => $houses[$printer['warehouse_uuid'] ?? ''] ?? null])->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }

    public static function find(string $id): array
    {
        return collect(self::all())->firstWhere('id', $id) ?? throw new \RuntimeException('That printer is no longer in the list.');
    }

    /** The printer labels of a kind go to unless somebody chooses another: the warehouse's own first. */
    public static function defaultFor(string $kind, ?string $warehouseUuid = null): ?array
    {
        $mine = collect(self::all())->filter(fn ($printer) => in_array($kind, $printer['default_for'], true));

        return $mine->firstWhere('warehouse_uuid', $warehouseUuid) ?? $mine->firstWhere('warehouse_uuid', null) ?? ($warehouseUuid ? null : $mine->first());
    }

    /** Adds a printer, or changes the one with `$id`. */
    public static function save(array $data, ?string $id = null): array
    {
        self::mayManage();
        $all     = collect(self::stored());
        $printer = self::shape($data) + ['id' => $id ?? (string) Str::uuid()];
        if ($id && !$all->contains('id', $id)) {
            throw new \RuntimeException('That printer is no longer in the list.');
        }
        if ($printer['name'] === '') {
            throw new \RuntimeException('Give the printer a name.');
        }
        if ($all->contains(fn ($other) => $other['id'] !== $printer['id'] && mb_strtolower((string) ($other['name'] ?? '')) === mb_strtolower($printer['name']))) {
            throw new \RuntimeException("There is already a printer called {$printer['name']}.");
        }
        if (!in_array($data['kind'] ?? null, self::KINDS, true)) {
            throw new \RuntimeException('Choose whether it prints from the browser or is a label printer on the network.');
        }
        if ($printer['kind'] === 'network') {
            if (!self::isHost((string) $printer['host'])) {
                throw new \RuntimeException('Enter the printer’s address on the network: an IP address or a host name, without http://.');
            }
            if ($printer['port'] < 1 || $printer['port'] > 65535) {
                throw new \RuntimeException('The port is a number between 1 and 65535. Most label printers listen on 9100.');
            }
        }
        if ($printer['warehouse_uuid'] && !Warehouse::withOnly([])->where('company_uuid', session('company'))->where('uuid', $printer['warehouse_uuid'])->exists()) {
            throw new \RuntimeException('That warehouse could not be found.');
        }
        // one default for each kind of label in a warehouse: this one takes it over
        $all = $all->reject(fn ($other) => $other['id'] === $printer['id'])->map(function ($other) use ($printer) {
            if (($other['warehouse_uuid'] ?? null) === $printer['warehouse_uuid']) {
                $other['default_for'] = array_values(array_diff((array) ($other['default_for'] ?? []), $printer['default_for']));
            }

            return $other;
        })->push($printer)->values()->all();
        Setting::configureCompany(self::KEY, $all);

        return self::find($printer['id']);
    }

    public static function remove(string $id): void
    {
        self::mayManage();
        $all = collect(self::stored());
        if (!$all->contains('id', $id)) {
            throw new \RuntimeException('That printer is no longer in the list.');
        }
        Setting::configureCompany(self::KEY, $all->reject(fn ($printer) => $printer['id'] === $id)->values()->all());
    }

    /**
     * Sends ZPL to a network printer over a raw TCP socket. Nothing comes back from the printer:
     * success means it took the bytes, not that paper came out.
     *
     * @return int the bytes sent
     */
    public static function send(array $printer, string $zpl): int
    {
        if (($printer['kind'] ?? null) !== 'network') {
            throw new \RuntimeException("{$printer['name']} prints from the browser. Use Print, and choose it in the print dialog.");
        }
        $at     = "{$printer['host']}:{$printer['port']}";
        $socket = @fsockopen((string) $printer['host'], (int) $printer['port'], $code, $why, self::TIMEOUT);
        if (!$socket) {
            throw new \RuntimeException("The server could not reach {$printer['name']} at {$at}" . ($why ? ' (' . rtrim(trim($why), '.') . ')' : '') . '. Check that the printer is on, and on a network this server can reach. Nothing was printed; Download ZPL still works.');
        }
        try {
            stream_set_timeout($socket, self::TIMEOUT);
            $sent = 0;
            $all  = strlen($zpl);
            while ($sent < $all) {
                $part = @fwrite($socket, substr($zpl, $sent, 8192));
                if (!$part || stream_get_meta_data($socket)['timed_out']) {
                    throw new \RuntimeException("{$printer['name']} at {$at} stopped answering after {$sent} of {$all} bytes. Some labels may have printed: look at the printer before sending again.");
                }
                $sent += $part;
            }
            fflush($socket);

            return $sent;
        } finally {
            fclose($socket);
        }
    }

    public static function mayManage(): void
    {
        if (Access::isInstalled() && ($why = Access::refusal(self::MANAGE))) {
            throw new \RuntimeException($why);
        }
    }

    public static function refusal(): ?string
    {
        return Access::isInstalled() ? Access::refusal(self::MANAGE) : null;
    }

    private static function stored(): array
    {
        $stored = Setting::lookupFromCompany(self::KEY, []);

        return array_values(array_filter(is_array($stored) ? $stored : [], fn ($printer) => is_array($printer) && !empty($printer['id'])));
    }

    /** Only what a printer has, each in its own type. */
    private static function shape(array $data): array
    {
        $kind = in_array($data['kind'] ?? null, self::KINDS, true) ? $data['kind'] : 'browser';
        $mm   = fn ($value, int $else) => (int) max(10, min(400, is_numeric($value) ? (float) $value : $else));

        return [
            'name'           => trim(Str::limit(trim((string) ($data['name'] ?? '')), 80, '')),
            'kind'           => $kind,
            'host'           => $kind === 'network' ? strtolower(trim((string) ($data['host'] ?? ''))) : null,
            'port'           => $kind === 'network' ? (int) (($data['port'] ?? null) ?: self::PORT) : null,
            'dpmm'           => in_array((int) ($data['dpmm'] ?? 0), Zpl::DOTS, true) ? (int) $data['dpmm'] : 8,
            'width'          => $mm($data['width'] ?? null, 100),
            'height'         => $mm($data['height'] ?? null, 50),
            'warehouse_uuid' => ($data['warehouse_uuid'] ?? null) ?: null,
            'default_for'    => array_values(array_intersect(Zpl::KINDS, (array) ($data['default_for'] ?? []))),
        ];
    }

    private static function isHost(string $host): bool
    {
        return (bool) filter_var($host, FILTER_VALIDATE_IP) || ($host !== '' && strlen($host) <= 253 && (bool) preg_match('/^(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))*$/', $host));
    }
}
