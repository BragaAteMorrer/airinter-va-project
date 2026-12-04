<?php

namespace Tests;

use App\Models\Enums\UserState;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class ArgosAcarsIdentityTest extends TestCase
{
    public function test_linked_promethee_identity_wins_over_matching_email(): void
    {
        $linked = User::factory()->create([
            'email' => 'linked-pilot@example.test',
            'state' => UserState::ACTIVE,
        ]);
        $emailMatch = User::factory()->create([
            'email' => 'argos-mail@example.test',
            'state' => UserState::ACTIVE,
        ]);

        Http::fake([
            'https://argos.airinter-va.org/api/v1/hermes/session' => Http::response([
                'sub' => 'argos-subject-linked',
                'name' => 'Pilote Argos',
                'email' => $emailMatch->email,
                'state' => 'active',
                'identities' => [
                    [
                        'provider' => 'promethee',
                        'id' => (string) $linked->id,
                        'ident' => 'IT999',
                    ],
                ],
            ], 200),
        ]);

        $response = parent::postJson('/api/acars/argos', [
            'access_token' => 'argos-access-token-linked',
        ])->assertOk();

        $token = $response->json('data.access_token');
        $this->assertNotEmpty($token);
        $this->assertSame('argos', $response->json('data.auth_provider'));

        $this->assertDatabaseHas('acars_access_tokens', [
            'user_id' => $linked->id,
            'token_hash' => hash('sha256', $token),
            'auth_provider' => 'argos',
            'identity_subject' => 'argos-subject-linked',
        ]);
        $this->assertDatabaseMissing('acars_access_tokens', [
            'user_id' => $emailMatch->id,
            'token_hash' => hash('sha256', $token),
        ]);

        parent::withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ])->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.id', $linked->id)
            ->assertJsonPath('data.auth.provider', 'argos')
            ->assertJsonPath('data.auth.sso', true)
            ->assertJsonPath('data.auth.account_url', 'https://argos.airinter-va.org/account');
    }

    public function test_existing_but_invalid_link_never_falls_back_to_email(): void
    {
        $emailMatch = User::factory()->create([
            'email' => 'fallback-must-not-win@example.test',
            'state' => UserState::ACTIVE,
        ]);

        Http::fake([
            'https://argos.airinter-va.org/api/v1/hermes/session' => Http::response([
                'sub' => 'argos-subject-invalid-link',
                'name' => 'Pilote Argos',
                'email' => $emailMatch->email,
                'state' => 'active',
                'identities' => [
                    [
                        'provider' => 'promethee',
                        'id' => '999999999',
                        'ident' => 'IT404',
                    ],
                ],
            ], 200),
        ]);

        parent::postJson('/api/acars/argos', [
            'access_token' => 'argos-access-token-invalid-link',
        ])
            ->assertStatus(403)
            ->assertJsonPath('error.message', 'Le compte Prométhée lié à cette identité Argos est introuvable.');

        $this->assertSame(0, DB::table('acars_access_tokens')
            ->where('user_id', $emailMatch->id)
            ->where('auth_provider', 'argos')
            ->count());
    }

    public function test_legacy_argos_payload_without_identities_keeps_email_compatibility(): void
    {
        $pilot = User::factory()->create([
            'email' => 'legacy-argos@example.test',
            'state' => UserState::ACTIVE,
        ]);

        Http::fake([
            'https://argos.airinter-va.org/api/v1/hermes/session' => Http::response([
                'sub' => 'argos-subject-legacy',
                'name' => 'Pilote Legacy',
                'email' => strtoupper($pilot->email),
                'state' => 'active',
            ], 200),
        ]);

        $response = parent::postJson('/api/acars/argos', [
            'access_token' => 'argos-access-token-legacy',
        ])->assertOk();

        $this->assertDatabaseHas('acars_access_tokens', [
            'user_id' => $pilot->id,
            'token_hash' => hash('sha256', $response->json('data.access_token')),
            'auth_provider' => 'argos',
            'identity_subject' => 'argos-subject-legacy',
        ]);
    }

    public function test_argos_bridge_rejects_expired_or_invalid_session_without_issuing_hermes_token(): void
    {
        Http::fake([
            'https://argos.airinter-va.org/api/v1/hermes/session' => Http::response([], 401),
        ]);

        parent::postJson('/api/acars/argos', [
            'access_token' => 'expired-argos-token',
        ])
            ->assertStatus(401)
            ->assertJsonPath('error.message', 'La session Argos est invalide ou expirée. Reconnectez-vous avec Argos.');

        $this->assertSame(0, DB::table('acars_access_tokens')
            ->where('auth_provider', 'argos')
            ->count());
    }

    public function test_argos_bridge_rejects_missing_hermes_scope_without_issuing_hermes_token(): void
    {
        Http::fake([
            'https://argos.airinter-va.org/api/v1/hermes/session' => Http::response([], 403),
        ]);

        parent::postJson('/api/acars/argos', [
            'access_token' => 'argos-token-without-hermes-scope',
        ])
            ->assertStatus(403)
            ->assertJsonPath('error.message', 'Cette session Argos ne possède pas le droit hermes:operate.');

        $this->assertSame(0, DB::table('acars_access_tokens')
            ->where('auth_provider', 'argos')
            ->count());
    }


    private function exchangeForPilot(User $pilot): string
    {
        Http::fake([
            'https://argos.airinter-va.org/api/v1/hermes/session' => Http::response([
                'sub' => 'lot18-pilot-'.$pilot->id,
                'state' => 'active',
                'email' => $pilot->email,
                'identities' => [['provider' => 'promethee', 'id' => (string) $pilot->id]],
            ], 200),
        ]);

        return $this->postJson('/api/acars/argos', ['access_token' => 'lot18-test-token'])
            ->assertOk()->json('data.access_token');
    }

    public function test_invalid_bearer_cannot_downgrade_to_valid_legacy_key(): void
    {
        $pilot = User::factory()->create(['state' => UserState::ACTIVE]);
        $this->getJson('/api/v1/me', ['x-api-key' => $pilot->api_key])->assertOk();
        foreach (['Bearer invalid-token', 'bearer invalid-token', 'Bearer'] as $authorization) {
            $this->getJson('/api/v1/me', [
                'Authorization' => $authorization,
                'x-api-key' => $pilot->api_key,
            ])->assertUnauthorized();
        }
    }

    public function test_argos_exchange_and_local_revocation_preserve_identity_boundary(): void
    {
        $pilot = User::factory()->create(['state' => UserState::ACTIVE]);
        $other = User::factory()->create(['state' => UserState::ACTIVE]);
        $token = $this->exchangeForPilot($pilot);
        $headers = ['Authorization' => 'Bearer '.$token, 'x-api-key' => $other->api_key];

        $this->getJson('/api/v1/me', $headers)->assertOk()
            ->assertJsonPath('data.id', $pilot->id)
            ->assertJsonPath('data.auth.provider', 'argos');
        $this->deleteJson('/api/acars/session', [], $headers)->assertOk();
        $this->assertNotNull(DB::table('acars_access_tokens')
            ->where('token_hash', hash('sha256', $token))->value('revoked_at'));
        $this->getJson('/api/v1/me', $headers)->assertUnauthorized();
    }

    public function test_expired_local_token_cannot_authenticate(): void
    {
        $pilot = User::factory()->create(['state' => UserState::ACTIVE]);
        $token = $this->exchangeForPilot($pilot);
        DB::table('acars_access_tokens')->where('token_hash', hash('sha256', $token))
            ->update(['expires_at' => now()->subMinute()]);
        $this->getJson('/api/v1/me', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
    }

    public function test_argos_unavailable_never_issues_local_credentials(): void
    {
        Http::fake(fn () => throw new \\Illuminate\\Http\\Client\\ConnectionException('Simulated outage'));
        $this->postJson('/api/acars/argos', ['access_token' => 'outage-token'])->assertStatus(502);
        $this->assertSame(0, DB::table('acars_access_tokens')->where('auth_provider', 'argos')->count());
    }
}
