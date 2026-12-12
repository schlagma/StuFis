<?php

namespace App\Services\Auth;

use SocialiteProviders\OpenIDConnect\Provider;

/**
 * Always merges the userinfo claims into the id_token claims. The base provider only asks the
 * userinfo endpoint if the id_token has no email, but many IdPs only put custom claims
 * (committees, iban, ...) there.
 */
class OpenIdConnectProvider extends Provider
{
    #[\Override]
    public function user()
    {
        if ($this->user) {
            return $this->user;
        }

        $user = parent::user();

        if (is_string($user->token) && $user->token !== '') {
            $user->setRaw($this->mergeUserInfoClaims($user->getRaw(), $this->getUserByToken($user->token)));
        }

        return $user;
    }
}
