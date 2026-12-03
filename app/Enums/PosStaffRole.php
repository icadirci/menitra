<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Role of a till staff member (pos_staff.role). Permissions are applied by
 * Menitra Desktop (orders, payments, discounts, management); the server
 * additionally requires `manager` for management writes (phase D4).
 */
enum PosStaffRole: string
{
    case Manager = 'manager';
    case Cashier = 'cashier';
    case Waiter = 'waiter';
    case Kitchen = 'kitchen';

    public function label(): string
    {
        return __("desktop.staff_roles.{$this->value}");
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $role): array => [$role->value => $role->label()])->all();
    }
}
