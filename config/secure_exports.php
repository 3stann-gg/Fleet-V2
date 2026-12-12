<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Password-protected PDF exports
    |--------------------------------------------------------------------------
    |
    | Reports & Analytics PDFs that carry a file password are rendered on the
    | server and encrypted by qpdf with AES-256 (PDF 2.0, revision 6). When qpdf
    | is missing or the result fails verification, no file is returned: the
    | export never falls back to an unprotected or weakly encrypted PDF.
    |
    */

    'protected_pdf' => [
        'qpdf_binary' => env('FLEET_QPDF_BINARY', 'qpdf'),

        // Short-lived, per-request folders; each is removed before the response is sent.
        // Point this at a memory-backed (tmpfs) folder in production so the plaintext copy
        // never reaches persistent disk.
        'work_path' => env('FLEET_SECURE_PDF_WORK_PATH', storage_path('framework/secure-pdf')),

        'timeout_seconds' => 60,

        // fleet:secure-pdf:prune-orphans removes request folders left by a killed worker once
        // they are this old and no export holds their lock. It never goes below a safe minimum.
        'orphan_after_minutes' => 60,
    ],

];
