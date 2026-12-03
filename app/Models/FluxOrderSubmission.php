<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['id', 'user_id', 'tenant_id', 'payload', 'flux_order_id', 'flux_order_number', 'completed_at'])]
class FluxOrderSubmission extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'tenant_id' => 'integer',
            'payload' => 'array',
            'flux_order_id' => 'integer',
            'completed_at' => 'datetime',
        ];
    }
}
