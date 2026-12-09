<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerResource;
use App\Mail\ActivationMail;
use App\Models\Customer;
use App\Models\SyncedCustomer;
use App\Services\Auth\AccurateTier;
use App\Services\Auth\Contact;
use App\Services\Auth\OtpCodes;
use App\Services\Auth\WhatsAppGateway;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

use function Illuminate\Support\defer;

/**
 * Lets a store customer (known to Accurate) claim an account by proving they
 * hold the phone or email on record. Also how an account without an email
 * replaces a forgotten password.
 *
 * Answers never reveal whether a contact is on record.
 */
class CustomerActivationController extends Controller
{
    public function __construct(protected OtpCodes $codes) {}

    public function requestCode(Request $request, WhatsAppGateway $whatsApp)
    {
        $contact = $this->contact($request);
        $this->codes->throttle($contact->value);

        // Issued for any contact, so both cases take the same time.
        $code = $this->codes->issue($contact->value);
        $delivery = $this->delivery($contact);

        // After the response, not on the queue: long sync jobs would delay it.
        if ($delivery) {
            defer(function () use ($contact, $delivery, $code, $whatsApp) {
                try {
                    match ($delivery) {
                        'whatsapp' => $whatsApp->send($contact->value,
                            "Kode aktivasi Mr. Twin: {$code}\nBerlaku ".OtpCodes::TTL_MINUTES.' menit. Jangan berikan kode ini kepada siapa pun.'),
                        'email' => Mail::to($contact->value)->send(new ActivationMail($code)),
                        // The rule: email codes only for customers without a phone.
                        'use_whatsapp' => Mail::to($contact->value)->send(new ActivationMail(null)),
                    };
                } catch (\Throwable $e) {
                    Log::error('activation.send_failed', ['channel' => $delivery, 'error' => $e->getMessage()]);
                }
            });
        }

        return response()->json([
            'message' => $contact->isEmail
                ? 'Kalau email itu terdaftar, kami sudah mengirim petunjuknya ke email tersebut.'
                : 'Kalau nomor itu terdaftar, kode sudah dikirim lewat WhatsApp.',
        ]);
    }

    public function activate(Request $request, AccurateTier $tier)
    {
        $validated = $request->validate([
            'code' => ['required', 'digits:6'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);
        $contact = $this->contact($request);

        $redeemed = $this->codes->redeem($contact->value, $validated['code']);

        if (! $redeemed || ! in_array($this->delivery($contact), ['whatsapp', 'email'], true)) {
            throw ValidationException::withMessages(['code' => 'Kode salah atau sudah kedaluwarsa.']);
        }

        $customer = DB::transaction(function () use ($contact, $validated, $tier) {
            $customer = Customer::where($contact->verifiedColumn(), $contact->value)->lockForUpdate()->first();

            // Someone registered with this email without proving it: its owner takes it over.
            if (! $customer && $contact->isEmail) {
                $customer = Customer::whereRaw('lower(email) = ?', [$contact->value])->lockForUpdate()->first();
            }

            $customer ??= new Customer([
                'name' => $this->nameOnRecord($contact),
                'email' => $contact->isEmail ? $contact->value : null,
                'phone' => $contact->isEmail ? null : $contact->value,
            ]);

            $customer->fill([
                $contact->verifiedColumn() => $contact->value,
                'password' => $validated['password'],
            ])->save();

            // Signs out whoever held the account before.
            $customer->tokens()->delete();
            $tier->apply($customer);

            return $customer;
        });

        return response()->json([
            'customer' => new CustomerResource($customer),
            'token' => $customer->createToken('customer-auth')->plainTextToken,
        ]);
    }

    private function contact(Request $request): Contact
    {
        $request->validate(['identifier' => ['required', 'string', 'max:255']]);

        return Contact::parse($request->string('identifier'))
            ?? throw ValidationException::withMessages([
                'identifier' => 'Masukkan nomor HP (08...) atau alamat email yang benar.',
            ]);
    }

    /** @return 'whatsapp'|'email'|'use_whatsapp'|null how a code reaches this contact, if at all */
    private function delivery(Contact $contact): ?string
    {
        $activated = Customer::where($contact->verifiedColumn(), $contact->value)->exists();
        $records = SyncedCustomer::where($contact->syncedColumn(), $contact->value)->where('suspended', false);

        if (! $activated && ! (clone $records)->exists()) {
            return null;
        }

        if (! $contact->isEmail) {
            return 'whatsapp';
        }

        return ! $activated && $records->whereNotNull('phone')->exists() ? 'use_whatsapp' : 'email';
    }

    private function nameOnRecord(Contact $contact): string
    {
        // The record with a special tier is the one the store maintains.
        return SyncedCustomer::query()
            ->leftJoin('synced_price_categories as tier', 'tier.id', '=', 'synced_customers.price_category_id')
            ->where('synced_customers.'.$contact->syncedColumn(), $contact->value)
            ->where('suspended', false)
            ->orderByRaw('coalesce(tier.is_default, true)')
            ->orderByDesc('synced_customers.accurate_id')
            ->value('synced_customers.name') ?: 'Pelanggan';
    }
}
