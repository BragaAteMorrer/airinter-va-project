<?php

namespace App\Http\Middleware;

use App\Models\Enums\UserState;
use App\Services\ArgosSessionVerifier;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;

class EnsureArgosWebSession
{
    public function handle(Request $request, Closure $next)
    {
        $context = $request->session()->get('argos_session');
        if (!$context || !Auth::guard('web')->check() || $request->is('logout')) {
            return $next($request);
        }

        $user = Auth::guard('web')->user();
        if (!in_array($user->state, [UserState::ACTIVE, UserState::ON_LEAVE], true)) {
            return $this->invalidate($request);
        }

        try {
            $credential = Crypt::decryptString($context['credential']);
        } catch (\Throwable $exception) {
            return $this->invalidate($request);
        }

        try {
            $verifier = app(ArgosSessionVerifier::class);
            $response = $verifier->verify($credential, false);
        } catch (\Throwable $exception) {
            abort(503, 'Argos temporairement indisponible.');
        }

        if (in_array($response->status(), [401, 403], true)
            || ($response->successful() && !$verifier->matches(
                (array) $response->json(), (string) $context['subject'], (string) $user->id
            ))) {
            return $this->invalidate($request);
        }
        abort_unless($response->successful(), 503, 'Argos temporairement indisponible.');

        $verifier->synchronizeNetworkProfile($user, (array) $response->json());

        return $next($request);
    }

    private function invalidate(Request $request)
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
