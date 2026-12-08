<?php

namespace App\Http\Controllers\Customer;

use App\Exceptions\Payment\MidtransException;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\Branch;
use App\Models\LocalOrder;
use App\Models\ProductDisplay;
use App\Models\ShippingZone;
use App\Models\SyncedItem;
use App\Models\SyncedPriceCategory;
use App\Services\Accurate\AccurateClient;
use App\Services\Accurate\AccurateItemMapper;
use App\Services\Orders\OrderWorkflow;
use App\Services\Payment\MidtransClient;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class OrderController extends Controller
{
    public function __construct(
        protected AccurateClient $accurateClient,
        protected MidtransClient $midtransClient,
        protected OrderWorkflow $workflow,
    ) {}

    public function index(Request $request)
    {
        return OrderResource::collection(
            $request->user()->orders()->latest()->paginate(15)
        );
    }

    public function show(Request $request, LocalOrder $order)
    {
        // Deliberately 404, not 403 — don't leak an order's existence to a
        // non-owner via a different status code.
        abort_unless($order->customer_id === $request->user()->id, 404);

        return $this->detail($order);
    }

    public function store(Request $request)
    {
        $customer = $request->user();

        $pickup = $request->input('fulfillment_method') === 'pickup';

        $validated = $request->validate([
            'fulfillment_method' => ['sometimes', Rule::in(['delivery', 'pickup'])],
            // Required once any branch sells online, and always for pickup.
            'branch_id' => [
                Rule::requiredIf(fn () => $pickup || Branch::sellingOnline()->exists()),
                'nullable',
                'integer',
                Rule::exists('branches', 'id')->where('is_active', true)->whereNotNull('stock_synced_at'),
            ],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:product_display,id'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'shipping_name' => ['required', 'string', 'max:255'],
            'shipping_phone' => ['required', 'string', 'max:50'],
            'shipping_address' => [Rule::requiredIf(! $pickup), 'nullable', 'string'],
            // Shipping is free until an admin sets up at least one zone.
            'shipping_zone_id' => [
                Rule::requiredIf(fn () => ! $pickup && ShippingZone::where('is_active', true)->exists()),
                'nullable',
                'integer',
                Rule::exists('shipping_zones', 'id')->where('is_active', true),
            ],
        ]);

        $zone = $pickup ? null : ShippingZone::find($validated['shipping_zone_id'] ?? null);
        $branch = Branch::find($validated['branch_id'] ?? null);

        // Gabung quantity per product_id kalau client kirim produk yang sama 2x.
        $requested = collect($validated['items'])
            ->groupBy('product_id')
            ->map(fn ($rows) => $rows->sum('quantity'));

        $products = ProductDisplay::with('item')
            ->whereIn('id', $requested->keys())
            ->where('is_published', true)
            ->get()
            ->keyBy('id');

        if ($products->count() !== $requested->count()) {
            return response()->json(['message' => 'One or more products are unavailable.'], 422);
        }

        // Cek stok live SEBELUM transaksi DB — panggilan HTTP eksternal lambat,
        // jangan menahan koneksi/transaksi DB sambil menunggunya.
        $lineItems = [];
        foreach ($requested as $productId => $quantity) {
            $productDisplay = $products[$productId];
            $item = $productDisplay->item;

            try {
                $detail = $this->accurateClient->request('GET', 'item/detail.do', ['id' => $item->accurate_id]);
            } catch (\Throwable $e) {
                // Deliberately broad, not just AccurateException — a network
                // timeout throws Illuminate\Http\Client\ConnectionException,
                // which isn't a subclass and must not turn into a raw 500.
                Log::error('checkout.stock_check_failed', ['item_id' => $item->id, 'error' => $e->getMessage()]);

                return response()->json([
                    'message' => "Unable to verify live stock for {$item->name}. Please try again shortly.",
                ], 503);
            }

            $availableToSell = $detail['d']['availableToSell'] ?? 0;

            // Harga SELALU dihitung server-side — tidak pernah percaya harga dari
            // client. Urutan preferensi: price_override hasil kurasi (harus sama
            // dengan yang tampil di katalog), lalu retail price live dari
            // detail.do yang baru saja dipanggil di atas (Accurate `unitPrice`
            // di synced_items sering 0/salah — lihat AccurateItemMapper::resolveRetailPrice()),
            // baru fallback ke unit_price mentah supaya checkout tidak pernah gagal
            // total karena harga tidak ditemukan.
            // A customer assigned to a price category is charged that category's
            // price — the same one the catalog shows them (ProductDisplay::priceFor).
            $price = $this->customerTierPrice($customer, $detail['d'] ?? [])
                ?? $productDisplay->price_override
                ?? AccurateItemMapper::resolveRetailPrice($detail['d'] ?? [])
                ?? (float) $item->unit_price;

            $lineItems[] = [
                'item' => $item,
                'quantity' => $quantity,
                'unit_price' => $price,
                'available' => $availableToSell,
                // Same live answer: what is physically in the chosen branch.
                'in_branch' => $branch ? (float) (collect($detail['d']['detailWarehouseData'] ?? [])
                    ->firstWhere('id', $branch->accurate_warehouse_id)['balance'] ?? 0) : null,
            ];
        }

        $order = DB::transaction(function () use ($customer, $lineItems, $validated, $zone, $branch, $pickup) {
            // Lock the item rows (in id order, to avoid deadlocks) so two
            // checkouts can't both count the same last unit as free.
            $itemIds = collect($lineItems)->map(fn ($li) => $li['item']->id)->sort()->values();
            SyncedItem::whereIn('id', $itemIds)->orderBy('id')->lockForUpdate()->get(['id']);
            $locked = SyncedItem::whereIn('id', $itemIds)
                ->withReservedQuantity()
                ->when($branch, fn ($q) => $q->withBranchStock($branch->id))
                ->get()
                ->keyBy('id');

            foreach ($lineItems as $li) {
                $free = $locked[$li['item']->id]->sellable((float) $li['available'], $li['in_branch']);

                if ($li['quantity'] > $free) {
                    // Thrown, not returned, so the transaction rolls back.
                    throw new HttpResponseException(response()->json([
                        'message' => $branch
                            ? "Stok {$li['item']->name} di {$branch->name} tidak cukup."
                            : "Insufficient stock for {$li['item']->name}.",
                        'sku' => $li['item']->sku,
                        'available' => $free,
                    ], 422));
                }
            }

            $order = LocalOrder::create([
                'customer_id' => $customer->id,
                'order_number' => 'ORD-'.strtoupper(Str::ulid()),
                'status' => 'pending',
                'payment_status' => 'unpaid',
                'expires_at' => now()->addMinutes(config('services.orders.payment_expiry_minutes')),
                'total_amount' => collect($lineItems)->sum(fn ($li) => $li['unit_price'] * $li['quantity']) + ($zone?->rate ?? 0),
                'fulfillment_method' => $pickup ? 'pickup' : 'delivery',
                'pickup_code' => $pickup ? sprintf('%06d', random_int(0, 999999)) : null,
                'branch_id' => $branch?->id,
                'branch_name' => $branch?->name,
                'company_name' => $customer->company_name,
                'tax_id' => $customer->tax_id,
                'shipping_zone_name' => $zone?->name,
                'shipping_cost' => $zone?->rate ?? 0,
                'shipping_name' => $validated['shipping_name'],
                'shipping_phone' => $validated['shipping_phone'],
                'shipping_address' => $pickup ? null : $validated['shipping_address'],
            ]);

            foreach ($lineItems as $li) {
                $order->items()->create([
                    'item_id' => $li['item']->id,
                    'item_name' => $li['item']->name,
                    'sku' => $li['item']->sku,
                    'unit_price' => $li['unit_price'],
                    'quantity' => $li['quantity'],
                    'subtotal' => $li['unit_price'] * $li['quantity'],
                ]);
            }

            $this->workflow->record($order, null, 'customer', $customer->name);

            return $order;
        });

        // Midtrans is a slow external call — deliberately outside the DB
        // transaction (same rationale as the stock check above). The order
        // already exists either way; a failure here just means the customer
        // retries payment via POST /orders/{order}/pay instead of paying
        // immediately.
        $this->issuePaymentToken($order);

        return new OrderResource($order->load(['items', 'branch']));
    }

    public function pay(Request $request, LocalOrder $order)
    {
        abort_unless($order->customer_id === $request->user()->id, 404);

        if ($order->payment_status === 'paid') {
            return response()->json(['message' => 'Order sudah dibayar.'], 422);
        }

        // App-level deadline, checked independently of the Midtrans webhook
        // (which only flips payment_status to 'expired' once ITS OWN
        // transaction expiry fires — see custom `expiry` set below). This
        // guard closes the gap where the webhook hasn't landed yet but the
        // order's own deadline has already passed.
        if ($order->isExpired()) {
            $this->workflow->expire($order);

            return response()->json(['message' => 'Batas waktu pembayaran pesanan ini sudah lewat.'], 422);
        }

        if ($order->status !== 'pending') {
            return response()->json(['message' => 'Pesanan ini sudah tidak bisa dibayar.'], 422);
        }

        $this->issuePaymentToken($order);

        return new OrderResource($order->load(['items', 'branch']));
    }

    public function cancel(Request $request, LocalOrder $order)
    {
        abort_unless($order->customer_id === $request->user()->id, 404);

        $order = $this->workflow->locked($order, function (LocalOrder $fresh) use ($request) {
            abort_unless(
                $fresh->status === 'pending' && $fresh->payment_status !== 'paid',
                422,
                'Hanya pesanan yang belum dibayar yang bisa dibatalkan.'
            );

            $this->workflow->transition($fresh, 'cancelled', 'customer', $request->user()->name);
        });

        return new OrderResource($order->load(['items', 'branch']));
    }

    /** The customer confirms the parcel arrived. */
    public function complete(Request $request, LocalOrder $order)
    {
        abort_unless($order->customer_id === $request->user()->id, 404);

        $order = $this->workflow->locked($order, function (LocalOrder $fresh) use ($request) {
            abort_if($fresh->isPickup(), 422, 'Pesanan ambil di toko diselesaikan kasir saat barang diambil.');
            abort_unless($fresh->status === 'shipped', 422, 'Hanya pesanan yang sedang dikirim yang bisa diselesaikan.');

            $this->workflow->transition($fresh, 'completed', 'customer', $request->user()->name, 'Pesanan diterima pembeli.');
        });

        return $this->detail($order);
    }

    protected function detail(LocalOrder $order): OrderResource
    {
        $order->load(['items', 'returns.items.orderItem', 'branch']);

        $returnable = $order->returnableQuantities();
        $order->items->each(fn ($item) => $item->setAttribute('returnable_quantity', $returnable[$item->id]));

        return new OrderResource($order);
    }

    protected function issuePaymentToken(LocalOrder $order): void
    {
        try {
            $payment = $this->midtransClient->createSnapTransaction($order->load('customer'));
            $order->update([
                'snap_token' => $payment['token'],
                'midtrans_order_id' => $payment['midtrans_order_id'],
            ]);
        } catch (MidtransException $e) {
            Log::error('checkout.payment_token_failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Price of this item in the customer's own price category, read from the
     * live item/detail.do payload; null when the customer has no category or
     * Accurate has no positive price for it (caller falls back to the default).
     */
    protected function customerTierPrice($customer, array $detail): ?float
    {
        if (! $customer->price_category_id) {
            return null;
        }

        $accurateCategoryId = SyncedPriceCategory::query()
            ->whereKey($customer->price_category_id)
            ->value('accurate_id');

        foreach (AccurateItemMapper::toTierPriceRows($detail) as $row) {
            if ((int) $row['accurate_id'] === (int) $accurateCategoryId) {
                return $row['price'];
            }
        }

        return null;
    }
}
