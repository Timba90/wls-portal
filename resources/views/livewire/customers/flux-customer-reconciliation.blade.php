<div>
    <x-page title="Flux-Kundenabgleich" subtitle="WLS Flux führt die Rechnungsadressen. Der Abgleich schreibt nur ins Portal."
            back-label="Kunden" :back-url="route('customers.index')">
        <x-slot:actions>
            <x-button outline type="button" wire:click="startImport">Kunde aus Flux übernehmen</x-button>
            <x-button type="button" wire:click="refreshDirectory" wire:loading.attr="disabled"
                      wire:confirm="Eindeutige Kunden verknüpfen und ihre Rechnungsadressen aus WLS Flux übernehmen?">
                Kunden abgleichen
            </x-button>
        </x-slot:actions>

        <x-errors title="Abgleich nicht möglich" />
        @if ($feedback)
            <p class="mb-4 text-sm" role="status">{{ $feedback }}</p>
        @endif

        <div class="grid min-w-0 items-start gap-4 lg:grid-cols-2">
            <x-card>
                <x-slot:header><h2 class="font-semibold">Offen zur Prüfung ({{ $open->count() }})</h2></x-slot:header>
                <ul class="divide-y divide-line">
                    @forelse ($open as $customer)
                        <li wire:key="review-{{ $customer->id }}" class="flex flex-wrap items-center justify-between gap-2 py-2">
                            <a class="min-w-0 wrap-anywhere underline" wire:navigate href="{{ route('customers.show', $customer) }}">
                                {{ trim($customer->displayName()) ?: 'Kunde ohne Namen' }}
                            </a>
                            @if ($customer->flux_contact_id)
                                <span class="text-sm">Rechnungsadresse in Flux prüfen</span>
                            @else
                                <x-button sm outline type="button" wire:click="inspectCustomer({{ $customer->id }})" wire:loading.attr="disabled">Zuordnen</x-button>
                            @endif
                        </li>
                    @empty
                        <li>Alle aktiven Portal-Kunden haben eine bestätigte Flux-Rechnungsadresse.</li>
                    @endforelse
                </ul>
            </x-card>

            @if ($selected || $importMode)
                <x-card>
                    <x-slot:header><h2 class="font-semibold">{{ $importMode ? 'Neuen Portal-Kunden aus Flux übernehmen' : 'Flux-Kontakt für '.(trim($selected->displayName()) ?: 'Kunde ohne Namen') }}</h2></x-slot:header>
                    <p class="mb-3 text-sm">Prüfe Name und Rechnungsanschrift, bevor du bestätigst.</p>
                    <form wire:submit="searchFlux" class="mb-3 grid items-end gap-3 sm:grid-cols-[minmax(0,1fr)_auto]">
                        <x-input wire:model="search" label="Name oder Ort in WLS Flux" />
                        <x-button type="submit" wire:loading.attr="disabled">Suchen</x-button>
                    </form>
                    <ul class="divide-y divide-line">
                        @forelse ($choices as $choice)
                            <li wire:key="choice-{{ $choice['id'] }}" class="flex flex-wrap items-center justify-between gap-2 py-2">
                                <span class="min-w-0 wrap-anywhere">{{ $choice['label'] }}</span>
                                <x-button sm type="button" wire:click="link({{ $choice['id'] }})" wire:loading.attr="disabled"
                                          wire:confirm="{{ $importMode ? 'Diesen bestätigten Kunden neu im Portal anlegen?' : 'Diesen Flux-Kontakt mit dem ausgewählten Portal-Kunden verknüpfen?' }}">
                                    {{ $importMode ? 'Übernehmen' : 'Verknüpfen' }}
                                </x-button>
                            </li>
                        @empty
                            <li class="text-sm">Noch keine passenden, unverknüpften Kontakte angezeigt.</li>
                        @endforelse
                    </ul>
                </x-card>
            @endif
        </div>
    </x-page>
</div>