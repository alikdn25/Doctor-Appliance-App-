<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * December 23 task: who booked the job (the owner / landlord or a tenant) and who pays for it, kept on the job:
 * customer_role, bill_to_kind (customer, landlord, company, tenant; null = not chosen), bill_to_customer_id (the
 * landlord or company) and billing_same_as_site ("Same as job site address"; null = older jobs, as before). Existing
 * jobs keep their data. A company with more than one active person no longer "works alone".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_jobs', function (Blueprint $table) {
            $table->string('customer_role', 16)->default('owner');
            $table->string('bill_to_kind', 16)->nullable();
            $table->foreignId('bill_to_customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->boolean('billing_same_as_site')->nullable();
        });

        DB::table('companies')->where('works_alone', true)
            ->whereRaw('(select count(*) from company_user m where m.company_id = companies.id and m.is_active) > 1')
            ->update(['works_alone' => false]);
    }

    public function down(): void
    {
        Schema::table('service_jobs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bill_to_customer_id');
            $table->dropColumn(['customer_role', 'bill_to_kind', 'billing_same_as_site']);
        });
    }
};
