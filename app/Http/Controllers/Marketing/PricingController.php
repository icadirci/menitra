<?php

declare(strict_types=1);

namespace App\Http\Controllers\Marketing;

use App\Enums\FaqPlacement;
use App\Http\Controllers\Controller;
use App\Services\Marketing\MarketingContent;
use App\Services\Marketing\PricingPlan;
use Illuminate\Contracts\View\View;

class PricingController extends Controller
{
    public function __invoke(MarketingContent $content): View
    {
        $plans = $content->plans();
        $app = $content->restaurantApp();

        return view('marketing.pricing', [
            'plans' => $plans,
            'comparison' => $content->comparison($plans),
            'yearlySaving' => $content->yearlySaving($plans),
            'faqs' => $content->faqs(FaqPlacement::Pricing),
            'restaurantApp' => $app,
            // Display-only input of the restaurant app calculator (amounts in minor units); billing is server-side later.
            'calculator' => $app && $plans->isNotEmpty() ? [
                'plans' => $plans->map(fn (PricingPlan $plan): array => $plan->toCalculator())->values()->all(),
                'rates' => $app->calculatorAmounts(),
                'currency' => $app->monthly->currency,
                'defaultPlan' => ($plans->firstWhere('featured', true) ?? $plans->first())->code,
            ] : null,
        ]);
    }
}
