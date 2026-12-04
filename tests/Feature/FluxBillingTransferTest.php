<?php

use App\Actions\Flux\AutoAssignBillingDomains;
use App\Actions\Flux\PreviewFluxBilling;
use App\Actions\Flux\TransferFluxBillingRun;
use App\Actions\Lexoffice\SyncLexofficeRecurringTemplates;
use App\Livewire\Billing\FluxBillingPreview;
use App\Models\Customer;
use App\Models\CustomerService;
use App\Models\Domain;
use App\Models\FluxBillingPlan;
use App\Models\LexofficeRecurringTemplate;
use App\Models\User;
use App\Support\Flux\FluxClient;
use App\Support\Flux\FluxException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 14:00', 'Europe/Berlin'));
    Http::preventStrayRequests();
    app()->instance(FluxClient::class, new FluxClient([
        'base_url' => 'https://flux.weblab-studio.de/api', 'token' => 'test-only', 'tenant_id' => 1,
    ]));
});

afterEach(fn () => CarbonImmutable::setTestNow());

function fluxBillingPlan(): FluxBillingPlan
{
    $customer = Customer::factory()->create();
    $customer->forceFill(['flux_tenant_id' => 1, 'flux_contact_id' => 2, 'flux_contact_uuid' => '00000000-0000-4000-8000-000000000002', 'flux_billing_address' => ['id' => 3, 'name' => 'Testadresse']])->save();
    $plan = FluxBillingPlan::query()->create([
        'customer_id' => $customer->id, 'cadence' => 'monthly',
        'flux_settings' => [
            'tenant_id' => 1, 'address_id' => 3, 'address_name' => 'Testadresse', 'contact_id' => 2,
            'order_type_id' => 6, 'result_type_id' => 8, 'currency_id' => 1, 'vat_rate_id' => 13,
            'automatic' => true, 'auto_send' => false,
        ],
    ]);
    $group = $plan->groups()->create(['invoice_title' => 'Freier Titel']);
    $domain = Domain::factory()->create(['customer_id' => $customer->id, 'name' => 'example-intern.de']);
    app(PreviewFluxBilling::class)->add($plan, $group, 'domain', $domain->id, 1000);

    return $plan;
}

function fakeFluxBilling(bool $lostOrder = false, bool $unexpectedPosition = false, bool $badSchedule = false): object
{
    $state = (object) ['order' => null, 'lines' => [], 'schedule' => null, 'activation' => 0, 'creates' => 0];
    $record = fn ($row) => Http::response(['data' => $row]);
    $page = fn ($rows) => $record(['data' => $rows, 'total' => count($rows)]);
    Http::fake(function (Request $r) use ($state, $record, $page, $lostOrder, $unexpectedPosition, $badSchedule) {
        $path = parse_url($r->url(), PHP_URL_PATH);
        $type = ['id' => 8, 'name' => 'Monatsrechnung', 'is_active' => true, 'order_type_enum' => 'order', 'print_layouts' => ['invoice'], 'email_template_id' => null];

        return match ([$r->method(), $path]) {
            ['GET', '/api/addresses/3'] => $record([
                'id' => 3, 'contact_id' => 2, 'is_active' => true, 'is_invoice_address' => true, 'name' => 'Testadresse',
            ]),
            ['GET', '/api/order-types'] => $page([$type, ['id' => 6, 'name' => 'ABO Monat', 'is_active' => true, 'order_type_enum' => 'subscription']]),
            ['GET', '/api/order-types/8'] => $record($type),
            ['GET', '/api/currencies'] => $page([['id' => 1, 'iso' => 'EUR']]),
            ['GET', '/api/vat-rates'] => $page([['id' => 13, 'is_sales' => true, 'name' => '19%']]),
            ['GET', '/api/contacts/2'] => $record(['id' => 2, 'uuid' => '00000000-0000-4000-8000-000000000002', 'invoice_address_id' => 3, 'vat_rate_id' => null]),
            ['GET', '/api/orders'] => $page($state->order ? [$state->order] : []),
            ['POST', '/api/orders'] => (function () use ($r, $state, $record, $lostOrder): mixed {
                $state->creates++;
                $state->order = $r->data() + ['id' => 900, 'order_number' => 'WLS-900', 'state' => 'draft'];
                if ($lostOrder) {
                    throw new ConnectionException('simulated lost create response');
                }

                return $record($state->order);
            })(),
            ['GET', '/api/orders/900'] => $record($state->order + [
                'order_positions' => $unexpectedPosition ? [['uuid' => 'unexpected']] : $state->lines,
                'schedules' => $state->schedule === null ? [] : [$state->schedule],
            ]),
            ['POST', '/api/order-positions'] => (function () use ($r, $state, $record): mixed {
                $row = $r->data() + ['id' => count($state->lines) + 1, 'unit_net_price' => $r['unit_price'], 'total_net_price' => $r['unit_price']];
                $state->lines[] = $row;

                return $record($row);
            })(),
            ['POST', '/api/schedules'] => (function () use ($r, $state, $record, $badSchedule): mixed {
                $state->schedule = $r->data() + ['id' => 789, 'class' => 'FluxErp\\Invokable\\ProcessSubscriptionOrder'];
                if ($badSchedule) {
                    $state->schedule['parameters']['autoSend'] = true;
                }

                return $record($state->schedule);
            })(),
            ['PUT', '/api/schedules'] => (function () use ($r, $state, $record): mixed {
                $state->activation++;
                $state->schedule['is_active'] = $r['is_active'];

                return $record($state->schedule);
            })(),
            default => Http::response([], 404),
        };
    });

    return $state;
}

