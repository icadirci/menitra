<?php

declare(strict_types=1);

namespace Tests\Feature\Desktop;

use App\Enums\DesktopDeviceRole;
use App\Enums\TenantStatus;
use App\Models\DesktopDevice;
use App\Models\Location;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\Desktop\DesktopPairingService;
use App\Services\Subscription\FeatureGate;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsMenus;
use Tests\TestCase;

/**
 * AuthenticateDesktopDevice and /api/desktop/v1/session
 * (docs/architecture/desktop-api.md).
 */
class DesktopApiAuthTest extends TestCase
{
    use BuildsMenus, RefreshDatabase;

    private const string SESSION = 'http://localhost/api/desktop/v1/session';

    private Tenant $tenant;

    private Location $moda;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->subscribedTenant('konak', ['desktop_pos' => 1]);
        $this->moda = $this->location($this->tenant, 'moda', true);
    }

    /**
     * Pairs a device of $tenant's branch and returns its token.
     */
    private function token(?Tenant $tenant = null, ?Location $location = null): string
    {
        $tenant ??= $this->tenant;
        $location ??= $this->moda;

        $code = $this->inTenant($tenant, fn (): string => app(DesktopPairingService::class)->createCode($location, DesktopDeviceRole::Pos, 'Kasa 1', null));
        app(FeatureGate::class)->flush();

        return $this->postJson('http://localhost/api/desktop/v1/pair', ['code' => $code])->assertCreated()->json('token');
    }

    private function sessionRequest(?string $token, string $method = 'get'): TestResponse
    {
        $headers = $token === null ? [] : ['Authorization' => 'Bearer '.$token];

        return $this->json(strtoupper($method), self::SESSION, [], $headers);
    }

    public function test_a_paired_device_reads_its_session(): void
    {
        $token = $this->token();

        $this->sessionRequest($token)
            ->assertOk()
            ->assertJsonPath('tenant.slug', 'konak')
            ->assertJsonPath('location.id', $this->moda->getKey())
            ->assertJsonPath('device.role', 'pos')
            ->assertJsonPath('plan.desktop_pos', true)
            ->assertJsonStructure(['device' => ['id', 'name', 'role'], 'tenant' => ['name', 'slug', 'currency', 'locale'], 'location' => ['id', 'name', 'timezone'], 'plan', 'server_time'])
            ->assertJsonMissingPath('token');
    }

    public function test_missing_malformed_and_unknown_tokens_are_unauthenticated(): void
    {
        foreach ([null, 'garbage', 'mdt_'.str_repeat('a', 48)] as $token) {
            $this->sessionRequest($token)->assertUnauthorized()->assertJsonPath('error', 'unauthenticated');
        }
    }

    public function test_a_revoked_device_is_refused_immediately(): void
    {
        $token = $this->token();

        $this->sessionRequest($token, 'delete')->assertNoContent();

        $this->sessionRequest($token)->assertUnauthorized();
        $this->assertNotNull(DesktopDevice::withoutTenantScope()->sole()->revoked_at);
    }

    public function test_a_suspended_tenant_is_refused_and_no_context_is_set(): void
    {
        $token = $this->token();
        $this->tenant->forceFill(['status' => TenantStatus::Suspended])->save();

        $this->sessionRequest($token)->assertForbidden()->assertJsonPath('error', 'tenant_unavailable');
        $this->assertFalse(app(TenantContext::class)->check());
    }

    public function test_a_deleted_tenant_is_unauthenticated(): void
    {
        $token = $this->token();
        $this->tenant->delete();

        $this->sessionRequest($token)->assertUnauthorized();
    }

    public function test_a_deleted_branch_is_refused(): void
    {
        $token = $this->token();
        $this->inTenant($this->tenant, fn () => $this->moda->delete());

        $this->sessionRequest($token)->assertForbidden()->assertJsonPath('error', 'location_unavailable');
    }

    public function test_session_and_unpairing_work_after_the_plan_lapsed(): void
    {
        $token = $this->token();

        $this->inTenant($this->tenant, fn () => Subscription::query()->update(['ended_at' => now()]));
        app(FeatureGate::class)->flush();

        $this->sessionRequest($token)->assertOk()->assertJsonPath('plan.desktop_pos', false);
        $this->sessionRequest($token, 'delete')->assertNoContent();
    }

    public function test_a_device_only_ever_sees_its_own_tenant(): void
    {
        $other = $this->subscribedTenant('baska', ['desktop_pos' => 1]);
        $otherBranch = $this->location($other, 'x', true);

        $mine = $this->token();
        $theirs = $this->token($other, $otherBranch);

        $this->sessionRequest($mine)->assertJsonPath('tenant.slug', 'konak')->assertJsonPath('location.id', $this->moda->getKey());
        $this->sessionRequest($theirs)->assertJsonPath('tenant.slug', 'baska')->assertJsonPath('location.id', $otherBranch->getKey());

        // Unpairing one device never touches the other tenant's.
        $this->sessionRequest($mine, 'delete')->assertNoContent();
        $this->sessionRequest($theirs)->assertOk();
    }

    public function test_last_seen_and_version_are_recorded(): void
    {
        $token = $this->token();
        $this->travel(5)->minutes();

        $this->getJson(self::SESSION, ['Authorization' => 'Bearer '.$token, 'X-Menitra-Desktop' => '0.2.0'])->assertOk();

        $device = DesktopDevice::withoutTenantScope()->sole();
        $this->assertSame('0.2.0', $device->app_version);
        $this->assertTrue($device->last_seen_at->isSameMinute(now()));

        // A malformed version header is ignored.
        $this->travel(5)->minutes();
        $this->getJson(self::SESSION, ['Authorization' => 'Bearer '.$token, 'X-Menitra-Desktop' => '<script>'])->assertOk();
        $this->assertSame('0.2.0', $device->fresh()->app_version);
    }

    public function test_no_session_cookie_is_ever_set(): void
    {
        $response = $this->sessionRequest($this->token())->assertOk();

        $this->assertEmpty($response->headers->getCookies());
    }

    public function test_unknown_api_paths_answer_json(): void
    {
        $this->get('http://localhost/api/desktop/v1/nope')->assertNotFound()->assertHeader('Content-Type', 'application/json');
    }
}
