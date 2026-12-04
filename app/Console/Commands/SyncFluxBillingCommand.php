<?php

namespace App\Console\Commands;

use App\Actions\Flux\AutoAssignBillingDomains;
use App\Actions\Flux\TransferFluxBillingRun;
use App\Enums\CustomerStatus;
use App\Models\FluxBillingPlan;
use App\Support\Flux\FluxException;
use Illuminate\Console\Command;

class SyncFluxBillingCommand extends Command
{
    protected $signature = 'flux:abos-abgleichen';

    protected $description = 'Ordnet eindeutig konfigurierte Domains zu und bereitet fällige, freigegebene WLS-Abos in Flux vor';

    public function handle(AutoAssignBillingDomains $assign, TransferFluxBillingRun $transfer): int
    {
        $failed = false;
        foreach (FluxBillingPlan::query()->whereHas('customer', fn ($q) => $q->where('status', CustomerStatus::Active))->lazyById() as $plan) {
            try {
                $added = $assign->handle($plan);
                if ($added > 0) {
                    $this->info("Plan {$plan->id}: {$added} Domain-Zuordnung(en).");
                }
                $run = $transfer->handle($plan, test: false);
                if ($run !== null) {
                    $this->info("Plan {$plan->id}: Flux-Vorlage {$run->flux_order_number} terminiert.");
                }
            } catch (FluxException $e) {
                $failed = true;
                $this->error("Plan {$plan->id}: ".$e->getMessage());
                logger()->warning('Flux-Abo konnte nicht vorbereitet werden', ['plan_id' => $plan->id, 'reason' => $e->getMessage()]);
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
