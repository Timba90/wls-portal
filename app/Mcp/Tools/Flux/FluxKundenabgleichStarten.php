<?php

namespace App\Mcp\Tools\Flux;

use App\Jobs\SyncFluxCustomersJob;
use App\Mcp\Tools\PortalTool;
use App\Support\Flux\FluxClient;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('flux-kundenabgleich-starten')]
#[Description('Startet auf ausdrücklichen Wunsch den WLS-Flux-Kundenabgleich im Hintergrund. Speichert eindeutige Verknüpfungen und Rechnungsanschriften im WLS-Portal. Schreibt nicht nach Flux oder Lexoffice und startet keine Abrechnung. Den letzten abgeschlossenen Lauf liefert flux-kundenabgleich-status.')]
class FluxKundenabgleichStarten extends PortalTool
{
    public function handle(FluxClient $flux): Response
    {
        if (! $flux->isConfigured()) {
            return Response::error('Kein WLS-Flux-Zugang eingerichtet.');
        }

        SyncFluxCustomersJob::dispatch();

        return Response::json([
            'status' => 'angefordert',
            'hinweis' => 'Der Abgleich läuft im Hintergrund. Status bei flux-kundenabgleich-status abrufen.',
        ]);
    }
}
