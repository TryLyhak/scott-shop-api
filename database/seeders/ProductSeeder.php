<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Seeder;

class ProductSeeder extends Seeder
{
    public function run(): void
    {
        // category = the category slug from CategorySeeder
        $products = [
            ['category' => 'phones',          'name' => 'Galaxy Nova 5G',       'slug' => 'galaxy-nova-5g',       'brand' => 'Nova',    'price' => 599.00, 'sale_price' => 549.00, 'sku' => 'PH-NOVA-001', 'stock' => 25, 'featured' => true,  'status' => 'active', 'description' => 'A fast 5G smartphone with a bright 6.5 inch display.'],
            ['category' => 'phones',          'name' => 'Pixel Lite',           'slug' => 'pixel-lite',           'brand' => 'Lite',    'price' => 299.00, 'sale_price' => null,   'sku' => 'PH-LITE-001', 'stock' => 3,  'featured' => false, 'status' => 'active', 'description' => 'An affordable phone with a great camera.'],
            ['category' => 'laptops',         'name' => 'UltraBook Air 14',     'slug' => 'ultrabook-air-14',     'brand' => 'Ultra',   'price' => 999.00, 'sale_price' => null,   'sku' => 'LP-AIR-001',  'stock' => 10, 'featured' => true,  'status' => 'active', 'description' => 'A light 14 inch laptop made for students and travel.'],
            ['category' => 'mens-clothing',   'name' => 'Classic Cotton T-Shirt', 'slug' => 'classic-cotton-t-shirt', 'brand' => 'Everyday', 'price' => 15.00,  'sale_price' => 12.00,  'sku' => 'MC-TEE-001',  'stock' => 100, 'featured' => false, 'status' => 'active', 'description' => 'A soft everyday t-shirt made from 100% cotton.'],
            ['category' => 'womens-clothing', 'name' => 'Summer Floral Dress',  'slug' => 'summer-floral-dress',  'brand' => 'Bloom',   'price' => 39.00,  'sale_price' => null,   'sku' => 'WC-DRS-001',  'stock' => 0,  'featured' => false, 'status' => 'active', 'description' => 'A light floral dress for hot days.'],
            ['category' => 'jewelry',         'name' => 'Silver Chain Necklace', 'slug' => 'silver-chain-necklace', 'brand' => 'Lumi',    'price' => 79.00,  'sale_price' => null,   'sku' => 'JW-NCK-001',  'stock' => 15, 'featured' => true,  'status' => 'active', 'description' => 'A simple sterling silver necklace.'],
            ['category' => 'home-living',     'name' => 'Ceramic Coffee Mug Set', 'slug' => 'ceramic-coffee-mug-set', 'brand' => 'Home&Co', 'price' => 24.00,  'sale_price' => null,   'sku' => 'HL-MUG-001',  'stock' => 40, 'featured' => false, 'status' => 'active', 'description' => 'A set of four handmade ceramic mugs.'],
            // A draft: must NOT appear in the public shop
            ['category' => 'home-living',     'name' => 'Draft Test Lamp',      'slug' => 'draft-test-lamp',      'brand' => 'Home&Co', 'price' => 49.00,  'sale_price' => null,   'sku' => 'HL-LMP-001',  'stock' => 5,  'featured' => false, 'status' => 'draft',  'description' => 'A lamp that is not ready to sell yet.'],
        ];

        foreach ($products as $data) {
            // Find the category by its slug (the category seeder must run first)
            $category = Category::where('slug', $data['category'])->firstOrFail();

            // updateOrCreate = create it, or update it if the slug already exists
            Product::updateOrCreate(
                ['slug' => $data['slug']],
                [
                    'category_id'    => $category->id,
                    'name'           => $data['name'],
                    'brand'          => $data['brand'],
                    'description'    => $data['description'],
                    'price'          => $data['price'],
                    'sale_price'     => $data['sale_price'],
                    'sku'            => $data['sku'],
                    'stock_quantity' => $data['stock'],
                    'is_featured'    => $data['featured'],
                    'status'         => $data['status'],
                ]
            );
        }
    }
}
