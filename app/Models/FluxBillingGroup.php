<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['invoice_title', 'show_members', 'fixed_net_cents', 'auto_domain_service_id', 'auto_domain_net_cents'])]
class FluxBillingGroup extends Model
{
    use Auditable;

    public function members(): HasMany
    {
        return $this->hasMany(FluxBillingMember::class)->orderBy('id');
    }

    protected function casts(): array
    {
        return ['show_members' => 'boolean', 'fixed_net_cents' => 'integer', 'auto_domain_net_cents' => 'integer'];
    }
}
