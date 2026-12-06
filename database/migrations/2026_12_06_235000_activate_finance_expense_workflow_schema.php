<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_expense_receipt_claims', function (Blueprint $table): void {
            $table->char('document_key', 64)->primary();
            $table->foreignId('finance_expense_id')->constrained()->restrictOnDelete();
        });
        DB::table('finance_expense_receipt_claims')->insertUsing(
            ['document_key', 'finance_expense_id'],
            DB::table('finance_expenses')->select(['canonical_document_claim', 'id'])->whereNotNull('canonical_document_claim'),
        );

        Schema::table('finance_expenses', function (Blueprint $table): void {
            $table->dropUnique('finance_expenses_document_claim_unique');
            $table->dropUnique('finance_expense_canonical_claim_unique');
            $table->unsignedInteger('accepted_revision')->default(0);
            $table->longText('provider_observation')->nullable();
        });

        Schema::table('finance_expense_requests', function (Blueprint $table): void {
            $table->unique(['finance_expense_id', 'finance_expense_evidence_version_id', 'revision', 'contract_version'], 'expense_request_contract_revision_unique');
            $table->dropUnique('expense_request_revision_unique');
        });

        Schema::create('finance_expense_operations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('finance_expense_id')->constrained()->restrictOnDelete();
            $table->foreignId('finance_expense_evidence_version_id')->nullable()->constrained(indexName: 'expense_operation_evidence_fk')->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->string('kind', 12);
            $table->longText('payload');
            $table->char('semantic_digest', 64);
            $table->char('receipt_claim', 64)->nullable();
            $table->unsignedBigInteger('actor_id');
            $table->string('state', 32);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedTinyInteger('lookups')->default(0);
            $table->timestamp('retry_at')->nullable();
            $table->string('result_code', 40)->nullable();
            $table->string('existing_reference', 100)->nullable();
            $table->timestamps();
            $table->unique(['finance_expense_id', 'revision', 'kind'], 'expense_operation_identity_unique');
        });
        Schema::table('finance_expense_events', function (Blueprint $table): void {
            $table->uuid('operation_id')->nullable()->index();
            $table->string('result_code', 40)->nullable();
            $table->char('wire_digest', 64)->nullable();
        });
        Schema::create('finance_expense_sync_checkpoints', function (Blueprint $table): void {
            $table->string('namespace', 64)->primary();
            $table->string('anchor', 24);
            $table->string('watermark', 24);
            $table->text('cursor')->nullable();
            $table->text('seen_cursors')->nullable();
            $table->text('page_progress')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('finance_expense_operations')->exists()
            || DB::table('finance_expenses')->whereNotNull('provider_observation')->exists()
            || DB::table('finance_expense_sync_checkpoints')->exists()
            || DB::table('finance_expense_requests')->where('contract_version', '>=', 3)->exists()) {
            throw new RuntimeException('Disable Finance expense features and retain the schema and audit history.');
        }

        Schema::dropIfExists('finance_expense_sync_checkpoints');
        Schema::table('finance_expense_events', function (Blueprint $table): void {
            $table->dropIndex(['operation_id']);
            $table->dropColumn(['operation_id', 'result_code', 'wire_digest']);
        });
        Schema::dropIfExists('finance_expense_operations');
        Schema::table('finance_expense_requests', function (Blueprint $table): void {
            $table->unique(['finance_expense_id', 'finance_expense_evidence_version_id', 'revision'], 'expense_request_revision_unique');
            $table->dropUnique('expense_request_contract_revision_unique');
        });
        Schema::table('finance_expenses', function (Blueprint $table): void {
            $table->unique('document_claim');
            $table->unique('canonical_document_claim', 'finance_expense_canonical_claim_unique');
            $table->dropColumn(['accepted_revision', 'provider_observation']);
        });
        Schema::dropIfExists('finance_expense_receipt_claims');
    }
};
