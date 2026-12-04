<?php

namespace App\Services;

class FinanceHostResolver
{
    /** @return list<string> */
    public function addresses(string $host): array
    {
        return @gethostbynamel($host.'.') ?: [];
    }
}
