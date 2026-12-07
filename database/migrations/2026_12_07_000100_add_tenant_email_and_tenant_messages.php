<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * December 7 task. Adds two columns; nothing is changed or removed.
 * - properties.site_contact_email: the tenant's email (the tenant block: name, phone, email, access note).
 * - messages.to_tenant: a text to or from the tenant of the job's address (the customer is the landlord who pays).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            $table->string('site_contact_email')->nullable();
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->boolean('to_tenant')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            $table->dropColumn('site_contact_email');
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('to_tenant');
        });
    }
};
