<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Receipts\CancelReceiptRequest;
use App\Http\Requests\Receipts\StoreReceiptRequest;
use App\Http\Resources\Receipts\ReceiptResource;
use App\Models\Receipt;
use App\Services\Payments\ReceiptService;
use App\Support\Sort\UnitOrder;
use Illuminate\Http\JsonResponse;

/**
 * Receipts (إيصالات القبض): the collection page's list, creating receipts and cancelling one as a
 * whole. One collection act issues **one receipt per installment** (owner rule 2026-11-03), so a
 * payment covering three installments returns three numbered receipts.
 */
class ReceiptsController extends Controller
{
    public function __construct(private ReceiptService $receiptService) {}

    public function index(): JsonResponse
    {
        $this->authorize('contracts.view');

        $query = Receipt::query();

        if ($status = request('status')) {
            $query->where('status', $status);
        }
        if ($contractId = request('contract_id')) {
            $query->where('contract_id', $contractId);
        }
        if ($method = request('payment_method')) {
            $query->where('payment_method', $method);
        }
        if ($from = request('from')) {
            $query->whereDate('paid_at', '>=', $from);
        }
        if ($to = request('to')) {
            $query->whereDate('paid_at', '<=', $to);
        }
        if ($clientId = request('client_id')) {
            $query->whereHas('contract', fn ($q) => $q->where('client_id', $clientId));
        }
        if ($unitId = request('unit_id')) {
            // A unit may be resold, so this lists every receipt ever collected on it, whoever paid.
            $query->whereHas('contract', fn ($q) => $q->where('unit_id', $unitId));
        }
        if ($search = trim((string) request('search'))) {
            // The page searches by receipt number, contract number, client or unit.
            $query->where(function ($q) use ($search) {
                $like = "%{$search}%";
                $q->where('number', 'like', $like)
                    ->orWhereHas('contract', fn ($c) => $c->where('number', 'like', $like)
                        ->orWhereHas('client', fn ($cl) => $cl->where('name', 'like', $like)->orWhere('phone', 'like', $like))
                        ->orWhereHas('unit', fn ($u) => $u->where('name', 'like', $like)
                            ->orWhereHas('building', fn ($b) => $b->where('name', 'like', $like))));
            });
        }

        // Default order (and «الوحدة»): building first, then the unit number naturally.
        $sortable = ['id', 'number', 'paid_at', 'total_amount', 'status', 'created_at'];
        $sort = (string) request('sort', 'unit');
        $dir = request('dir') === 'desc' ? 'desc' : 'asc';
        $byUnit = $sort === 'unit' || ! in_array($sort, $sortable, true);

        $query->with('contract.client', 'contract.unit.building', 'installmentPayments.installment', 'downPayments', 'createdBy');

        if ($byUnit) {
            UnitOrder::apply(
                $query,
                '(select b.name from buildings b join units u on u.building_id = b.id join contracts c on c.unit_id = u.id where c.id = receipts.contract_id)',
                '(select u.name from units u join contracts c on c.unit_id = u.id where c.id = receipts.contract_id)',
                $dir
            );
            $query->orderBy('receipts.id');
        } else {
            $query->orderBy($sort, $dir)->orderBy('id', $dir);
        }

        $perPage = max(1, min((int) request('per_page', 15), 100));
        $receipts = $query->paginate($perPage)->withQueryString();

        return response()->json([
            'data' => ReceiptResource::collection($receipts),
            'meta' => [
                'current_page' => $receipts->currentPage(),
                'last_page' => $receipts->lastPage(),
                'per_page' => $receipts->perPage(),
                'total' => $receipts->total(),
                'from' => $receipts->firstItem(),
                'to' => $receipts->lastItem(),
            ],
        ]);
    }

    public function show(Receipt $receipt): JsonResponse
    {
        $this->authorize('contracts.view');

        return response()->json([
            'data' => new ReceiptResource($receipt->load(
                'contract.client',
                'contract.unit.building',
                'installmentPayments.installment',
                'downPayments',
                'createdBy'
            )),
        ]);
    }

    public function store(StoreReceiptRequest $request): JsonResponse
    {
        $receipts = $this->receiptService->create($request->validated(), $request->user());

        $resources = collect($receipts)
            ->map(fn (Receipt $receipt) => new ReceiptResource($receipt->load('createdBy')))
            ->values();

        // `data` is the first receipt (so a single-payment call reads exactly as before); `meta`
        // carries every receipt the act produced, in numbering order.
        return response()->json([
            'data' => $resources->first(),
            'meta' => [
                'count' => $resources->count(),
                'receipts' => $resources,
            ],
        ], 201);
    }

    public function cancel(CancelReceiptRequest $request, Receipt $receipt): JsonResponse
    {
        $receipt = $this->receiptService->cancel(
            $receipt,
            $request->validated('cancel_reason'),
            $request->user()
        );

        return response()->json([
            'data' => new ReceiptResource($receipt->load('createdBy')),
        ]);
    }
}
