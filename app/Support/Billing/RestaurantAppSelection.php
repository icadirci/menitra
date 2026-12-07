<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Enums\DesktopDeviceRole;
use Illuminate\Validation\ValidationException;

/**
 * How much of the restaurant app add-on a business takes: branches plus
 * extra devices beyond what each branch includes. Quantities only; amounts
 * always come from RestaurantAppRates on the server.
 */
final readonly class RestaurantAppSelection
{
    public const int MAX_QUANTITY = 50;

    private function __construct(
        public int $branches,
        public int $extraPos = 0,
        public int $extraWaiter = 0,
        public int $extraKitchen = 0,
    ) {}

    /**
     * Strict: for forms (registration, /app). $maxBranches is the plan's
     * max_locations (null = unlimited).
     *
     * @throws ValidationException
     */
    public static function make(mixed $branches, mixed $extraPos = 0, mixed $extraWaiter = 0, mixed $extraKitchen = 0, ?int $maxBranches = null): self
    {
        $values = [
            'branches' => self::integer($branches),
            'extra_pos' => self::integer($extraPos),
            'extra_waiter' => self::integer($extraWaiter),
            'extra_kitchen' => self::integer($extraKitchen),
        ];
        $errors = [];

        foreach ($values as $key => $value) {
            $min = $key === 'branches' ? 1 : 0;

            if ($value === null || $value < $min || $value > self::MAX_QUANTITY) {
                $errors["restaurant_app.{$key}"] = __('restaurant_app.errors.quantity', ['min' => $min, 'max' => self::MAX_QUANTITY]);
            }
        }

        if (! isset($errors['restaurant_app.branches']) && $maxBranches !== null && $values['branches'] > $maxBranches) {
            $errors['restaurant_app.branches'] = __('restaurant_app.errors.branches_over_plan', ['max' => $maxBranches]);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return new self($values['branches'], $values['extra_pos'], $values['extra_waiter'], $values['extra_kitchen']);
    }

    /**
     * Lenient: visitor input from a URL (?app=1&branches=…&pos=…&waiter=…&kitchen=…).
     * Null when the add-on isn't asked for or anything is invalid; the branch
     * count is capped at $maxBranches.
     *
     * @param  array<string, mixed>  $query
     */
    public static function fromQuery(array $query, ?int $maxBranches = null): ?self
    {
        if (($query['app'] ?? null) !== '1') {
            return null;
        }

        $branches = self::integer($query['branches'] ?? 1);

        if ($branches !== null && $maxBranches !== null) {
            $branches = min($branches, max(1, $maxBranches));
        }

        try {
            return self::make($branches, $query['pos'] ?? 0, $query['waiter'] ?? 0, $query['kitchen'] ?? 0);
        } catch (ValidationException) {
            return null;
        }
    }

    public function extra(DesktopDeviceRole $role): int
    {
        return match ($role) {
            DesktopDeviceRole::Pos => $this->extraPos,
            DesktopDeviceRole::Waiter => $this->extraWaiter,
            DesktopDeviceRole::Kitchen => $this->extraKitchen,
        };
    }

    public function equals(self $other): bool
    {
        return $this->toArray() === $other->toArray();
    }

    /**
     * @return array{branches: int, extra_pos: int, extra_waiter: int, extra_kitchen: int}
     */
    public function toArray(): array
    {
        return [
            'branches' => $this->branches,
            'extra_pos' => $this->extraPos,
            'extra_waiter' => $this->extraWaiter,
            'extra_kitchen' => $this->extraKitchen,
        ];
    }

    /**
     * Whole numbers only ("3", 3); anything else is null.
     */
    private static function integer(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^\d{1,3}$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }
}
