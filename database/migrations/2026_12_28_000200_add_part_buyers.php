<?php

use App\Support\Payouts\PartBuyers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who paid for a part (December 28 task). Only adds columns: the buyer of every purchase (null = the company) and, on the
 * lines that had none, the payout it was paid back with. Entries saved before get their buyer once; nothing paid out
 * changes, and business_expenses.paid_by_technician stays as it was.
 */
return new class extends Migration
{
    private const LINES = ['invoice_items', 'estimate_items', 'job_cost_items'];

    public function up(): void
    {
        foreach (['business_expenses', ...self::LINES] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->foreignId('paid_by_user_id')->nullable()->constrained('users')->nullOnDelete());
        }
        foreach (['invoice_items', 'job_cost_items'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('technician_payout_id')->nullable()->constrained()->nullOnDelete();
                $table->bigInteger('reimbursed_amount')->nullable();
            });
        }
        // An old tick by the office on a job of several technicians: nobody is paid back until the Owner says who paid.
        Schema::table('business_expenses', fn (Blueprint $table) => $table->boolean('buyer_unknown')->default(false));

        PartBuyers::record();
    }

    public function down(): void
    {
        Schema::table('business_expenses', fn (Blueprint $table) => $table->dropColumn('buyer_unknown'));
        foreach (['invoice_items', 'job_cost_items'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('technician_payout_id');
                $table->dropColumn('reimbursed_amount');
            });
        }
        foreach (['business_expenses', ...self::LINES] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropConstrainedForeignId('paid_by_user_id'));
        }
    }
};
