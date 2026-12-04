<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    use HasFactory;

    /**
     * payments.is_cod is the report column map's "cash in hand" copy. The
     * migration backfilled the rows that existed then; mirror it on every
     * write so a new COD order is not reported as gateway money.
     */
    public function setPaymentMethodAttribute($value): void
    {
        $this->attributes['payment_method'] = $value;
        $this->attributes['is_cod'] = is_string($value)
            && strcasecmp(trim($value), 'Cash On Delivery') === 0;
    }
}
