<?php

declare(strict_types=1);

namespace App\Http\Requests\Desktop;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /api/desktop/v1/tables/layout: positions of many tables at once.
 */
class TableLayoutRequest extends FormRequest
{
    public const int MAX_TABLES = 500;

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
            'tables' => ['required', 'array', 'min:1', 'max:'.self::MAX_TABLES],
            'tables.*.id' => ['required', 'integer'],
            'tables.*.x' => ['required', 'integer', 'between:0,10000'],
            'tables.*.y' => ['required', 'integer', 'between:0,10000'],
            'tables.*.width' => ['sometimes', 'nullable', 'integer', 'between:40,1000'],
            'tables.*.area_id' => ['sometimes', 'nullable', 'integer'],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function positions(): array
    {
        return array_map(function (array $row): array {
            $position = ['id' => $row['id'], 'pos_x' => $row['x'], 'pos_y' => $row['y']];

            if (array_key_exists('width', $row)) {
                $position['pos_width'] = $row['width'];
            }
            if (array_key_exists('area_id', $row)) {
                $position['location_area_id'] = $row['area_id'];
            }

            return $position;
        }, array_values($this->validated('tables')));
    }
}
