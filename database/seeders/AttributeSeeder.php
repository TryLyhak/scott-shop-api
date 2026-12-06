<?php

namespace Database\Seeders;

use App\Models\ProductAttribute;
use Illuminate\Database\Seeder;

class AttributeSeeder extends Seeder
{
    public function run(): void
    {
        // The starting library of variant attributes. 'values' => [English => Khmer]
        $attributes = [
            [
                'name' => 'Size',
                'name_km' => 'ទំហំ',
                'slug' => 'size',
                'values' => ['S' => null, 'M' => null, 'L' => null, 'XL' => null],
            ],
            [
                'name' => 'Color',
                'name_km' => 'ពណ៌',
                'slug' => 'color',
                'values' => ['Black' => 'ខ្មៅ', 'White' => 'ស', 'Red' => 'ក្រហម', 'Blue' => 'ខៀវ'],
            ],
            [
                'name' => 'Storage',
                'name_km' => 'ទំហំផ្ទុក',
                'slug' => 'storage',
                'values' => ['64GB' => null, '128GB' => null, '256GB' => null],
            ],
        ];

        foreach ($attributes as $data) {
            // updateOrCreate = running the seeder twice never creates duplicates
            $attribute = ProductAttribute::updateOrCreate(
                ['slug' => $data['slug']],
                ['name' => $data['name'], 'name_km' => $data['name_km']]
            );

            foreach ($data['values'] as $value => $valueKm) {
                $attribute->values()->updateOrCreate(['value' => $value], ['value_km' => $valueKm]);
            }
        }
    }
}
