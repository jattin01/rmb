<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // RMB's ERP is one connection for the whole system (not one per company): one row. The key is stored encrypted.
        if (! Schema::hasTable('erp_settings')) {
            Schema::create('erp_settings', function (Blueprint $table) {
                $table->id();
                $table->string('base_url')->nullable();
                $table->text('api_key')->nullable();
                $table->boolean('enabled')->default(false);
                $table->timestamp('last_test_at')->nullable();
                $table->boolean('last_test_ok')->nullable();
                $table->string('last_test_message', 500)->nullable();
                $table->json('last_test_counts')->nullable();   // resource => records the ERP has, at the last test
                $table->timestamp('last_sync_at')->nullable();
                $table->boolean('last_sync_ok')->nullable();
                $table->string('last_sync_message', 500)->nullable();
                $table->timestamps();
            });
        }

        // The ERP's company code (AD_BR_CODE: RMBG, RMBR) and the company here that its records belong to.
        if (! Schema::hasTable('erp_company_maps')) {
            Schema::create('erp_company_maps', function (Blueprint $table) {
                $table->id();
                $table->string('erp_company_code', 15)->unique();
                $table->unsignedBigInteger('group_company_id')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('erp_company_maps');
        Schema::dropIfExists('erp_settings');
    }
};
