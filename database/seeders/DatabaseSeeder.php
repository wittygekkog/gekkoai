<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            AdminSeeder::class,
            SettingSeeder::class,
            TenantSeeder::class,
            OrganizationSeeder::class,
            AgentTemplateSeeder::class,
            ExampleSeeder::class,
        ]);
    }
}
