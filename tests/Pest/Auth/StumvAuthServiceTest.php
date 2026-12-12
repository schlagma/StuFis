<?php

use App\Models\User;
use App\Services\Auth\StumvAuthService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    config([
        'stufis.realm' => 'demo',
        'services.stumv.host' => 'https://stumv.test/',
        'services.stumv.base_url' => 'https://stumv.test/demo',
        'services.stumv.api.client_id' => 'api-id',
        'services.stumv.api.client_secret' => 'api-secret',
    ]);
    Cache::flush();
});

function fakeStumvApi(): void
{
    Http::fake([
        'stumv.test/demo/oauth/token' => Http::response(['access_token' => 'api-token', 'expires_in' => 3600]),
        'stumv.test/api/demo/committees' => Http::response([
            ['ou' => 'stura', 'description' => 'Studierendenrat'],
            ['ou' => 'fsr-inf', 'description' => 'FSR Informatik'],
        ]),
        'stumv.test/api/demo/users/*/committees' => Http::response(['stura', 'unknown']),
    ]);
}

it('fetches the committees of a person from the StuMV directory api', function (): void {
    fakeStumvApi();
    $this->actingAs(user());

    $committees = (new StumvAuthService)->userCommittees();

    expect($committees->all())->toBe(['stura' => 'Studierendenrat', 'unknown' => 'unknown']);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://stumv.test/api/demo/users/'.rawurlencode(user()->username).'/committees'
        && $request->hasHeader('Authorization', 'Bearer api-token'));
});

it('requests the api token via client credentials and caches it', function (): void {
    fakeStumvApi();
    $this->actingAs(user());
    $service = new StumvAuthService;

    $service->userCommittees();
    session()->forget('stumv.committees');
    Cache::forget('stumv.all-committees.demo');
    $service->userCommittees();

    // 1 token + 2 x (user committees + all committees)
    Http::assertSentCount(5);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://stumv.test/demo/oauth/token'
        && $request['grant_type'] === 'client_credentials'
        && $request['client_id'] === 'api-id'
        && $request['scope'] === 'committees users');
});

it('destroys all sessions of a StuMV user on back-channel logout without sid', function (): void {
    $user = User::factory()->create(['provider' => 'stumv', 'provider_uid' => 'entry-uuid-1']);
    DB::table('sessions')->insert(['id' => 'device-a', 'user_id' => $user->id, 'payload' => base64_encode('x'), 'last_activity' => 1700000000]);

    $service = Mockery::mock(StumvAuthService::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('verifyBackChannelLogoutToken')->andReturn(['sid' => null, 'sub' => 'entry-uuid-1']);

    expect($service->backChannelLogout()->getStatusCode())->toBe(200)
        ->and(DB::table('sessions')->where('id', 'device-a')->exists())->toBeFalse();
});

it('returns no committees and caches nothing if StuMV fails', function (): void {
    Http::fake(['*' => Http::response(status: 500)]);
    $this->actingAs(user());

    expect((new StumvAuthService)->userCommittees())->toBeEmpty()
        ->and(session()->has('stumv.committees'))->toBeFalse();
});

it('maps group dns of the legacy configuration to their cn', function (): void {
    config(['services.stumv.group-mapping' => [
        'login' => true,
        'ref-finanzen' => 'cn=ref-finanzen,ou=Groups,ou=demo,ou=Communities,dc=example,dc=de',
        'ref-finanzen-hv' => 'ref-finanzen-hhv',
        'admin' => null,
    ]]);
    session(['oidc.groups-raw' => ['ref-finanzen', 'something-else']]);

    expect((new StumvAuthService)->userGroups()->all())->toBe(['login', 'ref-finanzen']);
});
