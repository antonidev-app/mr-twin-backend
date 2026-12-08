<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderReturnResource;
use App\Models\OrderReturn;
use App\Services\Orders\OrderWorkflow;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OrderReturnController extends Controller
{
    protected const NEXT = [
        'requested' => ['approved', 'rejected'],
        'approved' => ['received'],
    ];

    protected const LABELS = ['approved' => 'disetujui', 'rejected' => 'ditolak', 'received' => 'diterima'];

    public function __construct(protected OrderWorkflow $workflow) {}

    public function index(Request $request)
    {
        $request->validate([
            'status' => ['nullable', Rule::in(['requested', 'approved', 'rejected', 'received'])],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        return OrderReturnResource::collection(
            OrderReturn::query()
                ->with(['items.orderItem', 'order.customer'])
                ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
                ->when(! $request->user()->isCentral(), fn ($q) => $q->whereHas(
                    'order',
                    fn ($order) => $order->where('branch_id', $request->user()->branch_id),
                ))
                ->when($request->filled('q'), function ($query) use ($request) {
                    $like = '%'.$request->string('q').'%';
                    // Grouped so the OR cannot widen the branch limit above.
                    $query->where(fn ($query) => $query->where('return_number', 'ilike', $like)
                        ->orWhereHas('order', fn ($order) => $order->where('order_number', 'ilike', $like)
                            ->orWhereHas('customer', fn ($customer) => $customer->where('name', 'ilike', $like))));
                })
                ->latest('id')
                ->paginate(20)
        );
    }

    public function show(OrderReturn $return)
    {
        return $this->detail($return);
    }

    public function update(Request $request, OrderReturn $return)
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(array_keys(self::LABELS))],
            'admin_note' => ['nullable', 'required_if:status,rejected', 'string', 'max:500'],
            // Condition of each returned line, recorded on receipt.
            'items' => ['required_if:status,received', 'array'],
            'items.*.id' => ['required', 'integer', 'distinct'],
            'items.*.restockable' => ['required', 'boolean'],
        ]);
        $status = $validated['status'];

        $this->workflow->locked($return->order, function ($order) use ($request, $return, $validated, $status) {
            $return->refresh();

            abort_unless(
                in_array($status, self::NEXT[$return->status] ?? [], true),
                422,
                'Status retur tidak bisa diubah ke tahap itu.'
            );

            if ($status === 'received') {
                $conditions = collect($validated['items'])->pluck('restockable', 'id');
                abort_unless(
                    $return->items->every(fn ($line) => $conditions->has($line->id)),
                    422,
                    'Isi kondisi semua barang yang diretur.'
                );

                foreach ($return->items as $line) {
                    $restockable = (bool) $conditions[$line->id];
                    $line->update(['restockable' => $restockable]);

                    if ($restockable) {
                        $line->orderItem->increment('restocked_quantity', (float) $line->quantity);
                    }
                }
            }

            $return->update([
                'status' => $status,
                'admin_note' => $validated['admin_note'] ?? $return->admin_note,
                'received_at' => $status === 'received' ? now() : null,
            ]);

            $this->workflow->record(
                $order,
                $order->status,
                'admin',
                $request->user()->name,
                "Retur {$return->return_number} ".self::LABELS[$status].'.',
            );
        });

        return $this->detail($return);
    }

    /** Bookkeeping flag only: the money itself is sent outside this system. */
    public function refund(Request $request, OrderReturn $return)
    {
        $refunded = (bool) $request->validate(['refunded' => ['required', 'boolean']])['refunded'];

        $this->workflow->locked($return->order, function ($order) use ($request, $return, $refunded) {
            $return->refresh();
            abort_unless($return->status === 'received', 422, 'Dana dikembalikan setelah barang retur diterima.');

            if (($return->refunded_at !== null) === $refunded) {
                return;
            }

            $return->update(['refunded_at' => $refunded ? now() : null]);
            $this->workflow->record(
                $order,
                $order->status,
                'admin',
                $request->user()->name,
                "Retur {$return->return_number}: ".($refunded ? 'dana sudah dikembalikan.' : 'tanda pengembalian dana dibatalkan.'),
            );
        });

        return $this->detail($return);
    }

    protected function detail(OrderReturn $return): OrderReturnResource
    {
        return new OrderReturnResource($return->refresh()->load(['items.orderItem', 'order.customer']));
    }
}
