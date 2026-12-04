<?php

namespace App\Actions\Flux;

use App\Actions\Customers\CreateCustomer;
use App\Enums\CustomerStatus;
use App\Enums\CustomerType;
use App\Models\Customer;
use App\Support\Flux\FluxClient;
use App\Support\Flux\FluxException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SyncFluxCustomers
{
    public const LAST_RUN_CACHE_KEY = 'flux-customer-sync:last-run';

    public function __construct(private FluxClient $flux, private CreateCustomer $createCustomer) {}

    public function runConfigured(bool $apply): array
    {
        try {
            $cutoff = config('services.flux.customer_import_since');
            $since = null;
            if ($cutoff !== null) {
                try {
                    $since = is_string($cutoff) ? CarbonImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $cutoff, 'UTC') : null;
                } catch (\InvalidArgumentException) {
                    $since = null;
                }
                if (! $since instanceof CarbonImmutable || $since->format('Y-m-d\TH:i:s\Z') !== $cutoff) {
                    throw new FluxException('FLUX_CUSTOMER_IMPORT_SINCE benötigt einen gültigen UTC-Zeitpunkt.');
                }
            }
            $result = $this->handle($apply, $since);
        } catch (\Throwable $e) {
            if ($apply) {
                Cache::put(self::LAST_RUN_CACHE_KEY, [
                    'status' => 'fehlgeschlagen',
                    'abgeschlossen_am' => now()->toIso8601String(),
                    'hinweis' => $e instanceof FluxException ? $e->getMessage() : 'Der Portal-Abgleich konnte nicht abgeschlossen werden.',
                ], now()->addDays(14));
            }

            throw $e;
        }

        if ($apply) {
            Cache::put(self::LAST_RUN_CACHE_KEY, [
                'status' => 'abgeschlossen',
                'abgeschlossen_am' => now()->toIso8601String(),
                'ergebnis' => $result,
            ], now()->addDays(14));
        }

        return $result;
    }

    public function handle(bool $apply, ?CarbonImmutable $importSince = null, ?array $confirmed = null): array
    {
        $lock = Cache::lock('flux-customer-sync', 900);
        if (! $lock->get()) {
            throw new FluxException('Der Kundenabgleich läuft bereits.');
        }

        try {
            $contacts = $this->flux->customerDirectory('contacts');
            $addresses = $this->flux->customerDirectory('addresses');

            return DB::transaction(fn () => $this->reconcile($contacts, $addresses, $apply, $importSince, $confirmed));
        } finally {
            $lock->release();
        }
    }

    private function reconcile(array $contacts, array $addresses, bool $apply, ?CarbonImmutable $importSince, ?array $confirmed): array
    {
        $tenant = $this->flux->tenantId();
        $locals = Customer::query()->orderBy('id')->lockForUpdate()->get();
        $numbers = $names = $remoteNumbers = $remoteNames = $claimed = $eligible = [];
        foreach ($locals as $customer) {
            $numbers[$this->key($customer->customer_number)][$customer->id] = true;
            if (($name = $this->key($customer->displayName())) !== '') {
                $names[$name][$customer->id] = true;
            }
            if ((int) $customer->flux_tenant_id === $tenant && $customer->flux_contact_id) {
                $claimed[(int) $customer->flux_contact_id] = $customer->id;
            }
        }

        foreach ($contacts as $id => $contact) {
            if (! empty($contact['deleted_at']) || ! Str::isUuid($contact['uuid'] ?? '')) {
                continue;
            }
            $number = $this->key($contact['customer_number'] ?? null);
            if ($number !== '') {
                $remoteNumbers[$number][$id] = true;
            }
            $main = $addresses[$contact['main_address_id'] ?? 0] ?? null;
            $invoice = $addresses[$contact['invoice_address_id'] ?? $contact['main_address_id'] ?? 0] ?? null;
            $contactNames = [];
            foreach ([$main, $invoice] as $row) {
                if (($row['contact_id'] ?? null) !== $id || ! empty($row['deleted_at'])) {
                    continue;
                }
                foreach ([$row['name'] ?? null, $row['company'] ?? null] as $name) {
                    if (($key = $this->key($name)) !== '') {
                        $remoteNames[$key][$id] = true;
                        $contactNames[$key] = true;
                    }
                }
            }

            if (($invoice['contact_id'] ?? null) === $id && ($invoice['is_active'] ?? null) === true
                && (($invoice['is_invoice_address'] ?? null) === true || ($invoice['is_main_address'] ?? null) === true)
                && empty($invoice['deleted_at']) && $this->key($invoice['name'] ?? null) !== '') {
                $eligible[$id] = ['number' => $number, 'names' => $contactNames, 'main' => $main, 'invoice' => $invoice];
            }
        }

        $result = ['linked' => 0, 'refreshed' => 0, 'imported' => 0, 'review' => 0, 'new_for_review' => 0];
        if ($confirmed !== null) {
            [$customerId, $contactId, $uuid] = $confirmed;
            $customer = $locals->firstWhere('id', $customerId);
            if (! $apply || isset($claimed[$contactId]) || ! isset($eligible[$contactId])
                || $contacts[$contactId]['uuid'] !== $uuid
                || (isset($confirmed[3]) && $eligible[$contactId]['invoice']['id'] !== $confirmed[3])) {
                throw new FluxException('Diese manuelle Zuordnung ist nicht mehr möglich.');
            }

            $data = $eligible[$contactId];
            if ($customerId === null) {
                if (isset($numbers[$data['number']]) || collect(array_keys($data['names']))->contains(fn (string $key): bool => isset($names[$key]))) {
                    throw new FluxException('Ein Portal-Datensatz passt zu diesem Kontakt. Bitte verknüpfen statt neu anlegen.');
                }
                $customer = $this->create($contactId, $data);
                $result['imported'] = 1;
            } elseif ($customer?->status !== CustomerStatus::Active || $customer->flux_contact_id) {
                throw new FluxException('Diese manuelle Zuordnung ist nicht mehr möglich.');
            } else {
                $result['linked'] = 1;
            }
            $this->store($customer, $tenant, $contacts[$contactId], $data['invoice'], true);

            return $result;
        }

        foreach ($locals as $customer) {
            if ($customer->status !== CustomerStatus::Active) {
                continue;
            }

            if ($customer->flux_contact_id) {
                $id = (int) $customer->flux_contact_id;
                if ((int) $customer->flux_tenant_id === $tenant && isset($eligible[$id])
                    && $customer->flux_contact_uuid === $contacts[$id]['uuid']) {
                    $result['refreshed']++;
                    $this->store($customer, $tenant, $contacts[$id], $eligible[$id]['invoice'], $apply);
                } else {
                    $result['review']++;
                    if ($apply && $customer->flux_billing_address !== null) {
                        $customer->forceFill(['flux_billing_address' => null])->save();
                    }
                }

                continue;
            }

            $name = $this->key($customer->displayName());
            $number = $this->key($customer->customer_number);
            $byNumber = $remoteNumbers[$number] ?? [];
            $byName = $remoteNames[$name] ?? [];
            $id = array_key_first($byNumber);
            if (count($byNumber) !== 1 || count($byName) !== 1 || ! isset($byName[$id], $eligible[$id])
                || isset($claimed[$id]) || count($names[$name] ?? []) !== 1 || count($numbers[$number] ?? []) !== 1) {
                $result['review']++;

                continue;
            }

            $claimed[$id] = $customer->id;
            $result['linked']++;
            $this->store($customer, $tenant, $contacts[$id], $eligible[$id]['invoice'], $apply);
        }

        if ($importSince !== null) {
            foreach ($eligible as $id => $data) {
                if (isset($claimed[$id]) || ! is_string($contacts[$id]['created_at'] ?? null)
                    || CarbonImmutable::parse($contacts[$id]['created_at'])->lt($importSince)) {
                    continue;
                }
                $number = $data['number'];
                [$company, $first, $last, $name] = $this->identity($id, $data);
                // Only the explicit WLS customer numbering series, never generic Flux contacts.
                if (! preg_match('/^kd-[0-9]+$/D', $number) || isset($numbers[$number])
                    || count($remoteNumbers[$number] ?? []) !== 1 || $name === '' || ($company === '' && ($first === '' || $last === ''))
                    || isset($names[$this->key($name)]) || count($remoteNames[$this->key($name)] ?? []) !== 1
                    || collect(array_keys($data['names']))->contains(fn (string $key): bool => isset($names[$key]))) {
                    $result['new_for_review']++;

                    continue;
                }
                $result['imported']++;
                if ($apply) {
                    $customer = $this->create($id, $data);
                    $this->store($customer, $tenant, $contacts[$id], $data['invoice'], true);
                }
            }
        }

        return $result;
    }

    private function identity(int $id, array $data): array
    {
        $main = $data['main'];
        $identity = ($main['contact_id'] ?? null) === $id && empty($main['deleted_at']) ? $main : $data['invoice'];
        $company = trim((string) ($identity['company'] ?? ''));
        $first = trim((string) ($identity['firstname'] ?? ''));
        $last = trim((string) ($identity['lastname'] ?? ''));

        return [$company, $first, $last, $company !== '' ? $company : trim($first.' '.$last)];
    }

    private function create(int $id, array $data): Customer
    {
        [$company, $first, $last, $name] = $this->identity($id, $data);
        if ($company === '' && ($first === '' || $last === '')) {
            throw new FluxException('In Flux fehlt ein Firmenname oder der vollständige Name der Privatperson.');
        }

        return ($this->createCustomer)([
            'type' => $company !== '' ? CustomerType::Company->value : CustomerType::Private->value,
            'company_name' => Str::limit($company, 255, ''),
            'first_name' => Str::limit($first, 120, ''),
            'last_name' => Str::limit($last, 120, ''),
            'short_label' => Str::limit($name, 30, ''),
            'internal_code' => Str::limit(Str::upper(preg_replace('/[^a-zA-Z0-9]/', '', Str::ascii($name)) ?: 'FLUX'), 12, ''),
        ]);
    }

    private function store(Customer $customer, int $tenant, array $contact, array $address, bool $apply): void
    {
        if (! $apply) {
            return;
        }

        $customer->forceFill([
            'flux_tenant_id' => $tenant,
            'flux_contact_id' => $contact['id'],
            'flux_contact_uuid' => $contact['uuid'],
            'flux_billing_address' => collect($address)->only(['id', 'name', 'street', 'zip', 'city', 'country_name'])->all(),
        ]);
        if ($customer->isDirty()) {
            $customer->save();
        }
    }

    private function key(mixed $value): string
    {
        return is_string($value) || is_int($value)
            ? mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $value) ?? ''))
            : '';
    }
}
