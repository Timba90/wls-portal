<div>
    <x-page title="Aufträge in WLS Flux"
            subtitle="Erfasst einen Verkaufsauftrag als Entwurf in WLS Flux. Das Portal bestätigt und versendet den Auftrag nicht und erzeugt keine Rechnung.">
        @if ($feedback)
            <p role="status" class="mb-4 rounded-lg border px-4 py-3 text-sm text-ink">{{ $feedback }}</p>
        @endif

        @if (! $ready)
            <div class="mb-5 flex flex-wrap items-center gap-3">
                <x-button type="button" wire:click="loadOptions" wire:loading.attr="disabled">Verbindung erneut prüfen</x-button>
                <a class="text-sm underline" href="{{ route('integrations.index') }}" wire:navigate>Zu den Schnittstellen</a>
            </div>
        @elseif (! $saved)
            <div class="space-y-4">
                <x-errors title="Bitte die Eingaben prüfen" />
                <x-card>
                    <form wire:submit="findAddresses" class="flex flex-wrap items-end gap-3">
                        <div class="min-w-52 flex-1">
                            <x-input wire:model="search" label="Flux-Kunde suchen" placeholder="Firma oder Name" />
                        </div>
                        <x-button type="submit" wire:loading.attr="disabled">Adressen suchen</x-button>
                    </form>
                </x-card>

                <form wire:submit="submit" class="space-y-4">
                    <x-card>
                        <div class="grid gap-4 md:grid-cols-2">
                            <label class="flex flex-col gap-1 text-sm font-medium">
                                Flux-Rechnungsadresse
                                <select wire:model="addressId" required class="rounded-lg border border-slate-400/40 bg-transparent px-3 py-2">
                                    <option value="">Bitte zuerst nach dem Kunden suchen</option>
                                    @foreach ($addressOptions as $address)
                                        <option value="{{ $address['id'] }}">{{ $address['name'] }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="flex flex-col gap-1 text-sm font-medium">
                                Flux-Auftragstyp
                                <select wire:model="orderTypeId" required class="rounded-lg border border-slate-400/40 bg-transparent px-3 py-2">
                                    <option value="">Bitte wählen</option>
                                    @foreach ($orderTypes as $id => $name)
                                        <option value="{{ $id }}">{{ $name }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <div class="md:col-span-2">
                                <x-input wire:model="title" label="Betreff / Referenz" maxlength="255" required />
                            </div>
                        </div>
                    </x-card>

                    <x-card>
                        <x-slot:header><h2 class="text-sm font-semibold">Auftragspositionen (EUR, netto)</h2></x-slot:header>
                        <div class="space-y-4">
                            @foreach ($lines as $index => $line)
                                <fieldset wire:key="flux-line-{{ $index }}" class="rounded-lg border border-slate-400/40 p-3">
                                    <legend class="px-1 text-sm font-medium">Position {{ $index + 1 }}</legend>
                                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                        <x-input wire:model="lines.{{ $index }}.name" label="Bezeichnung" maxlength="255" required />
                                        <x-input wire:model="lines.{{ $index }}.amount" label="Menge" inputmode="decimal" required />
                                        <x-input wire:model="lines.{{ $index }}.unit_price" label="Netto-Einzelpreis" inputmode="decimal" required />
                                        <label class="flex flex-col gap-1 text-sm font-medium">
                                            Umsatzsteuer
                                            <select wire:model="lines.{{ $index }}.vat_rate_id" required class="rounded-lg border border-slate-400/40 bg-transparent px-3 py-2">
                                                <option value="">Bitte wählen</option>
                                                @foreach ($vatRates as $id => $name)
                                                    <option value="{{ $id }}">{{ $name }}</option>
                                                @endforeach
                                            </select>
                                        </label>
                                    </div>
                                    @if (count($lines) > 1)
                                        <button type="button" wire:click="removeLine({{ $index }})" class="mt-2 text-sm underline">Position entfernen</button>
                                    @endif
                                </fieldset>
                            @endforeach
                            @if (count($lines) < 8)
                                <x-button type="button" wire:click="addLine" wire:loading.attr="disabled" icon="plus">Position hinzufügen</x-button>
                            @endif
                        </div>
                    </x-card>

                    <x-button type="submit" wire:loading.attr="disabled">Auftrag in WLS Flux anlegen</x-button>
                    <span wire:loading wire:target="submit,resume" role="status" class="ml-2 text-sm">Übertragung läuft …</span>
                </form>
            </div>
        @else
            <a class="text-sm underline" href="{{ route('flux-orders.create') }}" wire:navigate>Weiteren Auftrag erfassen</a>
        @endif

        @if ($submissions->isNotEmpty())
            <div class="mt-6">
                <x-card>
                    <x-slot:header><h2 class="text-sm font-semibold">Meine letzten Übertragungen</h2></x-slot:header>
                    <ul class="divide-y divide-slate-400/25">
                        @foreach ($submissions as $submission)
                            <li wire:key="flux-order-{{ $submission->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3">
                                <div>
                                    <p class="font-medium">{{ $submission->payload['title'] }}</p>
                                    <p class="text-sm">
                                        @if ($submission->completed_at)
                                            WLS Flux: {{ $submission->flux_order_number }} · Übertragung bestätigt
                                        @else
                                            {{ $submission->flux_order_number ? 'WLS Flux: '.$submission->flux_order_number.' · ' : '' }}Übertragung nicht vollständig bestätigt
                                        @endif
                                    </p>
                                </div>
                                @unless ($submission->completed_at)
                                    <x-button type="button" wire:click="resume('{{ $submission->id }}')" wire:loading.attr="disabled">Übertragung fortsetzen</x-button>
                                @endunless
                            </li>
                        @endforeach
                    </ul>
                </x-card>
            </div>
        @endif
    </x-page>
</div>
