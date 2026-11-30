<?php

namespace Database\Seeders;

use App\Models\Organization;
use App\Models\Tenant;
use Illuminate\Database\Seeder;

class OrganizationSeeder extends Seeder
{
    public function run(): void
    {
        $organization = Organization::query()->updateOrCreate(
            ['slug' => 'wittygekko'],
            [
                'name' => 'WittyGekko',
                'description' => 'Default organization for GekkoAI multi-SBU operations.',
                'timezone' => 'Asia/Manila',
                'status' => 'active',
            ],
        );

        Tenant::query()->whereNull('organization_id')->update([
            'organization_id' => $organization->id,
        ]);
    }
}
