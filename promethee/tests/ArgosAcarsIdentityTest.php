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

    public function test_legacy_argos_payload_without_identities_is_rejected(): void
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

        parent::postJson('/api/acars/argos', [
            'access_token' => 'argos-access-token-legacy',
        ])->assertForbidden();

        $this->assertSame(0, DB::table('acars_access_tokens')
            ->where('user_id', $pilot->id)->count());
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
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('Simulated outage'));
        $this->postJson('/api/acars/argos', ['access_token' => 'outage-token'])->assertStatus(502);
        $this->assertSame(0, DB::table('acars_access_tokens')->where('auth_provider', 'argos')->count());
    }

    public function test_upstream_revocation_blocks_operations_without_deleting_reservations(): void
    {
        $pilot = User::factory()->create(['state' => UserState::ACTIVE]);
        $payload = ['sub' => 'revocation-pilot', 'state' => 'active',
            'identities' => [['provider' => 'promethee', 'id' => (string) $pilot->id]]];
        Http::fake(['https://argos.airinter-va.org/api/v1/hermes/session' => Http::sequence()
            ->push($payload, 200)->push($payload, 200)->push([], 401)]);
        $token = $this->postJson('/api/acars/argos', ['access_token' => 'revocation-token'])
            ->assertOk()->json('data.access_token');
        $headers = ['Authorization' => 'Bearer '.$token];
        $this->getJson('/api/v1/operations', $headers)->assertOk();
        $before = DB::table('bids')->where('user_id', $pilot->id)->count();

        $this->getJson('/api/v1/operations', $headers)->assertUnauthorized();
        $this->assertNotNull(DB::table('acars_access_tokens')
            ->where('token_hash', hash('sha256', $token))->value('revoked_at'));
        $this->assertSame($before, DB::table('bids')->where('user_id', $pilot->id)->count());
    }

    public function test_temporary_argos_failure_does_not_permanently_revoke_session(): void
    {
        $pilot = User::factory()->create(['state' => UserState::ACTIVE]);
        Http::fake(['https://argos.airinter-va.org/api/v1/hermes/session' => Http::sequence()
            ->push(['sub' => 'recovery-pilot', 'state' => 'active',
                'identities' => [['provider' => 'promethee', 'id' => (string) $pilot->id]]], 200)
            ->push([], 503)
            ->push(['sub' => 'recovery-pilot', 'state' => 'active',
                'identities' => [['provider' => 'promethee', 'id' => (string) $pilot->id]]], 200)]);
        $token = $this->postJson('/api/acars/argos', ['access_token' => 'recovery-token'])
            ->assertOk()->json('data.access_token');
        $headers = ['Authorization' => 'Bearer '.$token];
        $this->getJson('/api/v1/me', $headers)->assertStatus(503);
        $this->assertNull(DB::table('acars_access_tokens')
            ->where('token_hash', hash('sha256', $token))->value('revoked_at'));
        $this->getJson('/api/v1/me', $headers)->assertOk()->assertJsonPath('data.id', $pilot->id);
    }

    public function test_active_session_refreshes_network_profile(): void
    {
        $pilot = User::factory()->create(['state' => UserState::ACTIVE, 'vatsim_id' => '111111', 'ivao_id' => '222222']);
        $payload = ['sub' => 'profile-pilot', 'state' => 'active',
            'identities' => [['provider' => 'promethee', 'id' => (string) $pilot->id]]];
        Http::fake(['https://argos.airinter-va.org/api/v1/hermes/session' => Http::sequence()
            ->push($payload, 200)
            ->push($payload + ['pilot_profile' => ['vatsim_id' => '333333', 'ivao_id' => null]], 200)]);
        $token = $this->postJson('/api/acars/argos', ['access_token' => 'profile-token'])
            ->assertOk()->json('data.access_token');
        $this->getJson('/api/v1/me', ['Authorization' => 'Bearer '.$token])->assertOk()
            ->assertJsonPath('data.network_ids.vatsim_cid', '333333')
            ->assertJsonPath('data.network_ids.ivao_vid', null);
        $this->assertSame('333333', (string) $pilot->fresh()->vatsim_id);
        $this->assertSame('', (string) $pilot->fresh()->ivao_id);
    }
}
