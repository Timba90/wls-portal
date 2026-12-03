<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('flux_billing_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('cadence', 10);
            $table->date('annual_anchor')->nullable();
            $table->unique(['customer_id', 'cadence']);
            $table->timestamps();
        });
        Schema::create('flux_billing_groups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('flux_billing_plan_id')->constrained()->restrictOnDelete();
            $table->string('invoice_title');
            $table->boolean('show_members')->default(false);
            $table->unsignedBigInteger('fixed_net_cents')->nullable();
            $table->timestamps();
        });
        Schema::create('flux_billing_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('flux_billing_group_id')->constrained()->restrictOnDelete();
            $table->foreignId('domain_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_service_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 10);
            $table->string('source_label');
            $table->unsignedBigInteger('net_cents');
            $table->date('starts_on');
            $table->date('ends_before')->nullable();
            $table->timestamps();
            $table->index(['flux_billing_group_id', 'starts_on', 'ends_before'], 'flux_bill_members_window');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flux_billing_members');
        Schema::dropIfExists('flux_billing_groups');
        Schema::dropIfExists('flux_billing_plans');
    }
};
