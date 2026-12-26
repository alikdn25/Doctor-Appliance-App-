<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cash at the technician and the settlement (December 26 task). Only adds columns; every cash entry stays and counts.
 * - cash_movements.technician_payout_id: the payout this cash was taken off (type "offset").
 * - cash_movements.request_key: "Cash handed over" sent twice (double tap) is saved once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_movements', function (Blueprint $table) {
            $table->foreignId('technician_payout_id')->nullable()->constrained()->nullOnDelete();
            $table->string('request_key', 64)->nullable();
            $table->unique(['company_id', 'request_key']);
        });
    }

    public function down(): void
    {
        Schema::table('cash_movements', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'request_key']);
            $table->dropColumn('request_key');
            $table->dropConstrainedForeignId('technician_payout_id');
        });
    }
};
