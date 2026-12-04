<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['customer_id', 'cadence', 'annual_anchor', 'flux_settings'])]
class FluxBillingPlan extends Model
{
    use Auditable;

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::today('Europe/Berlin');
    }

    public function nextRun(CarbonImmutable $today): CarbonImmutable
    {
        if ($this->cadence === 'monthly') {
            $end = $today->endOfMonth()->startOfDay();

            return $end->greaterThan($today) ? $end : $today->addDay()->endOfMonth()->startOfDay();
        }

        $anchor = CarbonImmutable::parse($this->annual_anchor->toDateString(), $today->getTimezone());
        if ($anchor->greaterThan($today)) {
            return $anchor;
        }
        $years = $today->year - $anchor->year;
        $candidate = $anchor->addYearsNoOverflow($years);

        return $candidate->greaterThan($today) ? $candidate : $anchor->addYearsNoOverflow($years + 1);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function groups(): HasMany
    {
        return $this->hasMany(FluxBillingGroup::class)->orderBy('id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(FluxBillingRun::class)->latest();
    }

    protected function casts(): array
    {
        return ['annual_anchor' => 'immutable_date', 'customer_id' => 'integer', 'flux_settings' => 'array'];
    }
}
