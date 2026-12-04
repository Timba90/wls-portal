<?php

namespace App\Actions\Flux;

use App\Actions\Lexoffice\SyncLexofficeRecurringTemplates;
use App\Enums\CustomerStatus;
use App\Models\FluxBillingPlan;
use App\Models\FluxBillingRun;
use App\Models\LexofficeRecurringTemplate;
use App\Support\Flux\FluxClient;
use App\Support\Flux\FluxException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Ramsey\Uuid\Uuid;

class TransferFluxBillingRun
{
    public function __construct(
        private FluxClient $flux,
        private PreviewFluxBilling $billing,

    ) {}

    public function handle(FluxBillingPlan $plan, bool $test = true): ?FluxBillingRun
    {
        $lock = Cache::lock('flux-billing-plan:'.$plan->id, 1800);
        if (! $lock->get()) {
            throw new FluxException('Für diesen Plan läuft bereits eine Übertragung.');
        }
        try {
            return $this->prepare($plan->refresh(), $test);
        } finally {
            $lock->release();
        }
    }

    private function prepare(FluxBillingPlan $plan, bool $test): ?FluxBillingRun
    {
        $today = FluxBillingPlan::today();
        $date = $plan->nextRun($test ? $today : $today->subDay());
        $at = $date->setTime(10, 0);
        $settings = $plan->flux_settings;
        if (! $test && (! config('services.flux.allow_billing_runs') || ! ($settings['automatic'] ?? false) || ! $date->isSameDay($today))) {
            return null;
        }
        $cycleKey = hash('sha256', $plan->id.':'.$date->toDateString());
        if (! $test && ($completed = $plan->runs()->where('run_key', $cycleKey)->whereNotNull('completed_at')->first())) {
            return $completed;
        }
        if (! $test && CarbonImmutable::now('Europe/Berlin')->gte($at->subMinutes(30))) {
            throw new FluxException('Das sichere Zeitfenster für den heutigen Flux-Lauf ist geschlossen.');
        }
        if ($plan->customer?->status !== CustomerStatus::Active || ! $settings
            || ! $this->flux->isConfigured() || $settings['tenant_id'] !== $this->flux->tenantId()) {
            throw new FluxException('Aktiven Kunden, Flux-Mandant und Rechnungsdaten zuerst hinterlegen.');
        }

        if (! $test) {
            $this->requireCurrentLexoffice($plan, $today);
        }

        $preview = $this->billing->forPlan($plan->fresh(), $today, $date);
        if (collect($preview['groups'])->contains(fn (array $g): bool => $g['blockers'] !== [])) {
            throw new FluxException('Der gesamte Lauf ist wegen eines Konflikts bei einer Zuordnung gesperrt.');
        }
        if ($preview['invoice_lines'] === []) {
            if ($test) {
                throw new FluxException('Für den nächsten Lauf gibt es keine abrechenbaren Positionen.');
            }

            return null;
        }
        if (count($preview['invoice_lines']) > 50) {
            throw new FluxException('Mehr als 50 Sammelpositionen müssen vor der Übertragung geprüft werden.');
        }

        if (! $test && ($settings['auto_send'] ?? false) && ! config('services.flux.allow_billing_email')) {
            throw new FluxException('Kundenversand ist serverseitig nicht freigegeben.');
        }

        $customer = $plan->customer;
        if ((int) $customer->flux_tenant_id !== $this->flux->tenantId()
            || (int) $customer->flux_contact_id !== $settings['contact_id'] || ! $customer->flux_contact_uuid) {
            throw new FluxException('Der Abo-Kunde ist nicht eindeutig mit WLS Flux verknüpft. Bitte die Zuordnung prüfen und den Plan erneut speichern.');
        }
        $address = $this->flux->linkedBillingAddress((int) $customer->flux_contact_id, $customer->flux_contact_uuid);

        $snapshot = [
            'tenant_id' => $settings['tenant_id'],
            'address_id' => $address['id'],
            'contact_id' => $address['contact_id'],
            'order_type_id' => $settings['order_type_id'],
            'currency_id' => $settings['currency_id'],
            'vat_rate_id' => $settings['vat_rate_id'],
            'result_type_id' => $test ? null : $settings['result_type_id'],
            'auto_send' => ! $test && ($settings['auto_send'] ?? false),
            'lines' => $preview['invoice_lines'],
            'members' => collect($preview['groups'])->flatMap(fn ($g) => $g['active']->map(fn ($m) => [
                'group_id' => $g['group']->id, 'label' => $m->source_label, 'net_cents' => $m->net_cents,
            ]))->values()->all(),
        ];
        $fingerprint = hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
        $key = $test ? hash('sha256', 'test:'.$cycleKey.':'.$fingerprint) : $cycleKey;
        $run = $plan->runs()->firstOrCreate(['run_key' => $key], [
            'run_date' => $date->toDateString(), 'mode' => $test ? 'test' : 'regular', 'snapshot' => $snapshot,
        ]);

        if ($run->snapshot != $snapshot) {
            throw new FluxException('Die Daten haben sich seit dem Übertragungsversuch geändert. Diesen Lauf bitte vor einer Freigabe prüfen.');
        }
        if ($run->completed_at !== null) {
            return $run;
        }

        try {
            $this->transfer($run, $at, $plan->cadence);
        } catch (FluxException $e) {
            $run->update(['error' => $e->getMessage()]);
            throw $e;
        }

        return $run;
    }

