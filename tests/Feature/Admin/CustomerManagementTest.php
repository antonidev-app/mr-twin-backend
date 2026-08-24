<?php

namespace Tests\Feature\Admin;

use App\Models\Customer;
use App\Models\SyncedPriceCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_lists_customers_in_paginated_resource_shape(): void
    {
        $admin = User::factory()->create();
        Customer::create(['name' => 'Budi', 'email' => 'budi@example.com', 'password' => 'secret']);

        $response = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/customers');

        $response->assertOk()
            ->assertJsonStructure(['data', 'links', 'meta' => ['current_page', 'last_page', 'total']])
            ->assertJsonPath('meta.total', 1);
    }

    public function test_it_assigns_a_price_category_to_a_customer(): void
    {
        $admin = User::factory()->create();
        $category = SyncedPriceCategory::create(['accurate_id' => 1, 'name' => 'Dealer']);
        $customer = Customer::create(['name' => 'Budi', 'email' => 'budi@example.com', 'password' => 'secret']);

        $response = $this->actingAs($admin, 'sanctum')
            ->putJson("/api/admin/customers/{$customer->id}", ['price_category_id' => $category->id]);

        $response->assertOk()->assertJsonPath('data.price_category.name', 'Dealer');
        $this->assertSame($category->id, $customer->fresh()->price_category_id);
    }
}
