<?php

use App\Livewire\System\FluxOrderForm;
use App\Models\FluxOrderSubmission;
use App\Models\IntegrationCredential;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

function fakeFluxOrders(bool $interruptAfterFirstPosition = false): object
{
    IntegrationCredential::query()->create([
        'provider' => 'flux',
        'credentials' => [
            'base_url' => 'https://flux.weblab-studio.de/api',
            'tenant_id' => '7',
            'token' => 'synthetic-order-test-token',
        ],
    ]);
    $state = (object) [
        'orders' => [],
        'positions' => [],
        'postOrders' => 0,
        'postPositions' => 0,
    ];
    $address = [
        'id' => 18, 'contact_id' => 4, 'name' => 'Muster GmbH',
        'is_active' => true, 'is_main_address' => true, 'is_invoice_address' => true,
        'zip' => '12345', 'city' => 'Musterstadt',
    ];
    Http::preventStrayRequests();
    Http::fake(function (Request $request) use ($state, $address, $interruptAfterFirstPosition) {
        expect($request->hasHeader('Authorization', 'Bearer synthetic-order-test-token'))->toBeTrue();
        $path = parse_url($request->url(), PHP_URL_PATH);
        $record = fn (array $row) => Http::response(['status' => 200, 'data' => $row]);
        $list = fn (array $rows) => $record(['data' => array_values($rows)]);
        if ($request->method() === 'GET') {
            return match ($path) {
                '/api/order-types' => $list([
                    ['id' => 1, 'name' => 'Auftrag', 'order_type_enum' => 'order', 'is_active' => true],
                    ['id' => 2, 'name' => 'Einkauf', 'order_type_enum' => 'purchase', 'is_active' => true],
                ]),
                '/api/currencies' => $list([['id' => 11, 'iso' => 'EUR']]),
                '/api/vat-rates' => $list([['id' => 19, 'name' => '19 %', 'is_sales' => true]]),
                '/api/addresses' => $list([$address]),
                '/api/addresses/18' => $record($address),
                '/api/contacts/4' => $record(['id' => 4, 'vat_rate_id' => null]),
                '/api/orders' => $list($state->orders),
                '/api/orders/15' => $record(array_values($state->orders)[0] + ['order_positions' => array_values($state->positions)]),
                default => throw new RuntimeException('Unexpected GET '.$path),
            };
        }

        expect($request->method())->toBe('POST');
        if ($path === '/api/orders') {
            $state->postOrders++;
            $data = $request->data();
            expect($data)->toMatchArray([
                'tenant_id' => 7, 'address_invoice_id' => 18, 'contact_id' => 4,
                'order_type_id' => 1, 'currency_id' => 11, 'is_confirmed' => false,
                'commission' => 'Website-Relaunch',
            ]);
            $state->orders[$data['uuid']] = $data + ['id' => 15, 'order_number' => 'A-TEST-1', 'state' => 'draft'];

            return $record($state->orders[$data['uuid']]);
        }
        if ($path === '/api/order-positions') {
            $state->postPositions++;
            $data = $request->data();
            expect($data)->toMatchArray([
                'tenant_id' => 7, 'order_id' => 15, 'vat_rate_id' => 19,
                'is_net' => true, 'recalculate_order' => true,
                'name' => 'Webentwicklung', 'amount' => '2.5', 'unit_price' => '75.90',
            ]);
            $state->positions[$data['uuid']] = $data + ['id' => 30, 'unit_net_price' => 75.90];
            if ($interruptAfterFirstPosition && $state->postPositions === 1) {
                return Http::response([], 503);
            }

            return $record($state->positions[$data['uuid']]);
        }

        throw new RuntimeException('Unexpected POST '.$path);
    });

    return $state;
}

function filledFluxOrderForm(): mixed
{
    return Livewire::test(FluxOrderForm::class)
        ->set('search', 'Muster')
        ->call('findAddresses')
        ->set('addressId', '18')
        ->set('orderTypeId', '1')
        ->set('title', 'Website-Relaunch')
        ->set('lines.0.name', 'Webentwicklung')
        ->set('lines.0.amount', '2,5')
        ->set('lines.0.unit_price', '75,90')
        ->set('lines.0.vat_rate_id', '19');
}

it('links the authenticated portal route and keeps it private', function (): void {
    $this->get(route('flux-orders.create'))->assertRedirect(route('login'));
    fakeFluxOrders();
    $this->actingAs(User::factory()->create())
        ->get(route('flux-orders.create'))
        ->assertOk()
        ->assertSee('Flux-Kunde suchen')
        ->assertSee('Auftrag in WLS Flux anlegen');
});

it('creates and verifies one unconfirmed Flux sales order with a net position', function (): void {
    $state = fakeFluxOrders();
    $this->actingAs(User::factory()->create());
    filledFluxOrderForm()->call('submit')->assertHasNoErrors()
        ->assertSee('A-TEST-1')->call('submit')->assertSee('bereits angelegt');
    $submission = FluxOrderSubmission::query()->sole();
    expect($submission->completed_at)->not->toBeNull()
        ->and($submission->flux_order_id)->toBe(15)
        ->and($state->postOrders)->toBe(1)
        ->and($state->postPositions)->toBe(1);
});

it('reconciles an interrupted position without posting it twice', function (): void {
    $state = fakeFluxOrders(true);
    $this->actingAs(User::factory()->create());
    $form = filledFluxOrderForm()->call('submit');
    $submission = FluxOrderSubmission::query()->sole();
    expect($submission->completed_at)->toBeNull();
    $form->call('resume', $submission->id)->assertSee('A-TEST-1');
    expect($submission->fresh()->completed_at)->not->toBeNull()
        ->and($state->postOrders)->toBe(1)
        ->and($state->postPositions)->toBe(1);
});

it('rejects invalid quantities and non-sales order types before any write', function (): void {
    $state = fakeFluxOrders();
    $this->actingAs(User::factory()->create());
    filledFluxOrderForm()->set('lines.0.amount', '0')->call('submit')->assertHasErrors(['lines.0.amount']);
    filledFluxOrderForm()->set('orderTypeId', '2')->call('submit')->assertHasErrors(['orderTypeId']);
    expect(FluxOrderSubmission::query()->count())->toBe(0)->and($state->postOrders)->toBe(0);
});

it('does not let another portal user resume a submission', function (): void {
    $state = fakeFluxOrders(true);
    $this->actingAs(User::factory()->create());
    filledFluxOrderForm()->call('submit');
    $submission = FluxOrderSubmission::query()->sole();
    $this->actingAs(User::factory()->create());
    Livewire::test(FluxOrderForm::class)->call('resume', $submission->id)->assertStatus(404);
    expect($state->postOrders)->toBe(1)->and($state->postPositions)->toBe(1);
});
