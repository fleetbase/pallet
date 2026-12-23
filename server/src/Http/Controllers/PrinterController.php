<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\Printers;
use Fleetbase\Pallet\Support\StockControl;
use Fleetbase\Pallet\Support\Zpl;
use Illuminate\Http\Request;

/**
 * Label printers: the organization's list, labels as ZPL, and sending them to a network
 * printer. Anybody who may print labels may use a printer; the list is changed by whoever
 * may change Pallet's settings.
 */
class PrinterController extends Controller
{
    /** GET printers?kind=&warehouse= */
    public function index(Request $request)
    {
        $kind = in_array($request->input('kind'), Zpl::KINDS, true) ? $request->input('kind') : null;

        return response()->json([
            'printers'   => Printers::all(), 'default' => $kind ? (Printers::defaultFor($kind, $request->input('warehouse') ?: null)['id'] ?? null) : null,
            'refusal'    => Printers::refusal(), 'dots' => Zpl::DOTS, 'port' => Printers::PORT,
            'warehouses' => Warehouse::withOnly([])->where('company_uuid', session('company'))->whereNotIn('status', ['closed', 'inactive'])->orderBy('name')->get(['uuid', 'name'])->map(fn ($house) => ['uuid' => $house->uuid, 'name' => $house->name])->values(),
        ]);
    }

    public function store(Request $request)
    {
        return StockControl::attempt(fn () => ['printer' => Printers::save((array) $request->input('printer', [])), 'printers' => Printers::all()]);
    }

    public function update(Request $request, string $id)
    {
        return StockControl::attempt(fn () => ['printer' => Printers::save((array) $request->input('printer', []), $id), 'printers' => Printers::all()]);
    }

    public function destroy(string $id)
    {
        return StockControl::attempt(function () use ($id) {
            Printers::remove($id);

            return ['printers' => Printers::all()];
        });
    }

    /** POST printers/{id}/test: one label that names the printer. A browser printer has nothing to reach. */
    public function testLabel(string $id)
    {
        return StockControl::attempt(function () use ($id) {
            Printers::mayManage();
            $printer = Printers::find($id);

            return ['printer' => $printer['name'], 'at' => "{$printer['host']}:{$printer['port']}", 'bytes' => Printers::send($printer, Zpl::test($printer))];
        });
    }

    /** POST printers/zpl { kind, size: { width, height }, labels: [{ …, copies }], printer }: the labels as text, for any ZPL printer. */
    public function zpl(Request $request)
    {
        return StockControl::attempt(function () use ($request) {
            $printer = $request->input('printer') ? Printers::find((string) $request->input('printer')) : null;

            return ['zpl' => $this->written($request, $printer), 'dpmm' => $printer['dpmm'] ?? 8];
        });
    }

    /** POST printers/{id}/print { kind, size, labels }: the same labels, sent to the printer from this server. */
    public function print(Request $request, string $id)
    {
        return StockControl::attempt(function () use ($request, $id) {
            $printer = Printers::find($id);
            $zpl     = $this->written($request, $printer);

            return ['printer' => $printer['name'], 'at' => "{$printer['host']}:{$printer['port']}", 'bytes' => Printers::send($printer, $zpl), 'labels' => $this->count($request)];
        });
    }

    private function count(Request $request): int
    {
        return (int) collect((array) $request->input('labels', []))->sum(fn ($label) => max(1, (int) data_get($label, 'copies', 1)));
    }

    private function written(Request $request, ?array $printer): string
    {
        $kind   = (string) $request->input('kind');
        $labels = array_values(array_filter((array) $request->input('labels', []), 'is_array'));
        if (!in_array($kind, Zpl::KINDS, true)) {
            throw new \RuntimeException('Say which labels these are: product, location or lot.');
        }
        if (!$labels) {
            throw new \RuntimeException('There are no labels to print. Set a number first.');
        }
        if ($this->count($request) > Zpl::MOST) {
            throw new \RuntimeException('That is over ' . number_format(Zpl::MOST) . ' labels. Print fewer at a time.');
        }
        $size = (array) $request->input('size', []);

        return Zpl::labels($kind, ['width' => $size['width'] ?? $printer['width'] ?? 100, 'height' => $size['height'] ?? $printer['height'] ?? 50], $labels, (int) ($printer['dpmm'] ?? 8));
    }
}
