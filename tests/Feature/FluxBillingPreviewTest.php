<?php

use App\Actions\Flux\PreviewFluxBilling;
use App\Livewire\Billing\FluxBillingPreview;
use App\Models\Customer;
use App\Models\CustomerService;
use App\Models\Domain;
use App\Models\FluxBillingMember;
use App\Models\FluxBillingPlan;
use App\Models\LexofficeRecurringTemplate;
use App\Models\LexofficeRecurringTemplateItem;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 14:00', 'Europe/Berlin'));
    Http::preventStrayRequests();
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('omits empty and whitespace-only names from the customer picker', function (): void {
    $this->actingAs(User::factory()->create());
    Customer::factory()->company()->create(['company_name' => null]);
    Customer::factory()->company()->create(['company_name' => '   ']);
    $named = Customer::factory()->company()->create(['company_name' => '  Leuchtturm GmbH  ']);

    Livewire::test(FluxBillingPreview::class)
        ->assertViewHas('customerOptions', [['label' => 'Leuchtturm GmbH', 'value' => (string) $named->id]]);
});

it('renders a private preview and keeps the invoice title independent from the internal content', function (): void {
    $this->get(route('flux-billing.preview'))->assertRedirect(route('login'));
    $user = User::factory()->create();
    $customer = Customer::factory()->create();
    $domain = Domain::factory()->create(['customer_id' => $customer->id, 'name' => 'example-intern.de']);
    $other = Domain::factory()->create(['customer_id' => $customer->id, 'name' => 'example-weiter.de']);
    $this->actingAs($user)->get(route('flux-billing.preview'))->assertOk()->assertSee('Flux-Abo-Vorschau');

    $form = Livewire::test(FluxBillingPreview::class)
        ->set('customerId', (string) $customer->id)->call('createPlan')
        ->set('invoiceTitle', 'Pauschale Leuchtturm')->call('saveGroup')
        ->set('sourceId', (string) $domain->id)->set('memberPrice', '12,30')->call('addMember')
        ->assertHasNoErrors()->assertSee('Pauschale Leuchtturm')->assertSee('example-intern.de');
    $form->set('sourceId', (string) $other->id)->set('memberPrice', '7,70')->call('addMember')->assertHasNoErrors();

    $plan = FluxBillingPlan::query()->sole();
    $group = $plan->groups()->sole();
    $action = app(PreviewFluxBilling::class);
    $first = $action->forPlan($plan, FluxBillingPlan::today());
    expect($first['run']->toDateString())->toBe('2026-12-31')
        ->and($first['invoice_lines'])->toBe([['group_id' => $group->id, 'title' => 'Pauschale Leuchtturm', 'net_cents' => 2000, 'details' => []]]);
    $form->set('showMembers', true)->set('priceMode', 'fixed')->set('fixedPrice', '17,50')->call('saveGroup')->assertHasNoErrors();
    $second = $action->forPlan($plan->fresh(), FluxBillingPlan::today());
    expect($second['invoice_lines'])->toBe([['group_id' => $group->id, 'title' => 'Pauschale Leuchtturm', 'net_cents' => 1750, 'details' => ['example-intern.de', 'example-weiter.de']]]);

    $memberId = $group->members()->where('domain_id', $domain->id)->sole()->id;
    $form->call('endMember', $group->id, $memberId)->assertSee('Nicht mehr ab 31.12.2026');
    $third = $action->forPlan($plan->fresh(), FluxBillingPlan::today());
    expect($third['invoice_lines'])->toBe([['group_id' => $group->id, 'title' => 'Pauschale Leuchtturm', 'net_cents' => 1750, 'details' => ['example-weiter.de']]])
        ->and(FluxBillingMember::query()->count())->toBe(2)
        ->and(FluxBillingMember::findOrFail($memberId)->ends_before->toDateString())->toBe('2026-12-31');
    Http::assertNothingSent();
});

