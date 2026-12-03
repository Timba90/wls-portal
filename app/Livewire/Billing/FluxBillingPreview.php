<?php

namespace App\Livewire\Billing;

use App\Actions\Flux\PreviewFluxBilling;
use App\Enums\CustomerStatus;
use App\Models\Customer;
use App\Models\CustomerService;
use App\Models\Domain;
use App\Models\FluxBillingPlan;
use App\Support\Money;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('components.layouts.app')]
#[Title('Flux-Abo-Vorschau')]
class FluxBillingPreview extends Component
{
    #[Url(as: 'abo')]
    public string $planId = '';

    #[Locked]
    public ?int $groupId = null;

    public string $customerId = '';

    public string $cadence = 'monthly';

    public string $annualAnchor = '';

    public string $invoiceTitle = '';

    public string $priceMode = 'sum';

    public string $fixedPrice = '';

    public bool $showMembers = false;

    public string $sourceKind = 'domain';

    public string $sourceId = '';

    public string $memberPrice = '';

    public string $feedback = '';

    public function createPlan(): void
    {
        abort_unless(auth()->check(), 403);
        $data = $this->validate([
            'customerId' => ['required', 'integer', Rule::exists('customers', 'id')->where('status', CustomerStatus::Active->value)],
            'cadence' => ['required', Rule::in(['monthly', 'annual'])],
            'annualAnchor' => ['exclude_unless:cadence,annual', 'required', 'date_format:Y-m-d', 'after:'.FluxBillingPlan::today()->toDateString()],
        ], [], ['customerId' => 'Kunde', 'annualAnchor' => 'Erster Jahrestermin']);

        $plan = FluxBillingPlan::query()->firstOrCreate([
            'customer_id' => (int) $data['customerId'],
            'cadence' => $data['cadence'],
        ], ['annual_anchor' => $data['annualAnchor'] ?? null]);

        $this->choosePlan($plan->id);
        $this->feedback = $plan->wasRecentlyCreated ? 'Abrechnungsplan angelegt.' : 'Der vorhandene Abrechnungsplan wurde geöffnet.';
    }

    public function choosePlan(int $id): void
    {
        abort_unless(auth()->check(), 403);
        $this->planId = (string) $id;
        $this->resetGroup();
        $this->feedback = '';
    }

    public function editGroup(int $id): void
    {
        $group = $this->plan()->groups()->findOrFail($id);
        $this->groupId = $group->id;
        $this->invoiceTitle = $group->invoice_title;
        $this->showMembers = $group->show_members;
        $this->priceMode = $group->fixed_net_cents === null ? 'sum' : 'fixed';
        $this->fixedPrice = $group->fixed_net_cents === null ? '' : Money::fromCents($group->fixed_net_cents)->toInput();
        $this->sourceId = '';
        $this->memberPrice = '';
        $this->resetValidation();
    }

    public function resetGroup(): void
    {
        $this->reset('groupId', 'invoiceTitle', 'showMembers', 'priceMode', 'fixedPrice', 'sourceId', 'memberPrice');
        $this->resetValidation();
    }

    public function saveGroup(): void
    {
        $plan = $this->plan();
        $data = $this->validate([
            'invoiceTitle' => ['required', 'string', 'max:255'],
            'showMembers' => ['required', 'boolean'],
            'priceMode' => ['required', Rule::in(['sum', 'fixed'])],
            'fixedPrice' => ['exclude_unless:priceMode,fixed', 'required', 'regex:/^[0-9]{1,7}(?:[.,][0-9]{1,2})?$/D'],
        ], [], ['invoiceTitle' => 'Rechnungstitel', 'fixedPrice' => 'Pauschale']);

        $attributes = [
            'invoice_title' => trim($data['invoiceTitle']),
            'show_members' => $data['showMembers'],
            'fixed_net_cents' => $data['priceMode'] === 'fixed' ? Money::fromEuroInput($data['fixedPrice'])->cents : null,
        ];
        $group = $this->groupId === null
            ? $plan->groups()->create($attributes)
            : $plan->groups()->findOrFail($this->groupId);
        if (! $group->wasRecentlyCreated) {
            $group->update($attributes);
        }
        $this->editGroup($group->id);
        $this->feedback = 'Sammelposition gespeichert.';
    }

    public function updatedSourceKind(): void
    {
        $this->sourceId = '';
        $this->memberPrice = '';
    }

    public function addMember(PreviewFluxBilling $preview): void
    {
        $plan = $this->plan();
        $group = $plan->groups()->findOrFail($this->groupId);
        $data = $this->validate([
            'sourceKind' => ['required', Rule::in(['domain', 'service'])],
            'sourceId' => ['required', 'integer', 'min:1'],
            'memberPrice' => ['required', 'regex:/^[0-9]{1,7}(?:[.,][0-9]{1,2})?$/D'],
        ], [], ['sourceId' => 'Domain oder Leistung', 'memberPrice' => 'Nettobetrag je Lauf']);
        $preview->add($plan, $group, $data['sourceKind'], (int) $data['sourceId'], Money::fromEuroInput($data['memberPrice'])->cents);
        $this->reset('sourceId', 'memberPrice');
        $this->feedback = 'Die Zuordnung gilt ab dem nächsten regulären Lauf.';
    }

    public function endMember(int $groupId, int $memberId, PreviewFluxBilling $preview): void
    {
        $plan = $this->plan();
        $group = $plan->groups()->findOrFail($groupId);
        $preview->end($plan, $group, $memberId);
        $this->feedback = 'Die Zuordnung endet vor dem nächsten Lauf und bleibt im Verlauf sichtbar.';
    }

    public function render(): View
    {
        $plans = FluxBillingPlan::query()->with('customer')->whereHas('customer')->latest()->get();
        $plan = $plans->first(fn (FluxBillingPlan $item): bool => (string) $item->id === $this->planId);
        $customer = $plan?->customer;
        $selectedGroup = $this->groupId === null ? null : $plan?->groups()->find($this->groupId);

        return view('livewire.billing.flux-billing-preview', [
            'plans' => $plans,
            'selectedGroup' => $selectedGroup,
            'plan' => $plan,
            'result' => $plan ? app(PreviewFluxBilling::class)->forPlan($plan, FluxBillingPlan::today()) : null,
            'customers' => Customer::query()->where('status', CustomerStatus::Active)->orderBy('company_name')->orderBy('last_name')->get(),
            'domains' => $customer === null || $selectedGroup === null || $this->sourceKind !== 'domain'
                ? collect()
                : Domain::query()->where('customer_id', $customer->id)->orderBy('name')->get(),
            'services' => $customer === null || $selectedGroup === null || $this->sourceKind !== 'service'
                ? collect()
                : CustomerService::query()->where('customer_id', $customer->id)->active()->orderBy('name')->get()
                    ->filter(fn (CustomerService $service): bool => $service->countsTowardsRevenue()),
        ]);
    }

    private function plan(): FluxBillingPlan
    {
        abort_unless(auth()->check(), 403);

        return FluxBillingPlan::query()->whereHas('customer', fn ($query) => $query->where('status', CustomerStatus::Active))->findOrFail($this->planId);
    }
}
