<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('private_trip_proofs', function (Blueprint $table): void {
            $table->string('path', 191)->primary();
            $table->string('mime', 32);
            $table->mediumText('contents');
        });
    }

    public function down(): void
    {
        if (DB::table('private_trip_proofs')->exists()) {
            throw new RuntimeException('Keep private trip proofs when rolling back application code.');
        }

        Schema::drop('private_trip_proofs');
    }
};
