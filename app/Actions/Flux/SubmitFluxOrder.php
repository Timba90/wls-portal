<?php

namespace App\Actions\Flux;

use App\Models\FluxOrderSubmission;
use App\Support\Flux\FluxClient;
use App\Support\Flux\FluxException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Ramsey\Uuid\Uuid;

class SubmitFluxOrder
{
    public function handle(FluxOrderSubmission $submission): void
    {
        try {
            Cache::lock('flux-order:'.$submission->id, 300)->block(2, function () use ($submission): void {
                $submission->refresh();
                if ($submission->completed_at !== null) {
                    return;
                }
                $this->transfer($submission);
            });
        } catch (LockTimeoutException) {
            throw new FluxException('Dieser Auftrag wird bereits übertragen. Bitte warte auf das Ergebnis.');
        }
    }

    private function transfer(FluxOrderSubmission $submission): void
    {
        $client = app(FluxClient::class);
        if (! $client->isConfigured() || $client->tenantId() !== $submission->tenant_id) {
            throw new FluxException('Die Verbindung passt nicht zum Flux-Mandanten dieses Auftrags.');
        }

        $payload = $submission->payload;
        $reference = [
            'contact_id' => $payload['contact_id'],
            'address_invoice_id' => $payload['address_id'],
            'order_type_id' => $payload['order_type_id'],
            'currency_id' => $payload['currency_id'],
        ];

        $order = $client->findOrderByUuid($submission->id);
        if ($order === null) {
            if ($submission->flux_order_id !== null) {
                throw new FluxException('Der bereits verknüpfte Auftrag wurde in Flux nicht gefunden.');
            }
            $client->validateSalesOrderReferences($payload);
            $order = $client->createOrder($reference + [
                'uuid' => $submission->id,
                'commission' => $payload['title'],
                'is_confirmed' => false,
            ]);
        }

        $this->verifyOrder($order, $submission, $reference);
        $submission->update([
            'flux_order_id' => $order['id'],
            'flux_order_number' => $order['order_number'],
        ]);

        $remote = $client->orderWithPositions($order['id']);
        $this->verifyOrder($remote, $submission, $reference);
        $positions = $this->positionMap($remote, $submission);
        foreach ($payload['positions'] as $index => $line) {
            $uuid = Uuid::uuid5($submission->id, 'line:'.$index)->toString();
            if (isset($positions[$uuid])) {
                continue;
            }

            $position = $client->createOrderPosition([
                'uuid' => $uuid,
                'order_id' => $order['id'],
                'name' => $line['name'],
                'amount' => $line['amount'],
                'unit_price' => $line['unit_price'],
                'vat_rate_id' => $line['vat_rate_id'],
                'is_free_text' => false,
                'is_net' => true,
                'recalculate_order' => true,
            ]);
            if (($position['uuid'] ?? null) !== $uuid || ($position['order_id'] ?? null) !== $order['id']) {
                throw new FluxException('Flux hat die Auftragsposition nicht eindeutig bestätigt.');
            }
        }

        $remote = $client->orderWithPositions($order['id']);
        $this->verifyOrder($remote, $submission, $reference);
        $positions = $this->positionMap($remote, $submission);
        foreach (array_keys($payload['positions']) as $index) {
            if (! isset($positions[Uuid::uuid5($submission->id, 'line:'.$index)->toString()])) {
                throw new FluxException('Flux konnte noch nicht alle Auftragspositionen bestätigen.');
            }
        }
        $submission->update(['completed_at' => now()]);
    }

    private function verifyOrder(array $order, FluxOrderSubmission $submission, array $reference): void
    {
        $expected = $reference + [
            'uuid' => $submission->id,
            'tenant_id' => $submission->tenant_id,
            'commission' => $submission->payload['title'],
            'state' => 'draft',
            'is_confirmed' => false,
        ];

        foreach ($expected as $key => $value) {
            if (($order[$key] ?? null) !== $value) {
                throw new FluxException('Der Flux-Auftrag entspricht nicht dem erwarteten Auftragsentwurf.');
            }
        }

        if (! is_int($order['id'] ?? null) || $order['id'] < 1
            || ($submission->flux_order_id !== null && $order['id'] !== $submission->flux_order_id)
            || ! is_string($order['order_number'] ?? null) || trim($order['order_number']) === '') {
            throw new FluxException('Flux hat keine gültige Auftragsnummer bestätigt.');
        }
    }

    private function positionMap(array $order, FluxOrderSubmission $submission): array
    {
        if (! is_array($order['order_positions'] ?? null)) {
            throw new FluxException('Flux hat keine prüfbare Positionsliste geliefert.');
        }

        $expected = [];
        foreach ($submission->payload['positions'] as $index => $line) {
            $expected[Uuid::uuid5($submission->id, 'line:'.$index)->toString()] = $line;
        }

        $seen = [];
        foreach ($order['order_positions'] as $row) {
            $uuid = $row['uuid'] ?? '';
            $line = $expected[$uuid] ?? null;
            if ($line === null || isset($seen[$uuid])
                || ($row['order_id'] ?? null) !== $order['id']
                || ($row['name'] ?? null) !== $line['name']
                || ($row['vat_rate_id'] ?? null) !== $line['vat_rate_id']
                || ($row['is_net'] ?? null) !== true
                || ! is_numeric($row['amount'] ?? null)
                || ! is_numeric($row['unit_net_price'] ?? null)
                || abs((float) $row['amount'] - (float) $line['amount']) >= 0.0005
                || abs((float) $row['unit_net_price'] - (float) $line['unit_price']) >= 0.005) {
                throw new FluxException('Die Positionen im Flux-Auftrag weichen von der erfassten Übertragung ab. Bitte den Auftrag in Flux prüfen.');
            }
            $seen[$uuid] = true;
        }

        return $seen;
    }
}
