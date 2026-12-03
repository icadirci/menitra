<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Validation\ValidationException;

/**
 * VAT (KDV) rates in percent. The allowed rates are config desktop.vat_rates
 * (Turkey: 1, 10, 20 — food and soft drinks 10, alcohol 20). A category has
 * a rate (default desktop.default_vat_rate); an item may override it
 * (null = the category's). Prices are VAT-inclusive.
 */
final class VatRate
{
    /**
     * @return list<int>
     */
    public static function allowed(): array
    {
        return array_values(array_map('intval', (array) config('desktop.vat_rates')));
    }

    public static function default(): int
    {
        return (int) config('desktop.default_vat_rate');
    }

    /**
     * @return array<int, string> rate => "%10"
     */
    public static function options(): array
    {
        return collect(self::allowed())->mapWithKeys(fn (int $rate): array => [$rate => '%'.$rate])->all();
    }

    /**
     * @throws ValidationException
     */
    public static function validate(mixed $value, string $field = 'vat_rate', bool $nullable = false): ?int
    {
        if ($nullable && ($value === null || $value === '')) {
            return null;
        }

        $rate = filter_var($value, FILTER_VALIDATE_INT);

        if ($rate === false || ! in_array($rate, self::allowed(), true)) {
            throw ValidationException::withMessages([$field => __('desktop.errors.vat_rate', ['rates' => implode(', ', self::allowed())])]);
        }

        return $rate;
    }
}
