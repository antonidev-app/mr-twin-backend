<x-mail::message>
# Update Pesanan {{ $order->order_number }}

Halo {{ $order->customer->name }},

Status pesanan kamu sekarang: **{{ $statusLabel }}**.

<x-mail::table>
| Item | Qty | Subtotal |
| :--- | :-: | -------: |
@foreach ($order->items as $item)
| {{ $item->item_name }} | {{ (int) $item->quantity }} | Rp {{ number_format($item->subtotal, 0, ',', '.') }} |
@endforeach
</x-mail::table>

@if ($order->shipping_cost > 0)
Ongkos kirim ({{ $order->shipping_zone_name }}): Rp {{ number_format($order->shipping_cost, 0, ',', '.') }}
@endif

@if ($order->status === 'shipped' && $order->isPickup())
Silakan ambil di **{{ $order->branch_name }}**@if ($order->branch?->address), {{ $order->branch->address }}@endif.

Tunjukkan kode pengambilan **{{ $order->pickup_code }}** kepada kasir.
@endif

@if ($order->status === 'shipped' && $order->courier)
Dikirim via **{{ $order->courier }}**@if ($order->tracking_number), nomor resi **{{ $order->tracking_number }}**@endif.
@endif

**Total: Rp {{ number_format($order->total_amount, 0, ',', '.') }}**

<x-mail::button :url="$orderUrl">
Lihat Detail Pesanan
</x-mail::button>

Terima kasih sudah belanja di {{ config('app.name') }}.
</x-mail::message>