it('uses month end and the configured anniversary without charging on creation day', function (): void {
    $monthly = new FluxBillingPlan(['cadence' => 'monthly']);
    $annual = new FluxBillingPlan(['cadence' => 'annual', 'annual_anchor' => '2024-02-29']);
    expect($monthly->nextRun(CarbonImmutable::parse('2026-12-31', 'Europe/Berlin'))->toDateString())->toBe('2027-01-31')
        ->and($annual->nextRun(CarbonImmutable::parse('2027-01-01', 'Europe/Berlin'))->toDateString())->toBe('2027-02-28')
        ->and($annual->nextRun(CarbonImmutable::parse('2027-02-28', 'Europe/Berlin'))->toDateString())->toBe('2028-02-29');
});

it('does not expose a bundle for billing when a member is still in an active Lexoffice template', function (): void {
    $customer = Customer::factory()->create();
    $plan = FluxBillingPlan::query()->create(['customer_id' => $customer->id, 'cadence' => 'monthly']);
    $group = $plan->groups()->create(['invoice_title' => 'Gesamtpaket', 'fixed_net_cents' => 3000]);
    $domain = Domain::factory()->create(['customer_id' => $customer->id, 'name' => 'billing-lock.de']);
    $service = CustomerService::factory()->create(['customer_id' => $customer->id]);
    $template = LexofficeRecurringTemplate::factory()->create(['customer_id' => $customer->id, 'execution_status' => 'ACTIVE']);
    $line = LexofficeRecurringTemplateItem::factory()->create([
        'lexoffice_recurring_template_id' => $template->id,
        'description' => 'Domain: https://www.billing-lock.de/',
    ]);
    $action = app(PreviewFluxBilling::class);
    $action->add($plan, $group, 'domain', $domain->id, 1000);
    $action->add($plan, $group, 'service', $service->id, 1000);
    $result = $action->forPlan($plan, FluxBillingPlan::today());
    expect($result['invoice_lines'])->toBe([])
        ->and($result['groups'][0]['blockers'])->toHaveCount(1);

    $line->update(['description' => '', 'customer_service_id' => $service->id]);
    expect($action->forPlan($plan, FluxBillingPlan::today())['invoice_lines'])->toBe([]);

    $template->update(['execution_status' => 'PAUSED']);
    expect($action->forPlan($plan, FluxBillingPlan::today())['total_net_cents'])->toBe(3000);
    Http::assertNothingSent();
});

it('rejects domains from another customer and duplicate membership in another cadence', function (): void {
    $customer = Customer::factory()->create();
    $monthly = FluxBillingPlan::query()->create(['customer_id' => $customer->id, 'cadence' => 'monthly']);
    $annual = FluxBillingPlan::query()->create(['customer_id' => $customer->id, 'cadence' => 'annual', 'annual_anchor' => '2027-12-01']);
    $first = $monthly->groups()->create(['invoice_title' => 'Monat']);
    $second = $annual->groups()->create(['invoice_title' => 'Jahr']);
    $domain = Domain::factory()->create(['customer_id' => $customer->id]);
    $unrelated = Domain::factory()->create(['customer_id' => Customer::factory()->create()->id]);

    $action = app(PreviewFluxBilling::class);
    $action->add($monthly, $first, 'domain', $domain->id, 100);
    expect(fn () => $action->add($annual, $second, 'domain', $domain->id, 100))->toThrow(ValidationException::class);
    expect(fn () => $action->add($monthly, $first, 'domain', $unrelated->id, 100))->toThrow(ValidationException::class);
    expect(FluxBillingMember::query()->count())->toBe(1);
});

it('excludes a planned domain when its customer association changes after capture', function (): void {
    $customer = Customer::factory()->create();
    $plan = FluxBillingPlan::query()->create(['customer_id' => $customer->id, 'cadence' => 'monthly']);
    $group = $plan->groups()->create(['invoice_title' => 'Domainpauschale']);
    $domain = Domain::factory()->create(['customer_id' => $customer->id]);
    $action = app(PreviewFluxBilling::class);
    $action->add($plan, $group, 'domain', $domain->id, 100);
    $domain->update(['customer_id' => Customer::factory()->create()->id]);

    expect($action->forPlan($plan, FluxBillingPlan::today())['invoice_lines'])->toBe([]);
});
