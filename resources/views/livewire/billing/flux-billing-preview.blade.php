<div>
    <x-page title="Flux-Abo-Vorschau" subtitle="Interne Planung. Diese Seite überträgt nichts an Flux, erstellt keine Rechnung und versendet nichts.">
        @if ($feedback)
            <p role="status" class="mb-4 rounded-lg border px-4 py-3 text-sm">{{ $feedback }}</p>
        @endif
        <x-errors title="Bitte die Eingaben prüfen" />

        <div class="space-y-5">
            <x-card>
                <x-slot:header><h2 class="font-semibold">Abrechnungspläne</h2></x-slot:header>
                <div class="mb-4 flex flex-wrap gap-2">
                    @foreach ($plans as $option)
                        <button type="button" wire:key="plan-{{ $option->id }}" wire:click="choosePlan({{ $option->id }})"
                                aria-pressed="{{ $plan?->id === $option->id ? 'true' : 'false' }}"
                                class="rounded-md border border-slate-400/40 px-3 py-1.5 text-sm aria-pressed:font-bold">
                            {{ $option->customer?->displayName() }} · {{ $option->cadence === 'monthly' ? 'Monat' : 'Jahr' }}
                        </button>
                    @endforeach
                </div>
                <form wire:submit="createPlan" class="grid items-end gap-3 md:grid-cols-3">
                    <label class="flex flex-col gap-1 text-sm font-medium">
                        Kunde
                        <select wire:model="customerId" required class="rounded-md border border-slate-400/40 bg-transparent px-3 py-2">
                            <option value="">Bitte wählen</option>
                            @foreach ($customers as $customer)
                                <option value="{{ $customer->id }}">{{ $customer->customer_number }} · {{ $customer->displayName() }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="flex flex-col gap-1 text-sm font-medium">
                        Abrechnung
                        <select wire:model.live="cadence" class="rounded-md border border-slate-400/40 bg-transparent px-3 py-2">
                            <option value="monthly">Monatlich zum Monatsende</option>
                            <option value="annual">Jährlich zum vereinbarten Termin</option>
                        </select>
                    </label>
                    @if ($cadence === 'annual')
                        <x-input type="date" wire:model="annualAnchor" label="Erster Jahrestermin" required />
                    @endif
                    <div class="md:col-span-3"><x-button type="submit" wire:loading.attr="disabled">Plan anlegen oder öffnen</x-button></div>
                </form>
            </x-card>

            @if ($plan && $result)
                <div class="grid items-start gap-5 lg:grid-cols-2">
                    <div class="space-y-5">
                        <x-card>
                            <x-slot:header><h2 class="font-semibold">{{ $selectedGroup ? 'Sammelposition bearbeiten' : 'Neue Sammelposition' }}</h2></x-slot:header>
                            <form wire:submit="saveGroup" class="space-y-3">
                                <x-input wire:model="invoiceTitle" label="Rechnungstitel (frei wählbar)" maxlength="255" required />
                                <label class="flex flex-col gap-1 text-sm font-medium">
                                    Preisberechnung
                                    <select wire:model.live="priceMode" class="rounded-md border border-slate-400/40 bg-transparent px-3 py-2">
                                        <option value="sum">Summe der enthaltenen Leistungen</option>
                                        <option value="fixed">Feste Pauschale</option>
                                    </select>
                                </label>
                                @if ($priceMode === 'fixed')
                                    <x-input wire:model="fixedPrice" label="Pauschale netto (EUR)" inputmode="decimal" required />
                                @endif
                                <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="showMembers" /> Einzelpositionen auf der Rechnung aufführen</label>
                                <div class="flex flex-wrap gap-3">
                                    <x-button type="submit" wire:loading.attr="disabled">Sammelposition speichern</x-button>
                                    @if ($selectedGroup)
                                        <button class="text-sm underline" type="button" wire:click="resetGroup">Neue Sammelposition</button>
                                    @endif
                                </div>
                            </form>

                            @if ($selectedGroup)
                                <form wire:submit="addMember" class="mt-4 space-y-3 border-t border-slate-400/30 pt-4">
                                    <h3 class="font-semibold">Zu „{{ $selectedGroup->invoice_title }}“ hinzufügen</h3>
                                    <label class="flex flex-col gap-1 text-sm font-medium">
                                        Quelle
                                        <select wire:model.live="sourceKind" class="rounded-md border border-slate-400/40 bg-transparent px-3 py-2">
                                            <option value="domain">Zugeordnete Domain</option>
                                            <option value="service">Abrechenbare Kundenleistung</option>
                                        </select>
                                    </label>
                                    <label class="flex flex-col gap-1 text-sm font-medium">
                                        Domain oder Leistung
                                        <select wire:key="source-{{ $selectedGroup->id }}-{{ $sourceKind }}" wire:model="sourceId" class="rounded-md border border-slate-400/40 bg-transparent px-3 py-2" required>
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
                            @forelse ($result['groups'] as $entry)
                                @php($group = $entry['group'])
                                <div wire:key="group-{{ $group->id }}" class="border-b border-slate-400/25 py-3 last:border-0">
                                    <div class="flex justify-between gap-2">
                                        <h3 class="font-medium">{{ $group->invoice_title }}</h3>
                                        <button class="text-sm underline" type="button" wire:click="editGroup({{ $group->id }})">Bearbeiten</button>
                                    </div>
                                    @forelse ($group->members as $member)
                                        <div wire:key="member-{{ $member->id }}" class="mt-2 text-sm">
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
                                        <p class="mt-2 text-sm">Noch keine Einzelleistungen zugeordnet.</p>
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
                                <div class="flex justify-between gap-4 border-b border-slate-400/25 py-3">
                                    <div class="min-w-0 break-words">
                                        <p class="font-medium">{{ $line['title'] }}</p>
                                        @if ($line['details'] !== [])
                                            <ul class="mt-1 list-disc pl-5 text-sm">
                                                @foreach ($line['details'] as $label)
                                                    <li>{{ $label }}</li>
                                                @endforeach
                                            </ul>
                                        @endif
                                    </div>
                                    <span class="shrink-0">{{ \App\Support\Money::fromCents($line['net_cents'])->format() }}</span>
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
