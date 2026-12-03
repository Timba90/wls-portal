<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['flux_billing_plan_id', 'run_date', 'run_key', 'mode', 'snapshot', 'flux_order_id', 'flux_order_number', 'flux_schedule_id', 'completed_at', 'error'])]
class FluxBillingRun extends Model
{
    use HasUuids;

    protected function casts(): array
    {
        return ['run_date' => 'immutable_date', 'snapshot' => 'array', 'completed_at' => 'immutable_datetime'];
    }
}
