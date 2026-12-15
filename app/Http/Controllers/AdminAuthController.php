<?php

namespace App\Http\Controllers;

use App\Services\Auth\AdminOidcAuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Login via the optional second OpenID Connect provider, 404 as long as it is not configured.
 * The logout is shared with AuthController, which picks the provider of the logged-in user.
 */
class AdminAuthController extends AuthController
{
    public function __construct(AdminOidcAuthService $authService)
    {
        abort_unless($authService->isConfigured(), 404);

        parent::__construct($authService);
    }

    #[\Override]
    public function callback(Request $request): RedirectResponse
    {
        return $this->loginFromCallback($request);
    }
}
