<?php

/**
 * Handle the authentication for the API layer
 */

namespace App\Http\Middleware;

use App\Contracts\Middleware;
use App\Models\Enums\UserState;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ApiAuth implements Middleware
{
    /**
     * Handle an incoming request.
     *
     *
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        // A short-lived ACARS bearer token is preferred for the desktop client.
        // Keep the historical API-key flow for existing third-party clients.
        $api_key = $request->header('x-api-key', null);
        $authorization = $request->header('Authorization', '');
        $user = null;
        $authContext = ['provider' => 'api_key', 'sso' => false];

        if (preg_match('/^Bearer(?:\s|$)/i', $authorization)) {
            // Explicit bearer credentials must never fall back to an API key.
            $api_key = null;
            $token = trim(substr($authorization, 6));
            if ($token !== '') {
                $tokenRecord = DB::table('acars_access_tokens')
                    ->where('token_hash', hash('sha256', $token))
                    ->whereNull('revoked_at')
                    ->where('expires_at', '>', now())
                    ->first();

                if ($tokenRecord !== null) {
                    $user = User::find($tokenRecord->user_id);
                    $provider = property_exists($tokenRecord, 'auth_provider') && filled($tokenRecord->auth_provider)
                        ? (string) $tokenRecord->auth_provider
                        : 'promethee';
                    $authContext = [
                        'provider' => $provider,
                        'sso' => $provider === 'argos',
                    ];
                    if (property_exists($tokenRecord, 'identity_subject') && filled($tokenRecord->identity_subject)) {
                        $authContext['identity_subject'] = (string) $tokenRecord->identity_subject;
                    }
                    if ($provider === 'argos') {
                        $encrypted = \Illuminate\Support\Facades\Cache::get('argos:acars:'.$tokenRecord->token_hash);
                        if (!$encrypted || !$user) {
                            return $this->unauthorized('Argos session requires reconnection');
                        }
                        try {
                            $upstream = \Illuminate\Support\Facades\Crypt::decryptString($encrypted);
                            $verifier = app(\App\Services\ArgosSessionVerifier::class);
                            $response = $verifier->verify($upstream);
                        } catch (\Throwable $exception) {
                            return response()->json(['error' => ['code' => '503', 'message' => 'Argos temporarily unavailable']], 503);
                        }
                        if (in_array($response->status(), [401, 403], true)
                            || ($response->successful() && !$verifier->matches((array) $response->json(), (string) $tokenRecord->identity_subject, (string) $user->id))) {
                            DB::table('acars_access_tokens')->where('id', $tokenRecord->id)->update(['revoked_at' => now()]);
                            \Illuminate\Support\Facades\Cache::forget('argos:acars:'.$tokenRecord->token_hash);
                            return $this->unauthorized('Argos session revoked');
                        }
                        if (!$response->successful()) {
                            return response()->json(['error' => ['code' => '503', 'message' => 'Argos temporarily unavailable']], 503);
                        }
                        $verifier->synchronizeNetworkProfile($user, (array) $response->json());
                    }
                    DB::table('acars_access_tokens')->where('id', $tokenRecord->id)->update([
                        'last_used_at' => now(),
                    ]);
                }
            }
        } elseif ($api_key === null && $authorization !== '') {
            // phpVMS historically accepted a raw Authorization header as an API key.
            $api_key = $authorization;
        }

        if ($user === null && $api_key !== null) {
            $user = User::where('api_key', $api_key)->first();
        }

        if ($user === null) {
            return $this->unauthorized('Invalid credentials');
        }

        if ($user->state !== UserState::ACTIVE && $user->state !== UserState::ON_LEAVE) {
            return $this->unauthorized('User is not ACTIVE, please contact an administrator');
        }

        // Set the user to the request
        Auth::setUser($user);
        $request->merge(['user' => $user]);
        $request->setUserResolver(function () use ($user) {
            return $user;
        });
        $request->attributes->set('airinter_auth', $authContext);

        // Force english locale for API
        app()->setLocale('en');

        return $next($request);
    }

    /**
     * Return an unauthorized message
     *
     * @param  mixed                                                                                    $details
     * @return \Illuminate\Contracts\Routing\ResponseFactory|\Symfony\Component\HttpFoundation\Response
     */
    private function unauthorized($details = '')
    {
        return response([
            'error' => [
                'code'      => '401',
                'http_code' => 'Unauthorized',
                'message'   => 'Invalid or missing API key ('.$details.')',
            ],
        ], 401);
    }
}
