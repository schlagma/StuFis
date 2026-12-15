<?php

use App\Models\Legacy\Expense;
use App\Models\Project;
use App\Models\User;
use App\Services\Auth\AdminOidcAuthService;
use App\Services\Auth\AuthService;
use App\Services\Auth\LocalAuthService;
use App\Services\Auth\OpenIdConnectProvider;
use forms\projekte\auslagen\AuslagenHandler2;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Mockery\MockInterface;
use SocialiteProviders\Manager\OAuth2\User as SocialiteUser;

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    config([
        'services.oidc-admin.base_url' => 'https://stumv.test/admin',
        'services.oidc-admin.client_id' => 'admin-client',
        'services.oidc-admin.client_secret' => 'secret',
        'services.oidc-admin.realm' => 'admin',
        'services.oidc-admin.post_logout_redirect' => null,
        'services.oidc-admin.group-mapping' => ['login' => true, 'ref-finanzen' => null, 'admin' => 'stufis-admins'],
    ]);
});

function mockAdminOidcDriver(): MockInterface
{
    $driver = Mockery::mock(OpenIdConnectProvider::class);
    Socialite::shouldReceive('driver')->with('oidc-admin')->andReturn($driver);

    return $driver;
}

/**
 * @param  array<string, mixed>  $claims
 */
function adminOidcUser(array $claims = []): SocialiteUser
{
    $claims += [
        'sub' => 'admin-uuid',
        'sid' => 'admin-session',
        'preferred_username' => 'user',
        'name' => 'Super Admin',
        'email' => 'admin@example.org',
        'groups' => ['stufis-admins'],
    ];

    return (new SocialiteUser)->setRaw($claims)
        ->map(['id' => $claims['sub'], 'name' => $claims['name'], 'email' => $claims['email']])
        ->setAccessTokenResponseBody(['id_token' => 'admin-id-token']);
}

it('is not available without configuration', function (): void {
    config(['services.oidc-admin.client_id' => null]);

    $this->get(route('login.admin'))->assertNotFound();
    $this->get(route('login.admin.callback'))->assertNotFound();
    $this->post(route('logout.admin.backchannel'), ['logout_token' => 'x'])->assertNotFound();
});

it('builds a socialite driver with its own callback url', function (): void {
    expect(Socialite::driver('oidc-admin'))->toBeInstanceOf(OpenIdConnectProvider::class)
        ->and(config('services.oidc-admin.redirect'))->toEndWith('/auth/admin/callback')
        ->and(config('services.oidc.redirect'))->toEndWith('/auth/callback');
});

it('redirects to the second provider', function (): void {
    mockAdminOidcDriver()->shouldReceive('redirect')->once()
        ->andReturn(new RedirectResponse('https://stumv.test/admin/oauth/authorize'));

    $this->get(route('login.admin'))->assertRedirect('https://stumv.test/admin/oauth/authorize');
});

it('logs in with an account and groups of the second provider', function (): void {
    mockAdminOidcDriver()->shouldReceive('user')->once()->andReturn(adminOidcUser());

    $this->get(route('login.admin.callback'))->assertRedirect(route('home'));

    $account = User::where(['provider' => 'oidc-admin', 'provider_uid' => 'admin-uuid'])->sole();
    $this->assertAuthenticatedAs($account);

    // not the equally named user of the main provider
    expect($account->username)->toBe('user')
        ->and($account->realm)->toBe('admin')
        ->and($account->id)->not->toBe(user()->id)
        ->and($account->getGroups()->all())->toBe(['login', 'admin']);
});

it('does not let anybody in without a group mapping', function (): void {
    config(['services.oidc-admin.group-mapping' => ['login' => null, 'admin' => null]]);
    $account = User::factory()->create(['provider' => 'oidc-admin']);

    $this->actingAs($account)->withSession(['oidc.groups-raw' => ['login', 'admin']])
        ->get(route('home'))->assertUnauthorized();
});

it('does not mistake an equally named person of the other realm for the creator of an expense', function (): void {
    $project = Project::factory()->by(budgetManager())->create(['org' => 'Other Committee']);
    $expense = Expense::factory()->create([
        'projekt_id' => $project->id,
        'created' => '2024-01-01 00:00:00;user;Demo User',
        'creator_id' => user()->id,
    ]);
    $namesake = User::factory()->create(['provider' => 'oidc-admin', 'username' => 'user', 'realm' => 'admin']);
    config(['services.oidc-admin.group-mapping' => ['login' => true]]);
    $delete = fn () => $this->withSession(['_token' => 'known-token'])
        ->post(route('legacy.expenses.delete', $expense->id), ['nonce' => 'known-token']);
    $isOwner = fn (): bool => new AuslagenHandler2(['pid' => $project->id, 'aid' => $expense->id, 'action' => 'view'])->isOwner();

    $this->actingAs($namesake);
    expect($isOwner())->toBeFalse();
    $delete()->assertForbidden();

    $this->actingAs(user());
    expect($isOwner())->toBeTrue();
    $delete()->assertRedirect();
    $this->assertDatabaseMissing('auslagen', ['id' => $expense->id]);
});

it('picks the auth service of the logged-in user', function (): void {
    expect(resolve(AuthService::class))->toBeInstanceOf(LocalAuthService::class);

    $this->actingAs(User::factory()->create(['provider' => 'oidc-admin']));
    expect(resolve(AuthService::class))->toBeInstanceOf(AdminOidcAuthService::class);

    $this->actingAs(user());
    expect(resolve(AuthService::class))->toBeInstanceOf(LocalAuthService::class);
});

it('logs out at the second provider', function (): void {
    config(['services.oidc-admin.logout_confirm' => false]);
    mockAdminOidcDriver()->shouldReceive('logout')->once()
        ->with('admin-id-token', route('login.admin'))
        ->andReturn(new RedirectResponse('https://stumv.test/admin/logout'));

    $this->actingAs(User::factory()->create(['provider' => 'oidc-admin']))
        ->withSession(['oidc.id_token' => 'admin-id-token'])
        ->get(route('logout'))
        ->assertRedirect('https://stumv.test/admin/logout');

    $this->assertGuest();
});

it('only ends sessions of its own accounts on back-channel logout by sub', function (): void {
    $sessions = collect(['oidc-admin', 'stumv'])->each(fn (string $provider) => DB::table('sessions')->insert([
        'id' => "session-$provider",
        'user_id' => User::factory()->create(['provider' => $provider, 'provider_uid' => 'same-sub'])->id,
        'payload' => base64_encode('x'),
        'last_activity' => 1700000000,
    ]));
    mockAdminOidcDriver()->shouldReceive('verifyLogoutToken')->once()->with('the-token')->andReturn(['sub' => 'same-sub']);

    $this->post(route('logout.admin.backchannel'), ['logout_token' => 'the-token'])->assertOk();

    expect(DB::table('sessions')->whereIn('id', $sessions->map(fn (string $provider): string => "session-$provider"))->pluck('id')->all())
        ->toBe(['session-stumv']);
});

it('restarts the login at the second provider if the oauth state is lost', function (): void {
    mockAdminOidcDriver()->shouldReceive('user')->andThrow(new InvalidStateException);

    $this->get(route('login.admin.callback'))->assertRedirect(route('login.admin'));
});
