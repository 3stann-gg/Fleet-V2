<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('finance_expense_receipt_objects', function (Blueprint $table): void {
            $table->string('object_id', 43);
            $table->unsignedSmallInteger('chunk_index');
            $table->foreignId('evidence_version_id')
                ->constrained('finance_expense_evidence_versions', indexName: 'receipt_object_evidence_fk')
                ->restrictOnDelete();
            $table->string('key_version', 32);
            $table->unsignedTinyInteger('encryption_format');
            // MariaDB/MySQL map LONGTEXT CHARACTER SET binary to LONGBLOB.
            if (DB::connection()->getDriverName() === 'mariadb' || DB::connection()->getDriverName() === 'mysql') {
                $table->longText('encrypted_chunk')->charset('binary');
            } else {
                $table->binary('encrypted_chunk');
            }
            $table->timestamp('created_at');
            $table->primary(['object_id', 'chunk_index']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('finance_expense_receipt_objects')->exists()) {
            throw new RuntimeException('Cannot roll back receipt storage while private evidence exists.');
        }

        Schema::dropIfExists('finance_expense_receipt_objects');
    }
};
