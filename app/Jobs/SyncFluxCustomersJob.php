<?php

namespace App\Jobs;

use App\Actions\Flux\SyncFluxCustomers;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncFluxCustomersJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public int $uniqueFor = 3600;

    public function __construct()
    {
        $this->onConnection('redis-sync');
        $this->onQueue('inventory-sync');
    }

    public function handle(SyncFluxCustomers $sync): void
    {
        $sync->runConfigured(true);
    }
}
