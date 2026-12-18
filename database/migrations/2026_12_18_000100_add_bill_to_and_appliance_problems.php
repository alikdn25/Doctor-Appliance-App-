<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * December 18 task: several appliances in one booking, each with its own problem (job_appliance.problem, in the order
 * they were picked) and a name for "Other"; "Always bill {company} for this customer" (customers.bill_to_customer_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_appliance', function (Blueprint $table) {
            $table->text('problem')->nullable();
            $table->unsignedSmallInteger('position')->default(0);
        });

        Schema::table('appliances', function (Blueprint $table) {
            $table->string('name', 100)->nullable();
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->foreignId('bill_to_customer_id')->nullable()->constrained('customers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bill_to_customer_id');
        });

        Schema::table('appliances', function (Blueprint $table) {
            $table->dropColumn('name');
        });

        Schema::table('job_appliance', function (Blueprint $table) {
            $table->dropColumn(['problem', 'position']);
        });
    }
};
