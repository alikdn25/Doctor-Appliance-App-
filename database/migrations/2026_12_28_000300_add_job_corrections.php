<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Corrections by technicians (December 28 task): "Can edit jobs" of each person (on for everyone now and later), the
 * job a change was made from (so a corrected phone shows in that job's history), and the Owner's pending notice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_user', function (Blueprint $table) {
            $table->boolean('can_edit_jobs')->default(true);
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            // No foreign key: the log outlives what it is about.
            $table->unsignedBigInteger('service_job_id')->nullable()->index();
        });

        Schema::create('job_correction_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('service_job_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->jsonb('fields');
            $table->timestamp('due_at');
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['sent_at', 'due_at']);
        });
        // One notice waiting per job and person: corrections made within five minutes join it.
        DB::statement('CREATE UNIQUE INDEX job_correction_alerts_waiting ON job_correction_alerts (service_job_id, user_id) WHERE sent_at IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('job_correction_alerts');
        Schema::table('audit_logs', fn (Blueprint $table) => $table->dropColumn('service_job_id'));
        Schema::table('company_user', fn (Blueprint $table) => $table->dropColumn('can_edit_jobs'));
    }
};
