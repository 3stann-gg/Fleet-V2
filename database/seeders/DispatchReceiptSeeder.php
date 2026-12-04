<?php

namespace Database\Seeders;

use App\Models\Clinical1\DispatchReceipt;
use Illuminate\Database\Seeder;

final class DispatchReceiptSeeder extends Seeder
{
    public function run(): void
    {
        abort_unless(app()->environment('local', 'testing'), 403);

        DispatchReceipt::factory()->create();
    }
}
