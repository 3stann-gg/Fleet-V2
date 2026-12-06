<?php

namespace App\Support;

enum FinanceExpenseStatus: string
{
    case Submitted = 'SUBMITTED';
    case UnderReview = 'UNDER_REVIEW';
    case Returned = 'RETURNED';
    case Rejected = 'REJECTED';
    case Approved = 'APPROVED';
    case Posted = 'POSTED';
    case VoucherCreated = 'VOUCHER_CREATED';
    case Paid = 'PAID';
    case Cancelled = 'CANCELLED';
    case Reversed = 'REVERSED';
}
