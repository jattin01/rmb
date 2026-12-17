<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per record the ERP gave (customers, projects, mixes), and the record here it is linked to.
        // Nothing in the customers, projects or products tables is changed by the sync: the link lives here.
        if (! Schema::hasTable('erp_records')) {
            Schema::create('erp_records', function (Blueprint $table) {
                $table->id();
                $table->string('resource', 20);                    // customers | projects | mixes
                $table->string('erp_company_code', 15);            // AD_BR_CODE: RMBG | RMBR
                $table->string('erp_code', 60);                    // the record's own code in that company
                $table->string('name', 255)->nullable();
                $table->string('erp_status', 100)->nullable();     // kept as the ERP gives it: its meaning is not agreed yet
                $table->json('data');                              // the whole ERP record
                $table->char('data_hash', 40);
                $table->string('local_type', 20)->nullable();      // customer | project | product
                $table->unsignedBigInteger('local_id')->nullable();
                $table->string('link_source', 10)->nullable();     // auto | manual
                $table->string('issue', 30)->nullable();           // ambiguous | code_name_differ | company_not_chosen
                $table->timestamp('first_seen_at')->nullable();
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamp('removed_at')->nullable();       // not in the ERP any more (never deleted here)
                $table->timestamps();

                $table->unique(['resource', 'erp_company_code', 'erp_code'], 'erp_records_identity');
                $table->index(['local_type', 'local_id']);
                $table->index(['resource', 'removed_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('erp_records');
    }
};
