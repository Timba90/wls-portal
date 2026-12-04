<div>
    <x-page title="Flux-Abo-Vorschau" subtitle="Domains und Leistungen verwalten, Abo-Läufe prüfen und unversendete Flux-Testentwürfe anlegen.">
        @if ($feedback)
            <p role="status" class="mb-4 rounded-lg border px-4 py-3 text-sm">{{ $feedback }}</p>
        @endif
        <x-errors title="Bitte die Eingaben prüfen" />

        <div class="min-w-0 space-y-5">
            <x-card>
                <x-slot:header><h2 class="font-semibold">Abrechnungspläne</h2></x-slot:header>
                <form wire:submit="createPlan" @class(['grid min-w-0 items-start gap-4 md:grid-cols-2', 'xl:grid-cols-3' => $cadence === 'annual'])>
                    <div class="min-w-0 [&_[x-ref=button]]:min-h-11" data-testid="flux-customer-picker">
                        <x-select.styled wire:model="customerId" label="Kunde auswählen" placeholder="Kundenname suchen oder auswählen"
                                         :options="$customerOptions" searchable required />
                    </div>
                    <div class="min-w-0">
                        <x-select.native wire:model.live="cadence" label="Abrechnung" class="min-h-11" data-testid="flux-cadence">
                            <option value="monthly">Monatlich zum Monatsende</option>
                            <option value="annual">Jährlich zum vereinbarten Termin</option>
                        </x-select.native>
                    </div>
                    @if ($cadence === 'annual')
                        <div class="min-w-0">
                            <x-input type="date" wire:model="annualAnchor" label="Erster Jahrestermin" class="min-h-11" required />
                        </div>
                    @endif
                    <div class="col-span-full">
                        <x-button type="submit" class="w-full sm:w-auto" wire:loading.attr="disabled">Plan anlegen oder öffnen</x-button>
                    </div>
                </form>

                @if ($plans->isNotEmpty())
                    <div class="mt-5 border-t border-line pt-4">
                        <h3 class="mb-2 text-sm font-semibold">Vorhandene Pläne</h3>
                        <div class="grid gap-2 sm:flex sm:flex-wrap">
                            @foreach ($plans as $option)
                                <button type="button" wire:key="plan-{{ $option->id }}" wire:click="choosePlan({{ $option->id }})"
                                        aria-pressed="{{ $plan?->id === $option->id ? 'true' : 'false' }}"
                                        class="min-h-11 min-w-0 max-w-full rounded-md border border-line px-3 py-2 text-left text-sm wrap-anywhere aria-pressed:border-accent aria-pressed:bg-accent/10 aria-pressed:font-semibold">
                                    {{ $option->customer?->displayName() }} · {{ $option->cadence === 'monthly' ? 'Monat' : 'Jahr' }}
                                </button>
                            @endforeach
                        </div>
                    </div>
                @endif
            </x-card>

            @if ($plan && $result)
                <x-card>
                    <x-slot:header><h2 class="font-semibold">Flux-Anbindung und Testlauf</h2></x-slot:header>
                    <p class="mb-3 text-sm">Wähle die Flux-Rechnungsadresse des richtigen Kunden und den Verkaufssteuersatz. Ein Test überträgt ausschließlich einen nicht terminierten Abo-Entwurf. Er erzeugt keine Rechnung und versendet keine E-Mail.</p>
                    <form wire:submit="lookupFluxOptions" class="mb-3 grid min-w-0 items-end gap-3 sm:grid-cols-[minmax(0,1fr)_auto]">
                        <x-input wire:model="fluxAddressSearch" label="Flux-Kundenname suchen" />
                        <x-button type="submit" wire:loading.attr="disabled">Adressen und Typen nachschlagen</x-button>
                    </form>
                    @foreach ($fluxAddressChoices as $choice)
                        <button class="mb-2 min-h-11 w-full max-w-full rounded-md border border-line px-3 py-2 text-left text-sm wrap-anywhere sm:mr-2 sm:w-auto" type="button" wire:key="flux-address-{{ $choice['id'] }}"
                                wire:click="chooseFluxAddress({{ $choice['id'] }})">{{ $choice['name'] }}</button>
                    @endforeach
                    @if ($fluxAboChoices)
                        <p class="mb-2 text-sm">Abo-Typen: {{ collect($fluxAboChoices)->map(fn ($name, $id) => $id.' '.$name)->implode(', ') }}.
                            Steuersätze: {{ collect($fluxVatChoices)->map(fn ($name, $id) => $id.' '.$name)->implode(', ') }}.
                            Folgeaufträge: {{ collect($fluxSalesChoices)->map(fn ($name, $id) => $id.' '.$name)->implode(', ') }}.</p>
                    @endif
                    <form wire:submit="saveFluxSettings" class="grid min-w-0 items-end gap-3 lg:grid-cols-2">
                        <x-input type="number" min="1" wire:model="fluxAddressId" label="Flux-Rechnungsadresse (ID)" required />
                        <x-input type="number" min="1" wire:model="fluxAboTypeId" label="Flux-Abo-Auftragstyp (ID)" required />
                        <x-input type="number" min="1" wire:model="fluxVatId" label="Flux-Verkaufssteuersatz (ID)" required />
                        <x-input type="number" min="1" wire:model="fluxSalesTypeId" label="Flux-Folgeauftragstyp (ID, für reguläre Läufe)" />
                        @if (config('services.flux.allow_billing_runs'))
                            <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="automatic" /> Automatische reguläre Läufe aktivieren</label>
                        @else
                            <p class="text-sm">Testbetrieb: Reguläre Läufe und Kundenversand sind aus.</p>
                        @endif
                        @if (config('services.flux.allow_billing_email'))
                            <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="autoSend" /> Rechnungen aus regulären Läufen automatisch an Kunden senden</label>
                        @endif
                        <div class="lg:col-span-2"><x-button type="submit" class="w-full sm:w-auto" wire:loading.attr="disabled">Flux-Zuordnung speichern</x-button></div>
                    </form>
                    @if ($plan->flux_settings)
                        <p class="mt-4 text-sm">
                            Verknüpft: {{ $plan->flux_settings['address_name'] }}.
                            Reguläre Läufe {{ $plan->flux_settings['automatic'] ? 'aktiviert' : 'aus' }},
                            Kundenversand {{ ($plan->flux_settings['auto_send'] ?? false) && config('services.flux.allow_billing_email') ? 'aktiviert' : 'aus' }}.
                        </p>
                        <div class="mt-3">
                            <x-button type="button" wire:click="sendTestDraft" wire:loading.attr="disabled"
                                      wire:confirm="Diesen Plan als nicht terminierten Testentwurf in Flux anlegen? Keine Rechnung und kein Versand.">Flux-Testentwurf anlegen</x-button>
                        </div>
                    @endif
                    @if ($runs->isNotEmpty())
                        <h3 class="mt-5 font-semibold">Übertragungsverlauf</h3>
                        <ul class="mt-2 space-y-3 text-sm">
                            @foreach ($runs as $run)
                                <li wire:key="run-{{ $run->id }}" class="rounded-md border border-slate-400/30 p-2">
                                    {{ $run->mode === 'test' ? 'Test für' : 'Regulärer Lauf' }} {{ $run->run_date->format('d.m.Y') }}:
                                    {{ $run->flux_order_number ?? 'Noch keine bestätigte Flux-Nummer' }}.
                                    @if ($run->completed_at)
                                        {{ $run->mode === 'test' ? 'Testentwurf ohne Termin' : 'Termin in Flux bestätigt (kein Versandnachweis)' }}
                                    @elseif ($run->error)
                                        {{ $run->error }}
                                    @else
                                        Unvollständige Übertragung.
                                    @endif
                                    <details class="mt-1">
                                        <summary>Interne Zusammensetzung bei Übertragung</summary>
                                        @foreach ($run->snapshot['lines'] as $line)
                                            <p class="mt-1 font-medium">{{ $line['title'] }} · {{ \App\Support\Money::fromCents($line['net_cents'])->format() }}</p>
                                            <ul class="ml-4 list-disc">
                                                @foreach ($run->snapshot['members'] as $member)
                                                    @if ($member['group_id'] === $line['group_id'])
                                                        <li>{{ $member['label'] }}</li>
                                                    @endif
                                                @endforeach
                                            </ul>
                                        @endforeach
                                    </details>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-card>

                <div class="grid min-w-0 items-start gap-5 xl:grid-cols-2">
                    <div class="min-w-0 space-y-5">
                        <x-card>
                            <x-slot:header><h2 class="font-semibold">{{ $selectedGroup ? 'Sammelposition bearbeiten' : 'Neue Sammelposition' }}</h2></x-slot:header>
                            <form wire:submit="saveGroup" class="space-y-3">
                                <x-input wire:model="invoiceTitle" label="Rechnungstitel (frei wählbar)" maxlength="255" required />
                                <label class="flex min-w-0 flex-col gap-1 text-sm font-medium">
                                    Preisberechnung
                                    <select wire:model.live="priceMode" class="min-h-11 w-full min-w-0 rounded-md border border-line bg-panel px-3 py-2 text-base text-ink">
                                        <option value="sum">Summe der enthaltenen Leistungen</option>
                                        <option value="fixed">Feste Pauschale</option>
                                    </select>
                                </label>
                                @if ($priceMode === 'fixed')
                                    <x-input wire:model="fixedPrice" label="Pauschale netto (EUR)" inputmode="decimal" required />
                                @endif
                                <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="showMembers" /> Einzelpositionen auf der Rechnung aufführen</label>
                                <label class="flex min-w-0 flex-col gap-1 text-sm font-medium">
                                    Domains automatisch aufnehmen, wenn sie zu dieser Kundenleistung gehören
                                    <select wire:model.live="autoDomainServiceId" class="min-h-11 w-full min-w-0 rounded-md border border-line bg-panel px-3 py-2 text-base text-ink">
                                        <option value="">Keine automatische Zuordnung</option>
                                        @foreach ($ruleServices as $serviceOption)
                                            <option value="{{ $serviceOption->id }}">{{ $serviceOption->name }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                @if ($autoDomainServiceId !== '')
                                    <x-input wire:model="autoDomainPrice" label="Nettopreis je Domain und Lauf (EUR)" inputmode="decimal" required />
                                @endif
                                <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap">
                                    <x-button type="submit" wire:loading.attr="disabled">Sammelposition speichern</x-button>
                                    @if ($selectedGroup)
                                        <button class="text-sm underline" type="button" wire:click="resetGroup">Neue Sammelposition</button>
                                    @endif
                                </div>
                            </form>

                            @if ($selectedGroup)
                                <form wire:submit="addMember" class="mt-4 space-y-3 border-t border-slate-400/30 pt-4">
                                    <h3 class="font-semibold">Zu „{{ $selectedGroup->invoice_title }}“ hinzufügen</h3>
                                    <label class="flex min-w-0 flex-col gap-1 text-sm font-medium">
                                        Quelle
                                        <select wire:model.live="sourceKind" class="min-h-11 w-full min-w-0 rounded-md border border-line bg-panel px-3 py-2 text-base text-ink">
                                            <option value="domain">Zugeordnete Domain</option>
                                            <option value="service">Abrechenbare Kundenleistung</option>
                                        </select>
                                    </label>
                                    <label class="flex min-w-0 flex-col gap-1 text-sm font-medium">
                                        Domain oder Leistung
                                        <select wire:key="source-{{ $selectedGroup->id }}-{{ $sourceKind }}" wire:model="sourceId" class="min-h-11 w-full min-w-0 rounded-md border border-line bg-panel px-3 py-2 text-base text-ink" required>
                                            <option value="">Bitte wählen</option>
                                            @foreach ($sourceKind === 'domain' ? $domains : $services as $source)
                                                <option value="{{ $source->id }}">{{ $source->name }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <x-input wire:model="memberPrice" label="Interner Nettobetrag je Lauf (EUR)" inputmode="decimal" required />
                                    <x-button type="submit" wire:loading.attr="disabled">Ab dem nächsten Lauf hinzufügen</x-button>
                                </form>
                            @endif
                        </x-card>

                        <x-card>
                            <x-slot:header><h2 class="font-semibold">Interne Zuordnungen und Verlauf</h2></x-slot:header>
                            <x-button type="button" wire:click="refreshDomainAssignments" wire:loading.attr="disabled">Domain-Regeln jetzt anwenden</x-button>
                            @forelse ($result['groups'] as $entry)
                                @php($group = $entry['group'])
                                <div wire:key="group-{{ $group->id }}" class="border-b border-slate-400/25 py-3 last:border-0">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <h3 class="min-w-0 wrap-anywhere font-medium">{{ $group->invoice_title }}</h3>
                                        <button class="text-sm underline" type="button" wire:click="editGroup({{ $group->id }})">Bearbeiten</button>
                                    </div>
                                    @forelse ($group->members as $member)
                                        <div wire:key="member-{{ $member->id }}" class="mt-2 text-sm wrap-anywhere">
                                            <p>{{ $member->source_label }} · {{ \App\Support\Money::fromCents($member->net_cents)->format() }}</p>
                                            <p>Ab {{ $member->starts_on->format('d.m.Y') }}
                                                @if ($member->ends_before) · Nicht mehr ab {{ $member->ends_before->format('d.m.Y') }} @endif
                                            </p>
                                            @if (isset($entry['blockers'][$member->id]))
                                                <p class="font-semibold">Gesperrt: {{ $entry['blockers'][$member->id] }}</p>
                                            @endif
                                            @unless ($member->ends_before)
                                                <button class="underline" type="button" wire:click="endMember({{ $group->id }}, {{ $member->id }})"
                                                        wire:confirm="Diese Zuordnung für den nächsten Lauf beenden? Der Verlauf bleibt erhalten.">Ab nächstem Lauf herausnehmen</button>
                                            @endunless
                                        </div>
                                    @empty
                                        <p class="mt-2 text-sm wrap-anywhere">Noch keine Einzelleistungen zugeordnet.</p>
                                    @endforelse
                                </div>
                            @empty
                                <p class="text-sm">Noch keine Sammelpositionen.</p>
                            @endforelse
                        </x-card>
                    </div>

                    <x-card>
                        <x-slot:header>
                            <h2 class="font-semibold">Rechnungsansicht · {{ $result['run']->format('d.m.Y') }}</h2>
                        </x-slot:header>
                        <div data-testid="flux-invoice-preview">
                            @forelse ($result['invoice_lines'] as $line)
                                <div class="grid min-w-0 gap-1 border-b border-slate-400/25 py-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:gap-4">
                                    <div class="min-w-0 wrap-anywhere">
                                        <p class="font-medium">{{ $line['title'] }}</p>
                                        @if ($line['details'] !== [])
                                            <ul class="mt-1 list-disc pl-5 text-sm">
                                                @foreach ($line['details'] as $label)
                                                    <li>{{ $label }}</li>
                                                @endforeach
                                            </ul>
                                        @endif
                                    </div>
                                    <span class="text-right font-medium tabular-nums">{{ \App\Support\Money::fromCents($line['net_cents'])->format() }}</span>
                                </div>
                            @empty
                                <p class="py-2 text-sm">Keine abrechenbaren Sammelpositionen für diesen Lauf.</p>
                            @endforelse
                            <p class="mt-4 text-right font-semibold">Netto {{ \App\Support\Money::fromCents($result['total_net_cents'])->format() }}</p>
                        </div>
                        <p class="mt-4 text-sm">Gesperrte Sammelpositionen fehlen in dieser Vorschau. Die Zuordnungen bleiben intern sichtbar.</p>
                    </x-card>
                </div>
            @endif
        </div>
    </x-page>
</div>
