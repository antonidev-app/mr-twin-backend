<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\AdminOrderResource;
use App\Models\LocalOrder;
use App\Services\Orders\OrderWorkflow;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OrderController extends Controller
{
    protected const STATUSES = ['pending', 'processing', 'shipped', 'completed', 'cancelled'];

    public function index(Request $request)
    {
        $request->validate([
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'branch_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
            'accurate' => ['nullable', Rule::in(['pending'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $orders = LocalOrder::query()
            ->with('customer')
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
            ->when($request->filled('branch_id'), fn ($query) => $query->where('branch_id', $request->integer('branch_id')))
            ->when(! $request->user()->isCentral(), fn ($query) => $query->where('branch_id', $request->user()->branch_id))
            ->when($request->filled('q'), function ($query) use ($request) {
                $like = '%'.$request->string('q').'%';
                // Grouped so the OR cannot widen the branch limit above.
                $query->where(fn ($query) => $query->where('order_number', 'ilike', $like)
                    ->orWhereHas('customer', fn ($customer) => $customer
                        ->where('name', 'ilike', $like)->orWhere('email', 'ilike', $like)));
            })
            // Paid sales nobody has entered into Accurate yet.
            ->when($request->filled('accurate'), fn ($query) => $query->where('payment_status', 'paid')
                ->where('status', '!=', 'cancelled')->whereNull('accurate_recorded_at'))
            ->latest()
            ->paginate($request->integer('per_page', 20));

        return AdminOrderResource::collection($orders);
    }

    public function show(LocalOrder $order)
    {
        return $this->detail($order);
    }

    public function update(Request $request, LocalOrder $order, OrderWorkflow $workflow)
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(self::STATUSES)],
            'note' => ['nullable', 'required_if:status,cancelled', 'string', 'max:500'],
            'courier' => [
                'nullable',
                Rule::requiredIf(fn () => $request->input('status') === 'shipped' && ! $order->isPickup()),
                'string',
                'max:100',
            ],
            'tracking_number' => ['nullable', 'string', 'max:100'],
            'pickup_code' => ['nullable', 'string', 'max:6'],
        ]);

        $order = $workflow->locked($order, function (LocalOrder $fresh) use ($request, $validated, $workflow) {
            $shipping = $validated['status'] === 'shipped' && ! $fresh->isPickup()
                ? ['courier' => $validated['courier'], 'tracking_number' => $validated['tracking_number'] ?? null]
                : [];

            if ($fresh->status === $validated['status']) {
                // Re-sending `shipped` corrects a mistyped courier or tracking number.
                if ($shipping && $fresh->fill($shipping)->isDirty()) {
                    $fresh->save();
                    $workflow->record($fresh, $fresh->status, 'admin', $request->user()->name, 'Data pengiriman diperbarui.');
                }

                return;
            }

            // The code proves the person at the counter is the buyer.
            if ($fresh->isPickup() && $fresh->status === 'shipped' && $validated['status'] === 'completed') {
                abort_unless(
                    hash_equals((string) $fresh->pickup_code, (string) ($validated['pickup_code'] ?? '')),
                    422,
                    'Kode pengambilan salah.'
                );
            }

            $workflow->transition(
                $fresh,
                $validated['status'],
                'admin',
                $request->user()->name,
                $validated['note'] ?? null,
                $validated['status'] === 'shipped' ? [...$shipping, 'shipped_at' => now()] : [],
            );
        });

        return $this->detail($order);
    }

    /** Mark (or unmark) the order as entered into Accurate by the company's team. */
    public function accurateRecorded(Request $request, LocalOrder $order, OrderWorkflow $workflow)
    {
        $recorded = (bool) $request->validate(['recorded' => ['required', 'boolean']])['recorded'];

        $order = $workflow->locked($order, function (LocalOrder $fresh) use ($request, $recorded, $workflow) {
            abort_unless(
                $fresh->payment_status === 'paid' && $fresh->status !== 'cancelled',
                422,
                'Hanya pesanan lunas yang tidak dibatalkan yang bisa ditandai.'
            );

            if (($fresh->accurate_recorded_at !== null) === $recorded) {
                return;
            }

            $fresh->update(['accurate_recorded_at' => $recorded ? now() : null]);
            $workflow->record(
                $fresh,
                $fresh->status,
                'admin',
                $request->user()->name,
                $recorded ? 'Ditandai sudah diinput di Accurate.' : 'Tanda input Accurate dibatalkan.',
            );
        });

        return $this->detail($order);
    }

    protected function detail(LocalOrder $order): AdminOrderResource
    {
        return new AdminOrderResource($order->load(['items', 'customer', 'statusHistories', 'branch']));
    }
}
