<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

class RunRegistrarSync implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public int $uniqueFor = 3600;

    public function __construct()
    {
        $this->onConnection('redis-sync');
        $this->onQueue('inventory-sync');
    }

    public function handle(): void
    {
        if (Artisan::call('registrar:sync') !== 0) {
            throw new RuntimeException('Bestandsabgleich nicht erfolgreich. Laufprotokoll unter Schnittstellen prüfen.');
        }
    }
}
