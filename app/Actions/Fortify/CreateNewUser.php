<?php

declare(strict_types=1);

namespace App\Actions\Fortify;

use App\Models\User;
use App\Services\Tenancy\TenantRegistrationService;
use App\Support\Billing\RestaurantAppSelection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;

/**
 * Validates public registration input and delegates to
 * TenantRegistrationService. Only the listed fields are read, so extra input
 * (e.g. platform_role, tenant_id) is ignored. The terms checkbox is required.
 */
class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules;

    public function __construct(private readonly TenantRegistrationService $registration) {}

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function create(array $input): User
    {
        $input['slug'] = Str::lower(trim((string) ($input['slug'] ?? '')))
            ?: Str::slug((string) ($input['business_name'] ?? ''));

        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class)],
            'password' => $this->passwordRules(),
            'business_name' => ['required', 'string', 'max:120'],
            'slug' => [
                'required',
                'string',
                'min:3',
                'max:40',
                'regex:/^[a-z0-9](-?[a-z0-9])*$/',
                Rule::notIn(config('tenancy.reserved_slugs')),
                Rule::unique('tenants', 'slug'),
                // Former slugs stay reserved for their tenant (TenantSlugService).
                Rule::unique('tenant_slug_redirects', 'slug'),
            ],
            // A hint only: TenantRegistrationService falls back to the default plan.
            'plan' => ['nullable', 'string', 'max:64'],
            // "trial" (default) or "pay": only where RegisteredResponse sends the user next.
            'start' => ['nullable', 'in:trial,pay'],
            // Restaurant app add-on: quantities only (TenantRegistrationService caps the
            // branches at the plan's limit and ignores it while the add-on isn't offered).
            'restaurant_app' => ['nullable', 'array'],
            'restaurant_app.enabled' => ['nullable', 'boolean'],
            'restaurant_app.branches' => ['exclude_unless:restaurant_app.enabled,1', 'nullable', 'integer', 'between:1,'.RestaurantAppSelection::MAX_QUANTITY],
            'restaurant_app.pos' => ['exclude_unless:restaurant_app.enabled,1', 'nullable', 'integer', 'between:0,'.RestaurantAppSelection::MAX_QUANTITY],
            'restaurant_app.waiter' => ['exclude_unless:restaurant_app.enabled,1', 'nullable', 'integer', 'between:0,'.RestaurantAppSelection::MAX_QUANTITY],
            'restaurant_app.kitchen' => ['exclude_unless:restaurant_app.enabled,1', 'nullable', 'integer', 'between:0,'.RestaurantAppSelection::MAX_QUANTITY],
            // Recorded by TenantRegistrationService (users.terms_accepted_at / terms_version).
            'terms' => ['accepted'],
        ], [
            'slug.regex' => __('auth.register.slug_format'),
            'slug.not_in' => __('auth.register.slug_reserved'),
            'terms.accepted' => __('auth.terms.required'),
        ], [
            'name' => __('auth.fields.name'),
            'email' => __('auth.fields.email'),
            'password' => __('auth.fields.password'),
            'business_name' => __('auth.fields.business_name'),
            'slug' => __('auth.fields.slug'),
            'restaurant_app.branches' => __('restaurant_app.register.branches'),
            'restaurant_app.pos' => __('restaurant_app.register.extra_pos'),
            'restaurant_app.waiter' => __('restaurant_app.register.extra_waiter'),
            'restaurant_app.kitchen' => __('restaurant_app.register.extra_kitchen'),
        ])->validate();

        $app = $data['restaurant_app'] ?? [];
        $restaurantApp = filter_var($app['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN)
            ? RestaurantAppSelection::make((int) ($app['branches'] ?? 1), (int) ($app['pos'] ?? 0), (int) ($app['waiter'] ?? 0), (int) ($app['kitchen'] ?? 0))
            : null;

        return $this->registration->register(
            name: $data['name'],
            email: Str::lower($data['email']),
            password: $data['password'],
            businessName: $data['business_name'],
            slug: $data['slug'],
            // New businesses always start in the platform default (tr); they can
            // enable and switch locales later. Independent of the UI language.
            locale: config('locales.default'),
            planCode: $data['plan'] ?? null,
            restaurantApp: $restaurantApp,
        );
    }
}
