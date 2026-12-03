<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * December 3 task. Only adds tables and columns: nothing is removed and no existing row loses data.
 * - business_expenses.paid_by_technician: the technician paid it; it is paid back with the payout.
 * - technician_payouts, technician_payout_shares: the Owner's share per job and the payouts (Team → Payouts).
 * - customers.created_by: who added the customer (Sales sees their own customers).
 * - sales_customer_links: a salesperson typed the phone of an existing customer and was linked to them.
 * - invoices.lock_until_paid: the customer sees only the amount and Pay until the invoice is paid. Existing invoices
 *   stay unlocked (as before); new invoices are locked by default (the model's default).
 * - review_request_sends: every "Request review" sent (date, link clicked).
 * - properties.buzzer: the buzzer code next to the unit.
 * - job_parts.supplier_name: the supplier typed in the booking form when it is not in the suppliers list.
 * - shopping_list_items: each person's own shopping list.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_expenses', function (Blueprint $table) {
            $table->boolean('paid_by_technician')->default(false);
        });

        Schema::create('technician_payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained();
            $table->date('paid_on');
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->string('method', 30);
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['company_id', 'user_id', 'paid_on']);
        });

        Schema::create('technician_payout_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_job_id')->constrained();
            $table->foreignId('user_id')->constrained();
            // percent | amount (of the job's profit, or a fixed sum in minor units)
            $table->string('share_type', 10);
            $table->decimal('share_value', 12, 2);
            $table->foreignId('technician_payout_id')->nullable()->constrained()->nullOnDelete();
            // Frozen when paid out (minor units).
            $table->bigInteger('revenue')->nullable();
            $table->bigInteger('expenses')->nullable();
            $table->bigInteger('share_amount')->nullable();
            $table->bigInteger('reimbursement')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'service_job_id', 'user_id']);
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
        });

        // A salesperson typed the phone of a customer who already exists: linked to them, nothing else is shown.
        Schema::create('sales_customer_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'customer_id', 'user_id']);
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->boolean('lock_until_paid')->default(false);
        });

        Schema::create('review_request_sends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_job_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('google_profile_id')->nullable()->constrained()->nullOnDelete();
            $table->string('email')->nullable();
            $table->string('token', 40)->unique();
            $table->timestamp('sent_at');
            $table->timestamp('clicked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['company_id', 'service_job_id']);
            $table->index(['company_id', 'invoice_id']);
        });

        Schema::table('properties', function (Blueprint $table) {
            $table->string('buzzer', 50)->nullable();
        });

        Schema::table('job_parts', function (Blueprint $table) {
            $table->string('supplier_name', 255)->nullable();
        });

        Schema::create('shopping_list_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 255);
            $table->string('quantity', 50)->nullable();
            $table->string('store', 100)->nullable();
            $table->timestamp('bought_at')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shopping_list_items');
        Schema::table('job_parts', fn (Blueprint $table) => $table->dropColumn('supplier_name'));
        Schema::table('properties', fn (Blueprint $table) => $table->dropColumn('buzzer'));
        Schema::dropIfExists('review_request_sends');
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('lock_until_paid'));
        Schema::dropIfExists('sales_customer_links');
        Schema::table('customers', fn (Blueprint $table) => $table->dropConstrainedForeignId('created_by'));
        Schema::dropIfExists('technician_payout_shares');
        Schema::dropIfExists('technician_payouts');
        Schema::table('business_expenses', fn (Blueprint $table) => $table->dropColumn('paid_by_technician'));
    }
};
