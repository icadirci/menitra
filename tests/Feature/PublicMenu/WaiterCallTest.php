<?php

declare(strict_types=1);

namespace Tests\Feature\PublicMenu;

use App\Enums\WaiterCallReason;
use App\Models\Location;
use App\Models\LocationTable;
use App\Models\Plan;
use App\Models\QrCode;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\WaiterCall;
use App\Services\Locations\LocationTableService;
use App\Services\Subscription\FeatureGate;
use App\Services\WaiterCalls\TableToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsMenus;
use Tests\TestCase;

/**
 * Waiter calls, guest side (docs/architecture/notifications.md, phase N1):
 * the table token in the QR redirect and POST /waiter-calls.
 */
class WaiterCallTest extends TestCase
{
    use BuildsMenus, RefreshDatabase;

    private const string PATH = 'http://localhost/m/konak';

    private Tenant $tenant;

    private Location $moda;

    private LocationTable $table;

    private QrCode $code;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->subscribedTenant('konak', ['waiter_call' => 1]);
        $this->tenant->forceFill(['waiter_calls_enabled' => true])->save();
        $this->moda = $this->location($this->tenant, 'moda', true);
        $this->menu($this->tenant, 'menu', [$this->moda]);

        $this->table = $this->inTenant($this->tenant, fn (): LocationTable => app(LocationTableService::class)->create($this->moda, ['name' => 'Masa 5']));
        $this->code = $this->inTenant($this->tenant, fn (): QrCode => $this->table->qrCode()->sole());
    }

    private function token(?int $now = null): string
    {
        return app(TableToken::class)->issue($this->code->code, $now);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function sendCall(array $body, string $base = self::PATH): TestResponse
    {
        return $this->postJson($base.'/waiter-calls', $body);
    }

    /**
     * @return list<array{location_id: int, location_table_id: int, reason: string}>
     */
    private function calls(?Tenant $tenant = null): array
    {
        return $this->inTenant($tenant ?? $this->tenant, fn (): array => WaiterCall::query()->orderBy('id')->get()
            ->map(fn (WaiterCall $call): array => [
                'location_id' => (int) $call->location_id,
                'location_table_id' => (int) $call->location_table_id,
                'reason' => $call->reason->value,
            ])->all());
    }

    private function dropFeature(): void
    {
        $plan = Plan::factory()->withLimits(['max_locations' => 10, 'max_tables' => 10, 'waiter_call' => 0])->create();
        Subscription::withoutTenantScope()->where('tenant_id', $this->tenant->id)->sole()->forceFill(['plan_id' => $plan->id])->save();
        app(FeatureGate::class)->flush();
        Cache::flush();
    }

    public function test_a_table_code_redirects_with_a_table_token_in_the_fragment(): void
    {
        $location = $this->get('http://localhost/q/'.$this->code->code)->assertStatus(302)->headers->get('Location');

        $this->assertMatchesRegularExpression('~^http://konak\.localhost/moda#t=([0-9A-Z]{10}\.[0-9]{10}\.[0-9A-Za-z_-]{22})$~', (string) $location);
        $this->assertSame($this->code->code, app(TableToken::class)->verify(explode('#t=', (string) $location)[1]));
    }

    public function test_branch_codes_and_tenants_without_active_calls_get_no_token(): void
    {
        $branchCode = $this->inTenant($this->tenant, fn () => $this->moda->qrCodes()->create());
        $this->assertStringNotContainsString('#t=', (string) $this->get('http://localhost/q/'.$branchCode->code)->headers->get('Location'));

        // Switch off.
        $this->tenant->forceFill(['waiter_calls_enabled' => false])->save();
        $this->assertSame('http://konak.localhost/moda', $this->get('http://localhost/q/'.$this->code->code)->headers->get('Location'));

        // Switch on, but the plan lost the feature.
        $this->tenant->forceFill(['waiter_calls_enabled' => true])->save();
        $this->dropFeature();
        $this->assertSame('http://konak.localhost/moda', $this->get('http://localhost/q/'.$this->code->code)->headers->get('Location'));
    }

    public function test_a_guest_calls_a_waiter_and_asks_for_the_bill_on_both_url_forms(): void
    {
        $this->sendCall(['token' => $this->token(), 'reason' => 'waiter'])
            ->assertStatus(202)
            ->assertExactJson(['status' => 'sent'])
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertCookieMissing((string) config('session.cookie'));

        $this->sendCall(['token' => $this->token(), 'reason' => 'bill'], 'http://konak.localhost')->assertStatus(202);

        $expected = ['location_id' => (int) $this->moda->id, 'location_table_id' => (int) $this->table->id];
        $this->assertSame([$expected + ['reason' => 'waiter'], $expected + ['reason' => 'bill']], $this->calls());
    }

    public function test_a_repeated_call_inside_the_window_is_answered_but_recorded_once(): void
    {
        $this->sendCall(['token' => $this->token(), 'reason' => 'waiter'])->assertStatus(202);
        $this->sendCall(['token' => $this->token(), 'reason' => 'waiter'])->assertStatus(202);
        $this->assertCount(1, $this->calls());

        $this->travel((int) config('waiter_calls.repeat_window') + 1)->seconds();
        $this->sendCall(['token' => $this->token(), 'reason' => 'waiter'])->assertStatus(202);
        $this->assertCount(2, $this->calls());
    }

    public function test_tampered_expired_and_unusable_tokens_are_refused(): void
    {
        $valid = $this->token();
        $invalid = [
            'tampered signature' => substr($valid, 0, -1).(str_ends_with($valid, 'A') ? 'B' : 'A'),
            'tampered expiry' => preg_replace('/\.([0-9]{10})\./', '.9999999999.', $valid),
            'expired' => $this->token(time() - (int) config('waiter_calls.token_ttl') - 1),
            'garbage' => 'not-a-token',
        ];

        foreach ($invalid as $case => $token) {
            $this->sendCall(['token' => $token, 'reason' => 'waiter'])
                ->assertStatus(422)
                ->assertExactJson(['error' => 'table_token_invalid'], $case);
        }

        // A deactivated code or an inactive branch: the guest has to scan again.
        $this->inTenant($this->tenant, fn () => $this->code->update(['is_active' => false]));
        $this->sendCall(['token' => $valid, 'reason' => 'waiter'])->assertStatus(422);

        $this->inTenant($this->tenant, function (): void {
            $this->code->update(['is_active' => true]);
            $this->moda->update(['is_active' => false]);
        });
        $this->sendCall(['token' => $valid, 'reason' => 'waiter'])->assertStatus(422);

        $this->assertSame([], $this->calls());
    }

    public function test_a_token_is_useless_on_another_tenants_url(): void
    {
        $other = $this->subscribedTenant('baska', ['waiter_call' => 1]);
        $other->forceFill(['waiter_calls_enabled' => true])->save();
        $this->location($other, 'merkez', true);

        $this->sendCall(['token' => $this->token(), 'reason' => 'waiter'], 'http://localhost/m/baska')
            ->assertStatus(422)
            ->assertExactJson(['error' => 'table_token_invalid']);

        $this->assertSame([], $this->calls());
        $this->assertSame([], $this->calls($other));
    }

    public function test_calls_are_refused_while_not_offered(): void
    {
        $this->tenant->forceFill(['waiter_calls_enabled' => false])->save();
        $this->sendCall(['token' => $this->token(), 'reason' => 'waiter'])->assertNotFound();

        $this->tenant->forceFill(['waiter_calls_enabled' => true])->save();
        $this->dropFeature();
        $this->sendCall(['token' => $this->token(), 'reason' => 'waiter'])->assertNotFound();

        $this->assertSame([], $this->calls());
    }

    public function test_suspended_tenants_take_no_calls(): void
    {
        $this->tenant->forceFill(['status' => 'suspended'])->save();

        $this->sendCall(['token' => $this->token(), 'reason' => 'waiter'])->assertNotFound();
        $this->assertSame([], $this->calls());
    }

    public function test_invalid_input_gets_a_json_error_without_a_session(): void
    {
        // A plain form post (no Accept: application/json) must not need a session either.
        $this->post(self::PATH.'/waiter-calls', ['token' => $this->token(), 'reason' => 'dessert'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');

        $this->sendCall(['reason' => WaiterCallReason::Waiter->value])->assertStatus(422)->assertJsonValidationErrors('token');
        $this->assertSame([], $this->calls());
    }

    public function test_calls_are_rate_limited_per_ip(): void
    {
        $limit = (int) config('waiter_calls.rate_limit');

        for ($i = 0; $i < $limit; $i++) {
            $this->sendCall(['token' => 'x', 'reason' => 'waiter'])->assertStatus(422);
        }

        $this->sendCall(['token' => $this->token(), 'reason' => 'waiter'])->assertStatus(429);
    }

    public function test_menu_pages_carry_the_button_for_every_guest_and_stay_cacheable(): void
    {
        $response = $this->get(self::PATH.'/moda/menu')->assertOk();

        $response->assertSee('x-data="waiterCall(', false)
            ->assertSee(__('menu.waiter_call.call'))
            ->assertDontSee($this->code->code);
        $this->assertStringContainsString('public', (string) $response->headers->get('Cache-Control'));
    }
}
