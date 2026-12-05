<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\DesktopDeviceRole;
use App\Enums\StaffNotificationType;
use App\Exceptions\CrossTenantWriteException;
use App\Jobs\SendStaffPush;
use App\Models\DesktopDevice;
use App\Models\Location;
use App\Models\LocationTable;
use App\Models\QrCode;
use App\Models\StaffNotification;
use App\Models\Tenant;
use App\Services\Desktop\DesktopDeviceService;
use App\Services\Locations\LocationTableService;
use App\Services\Notifications\StaffNotificationService;
use App\Services\WaiterCalls\TableToken;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Desktop\Concerns\PairsDesktopDevices;
use Tests\Support\BuildsMenus;
use Tests\TestCase;

/**
 * Push to phones, phase N3 (docs/architecture/notifications.md): token
 * registration and FCM HTTP v1 sends, against a faked Google.
 */
class StaffPushTest extends TestCase
{
    use BuildsMenus, PairsDesktopDevices, RefreshDatabase;

    private const string API = 'http://localhost/api/desktop/v1/push-token';

    private const string FCM = 'https://fcm.googleapis.com/v1/projects/menitra-test/messages:send';

    private Tenant $tenant;

    private Location $moda;

    private LocationTable $table;

    private QrCode $code;

    private string $publicKey = '';

    private string $credentialsPath = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->subscribedTenant('konak', ['waiter_call' => 1, 'desktop_pos' => 1]);
        $this->tenant->forceFill(['waiter_calls_enabled' => true])->save();
        $this->moda = $this->location($this->tenant, 'moda', true);
        $this->menu($this->tenant, 'menu', [$this->moda]);

