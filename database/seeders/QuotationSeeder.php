<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Quotation;
use Illuminate\Database\Seeder;

class QuotationSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        Branch::query()->each(function (Branch $branch): void {
            Quotation::factory()->for($branch)->create([
                'guest_name' => 'Sample quotation (demo only)',
                'currency' => $branch->currency,
            ]);
        });
    }
}
