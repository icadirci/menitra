<?php

declare(strict_types=1);

namespace App\Http\Requests\Desktop;

use App\Enums\KitchenStation;
use App\Support\VatRate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST / PATCH /api/desktop/v1/categories. On PATCH every field is optional.
 */
class CategoryRequest extends FormRequest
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
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:255'],
            'station' => ['sometimes', Rule::enum(KitchenStation::class)],
            'vat_rate' => ['sometimes', 'integer', Rule::in(VatRate::allowed())],
            'visible' => ['sometimes', 'boolean'],
        ];
    }
}
