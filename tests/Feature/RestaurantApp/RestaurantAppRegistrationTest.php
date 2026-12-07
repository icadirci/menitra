<?php

declare(strict_types=1);

namespace Tests\Feature\RestaurantApp;

use App\Enums\SubscriptionEventType;
use App\Models\Location;
use App\Models\Plan;
use App\Models\RestaurantAppSetting;
use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsBilling;
use Tests\Support\BuildsMenus;
use Tests\TestCase;

/**
 * The add-on choice from the pricing calculator to the sign-up: URL values
 * are only a hint, the form submits quantities only, and
 * TenantRegistrationService stores the choice with the trial in one
 * transaction.
 */
class RestaurantAppRegistrationTest extends TestCase
{
    use BuildsBilling, BuildsMenus, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Plan::factory()->withLimits(['max_locations' => 1])->create(['code' => config('subscriptions.default_plan')]);
        Plan::factory()->withLimits(['max_locations' => null])->create(['code' => 'multi-branch']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Ayşe Yaman',
            'email' => 'ayse@example.com',
            'password' => 'a-Strong-passw0rd',
            'password_confirmation' => 'a-Strong-passw0rd',
            'business_name' => 'Yaman Kahvesi',
            'slug' => 'yaman-kahvesi',
            'terms' => '1',
        ], $overrides);
    }

    private function tenant(): Tenant
    {
        $tenant = Tenant::query()->where('slug', 'yaman-kahvesi')->sole();
        app(TenantContext::class)->set($tenant);

        return $tenant;
    }

    private function subscription(): Subscription
    {
        $this->tenant();

        return Subscription::query()->with('restaurantApp')->sole();
    }

    public function test_the_calculator_choice_is_shown_on_the_sign_up_form(): void
    {
        $response = $this->get('/register?plan=multi-branch&app=1&branches=3&pos=0&waiter=1&kitchen=2')->assertOk();

        $this->assertSame(['branches' => 3, 'extra_pos' => 0, 'extra_waiter' => 1, 'extra_kitchen' => 2], $response->viewData('appSelection')->toArray());
        $response->assertSee(__('restaurant_app.register.title'))
            ->assertSee('name="restaurant_app[branches]"', false)
            ->assertSee('name="restaurant_app[kitchen]"', false)
            ->assertSee(__('restaurant_app.register.trial_note'));
    }

    public function test_invalid_url_values_are_ignored(): void
    {
        foreach (['app=1&pos=-3', 'app=1&branches=abc', 'app=1&waiter[]=2', 'app=1&kitchen=51', 'branches=2', 'app=yes'] as $query) {
            $this->assertNull($this->get('/register?'.$query)->assertOk()->viewData('appSelection'), $query);
        }
    }

    public function test_more_branches_than_the_plan_allows_are_capped_on_the_form(): void
    {
        $this->assertSame(1, $this->get('/register?app=1&branches=4')->viewData('appSelection')->branches);
        $this->assertSame(1, $this->get('/register?plan=unknown&app=1&branches=4')->viewData('appSelection')->branches);
        $this->assertSame(4, $this->get('/register?plan=multi-branch&app=1&branches=4')->viewData('appSelection')->branches);
    }

    public function test_registration_starts_the_trial_with_the_chosen_add_on(): void
    {
        $this->post('/register', $this->payload([
            'plan' => 'multi-branch',
            'restaurant_app' => ['enabled' => '1', 'branches' => '2', 'pos' => '0', 'waiter' => '2', 'kitchen' => '1'],
        ]))->assertRedirect('/app');

        $app = $this->subscription()->restaurantApp;
        $this->assertSame(['branches' => 2, 'extra_pos' => 0, 'extra_waiter' => 2, 'extra_kitchen' => 1], $app->selection()->toArray());
        $this->assertSame(RestaurantAppSetting::current()->monthly_amount, $app->first_branch_amount);
        // Only the default branch exists yet; the second is covered once it is created.
        $this->assertSame([Location::query()->sole()->getKey()], $app->locations()->pluck('locations.id')->all());

        $event = SubscriptionEvent::query()->where('type', SubscriptionEventType::RestaurantAppChanged)->sole();
        $this->assertSame('registration', $event->meta['reason']);
    }

    public function test_branches_over_the_plan_limit_are_capped_on_registration(): void
    {
        $this->post('/register', $this->payload(['restaurant_app' => ['enabled' => '1', 'branches' => '3']]))->assertRedirect('/app');

        $this->assertSame(1, $this->subscription()->restaurantApp->branches);
    }

    public function test_an_unchecked_add_on_is_not_stored_and_its_fields_are_not_validated(): void
    {
        $this->post('/register', $this->payload(['restaurant_app' => ['enabled' => '0', 'branches' => '0', 'waiter' => '99']]))
            ->assertSessionHasNoErrors()
            ->assertRedirect('/app');

        $this->assertNull($this->subscription()->restaurantApp);
    }

    public function test_invalid_quantities_are_rejected_and_nothing_is_created(): void
    {
        $this->post('/register', $this->payload(['restaurant_app' => ['enabled' => '1', 'branches' => '1', 'waiter' => '51', 'pos' => '1.5']]))
            ->assertSessionHasErrors(['restaurant_app.waiter', 'restaurant_app.pos']);

        $this->assertSame(0, Tenant::query()->count());
    }

    public function test_amounts_in_the_form_are_ignored(): void
    {
        $this->post('/register', $this->payload(['restaurant_app' => ['enabled' => '1', 'branches' => '1', 'monthly_amount' => '1', 'amount' => '1']]))->assertRedirect('/app');

        $this->assertSame(99_900, $this->subscription()->restaurantApp->first_branch_amount);
    }

    public function test_a_hidden_add_on_is_neither_offered_nor_stored(): void
    {
        RestaurantAppSetting::current()->fill(['is_public' => false])->save();

        $this->get('/register?app=1')->assertOk()->assertDontSee(__('restaurant_app.register.title'));
        $this->post('/register', $this->payload(['restaurant_app' => ['enabled' => '1', 'branches' => '1']]))->assertRedirect('/app');

        $this->assertNull($this->subscription()->restaurantApp);
    }

    public function test_pricing_ctas_carry_the_choice_to_the_sign_up(): void
    {
        $this->pricedPlan('pro', 49_900, 399_200);

        $this->get('/fiyatlar')
            ->assertOk()
            ->assertSee('x-bind:href="registerUrl()"', false)
            ->assertSee("app: '1'", false)
            ->assertSee('app=1', false);
    }
}
