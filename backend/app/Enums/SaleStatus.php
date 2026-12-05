<?php

namespace App\Enums;

enum SaleStatus: string
{
    case Completed = 'completed';
    /** Cancelled after the fact: kept, with its stock put back on the Stock Card. */
    case Voided = 'voided';
}
