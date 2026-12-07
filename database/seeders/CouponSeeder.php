<?php

namespace Database\Seeders;

use App\Models\Coupon;
use Illuminate\Database\Seeder;

class CouponSeeder extends Seeder
{
    public function run(): void
    {
        // updateOrCreate: running the seeder twice does not make duplicates
        Coupon::updateOrCreate(['code' => 'WELCOME10'], [
            'description'        => '10% off your order (up to $50)',
            'type'               => 'percent',
            'value'              => 10,
            'min_subtotal'       => 20,
            'max_discount'       => 50,
            'per_customer_limit' => 1,
            'is_active'          => true,
        ]);

        Coupon::updateOrCreate(['code' => 'SAVE5'], [
            'description'  => '$5 off orders of $30 or more',
            'type'         => 'fixed',
            'value'        => 5,
            'min_subtotal' => 30,
            'usage_limit'  => 100,
            'is_active'    => true,
        ]);
    }
}