    private function requireCurrentLexoffice(FluxBillingPlan $plan, CarbonImmutable $today): void
    {
        $last = Cache::get(SyncLexofficeRecurringTemplates::LastRunCacheKey);
        if (! is_array($last) || ! empty($last['error']) || ! isset($last['result'], $last['finished_at'])
            || CarbonImmutable::parse($last['finished_at'])->lt($today)) {
            throw new FluxException('Für die automatische Abrechnung fehlt ein erfolgreicher Lexoffice-Abgleich von heute.');
        }
        // A grouped legacy line may not name the domain and may not be matched to the service.
        if (LexofficeRecurringTemplate::query()->where('customer_id', $plan->customer_id)
            ->where(fn ($q) => $q->active()->orWhereDate('last_execution_date', '>=', $today->toDateString()))->exists()) {
            throw new FluxException('Für diesen Kunden gibt es noch eine aktive oder heute ausgeführte Lexoffice-Serie.');
        }
    }

    private function transfer(FluxBillingRun $run, CarbonImmutable $at, string $cadence): void
    {
        $s = $run->snapshot;
        $address = $this->flux->salesOrderAddress($s['address_id']);
        $options = $this->flux->salesOrderOptions('subscription');
        if ($address['contact_id'] !== $s['contact_id'] || $options['currency_id'] !== $s['currency_id']
            || ! isset($options['types'][$s['order_type_id']], $options['rates'][$s['vat_rate_id']])) {
            throw new FluxException('Flux-Rechnungsadresse, Abo-Typ, Währung oder Steuersatz stimmt nicht mehr.');
        }
        $this->flux->validateSalesOrderTax([
            'contact_id' => $s['contact_id'], 'positions' => [['vat_rate_id' => $s['vat_rate_id']]],
        ]);
        $orderName = sprintf('WLS %s %d / %s', $run->mode === 'test' ? 'TEST' : 'Abo', $run->flux_billing_plan_id, $at->toDateString());
        $expected = [
            'uuid' => $run->id, 'tenant_id' => $s['tenant_id'], 'contact_id' => $s['contact_id'],
            'address_invoice_id' => $s['address_id'], 'currency_id' => $s['currency_id'],
            'order_type_id' => $s['order_type_id'], 'is_confirmed' => false, 'is_locked' => false,
            'commission' => $orderName,
        ];
        $scheduleUuid = Uuid::uuid5($run->id, 'schedule')->toString();
        $schedule = $run->mode === 'regular' ? $this->schedule($run, $at, $cadence, $scheduleUuid) : null;

        $found = $this->flux->findOrderByUuid($run->id);
        if ($found === null && $run->flux_order_id !== null) {
            throw new FluxException('Die bereits verknüpfte Vorlage fehlt in Flux. Es wird keine zweite angelegt.');
        }
        $order = $found ?? $this->flux->createOrder($expected + [
            'order_date' => $at->toDateString(),
            'system_delivery_date' => $cadence === 'monthly' ? $at->startOfMonth()->toDateString() : $at->subYearNoOverflow()->addDay()->toDateString(),
        ]);
        $remote = $this->flux->orderWithPositions($order['id'], true);
        $this->verifyOrder($remote, $run, $expected);
        $run->update(['flux_order_id' => $remote['id'], 'flux_order_number' => $remote['order_number']]);
        $schedules = $remote['schedules'];
        if ($schedule !== null) {
            $schedule['parameters']['orderId'] = $remote['id'];
        }
        if ($schedules !== [] && ($schedule === null || count($schedules) !== 1
            || ($schedules[0]['uuid'] ?? null) !== $scheduleUuid)) {
            throw new FluxException('Diese Flux-Vorlage hat einen unerwarteten Zeitplan. Es wurde nichts hinzugefügt.');
        }
        $wanted = [];
        foreach ($s['lines'] as $index => $line) {
            $uuid = Uuid::uuid5($run->id, 'group:'.$line['group_id'])->toString();
            $wanted[$uuid] = [
                'uuid' => $uuid, 'order_id' => $remote['id'], 'name' => $line['title'],
                'description' => $line['details'] === [] ? null : implode('<br>', array_map(e(...), $line['details'])),
                'amount' => 1, 'unit_price' => sprintf('%d.%02d', intdiv($line['net_cents'], 100), $line['net_cents'] % 100),
                'vat_rate_id' => $s['vat_rate_id'], 'is_free_text' => false, 'is_net' => true,
                'sort_number' => $index + 1, 'recalculate_order' => true,
            ];
        }
        $present = $this->verifyPositions($remote, $wanted);
        if ($schedules !== [] && count($present) !== count($wanted)) {
            throw new FluxException('Die bereits terminierte Vorlage ist unvollständig. Bitte direkt in Flux prüfen.');
        }
        foreach (array_diff_key($wanted, $present) as $line) {
            $result = $this->flux->createOrderPosition($line);
            if (($result['uuid'] ?? null) !== $line['uuid'] || ($result['order_id'] ?? null) !== $remote['id']) {
                throw new FluxException('Flux hat die Position nicht eindeutig bestätigt.');
            }
        }
        $remote = $this->flux->orderWithPositions($remote['id'], true);
        $this->verifyOrder($remote, $run, $expected);
        if (count($this->verifyPositions($remote, $wanted)) !== count($wanted)) {
            throw new FluxException('Die Flux-Vorlage konnte nicht vollständig bestätigt werden.');
        }

        if ($schedule !== null) {
            $schedules = $remote['schedules'];
            if ($schedules === []) {
                if (CarbonImmutable::now('Europe/Berlin')->gte($at->subMinutes(30))) {
                    throw new FluxException('Zu nah am Ausführungszeitpunkt. Der Zeitplan wurde nicht aktiviert.');
                }
                $this->flux->createSubscriptionSchedule($schedule + ['orders' => [$remote['id']], 'is_active' => false]);
                $schedules = $this->flux->orderWithPositions($remote['id'], true)['schedules'] ?? [];
            }
            $this->verifySchedule($schedules, $schedule);
            if ($schedules[0]['is_active'] === false) {
                if (CarbonImmutable::now('Europe/Berlin')->gte($at->subMinutes(30))) {
                    throw new FluxException('Zu nah am Ausführungszeitpunkt. Der Zeitplan bleibt inaktiv.');
                }
                $this->flux->activateSubscriptionSchedule($schedules[0]['id']);
                $schedules = $this->flux->orderWithPositions($remote['id'], true)['schedules'] ?? [];
                $this->verifySchedule($schedules, $schedule);
                if ($schedules[0]['is_active'] !== true) {
                    throw new FluxException('Flux hat die Aktivierung des Termins nicht bestätigt.');
                }
            }
        } elseif ($remote['schedules'] !== []) {
            throw new FluxException('Der Testentwurf darf keinen Zeitplan haben.');
        }

        $run->update([
            'flux_schedule_id' => $schedule === null ? null : $schedules[0]['id'],
            'completed_at' => now(), 'error' => null,
        ]);
    }

