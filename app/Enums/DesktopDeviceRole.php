<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a paired Menitra Desktop device is used for
 * (docs/architecture/desktop-api.md). Chosen when the pairing code is
 * created; changing it means pairing again.
 */
enum DesktopDeviceRole: string
{
    /** Cash desk: tables, orders, payments, reports and management. */
    case Pos = 'pos';

    /** Waiter computer: tables and taking orders. */
    case Waiter = 'waiter';

    /** Kitchen display: incoming tickets only. */
    case Kitchen = 'kitchen';

    public function label(): string
    {
        return __("desktop.roles.{$this->value}");
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $role): array => [$role->value => $role->label()])->all();
    }
}
