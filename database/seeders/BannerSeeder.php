<?php

namespace Database\Seeders;

use App\Models\Banner;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

class BannerSeeder extends Seeder
{
    protected const WIDTH = 1400;

    protected const HEIGHT = 400;

    /**
     * Dummy promo banners for local/demo use. Generates a placeholder JPEG
     * per banner with GD (no external image assets needed) and stores it
     * through the same `public` disk the real upload flow uses.
     */
    public function run(): void
    {
        $banners = [
            [
                'title' => 'Promo Laptop & Komputer, Diskon hingga 30%',
                'link_url' => '/?display_category=Laptop+%26+Komputer',
                'sort_order' => 0,
                'color' => '#4338ca',
            ],
            [
                'title' => 'Aksesoris Kerja Wajib Punya',
                'link_url' => '/?display_category=Aksesoris',
                'sort_order' => 1,
                'color' => '#0f766e',
            ],
            [
                'title' => 'CCTV Hikvision — Amankan Tempat Kerjamu',
                'link_url' => '/?display_category=CCTV+HIKVISION',
                'sort_order' => 2,
                'color' => '#b45309',
            ],
        ];

        foreach ($banners as $data) {
            $banner = Banner::query()->firstOrCreate(
                ['title' => $data['title']],
                [
                    'link_url' => $data['link_url'],
                    'is_active' => true,
                    'sort_order' => $data['sort_order'],
                ],
            );

            if ($banner->image) {
                continue;
            }

            $path = "banners/{$banner->id}/dummy.jpg";
            Storage::disk('public')->put($path, $this->renderPlaceholder($data['title'], $data['color']));
            $banner->update(['image' => Storage::disk('public')->url($path)]);
        }
    }

    protected function renderPlaceholder(string $title, string $hex): string
    {
        [$r, $g, $b] = sscanf($hex, '#%02x%02x%02x');

        $image = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        $background = imagecolorallocate($image, $r, $g, $b);
        imagefilledrectangle($image, 0, 0, self::WIDTH, self::HEIGHT, $background);

        // Subtle darker diagonal stripe for visual interest.
        $stripe = imagecolorallocatealpha($image, 0, 0, 0, 100);
        imagefilledpolygon($image, [
            self::WIDTH * 0.65, 0,
            self::WIDTH, 0,
            self::WIDTH, self::HEIGHT,
            self::WIDTH * 0.8, self::HEIGHT,
        ], $stripe);

        $white = imagecolorallocate($image, 255, 255, 255);
        $font = 'Arial Bold.ttf';
        $fontPath = "/System/Library/Fonts/Supplemental/{$font}";

        if (is_file($fontPath)) {
            $this->drawCenteredTtfText($image, $title, $fontPath, $white);
        } else {
            $this->drawCenteredBuiltinText($image, $title, $white);
        }

        ob_start();
        imagejpeg($image, null, 85);
        $contents = ob_get_clean();
        imagedestroy($image);

        return $contents;
    }

    protected function drawCenteredTtfText($image, string $title, string $fontPath, int $color): void
    {
        $size = 42;
        $box = imagettfbbox($size, 0, $fontPath, $title);
        $textWidth = $box[2] - $box[0];
        $textHeight = $box[1] - $box[7];

        $x = (self::WIDTH - $textWidth) / 2;
        $y = (self::HEIGHT + $textHeight) / 2;

        imagettftext($image, $size, 0, (int) $x, (int) $y, $color, $fontPath, $title);
    }

    protected function drawCenteredBuiltinText($image, string $title, int $color): void
    {
        $font = 5;
        $textWidth = imagefontwidth($font) * strlen($title);
        $x = (self::WIDTH - $textWidth) / 2;
        $y = (self::HEIGHT - imagefontheight($font)) / 2;

        imagestring($image, $font, (int) $x, (int) $y, $title, $color);
    }
}
