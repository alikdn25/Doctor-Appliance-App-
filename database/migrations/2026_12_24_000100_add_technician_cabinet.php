<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Technician cabinet and payouts (December 24 task). Only adds tables and columns; no existing row loses data.
 * - company_user.payout_share_percent: the technician's own "Share, %"; payout_records: the records already congratulated.
 * - technician_payout_shares.is_auto: the share came from the technician's percent (shares typed before stay typed);
 *   earned_on: the day the job was closed, frozen with the payout.
 * - technician_payouts.request_key: a payout sent twice (double tap) is saved once.
 * - technician_review_bonuses: "Review received" on a closed job, with an optional bonus.
 * - business_expenses.technician_payout_id, reimbursed_amount: the payout that paid the technician back. Expenses of
 *   jobs already paid out are marked with that payout, so nothing is paid back twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_user', function (Blueprint $table) {
            $table->decimal('payout_share_percent', 5, 2)->nullable();
            $table->jsonb('payout_records')->nullable();
        });

        Schema::table('technician_payout_shares', function (Blueprint $table) {
            $table->boolean('is_auto')->default(false);
            $table->date('earned_on')->nullable();
        });

        Schema::table('technician_payouts', function (Blueprint $table) {
            $table->string('request_key', 64)->nullable();
            $table->unique(['company_id', 'request_key']);
        });

        Schema::create('technician_review_bonuses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('service_job_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->date('received_on')->nullable();
            // Minor units; null: a review without a bonus.
            $table->bigInteger('amount')->nullable();
            $table->char('currency', 3);
            $table->text('note')->nullable();
            $table->foreignId('technician_payout_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'service_job_id', 'user_id']);
            $table->index(['company_id', 'user_id']);
        });

        Schema::table('business_expenses', function (Blueprint $table) {
            $table->foreignId('technician_payout_id')->nullable()->constrained()->nullOnDelete();
            $table->bigInteger('reimbursed_amount')->nullable();
        });

        DB::statement('
            update business_expenses e
            set technician_payout_id = p.id, reimbursed_amount = e.amount + e.tax_amount
            from technician_payout_shares s
            join technician_payouts p on p.id = s.technician_payout_id
            where s.company_id = e.company_id and s.service_job_id = e.service_job_id and s.user_id = e.created_by
              and e.paid_by_technician and e.currency = p.currency and e.created_at <= p.created_at
        ');
    }

    public function down(): void
    {
        Schema::table('business_expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('technician_payout_id');
            $table->dropColumn('reimbursed_amount');
        });
        Schema::dropIfExists('technician_review_bonuses');
        Schema::table('technician_payouts', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'request_key']);
            $table->dropColumn('request_key');
        });
        Schema::table('technician_payout_shares', fn (Blueprint $table) => $table->dropColumn(['is_auto', 'earned_on']));
        Schema::table('company_user', fn (Blueprint $table) => $table->dropColumn(['payout_share_percent', 'payout_records']));
    }
};
