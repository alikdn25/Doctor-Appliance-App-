<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tap to Pay and paying in parts (December 29 task). Only new columns; nothing existing is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('charges', function (Blueprint $table) {
            // One tap = one charge: a second tap or a retry with the same key gets the same charge back.
            $table->string('request_key', 64)->nullable();
            // A charge without a booking paid in parts: the whole amount its invoice is made for.
            $table->bigInteger('draft_total')->nullable();
            // "phone" (Tap to Pay) or "reader".
            $table->string('device', 10)->nullable();
            // When Square was first asked about a card payment whose answer never came.
            $table->timestamp('checked_at')->nullable();
            $table->unique(['company_id', 'request_key']);
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->string('card_device', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $table) => $table->dropColumn('card_device'));
        Schema::table('charges', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'request_key']);
            $table->dropColumn(['request_key', 'draft_total', 'device', 'checked_at']);
        });
    }
};
