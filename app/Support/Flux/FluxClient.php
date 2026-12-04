<?php

namespace App\Support\Flux;

use App\Enums\FluxLedgerAccountType;
use App\Models\IntegrationCredential;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class FluxClient
{
    private array $credentials;

    public function __construct(?array $credentials = null)
    {
        $this->credentials = $credentials ?? IntegrationCredential::valuesFor('flux');
        if ($this->credentials !== []) {
            self::validateCredentials($this->credentials);
        }
    }

    public static function validateCredentials(array $credentials): void
    {
        if (! is_string($credentials['base_url'] ?? null)) {
            throw new FluxException('Bitte eine gültige Flux-Adresse eingeben.');
        }
        $url = parse_url($credentials['base_url'] ?? '');
        if (! is_array($url) || ($url['scheme'] ?? '') !== 'https'
            || ($url['host'] ?? '') !== config('services.flux.allowed_host')
            || rtrim($url['path'] ?? '', '/') !== '/api'
            || isset($url['user'], $url['pass']) || isset($url['user'])
            || isset($url['query']) || isset($url['fragment']) || isset($url['port'])
            || ! is_string($credentials['token'] ?? null) || trim($credentials['token']) === ''
            || strlen($credentials['token']) > 4096 || preg_match('/[\x00-\x1f\x7f]/', $credentials['token'])
            || ! filter_var($credentials['tenant_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
            throw new FluxException('Flux-Adresse, API-Token und positive Mandanten-ID müssen vollständig und gültig sein.');
        }
    }

    public function isConfigured(): bool
    {
        return $this->credentials !== [];
    }

    public function tenantId(): int
    {
        return (int) ($this->credentials['tenant_id'] ?? 0);
    }

    public function testConnection(): string
    {
        $validation = $this->request('GET', 'auth/token/validate');
        if (($validation['status'] ?? null) !== 'token valid') {
            throw new FluxException('Flux hat die Token-Gültigkeit nicht bestätigt.');
        }
        $this->ledgerAccounts();

        return 'Flux antwortet; der Sachkontenzugriff funktioniert.';
    }

    public function ledgerAccounts(?float $deadline = null): array
    {
        $accounts = [];
        $lastPage = null;
        $seen = [];
        for ($page = 1; $page <= 1000; $page++) {
            $this->checkDeadline($deadline);
            $body = $this->request('GET', 'ledger-accounts', ['page' => $page, 'per_page' => 100]);
            $this->checkDeadline($deadline);
            $data = $body['data'] ?? null;
            if (! is_array($data) || ! is_array($data['data'] ?? null)
                || ($data['current_page'] ?? null) !== $page
                || ! is_int($data['last_page'] ?? null) || $data['last_page'] < $page
                || ($lastPage !== null && $lastPage !== $data['last_page'])) {
                throw new FluxException('Flux hat eine unvollständige oder ungültige Kontenliste geliefert.');
            }
            $lastPage = $data['last_page'];
            foreach ($data['data'] as $account) {
                $this->validateAccount($account);
                if (isset($seen[$account['id']])) {
                    throw new FluxException('Flux hat wiederholte Konten in der Seitennavigation geliefert.');
                }
                $seen[$account['id']] = true;
                $accounts[] = $account;
            }
            if ($page === $lastPage) {
                return $accounts;
            }
        }
        throw new FluxException('Die Flux-Kontenliste überschreitet die maximale Seitenzahl.');
    }

    private function checkDeadline(?float $deadline): void
    {
        if ($deadline !== null && hrtime(true) / 1e9 >= $deadline) {
            throw new FluxException('Der Kontenabgleich dauert zu lange. Es wurde kein weiterer Anlageversuch ausgeführt.');
        }
    }

    public function createLedgerAccount(array $payload): array
    {
        $payload['tenant_id'] = $this->tenantId();
        $body = $this->request('POST', 'ledger-accounts', $payload);
        $account = $body['data'] ?? null;
        $this->validateAccount($account);
        if ((int) $account['tenant_id'] !== $this->tenantId()
            || (string) $account['number'] !== (string) $payload['number']
            || $account['ledger_account_type_enum'] !== $payload['ledger_account_type_enum']) {
            throw new FluxException('Die angelegte Flux-Kontozuordnung konnte nicht bestätigt werden.');
        }

        return $account;
    }

    private function validateAccount(mixed $account): void
    {
        if (! is_array($account) || ! is_int($account['id'] ?? null) || $account['id'] < 1
            || ! is_int($account['tenant_id'] ?? null) || $account['tenant_id'] < 1
            || (! is_string($account['number'] ?? null) && ! is_int($account['number'] ?? null))
            || ! preg_match('/^\d+$/', (string) ($account['number'] ?? ''))
            || ! is_string($account['name'] ?? null) || $account['name'] === ''
            || ! is_string($account['ledger_account_type_enum'] ?? null)
            || FluxLedgerAccountType::tryFrom($account['ledger_account_type_enum']) === null
            || ! is_bool($account['is_automatic'] ?? null)) {
            throw new FluxException('Flux hat ungültige Sachkontendaten geliefert.');
        }
    }

    public function salesOrderOptions(string $type = 'order'): array
    {
        $types = $this->orderCollection('order-types', ['per_page' => 100]);
        $currencies = $this->orderCollection('currencies', ['per_page' => 100]);
        $rates = $this->orderCollection('vat-rates', ['per_page' => 100]);
        $euros = array_values(array_filter($currencies, fn (array $row): bool => ($row['iso'] ?? null) === 'EUR'));
        if (count($euros) !== 1 || ! is_int($euros[0]['id'] ?? null)) {
            throw new FluxException('Flux hat keine eindeutige Euro-Währung geliefert.');
        }

        return [
            'currency_id' => $euros[0]['id'],
            'types' => $this->optionList($types, fn (array $row): bool => ($row['order_type_enum'] ?? null) === $type && ($row['is_active'] ?? null) === true),
            'rates' => $this->optionList($rates, fn (array $row): bool => ($row['is_sales'] ?? null) === true),
        ];
    }

    public function salesOrderAddresses(string $search): array
    {
        $rows = $this->orderCollection('addresses', ['filter' => ['name' => $search], 'per_page' => 30]);

        return array_values(array_map(fn (array $row): array => [
            'id' => $row['id'],
            'name' => $row['name'].' · '.trim(($row['zip'] ?? '').' '.($row['city'] ?? '')).' · Adresse '.$row['id'],
        ], array_filter($rows, $this->isOrderAddress(...))));
    }

    /** Complete, validated collection; no writes may be based on a partial directory. */
    public function customerDirectory(string $resource): array
    {
        if (! in_array($resource, ['contacts', 'addresses'], true)) {
            throw new FluxException('Ungültiges Flux-Verzeichnis.');
        }
        $rows = [];
        $last = $total = null;
        for ($page = 1; $page <= 50; $page++) {
            $data = $this->request('GET', $resource, ['per_page' => 100, 'page' => $page])['data'] ?? null;
            if (! is_array($data) || ($data['current_page'] ?? null) !== $page || ! is_array($data['data'] ?? null)
                || ! is_int($data['last_page'] ?? null) || $data['last_page'] < $page
                || ! is_int($data['total'] ?? null) || $data['total'] < 0
                || ($last !== null && ($last !== $data['last_page'] || $total !== $data['total']))) {
                throw new FluxException('Das Flux-Kundenverzeichnis ist unvollständig.');
            }
            $last = $data['last_page'];
            $total = $data['total'];
            foreach ($data['data'] as $row) {
                if (! is_int($row['id'] ?? null) || $row['id'] < 1 || isset($rows[$row['id']])) {
                    throw new FluxException('Flux hat ungültige oder doppelte Einträge geliefert.');
                }
                $rows[$row['id']] = $row;
            }
            if ($page === $last && count($rows) === $total) {
                return $rows;
            }
            if ($page === $last) {
                break;
            }
        }

        throw new FluxException('Das Flux-Kundenverzeichnis ist unvollständig.');
    }

    /** The default is supplied by Flux and must still belong to the linked contact. */
    public function linkedBillingAddress(int $contactId, string $uuid): array
    {
        $contact = $this->orderRecord('GET', 'contacts/'.$contactId);
        $addressId = $contact['invoice_address_id'] ?? $contact['main_address_id'] ?? null;
        if (($contact['id'] ?? null) !== $contactId || ($contact['uuid'] ?? null) !== $uuid || ! empty($contact['deleted_at'])
            || ! is_int($addressId) || $addressId < 1) {
            throw new FluxException('Der verknüpfte Flux-Kunde oder seine Rechnungsadresse ist nicht mehr verfügbar.');
        }
        $address = $this->salesOrderAddress($addressId);
        if ($address['contact_id'] !== $contactId) {
            throw new FluxException('Die Rechnungsadresse gehört nicht zum verknüpften Flux-Kunden.');
        }

        return $address;
    }

    public function salesOrderAddress(int $id): array
    {
        $row = $this->orderRecord('GET', 'addresses/'.$id);
        if (! $this->isOrderAddress($row) || $row['id'] !== $id) {
            throw new FluxException('Bitte eine aktive Haupt- oder Rechnungsadresse des Flux-Kunden wählen.');
        }

        return ['id' => $row['id'], 'contact_id' => $row['contact_id'], 'name' => $row['name']];
    }

    public function validateSalesOrderReferences(array $payload): void
    {
        $address = $this->salesOrderAddress($payload['address_id']);
        if ($address['contact_id'] !== $payload['contact_id']) {
            throw new FluxException('Die Rechnungsadresse wurde einem anderen Flux-Kunden zugeordnet.');
        }
        $options = $this->salesOrderOptions();
        if ($options['currency_id'] !== $payload['currency_id'] || ! isset($options['types'][$payload['order_type_id']])) {
            throw new FluxException('Der gewählte Flux-Auftragstyp oder die Währung ist nicht mehr verfügbar.');
        }
        foreach ($payload['positions'] as $line) {
            if (! isset($options['rates'][$line['vat_rate_id']])) {
                throw new FluxException('Ein gewählter Umsatzsteuersatz ist in Flux nicht als Verkaufssteuersatz verfügbar.');
            }
        }
        $this->validateSalesOrderTax($payload);
    }

    public function validateSalesOrderTax(array $payload): void
    {
        $contact = $this->orderRecord('GET', 'contacts/'.$payload['contact_id']);
        if ($contact['id'] !== $payload['contact_id']) {
            throw new FluxException('Der gewählte Flux-Kunde kann nicht bestätigt werden.');
        }
        $fixedVatRate = $contact['vat_rate_id'] ?? null;
        foreach ($payload['positions'] as $line) {
            if ($fixedVatRate !== null && $fixedVatRate !== $line['vat_rate_id']) {
                throw new FluxException('Für diesen Kunden überschreibt Flux den gewählten Umsatzsteuersatz. Bitte den in Flux hinterlegten Steuersatz verwenden.');
            }
        }
    }

    public function findOrderByUuid(string $uuid): ?array
    {
        $rows = $this->orderCollection('orders', ['filter' => ['uuid' => $uuid], 'per_page' => 2]);
        if ($rows === []) {
            return null;
        }
        if (count($rows) !== 1 || ($rows[0]['uuid'] ?? null) !== $uuid) {
            throw new FluxException('Die Suche nach dem Flux-Auftrag war nicht eindeutig.');
        }

        return $rows[0];
    }

    public function createOrder(array $payload): array
    {
        return $this->orderRecord('POST', 'orders', $payload + ['tenant_id' => $this->tenantId()]);
    }

    public function orderWithPositions(int $id, bool $withSchedules = false): array
    {
        return $this->orderRecord('GET', 'orders/'.$id, ['include' => $withSchedules ? 'orderPositions,schedules' : 'orderPositions']);
    }

    public function createOrderPosition(array $payload): array
    {
        return $this->orderRecord('POST', 'order-positions', $payload + ['tenant_id' => $this->tenantId()]);
    }

    private function optionList(array $rows, callable $accept): array
    {
        $out = [];
        foreach ($rows as $row) {
            if ($accept($row) && is_int($row['id'] ?? null) && is_string($row['name'] ?? null)) {
                $out[$row['id']] = $row['name'];
            }
        }

        return $out;
    }

    private function isOrderAddress(array $row): bool
    {
        return is_int($row['id'] ?? null) && is_int($row['contact_id'] ?? null)
            && ($row['is_active'] ?? null) === true
            && empty($row['deleted_at'])
            && (($row['is_main_address'] ?? null) === true || ($row['is_invoice_address'] ?? null) === true)
            && is_string($row['name'] ?? null);
    }

    private function orderCollection(string $path, array $query): array
    {
        $page = $this->request('GET', $path, $query)['data'] ?? null;
        $rows = $page['data'] ?? null;
        if (! is_array($rows) || ! array_is_list($rows) || count(array_filter($rows, 'is_array')) !== count($rows)) {
            throw new FluxException('Flux hat keine gültige Liste geliefert.');
        }

        return $rows;
    }

    private function orderRecord(string $method, string $path, array $data = []): array
    {
        $record = $this->request($method, $path, $data)['data'] ?? null;
        if (! is_array($record) || ! is_int($record['id'] ?? null) || $record['id'] < 1) {
            throw new FluxException('Flux hat keinen gültigen Datensatz bestätigt.');
        }

        return $record;
    }

    public function orderType(int $id): array
    {
        $row = $this->orderRecord('GET', 'order-types/'.$id);
        if ($row['id'] !== $id || ($row['is_active'] ?? null) !== true) {
            throw new FluxException('Der gewählte Flux-Auftragstyp ist nicht aktiv.');
        }

        return $row;
    }

    public function createSubscriptionSchedule(array $payload): array
    {
        return $this->orderRecord('POST', 'schedules', $payload);
    }

    public function activateSubscriptionSchedule(int $id): void
    {
        $this->orderRecord('PUT', 'schedules', ['id' => $id, 'is_active' => true]);
    }

    private function request(string $method, string $path, array $data = []): array
    {
        if (! $this->isConfigured()) {
            throw new FluxException('Bitte zuerst den Flux-Zugang einrichten.');
        }
        try {
            $response = Http::acceptJson()->withToken($this->credentials['token'])
                ->connectTimeout(5)->timeout(20)->withoutRedirecting()
                ->send($method, rtrim($this->credentials['base_url'], '/').'/'.$path,
                    [$method === 'GET' ? 'query' : 'json' => $data]);
        } catch (ConnectionException) {
            throw new FluxException('Die Flux-Verbindung ist fehlgeschlagen. Bei einer Anlage bitte erst den Bestand abgleichen.');
        }
        if (! $response->successful()) {
            throw new FluxException(match ($response->status()) {
                401, 403 => 'Flux-Zugang oder Berechtigung wurde abgelehnt.',
                422 => 'Flux hat die Daten abgelehnt. Bitte Eingaben und Mandanten prüfen.',
                429 => 'Flux begrenzt die Anfragen. Bitte später erneut versuchen.',
                default => 'Flux hat keine erfolgreiche Antwort geliefert.',
            });
        }
        $body = $response->json();
        $tokenValidation = $path === 'auth/token/validate' && ($body['status'] ?? null) === 'token valid';
        if (! is_array($body) || (! $tokenValidation && isset($body['status']) && (! is_int($body['status']) || $body['status'] < 200 || $body['status'] >= 300))) {
            throw new FluxException('Flux hat eine ungültige Antwort geliefert.');
        }

        return $body;
    }
}
