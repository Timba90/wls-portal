<?php

namespace App\Mcp\Tools\Registrar;

use App\Jobs\RunRegistrarSync;
use App\Mcp\Tools\PortalTool;
use App\Support\Registrar\RegistrarClientFactory;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('domain-abgleich-starten')]
#[Description('Fordert einen Hintergrundabgleich der Domains und Zertifikate aller eingerichteten Registrare an. Aktualisiert ausschließlich den lokalen Portalbestand; keine Registrierung, DNS-Änderung oder Änderung der Kundenzuordnung. Nur auf ausdrücklichen Wunsch starten. Das Ergebnis steht unter Schnittstellen.')]
class DomainAbgleichStarten extends PortalTool
{
    public function handle(RegistrarClientFactory $factory): Response
    {
        if ($factory->configured() === []) {
            return Response::error('Kein Registrar eingerichtet.');
        }

        RunRegistrarSync::dispatch();

        return Response::json([
            'status' => 'angefordert',
            'hinweis' => 'Der Abgleich läuft im Hintergrund. Ein bereits vorgemerkter Lauf wird nicht doppelt gestartet. Das Ergebnis steht unter Schnittstellen.',
        ]);
    }
}
