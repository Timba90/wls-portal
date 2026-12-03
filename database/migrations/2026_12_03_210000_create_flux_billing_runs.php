<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flux_billing_plans', function (Blueprint $table): void {
            $table->json('flux_settings')->nullable();
        });
        Schema::table('flux_billing_groups', function (Blueprint $table): void {
            $table->foreignId('auto_domain_service_id')->nullable()->unique()->constrained('customer_services')->nullOnDelete();
            $table->unsignedBigInteger('auto_domain_net_cents')->nullable();
        });
        Schema::create('flux_billing_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('flux_billing_plan_id')->constrained()->restrictOnDelete();
            $table->date('run_date');
            $table->string('run_key', 64)->unique();
            $table->string('mode', 12);
            $table->json('snapshot');
            $table->unsignedBigInteger('flux_order_id')->nullable();
            $table->string('flux_order_number')->nullable();
            $table->unsignedBigInteger('flux_schedule_id')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flux_billing_runs');
        Schema::table('flux_billing_groups', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('auto_domain_service_id');
            $table->dropColumn('auto_domain_net_cents');
        });
        Schema::table('flux_billing_plans', function (Blueprint $table): void {
            $table->dropColumn('flux_settings');
        });
    }
};
