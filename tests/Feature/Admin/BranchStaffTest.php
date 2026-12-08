<?php

namespace Tests\Feature\Admin;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\LocalOrder;
use App\Models\OrderReturn;
use App\Models\ShippingZone;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class BranchStaffTest extends TestCase
{
    use RefreshDatabase;

    private Branch $own;

    private Branch $other;

    private User $staff;

    private User $central;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->own = $this->branch(1, 'Cabang Sendiri');
        $this->other = $this->branch(2, 'Cabang Lain');
        $this->central = User::factory()->create();
        $this->staff = User::factory()->create(['branch_id' => $this->own->id]);
    }

    private function branch(int $id, string $name): Branch
    {
        return Branch::create(['accurate_warehouse_id' => $id, 'warehouse_name' => $name, 'name' => $name]);
    }

    private function order(?Branch $branch): LocalOrder
    {
        return LocalOrder::create([
            'customer_id' => Customer::factory()->create()->id,
            'order_number' => 'ORD-'.fake()->unique()->numerify('######'),
            'status' => 'processing',
            'payment_status' => 'paid',
            'total_amount' => 1000,
            'branch_id' => $branch?->id,
            'branch_name' => $branch?->name,
            'shipping_name' => 'A',
            'shipping_phone' => '08',
            'shipping_address' => 'Jl.',
        ]);
    }

    private function returnFor(LocalOrder $order): OrderReturn
    {
        return $order->returns()->create([
            'return_number' => 'RET-'.$order->id,
            'status' => 'requested',
            'reason' => 'damaged',
            'photos' => [],
            'refund_amount' => 0,
        ]);
    }

    private function as(User $user)
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'sanctum');
    }

    public function test_staff_only_see_orders_and_returns_of_their_branch(): void
    {
        $mine = $this->order($this->own);
        $theirs = $this->order($this->other);
        $this->order(null); // placed before branches existed
        $this->returnFor($mine);
        $this->returnFor($theirs);

        $this->as($this->staff)->getJson('/api/admin/orders')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mine->id);
        // Asking for another branch does not widen the view.
        $this->as($this->staff)->getJson("/api/admin/orders?branch_id={$this->other->id}")->assertJsonCount(0, 'data');
        $this->as($this->staff)->getJson('/api/admin/returns')->assertOk()->assertJsonCount(1, 'data');

        $this->as($this->central)->getJson('/api/admin/orders')->assertJsonCount(3, 'data');
        $this->as($this->central)->getJson('/api/admin/returns')->assertJsonCount(2, 'data');
    }

    public function test_searching_orders_and_returns_stays_inside_the_branch(): void
    {
        $mine = $this->order($this->own);
        $theirs = $this->order($this->other);
        $this->returnFor($mine);
        $this->returnFor($theirs);

        // Matches by number or customer, and never reaches another branch.
        foreach ([$theirs->order_number, $theirs->customer->email] as $term) {
            $this->as($this->staff)->getJson('/api/admin/orders?q='.urlencode($term))->assertOk()->assertJsonCount(0, 'data');
            $this->as($this->central)->getJson('/api/admin/orders?q='.urlencode($term))->assertJsonCount(1, 'data');
        }
        foreach (["RET-{$theirs->id}", $theirs->order_number, $theirs->customer->name] as $term) {
            $this->as($this->staff)->getJson('/api/admin/returns?q='.urlencode($term))->assertOk()->assertJsonCount(0, 'data');
            $this->as($this->central)->getJson('/api/admin/returns?q='.urlencode($term))->assertJsonCount(1, 'data');
        }
    }

    public function test_central_admins_can_load_a_single_record_for_editing(): void
    {
        $customer = Customer::factory()->create();
        $zone = ShippingZone::create(['name' => 'Jakarta', 'rate' => 10000]);
        $urls = [
            "/api/admin/users/{$this->staff->id}" => $this->staff->id,
            "/api/admin/customers/{$customer->id}" => $customer->id,
            "/api/admin/branches/{$this->own->id}" => $this->own->id,
            "/api/admin/shipping-zones/{$zone->id}" => $zone->id,
        ];

        foreach ($urls as $url => $id) {
            $this->as($this->central)->getJson($url)->assertOk()->assertJsonPath('data.id', $id);
            $this->as($this->staff)->getJson($url)->assertForbidden();
        }
    }

    public function test_staff_cannot_open_or_change_another_branchs_order_or_return(): void
    {
        $theirs = $this->order($this->other);
        $return = $this->returnFor($theirs);
        $legacy = $this->order(null);

        foreach ([$theirs, $legacy] as $order) {
            $this->as($this->staff)->getJson("/api/admin/orders/{$order->id}")->assertNotFound();
        }
        $this->as($this->staff)->patchJson("/api/admin/orders/{$theirs->id}", ['status' => 'shipped', 'courier' => 'JNE'])->assertNotFound();
        $this->as($this->staff)->putJson("/api/admin/orders/{$theirs->id}/accurate-recorded", ['recorded' => true])->assertNotFound();
        $this->as($this->staff)->getJson("/api/admin/returns/{$return->id}")->assertNotFound();
        $this->as($this->staff)->patchJson("/api/admin/returns/{$return->id}", ['status' => 'approved'])->assertNotFound();
        $this->as($this->staff)->putJson("/api/admin/returns/{$return->id}/refund", ['refunded' => true])->assertNotFound();

        $this->assertSame('processing', $theirs->fresh()->status);
        $this->assertSame('requested', $return->fresh()->status);
    }

    public function test_staff_can_work_their_own_orders(): void
    {
        $mine = $this->order($this->own);
        $return = $this->returnFor($mine);

        $this->as($this->staff)->getJson("/api/admin/orders/{$mine->id}")->assertOk();
        $this->as($this->staff)->patchJson("/api/admin/orders/{$mine->id}", ['status' => 'shipped', 'courier' => 'Kurir toko'])->assertOk();
        $this->as($this->staff)->patchJson("/api/admin/returns/{$return->id}", ['status' => 'approved'])->assertOk();
    }

    /** Guards against a new admin route being left open to branch staff. */
    public function test_every_other_admin_route_is_for_central_admins(): void
    {
        $open = '#^api/admin/(login|logout|me|orders|returns)(/|$)#';
        $checked = 0;

        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/admin/') && ! preg_match($open, $route->uri())) {
                $this->assertContains('central', $route->gatherMiddleware(), $route->uri());
                $checked++;
            }
        }

        $this->assertGreaterThan(20, $checked);
        $this->as($this->staff)->getJson('/api/admin/products')->assertForbidden();
        $this->as($this->staff)->getJson('/api/admin/branches')->assertForbidden();
        $this->as($this->staff)->getJson('/api/admin/users')->assertForbidden();
        $this->as($this->central)->getJson('/api/admin/users')->assertOk();
    }

    public function test_central_admin_creates_staff_who_log_in_with_their_branch(): void
    {
        $input = ['name' => 'Kasir', 'email' => 'kasir@example.com', 'password' => 'rahasia123', 'branch_id' => $this->own->id];

        $this->as($this->central)->postJson('/api/admin/users', $input)
            ->assertCreated()->assertJsonPath('data.branch.name', 'Cabang Sendiri')->assertJsonMissingPath('data.password');
        $this->as($this->central)->postJson('/api/admin/users', $input)->assertJsonValidationErrors('email');

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/admin/login', ['email' => 'kasir@example.com', 'password' => 'rahasia123'])
            ->assertOk()->assertJsonPath('user.branch.id', $this->own->id);
    }

    public function test_changing_a_password_or_deleting_ends_sessions(): void
    {
        $this->staff->createToken('t');
        $input = ['name' => 'Kasir', 'email' => $this->staff->email, 'branch_id' => $this->own->id];

        // No password sent: the old one and its session stay.
        $this->as($this->central)->putJson("/api/admin/users/{$this->staff->id}", $input)->assertOk();
        $this->assertSame(1, $this->staff->tokens()->count());

        $this->as($this->central)->putJson("/api/admin/users/{$this->staff->id}", $input + ['password' => 'baru-sekali1'])->assertOk();
        $this->assertSame(0, $this->staff->tokens()->count());

        $this->as($this->central)->deleteJson("/api/admin/users/{$this->staff->id}")->assertNoContent();
        $this->assertNull(User::find($this->staff->id));
    }

    public function test_an_admin_cannot_delete_or_demote_themselves(): void
    {
        $input = ['name' => 'Pusat', 'email' => $this->central->email, 'branch_id' => $this->own->id];

        $this->as($this->central)->putJson("/api/admin/users/{$this->central->id}", $input)->assertStatus(422);
        $this->as($this->central)->deleteJson("/api/admin/users/{$this->central->id}")->assertStatus(422);
        $this->assertTrue($this->central->fresh()->isCentral());
    }
}