    private function verifyOrder(array $order, FluxBillingRun $run, array $expected): void
    {
        foreach ($expected as $key => $value) {
            if (($order[$key] ?? null) !== $value) {
                throw new FluxException('Die Antwort entspricht nicht der erwarteten Flux-Abo-Vorlage.');
            }
        }
        if (($run->flux_order_id !== null && $run->flux_order_id !== $order['id'])
            || ($order['state'] ?? null) !== 'draft' || ($order['created_from_id'] ?? null) !== null || ! empty($order['invoice_number'])
            || (($order['vat_rate_id'] ?? null) !== null && $order['vat_rate_id'] !== $run->snapshot['vat_rate_id'])
            || ! is_string($order['order_number'] ?? null) || trim($order['order_number']) === ''
            || ! is_array($order['order_positions'] ?? null) || ! is_array($order['schedules'] ?? null)) {
            throw new FluxException('Keine eindeutig prüfbare, noch nicht abgerechnete Flux-Vorlage.');
        }
    }

    private function verifyPositions(array $order, array $wanted): array
    {
        $seen = [];
        foreach ($order['order_positions'] as $row) {
            $uuid = $row['uuid'] ?? '';
            $want = $wanted[$uuid] ?? null;
            if ($want === null || isset($seen[$uuid]) || ($row['order_id'] ?? null) !== $order['id']
                || ($row['name'] ?? null) !== $want['name'] || (($row['description'] ?? null) ?: null) !== $want['description']
                || ($row['vat_rate_id'] ?? null) !== $want['vat_rate_id'] || ($row['is_net'] ?? null) !== true
                || ($row['is_free_text'] ?? null) !== false || ! empty($row['product_id']) || ! empty($row['parent_id'])
                || ! is_numeric($row['amount'] ?? null) || abs((float) $row['amount'] - 1) >= 0.0005
                || ! is_numeric($row['unit_net_price'] ?? null)
                || abs((float) $row['unit_net_price'] - (float) $want['unit_price']) >= 0.005
                || ! is_numeric($row['total_net_price'] ?? null)
                || abs((float) $row['total_net_price'] - (float) $want['unit_price']) >= 0.005) {
                throw new FluxException('Mindestens eine Position weicht von der freigegebenen Portal-Vorschau ab.');
            }
            $seen[$uuid] = true;
        }

        return $seen;
    }

