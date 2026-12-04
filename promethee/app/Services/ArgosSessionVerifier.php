<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class ArgosSessionVerifier
{
    public function verify(string $accessToken, bool $hermes = true): Response
    {
        $issuer = rtrim((string) config('services.airinter_id.issuer'), '/');
        if (parse_url($issuer, PHP_URL_SCHEME) !== 'https') {
            throw new \RuntimeException('Argos requires HTTPS.');
        }

        return Http::acceptJson()
            ->withToken($accessToken)
            ->withOptions(['allow_redirects' => false])
            ->connectTimeout(3)
            ->timeout(8)
            ->get($issuer.($hermes ? '/api/v1/hermes/session' : '/api/v1/me'));
    }

    public function matches(array $profile, string $subject, string $pilotId): bool
    {
        if (!is_string($profile['sub'] ?? null) || !hash_equals($subject, $profile['sub'])
            || !in_array($profile['state'] ?? null, ['active', 'on_leave'], true)) {
            return false;
        }

        $links = collect((array) ($profile['identities'] ?? []))
            ->filter(fn ($identity) => is_array($identity)
                && ($identity['provider'] ?? null) === 'promethee')->values();

        return $links->count() === 1
            && is_scalar($links[0]['id'] ?? null)
            && hash_equals($pilotId, (string) $links[0]['id']);
    }

    public function synchronizeNetworkProfile(\App\Models\User $user, array $profile): void
    {
        $network = $profile['pilot_profile'] ?? null;
        if (!is_array($network)) {
            return;
        }

        foreach (['vatsim_id', 'ivao_id'] as $field) {
            if (array_key_exists($field, $network)) {
                $value = $network[$field];
                $user->{$field} = is_scalar($value) && preg_match('/^[0-9]{1,32}$/D', trim((string) $value))
                    ? trim((string) $value) : null;
            }
        }

        if ($user->isDirty()) {
            $user->save();
        }
    }
}
