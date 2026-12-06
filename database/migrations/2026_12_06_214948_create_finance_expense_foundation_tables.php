<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_expenses', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('source_fuel_log_id')->unique();
            $table->string('fuel_number', 50);
            $table->string('instance_namespace', 64);
            $table->string('fleet_transaction_id', 128)->unique();
            $table->char('document_claim', 64)->unique();
            $table->string('cost_center_code', 16);
            $table->string('budget_category', 32);
            $table->string('delivery_state', 24)->default('local_only');
            foreach (['review_state', 'posting_state', 'voucher_state', 'payment_state'] as $state) {
                $table->string($state, 24)->nullable();
            }
            $table->string('provider_reference')->nullable();
            $table->unsignedBigInteger('provider_sequence')->nullable();
            $table->timestamp('provider_occurred_at')->nullable();
            $table->timestamps();
        });

        Schema::create('finance_expense_evidence_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('finance_expense_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->text('details');
            $table->char('source_digest', 64);
            $table->string('receipt_path');
            $table->char('receipt_sha256', 64);
            $table->string('receipt_mime', 32);
            $table->unsignedInteger('receipt_size');
            $table->string('scan_state', 16);
            $table->unsignedBigInteger('prepared_by');
            $table->timestamp('screened_at')->nullable();
            $table->timestamp('created_at');
            $table->unique(['finance_expense_id', 'version'], 'expense_evidence_version_unique');
        });

        Schema::create('finance_expense_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('finance_expense_id')->constrained()->restrictOnDelete();
            $table->foreignId('finance_expense_evidence_version_id')->constrained(indexName: 'expense_request_evidence_fk')->restrictOnDelete();
            $table->unsignedInteger('revision')->default(1);
            $table->text('snapshot');
            $table->char('payload_sha256', 64);
            $table->unsignedBigInteger('validated_by');
            $table->timestamp('validated_at');
            $table->unsignedBigInteger('submitted_by')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('created_at');
            $table->unique(['finance_expense_id', 'finance_expense_evidence_version_id', 'revision'], 'expense_request_revision_unique');
        });

        Schema::create('finance_expense_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('finance_expense_id')->constrained()->restrictOnDelete();
            $table->foreignId('finance_expense_evidence_version_id')->nullable()->constrained(indexName: 'expense_event_evidence_fk')->restrictOnDelete();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('type', 32);
            $table->unsignedBigInteger('provider_sequence')->nullable();
            $table->string('provider_status', 24)->nullable();
            $table->timestamp('provider_occurred_at')->nullable();
            $table->string('provider_reference')->nullable();
            $table->timestamp('created_at');
            $table->unique(['finance_expense_id', 'provider_sequence'], 'expense_provider_sequence_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_expense_events');
        Schema::dropIfExists('finance_expense_requests');
        Schema::dropIfExists('finance_expense_evidence_versions');
        Schema::dropIfExists('finance_expenses');
    }
};
