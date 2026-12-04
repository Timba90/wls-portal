<?php

namespace App\Livewire\Customers;

use App\Actions\Flux\SyncFluxCustomers;
use App\Enums\CustomerStatus;
use App\Models\Customer;
use App\Support\Flux\FluxClient;
use App\Support\Flux\FluxException;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('components.layouts.app')]
#[Title('Flux-Kundenabgleich')]
class FluxCustomerReconciliation extends Component
{
    #[Locked]
    public ?int $customerId = null;

    #[Locked]
    public bool $importMode = false;

    public string $search = '';

    #[Locked]
    public array $choices = [];

    #[Locked]
    public string $feedback = '';

    public function refreshDirectory(SyncFluxCustomers $sync): void
    {
        try {
            $since = config('services.flux.customer_import_since');
            $result = $sync->handle(true, $since ? CarbonImmutable::parse($since) : null);
            $this->feedback = sprintf('%d neu verknüpft, %d geprüft, %d neu übernommen. %d Portal-Kunden bleiben zur Prüfung offen. %d neue Flux-Kontakte wurden nicht übernommen.',
                $result['linked'], $result['refreshed'], $result['imported'], $result['review'], $result['new_for_review']);
            $this->reset('customerId', 'importMode', 'search', 'choices');
        } catch (FluxException $e) {
            $this->addError('sync', $e->getMessage());
        }
    }

    public function inspectCustomer(int $id): void
    {
        $customer = Customer::query()->where('status', CustomerStatus::Active)->whereNull('flux_contact_id')->findOrFail($id);
        $this->customerId = $customer->id;
        $this->importMode = false;
        $this->search = Str::limit($customer->displayName(), 160, '');
        $this->choices = [];
    }

    public function startImport(): void
    {
        $this->reset('customerId', 'search', 'choices');
        $this->importMode = true;
    }

    public function searchFlux(FluxClient $flux): void
    {
        abort_unless($this->customerId || $this->importMode, 404);
        $this->search = trim($this->search);
        $this->validate(['search' => 'required|string|min:2|max:160']);
        $this->choices = [];

        try {
            $contacts = $flux->customerDirectory('contacts');
            $addresses = $flux->customerDirectory('addresses');
            $linked = Customer::query()->where('flux_tenant_id', $flux->tenantId())->whereNotNull('flux_contact_id')
                ->pluck('flux_contact_id')->flip();

            foreach ($contacts as $id => $contact) {
                $address = $addresses[$contact['invoice_address_id'] ?? $contact['main_address_id'] ?? 0] ?? null;
                if ($linked->has($id) || ! empty($contact['deleted_at']) || ! Str::isUuid($contact['uuid'] ?? '')
                    || ($address['contact_id'] ?? null) !== $id || ($address['is_active'] ?? null) !== true
                    || ! empty($address['deleted_at']) || (($address['is_invoice_address'] ?? null) !== true && ($address['is_main_address'] ?? null) !== true)
                    || ! is_string($address['name'] ?? null) || trim($address['name']) === '') {
                    continue;
                }

                $label = implode(', ', array_filter([$address['name'], $address['street'] ?? '', trim(($address['zip'] ?? '').' '.($address['city'] ?? ''))]));
                if (Str::contains($label, $this->search, ignoreCase: true)) {
                    $this->choices[] = ['id' => $id, 'uuid' => $contact['uuid'], 'label' => $label, 'address_id' => $address['id']];
                }
                if (count($this->choices) >= 20) {
                    break;
                }
            }
        } catch (FluxException $e) {
            $this->addError('sync', $e->getMessage());
        }
    }

    public function link(int $id, SyncFluxCustomers $sync): void
    {
        $choice = collect($this->choices)->firstWhere('id', $id);
        abort_unless(($this->customerId || $this->importMode) && $choice, 404);

        try {
            $sync->handle(true, confirmed: [$this->customerId, $id, $choice['uuid'], $choice['address_id']]);
            $this->feedback = $this->importMode ? 'Neuer Portal-Kunde aus Flux übernommen.' : 'Geprüfte Zuordnung gespeichert.';
            $this->reset('customerId', 'importMode', 'search', 'choices');
        } catch (FluxException $e) {
            $this->addError('sync', $e->getMessage());
        }
    }

    public function render(): View
    {
        return view('livewire.customers.flux-customer-reconciliation', [
            'open' => Customer::query()->where('status', CustomerStatus::Active)->whereNull('flux_billing_address')
                ->orderBy('company_name')->orderBy('last_name')->get(),
            'selected' => $this->customerId ? Customer::find($this->customerId) : null,
        ]);
    }
}
