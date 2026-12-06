<?php

namespace App\Models;

class FinanceExpenseEvidenceVersion extends ImmutableFinanceExpenseRecord
{
    protected $hidden = ['details', 'receipt_path'];

    protected $fillable = [
        'version', 'details', 'source_digest', 'receipt_path', 'receipt_sha256', 'receipt_mime',
        'receipt_size', 'scan_state', 'prepared_by', 'screened_at',
    ];

    protected function casts(): array
    {
        return ['details' => 'encrypted:array', 'screened_at' => 'immutable_datetime'];
    }
}
