<?php

namespace App\Actions\Flux;

use App\Models\Domain;
use App\Models\FluxBillingMember;
use App\Models\FluxBillingPlan;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class AutoAssignBillingDomains
{
    public function __construct(private PreviewFluxBilling $billing) {}

    public function handle(FluxBillingPlan $plan, ?CarbonImmutable $run = null): int
    {
        $added = 0;
        foreach ($plan->groups()->whereNotNull('auto_domain_service_id')->get() as $group) {
            $domains = Domain::query()
                ->where('customer_id', $plan->customer_id)
                ->where('customer_service_id', $group->auto_domain_service_id)
                // Never re-add a manually ended domain. A deliberate reassignment is manual.
                ->whereNotIn('id', FluxBillingMember::query()->whereNotNull('domain_id')->select('domain_id'));

            foreach ($domains->lazyById() as $domain) {
                try {
                    $this->billing->add(
                        $plan, $group, 'domain', $domain->id, $group->auto_domain_net_cents,
                        $run,
                    );
                    $added++;
                } catch (ValidationException) {
                    // Existing manual allocation or service no longer billable.
                }
            }
        }

        return $added;
    }
}
