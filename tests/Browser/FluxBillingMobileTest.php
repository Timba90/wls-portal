<?php

use App\Actions\Flux\PreviewFluxBilling;
use App\Models\Customer;
use App\Models\Domain;
use App\Models\FluxBillingPlan;
use App\Models\User;

it('finds a customer by name on mobile without showing customer numbers', function (): void {
    $this->actingAs(User::factory()->create());
    $customer = Customer::factory()->company()->create(['company_name' => 'Leuchtturm Medien GmbH']);
    Customer::factory()->company()->create(['company_name' => 'Nordstern Studio GmbH']);
    Customer::factory()->company()->create(['company_name' => null]);
    $plan = FluxBillingPlan::query()->create(['customer_id' => $customer->id, 'cadence' => 'monthly']);
    $group = $plan->groups()->create(['invoice_title' => str_repeat('Sammelposition', 10), 'show_members' => true]);
    $domain = Domain::factory()->create(['customer_id' => $customer->id, 'name' => str_repeat('l', 62).'.de']);
    app(PreviewFluxBilling::class)->add($plan, $group, 'domain', $domain->id, 1250);

    visit('/flux-abo-vorschau')
        ->resize(375, 812)
        ->assertVisible('[data-testid="flux-customer-picker"] button')
        ->click('[data-testid="flux-customer-picker"] button')
        ->assertSee('Nordstern Studio GmbH')
        ->assertScript("Array.from(document.querySelectorAll('[role=option]')).map(option => option.textContent.trim()).join('|')", 'Leuchtturm Medien GmbH|Nordstern Studio GmbH')
        ->assertDontSee($customer->customer_number)
        ->fill('[x-ref="search"]', 'Leuchtturm')
        ->assertDontSee('Nordstern Studio GmbH')
        ->click('[role="option"]')
        ->click('Plan anlegen oder öffnen')
        ->assertSee('Der vorhandene Abrechnungsplan wurde geöffnet.')
        ->assertSee('Rechnungsansicht')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->assertScript("(() => { const customer = document.querySelector('[data-testid=flux-customer-picker] [x-ref=button]').getBoundingClientRect(); const cadence = document.querySelector('[data-testid=flux-cadence]').getBoundingClientRect(); return cadence.top > customer.bottom && Math.abs(customer.height - cadence.height) < 1; })()")
        ->resize(1440, 900)
        ->assertScript("(() => { const customer = document.querySelector('[data-testid=flux-customer-picker] [x-ref=button]').getBoundingClientRect(); const cadence = document.querySelector('[data-testid=flux-cadence]').getBoundingClientRect(); return Math.abs(customer.top - cadence.top) < 1 && Math.abs(customer.height - cadence.height) < 1; })()")
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->assertNoJavaScriptErrors();
});
