<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Internal registration and insurance record metadata. Every column is nullable and nothing
 * is backfilled: a legacy vehicle stays "Not Recorded" until authorized staff enter the values
 * from its documents. These are internal Fleet records, not LTO-verified data. Uniqueness of
 * identifiers is enforced by application validation because legacy values were never captured.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->string('conduction_sticker_number', 50)->nullable()->after('plate_number');
            $table->string('mv_file_number', 50)->nullable()->after('conduction_sticker_number');
            $table->string('engine_number', 50)->nullable()->after('mv_file_number');
            $table->string('chassis_number', 50)->nullable()->after('engine_number');
            $table->string('registration_record_status', 20)->nullable()->after('registration_expiry');
            $table->date('registration_date')->nullable()->after('registration_record_status');
            $table->string('certificate_of_registration_number', 50)->nullable()->after('registration_date');
            $table->string('official_receipt_number', 50)->nullable()->after('certificate_of_registration_number');
            $table->timestamp('registration_reviewed_at')->nullable()->after('official_receipt_number');
            $table->foreignId('registration_reviewed_by')->nullable()->after('registration_reviewed_at')->constrained('users')->nullOnDelete();
            $table->string('insurance_policy_number', 100)->nullable()->after('insurance_expiry');
            $table->string('ownership_transfer_status', 20)->nullable()->after('known_maintenance_issues');
            $table->date('ownership_transfer_completed_at')->nullable()->after('ownership_transfer_status');
        });
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('registration_reviewed_by');
            $table->dropColumn([
                'conduction_sticker_number',
                'mv_file_number',
                'engine_number',
                'chassis_number',
                'registration_record_status',
                'registration_date',
                'certificate_of_registration_number',
                'official_receipt_number',
                'registration_reviewed_at',
                'insurance_policy_number',
                'ownership_transfer_status',
                'ownership_transfer_completed_at',
            ]);
        });
    }
};
