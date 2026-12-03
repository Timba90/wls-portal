<?php

namespace App\Actions\Flux;

use App\Enums\CustomerStatus;
use App\Models\Customer;
use App\Models\CustomerService;
use App\Models\Domain;
use App\Models\FluxBillingGroup;
use App\Models\FluxBillingMember;
use App\Models\FluxBillingPlan;
use App\Models\LexofficeRecurringTemplateItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PreviewFluxBilling
{
    public function add(FluxBillingPlan $plan, FluxBillingGroup $group, string $kind, int $source, int $cents, ?CarbonImmutable $run = null): void
    {
        DB::transaction(function () use ($plan, $group, $kind, $source, $cents, $run): void {
            Customer::query()->where('status', CustomerStatus::Active)->lockForUpdate()->findOrFail($plan->customer_id);
            $plan->groups()->findOrFail($group->id);
            $domain = $kind === 'domain'
                ? Domain::query()->where('customer_id', $plan->customer_id)->lockForUpdate()->find($source)
                : null;
            $service = $kind === 'service'
                ? CustomerService::query()->where('customer_id', $plan->customer_id)->lockForUpdate()->find($source)
                : $domain?->customerService;

            if (($kind === 'domain' && $domain === null) || ($kind === 'service' && $service === null)
                || ($service !== null && ($service->customer_id !== $plan->customer_id || ! $service->countsTowardsRevenue()))) {
                throw ValidationException::withMessages(['sourceId' => 'Bitte eine Domain oder abrechenbare Leistung dieses Kunden wählen.']);
            }

            $start = ($run ?? $plan->nextRun(FluxBillingPlan::today()))->toDateString();
            $existing = FluxBillingMember::query()
                ->where(fn (Builder $q) => $q->whereNull('ends_before')->orWhereDate('ends_before', '>', $start))
                ->where(function (Builder $q) use ($domain, $service): void {
                    if ($domain !== null) {
                        $q->where('domain_id', $domain->id);
                        if ($service !== null) {
                            $q->orWhere(fn (Builder $only) => $only->where('kind', 'service')->where('customer_service_id', $service->id));
                        }
                    } else {
                        $q->where('customer_service_id', $service->id);
                    }
                })->exists();

            if ($existing) {
                throw ValidationException::withMessages(['sourceId' => 'Die Domain oder ihre Leistung ist bereits einem Abrechnungsplan zugeordnet.']);
            }

            $group->members()->create([
                'domain_id' => $domain?->id,
                'customer_service_id' => $service?->id,
                'kind' => $kind,
                'source_label' => $domain?->name ?? $service->name,
                'net_cents' => $cents,
                'starts_on' => $start,
            ]);
        }, 3);
    }

    public function end(FluxBillingPlan $plan, FluxBillingGroup $group, int $memberId): void
    {
        DB::transaction(function () use ($plan, $group, $memberId): void {
            Customer::query()->lockForUpdate()->findOrFail($plan->customer_id);
            $plan->groups()->findOrFail($group->id);
            $member = $group->members()->lockForUpdate()->findOrFail($memberId);
            if ($member->ends_before === null) {
                $member->update(['ends_before' => max(
                    $member->starts_on->toDateString(),
                    $plan->nextRun(FluxBillingPlan::today())->toDateString(),
                )]);
            }
        }, 3);
    }

    public function forPlan(FluxBillingPlan $plan, CarbonImmutable $today, ?CarbonImmutable $scheduledRun = null): array
    {
        $run = $scheduledRun ?? $plan->nextRun($today);
        $runDate = $run->toDateString();
        $plan->loadMissing(['groups.members.domain', 'groups.members.service', 'customer']);
        $activeItems = LexofficeRecurringTemplateItem::query()
            ->whereHas('template', fn (Builder $q) => $q->active()->where(fn (Builder $q) => $q
                ->where('customer_id', $plan->customer_id)->orWhereNull('customer_id')))
            ->get(['id', 'customer_service_id', 'name', 'description']);
        $oldServiceIds = $activeItems->pluck('customer_service_id')->filter()->flip();
        $oldDomains = $activeItems->flatMap(function ($line): array {
            preg_match_all('/(?<![\p{L}\p{N}_.-])(?:[\p{L}\p{N}][\p{L}\p{N}-]*\.)+[\p{L}]{2,24}(?![\p{L}\p{N}_-])/u', mb_strtolower($line->name.' '.$line->description), $matches);

            return array_map(fn (string $name): string => $this->domainKey($name), $matches[0]);
        })->flip();

        $groups = [];
        $invoiceLines = [];
        foreach ($plan->groups as $group) {
            $active = $group->members->filter(fn (FluxBillingMember $member): bool => $member->starts_on->toDateString() <= $runDate
                && ($member->ends_before === null || $member->ends_before->toDateString() > $runDate));
            $blockers = [];
            foreach ($active as $member) {
                $referenceChanges = $member->kind === 'domain'
                    ? $member->domain === null || $member->domain->customer_id !== $plan->customer_id
                        || $member->domain->customer_service_id !== $member->customer_service_id
                    : $member->service === null;

                if ($plan->customer?->status !== CustomerStatus::Active || $referenceChanges
                    || ($member->service !== null && ($member->service->customer_id !== $plan->customer_id || ! $member->service->countsTowardsRevenue()))) {
                    $blockers[$member->id] = 'Kunde, Domain oder Leistung hat sich geändert oder ist nicht mehr abrechenbar.';
                } elseif ($oldServiceIds->has($member->customer_service_id)
                    || ($member->kind === 'domain' && $oldDomains->has($this->domainKey($member->source_label)))) {
                    $blockers[$member->id] = 'In einer aktiven Lexoffice-Serienrechnung gefunden.';
                }
            }

            $netCents = $group->fixed_net_cents ?? $active->sum('net_cents');
            $groups[] = ['group' => $group, 'active' => $active, 'blockers' => $blockers];
            if ($active->isNotEmpty() && $blockers === []) {
                $invoiceLines[] = [
                    'group_id' => $group->id,
                    'title' => $group->invoice_title,
                    'net_cents' => $netCents,
                    'details' => $group->show_members ? $active->pluck('source_label')->values()->all() : [],
                ];
            }
        }

        return [
            'run' => $run,
            'groups' => $groups,
            'invoice_lines' => $invoiceLines,
            'total_net_cents' => array_sum(array_column($invoiceLines, 'net_cents')),
        ];
    }

    private function domainKey(string $name): string
    {
        return preg_replace('/^www\./', '', Domain::normalizeName($name));
    }
}
