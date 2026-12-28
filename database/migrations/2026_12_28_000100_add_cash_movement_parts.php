<?php

use App\Support\Payouts\CashParts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The jobs behind the cash (December 28 task). Only adds a table: which payments the cash handed over, kept or taken off a
 * payout came from. Entries saved before get their parts once; no amount and no payout changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_movement_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('cash_movement_id')->constrained();
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('source_movement_id')->nullable()->constrained('cash_movements')->nullOnDelete();
            $table->foreignId('service_job_id')->nullable()->constrained()->nullOnDelete();
            // Minor units; below zero: paid back to the technician.
            $table->bigInteger('amount');
            $table->index(['company_id', 'cash_movement_id']);
        });

        CashParts::record();
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_movement_parts');
    }
};
