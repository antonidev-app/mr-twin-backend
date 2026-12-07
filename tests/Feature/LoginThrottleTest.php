<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LoginThrottleTest extends TestCase
{
    use RefreshDatabase;

    public static function logins(): array
    {
        return [
            'customer' => ['/api/auth/login', Customer::class],
            'admin' => ['/api/admin/login', User::class],
        ];
    }

    private function login(string $url, string $email, string $password = 'salah-password')
    {
        return $this->postJson($url, ['email' => $email, 'password' => $password]);
    }

    #[DataProvider('logins')]
    public function test_the_sixth_try_is_blocked_even_with_the_right_password_until_a_minute_passes(string $url, string $model): void
    {
        $account = $model::factory()->create(['password' => 'password-benar']);

        for ($i = 0; $i < 5; $i++) {
            $this->login($url, $account->email)->assertUnauthorized();
        }

        $blocked = $this->login($url, strtoupper($account->email), 'password-benar')->assertStatus(429);
        $this->assertStringContainsString('Terlalu banyak percobaan', $blocked->json('message'));
        $blocked->assertHeader('Retry-After');

        $this->travel(61)->seconds();
        $this->login($url, $account->email, 'password-benar')->assertOk();
    }

    #[DataProvider('logins')]
    public function test_a_successful_login_resets_the_count(string $url, string $model): void
    {
        $account = $model::factory()->create(['password' => 'password-benar']);

        for ($i = 0; $i < 4; $i++) {
            $this->login($url, $account->email)->assertUnauthorized();
        }
        $this->login($url, $account->email, 'password-benar')->assertOk();

        for ($i = 0; $i < 5; $i++) {
            $this->login($url, $account->email)->assertUnauthorized();
        }
    }

    public function test_one_address_cannot_spray_many_accounts(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->login('/api/auth/login', "orang{$i}@example.test")->assertUnauthorized();
        }

        $blocked = $this->login('/api/auth/login', 'orang-lain@example.test')->assertStatus(429);
        $this->assertStringContainsString('Terlalu banyak percobaan', $blocked->json('message'));

        // Someone on another connection is unaffected.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->login('/api/auth/login', 'orang-lain@example.test')
            ->assertUnauthorized();
    }
}
