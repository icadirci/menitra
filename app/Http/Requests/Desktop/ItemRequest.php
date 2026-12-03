<?php

declare(strict_types=1);

namespace App\Http\Requests\Desktop;

use App\Services\Desktop\DesktopMenuWriter;
use App\Support\VatRate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/desktop/v1/items and PUT /items/{id} (the whole item: name,
 * price in kuruş, VAT override, variants). Prices are integers in kuruş.
 */
class ItemRequest extends FormRequest
{
    public const int MAX_PRICE = 100_000_000;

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
            'category_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:255'],
            'price' => ['present', 'nullable', 'integer', 'between:0,'.self::MAX_PRICE],
            'vat_rate' => ['sometimes', 'nullable', 'integer', Rule::in(VatRate::allowed())],
            'visible' => ['sometimes', 'boolean'],
            'variants' => ['sometimes', 'array', 'max:'.DesktopMenuWriter::MAX_VARIANTS],
            'variants.*.id' => ['sometimes', 'nullable', 'string', 'max:32'],
            'variants.*.name' => ['required', 'string', 'max:255'],
            'variants.*.price' => ['required', 'integer', 'between:0,'.self::MAX_PRICE],
            'variants.*.default' => ['sometimes', 'boolean'],
        ];
    }
}
