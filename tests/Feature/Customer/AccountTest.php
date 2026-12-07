<?php

namespace Tests\Feature\Customer;

use App\Models\Customer;
use App\Models\LocalOrder;
use App\Models\User;
use App\Notifications\CustomerResetPassword;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

/** Profile, address book, passwords and company data. */
class AccountTest extends OrderTestCase
{
    private function address(array $extra = []): array
    {
        return [
            'label' => 'Kantor',
            'recipient_name' => 'Budi',
            'phone' => '0811',
            'address' => 'Jl. Kantor 1',
            ...$extra,
        ];
    }

    public function test_profile_updates_company_data_but_not_email_or_price_tier(): void
    {
        $customer = Customer::factory()->create(['email' => 'a@example.test']);

        $this->actingAs($customer, 'sanctum')->putJson('/api/me', [
            'name' => 'Budi',
            'company_name' => 'PT Maju',
            'tax_id' => '01.234.567.8-901.000',
            'email' => 'other@example.test',
            'price_category_id' => 1,
        ])->assertOk()->assertJsonPath('data.company_name', 'PT Maju');

        $customer->refresh();
        $this->assertSame('a@example.test', $customer->email);
        $this->assertNull($customer->price_category_id);
    }

    public function test_orders_keep_the_company_data_they_were_placed_with(): void
    {
        $customer = Customer::factory()->create(['company_name' => 'PT Maju', 'tax_id' => '123']);

        $this->actingAs($customer, 'sanctum')->postJson('/api/orders', [
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
            'shipping_name' => 'Budi',
            'shipping_phone' => '0811',
            'shipping_address' => 'Jl. Kantor 1',
        ])->assertCreated();
        $customer->update(['company_name' => 'PT Lain']);

        $this->assertSame('PT Maju', LocalOrder::firstOrFail()->company_name);
    }

    public function test_there_is_always_exactly_one_default_address(): void
    {
        $this->actingAs(Customer::factory()->create(), 'sanctum');

        $first = $this->postJson('/api/me/addresses', $this->address())
            ->assertCreated()->assertJsonPath('data.is_default', true)->json('data.id');
        $second = $this->postJson('/api/me/addresses', $this->address(['label' => 'Rumah', 'is_default' => true]))
            ->assertCreated()->json('data.id');

        $this->getJson('/api/me/addresses')
            ->assertJsonPath('data.0.id', $second)
            ->assertJsonPath('data.1.is_default', false);

        $this->deleteJson("/api/me/addresses/{$second}")->assertNoContent();
        $this->getJson('/api/me/addresses')
            ->assertJsonPath('data.0.id', $first)
            ->assertJsonPath('data.0.is_default', true);
    }

    public function test_addresses_are_private_to_their_owner(): void
    {
        $id = $this->actingAs(Customer::factory()->create(), 'sanctum')
            ->postJson('/api/me/addresses', $this->address())->json('data.id');

        $this->actingAs(Customer::factory()->create(), 'sanctum');
        $this->getJson('/api/me/addresses')->assertJsonCount(0, 'data');
        $this->putJson("/api/me/addresses/{$id}", $this->address())->assertNotFound();
        $this->deleteJson("/api/me/addresses/{$id}")->assertNotFound();

        $this->actingAs(User::factory()->create(), 'sanctum')->getJson('/api/me')->assertForbidden();
    }

    public function test_changing_the_password_needs_the_current_one_and_signs_out_other_devices(): void
    {
        $customer = Customer::factory()->create(['password' => 'password-lama']);
        $current = $customer->createToken('a')->plainTextToken;
        $customer->createToken('b');
        $payload = ['password' => 'password-baru', 'password_confirmation' => 'password-baru'];

        $this->withToken($current)->putJson('/api/me/password', [...$payload, 'current_password' => 'salah'])
            ->assertStatus(422);
        $this->withToken($current)->putJson('/api/me/password', [...$payload, 'current_password' => 'password-lama'])
            ->assertOk();

        $this->assertSame(1, $customer->tokens()->count());
        $this->assertTrue(Hash::check('password-baru', $customer->fresh()->password));
    }

    public function test_forgot_password_emails_a_link_that_works_once(): void
    {
        Notification::fake();
        $customer = Customer::factory()->create();
        $customer->createToken('a');

        $known = $this->postJson('/api/auth/forgot-password', ['email' => $customer->email])->assertOk();
        $unknown = $this->postJson('/api/auth/forgot-password', ['email' => 'nobody@example.test'])->assertOk();
        $this->assertSame($known->json(), $unknown->json());

        $token = null;
        Notification::assertSentTo($customer, CustomerResetPassword::class, function ($notification) use (&$token, $customer) {
            $token = $notification->token;
            $this->assertStringContainsString('/reset-password?token=', $notification->toMail($customer)->actionUrl);

            return true;
        });
        Notification::assertCount(1);

        $payload = [
            'token' => $token,
            'email' => $customer->email,
            'password' => 'password-baru',
            'password_confirmation' => 'password-baru',
        ];
        $this->postJson('/api/auth/reset-password', $payload)->assertOk();
        $this->postJson('/api/auth/reset-password', $payload)->assertStatus(422);

        $this->assertSame(0, $customer->tokens()->count());
        $this->assertTrue(Hash::check('password-baru', $customer->fresh()->password));
    }
}