    private function schedule(FluxBillingRun $run, CarbonImmutable $at, string $cadence, string $uuid): array
    {
        $s = $run->snapshot;
        $type = $this->flux->orderType($s['result_type_id']);
        if (($type['order_type_enum'] ?? null) !== 'order') {
            throw new FluxException('Der Flux-Folgeauftrag muss ein normaler Verkaufsauftrag sein.');
        }
        $layouts = $type['print_layouts'] ?? [];
        $invoiceLayouts = array_values(array_intersect(['invoice'], is_array($layouts) ? $layouts : []));
        if ($s['auto_send'] && ($invoiceLayouts === [] || ! is_int($type['email_template_id'] ?? null))) {
            throw new FluxException('Für den automatischen Versand fehlen Rechnungslayout oder E-Mail-Vorlage am Flux-Auftragstyp.');
        }

        return [
            'uuid' => $uuid, 'name' => 'ProcessSubscriptionOrder',
            'cron' => [
                'methods' => ['basic' => $cadence === 'monthly' ? 'lastDayOfMonth' : 'yearlyOn'],
                'parameters' => ['basic' => $cadence === 'monthly' ? ['10:00'] : [$at->month, $at->day, '10:00']],
            ],
            'timezone' => 'Europe/Berlin',
            'due_at' => $at->utc()->toDateTimeString(),
            'ends_at' => $at->endOfDay()->utc()->toDateTimeString(),
            'parameters' => [
                'orderId' => $run->flux_order_id, 'orderTypeId' => $s['result_type_id'],
                'autoPrint' => $s['auto_send'], 'autoSend' => $s['auto_send'],
                'emailTemplateId' => $s['auto_send'] ? $type['email_template_id'] : null,
                'printLayouts' => $s['auto_send'] ? $invoiceLayouts : [],
            ],
        ];
    }

    private function verifySchedule(array $rows, array $expected): void
    {
        $actual = $rows[0] ?? [];
        $params = $expected['parameters'];
        $dateMatches = fn ($key): bool => is_string($actual[$key] ?? null)
            && CarbonImmutable::parse($actual[$key], 'UTC')->eq(CarbonImmutable::parse($expected[$key], 'UTC'));
        if (count($rows) !== 1 || ! is_int($actual['id'] ?? null) || ($actual['uuid'] ?? null) !== $expected['uuid']
            || ! is_bool($actual['is_active'] ?? null) || ($actual['timezone'] ?? null) !== $expected['timezone']
            || ($actual['class'] ?? null) !== 'FluxErp\\Invokable\\ProcessSubscriptionOrder'
            || ($actual['cron'] ?? null) != $expected['cron'] || ! $dateMatches('due_at') || ! $dateMatches('ends_at')
            || data_get($actual, 'parameters.orderId') !== $params['orderId']
            || data_get($actual, 'parameters.orderTypeId') !== $params['orderTypeId']
            || (bool) data_get($actual, 'parameters.autoSend', false) !== $params['autoSend']
            || (bool) data_get($actual, 'parameters.autoPrint', false) !== $params['autoPrint']
            || data_get($actual, 'parameters.emailTemplateId') !== $params['emailTemplateId']
            || data_get($actual, 'parameters.printLayouts', []) !== $params['printLayouts']) {
            throw new FluxException('Flux hat den Zeitplan nicht eindeutig bestätigt. Bitte vor dem Lauf in Flux prüfen.');
        }
    }
}
