<?php

use App\Actions\Flux\SyncFluxCustomers;
use App\Jobs\SyncFluxCustomersJob;
use App\Livewire\Customers\FluxCustomerReconciliation;
use App\Mcp\Servers\PortalServer;
use App\Mcp\Tools\Flux\FluxKundenabgleichStarten;
use App\Mcp\Tools\Flux\FluxKundenabgleichStatus;
use App\Models\Customer;
use App\Models\User;
use App\Support\Flux\FluxClient;
use App\Support\Flux\FluxException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

function fluxCustomerFixture(int $id, string $number, string $name, int $addressId, string $city = 'Kempten'): array
{
    return [
        [
            'id' => $id, 'uuid' => sprintf('00000000-0000-4000-8000-%012d', $id), 'customer_number' => $number,
            'created_at' => '2026-12-05T00:00:00Z', 'main_address_id' => $addressId + 100, 'invoice_address_id' => $addressId,
        ],
        [
            'id' => $addressId, 'contact_id' => $id, 'company' => $name, 'name' => $name, 'city' => $city,
            'street' => 'Teststraße 1', 'zip' => '87435', 'is_active' => true, 'is_invoice_address' => true,
            'password' => 'never-store-this-field',
        ],
    ];
}

function fakeFluxCustomers(array $fixtures, bool $incomplete = false): void
{
    app()->instance(FluxClient::class, new FluxClient([
        'base_url' => 'https://flux.weblab-studio.de/api', 'token' => 'test-only', 'tenant_id' => 1,
    ]));
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(function (Request $request) use ($fixtures, $incomplete) {
        expect($request->method())->toBe('GET');
        $column = str_contains($request->url(), '/addresses') ? 1 : 0;
        $rows = array_column($fixtures, $column);
        parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
        $page = (int) ($query['page'] ?? 0);

        return Http::response(['data' => [
            'current_page' => $page, 'last_page' => max(1, count($rows)),
            'total' => count($rows) + ($incomplete ? 1 : 0), 'data' => array_slice($rows, $page - 1, 1),
        ]]);
    });
}

it('links only a unique exact name and number and refreshes the designated address by UUID', function (): void {
    $match = Customer::factory()->company()->create(['company_name' => 'Leuchtturm GmbH']);
    $nameOnly = Customer::factory()->company()->create(['company_name' => 'Nord GmbH']);
    $duplicate = Customer::factory()->company()->create(['company_name' => 'Süd GmbH']);
    fakeFluxCustomers([
        fluxCustomerFixture(40, $match->customer_number, 'Leuchtturm GmbH', 3),
        fluxCustomerFixture(41, 'NV-2000', 'Nord GmbH', 4),
        fluxCustomerFixture(42, $duplicate->customer_number, 'Süd GmbH', 5),
        fluxCustomerFixture(43, 'NV-4000', 'Süd GmbH', 6),
    ]);
    $sync = app(SyncFluxCustomers::class);
    expect($sync->handle(false)['linked'])->toBe(1)
        ->and($match->fresh()->flux_contact_id)->toBeNull()
        ->and($sync->handle(true)['review'])->toBe(2)
        ->and($nameOnly->fresh()->flux_contact_id)->toBeNull()
        ->and($duplicate->fresh()->flux_contact_id)->toBeNull()
        ->and($match->fresh()->flux_contact_id)->toBe(40)
        ->and($match->fresh()->flux_billing_address)->not->toHaveKey('password');

    fakeFluxCustomers([fluxCustomerFixture(40, 'renumbered', 'Geänderter Name GmbH', 12, 'Ulm')]);
    expect(app(SyncFluxCustomers::class)->handle(true)['refreshed'])->toBe(1)
        ->and($match->fresh()->flux_billing_address['city'])->toBe('Ulm')
        ->and($match->fresh()->flux_billing_address['id'])->toBe(12)
        ->and($match->fresh()->company_name)->toBe('Leuchtturm GmbH');
});

