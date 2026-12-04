<?php

namespace Modules\Promethee\Http\Api;

use App\Contracts\Controller;
use App\Exceptions\PilotIdNotFound;
use App\Models\Enums\UserState;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Issues a narrowly-scoped, short-lived credential for the desktop ACARS.
 * The password only crosses the HTTPS connection once and is never persisted.
 */
class AcarsSessionController extends Controller
{
    public function store(Request $request, UserService $userSvc): JsonResponse
    {
        $credentials = $request->validate([
            'login'    => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:1024'],
        ]);

        $user = $this->findUser(trim($credentials['login']), $userSvc);
        if ($user === null || !Hash::check($credentials['password'], $user->password)
            || !in_array($user->state, [UserState::ACTIVE, UserState::ON_LEAVE], true)) {
            return response()->json([
                'error' => ['code' => '401', 'message' => 'Identifiants invalides ou compte non autorisé.'],
            ], 401);
        }

        return $this->issueSession($user, 'promethee');
    }

    public function storeFromArgos(Request $request): JsonResponse
    {
        $data = $request->validate([
            'access_token' => ['required', 'string', 'max:8192'],
        ]);

        $issuer = rtrim((string) config('services.airinter_id.issuer', 'https://argos.airinter-va.org'), '/');

        try {
            $response = $this->verifyArgosSession($issuer, $data['access_token']);
        } catch (\Throwable $exception) {
            // Do not log request exceptions containing bearer credentials.
            return response()->json([
                'error' => ['code' => '502', 'message' => 'Prométhée ne parvient pas à joindre Argos. Réessayez dans quelques secondes.'],
            ], 502);
        }

        if ($response->status() === 401) {
            return response()->json([
                'error' => ['code' => '401', 'message' => 'La session Argos est invalide ou expirée. Reconnectez-vous avec Argos.'],
            ], 401);
        }

        if ($response->status() === 403) {
            return response()->json([
                'error' => ['code' => '403', 'message' => 'Cette session Argos ne possède pas le droit hermes:operate.'],
            ], 403);
        }

        if ($response->status() === 429) {
            return response()->json([
                'error' => ['code' => '429', 'message' => 'Argos limite temporairement les vérifications. Patientez quelques secondes puis réessayez.'],
            ], 429);
        }

        if (!$response->successful()) {
            $argosMessage = trim((string) ($response->json('error_description') ?? $response->json('message') ?? ''));
            return response()->json([
                'error' => [
                    'code' => (string) $response->status(),
                    'message' => $argosMessage !== ''
                        ? 'Argos a refusé la vérification : '.$argosMessage
                        : 'Argos a refusé la vérification de la session (HTTP '.$response->status().').',
                ],
            ], 502);
        }

        $subject = trim((string) $response->json('sub'));
        if ($subject === '') {
            return response()->json([
                'error' => ['code' => '422', 'message' => 'Argos n’a pas renvoyé le sujet OIDC attendu.'],
            ], 422);
        }

        $argosState = mb_strtolower(trim((string) $response->json('state')));
        if (!in_array($argosState, ['active', 'on_leave'], true)) {
            return response()->json([
                'error' => ['code' => '403', 'message' => 'Cette identité Argos ne peut pas actuellement utiliser Hermès.'],
            ], 403);
        }

        // Only Argos' explicit immutable link may identify a pilot.
        $links = collect((array) $response->json('identities', []))
            ->filter(fn ($identity) => is_array($identity)
                && ($identity['provider'] ?? null) === 'promethee')->values();
        if ($links->count() !== 1 || !is_scalar($links[0]['id'] ?? null)
            || !ctype_digit((string) $links[0]['id'])) {
            return response()->json([
                'error' => ['code' => '403', 'message' => 'Une identité Prométhée unique et valide est requise.'],
            ], 403);
        }

        $user = User::query()->find($links[0]['id']);
        if (!$user) {
            return response()->json([
                'error' => ['code' => '403', 'message' => 'Le compte Prométhée lié à cette identité Argos est introuvable.'],
            ], 403);
        }
        if (filled($user->argos_subject) && !hash_equals((string) $user->argos_subject, $subject)) {
            return response()->json([
                'error' => ['code' => '403', 'message' => 'Le sujet Argos ne correspond pas au compte pilote.'],
            ], 403);
        }

        if ($user === null || !in_array($user->state, [UserState::ACTIVE, UserState::ON_LEAVE], true)) {
            return response()->json([
                'error' => ['code' => '403', 'message' => 'Aucun compte pilote Prométhée actif ne correspond à cette identité Argos.'],
            ], 403);
        }

        // Only project network identifiers when the authoritative field is present.
        $profile = $response->json('pilot_profile');
        if (is_array($profile)) {
            foreach (['vatsim_id', 'ivao_id'] as $field) {
                if (array_key_exists($field, $profile)) {
                    $value = $profile[$field];
                    $user->{$field} = is_scalar($value) && preg_match('/^[0-9]{1,32}$/D', trim((string) $value))
                        ? trim((string) $value) : null;
                }
            }
            $user->save();
        }

        return $this->issueSession($user, 'argos', $subject, $data['access_token']);
    }

