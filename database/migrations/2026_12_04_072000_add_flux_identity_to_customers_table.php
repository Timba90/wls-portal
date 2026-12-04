<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->unsignedBigInteger('flux_tenant_id')->nullable();
            $table->unsignedBigInteger('flux_contact_id')->nullable();
            $table->uuid('flux_contact_uuid')->nullable();
            $table->json('flux_billing_address')->nullable();
            $table->unique(['flux_tenant_id', 'flux_contact_id']);
            $table->unique(['flux_tenant_id', 'flux_contact_uuid']);
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->dropUnique(['flux_tenant_id', 'flux_contact_id']);
            $table->dropUnique(['flux_tenant_id', 'flux_contact_uuid']);
            $table->dropColumn(['flux_tenant_id', 'flux_contact_id', 'flux_contact_uuid', 'flux_billing_address']);
        });
    }
};
