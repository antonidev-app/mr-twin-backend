<?php

namespace Tests\Feature\Admin;

use App\Jobs\SyncAccurateCustomersJob;
use App\Models\Customer;
use App\Models\SyncedCustomer;
use App\Models\SyncLog;
use App\Models\User;
use App\Services\Accurate\AccurateClient;
use App\Services\Auth\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class AccurateCustomerTest extends TestCase
{
    use RefreshDatabase;

    private function row(int $id, array $attributes = [], int $tier = 50): array
    {
        return $attributes + [
            'id' => $id,
            'name' => "Customer {$id}",
            'priceCategory' => ['id' => $tier, 'name' => $tier === 50 ? 'USER' : 'RESELLER', 'defaultCategory' => $tier === 50],
        ];
    }

    private function client(array $rows, int $pageCount = 1): AccurateClient
    {
        $client = Mockery::mock(AccurateClient::class);
        $client->shouldReceive('request')->andReturn(['sp' => ['pageCount' => $pageCount], 'd' => $rows]);
        $client->shouldReceive('getMany')->andReturnUsing(fn ($endpoint, $queries) => array_map(fn () => [], $queries));

        return $client;
    }

    public function test_phone_numbers_are_normalised(): void
    {
        $this->assertSame('081234567890', PhoneNumber::normalize('+62 812-3456-7890'));
        $this->assertSame('081234567890', PhoneNumber::normalize('81234567890'));
        $this->assertSame('081234567890', PhoneNumber::normalize('62081234567890'));
        $this->assertSame('081234567890', PhoneNumber::normalize('0511 4772 / 081234567890'));
        $this->assertNull(PhoneNumber::normalize('0511-4772000'));
        $this->assertNull(PhoneNumber::normalize('080000000000'));
        $this->assertNull(PhoneNumber::normalize(null));
    }

    public function test_sync_copies_customers_and_flags_tier_conflicts(): void
    {
        SyncedCustomer::create(['accurate_id' => 99, 'synced_at' => now()->subDays(3)]);
        // Lost its contact in Accurate since the last run.
        SyncedCustomer::create(['accurate_id' => 3, 'phone' => '081299998888', 'synced_at' => now()]);

        (new SyncAccurateCustomersJob)->handle($this->client([
            $this->row(1, ['mobilePhone' => '+6281234567890', 'email' => ' Toko@Example.com ']),
            $this->row(2, ['workPhone' => '081234567890'], 2700),
            $this->row(3, ['email' => 'bukan-email']),
            // Suspended records are not kept.
            $this->row(4, ['email' => 'toko@example.com', 'suspended' => true], 2700),
        ]));

        $first = SyncedCustomer::firstWhere('accurate_id', 1);
        $this->assertSame(['081234567890', 'toko@example.com', 'USER'], [$first->phone, $first->email, $first->priceCategory->name]);
        // No usable phone or email: not kept.
        $this->assertNull(SyncedCustomer::firstWhere('accurate_id', 3));
        $this->assertSame([1, 2], SyncedCustomer::where('tier_conflict', true)->orderBy('accurate_id')->pluck('accurate_id')->all());
        // Long gone from Accurate.
        $this->assertNull(SyncedCustomer::firstWhere('accurate_id', 99));
        // Copying never creates login accounts.
        $this->assertSame(0, Customer::count());
        $this->assertNull(SyncedCustomer::firstWhere('accurate_id', 4));
        $this->assertSame(['success', 2], [SyncLog::first()->status, SyncLog::first()->synced_count]);
    }

    public function test_a_long_list_continues_in_a_new_job(): void
    {
        Queue::fake();

        (new SyncAccurateCustomersJob)->handle($this->client([$this->row(1, ['mobilePhone' => '081234567890'])], 130));

        $log = SyncLog::first();
        $this->assertSame('running', $log->status);
        Queue::assertPushed(SyncAccurateCustomersJob::class, fn ($job) => $job->page === 61 && $job->logId === $log->id);

        // A second run does not start while this one is alive.
        (new SyncAccurateCustomersJob)->handle(Mockery::mock(AccurateClient::class));
        $this->assertSame(1, SyncLog::count());
    }

    public function test_admin_searches_by_phone_in_any_format_and_filters_conflicts(): void
    {
        Sanctum::actingAs(User::factory()->create());
        SyncedCustomer::create(['accurate_id' => 1, 'name' => 'Budi', 'phone' => '081234567890', 'synced_at' => now()]);
        SyncedCustomer::create(['accurate_id' => 2, 'name' => 'Sari', 'tier_conflict' => true, 'synced_at' => now()]);

        $this->getJson('/api/admin/accurate-customers?q='.urlencode('+62 812 3456 7890'))
            ->assertOk()->assertJsonPath('data.0.name', 'Budi')->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/accurate-customers?conflict=1')
            ->assertOk()->assertJsonPath('data.0.name', 'Sari')->assertJsonCount(1, 'data');
    }

    public function test_customers_cannot_read_the_copied_list(): void
    {
        Sanctum::actingAs(Customer::factory()->create());

        $this->getJson('/api/admin/accurate-customers')->assertForbidden();
    }
}
