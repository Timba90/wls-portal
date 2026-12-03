<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['domain_id', 'customer_service_id', 'kind', 'source_label', 'net_cents', 'starts_on', 'ends_before'])]
class FluxBillingMember extends Model
{
    use Auditable;

    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(CustomerService::class, 'customer_service_id');
    }

    protected function casts(): array
    {
        return ['net_cents' => 'integer', 'starts_on' => 'immutable_date', 'ends_before' => 'immutable_date'];
    }
}
