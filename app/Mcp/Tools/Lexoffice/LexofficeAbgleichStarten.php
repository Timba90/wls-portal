<?php

namespace App\Mcp\Tools\Lexoffice;

use App\Jobs\SyncLexofficeRecurringTemplatesJob;
use App\Mcp\Tools\PortalTool;
use App\Support\Lexoffice\LexofficeClient;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('lexoffice-abgleich-starten')]
#[Description('Fordert den bestehenden lesenden Abgleich der Lexoffice-Serienrechnungen im Hintergrund an. Schreibt ausschließlich in den lokalen Portalbestand und nie nach Lexoffice zurück. Nur auf ausdrücklichen Wunsch starten. Das Ergebnis steht unter Serienrechnungen.')]
class LexofficeAbgleichStarten extends PortalTool
{
    public function handle(LexofficeClient $client): Response
    {
        if (! $client->isConfigured()) {
            return Response::error('Kein Lexoffice-Zugang eingerichtet.');
        }

        SyncLexofficeRecurringTemplatesJob::dispatch();

        return Response::json([
            'status' => 'angefordert',
            'hinweis' => 'Der Import läuft im Hintergrund. Ein bereits vorgemerkter Lauf wird nicht doppelt gestartet. Das Ergebnis steht unter Serienrechnungen.',
        ]);
    }
}
