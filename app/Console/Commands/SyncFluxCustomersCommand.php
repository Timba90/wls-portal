<?php

namespace App\Console\Commands;

use App\Actions\Flux\SyncFluxCustomers;
use App\Support\Flux\FluxException;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class SyncFluxCustomersCommand extends Command
{
    protected $signature = 'flux:kunden-abgleichen {--apply : Änderungen im Portal speichern}
        {--portal-customer= : Portal-ID einer manuell geprüften Zuordnung}
        {--flux-contact= : Flux-ID der manuell geprüften Zuordnung}
        {--flux-uuid= : Flux-UUID der manuell geprüften Zuordnung}';

    protected $description = 'Gleicht WLS Flux lesend mit dem Kundenbestand des Portals ab';

    public function handle(SyncFluxCustomers $sync): int
    {
        $parts = [$this->option('portal-customer'), $this->option('flux-contact'), $this->option('flux-uuid')];
        $confirmed = null;
        if ($parts !== [null, null, null]) {
            if (! $this->option('apply') || ! ctype_digit((string) $parts[0]) || ! ctype_digit((string) $parts[1])
                || ! Str::isUuid($parts[2] ?? '')) {
                $this->error('Für eine geprüfte Zuordnung --apply und alle drei Kennungen angeben.');

                return self::FAILURE;
            }
            $confirmed = [(int) $parts[0], (int) $parts[1], $parts[2]];
        }

        try {
            $result = $confirmed === null
                ? $sync->runConfigured((bool) $this->option('apply'))
                : $sync->handle(true, confirmed: $confirmed);
        } catch (FluxException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info(($this->option('apply') ? 'Gespeichert: ' : 'Vorschau: ').json_encode($result, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
