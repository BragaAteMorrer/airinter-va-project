<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AccountSecurityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class ArgosSecurityRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function pilot(): User
    {
        return User::create([
            'subject' => (string) Str::uuid(),
            'display_name' => 'Regression Pilot',
            'email' => 'regression@example.test',
            'password' => Hash::make('Test-password-1234'),
            'state' => 'active',
        ]);
    }

    public function test_recovery_code_cannot_be_consumed_using_a_stale_user_instance(): void
    {
        $pilot = $this->pilot();
        $pilot->forceFill(['two_factor_recovery_codes' => [Hash::make('CODE-123')]])->save();
        $stale = $pilot->fresh();
        $security = app(AccountSecurityService::class);
        $this->assertTrue($security->consumeRecoveryCode($pilot, 'CODE-123'));
        $this->assertFalse($security->consumeRecoveryCode($stale, 'CODE-123'));
    }

    public function test_suspended_identity_cannot_access_account(): void
    {
        $pilot = $this->pilot();
        $pilot->update(['state' => 'suspended']);
        $this->actingAs($pilot)->get('/account')->assertForbidden();
    }

    public function test_expired_mfa_challenge_requires_new_login(): void
    {
        $pilot = $this->pilot();
        $pilot->forceFill(['two_factor_confirmed_at' => now()])->save();
        $this->withSession([
            'auth.two_factor_user_id' => $pilot->id,
            'auth.two_factor_started_at' => time() - 301,
        ])->post('/two-factor-challenge', ['code' => '123456'])
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }
}
