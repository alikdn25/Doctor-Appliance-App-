<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * December 29 task. "Can book jobs" of a technician (off for everybody until the Owner or an Admin turns it on); the
 * booking form's own key, so a double tap saves one job; and "Possible duplicate" on a customer saved without a
 * question while another one has the same phone. Existing customers are not changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_user', function (Blueprint $table) {
            $table->boolean('can_book_jobs')->default(false);
        });

        Schema::table('service_jobs', function (Blueprint $table) {
            $table->string('booking_token', 64)->nullable();
            $table->unique(['company_id', 'booking_token']);
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->foreignId('possible_duplicate_of_id')->nullable()->constrained('customers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('customers', fn (Blueprint $table) => $table->dropConstrainedForeignId('possible_duplicate_of_id'));
        Schema::table('service_jobs', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'booking_token']);
            $table->dropColumn('booking_token');
        });
        Schema::table('company_user', fn (Blueprint $table) => $table->dropColumn('can_book_jobs'));
    }
};
