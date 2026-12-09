<?php

namespace Tests\Feature\Customer;

use App\Mail\ActivationMail;
use App\Models\Customer;
use App\Models\SyncedCustomer;
use App\Models\SyncedPriceCategory;
use App\Models\User;
use App\Services\Auth\AccurateTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ActivationTest extends TestCase
{
    use RefreshDatabase;

    private SyncedPriceCategory $retail;

    private SyncedPriceCategory $reseller;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.fonnte.token' => 'test-token']);
        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true])]);
        Mail::fake();

        $this->retail = SyncedPriceCategory::create(['accurate_id' => 50, 'name' => 'USER', 'is_default' => true]);
        $this->reseller = SyncedPriceCategory::create(['accurate_id' => 2700, 'name' => 'RESELLER']);
    }

    private function onRecord(array $attributes, ?SyncedPriceCategory $tier = null): SyncedCustomer
    {
        static $id = 0;

        return SyncedCustomer::create($attributes + [
            'accurate_id' => ++$id,
            'name' => 'Toko Budi',
            'price_category_id' => ($tier ?? $this->retail)->id,
            'synced_at' => now(),
        ]);
    }

    /** Requests a code and returns the one WhatsApp was asked to deliver. */
    private function whatsAppCode(string $identifier): string
    {
        $this->postJson('/api/auth/activation/code', ['identifier' => $identifier])->assertOk();

        $message = Http::recorded()->last()[0]['message'];
        preg_match('/\d{6}/', $message, $match);

        return $match[0];
    }

    private function activate(string $identifier, string $code)
    {
        return $this->postJson('/api/auth/activation', [
            'identifier' => $identifier,
            'code' => $code,
            'password' => 'rahasia-123',
            'password_confirmation' => 'rahasia-123',
        ]);
    }

    public function test_a_store_customer_activates_by_whatsapp_gets_their_tier_and_can_log_in(): void
    {
        // The same number as a plain buyer and as a reseller: the special tier wins.
        $this->onRecord(['phone' => '081234567890', 'name' => 'Budi']);
        $this->onRecord(['phone' => '081234567890'], $this->reseller);

        $code = $this->whatsAppCode('+62 812-3456-7890');
        Http::assertSent(fn ($request) => $request['target'] === '081234567890'
            && $request->hasHeader('Authorization', 'test-token'));

        $this->activate('081234567890', $code)->assertOk()->assertJsonPath('customer.name', 'Toko Budi');

        $customer = Customer::firstOrFail();
        $this->assertSame(['081234567890', null, $this->reseller->id],
            [$customer->verified_phone, $customer->email, $customer->price_category_id]);

        $this->postJson('/api/auth/login', ['identifier' => '6281234567890', 'password' => 'rahasia-123'])->assertOk();
    }

    public function test_unknown_and_suspended_numbers_get_the_same_answer_but_no_message(): void
    {
        $this->onRecord(['phone' => '081298765432', 'suspended' => true]);
        $this->onRecord(['phone' => '081234567890']);

        $known = $this->postJson('/api/auth/activation/code', ['identifier' => '081234567890'])->json();
        $unknown = $this->postJson('/api/auth/activation/code', ['identifier' => '085712345678'])->json();
        $suspended = $this->postJson('/api/auth/activation/code', ['identifier' => '081298765432'])->json();

        $this->assertSame($known, $unknown);
        $this->assertSame($known, $suspended);
        Http::assertSentCount(1);
    }

    public function test_two_different_special_tiers_fall_back_to_the_general_price(): void
    {
        $company = SyncedPriceCategory::create(['accurate_id' => 52900, 'name' => 'PERUSAHAAN']);
        $this->onRecord(['phone' => '081234567890'], $this->reseller);
        $this->onRecord(['phone' => '081234567890'], $company);

        $this->activate('081234567890', $this->whatsAppCode('081234567890'))->assertOk();

        $this->assertNull(Customer::first()->price_category_id);
    }

    public function test_wrong_guesses_end_the_code(): void
    {
        $this->onRecord(['phone' => '081234567890']);
        $code = $this->whatsAppCode('081234567890');
        $wrong = $code === '000000' ? '111111' : '000000';

        foreach (range(1, 5) as $attempt) {
            $this->activate('081234567890', $wrong)->assertUnprocessable();
        }

        $this->activate('081234567890', $code)->assertUnprocessable();
        $this->assertSame(0, Customer::count());
    }

    public function test_a_code_expires_and_cannot_be_requested_twice_at_once(): void
    {
        $this->onRecord(['phone' => '081234567890']);
        $code = $this->whatsAppCode('081234567890');

        $this->postJson('/api/auth/activation/code', ['identifier' => '081234567890'])->assertStatus(429);

        $this->travel(6)->minutes();
        $this->activate('081234567890', $code)->assertUnprocessable();
    }

    public function test_email_codes_are_only_for_customers_without_a_phone(): void
    {
        $this->onRecord(['email' => 'hp@example.com', 'phone' => '081234567890']);
        $this->onRecord(['email' => 'hanya@example.com'], $this->reseller);

        $this->postJson('/api/auth/activation/code', ['identifier' => 'hp@example.com'])->assertOk();
        Mail::assertSent(ActivationMail::class, fn ($mail) => $mail->hasTo('hp@example.com') && $mail->code === null);

        $this->postJson('/api/auth/activation/code', ['identifier' => 'Hanya@Example.com'])->assertOk();
        $code = Mail::sent(ActivationMail::class)->last()->code;

        $this->activate('hanya@example.com', $code)->assertOk();
        $this->assertSame($this->reseller->id, Customer::first()->price_category_id);
        Http::assertNothingSent();
    }

    public function test_the_email_owner_takes_over_an_unproven_registration(): void
    {
        $squatter = Customer::factory()->create(['email' => 'pemilik@example.com']);
        $squatter->createToken('customer-auth');
        $this->onRecord(['email' => 'pemilik@example.com'], $this->reseller);

        $this->postJson('/api/auth/activation/code', ['identifier' => 'pemilik@example.com'])->assertOk();
        $this->activate('pemilik@example.com', Mail::sent(ActivationMail::class)->last()->code)->assertOk();

        $this->assertSame(1, Customer::count());
        // Only the token issued to the real owner remains.
        $this->assertSame(1, $squatter->tokens()->count());
        $this->postJson('/api/auth/login', ['email' => 'pemilik@example.com', 'password' => 'password'])->assertUnauthorized();
    }

    public function test_an_unproven_profile_phone_cannot_be_used_to_log_in(): void
    {
        Customer::factory()->create(['phone' => '081234567890']);

        $this->postJson('/api/auth/login', ['identifier' => '081234567890', 'password' => 'password'])->assertUnauthorized();
    }

    public function test_accurate_changes_reach_accounts_unless_an_admin_pinned_the_tier(): void
    {
        $record = $this->onRecord(['phone' => '081234567890'], $this->reseller);
        $customer = Customer::factory()->create(['verified_phone' => '081234567890']);

        app(AccurateTier::class)->applyToAll();
        $this->assertSame($this->reseller->id, $customer->fresh()->price_category_id);

        Sanctum::actingAs(User::factory()->create());
        $this->putJson("/api/admin/customers/{$customer->id}", ['price_category_id' => $this->retail->id])->assertOk();
        app(AccurateTier::class)->applyToAll();
        $this->assertSame($this->retail->id, $customer->fresh()->price_category_id);

        // Clearing the choice follows Accurate again.
        $this->putJson("/api/admin/customers/{$customer->id}", ['price_category_id' => null])->assertOk();
        $this->assertSame($this->reseller->id, $customer->fresh()->price_category_id);

        $record->update(['suspended' => true]);
        app(AccurateTier::class)->applyToAll();
        $this->assertNull($customer->fresh()->price_category_id);
    }
}
