<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A facility's own selling price for a product, in place of the catalog's (whole naira). */
class FacilityProductPrice extends Model
{
    protected $fillable = ['facility_id', 'product_id', 'price', 'updated_by'];

    protected function casts(): array
    {
        return [
            'price' => 'integer',
        ];
    }
}
