<?php

namespace App\Services\Auth;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Throwable;

/**
 * StuMV as identity provider.
 *
 * Login, groups and logout are plain OIDC against StuMV's realm-bound endpoints
 * ({host}/{realm}/.well-known/openid-configuration). Committees are not part of the claims,
 * they are read from StuMV's Directory API ({host}/api/{realm}/...), which only accepts
 * client-credentials tokens of an API client registered for the same realm - a separate
 * client from the OIDC login client.
 */
class StumvAuthService extends OidcAuthService
{
    public const DRIVER = 'stumv';

    private function realm(): string
    {
        return (string) config('stufis.realm');
    }

    /**
     * Committees of the logged-in user as ou => description. Settings compare against the
     * description (human-readable name).
     */
    #[\Override]
    public function userCommittees(): Collection
    {
        if (Session::has('stumv.committees')) {
            return collect(Session::get('stumv.committees'));
        }

        try {
            // the LDAP uid (preferred_username), the sub is the LDAP entryUUID
            $username = rawurlencode((string) Auth::user()->username);
            $ous = $this->api()->get("{$this->realm()}/users/$username/committees")->throw()->collect();
            $all = $this->committeeNames();
            $committees = $ous->mapWithKeys(fn (string $ou): array => [$ou => $all->get($ou, $ou)]);
        } catch (Throwable $e) {
            // do not break every page if StuMV is unreachable, but do not cache the failure
            report($e);

            return collect();
        }

        Session::put('stumv.committees', $committees->all());

        return $committees;
    }

    /**
     * All committees of the realm as ou => description.
     */
    private function committeeNames(): Collection
    {
        $committees = Cache::remember('stumv.all-committees.'.$this->realm(), now()->addMinutes(10),
            fn () => $this->api()->get("{$this->realm()}/committees")->throw()->collect()
                ->mapWithKeys(fn (array $committee): array => [
                    $committee['ou'] => $committee['description'] ?? $committee['ou'],
                ])->all()
        );

        return collect($committees);
    }

    /**
     * The groups claim carries plain group cns, a configured LDAP DN
     * (cn=ref-finanzen,ou=Groups,...) of older setups is reduced to its cn.
     */
    #[\Override]
    public function groupMapping(): Collection
    {
        return parent::groupMapping()
            ->map(fn ($group) => is_string($group) && Str::startsWith(Str::lower($group), 'cn=')
                ? Str::of($group)->after('=')->before(',')->toString()
                : $group
            );
    }

    private function api(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) $this->config('host'), '/').'/api/')
            ->withToken($this->apiToken())
            ->acceptJson();
    }

    /**
     * Client-credentials token of the StuMV API client, shared by all users of this instance.
     */
    private function apiToken(): string
    {
        $cacheKey = 'stumv.api-token.'.$this->realm();

        if ($token = Cache::get($cacheKey)) {
            return $token;
        }

        $tokenUrl = rtrim((string) $this->config('base_url'), '/').'/oauth/token';
        $response = Http::asForm()
            ->acceptJson()
            ->post($tokenUrl, [
                'grant_type' => 'client_credentials',
                'client_id' => $this->config('api.client_id'),
                'client_secret' => $this->config('api.client_secret'),
                'scope' => 'committees users',
            ])->throw();

        $token = (string) $response->json('access_token');
        // renew a minute early so no request runs into an expiring token
        $ttl = max((int) $response->json('expires_in', 3600) - 60, 60);
        Cache::put($cacheKey, $token, $ttl);

        return $token;
    }
}
