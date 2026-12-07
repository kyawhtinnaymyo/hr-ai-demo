<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database with the HR Lite demo data
     * (two companies, demo users in every role, leave types,
     * balances and requests). Safe to re-run: DemoSeeder clears
     * the old demo rows first.
     */
    public function run(): void
    {
        $this->call(DemoSeeder::class);
    }
}
