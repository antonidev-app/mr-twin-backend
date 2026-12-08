<?php

namespace Tests\Feature\Admin;

use App\Models\Brand;
use App\Models\SyncedItem;
use App\Models\User;
use App\Services\Images\SafeFetcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BrandTest extends TestCase
{
    use RefreshDatabase;

    private function product(int $id, ?string $brand, bool $published = true): SyncedItem
    {
        $item = SyncedItem::create(['accurate_id' => $id, 'name' => "Barang {$id}", 'unit_price' => 1000, 'stock' => 5]);
        $item->productDisplay()->create(['is_published' => $published, 'brand' => $brand]);

        return $item;
    }

    private function admin(): static
    {
        return $this->actingAs(User::factory()->create(), 'sanctum');
    }

    public function test_brands_typed_on_products_are_registered_once(): void
    {
        $this->product(1, 'Hikvision');
        $second = $this->product(2, '  hikvision ');

        $this->assertSame(['Hikvision'], Brand::pluck('name')->all());
        $this->assertSame('Hikvision', $second->productDisplay->fresh()->brand);

        $this->admin()->putJson("/api/admin/products/{$second->id}", ['is_published' => true, 'brand' => 'ASUS'])
            ->assertOk();
        $this->getJson('/api/admin/brands/names')->assertJsonPath('data', ['ASUS', 'Hikvision']);
    }

    public function test_the_storefront_lists_only_brands_with_published_products(): void
    {
        $this->product(1, 'Hikvision');
        $this->product(2, 'Hikvision');
        $this->product(3, 'ASUS', published: false);
        Brand::create(['name' => 'Belum Dipakai']);

        $this->getJson('/api/catalog/brands')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Hikvision')
            ->assertJsonPath('data.0.logo', null)
            ->assertJsonPath('data.0.products_count', 2);
    }

    public function test_admin_manages_a_brand_and_its_logo(): void
    {
        Storage::fake('public');
        $item = $this->product(1, 'Hikvison');
        $brand = Brand::sole();

        // Renaming follows the products that carry the name.
        $this->admin()->post("/api/admin/brands/{$brand->id}", [
            'name' => 'Hikvision',
            'logo' => UploadedFile::fake()->image('logo.png', 200, 200),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.products_count', 1);

        $this->assertSame('Hikvision', $item->productDisplay->fresh()->brand);
        $this->assertCount(1, Storage::disk('public')->allFiles("brands/{$brand->id}"));

        $this->postJson('/api/admin/brands', ['name' => 'HIKVISION'])->assertJsonValidationErrors('name');
        $this->post('/api/admin/brands', [
            'name' => 'Vektor',
            'logo' => UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>'),
        ], ['Accept' => 'application/json'])->assertJsonValidationErrors('logo');

        // In use: cannot be deleted.
        $this->deleteJson("/api/admin/brands/{$brand->id}")->assertStatus(422);

        $item->productDisplay->update(['brand' => null]);
        $this->deleteJson("/api/admin/brands/{$brand->id}")->assertNoContent();
        $this->assertSame([], Storage::disk('public')->allFiles("brands/{$brand->id}"));
    }

    public function test_a_logo_can_be_taken_from_a_pasted_link(): void
    {
        Storage::fake('public');
        // Never hit real DNS; `internal.test` stands for a name pointing inside the network.
        $this->app->instance(SafeFetcher::class, new SafeFetcher(
            fn (string $host) => $host === 'internal.test' ? ['10.0.0.5'] : ['93.184.216.34'],
        ));
        Http::fake([
            'cdn.test/logo.png' => Http::response(UploadedFile::fake()->image('logo.png', 400, 80)->getContent()),
            'cdn.test/page.png' => Http::response('<html></html>'),
        ]);

        $id = $this->admin()->postJson('/api/admin/brands', ['name' => 'ASUS', 'logo_url' => 'https://cdn.test/logo.png'])
            ->assertCreated()
            ->json('data.id');

        $files = Storage::disk('public')->allFiles("brands/{$id}");
        $this->assertCount(1, $files);
        $this->assertStringEndsWith($files[0], Brand::find($id)->logo);

        // A bad link changes nothing.
        foreach (['https://cdn.test/page.png', 'http://internal.test/logo.png'] as $url) {
            $this->postJson("/api/admin/brands/{$id}", ['name' => 'Baru', 'logo_url' => $url])
                ->assertJsonValidationErrors('logo_url');
        }

        $this->assertSame('ASUS', Brand::find($id)->name);
        $this->assertSame($files, Storage::disk('public')->allFiles("brands/{$id}"));
    }
}
