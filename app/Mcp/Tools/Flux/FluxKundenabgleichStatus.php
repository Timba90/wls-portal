<?php

namespace App\Mcp\Tools\Flux;

use App\Actions\Flux\SyncFluxCustomers;
use App\Mcp\Tools\PortalTool;
use Illuminate\Support\Facades\Cache;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('flux-kundenabgleich-status')]
#[IsReadOnly]
#[Description('Liest Zeitpunkt und Summen des zuletzt abgeschlossenen WLS-Flux-Kundenabgleichs. Startet nichts, gibt keine Kundendaten aus.')]
class FluxKundenabgleichStatus extends PortalTool
{
    public function handle(): Response
    {
        return Response::json(Cache::get(SyncFluxCustomers::LAST_RUN_CACHE_KEY) ?? ['status' => 'noch_kein_lauf']);
    }
}
