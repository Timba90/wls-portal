<?php

namespace App\Livewire\System;

use App\Actions\Flux\SubmitFluxOrder;
use App\Models\FluxOrderSubmission;
use App\Support\Flux\FluxClient;
use App\Support\Flux\FluxException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('components.layouts.app')]
#[Title('Aufträge in WLS Flux')]
class FluxOrderForm extends Component
{
    #[Locked]
    public string $submissionId;

    #[Locked]
    public array $addressOptions = [];

    #[Locked]
    public array $orderTypes = [];

    #[Locked]
    public array $vatRates = [];

    #[Locked]
    public bool $ready = false;

    public string $search = '';

    public string $addressId = '';

    public string $orderTypeId = '';

    public string $title = '';

    public array $lines = [['name' => '', 'amount' => '1', 'unit_price' => '', 'vat_rate_id' => '']];

    public ?string $feedback = null;

    public function mount(): void
    {
        $this->submissionId = (string) Str::uuid();
        $this->loadOptions();
    }

    public function loadOptions(): void
    {
        abort_unless(auth()->check(), 403);
        $this->ready = false;
        $this->feedback = null;
        try {
            $options = app(FluxClient::class)->salesOrderOptions();
            $this->orderTypes = $options['types'];
            $this->vatRates = $options['rates'];
            $this->ready = $this->orderTypes !== [] && $this->vatRates !== [];
            if (! $this->ready) {
                $this->feedback = 'In Flux fehlen ein aktiver Verkaufsauftragstyp oder Verkaufssteuersätze.';
            }
        } catch (FluxException $exception) {
            $this->feedback = $exception->getMessage();
        }
    }

    public function findAddresses(): void
    {
        abort_unless(auth()->check(), 403);
        $this->search = trim($this->search);
        $this->addressOptions = [];
        $this->addressId = '';
        $this->feedback = null;
        $this->validate(['search' => ['required', 'string', 'min:2', 'max:100']]);
        try {
            $this->addressOptions = app(FluxClient::class)->salesOrderAddresses($this->search);
            if ($this->addressOptions === []) {
                $this->feedback = 'Keine aktive Haupt- oder Rechnungsadresse gefunden. Suche nach einem anderen Teil des Namens.';
            }
        } catch (FluxException $exception) {
            $this->feedback = $exception->getMessage();
        }
    }

    public function addLine(): void
    {
        if (count($this->lines) < 8) {
            $this->lines[] = ['name' => '', 'amount' => '1', 'unit_price' => '', 'vat_rate_id' => ''];
        }
    }

    public function removeLine(int $index): void
    {
        if (count($this->lines) > 1 && array_key_exists($index, $this->lines)) {
            unset($this->lines[$index]);
            $this->lines = array_values($this->lines);
            $this->resetValidation('lines.*');
        }
    }

