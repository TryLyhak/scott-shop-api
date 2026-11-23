<?php

namespace Database\Seeders;

use App\Models\Category;
use Illuminate\Database\Seeder;

class CategorySeeder extends Seeder
{
    public function run(): void
    {
        // Top-level categories. 'children' are created under each one.
        $categories = [
            [
                'name' => 'Electronics',
                'name_km' => 'អេឡិចត្រូនិច',
                'slug' => 'electronics',
                'children' => [
                    ['name' => 'Phones',  'name_km' => 'ទូរស័ព្ទ',          'slug' => 'phones'],
                    ['name' => 'Laptops', 'name_km' => 'កុំព្យូទ័រយួរដៃ', 'slug' => 'laptops'],
                ],
            ],
            [
                'name' => 'Fashion',
                'name_km' => 'ម៉ូដ',
                'slug' => 'fashion',
                'children' => [
                    ['name' => "Men's Clothing",   'name_km' => 'សម្លៀកបំពាក់បុរស',  'slug' => 'mens-clothing'],
                    ['name' => "Women's Clothing", 'name_km' => 'សម្លៀកបំពាក់ស្ត្រី', 'slug' => 'womens-clothing'],
                ],
            ],
            [
                'name' => 'Jewelry',
                'name_km' => 'គ្រឿងអលង្ការ',
                'slug' => 'jewelry',
                'children' => [],
            ],
            [
                'name' => 'Home & Living',
                'name_km' => 'ផ្ទះ និងការរស់នៅ',
                'slug' => 'home-living',
                'children' => [],
            ],
        ];

        foreach ($categories as $order => $data) {
            // updateOrCreate = create it, or update it if the slug already exists
            $parent = Category::updateOrCreate(
                ['slug' => $data['slug']],
                [
                    'name'       => $data['name'],
                    'name_km'    => $data['name_km'],
                    'sort_order' => $order,
                    'is_active'  => true,
                ]
            );

            foreach ($data['children'] as $childOrder => $child) {
                Category::updateOrCreate(
                    ['slug' => $child['slug']],
                    [
                        'parent_id'  => $parent->id,
                        'name'       => $child['name'],
                        'name_km'    => $child['name_km'],
                        'sort_order' => $childOrder,
                        'is_active'  => true,
                    ]
                );
            }
        }
    }
}
