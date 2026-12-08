<?php

namespace Tests\Feature\Admin;

use App\Models\Banner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class BannerTest extends TestCase
{
    use RefreshDatabase;

    public function test_banner_edits_sent_by_the_backoffice_are_accepted(): void
    {
        $banner = Banner::create(['title' => 'Lama', 'is_active' => true]);

        // public/index.php enables this through Request::capture(); tests do not.
        Request::enableHttpMethodParameterOverride();

        // Exactly what the backoffice sends: multipart POST with a spoofed PUT.
        $this->actingAs(User::factory()->create(), 'sanctum')->post("/api/admin/banners/{$banner->id}", [
            '_method' => 'PUT',
            'title' => 'Baru',
            'is_active' => '1',
        ], ['Accept' => 'application/json'])->assertOk();

        $this->assertSame('Baru', $banner->fresh()->title);
    }
}
