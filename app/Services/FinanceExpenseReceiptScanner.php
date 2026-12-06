<?php

namespace App\Services;

interface FinanceExpenseReceiptScanner
{
    /** Return true only after scanning these exact bytes and determining that they are clean. */
    public function isClean(string $bytes, string $mime): bool;
}
