<?php

namespace App\Livewire\Billing;

use App\Actions\Flux\AutoAssignBillingDomains;
use App\Actions\Flux\PreviewFluxBilling;
use App\Actions\Flux\TransferFluxBillingRun;
use App\Enums\CustomerStatus;
use App\Models\Customer;
use App\Models\CustomerService;
use App\Models\Domain;
use App\Models\FluxBillingPlan;
use App\Support\Flux\FluxClient;
use App\Support\Flux\FluxException;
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

    public string $fluxAddressId = '';

    public string $fluxAddressSearch = '';

    #[Locked]
    public array $fluxAddressChoices = [];

    #[Locked]
    public array $fluxAboChoices = [];

    #[Locked]
    public array $fluxSalesChoices = [];

    #[Locked]
    public array $fluxVatChoices = [];

    public function lookupFluxOptions(FluxClient $flux): void
    {
        $this->plan();
        $this->validate(['fluxAddressSearch' => ['nullable', 'string', 'min:2', 'max:120']]);
        try {
            $subscription = $flux->salesOrderOptions('subscription');
            $this->fluxAboChoices = $subscription['types'];
            $this->fluxVatChoices = $subscription['rates'];
            $this->fluxSalesChoices = $flux->salesOrderOptions()['types'];
            $this->fluxAddressChoices = $this->fluxAddressSearch === '' ? [] : $flux->salesOrderAddresses(trim($this->fluxAddressSearch));
            if ($this->fluxAddressSearch !== '' && $this->fluxAddressChoices === []) {
                $this->addError('flux', 'Keine passende aktive Rechnungsadresse gefunden.');
            }
        } catch (FluxException $e) {
            $this->addError('flux', $e->getMessage());
        }
    }

    public function chooseFluxAddress(int $id): void
    {
        $this->plan();
        abort_unless(collect($this->fluxAddressChoices)->contains(fn ($row) => $row['id'] === $id), 422);
        $this->fluxAddressId = (string) $id;
    }

    public string $fluxAboTypeId = '';

    public string $fluxSalesTypeId = '';

    public string $fluxVatId = '';

    public bool $automatic = false;

    public bool $autoSend = false;

    public string $autoDomainServiceId = '';

    public string $autoDomainPrice = '';

    public function mount(): void
    {
        if (FluxBillingPlan::query()->whereHas('customer', fn ($q) => $q->where('status', CustomerStatus::Active))->whereKey((int) $this->planId)->exists()) {
            $this->loadFluxSettings();
        }
    }

    private function loadFluxSettings(): void
    {
        $settings = $this->plan()->flux_settings ?? [];
        $this->reset('fluxAddressSearch', 'fluxAddressChoices');
        $this->fluxAddressId = (string) ($settings['address_id'] ?? '');
        $this->fluxAboTypeId = (string) ($settings['order_type_id'] ?? '');
        $this->fluxSalesTypeId = (string) ($settings['result_type_id'] ?? '');
        $this->fluxVatId = (string) ($settings['vat_rate_id'] ?? '');
        $this->automatic = $settings['automatic'] ?? false;
        $this->autoSend = $settings['auto_send'] ?? false;
    }

    public function saveFluxSettings(FluxClient $flux): void
    {
        $plan = $this->plan();
        if ($this->automatic && ! config('services.flux.allow_billing_runs')) {
            $this->addError('flux', 'Reguläre Läufe sind serverseitig noch nicht freigegeben.');

            return;
        }
        $data = $this->validate([
            'fluxAddressId' => ['required', 'integer', 'min:1'],
            'fluxAboTypeId' => ['required', 'integer', 'min:1'],
            'fluxSalesTypeId' => ['required_if:automatic,true', 'nullable', 'integer', 'min:1'],
            'fluxVatId' => ['required', 'integer', 'min:1'],
        ]);
        if ($this->autoSend && (! $this->automatic || ! config('services.flux.allow_billing_email'))) {
            $this->addError('flux', 'Der automatische Kundenversand ist auf diesem Portal nicht freigegeben.');

            return;
        }

        try {
            $address = $flux->salesOrderAddress((int) $data['fluxAddressId']);
            $options = $flux->salesOrderOptions('subscription');
            $aboType = (int) $data['fluxAboTypeId'];
            $vat = (int) $data['fluxVatId'];
            $salesType = (int) ($data['fluxSalesTypeId'] ?? 0);
            if (! isset($options['types'][$aboType], $options['rates'][$vat])) {
                throw new FluxException('Bitte aktiven Abo-Typ und gültigen Verkaufssteuersatz in Flux wählen.');
            }
            if ($this->automatic && ($salesType < 1 || ($flux->orderType($salesType)['order_type_enum'] ?? null) !== 'order')) {
                throw new FluxException('Bitte einen aktiven Verkaufsauftragstyp für den regulären Folgelauf wählen.');
            }
            $flux->validateSalesOrderTax(['contact_id' => $address['contact_id'], 'positions' => [['vat_rate_id' => $vat]]]);
            $plan->update(['flux_settings' => [
                'tenant_id' => $flux->tenantId(),
                'address_id' => $address['id'],
                'address_name' => $address['name'],
                'contact_id' => $address['contact_id'],
                'order_type_id' => $aboType,
                'result_type_id' => $salesType ?: null,
                'currency_id' => $options['currency_id'],
                'vat_rate_id' => $vat,
                'automatic' => $this->automatic,
                'auto_send' => $this->autoSend,
            ]]);
            $this->feedback = 'Flux-Zuordnung zu „'.$address['name'].'“ gespeichert. Noch nichts übertragen.';
        } catch (FluxException $e) {
            $this->addError('flux', $e->getMessage());
        }
    }

    public function refreshDomainAssignments(AutoAssignBillingDomains $assign): void
    {
        $added = $assign->handle($this->plan());
        $this->feedback = $added.' Domains nach den hinterlegten Regeln neu zugeordnet.';
    }

    public function sendTestDraft(TransferFluxBillingRun $transfer): void
    {
        try {
            $run = $transfer->handle($this->plan());
            $this->feedback = 'Nicht terminierter Flux-Testentwurf: '.$run->flux_order_number.'. Keine Rechnung und kein Versand.';
        } catch (FluxException $e) {
            $this->addError('flux', $e->getMessage());
        }
    }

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
        $this->loadFluxSettings();
        $this->feedback = '';
    }

    public function editGroup(int $id): void
    {
        $group = $this->plan()->groups()->findOrFail($id);
        $this->groupId = $group->id;
        $this->invoiceTitle = $group->invoice_title;
        $this->showMembers = $group->show_members;
        $this->autoDomainServiceId = (string) ($group->auto_domain_service_id ?? '');
        $this->autoDomainPrice = $group->auto_domain_net_cents === null ? '' : Money::fromCents($group->auto_domain_net_cents)->toInput();
        $this->priceMode = $group->fixed_net_cents === null ? 'sum' : 'fixed';
        $this->fixedPrice = $group->fixed_net_cents === null ? '' : Money::fromCents($group->fixed_net_cents)->toInput();
        $this->sourceId = '';
        $this->memberPrice = '';
        $this->resetValidation();
    }

    public function resetGroup(): void
    {
        $this->reset('groupId', 'invoiceTitle', 'showMembers', 'priceMode', 'fixedPrice', 'sourceId', 'memberPrice', 'autoDomainServiceId', 'autoDomainPrice');
        $this->resetValidation();
    }

    public function saveGroup(): void
    {
        $plan = $this->plan();
        $data = $this->validate([
            'invoiceTitle' => ['required', 'string', 'max:255'],
            'showMembers' => ['required', 'boolean'],
            'priceMode' => ['required', Rule::in(['sum', 'fixed'])],
            'autoDomainServiceId' => ['nullable', 'integer', Rule::exists('customer_services', 'id')->where('customer_id', $plan->customer_id),
                Rule::unique('flux_billing_groups', 'auto_domain_service_id')->ignore($this->groupId)],
            'autoDomainPrice' => ['required_with:autoDomainServiceId', 'nullable', 'regex:/^[0-9]{1,7}(?:[.,][0-9]{1,2})?$/D'],
            'fixedPrice' => ['exclude_unless:priceMode,fixed', 'required', 'regex:/^[0-9]{1,7}(?:[.,][0-9]{1,2})?$/D'],
        ], [], ['invoiceTitle' => 'Rechnungstitel', 'fixedPrice' => 'Pauschale']);

        $autoService = empty($data['autoDomainServiceId']) ? null : CustomerService::query()->findOrFail((int) $data['autoDomainServiceId']);
        if ($autoService !== null && ! $autoService->countsTowardsRevenue()) {
            $this->addError('autoDomainServiceId', 'Die Regel benötigt eine abrechenbare wiederkehrende Leistung.');

            return;
        }

        $attributes = [
            'auto_domain_service_id' => $autoService?->id,
            'auto_domain_net_cents' => $autoService === null ? null : Money::fromEuroInput($data['autoDomainPrice'])->cents,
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

        $customerOptions = Customer::query()->where('status', CustomerStatus::Active)
            ->get(['id', 'type', 'company_name', 'academic_title', 'first_name', 'last_name'])
            ->map(fn (Customer $customer): array => ['label' => trim($customer->displayName()), 'value' => (string) $customer->id])
            ->filter(fn (array $option): bool => $option['label'] !== '')
            ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();

        return view('livewire.billing.flux-billing-preview', [
            'plans' => $plans,
            'runs' => $plan?->runs()->limit(10)->get() ?? collect(),
            'ruleServices' => $customer === null ? collect() : CustomerService::query()->where('customer_id', $customer->id)
                ->active()->orderBy('name')->get()->filter(fn (CustomerService $service): bool => $service->countsTowardsRevenue()),
            'selectedGroup' => $selectedGroup,
            'plan' => $plan,
            'result' => $plan ? app(PreviewFluxBilling::class)->forPlan($plan, FluxBillingPlan::today()) : null,
            'customerOptions' => $customerOptions,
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
