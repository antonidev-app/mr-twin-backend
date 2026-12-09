<?php

namespace App\Services\Auth;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Sends WhatsApp messages through Fonnte (an unofficial gateway). Swap this
 * class to move to another provider.
 */
class WhatsAppGateway
{
    public function send(string $phone, string $message): void
    {
        $token = config('services.fonnte.token');

        if (! $token) {
            // On a developer's machine the log stands in for the phone.
            app()->isLocal()
                ? Log::info('whatsapp.not_configured', ['to' => $phone, 'message' => $message])
                : Log::error('whatsapp.not_configured');

            return;
        }

        // A runaway sender is how a WhatsApp number gets banned.
        if (RateLimiter::hit('whatsapp-daily', 86400) > config('services.fonnte.daily_limit')) {
            Log::error('whatsapp.daily_limit_reached');

            return;
        }

        try {
            $response = Http::connectTimeout(5)->timeout(15)
                ->withHeaders(['Authorization' => $token])
                ->asForm()
                ->post('https://api.fonnte.com/send', [
                    'target' => $phone,
                    'message' => $message,
                    'countryCode' => '62',
                ]);
        } catch (\Throwable $e) {
            Log::error('whatsapp.send_failed', ['error' => $e->getMessage()]);

            return;
        }

        // Fonnte answers 200 even when it refuses. Its docs show both spellings.
        if (! ($response->json('status') ?? $response->json('Status'))) {
            Log::error('whatsapp.send_failed', ['reason' => $response->json('reason') ?? $response->status()]);
        }
    }
}
