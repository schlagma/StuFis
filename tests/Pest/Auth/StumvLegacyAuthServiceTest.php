<?php

use App\Services\Auth\AuthService;
use App\Services\Auth\StumvLegacyAuthService;
use App\Services\Auth\StumvLegacyProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Facades\Socialite;
use SocialiteProviders\Manager\OAuth2\User as SocialiteUser;

beforeEach(function (): void {
    config([
        'stufis.realm' => 'demo',
        'services.stumv-legacy.host' => 'https://stumv1.test/',
        'services.stumv-legacy.client_id' => 'client-id',
        'services.stumv-legacy.client_secret' => 'client-secret',
        'services.stumv-legacy.logout_path' => 'logout',
    ]);
    session(['stumv-legacy.access_token' => 'user-token']);
});

/**
 * StumvLegacyAuthService whose socialite driver returns the given StuMV 1 /api/user response
 */
function legacyServiceWithUser(array $apiUser): StumvLegacyAuthService
{
    $socialiteUser = (new SocialiteUser)->setRaw($apiUser)->map([
        'id' => $apiUser['id'], 'nickname' => $apiUser['nickname'], 'name' => $apiUser['name'], 'email' => $apiUser['email'],
    ])->setToken('new-user-token');

    $driver = Mockery::mock(StumvLegacyProvider::class);
    $driver->shouldReceive('user')->andReturn($socialiteUser);

    $service = Mockery::mock(StumvLegacyAuthService::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('driver')->andReturn($driver);

    return $service;
}

/**
 * fakes StuMV 1's my/groups endpoint with the given group DNs
 */
function fakeLegacyGroups(array $dns): void
{
    Http::fake(['stumv1.test/api/my/groups' => Http::response($dns)]);
}

it('maps the StuMV 1 user to a stumv account', function (): void {
    $service = legacyServiceWithUser([
        'id' => 'entry-uuid-1',
        'nickname' => 'jdoe',
        'username' => 'jdoe',
        'name' => 'Jane Doe',
        'email' => 'jane@example.org',
        'picture' => null,
        'iban' => null,
        'address' => json_encode(['street_address' => 'Mainstreet 1', 'postal_code' => '12345', 'locality' => 'Town']),
    ]);

    [$identifiers, $attributes] = $service->userFromCallback(request());

    expect($identifiers)->toBe(['provider_uid' => 'entry-uuid-1', 'provider' => 'stumv'])
        ->and($attributes)->toMatchArray([
            'name' => 'Jane Doe',
            'username' => 'jdoe',
            'email' => 'jane@example.org',
            'address' => "Mainstreet 1\n12345 Town",
        ])
        ->and(session('stumv-legacy.access_token'))->toBe('new-user-token');
});

it('redirects to the StuMV 1 passport authorization with the needed scopes', function (): void {
    // socialite keeps the OAuth state in the session of the request
    request()->setLaravelSession(app('session.store'));
    $url = Socialite::driver(StumvLegacyAuthService::DRIVER)->scopes(['profile', 'committees', 'groups'])->redirect()->getTargetUrl();

    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    expect($url)->toStartWith('https://stumv1.test/oauth/authorize?')
        ->and($query['client_id'])->toBe('client-id')
        ->and($query['scope'])->toBe('profile committees groups');
});

it('reads the committees of the realm with the user token and caches them in the session', function (): void {
    Http::fake(['stumv1.test/api/my/committees/demo' => Http::response(['stura' => 'Studierendenrat'])]);
    $service = new StumvLegacyAuthService;

    expect($service->userCommittees()->all())->toBe(['stura' => 'Studierendenrat'])
        ->and($service->userCommittees()->all())->toBe(['stura' => 'Studierendenrat']);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer user-token'));
});

it('returns no committees and caches nothing if StuMV 1 fails', function (): void {
    Http::fake(['*' => Http::response(status: 500)]);

    expect((new StumvLegacyAuthService)->userCommittees())->toBeEmpty()
        ->and(session()->has('stumv-legacy.committees'))->toBeFalse();
});

it('maps realm groups by cn or full dn and ignores groups of other realms', function (): void {
    config(['services.stumv-legacy.group-mapping' => [
        'login' => true,
        'ref-finanzen' => 'ref-finanzen',
        'ref-finanzen-hv' => 'cn=ref-finanzen-hhv,ou=Groups,ou=demo,ou=Communities,dc=example,dc=de',
        'ref-finanzen-kv' => 'ref-finanzen-kv',
        'admin' => null,
    ]]);
    fakeLegacyGroups([
        'cn=members,ou=demo,ou=Communities,dc=example,dc=de',
        'cn=ref-finanzen,ou=Groups,ou=demo,ou=Communities,dc=example,dc=de',
        'cn=ref-finanzen-hhv,ou=Groups,ou=demo,ou=Communities,dc=example,dc=de',
        // same group name in another realm must not grant anything here
        'cn=ref-finanzen-kv,ou=Groups,ou=other,ou=Communities,dc=example,dc=de',
    ]);

    expect((new StumvLegacyAuthService)->userGroups()->all())->toBe(['login', 'ref-finanzen', 'ref-finanzen-hv']);
});

it('does not let accounts outside the realm log in by default', function (): void {
    config(['services.stumv-legacy.group-mapping' => ['login' => true]]);
    fakeLegacyGroups(['cn=members,ou=other,ou=Communities,dc=example,dc=de']);

    expect((new StumvLegacyAuthService)->userGroups())->toBeEmpty();
});

it('redirects to the StuMV 1 logout after logout', function (): void {
    expect((new StumvLegacyAuthService)->afterLogout()->getTargetUrl())->toBe('https://stumv1.test/logout')
        ->and(session()->has('stumv-legacy.access_token'))->toBeFalse();
});

it('is selected by AUTH_PROVIDER=stumv-legacy', function (): void {
    config(['auth.service' => 'stumv-legacy']);
    app()->forgetInstance(AuthService::class);

    expect(resolve(AuthService::class))->toBeInstanceOf(StumvLegacyAuthService::class);
});
