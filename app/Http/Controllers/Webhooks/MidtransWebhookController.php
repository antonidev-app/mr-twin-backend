<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\LocalOrder;
use App\Models\WebhookEvent;
use App\Services\Orders\OrderWorkflow;
use App\Services\Payment\MidtransClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MidtransWebhookController extends Controller
{
    public function __invoke(Request $request, MidtransClient $client, OrderWorkflow $workflow)
    {
        $payload = $request->validate([
            'order_id' => ['required', 'string'],
            'status_code' => ['required', 'string'],
            'gross_amount' => ['required', 'string'],
            'signature_key' => ['required', 'string'],
            'transaction_status' => ['required', 'string'],
            'fraud_status' => ['nullable', 'string'],
            'payment_type' => ['nullable', 'string'],
        ]);

        if (! $client->verifySignature($payload)) {
            Log::warning('midtrans.webhook.invalid_signature', ['order_id' => $payload['order_id']]);

            return response()->json(['message' => 'Invalid signature.'], 403);
        }

        $eventId = "{$payload['order_id']}-{$payload['transaction_status']}";

        if (WebhookEvent::where('event_id', $eventId)->exists()) {
            return response()->json(['message' => 'Already processed.']);
        }

        $order = $this->findOrder($payload['order_id']);

        if (! $order) {
            Log::error('midtrans.webhook.order_not_found', ['order_id' => $payload['order_id']]);

            return response()->json(['message' => 'Order not found.'], 404);
        }

        DB::transaction(function () use ($payload, $eventId, $order, $workflow) {
            WebhookEvent::create([
                'provider' => 'midtrans',
                'event_id' => $eventId,
                'payload' => $payload,
            ]);

            $workflow->locked($order, fn (LocalOrder $fresh) => $this->applyTransactionStatus($fresh, $payload, $workflow));
        });

        return response()->json(['message' => 'OK']);
    }

    /**
     * Each payment attempt gets its own `{order_number}-{random}` id and only
     * the newest is stored, so an older attempt is traced by its prefix.
     */
    protected function findOrder(string $midtransOrderId): ?LocalOrder
    {
        return LocalOrder::where('midtrans_order_id', $midtransOrderId)->first()
            ?? LocalOrder::where('order_number', Str::beforeLast($midtransOrderId, '-'))->first();
    }

    protected function applyTransactionStatus(LocalOrder $order, array $payload, OrderWorkflow $workflow): void
    {
        $status = $payload['transaction_status'];
        $isLatestAttempt = $order->midtrans_order_id === $payload['order_id'];

        $isPaid = $status === 'settlement'
            || ($status === 'capture' && ($payload['fraud_status'] ?? null) === 'accept');

        if ($isPaid) {
            // `settlement` follows `capture` for cards; by then the order may
            // already be shipped, so a second notification changes nothing.
            // After a payment, midtrans_order_id holds the attempt that paid.
            if ($order->payment_status === 'paid') {
                if (! $isLatestAttempt) {
                    $workflow->record($order, $order->status, 'system', note: "Pembayaran ganda ({$payload['order_id']}). Kembalikan dana salah satunya.");
                    Log::warning('midtrans.webhook.paid_twice', ['order_id' => $order->id]);
                }

                return;
            }

            $payment = [
                'midtrans_order_id' => $payload['order_id'],
                'payment_status' => 'paid',
                'payment_method' => $payload['payment_type'] ?? null,
                'paid_at' => now(),
            ];

            if ($order->status === 'pending') {
                $workflow->transition($order, 'processing', 'system', note: 'Pembayaran diterima.', attributes: $payment);

                return;
            }

            // Money arrived for a closed order: keep it closed and leave the
            // decision (refund or reactivate) to an admin.
            $order->update($payment);
            $workflow->record($order, $order->status, 'system', note: 'Pembayaran masuk setelah pesanan ditutup. Perlu ditindaklanjuti.');
            Log::warning('midtrans.webhook.paid_after_close', ['order_id' => $order->id]);

            return;
        }

        // An abandoned attempt failing or expiring says nothing about the order.
        if (! $isLatestAttempt) {
            return;
        }

        if (in_array($status, ['deny', 'cancel'], true)) {
            $order->update(['payment_status' => 'failed']);

            return;
        }

        if ($status === 'expire' && $order->payment_status !== 'paid') {
            if ($order->status === 'pending') {
                $workflow->expire($order);

                return;
            }

            $order->update(['payment_status' => 'expired']);
        }

        // pending / anything else: no order mutation, WebhookEvent row above
        // is already the audit trail.
    }
}
