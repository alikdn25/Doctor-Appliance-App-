<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * December 3 task. Adds two columns and turns one flag on; nothing is removed.
 * - companies.service_call_price (minor units of the company's currency; empty = 85.00) and
 *   companies.service_call_description (empty = "Service call / Diagnostic"): the "Service call" chip on New invoice,
 *   Invoice for …, Charge reader and New charge (Company → Invoices).
 * - company_user.shows_in_calendar is turned on for every technician: a technician always goes on calls.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->bigInteger('service_call_price')->nullable();
            $table->string('service_call_description', 200)->nullable();
        });

        DB::table('company_user')->where('role', 'technician')->update(['shows_in_calendar' => true]);
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['service_call_price', 'service_call_description']);
        });
    }
};
