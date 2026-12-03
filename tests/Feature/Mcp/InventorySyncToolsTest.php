<?php

use App\Actions\Lexoffice\SyncLexofficeRecurringTemplates;
use App\Jobs\RunRegistrarSync;
use App\Jobs\SyncLexofficeRecurringTemplatesJob;
use App\Mcp\Servers\PortalServer;
use App\Mcp\Tools\Lexoffice\LexofficeAbgleichStarten;
use App\Mcp\Tools\Registrar\DomainAbgleichStarten;
use App\Models\Domain;
use App\Models\RegistrarSync;
use App\Models\User;
use App\Support\Lexoffice\LexofficeClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    config([
        'services.autodns' => ['endpoint' => 'https://registrar.example.test/v1/', 'username' => 'test', 'password' => 'test', 'context' => '4'],
        'services.resellerinterface' => [],
        'services.lexoffice.request_interval_ms' => 0,
    ]);

    $this->app->instance(LexofficeClient::class, new LexofficeClient('test-token'));
    $this->user = User::factory()->create();
    Http::preventStrayRequests();
});

it('lists both triggers and puts one job per source on the queue without contacting providers', function (): void {
    Queue::fake();
    Http::fake();

    $token = $this->user->createToken('Test')->plainTextToken;
    $result = $this->withToken($token)->postJson(route('mcp.portal'), [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list',
    ])->assertOk()->json('result.tools');

    expect(array_column($result, 'name'))->toContain('domain-abgleich-starten', 'lexoffice-abgleich-starten');

    foreach ([DomainAbgleichStarten::class, LexofficeAbgleichStarten::class, DomainAbgleichStarten::class] as $tool) {
        PortalServer::actingAs($this->user)->tool($tool)->assertOk()->assertSee('angefordert');
    }

    Queue::assertPushedOn('inventory-sync', RunRegistrarSync::class);
    Queue::assertPushedOn('inventory-sync', SyncLexofficeRecurringTemplatesJob::class);
    Queue::assertPushed(RunRegistrarSync::class, 1);
    Queue::assertPushed(SyncLexofficeRecurringTemplatesJob::class, 1);
    Http::assertNothingSent();
});

it('does not queue a sync when the requested integration is not configured', function (): void {
    Queue::fake();
    config(['services.autodns' => []]);
    $this->app->instance(LexofficeClient::class, new LexofficeClient(''));

    PortalServer::actingAs($this->user)->tool(DomainAbgleichStarten::class)->assertHasErrors();
    PortalServer::actingAs($this->user)->tool(LexofficeAbgleichStarten::class)->assertHasErrors();

    Queue::assertNothingPushed();
});

it('runs the existing registrar importer and records a manual run', function (): void {
    Http::fake(fn () => Http::response([
        'stid' => 'test',
        'status' => ['code' => 'S0301', 'type' => 'SUCCESS', 'text' => 'ok'],
        'data' => [['name' => 'beispiel.de']],
    ]));

    (new RunRegistrarSync)->handle();

    expect(Domain::query()->where('name', 'beispiel.de')->exists())->toBeTrue()
        ->and(RegistrarSync::query()->sole()->trigger)->toBe('manual');
});

it('runs the existing Lexoffice importer using only GET requests and records the result', function (): void {
    Http::fake(fn () => Http::response(['content' => [], 'totalPages' => 0, 'totalElements' => 0]));

    (new SyncLexofficeRecurringTemplatesJob)->handle(app(SyncLexofficeRecurringTemplates::class));

    expect(Cache::get(SyncLexofficeRecurringTemplates::LastRunCacheKey)['result']['templates'])->toBe(0);
    expect(Http::recorded())->not->toBeEmpty();
    expect(Http::recorded(fn (Request $request): bool => $request->method() !== 'GET'))->toBeEmpty();
});

it('blocks a scheduled run while the same importer is already locked', function (): void {
    Http::fake();
    $lock = Cache::lock(SyncLexofficeRecurringTemplates::RunLockKey, 60);
    expect($lock->get())->toBeTrue();

    try {
        $this->artisan('lexoffice:serienrechnungen')->assertFailed();
    } finally {
        $lock->release();
    }

    Http::assertNothingSent();
    expect(Cache::has(SyncLexofficeRecurringTemplates::LastRunCacheKey))->toBeFalse();
});
