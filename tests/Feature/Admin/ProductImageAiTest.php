<?php

namespace Tests\Feature\Admin;

use App\Models\SyncedItem;
use App\Models\User;
use App\Services\Images\SafeFetcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductImageAiTest extends TestCase
{
    use RefreshDatabase;

    private const PUBLIC_IP = '93.184.216.34';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        // Never hit real DNS: every hostname resolves to a public address,
        // except `internal.test` which simulates a name pointing inside the network.
        $this->app->instance(SafeFetcher::class, new SafeFetcher(
            fn (string $host) => $host === 'internal.test' ? ['10.0.0.5'] : [self::PUBLIC_IP],
        ));
    }

    private function item(): SyncedItem
    {
        return SyncedItem::create([
            'accurate_id' => 1,
            'sku' => 'CAM-001',
            'name' => 'Hikvision DS-2CE16 Camera',
            'item_type' => 'INVENTORY',
        ]);
    }

    private function png(int $side = 200): string
    {
        $image = imagecreatetruecolor($side, $side);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function openAiCandidates(array $candidates): array
    {
        return [
            'api.openai.com/*' => Http::response([
                'output' => [[
                    'type' => 'message',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode(['candidates' => $candidates]),
                    ]],
                ]],
            ], 200),
        ];
    }

    // ---- import -----------------------------------------------------------

    public function test_import_downloads_the_image_and_stores_it_on_our_disk(): void
    {
        $item = $this->item();
        Http::fake(['cdn.brand.test/*' => Http::response($this->png(), 200, ['Content-Type' => 'image/png'])]);

        $response = $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson("/api/admin/products/{$item->id}/images/import", [
                'url' => 'https://cdn.brand.test/camera.png',
                'source_url' => 'https://brand.test/camera',
            ]);

        $response->assertOk();
        $images = $response->json('data.product_display.images');
        $this->assertCount(1, $images);
        // Stored locally, not a hotlink to the source.
        $this->assertStringNotContainsString('brand.test', $images[0]);
        $this->assertCount(1, Storage::disk('public')->allFiles("products/{$item->id}"));
    }

    public function test_import_rejects_urls_that_point_at_internal_addresses(): void
    {
        $item = $this->item();
        Http::fake();
        $admin = User::factory()->create();

        foreach ([
            'http://127.0.0.1/x.png',
            'http://169.254.169.254/latest/meta-data',
            'http://[::1]/x.png',
            'http://192.168.1.10/x.png',
            'http://100.64.0.1/x.png',
            'http://internal.test/x.png',
            'https://cdn.brand.test:8443/x.png',
        ] as $url) {
            $this->actingAs($admin, 'sanctum')
                ->postJson("/api/admin/products/{$item->id}/images/import", ['url' => $url])
                ->assertStatus(422);
        }

        Http::assertNothingSent();
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_import_rejects_non_http_schemes_and_embedded_credentials(): void
    {
        $item = $this->item();
        Http::fake();
        $admin = User::factory()->create();

        foreach (['file:///etc/passwd', 'ftp://cdn.brand.test/x.png', 'https://user:pw@cdn.brand.test/x.png'] as $url) {
            $this->actingAs($admin, 'sanctum')
                ->postJson("/api/admin/products/{$item->id}/images/import", ['url' => $url])
                ->assertStatus(422);
        }

        Http::assertNothingSent();
    }

    public function test_import_blocks_a_redirect_into_the_internal_network(): void
    {
        $item = $this->item();
        Http::fake([
            'cdn.brand.test/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data']),
        ]);

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson("/api/admin/products/{$item->id}/images/import", ['url' => 'https://cdn.brand.test/redirect.png'])
            ->assertStatus(422);

        Http::assertSentCount(1); // the metadata address was never requested
    }

    public function test_import_follows_a_safe_redirect(): void
    {
        $item = $this->item();
        Http::fake([
            'cdn.brand.test/old.png' => Http::response('', 301, ['Location' => '/new.png']),
            'cdn.brand.test/new.png' => Http::response($this->png(), 200, ['Content-Type' => 'image/png']),
        ]);

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson("/api/admin/products/{$item->id}/images/import", ['url' => 'https://cdn.brand.test/old.png'])
            ->assertOk();
    }

    public function test_import_rejects_content_that_is_not_a_real_image(): void
    {
        $item = $this->item();
        Http::fake(['cdn.brand.test/*' => Http::response('<svg onload="alert(1)"></svg>', 200, ['Content-Type' => 'image/png'])]);

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson("/api/admin/products/{$item->id}/images/import", ['url' => 'https://cdn.brand.test/fake.png'])
            ->assertStatus(422);

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_import_rejects_tiny_images_and_oversized_files(): void
    {
        $item = $this->item();
        $admin = User::factory()->create();

        Http::fake(['cdn.brand.test/tiny.png' => Http::response($this->png(32), 200)]);
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/products/{$item->id}/images/import", ['url' => 'https://cdn.brand.test/tiny.png'])
            ->assertStatus(422);

        Http::fake(['cdn.brand.test/huge.png' => Http::response(str_repeat('a', SafeFetcher::MAX_IMAGE_BYTES + 1), 200)]);
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/products/{$item->id}/images/import", ['url' => 'https://cdn.brand.test/huge.png'])
            ->assertStatus(422);
    }

    public function test_import_requires_authentication(): void
    {
        $item = $this->item();

        $this->postJson("/api/admin/products/{$item->id}/images/import", ['url' => 'https://cdn.brand.test/a.png'])
            ->assertUnauthorized();
        $this->postJson("/api/admin/products/{$item->id}/image-suggestions")->assertUnauthorized();
    }

    // ---- suggestions ------------------------------------------------------

    public function test_suggestions_only_include_candidates_whose_images_verify(): void
    {
        $item = $this->item();

        Http::fake($this->openAiCandidates([
            // 1. Model gave a direct image URL that is real.
            ['page_url' => 'https://brand.test/p/1', 'image_url' => 'https://cdn.brand.test/real.png', 'title' => 'Official page'],
            // 2. Hallucinated image URL (404) but the page has a valid og:image.
            ['page_url' => 'https://shop.test/p/2', 'image_url' => 'https://cdn.shop.test/made-up.png', 'title' => 'Reseller'],
            // 3. Fully hallucinated: page 404s.
            ['page_url' => 'https://ghost.test/p/3', 'image_url' => null, 'title' => 'Ghost'],
            // 4. Page points to an internal address (prompt-injection style) — must be refused.
            ['page_url' => 'http://169.254.169.254/latest', 'image_url' => null, 'title' => 'Evil'],
        ]) + [
            'cdn.brand.test/real.png' => Http::response($this->png(300), 200),
            'cdn.shop.test/made-up.png' => Http::response('', 404),
            'shop.test/p/2' => Http::response(
                '<html><head><meta property="og:image" content="/img/hero.png"></head></html>',
                200,
                ['Content-Type' => 'text/html'],
            ),
            'shop.test/img/hero.png' => Http::response($this->png(400), 200),
            'ghost.test/*' => Http::response('', 404),
        ]);

        $response = $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson("/api/admin/products/{$item->id}/image-suggestions");

        $response->assertOk();
        $data = $response->json('data');
        $this->assertCount(2, $data);
        $this->assertSame('https://cdn.brand.test/real.png', $data[0]['image_url']);
        $this->assertSame('brand.test', $data[0]['host']);
        $this->assertSame(300, $data[0]['width']);
        $this->assertSame('https://shop.test/img/hero.png', $data[1]['image_url']);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '169.254.169.254'));
    }

    public function test_suggestions_rank_indonesian_sources_before_foreign_ones(): void
    {
        $item = $this->item();

        Http::fake($this->openAiCandidates([
            ['page_url' => 'https://reseller.co.uk/p/1', 'image_url' => 'https://reseller.co.uk/a.png', 'title' => 'UK'],
            ['page_url' => 'https://www.tokopedia.com/store/p/2', 'image_url' => 'https://images.tokopedia.com/b.png', 'title' => 'Tokopedia'],
            ['page_url' => 'https://hikvision.co.id/p/3', 'image_url' => 'https://hikvision.co.id/c.png', 'title' => 'Official ID'],
        ]) + [
            'reseller.co.uk/*' => Http::response($this->png(), 200),
            'images.tokopedia.com/*' => Http::response($this->png(), 200),
            'hikvision.co.id/*' => Http::response($this->png(), 200),
        ]);

        $hosts = collect(
            $this->actingAs(User::factory()->create(), 'sanctum')
                ->postJson("/api/admin/products/{$item->id}/image-suggestions")
                ->assertOk()
                ->json('data')
        )->pluck('host')->all();

        // Local first, each group keeping the model's own order.
        $this->assertSame(['www.tokopedia.com', 'hikvision.co.id', 'reseller.co.uk'], $hosts);
    }

    public function test_suggestions_return_an_empty_list_when_nothing_verifies(): void
    {
        $item = $this->item();

        Http::fake($this->openAiCandidates([]));

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson("/api/admin/products/{$item->id}/image-suggestions")
            ->assertOk()
            ->assertExactJson(['data' => []]);
    }

    public function test_suggestions_return_502_when_openai_fails(): void
    {
        $item = $this->item();

        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'boom']], 500)]);

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson("/api/admin/products/{$item->id}/image-suggestions")
            ->assertStatus(502)
            ->assertJson(['message' => 'boom']);
    }
}
