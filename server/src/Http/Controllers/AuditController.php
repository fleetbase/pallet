<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Pallet\Http\Resources\Internal\v1\Audit as AuditResource;
use Fleetbase\Pallet\Models\Audit;
use Fleetbase\Pallet\Models\AuditEventType;
use Fleetbase\Support\Http;
use Illuminate\Http\Request;

/**
 * AuditController — Read-only controller for the WMS operational audit trail.
 *
 * This controller exposes only `index` and `show` endpoints. Audit entries are
 * immutable — they are written programmatically by the system via the AuditService
 * when significant warehouse operational events occur. No create, update, or
 * delete operations are permitted via the API.
 */
class AuditController extends PalletResourceController
{
    /**
     * The package namespace used to resolve from.
     */
    public string $namespace = '\\Fleetbase\\Pallet';

    /**
     * The resource to query.
     *
     * @var string
     */
    public $resource = 'audit';

    /**
     * List all audit trail entries for the authenticated company.
     *
     * Supports filtering via query parameters:
     *   - event_type    : Filter by event category (e.g. stock_adjustment, cycle_count)
     *   - type          : Filter by secondary classification
     *   - auditable_uuid: Filter by the subject model UUID
     *   - auditable_type: Filter by the subject model class
     *   - performed_by  : Filter by the user UUID who performed the action
     *   - search        : Full-text search across action, reason, comments
     *   - sort          : Sort field (default: created_at)
     *   - order         : Sort direction (default: desc)
     *   - limit         : Number of results per page (default: 30)
     *   - page          : Page number
     *
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    public function index(Request $request)
    {
        $query = Audit::where('company_uuid', session('company'))
                      ->with(['performedBy', 'createdBy'])
                      ->orderBy('created_at', 'desc');

        // Filter by event_type
        if ($request->filled('event_type')) {
            $query->where('event_type', $request->input('event_type'));
        }

        // Filter by secondary type
        if ($request->filled('type')) {
            $query->where('type', $request->input('type'));
        }

        // Filter by auditable subject UUID
        if ($request->filled('auditable_uuid')) {
            $query->where('auditable_uuid', $request->input('auditable_uuid'));
        }

        // Filter by auditable subject type
        $auditableType = $request->input('auditable_type', $request->input('subject_type'));
        if (filled($auditableType)) {
            $query->where('auditable_type', $auditableType);
        }

        // Filter by the user who performed the action
        if ($request->filled('performed_by')) {
            // `none` is the system: events no person performed
            $request->input('performed_by') === 'none'
                ? $query->whereNull('performed_by_uuid')
                : $query->where('performed_by_uuid', $request->input('performed_by'));
        }

        // A date window, inclusive, on when the event was recorded
        if ($request->filled('from')) {
            $query->where('created_at', '>=', \Illuminate\Support\Carbon::parse($request->input('from'))->startOfDay());
        }
        if ($request->filled('to')) {
            $query->where('created_at', '<=', \Illuminate\Support\Carbon::parse($request->input('to'))->endOfDay());
        }

        // Full-text search
        $search = $request->input('search', $request->input('query'));
        if (filled($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('action', 'like', "%{$search}%")
                  ->orWhere('reason', 'like', "%{$search}%")
                  ->orWhere('comments', 'like', "%{$search}%")
                  ->orWhere('event_type', 'like', "%{$search}%")
                  ->orWhere('meta', 'like', "%{$search}%");
            });
        }

        // Sorting
        $sortField    = $request->input('sort', 'created_at');
        $sortOrder    = $request->input('order', 'desc');
        $allowedSorts = ['created_at', 'event_type', 'action', 'type', 'completed_at'];
        if (in_array($sortField, $allowedSorts)) {
            $query->orderBy($sortField, $sortOrder === 'asc' ? 'asc' : 'desc');
        }

        // Pagination
        $limit  = (int) $request->input('limit', 30);
        $limit  = min(max($limit, 1), 100);
        $audits = $query->paginate($limit);

        // This controller builds its own query, so it also has to apply the
        // resource envelope the rest of the API relies on. Without it the
        // collection falls back to Laravel's default `data` key, which the
        // Ember store cannot match — the audits screen rendered nothing.
        if (Http::isInternalRequest($request)) {
            AuditResource::wrap((new Audit())->getPluralName());
        }

        return AuditResource::collection($audits);
    }

    /**
     * Show a single audit trail entry by its public_id or UUID.
     *
     * @return AuditResource|\Illuminate\Http\JsonResponse
     */
    public function show(string $id)
    {
        $audit = Audit::where('company_uuid', session('company'))
                      ->where(function ($q) use ($id) {
                          $q->where('public_id', $id)
                            ->orWhere('uuid', $id);
                      })
                      ->with(['performedBy', 'createdBy'])
                      ->first();

        if (!$audit) {
            return response()->json(['error' => 'Audit record not found.'], 404);
        }

        return response()->json(['audit' => array_merge((new AuditResource($audit))->resolve(), ['related' => $this->related($audit)])]);
    }

