<?php

namespace App\Services\Auth;

use Illuminate\Http\Request;

/**
 * Optional second OpenID Connect provider next to the one chosen by AUTH_PROVIDER, e.g. the admin
 * realm of StuMV. It has its own login, callback and back-channel logout urls (auth/admin/...) and
 * its own group mapping. Accounts are kept apart from those of the main provider.
 */
class AdminOidcAuthService extends OidcAuthService
{
    public const DRIVER = 'oidc-admin';

    public function isConfigured(): bool
    {
        return filled($this->config('base_url')) && filled($this->config('client_id'));
    }

    /**
     * Usernames are only unique within one realm, users.realm keeps equally named persons apart.
     */
    #[\Override]
    public function userFromCallback(Request $request): array
    {
        [$identifiers, $userAttributes] = parent::userFromCallback($request);

        return [$identifiers, [...$userAttributes, 'realm' => $this->config('realm')]];
    }

    #[\Override]
    protected function loginUrl(): string
    {
        return route('login.admin');
    }
}