    private function verifyArgosSession(string $issuer, string $accessToken): \Illuminate\Http\Client\Response
    {
        // Do not downgrade to a legacy endpoint which may not enforce scope.
        return Http::acceptJson()
            ->withToken($accessToken)
            ->withOptions(['allow_redirects' => false])
            ->connectTimeout(3)
            ->timeout(8)
            ->get($issuer.'/api/v1/hermes/session');
    }

    private function issueSession(User $user, string $authProvider = 'promethee', ?string $identitySubject = null, ?string $upstreamToken = null): JsonResponse
    {
        $expiresAt = now()->addHours(12);
        $plainToken = bin2hex(random_bytes(32));

        DB::table('acars_access_tokens')->where('user_id', $user->id)->whereNull('revoked_at')
            ->where('expires_at', '<=', now())->delete();

        $row = [
            'user_id'      => $user->id,
            'token_hash'   => hash('sha256', $plainToken),
            'expires_at'   => $expiresAt,
            'last_used_at' => now(),
            'created_at'   => now(),
            'updated_at'   => now(),
        ];

        // Keep rolling deployments safe: new application code may briefly run
        // before the migration has reached every node.
        if (Schema::hasColumn('acars_access_tokens', 'auth_provider')) {
            $row['auth_provider'] = $authProvider;
        }
        if (Schema::hasColumn('acars_access_tokens', 'identity_subject')) {
            $row['identity_subject'] = $identitySubject;
        }

        if ($authProvider === 'argos') {
            \Illuminate\Support\Facades\Cache::put(
                'argos:acars:'.$row['token_hash'],
                \Illuminate\Support\Facades\Crypt::encryptString($upstreamToken),
                $expiresAt
            );
        }

        DB::table('acars_access_tokens')->insert($row);

        return response()->json(['data' => [
            'access_token' => $plainToken,
            'token_type'   => 'Bearer',
            'expires_at'   => $expiresAt->toIso8601String(),
            'auth_provider'=> $authProvider,
        ]]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $token = trim((string) preg_replace('/^Bearer\\s+/i', '', (string) $request->header('Authorization')));
        if ($token !== '') {
            \Illuminate\Support\Facades\Cache::forget('argos:acars:'.hash('sha256', $token));
            DB::table('acars_access_tokens')->where('token_hash', hash('sha256', $token))->update([
                'revoked_at'  => now(),
                'updated_at'  => now(),
            ]);
        }

        return response()->json(['data' => ['revoked' => true]]);
    }

    private function findUser(string $login, UserService $userSvc): ?User
    {
        if (str_contains($login, '@')) {
            // Some installations use a case-sensitive database collation while
            // e-mail addresses must be accepted case-insensitively by ACARS.
            return User::whereRaw('LOWER(email) = ?', [mb_strtolower($login)])->first();
        }

        try {
            return $userSvc->findUserByPilotId($login);
        } catch (PilotIdNotFound) {
            return null;
        }
    }
}