it('does not create customers from generic contacts, archived matches, or incomplete directories', function (): void {
    $archived = Customer::factory()->company()->archived()->create(['company_name' => 'Archiv GmbH']);
    $fixtures = [
        fluxCustomerFixture(40, 'KD-00999', 'Neue GmbH', 20),
        fluxCustomerFixture(41, '10011', 'Lieferant GmbH', 21),
        fluxCustomerFixture(42, $archived->customer_number, 'Archiv GmbH', 22),
    ];
    $since = CarbonImmutable::parse('2026-12-04T00:00:00Z');
    fakeFluxCustomers($fixtures, incomplete: true);
    expect(fn () => app(SyncFluxCustomers::class)->handle(true, $since))->toThrow(FluxException::class);
    expect(Customer::count())->toBe(1);
    fakeFluxCustomers($fixtures);
    expect(app(SyncFluxCustomers::class)->handle(true, $since)['imported'])->toBe(1)
        ->and(Customer::query()->where('company_name', 'Neue GmbH')->sole()->flux_contact_id)->toBe(40)
        ->and(app(SyncFluxCustomers::class)->handle(true, $since)['imported'])->toBe(0)
        ->and(Customer::count())->toBe(2);
});

it('exposes an authenticated MCP trigger and returns only aggregated results after the job', function (): void {
    $customer = Customer::factory()->company()->create(['company_name' => 'Leuchtturm GmbH']);
    fakeFluxCustomers([fluxCustomerFixture(40, $customer->customer_number, 'Leuchtturm GmbH', 3)]);
    Queue::fake();
    $user = User::factory()->create();
    $token = $user->createToken('Test')->plainTextToken;
    $list = $this->withToken($token)->postJson(route('mcp.portal'), [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list',
    ])->assertOk()->json('result.tools');
    expect(array_column($list, 'name'))->toContain('flux-kundenabgleich-starten', 'flux-kundenabgleich-status');

    PortalServer::actingAs($user)->tool(FluxKundenabgleichStarten::class)->assertOk()->assertSee('angefordert');
    PortalServer::actingAs($user)->tool(FluxKundenabgleichStarten::class)->assertOk()->assertSee('angefordert');
    Queue::assertPushedOn('inventory-sync', SyncFluxCustomersJob::class);
    Queue::assertPushed(SyncFluxCustomersJob::class, 1);
    Http::assertNothingSent();

    (new SyncFluxCustomersJob)->handle(app(SyncFluxCustomers::class));

    PortalServer::actingAs($user)->tool(FluxKundenabgleichStatus::class)->assertOk()
        ->assertSee('abgeschlossen')->assertSee('linked')->assertDontSee('Leuchtturm');
    expect($customer->fresh()->flux_contact_id)->toBe(40);
});

it('offers a deliberate import for a verified customer outside the WLS numbering series', function (): void {
    fakeFluxCustomers([fluxCustomerFixture(40, '85001', 'Neuer Betrieb GmbH', 20)]);
    $this->actingAs(User::factory()->create());
    Livewire::test(FluxCustomerReconciliation::class)
        ->call('startImport')->set('search', 'Neuer Betrieb')->call('searchFlux')
        ->call('link', 40)->assertSee('Neuer Portal-Kunde aus Flux übernommen.');
    expect(Customer::query()->where('company_name', 'Neuer Betrieb GmbH')->sole()->flux_contact_id)->toBe(40);
});

it('supports deliberate links and keeps a claimed Flux contact out of subsequent matches', function (): void {
    $a = Customer::factory()->company()->create(['company_name' => 'Vergleich GmbH']);
    $b = Customer::factory()->company()->create(['company_name' => 'Vergleich Vertrieb']);
    [$remote, $address] = fluxCustomerFixture(40, '999', 'Vergleich GmbH', 20);
    fakeFluxCustomers([[$remote, $address]]);
    $this->get(route('customers.flux'))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create());
    Livewire::test(FluxCustomerReconciliation::class)
        ->call('inspectCustomer', $a->id)->call('searchFlux')->assertSee('Teststraße 1')
        ->call('link', 40)->assertSee('Geprüfte Zuordnung gespeichert.');
    expect($a->fresh()->flux_contact_uuid)->toBe($remote['uuid'])
        ->and(fn () => app(SyncFluxCustomers::class)->handle(true, confirmed: [$b->id, 40, $remote['uuid']]))
        ->toThrow(FluxException::class);
});