function markFluxBillingDay(): void
{
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-31 06:00', 'Europe/Berlin'));
    config(['services.flux.allow_billing_runs' => true]);
    Cache::put(SyncLexofficeRecurringTemplates::LastRunCacheKey, [
        'finished_at' => '2026-12-31T04:45:00+01:00', 'result' => [],
    ]);
}

it('transfers exactly one draft from the portal, never schedules it, and does not send its hidden domains', function (): void {
    $plan = fluxBillingPlan();
    $state = fakeFluxBilling();
    $this->actingAs(User::factory()->create());
    Livewire::withQueryParams(['abo' => (string) $plan->id])->test(FluxBillingPreview::class)
        ->assertSee('Testadresse')
        ->call('sendTestDraft')->assertHasNoErrors()->assertSee('WLS-900')
        ->call('sendTestDraft')->assertHasNoErrors();
    $run = $plan->runs()->sole();
    expect($run->flux_schedule_id)->toBeNull()->and($run->completed_at)->not->toBeNull()
        ->and($run->snapshot['members'][0]['label'])->toBe('example-intern.de')
        ->and($state->creates)->toBe(1)->and($state->lines)->toHaveCount(1)
        ->and($state->lines[0]['name'])->toBe('Freier Titel')->and($state->lines[0]['description'])->toBeNull();
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/schedules') || str_contains($r->body(), 'example-intern.de'));
});

it('blocks an Abo if its saved Flux contact belongs to another Portal customer', function (): void {
    $plan = fluxBillingPlan();
    $plan->update(['flux_settings' => array_replace($plan->flux_settings, ['contact_id' => 999])]);
    $state = fakeFluxBilling();

    expect(fn () => app(TransferFluxBillingRun::class)->handle($plan))->toThrow(FluxException::class, 'nicht eindeutig');
    expect($state->creates)->toBe(0);
    Http::assertNothingSent();
});

it('recovers a lost remote create response without duplicating and includes only explicitly visible details', function (): void {
    $plan = fluxBillingPlan();
    $plan->groups()->sole()->update(['show_members' => true]);
    $state = fakeFluxBilling(lostOrder: true);
    $transfer = app(TransferFluxBillingRun::class);
    expect(fn () => $transfer->handle($plan))->toThrow(FluxException::class);
    expect($transfer->handle($plan)->completed_at)->not->toBeNull();
    expect($state->creates)->toBe(1)->and($state->lines[0]['description'])->toBe('example-intern.de');
});

it('does not add positions if the Flux draft already has unmanaged content', function (): void {
    $plan = fluxBillingPlan();
    fakeFluxBilling(unexpectedPosition: true);
    expect(fn () => app(TransferFluxBillingRun::class)->handle($plan))->toThrow(FluxException::class);
    Http::assertNotSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), 'order-positions'));
});

it('keeps new domains out until their next cycle, only assigns by a configured customer service, and does not re-add removals', function (): void {
    $plan = fluxBillingPlan();
    $group = $plan->groups()->sole();
    $service = CustomerService::factory()->create(['customer_id' => $plan->customer_id]);
    $group->update(['auto_domain_service_id' => $service->id, 'auto_domain_net_cents' => 200]);
    $domain = Domain::factory()->create(['customer_id' => $plan->customer_id, 'customer_service_id' => $service->id]);
    Domain::factory()->create(['customer_id' => $plan->customer_id]);
    markFluxBillingDay();
    $assign = app(AutoAssignBillingDomains::class);
    expect($assign->handle($plan))->toBe(1);
    $member = $group->members()->where('domain_id', $domain->id)->sole();
    expect($member->starts_on->toDateString())->toBe('2027-01-31');
    app(PreviewFluxBilling::class)->end($plan, $group, $member->id);
    expect($assign->handle($plan))->toBe(0);
});

it('only activates a verified regular Flux schedule for the current month-end, once, without enabling mail', function (): void {
    $plan = fluxBillingPlan();
    $state = fakeFluxBilling();
    $transfer = app(TransferFluxBillingRun::class);
    expect($transfer->handle($plan, false))->toBeNull();
    markFluxBillingDay();
    $run = $transfer->handle($plan, false);
    expect($run->flux_schedule_id)->toBe(789)
        ->and($state->schedule['due_at'])->toBe('2026-12-31 09:00:00')
        ->and($state->schedule['ends_at'])->toBe('2026-12-31 22:59:59')
        ->and($state->schedule['parameters']['autoSend'])->toBeFalse()
        ->and($state->activation)->toBe(1)
        ->and($transfer->handle($plan, false)->id)->toBe($run->id);
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/schedules') && $r['is_active'] === false);
});

it('keeps a schedule inactive if the readback has unexpected dispatch parameters', function (): void {
    $plan = fluxBillingPlan();
    $state = fakeFluxBilling(badSchedule: true);
    markFluxBillingDay();
    expect(fn () => app(TransferFluxBillingRun::class)->handle($plan, false))->toThrow(FluxException::class);
    expect($state->activation)->toBe(0)->and($state->schedule['is_active'])->toBeFalse();
});

it('blocks live scheduling when a Lexoffice series could duplicate the bill', function (): void {
    $plan = fluxBillingPlan();
    markFluxBillingDay();
    LexofficeRecurringTemplate::factory()->create(['execution_status' => 'ACTIVE', 'customer_id' => $plan->customer_id]);
    expect(fn () => app(TransferFluxBillingRun::class)->handle($plan, false))->toThrow(FluxException::class);
    Http::assertNothingSent();
});