        $this->table = $this->inTenant($this->tenant, fn (): LocationTable => app(LocationTableService::class)->create($this->moda, ['name' => 'Masa 5']));
        $this->code = $this->inTenant($this->tenant, fn (): QrCode => $this->table->qrCode()->sole());
    }

    protected function tearDown(): void
    {
        if ($this->credentialsPath !== '' && is_file($this->credentialsPath)) {
            unlink($this->credentialsPath);
        }

        parent::tearDown();
    }

    private function configureFirebase(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privateKey);
        $this->publicKey = openssl_pkey_get_details($key)['key'];

        $this->credentialsPath = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($this->credentialsPath, json_encode([
            'type' => 'service_account',
            'client_email' => 'push@menitra-test.iam.gserviceaccount.com',
            'private_key' => $privateKey,
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ]));

        config(['services.firebase.project_id' => 'menitra-test', 'services.firebase.credentials' => $this->credentialsPath]);
    }

    /**
     * @param  array<string, mixed>  $tokenErrors  device token => FCM error body
     */
    private function fakeGoogle(array $tokenErrors = []): void
    {
        Http::fake(function (Request $request) use ($tokenErrors) {
            if ($request->url() === 'https://oauth2.googleapis.com/token') {
                return Http::response(['access_token' => 'ya29.test', 'expires_in' => 3599]);
            }

            $error = $tokenErrors[$request['message']['token'] ?? ''] ?? null;

            return $error === null ? Http::response(['name' => 'projects/menitra-test/messages/1']) : Http::response($error, $error['error']['code']);
        });
    }

    private function phone(DesktopDeviceRole $role = DesktopDeviceRole::Waiter, ?Location $location = null, ?string $pushToken = null): string
    {
        $device = $this->pairDevice($this->tenant, $location ?? $this->moda, $role);

        if ($pushToken !== null) {
            $this->register($device, $pushToken)->assertNoContent();
        }

        return $device;
    }

    private function register(string $device, string $token, string $platform = 'android'): TestResponse
    {
        return $this->putJson(self::API, ['token' => $token, 'platform' => $platform], ['Authorization' => 'Bearer '.$device]);
    }

    private function fcmToken(string $name): string
    {
        return $name.':APA91b'.str_repeat('x', 40);
    }

    /**
     * @return list<string> device tokens FCM was asked to send to
     */
    private function sentTo(): array
    {
        return Http::recorded(fn (Request $request): bool => $request->url() === self::FCM)
            ->map(fn (array $pair): string => $pair[0]['message']['token'])
            ->sort()->values()->all();
    }

    private function guestCall(string $reason = 'waiter'): void
    {
        $this->postJson('http://localhost/m/konak/waiter-calls', ['token' => app(TableToken::class)->issue($this->code->code), 'reason' => $reason])->assertStatus(202);
    }

    private function storedToken(string $name): ?string
    {
        return $this->inTenant($this->tenant, fn () => DesktopDevice::query()->where('push_token', $this->fcmToken($name))->value('public_id'));
    }

    public function test_a_phone_registers_replaces_and_removes_its_token(): void
    {
        $phone = $this->phone();

        $this->register($phone, $this->fcmToken('a'), 'ios')->assertNoContent();
        $device = $this->inTenant($this->tenant, fn () => DesktopDevice::query()->sole());
        $this->assertSame($this->fcmToken('a'), $device->push_token);
        $this->assertSame('ios', $device->push_platform);
        $this->assertArrayNotHasKey('push_token', $device->toArray());

        $this->register($phone, $this->fcmToken('b'))->assertNoContent();
        $this->assertNull($this->storedToken('a'));
        $this->assertNotNull($this->storedToken('b'));

        $this->deleteJson(self::API, [], ['Authorization' => 'Bearer '.$phone])->assertNoContent();
        $this->assertNull($this->storedToken('b'));
    }

    public function test_invalid_tokens_kitchen_displays_and_unknown_devices_are_refused(): void
    {
        $phone = $this->phone();

        foreach (['short', str_repeat('x', 40).' spaces', str_repeat('x', 4097)] as $token) {
            $this->register($phone, $token)->assertStatus(422);
        }
        $this->register($phone, $this->fcmToken('a'), 'windows')->assertStatus(422);

        $kitchen = $this->phone(DesktopDeviceRole::Kitchen);
        $this->register($kitchen, $this->fcmToken('k'))->assertForbidden()->assertJsonPath('error', 'device_forbidden');

        $this->putJson(self::API, ['token' => $this->fcmToken('a'), 'platform' => 'android'])->assertUnauthorized();
    }

    public function test_a_reinstalled_phone_takes_its_token_away_from_its_old_device_row_of_any_business(): void
    {
        $this->phone(pushToken: $this->fcmToken('same'));

        app(TenantContext::class)->clear();
        $other = $this->subscribedTenant('baska', ['desktop_pos' => 1]);
        $new = $this->pairDevice($other, $this->location($other, 'merkez', true), DesktopDeviceRole::Waiter);
        $this->register($new, $this->fcmToken('same'))->assertNoContent();

        $this->assertNull($this->storedToken('same'), 'The old business keeps no copy of the token.');
        $this->assertSame(1, $this->inTenant($other, fn () => DesktopDevice::query()->whereNotNull('push_token')->count()));
    }

    public function test_revoking_a_device_forgets_its_token(): void
    {
        $phone = $this->phone(pushToken: $this->fcmToken('a'));

        $this->deleteJson('http://localhost/api/desktop/v1/session', [], ['Authorization' => 'Bearer '.$phone])->assertNoContent();

        $this->assertNull($this->storedToken('a'));
    }

    public function test_a_guest_call_is_pushed_to_the_waiter_and_till_phones_of_the_branch(): void
    {
        $this->configureFirebase();
        $this->fakeGoogle();

        $this->phone(pushToken: $this->fcmToken('waiter'));
        $this->phone(DesktopDeviceRole::Pos, pushToken: $this->fcmToken('till'));
        $this->phone(); // no token
        $this->phone(location: $this->location($this->tenant, 'cihangir'), pushToken: $this->fcmToken('other-branch'));

        $this->guestCall();
        $this->guestCall('bill');

        $this->assertSame([$this->fcmToken('till'), $this->fcmToken('till'), $this->fcmToken('waiter'), $this->fcmToken('waiter')], $this->sentTo());

        // One OAuth token for every send; a valid RS256 service account JWT.
        $tokenRequests = Http::recorded(fn (Request $request): bool => $request->url() === 'https://oauth2.googleapis.com/token');
        $this->assertCount(1, $tokenRequests);
        [$header, $claims, $signature] = explode('.', $tokenRequests[0][0]['assertion']);
        $decode = fn (string $part): string => base64_decode(strtr($part, '-_', '+/'));
        $this->assertSame(1, openssl_verify("{$header}.{$claims}", $decode($signature), $this->publicKey, OPENSSL_ALGO_SHA256));
        $this->assertSame('https://www.googleapis.com/auth/firebase.messaging', json_decode($decode($claims), true)['scope']);

        $send = Http::recorded(fn (Request $request): bool => $request->url() === self::FCM)->first()[0];
        $this->assertSame('Bearer ya29.test', $send->header('Authorization')[0]);
        $this->assertSame(['title' => 'Masa 5', 'body' => 'Garson çağırıyor'], $send['message']['notification']);
        $this->assertSame('waiter_call', $send['message']['data']['type']);
        $this->assertSame('high', $send['message']['android']['priority']);
        $this->assertSame('staff_calls', $send['message']['android']['notification']['channel_id']);
    }

    public function test_targeted_notifications_are_pushed_to_that_waiter_and_signed_in_managers_only(): void
    {
        $ali = $this->posStaff($this->tenant, ['name' => 'Ali', 'role' => 'waiter', 'location_id' => $this->moda->id]);
        $mert = $this->posStaff($this->tenant, ['name' => 'Mert', 'role' => 'manager', 'location_id' => $this->moda->id]);

        $aliPhone = $this->phone(pushToken: $this->fcmToken('ali'));
        $this->phone(pushToken: $this->fcmToken('idle'));
        $till = $this->phone(DesktopDeviceRole::Pos, pushToken: $this->fcmToken('till'));
        $this->staffToken($aliPhone, $ali);
        $this->staffToken($till, $mert);

        $targets = function (bool $managers) use ($ali): array {
            return $this->inTenant($this->tenant, function () use ($managers, $ali): array {
                $notification = new StaffNotification;
                $notification->forceFill([
                    'location_id' => $this->moda->id,
                    'type' => StaffNotificationType::WaiterCall,
                    'location_table_id' => $this->table->id,
                    'pos_staff_id' => $ali->id,
                    'notify_managers' => $managers,
                    'expires_at' => now()->addMinutes(15),
                ])->save();

                return app(StaffNotificationService::class)->pushTargets($notification)->pluck('push_token')->sort()->values()->all();
            });
        };

        $this->assertSame([$this->fcmToken('ali'), $this->fcmToken('till')], $targets(true));
        $this->assertSame([$this->fcmToken('ali')], $targets(false));
    }

    public function test_dead_tokens_are_forgotten_and_other_failures_only_logged(): void
    {
        $this->configureFirebase();
        $this->fakeGoogle([
            $this->fcmToken('gone') => ['error' => ['code' => 404, 'status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]],
            $this->fcmToken('busy') => ['error' => ['code' => 503, 'status' => 'UNAVAILABLE']],
            $this->fcmToken('bad') => ['error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'details' => [['errorCode' => 'INVALID_ARGUMENT']]]],
        ]);

        foreach (['gone', 'busy', 'bad', 'fine'] as $name) {
            $this->phone(pushToken: $this->fcmToken($name));
        }

        $this->guestCall();

        $this->assertCount(4, $this->sentTo());
        $this->assertNull($this->storedToken('gone'));
        $this->assertNotNull($this->storedToken('busy'));
        $this->assertNotNull($this->storedToken('bad'));
        $this->assertNotNull($this->storedToken('fine'));
    }

    public function test_nothing_is_sent_without_credentials_or_after_expiry(): void
    {
        Http::fake();
        $this->phone(pushToken: $this->fcmToken('a'));

        $this->guestCall();
        Http::assertNothingSent();

        $this->configureFirebase();
        $id = $this->inTenant($this->tenant, fn (): int => (int) StaffNotification::query()->value('id'));
        $this->travel(16)->minutes();

        $this->inTenant($this->tenant, fn () => SendStaffPush::dispatchSync($id));
        Http::assertNothingSent();
    }

    public function test_device_services_never_touch_another_tenants_device(): void
    {
        $this->phone();
        $device = $this->inTenant($this->tenant, fn () => DesktopDevice::query()->sole());

        app(TenantContext::class)->clear();
        $other = $this->subscribedTenant('baska');

        $this->expectException(CrossTenantWriteException::class);
        $this->inTenant($other, fn () => app(DesktopDeviceService::class)->setPushToken($device, $this->fcmToken('x'), 'android'));
    }
}
