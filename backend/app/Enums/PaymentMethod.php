<?php

namespace App\Enums;

/** How a point-of-sale customer paid. The app records it; it takes no money itself. */
enum PaymentMethod: string
{
    case Cash = 'cash';
    /** A card on the facility's own POS terminal. */
    case Card = 'card';
    case Transfer = 'transfer';

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'Cash',
            self::Card => 'Card (POS terminal)',
            self::Transfer => 'Bank transfer',
        };
    }
}
