<?php

declare(strict_types=1);

namespace Tests\Feature\Desktop;

use App\Enums\DesktopDeviceRole;
use App\Enums\TenantStatus;
use App\Exceptions\CrossTenantWriteException;
use App\Models\DesktopDevice;
use App\Models\DesktopPairingCode;
use App\Models\Location;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Services\Desktop\DesktopPairingService;
use App\Services\Subscription\FeatureGate;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Support\BuildsMenus;
use Tests\TestCase;

/**
 * Pairing codes (/app side) and POST /api/desktop/v1/pair
 * (docs/architecture/desktop-api.md § Device pairing and authentication).
 */
class DesktopPairingTest extends TestCase
{
    use BuildsMenus, RefreshDatabase;

    private const string PAIR = 'http://localhost/api/desktop/v1/pair';

    private Tenant $tenant;

    private Location $moda;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->subscribedTenant('konak', ['desktop_pos' => 1]);
        $this->moda = $this->location($this->tenant, 'moda', true);
    }

    private function code(?Tenant $tenant = null, ?Location $location = null, DesktopDeviceRole $role = DesktopDeviceRole::Pos, string $name = 'Kasa 1'): string
    {
        $tenant ??= $this->tenant;
        $location ??= $this->moda;

        return $this->inTenant($tenant, fn (): string => app(DesktopPairingService::class)->createCode(
            $location,
            $role,
            $name,
            TenantMembership::factory()->for($tenant)->create(),
        ));
    }

    private function pair(string $code, array $headers = []): TestResponse
    {
        return $this->postJson(self::PAIR, ['code' => $code], $headers + ['X-Menitra-Desktop' => '0.1.0']);
    }

    public function test_a_code_pairs_a_device_once_and_returns_a_token(): void
    {
        $code = $this->code(role: DesktopDeviceRole::Kitchen, name: 'Mutfak');

        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}$/', $code);

        $response = $this->pair($code)
            ->assertCreated()
            ->assertJsonPath('device.name', 'Mutfak')
            ->assertJsonPath('device.role', 'kitchen')
            ->assertJsonPath('tenant.slug', 'konak')
            ->assertJsonPath('location.id', $this->moda->getKey())
            ->assertHeader('Cache-Control', 'no-store, private');

        $token = $response->json('token');
        $this->assertMatchesRegularExpression('/^mdt_[A-Za-z0-9]{48}$/', $token);

        $device = DesktopDevice::withoutTenantScope()->sole();
        $this->assertSame($this->tenant->getKey(), $device->tenant_id);
        $this->assertSame('0.1.0', $device->app_version);
        // Only the hash is stored.
        $this->assertSame(hash('sha256', $token), $device->token_hash);
        $this->assertNotContains($token, $device->getAttributes());
        $this->assertSame($device->public_id, $response->json('device.id'));

        // No session or cookie on the API.
        $this->assertEmpty($response->headers->getCookies());

        // Single use.
        $this->pair($code)->assertStatus(422)->assertJsonPath('error', 'invalid_code');
        $this->assertSame(1, DesktopDevice::withoutTenantScope()->count());
    }

    public function test_codes_are_normalised_like_qr_codes(): void
    {
        $code = $this->code();
        $typed = strtolower(str_replace('-', ' ', $code));

        $this->pair($typed)->assertCreated();
    }

    public function test_unusable_codes_all_get_the_same_answer(): void
    {
        $expired = $this->code();
        $this->travel(11)->minutes();

        $suspendedTenant = $this->subscribedTenant('kapali', ['desktop_pos' => 1]);
        $suspended = $this->code($suspendedTenant, $this->location($suspendedTenant, 'x', true));
        $suspendedTenant->forceFill(['status' => TenantStatus::Suspended])->save();

        $deletedBranchCode = $this->code(location: $branch = $this->location($this->tenant, 'cihangir'));
        $this->inTenant($this->tenant, fn () => $branch->delete());

        $answers = [];

        foreach ([$expired, $suspended, $deletedBranchCode, 'ZZZZ-ZZZZ', 'not a code', str_repeat('A', 16)] as $code) {
            $answers[] = $this->pair($code)->assertStatus(422)->json();
        }

        $this->assertCount(1, array_unique(array_map('json_encode', $answers)));
        $this->assertSame('invalid_code', $answers[0]['error']);
        $this->assertSame(0, DesktopDevice::withoutTenantScope()->count());
    }

    public function test_the_code_field_is_required(): void
    {
        $this->postJson(self::PAIR, [])->assertStatus(422)->assertJsonValidationErrors('code');
    }

    public function test_a_subscription_without_the_restaurant_app_cannot_create_codes(): void
    {
        $basic = $this->subscribedTenant('temel');
        $location = $this->location($basic, 'x', true);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(__('desktop.pairing_refused.app_required'));
        $this->code($basic, $location);
    }

    public function test_a_downgrade_between_creating_and_redeeming_is_caught(): void
    {
        $code = $this->code();

        $this->inTenant($this->tenant, fn () => Subscription::query()->update(['ended_at' => now()]));
        app(FeatureGate::class)->flush();

        $this->pair($code)->assertForbidden()->assertJsonPath('error', 'feature_unavailable');
        $this->assertSame(0, DesktopDevice::withoutTenantScope()->count());
        $this->assertNull(DesktopPairingCode::withoutTenantScope()->sole()->used_at);
    }

    public function test_codes_are_created_only_for_a_branch_of_the_current_tenant(): void
    {
        $other = $this->subscribedTenant('baska', ['desktop_pos' => 1]);
        $foreign = $this->location($other, 'x', true);

        $this->expectException(CrossTenantWriteException::class);
        $this->inTenant($this->tenant, fn () => app(DesktopPairingService::class)->createCode($foreign, DesktopDeviceRole::Pos, 'Kasa', null));
    }

    public function test_the_device_name_is_validated(): void
    {
        $this->expectException(ValidationException::class);
        $this->code(name: '   ');
    }

    public function test_pairing_restores_no_context(): void
    {
        $this->pair($this->code())->assertCreated();

        $this->assertFalse(app(TenantContext::class)->check());
    }

    public function test_pairing_is_throttled_per_ip(): void
    {
        config(['desktop.pair_rate_limit' => 3]);

        foreach (range(1, 3) as $ignored) {
            $this->pair('ZZZZ-ZZZZ')->assertStatus(422);
        }

        $this->pair('ZZZZ-ZZZZ')->assertStatus(429);
    }

    public function test_the_api_exists_only_on_the_central_domain(): void
    {
        $this->postJson('http://konak.localhost/api/desktop/v1/pair', ['code' => $this->code()])->assertNotFound();
        $this->assertSame(0, DesktopDevice::withoutTenantScope()->count());
    }
}