    public function submit(SubmitFluxOrder $action): void
    {
        abort_unless(auth()->check(), 403);
        $existing = FluxOrderSubmission::query()->whereKey($this->submissionId)->where('user_id', auth()->id())->first();
        if ($existing !== null) {
            $this->feedback = $existing->completed_at !== null
                ? 'Der Auftrag wurde bereits angelegt: '.$existing->flux_order_number.'.'
                : 'Für dieses Formular läuft bereits eine Übertragung. Nutze unten „Übertragung fortsetzen“.';

            return;
        }

        $validated = $this->validate([
            'addressId' => ['required', 'integer', 'min:1'],
            'orderTypeId' => ['required', 'integer', 'min:1'],
            'title' => ['required', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:1', 'max:8'],
            'lines.*' => ['required', 'array:name,amount,unit_price,vat_rate_id'],
            'lines.*.name' => ['required', 'string', 'max:255'],
            'lines.*.amount' => ['required', 'string', 'regex:/^[0-9]{1,6}(?:[.,][0-9]{1,3})?$/D'],
            'lines.*.unit_price' => ['required', 'string', 'regex:/^[0-9]{1,7}(?:[.,][0-9]{1,2})?$/D'],
            'lines.*.vat_rate_id' => ['required', 'integer', 'min:1'],
        ], [], [
            'addressId' => 'Flux-Rechnungsadresse',
            'orderTypeId' => 'Flux-Auftragstyp',
            'title' => 'Betreff / Referenz',
            'lines.*.name' => 'Bezeichnung',
            'lines.*.amount' => 'Menge',
            'lines.*.unit_price' => 'Netto-Einzelpreis',
            'lines.*.vat_rate_id' => 'Umsatzsteuersatz',
        ]);

        if (! in_array((int) $validated['addressId'], array_column($this->addressOptions, 'id'), true)) {
            throw ValidationException::withMessages(['addressId' => 'Bitte eine Adresse aus der Flux-Suche auswählen.']);
        }

        $positions = [];
        foreach ($validated['lines'] as $index => $line) {
            $amount = str_replace(',', '.', $line['amount']);
            if ((float) $amount <= 0) {
                throw ValidationException::withMessages(['lines.'.$index.'.amount' => 'Die Menge muss größer als null sein.']);
            }
            $positions[] = [
                'name' => trim($line['name']),
                'amount' => $amount,
                'unit_price' => str_replace(',', '.', $line['unit_price']),
                'vat_rate_id' => (int) $line['vat_rate_id'],
            ];
        }

        $this->feedback = null;
        try {
            $client = app(FluxClient::class);
            $address = $client->salesOrderAddress((int) $validated['addressId']);
            $options = $client->salesOrderOptions();
            if (! isset($options['types'][(int) $validated['orderTypeId']])) {
                throw ValidationException::withMessages(['orderTypeId' => 'Bitte einen aktiven Verkaufsauftragstyp aus Flux auswählen.']);
            }
            foreach ($positions as $index => $position) {
                if (! isset($options['rates'][$position['vat_rate_id']])) {
                    throw ValidationException::withMessages(['lines.'.$index.'.vat_rate_id' => 'Bitte einen gültigen Flux-Verkaufssteuersatz wählen.']);
                }
            }

            $payload = [
                'contact_id' => $address['contact_id'],
                'address_id' => $address['id'],
                'currency_id' => $options['currency_id'],
                'order_type_id' => (int) $validated['orderTypeId'],
                'title' => trim($validated['title']),
                'positions' => $positions,
            ];
            $client->validateSalesOrderTax($payload);

            $submission = FluxOrderSubmission::query()->firstOrCreate(['id' => $this->submissionId], [
                'user_id' => auth()->id(),
                'tenant_id' => $client->tenantId(),
                'payload' => $payload,
            ]);
            abort_unless($submission->user_id === (int) auth()->id(), 403);
            $this->transfer($submission, $action);
        } catch (FluxException $exception) {
            $this->feedback = $exception->getMessage();
        }
    }

    public function resume(string $id, SubmitFluxOrder $action): void
    {
        abort_unless(auth()->check(), 403);
        $submission = FluxOrderSubmission::query()->where('user_id', auth()->id())->find($id);
        abort_if($submission === null, 404);
        $this->transfer($submission, $action);
    }

    private function transfer(FluxOrderSubmission $submission, SubmitFluxOrder $action): void
    {
        try {
            $action->handle($submission);
            $this->feedback = 'Auftrag '.$submission->flux_order_number.' wurde als Entwurf in WLS Flux angelegt.';
        } catch (FluxException $exception) {
            $this->feedback = $exception->getMessage().' Die Übertragung ist gespeichert. Zum Wiederaufnehmen unten „Übertragung fortsetzen“ wählen, nicht erneut erfassen.';
        }
    }

    public function render(): View
    {
        $submissions = FluxOrderSubmission::query()->where('user_id', auth()->id())->latest()->limit(15)->get();

        return view('livewire.system.flux-order-form', [
            'submissions' => $submissions,
            'saved' => FluxOrderSubmission::query()->where('user_id', auth()->id())->whereKey($this->submissionId)->exists(),
        ]);
    }
}
