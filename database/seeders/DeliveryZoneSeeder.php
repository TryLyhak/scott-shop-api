<?php

namespace Database\Seeders;

use App\Models\DeliveryZone;
use App\Models\DeliveryZoneProvince;
use Illuminate\Database\Seeder;

class DeliveryZoneSeeder extends Seeder
{
    public function run(): void
    {
        // Placeholder fees: change them later from the admin side
        $zones = [
            [
                'name'              => 'Phnom Penh',
                'name_km'           => 'ភ្នំពេញ',
                'fee'               => 1.50,
                'free_delivery_min' => 50,
                'sort_order'        => 0,
                'provinces'         => ['Phnom Penh'],
            ],
            [
                'name'              => 'Provinces',
                'name_km'           => 'ខេត្ត',
                'fee'               => 3.00,
                'free_delivery_min' => 50,
                'sort_order'        => 1,
                // Every other province in the shop's list
                'provinces'         => array_values(array_diff(config('shop.provinces'), ['Phnom Penh'])),
            ],
        ];

        foreach ($zones as $data) {
            $provinces = $data['provinces'];
            unset($data['provinces']);

            // firstOrCreate: creates the zone only if it is missing, so running this seeder
            // again never overwrites fees that were changed later
            $zone = DeliveryZone::firstOrCreate(['name' => $data['name']], $data);

            foreach ($provinces as $province) {
                DeliveryZoneProvince::firstOrCreate(
                    ['province' => $province],
                    ['delivery_zone_id' => $zone->id]
                );
            }
        }
    }
}