    /**
     * Counts for the trail's tabs and its person filter: all events, per event type and
     * per person, in the same date window and search as the list.
     */
    public function counts(Request $request)
    {
        $base = Audit::where('company_uuid', session('company'))
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', \Illuminate\Support\Carbon::parse($request->input('from'))->startOfDay()))
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<=', \Illuminate\Support\Carbon::parse($request->input('to'))->endOfDay()));

        $byType   = (clone $base)->selectRaw('event_type, count(*) as total')->groupBy('event_type')->pluck('total', 'event_type');
        $byPerson = (clone $base)->selectRaw('performed_by_uuid, count(*) as total')->groupBy('performed_by_uuid')->pluck('total', 'performed_by_uuid');
        $names    = \Fleetbase\Models\User::whereIn('uuid', $byPerson->keys()->filter())->pluck('name', 'uuid');

        return response()->json([
            'all'         => (int) $byType->sum(),
            'types'       => $byType->map(fn ($n) => (int) $n),
            'people'      => $byPerson->map(fn ($n, $uuid) => ['uuid' => $uuid ?: 'none', 'name' => $names[$uuid] ?? 'System', 'count' => (int) $n])->values(),
        ]);
    }

    /**
     * What the event points at, read from the record itself. Rows written before
     * before-and-after values were recorded can still say what changed when the record
     * holds it: an adjustment keeps its before and after quantities.
     */
    protected function related(Audit $audit): array
    {
        $record = $audit->auditable_type && class_exists($audit->auditable_type)
            ? $audit->auditable_type::withoutGlobalScopes()->where('uuid', $audit->auditable_uuid)->first()
            : null;

        $related = [
            'exists'    => (bool) $record,
            'public_id' => $record?->public_id,
            'number'    => $audit->subject_reference,
            'status'    => $record?->status,
            'changes'   => [],
        ];

        if ($record instanceof \Fleetbase\Pallet\Models\StockAdjustment) {
            $warehouse = $record->warehouse_uuid ? \Fleetbase\Pallet\Models\Warehouse::where('uuid', $record->warehouse_uuid)->value('name') : null;
            $product   = $record->product_uuid ? \Fleetbase\Pallet\Models\Product::where('uuid', $record->product_uuid)->first(['name', 'sku', 'public_id']) : null;
            $related   = array_merge($related, [
                'kind'      => 'adjustment',
                'warehouse' => $warehouse,
                'product'   => $product ? ['name' => $product->name, 'sku' => $product->sku, 'public_id' => $product->public_id] : null,
                'quantity'  => (int) $record->quantity,
                'changes'   => [
                    ['field' => 'On hand', 'before' => $record->before_quantity, 'after' => $record->after_quantity],
                ],
            ]);
        }

        // A transfer named in the reason links to that transfer
        if (preg_match('/\bTR-[0-9A-F]{8,}\b/i', (string) $audit->reason, $match)) {
            $transfer = \Fleetbase\Pallet\Models\StockTransfer::where('company_uuid', session('company'))->where('transfer_number', $match[0])->first(['public_id', 'transfer_number', 'status']);
            if ($transfer) {
                $related['transfer'] = ['public_id' => $transfer->public_id, 'number' => $transfer->transfer_number, 'status' => $transfer->status];
            }
        }

        return $related;
    }

    /**
     * Return all available event type constants for use in frontend filter dropdowns.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function eventTypes()
    {
        return response()->json([
            'eventTypes' => AuditEventType::all(),
        ]);
    }
}
