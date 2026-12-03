<?php

declare(strict_types=1);

namespace App\Http\Requests\Desktop;

use App\Services\Pos\LocationPosSettingsService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PATCH /api/desktop/v1/pos-settings: receipt details and service charge.
 * The POS menu is chosen on menitra.com only (decided 2026-12-04).
 */
class PosSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'tax_office' => ['sometimes', 'nullable', 'string', 'max:64'],
            'tax_number' => ['sometimes', 'nullable', 'string', 'max:32'],
            'receipt_footer' => ['sometimes', 'nullable', 'string', 'max:200'],
            'service_charge_percent' => ['sometimes', 'integer', 'between:0,'.LocationPosSettingsService::MAX_SERVICE_CHARGE],
        ];
    }
}
