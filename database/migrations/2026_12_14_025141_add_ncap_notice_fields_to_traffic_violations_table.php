<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NCAP (No Contact Apprehension Policy) notices (panel correction #8). A camera-captured notice
 * reaches the registered owner, the hospital, by plate number, not the driver. These columns keep
 * the notice facts and the contest period so the fleet can identify the driver from dispatch
 * records and contest on time. Nothing is verified with MMDA, LTO or any LGU.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('traffic_violations', function (Blueprint $table) {
            $table->string('apprehension_method', 20)->default('on_site')->after('issuing_agency')->index();
            $table->string('notice_number', 100)->nullable()->after('apprehension_method')->index();
            $table->date('notice_date')->nullable()->after('notice_number');
            $table->date('notice_received_date')->nullable()->after('notice_date');
            $table->string('notice_plate_number', 20)->nullable()->after('notice_received_date');
            $table->date('contest_deadline')->nullable()->after('notice_plate_number')->index();
            $table->date('contest_filed_date')->nullable()->after('contest_deadline');
        });
    }

    public function down(): void
    {
        Schema::table('traffic_violations', function (Blueprint $table) {
            $table->dropIndex(['apprehension_method']);
            $table->dropIndex(['notice_number']);
            $table->dropIndex(['contest_deadline']);
            $table->dropColumn([
                'apprehension_method', 'notice_number', 'notice_date', 'notice_received_date',
                'notice_plate_number', 'contest_deadline', 'contest_filed_date',
            ]);
        });
    }
};
