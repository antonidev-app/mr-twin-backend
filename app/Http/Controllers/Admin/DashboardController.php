<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\LocalOrder;
use App\Models\LocalOrderItem;
use App\Models\OrderReturn;
use App\Models\ProductDisplay;
use App\Models\SyncedItem;

/** The numbers on the backoffice home page. Central admins only. */
class DashboardController extends Controller
{
    /** Days are counted as the shop sees them, not in UTC. */
    protected const TIMEZONE = 'Asia/Jakarta';

    protected const DAYS = 30;

    protected const LOW_STOCK = 5;

    public function __invoke()
    {
        $today = now(self::TIMEZONE)->startOfDay();
        $first = $today->copy()->subDays(self::DAYS - 1);
        $since = $first->copy()->utc();
        $previousSince = $first->copy()->subDays(self::DAYS)->utc();

        $sales = fn () => LocalOrder::query()->where('payment_status', 'paid')->where('status', '!=', 'cancelled');
        $current = $sales()->where('paid_at', '>=', $since);
        $previous = $sales()->where('paid_at', '>=', $previousSince)->where('paid_at', '<', $since);

        $byDay = (clone $current)
            ->selectRaw("to_char(paid_at at time zone 'UTC' at time zone '".self::TIMEZONE."', 'YYYY-MM-DD') as day")
            ->selectRaw('sum(total_amount) as total, count(*) as orders')
            ->groupBy('day')
            ->get()
            ->keyBy('day');

        $published = fn () => ProductDisplay::query()
            ->where('is_published', true)
            ->whereHas('item', fn ($item) => $item->where('suspended', false));

        return response()->json(['data' => [
            'sales' => [
                'total' => (float) (clone $current)->sum('total_amount'),
                'previous_total' => (float) (clone $previous)->sum('total_amount'),
                'orders' => (clone $current)->count(),
                'previous_orders' => (clone $previous)->count(),
                'daily' => collect(range(0, self::DAYS - 1))->map(function ($offset) use ($first, $byDay) {
                    $day = $first->copy()->addDays($offset)->toDateString();

                    return [
                        'date' => $day,
                        'total' => (float) ($byDay[$day]->total ?? 0),
                        'orders' => (int) ($byDay[$day]->orders ?? 0),
                    ];
                }),
            ],
            'customers' => [
                'total' => Customer::count(),
                'new' => Customer::where('created_at', '>=', $since)->count(),
            ],
            'catalog' => [
                'published' => $published()->count(),
                'active_items' => SyncedItem::where('suspended', false)->count(),
                'without_image' => $published()
                    ->where(fn ($q) => $q->whereNull('images')->orWhereRaw("images::text = '[]'"))
                    ->count(),
            ],
            'todo' => [
                'to_process' => LocalOrder::where('status', 'processing')->count(),
                'returns_requested' => OrderReturn::where('status', 'requested')->count(),
                'refunds_due' => OrderReturn::where('status', 'received')->whereNull('refunded_at')->count(),
                'unrecorded' => $sales()->whereNull('accurate_recorded_at')->count(),
            ],
            'order_statuses' => LocalOrder::query()
                ->selectRaw('status, count(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status'),
            'recent_orders' => LocalOrder::query()->with('customer')->latest()->latest('id')->limit(5)->get()
                ->map(fn (LocalOrder $order) => [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'customer_name' => $order->customer->name,
                    'total_amount' => (float) $order->total_amount,
                    'status' => $order->status,
                    'fulfillment_method' => $order->fulfillment_method,
                    'created_at' => $order->created_at?->toIso8601String(),
                ]),
            'top_products' => LocalOrderItem::query()
                ->whereIn('local_order_id', (clone $current)->select('id'))
                ->selectRaw('item_name, sum(quantity) as quantity, sum(subtotal) as total')
                ->groupBy('item_name')
                ->orderByDesc('quantity')
                ->orderByDesc('total')
                ->limit(5)
                ->get()
                ->map(fn ($row) => [
                    'item_name' => $row->item_name,
                    'quantity' => (float) $row->quantity,
                    'total' => (float) $row->total,
                ]),
            'low_stock' => $published()
                ->join('synced_items', 'synced_items.id', '=', 'product_display.item_id')
                ->where('synced_items.stock', '<=', self::LOW_STOCK)
                ->orderBy('synced_items.stock')
                ->orderBy('synced_items.name')
                ->limit(5)
                ->get(['product_display.item_id', 'product_display.display_name', 'synced_items.name', 'synced_items.stock'])
                ->map(fn ($row) => [
                    'id' => $row->item_id,
                    'name' => $row->display_name ?: $row->name,
                    'stock' => (float) $row->stock,
                ]),
        ]]);
    }
}
