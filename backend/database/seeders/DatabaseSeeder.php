<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Always creates the owner login. Sample data is opt-in so a production
     * `db:seed` never fills a real business with demo records:
     *   ORDERDESK_DEMO_SEED=true php artisan migrate:fresh --seed
     * QA logins (qa.staff, qa.hotel.a, qa.hotel.b) are added with the demo data
     * when QA_PASSWORD is set.
     */
    public function run(): void
    {
        $this->call(OwnerSeeder::class);
        if (filter_var(env('ORDERDESK_DEMO_SEED', false), FILTER_VALIDATE_BOOL)) {
            $this->call(DemoSeeder::class);
        }
    }
}
