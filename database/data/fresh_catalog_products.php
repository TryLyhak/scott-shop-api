<?php

/*
 * The 27 products that shop:fresh-catalog adds: 3 in each of the 9 product categories.
 * Brand names are invented (no real brands, trademarks or people). Every SKU starts with "FC-".
 * Pictures are added by hand in Admin > Products.
 *
 * Products with options list them under 'variants': 'values' names the option type and the value
 * (they must exist in Admin > Options), 'price' is the option's own price (null = the product price).
 */

// Shared spec rows (name in English and Khmer, value in English and Khmer)
$spec = fn (string $name, string $nameKm, string $value, ?string $valueKm = null): array => [
    'name' => $name, 'name_km' => $nameKm, 'value' => $value, 'value_km' => $valueKm ?? $value,
];

// Clothing: 4 options (2 sizes x 2 colours), each with 8 in stock
$clothing = fn (string $sku, array $sizes, array $colours): array => collect($sizes)
    ->crossJoin($colours)
    ->map(fn (array $pair) => [
        'sku' => $sku.'-'.$pair[0].'-'.strtoupper(substr($pair[1], 0, 3)),
        'values' => ['size' => $pair[0], 'color' => $pair[1]],
        'price' => null,
        'stock' => 8,
    ])->all();

// Phones: 128GB and 256GB in Black and White, each with 10 in stock
$phone = fn (string $sku, float $price128, float $price256): array => collect(['128GB' => $price128, '256GB' => $price256])
    ->flatMap(fn (float $price, string $storage) => collect(['Black', 'White'])->map(fn (string $colour) => [
        'sku' => $sku.'-'.substr($storage, 0, 3).'-'.strtoupper(substr($colour, 0, 3)),
        'values' => ['storage' => $storage, 'color' => $colour],
        'price' => $price,
        'stock' => 10,
    ]))->values()->all();

return [
    // ---- Phones ----
    [
        'category' => 'phones', 'sku' => 'FC-PHN-001', 'brand' => 'Pheaktra Mobile', 'price' => 299, 'is_featured' => true,
        'name' => 'Pheaktra P5 Smartphone', 'name_km' => 'ទូរសព្ទឆ្លាតវៃ Pheaktra P5',
        'description' => 'A 6.5-inch phone with a bright screen, a 5000 mAh battery and a dual camera. A good phone for every day.',
        'description_km' => 'ទូរសព្ទទំហំ 6.5 អ៊ីញ មានអេក្រង់ភ្លឺ ថ្ម 5000 mAh និងកាមេរ៉ាពីរ។ ជាទូរសព្ទល្អសម្រាប់ប្រើប្រាស់រៀងរាល់ថ្ងៃ។',
        'specs' => [$spec('Screen', 'អេក្រង់', '6.5 inch', '6.5 អ៊ីញ'), $spec('Battery', 'ថ្ម', '5000 mAh'), $spec('Camera', 'កាមេរ៉ា', '50 MP + 8 MP')],
        'variants' => $phone('FC-PHN-001', 299, 349),
    ],
    [
        'category' => 'phones', 'sku' => 'FC-PHN-002', 'brand' => 'Pheaktra Mobile', 'price' => 449,
        'name' => 'Pheaktra P7 Pro', 'name_km' => 'ទូរសព្ទ Pheaktra P7 Pro',
        'description' => 'Our best phone: a 6.7-inch screen, a triple camera that takes clear photos at night, and fast charging.',
        'description_km' => 'ទូរសព្ទល្អបំផុតរបស់យើង៖ អេក្រង់ 6.7 អ៊ីញ កាមេរ៉ាបីដែលថតរូបច្បាស់នៅពេលយប់ និងសាកថ្មលឿន។',
        'specs' => [$spec('Screen', 'អេក្រង់', '6.7 inch', '6.7 អ៊ីញ'), $spec('Battery', 'ថ្ម', '4800 mAh'), $spec('Camera', 'កាមេរ៉ា', '108 MP + 12 MP + 5 MP'), $spec('Charging', 'ការសាកថ្ម', '67 W fast charging', 'សាកលឿន 67 W')],
        'variants' => $phone('FC-PHN-002', 449, 519),
    ],
    [
        'category' => 'phones', 'sku' => 'FC-PHN-003', 'brand' => 'Pheaktra Mobile', 'price' => 179,
        'name' => 'Pheaktra Lite 3', 'name_km' => 'ទូរសព្ទ Pheaktra Lite 3',
        'description' => 'A light, simple phone with a long-lasting battery. Good as a first phone or a second phone.',
        'description_km' => 'ទូរសព្ទស្រាល និងងាយប្រើ មានថ្មប្រើបានយូរ។ ល្អសម្រាប់ជាទូរសព្ទដំបូង ឬទូរសព្ទទីពីរ។',
        'specs' => [$spec('Screen', 'អេក្រង់', '6.1 inch', '6.1 អ៊ីញ'), $spec('Battery', 'ថ្ម', '4500 mAh'), $spec('Weight', 'ទម្ងន់', '165 g', '165 ក្រាម')],
        'variants' => $phone('FC-PHN-003', 179, 219),
    ],

    // ---- Laptops ----
    [
        'category' => 'laptops', 'sku' => 'FC-LAP-001', 'brand' => 'Sovanna Tech', 'price' => 649, 'sale_price' => 599, 'stock' => 12, 'is_featured' => true,
        'name' => 'Sovanna Book 14', 'name_km' => 'កុំព្យូទ័រយួរដៃ Sovanna Book 14',
        'description' => 'A thin 14-inch laptop for study and work, with a full-day battery and a quiet keyboard.',
        'description_km' => 'កុំព្យូទ័រយួរដៃស្តើងទំហំ 14 អ៊ីញ សម្រាប់ការសិក្សា និងការងារ មានថ្មប្រើបានពេញមួយថ្ងៃ និងក្តារចុចស្ងាត់។',
        'specs' => [$spec('Processor', 'ខួរក្បាលម៉ាស៊ីន', '8-core, 4.2 GHz', '8 ស្នូល 4.2 GHz'), $spec('Memory', 'អង្គចងចាំ (RAM)', '16 GB'), $spec('Storage', 'ទំហំផ្ទុក', '512 GB SSD'), $spec('Screen', 'អេក្រង់', '14 inch Full HD', '14 អ៊ីញ Full HD')],
    ],
    [
        'category' => 'laptops', 'sku' => 'FC-LAP-002', 'brand' => 'Sovanna Tech', 'price' => 1099, 'stock' => 8,
        'name' => 'Sovanna Book 16 Pro', 'name_km' => 'កុំព្យូទ័រយួរដៃ Sovanna Book 16 Pro',
        'description' => 'A powerful 16-inch laptop for design, video and games, with a bright high-resolution screen.',
        'description_km' => 'កុំព្យូទ័រយួរដៃខ្លាំងទំហំ 16 អ៊ីញ សម្រាប់ការរចនា វីដេអូ និងហ្គេម មានអេក្រង់ភ្លឺ និងច្បាស់ខ្លាំង។',
        'specs' => [$spec('Processor', 'ខួរក្បាលម៉ាស៊ីន', '12-core, 5.0 GHz', '12 ស្នូល 5.0 GHz'), $spec('Memory', 'អង្គចងចាំ (RAM)', '32 GB'), $spec('Storage', 'ទំហំផ្ទុក', '1 TB SSD'), $spec('Graphics', 'កាតក្រាហ្វិក', '8 GB graphics card', 'កាតក្រាហ្វិក 8 GB')],
    ],
    [
        'category' => 'laptops', 'sku' => 'FC-LAP-003', 'brand' => 'Sovanna Tech', 'price' => 429, 'stock' => 15,
        'name' => 'Sovanna Student 13', 'name_km' => 'កុំព្យូទ័រយួរដៃ Sovanna Student 13',
        'description' => 'A small, light laptop for students: easy to carry to class, with enough power for documents and online lessons.',
        'description_km' => 'កុំព្យូទ័រយួរដៃតូច និងស្រាលសម្រាប់សិស្ស៖ ងាយយកទៅថ្នាក់រៀន និងមានកម្លាំងគ្រប់គ្រាន់សម្រាប់ឯកសារ និងការរៀនតាមអនឡាញ។',
        'specs' => [$spec('Processor', 'ខួរក្បាលម៉ាស៊ីន', '4-core, 3.6 GHz', '4 ស្នូល 3.6 GHz'), $spec('Memory', 'អង្គចងចាំ (RAM)', '8 GB'), $spec('Storage', 'ទំហំផ្ទុក', '256 GB SSD'), $spec('Weight', 'ទម្ងន់', '1.2 kg', '1.2 គីឡូក្រាម')],
    ],

    // ---- Men's clothing ----
    [
        'category' => 'mens-clothing', 'sku' => 'FC-MEN-001', 'brand' => 'Riverline Wear', 'price' => 12,
        'name' => 'Riverline Cotton T-Shirt', 'name_km' => 'អាវយឺតកប្បាស Riverline',
        'description' => 'A soft cotton T-shirt with a classic round neck. Cool and comfortable in hot weather.',
        'description_km' => 'អាវយឺតកប្បាសទន់ កមូលបែបបុរាណ។ ត្រជាក់ និងស្រួលពាក់នៅពេលអាកាសធាតុក្តៅ។',
        'specs' => [$spec('Material', 'សម្ភារៈ', '100% cotton', 'កប្បាស 100%'), $spec('Fit', 'រាង', 'Regular fit', 'រាងធម្មតា'), $spec('Care', 'ការថែទាំ', 'Machine wash cold', 'បោកម៉ាស៊ីនជាមួយទឹកត្រជាក់')],
        'variants' => $clothing('FC-MEN-001', ['M', 'L'], ['Black', 'Blue']),
    ],
    [
        'category' => 'mens-clothing', 'sku' => 'FC-MEN-002', 'brand' => 'Riverline Wear', 'price' => 24, 'is_featured' => true,
        'name' => 'Riverline Linen Shirt', 'name_km' => 'អាវក្រណាត់លីនិន Riverline',
        'description' => 'A light linen shirt with buttons, good for the office or a weekend out.',
        'description_km' => 'អាវក្រណាត់លីនិនស្រាលមានឡេវ ល្អសម្រាប់ទៅការិយាល័យ ឬដើរលេងចុងសប្តាហ៍។',
        'specs' => [$spec('Material', 'សម្ភារៈ', 'Linen and cotton', 'លីនិន និងកប្បាស'), $spec('Fit', 'រាង', 'Slim fit', 'រាងស្តើង'), $spec('Care', 'ការថែទាំ', 'Hand wash', 'បោកដោយដៃ')],
        'variants' => $clothing('FC-MEN-002', ['M', 'L'], ['Black', 'Blue']),
    ],
    [
        'category' => 'mens-clothing', 'sku' => 'FC-MEN-003', 'brand' => 'Riverline Wear', 'price' => 28,
        'name' => 'Riverline Chino Trousers', 'name_km' => 'ខោជីណូ Riverline',
        'description' => 'Smart, comfortable trousers with a little stretch. They go well with a T-shirt or a shirt.',
        'description_km' => 'ខោស្អាត និងស្រួលពាក់ មានភាពយឺតបន្តិច។ ពាក់ជាមួយអាវយឺត ឬអាវមានឡេវក៏សមដែរ។',
        'specs' => [$spec('Material', 'សម្ភារៈ', '98% cotton, 2% elastane', 'កប្បាស 98% អេឡាស្ទែន 2%'), $spec('Fit', 'រាង', 'Straight leg', 'ជើងត្រង់'), $spec('Care', 'ការថែទាំ', 'Machine wash cold', 'បោកម៉ាស៊ីនជាមួយទឹកត្រជាក់')],
        'variants' => $clothing('FC-MEN-003', ['M', 'L'], ['Black', 'Blue']),
    ],

    // ---- Women's clothing ----
    [
        'category' => 'womens-clothing', 'sku' => 'FC-WOM-001', 'brand' => 'Champa Studio', 'price' => 32, 'is_featured' => true,
        'name' => 'Champa Wrap Dress', 'name_km' => 'រ៉ូបរុំ Champa',
        'description' => 'A flowing wrap dress that ties at the waist. Easy to wear for work or a party.',
        'description_km' => 'រ៉ូបរុំទន់ភ្លន់ ចងនៅចង្កេះ។ ងាយពាក់ទៅធ្វើការ ឬទៅពិធីជប់លៀង។',
        'specs' => [$spec('Material', 'សម្ភារៈ', 'Soft viscose', 'វីស្កូសទន់'), $spec('Length', 'ប្រវែង', 'Below the knee', 'ក្រោមជង្គង់'), $spec('Care', 'ការថែទាំ', 'Hand wash', 'បោកដោយដៃ')],
        'variants' => $clothing('FC-WOM-001', ['S', 'M'], ['Red', 'White']),
    ],
    [
        'category' => 'womens-clothing', 'sku' => 'FC-WOM-002', 'brand' => 'Champa Studio', 'price' => 26,
        'name' => 'Champa Silk Blouse', 'name_km' => 'អាវសូត្រ Champa',
        'description' => 'A smooth blouse with a soft shine. Wear it with trousers or a skirt.',
        'description_km' => 'អាវរលោង មានពន្លឺទន់ៗ។ ពាក់ជាមួយខោ ឬសំពត់ក៏បាន។',
        'specs' => [$spec('Material', 'សម្ភារៈ', 'Silk blend', 'សូត្រលាយ'), $spec('Fit', 'រាង', 'Relaxed fit', 'រាងធូរ'), $spec('Care', 'ការថែទាំ', 'Dry clean or hand wash', 'បោកអ៊ុតស្ងួត ឬបោកដោយដៃ')],
        'variants' => $clothing('FC-WOM-002', ['S', 'M'], ['Red', 'White']),
    ],
    [
        'category' => 'womens-clothing', 'sku' => 'FC-WOM-003', 'brand' => 'Champa Studio', 'price' => 22,
        'name' => 'Champa Pleated Skirt', 'name_km' => 'សំពត់ផ្នត់ Champa',
        'description' => 'A light pleated skirt with an elastic waist. It moves nicely when you walk.',
        'description_km' => 'សំពត់ផ្នត់ស្រាល មានខ្សែយឺតនៅចង្កេះ។ វាយោលស្អាតពេលអ្នកដើរ។',
        'specs' => [$spec('Material', 'សម្ភារៈ', 'Polyester', 'ប៉ូលីអេស្ទែរ'), $spec('Length', 'ប្រវែង', 'Mid-calf', 'ពាក់កណ្តាលកំភួនជើង'), $spec('Care', 'ការថែទាំ', 'Machine wash cold', 'បោកម៉ាស៊ីនជាមួយទឹកត្រជាក់')],
        'variants' => $clothing('FC-WOM-003', ['S', 'M'], ['Red', 'White']),
    ],

    // ---- Jewelry ----
    [
        'category' => 'jewelry', 'sku' => 'FC-JEW-001', 'brand' => 'Sorya Jewels', 'price' => 45, 'sale_price' => 39, 'stock' => 20,
        'name' => 'Sorya Silver Lotus Necklace', 'name_km' => 'ខ្សែកប្រាក់រាងផ្កាឈូក Sorya',
        'description' => 'A fine silver chain with a small lotus flower pendant. Comes in a gift box.',
        'description_km' => 'ខ្សែកប្រាក់ល្អិត មានប៉ោលរាងផ្កាឈូកតូចមួយ។ មកជាមួយប្រអប់កាដូ។',
        'specs' => [$spec('Material', 'សម្ភារៈ', '925 sterling silver', 'ប្រាក់ 925'), $spec('Chain length', 'ប្រវែងខ្សែ', '45 cm', '45 សង់ទីម៉ែត្រ'), $spec('Pendant size', 'ទំហំប៉ោល', '12 mm', '12 មីលីម៉ែត្រ')],
    ],
    [
        'category' => 'jewelry', 'sku' => 'FC-JEW-002', 'brand' => 'Sorya Jewels', 'price' => 29, 'stock' => 25,
        'name' => 'Sorya Gold-Plated Hoop Earrings', 'name_km' => 'ក្រវិលរង្វង់ស្រោបមាស Sorya',
        'description' => 'Light hoop earrings with a gold-coloured finish, nice for every day.',
        'description_km' => 'ក្រវិលរង្វង់ស្រាល ពណ៌មាស ស្អាតសម្រាប់ពាក់រៀងរាល់ថ្ងៃ។',
        'specs' => [$spec('Material', 'សម្ភារៈ', 'Gold-plated brass', 'លង្ហិនស្រោបមាស'), $spec('Diameter', 'អង្កត់ផ្ចិត', '25 mm', '25 មីលីម៉ែត្រ'), $spec('Closure', 'ប្រភេទបិទ', 'Hinged', 'មានត្នាប់')],
    ],
    [
        'category' => 'jewelry', 'sku' => 'FC-JEW-003', 'brand' => 'Sorya Jewels', 'price' => 15, 'stock' => 30, 'is_featured' => true,
        'name' => 'Sorya Beaded Bracelet', 'name_km' => 'ខ្សែដៃអង្កាំ Sorya',
        'description' => 'A colourful bracelet of small glass beads on a stretch cord. One size fits most wrists.',
        'description_km' => 'ខ្សែដៃចម្រុះពណ៌ធ្វើពីអង្កាំកែវតូចៗ លើខ្សែយឺត។ ទំហំមួយសមនឹងកដៃភាគច្រើន។',
        'specs' => [$spec('Material', 'សម្ភារៈ', 'Glass beads', 'អង្កាំកែវ'), $spec('Size', 'ទំហំ', 'Stretch, 16–19 cm', 'យឺត 16–19 សង់ទីម៉ែត្រ'), $spec('Colours', 'ពណ៌', 'Mixed', 'ចម្រុះ')],
    ],

    // ---- Home & living ----
    [
        'category' => 'home-living', 'sku' => 'FC-HOM-001', 'brand' => 'Teak & Clay', 'price' => 19, 'stock' => 18,
        'name' => 'Teak & Clay Serving Board', 'name_km' => 'ក្តារដាក់ម្ហូប Teak & Clay',
        'description' => 'A solid wooden board for serving fruit, bread or snacks. Each one has its own wood pattern.',
        'description_km' => 'ក្តារឈើរឹងសម្រាប់ដាក់ផ្លែឈើ នំបុ័ង ឬចំណីអាហារ។ ក្តារនីមួយៗមានសាច់ឈើខុសៗគ្នា។',
        'specs' => [$spec('Material', 'សម្ភារៈ', 'Teak wood', 'ឈើម៉ៃសាក់'), $spec('Size', 'ទំហំ', '40 x 20 cm', '40 x 20 សង់ទីម៉ែត្រ'), $spec('Care', 'ការថែទាំ', 'Hand wash, dry well', 'លាងដោយដៃ ហើយសម្ងួតឱ្យស្ងួត')],
    ],
    [
        'category' => 'home-living', 'sku' => 'FC-HOM-002', 'brand' => 'Teak & Clay', 'price' => 24, 'sale_price' => 19, 'stock' => 14, 'is_featured' => true,
        'name' => 'Teak & Clay Ceramic Vase', 'name_km' => 'ថូសេរ៉ាមិច Teak & Clay',
        'description' => 'A hand-made ceramic vase with a soft glaze. Beautiful with fresh or dried flowers.',
        'description_km' => 'ថូសេរ៉ាមិចធ្វើដោយដៃ លាបថ្នាំរលោងទន់ៗ។ ស្អាតជាមួយផ្កាស្រស់ ឬផ្កាស្ងួត។',
        'specs' => [$spec('Material', 'សម្ភារៈ', 'Glazed ceramic', 'សេរ៉ាមិចលាបថ្នាំ'), $spec('Height', 'កម្ពស់', '25 cm', '25 សង់ទីម៉ែត្រ'), $spec('Made by', 'ការផលិត', 'Hand', 'ធ្វើដោយដៃ')],
    ],
    [
        'category' => 'home-living', 'sku' => 'FC-HOM-003', 'brand' => 'Teak & Clay', 'price' => 17, 'stock' => 22,
        'name' => 'Teak & Clay Woven Storage Basket', 'name_km' => 'កន្ត្រកត្បាញ Teak & Clay',
        'description' => 'A woven basket with handles for towels, toys or magazines.',
        'description_km' => 'កន្ត្រកត្បាញមានដៃកាន់ សម្រាប់ដាក់កន្សែង ប្រដាប់ក្មេងលេង ឬទស្សនាវដ្តី។',
        'specs' => [$spec('Material', 'សម្ភារៈ', 'Water hyacinth', 'កំភ្លោក'), $spec('Size', 'ទំហំ', '35 x 30 cm', '35 x 30 សង់ទីម៉ែត្រ'), $spec('Handles', 'ដៃកាន់', 'Two', 'ពីរ')],
    ],

    // ---- Anime (original characters only) ----
    [
        'category' => 'anime', 'sku' => 'FC-ANI-001', 'brand' => 'Starbloom Figures', 'price' => 39, 'stock' => 10, 'is_featured' => true,
        'name' => 'Starbloom Moonlit Swordswoman Figure', 'name_km' => 'តុក្កតាអ្នកដាវក្រោមពន្លឺព្រះចន្ទ Starbloom',
        'description' => 'A detailed painted figure of our own character, the Moonlit Swordswoman, on a round stand.',
        'description_km' => 'តុក្កតាលាបពណ៌លម្អិតនៃតួអង្គផ្ទាល់ខ្លួនរបស់យើង អ្នកដាវក្រោមពន្លឺព្រះចន្ទ លើជើងទម្រមូល។',
        'specs' => [$spec('Height', 'កម្ពស់', '20 cm', '20 សង់ទីម៉ែត្រ'), $spec('Material', 'សម្ភារៈ', 'PVC', 'PVC'), $spec('Age', 'អាយុ', '15+', '15 ឆ្នាំឡើងទៅ')],
    ],
    [
        'category' => 'anime', 'sku' => 'FC-ANI-002', 'brand' => 'Starbloom Figures', 'price' => 18, 'stock' => 16,
        'name' => 'Starbloom Little Fox Spirit Plush', 'name_km' => 'តុក្កតាសំឡីវិញ្ញាណកញ្ជ្រោងតូច Starbloom',
        'description' => 'A soft plush toy of our little fox spirit character, with a fluffy tail.',
        'description_km' => 'តុក្កតាសំឡីទន់នៃតួអង្គវិញ្ញាណកញ្ជ្រោងតូចរបស់យើង មានកន្ទុយរោមទន់ៗ។',
        'specs' => [$spec('Height', 'កម្ពស់', '30 cm', '30 សង់ទីម៉ែត្រ'), $spec('Material', 'សម្ភារៈ', 'Soft polyester', 'ប៉ូលីអេស្ទែរទន់'), $spec('Age', 'អាយុ', '3+', '3 ឆ្នាំឡើងទៅ')],
    ],
    [
        'category' => 'anime', 'sku' => 'FC-ANI-003', 'brand' => 'Starbloom Figures', 'price' => 9, 'stock' => 40,
        'name' => 'Starbloom Sky Pirate Acrylic Stand', 'name_km' => 'ស្តង់អាគ្រីលីកចោរសមុទ្រលើមេឃ Starbloom',
        'description' => 'A clear acrylic stand with a colourful picture of our Sky Pirate character. Nice on a desk.',
        'description_km' => 'ស្តង់អាគ្រីលីកថ្លា មានរូបចម្រុះពណ៌នៃតួអង្គចោរសមុទ្រលើមេឃរបស់យើង។ ស្អាតលើតុ។',
        'specs' => [$spec('Height', 'កម្ពស់', '15 cm', '15 សង់ទីម៉ែត្រ'), $spec('Material', 'សម្ភារៈ', 'Acrylic', 'អាគ្រីលីក'), $spec('Age', 'អាយុ', '8+', '8 ឆ្នាំឡើងទៅ')],
    ],

    // ---- Toy cars ----
    [
        'category' => 'car', 'sku' => 'FC-CAR-001', 'brand' => 'Little Tuk Toys', 'price' => 8, 'stock' => 35,
        'name' => 'Little Tuk Pull-Back Tuk-Tuk', 'name_km' => 'ប្រដាប់ក្មេងលេងតុកតុកទាញថយក្រោយ Little Tuk',
        'description' => 'Pull it back, let go and watch the little tuk-tuk race across the floor.',
        'description_km' => 'ទាញថយក្រោយ លែងដៃ ហើយមើលតុកតុកតូចនេះរត់លើឥដ្ឋ។',
        'specs' => [$spec('Length', 'ប្រវែង', '12 cm', '12 សង់ទីម៉ែត្រ'), $spec('Material', 'សម្ភារៈ', 'Metal and plastic', 'ដែក និងប្លាស្ទិក'), $spec('Age', 'អាយុ', '3+', '3 ឆ្នាំឡើងទៅ')],
    ],
    [
        'category' => 'car', 'sku' => 'FC-CAR-002', 'brand' => 'Little Tuk Toys', 'price' => 35, 'sale_price' => 29, 'stock' => 12, 'is_featured' => true,
        'name' => 'Little Tuk Remote Control Racer', 'name_km' => 'ឡានប្រណាំងបញ្ជាពីចម្ងាយ Little Tuk',
        'description' => 'A fast remote control car with a rechargeable battery and soft rubber tyres.',
        'description_km' => 'ឡានបញ្ជាពីចម្ងាយលឿន មានថ្មសាកបាន និងកង់កៅស៊ូទន់។',
        'specs' => [$spec('Speed', 'ល្បឿន', 'Up to 15 km/h', 'រហូតដល់ 15 គីឡូម៉ែត្រ/ម៉ោង'), $spec('Battery', 'ថ្ម', 'Rechargeable, 30 min play', 'សាកបាន លេងបាន 30 នាទី'), $spec('Age', 'អាយុ', '6+', '6 ឆ្នាំឡើងទៅ')],
    ],
    [
        'category' => 'car', 'sku' => 'FC-CAR-003', 'brand' => 'Little Tuk Toys', 'price' => 16, 'stock' => 20,
        'name' => 'Little Tuk Die-Cast Bus Set', 'name_km' => 'ឈុតឡានក្រុងដែក Little Tuk',
        'description' => 'Three small metal buses in bright colours, with doors that open.',
        'description_km' => 'ឡានក្រុងដែកតូចៗបីគ្រឿង ពណ៌ភ្លឺ មានទ្វារបើកបាន។',
        'specs' => [$spec('Pieces', 'ចំនួនគ្រឿង', '3 buses', 'ឡានក្រុង 3 គ្រឿង'), $spec('Material', 'សម្ភារៈ', 'Die-cast metal', 'ដែកចាក់ពុម្ព'), $spec('Age', 'អាយុ', '3+', '3 ឆ្នាំឡើងទៅ')],
    ],

    // ---- Toy airplanes ----
    [
        'category' => 'airplane', 'sku' => 'FC-AIR-001', 'brand' => 'Skyhop Models', 'price' => 6, 'stock' => 40,
        'name' => 'Skyhop Foam Glider', 'name_km' => 'យន្តហោះរំកិលស្នោ Skyhop',
        'description' => 'A light foam glider that flies far with one throw. Safe for playing outside.',
        'description_km' => 'យន្តហោះស្នោស្រាល ហោះបានឆ្ងាយដោយការបោះតែម្តង។ មានសុវត្ថិភាពសម្រាប់លេងនៅខាងក្រៅ។',
        'specs' => [$spec('Wingspan', 'ប្រវែងស្លាប', '48 cm', '48 សង់ទីម៉ែត្រ'), $spec('Material', 'សម្ភារៈ', 'Foam', 'ស្នោ'), $spec('Age', 'អាយុ', '5+', '5 ឆ្នាំឡើងទៅ')],
    ],
    [
        'category' => 'airplane', 'sku' => 'FC-AIR-002', 'brand' => 'Skyhop Models', 'price' => 22, 'stock' => 15, 'is_featured' => true,
        'name' => 'Skyhop Wooden Biplane Kit', 'name_km' => 'ឈុតផ្គុំយន្តហោះស្លាបពីរជាន់ធ្វើពីឈើ Skyhop',
        'description' => 'Build and paint your own wooden biplane. All the parts and a small brush are in the box.',
        'description_km' => 'ផ្គុំ និងលាបពណ៌យន្តហោះស្លាបពីរជាន់ធ្វើពីឈើដោយខ្លួនឯង។ គ្រឿងទាំងអស់ និងជក់តូចមួយមាននៅក្នុងប្រអប់។',
        'specs' => [$spec('Pieces', 'ចំនួនគ្រឿង', '42', '42'), $spec('Material', 'សម្ភារៈ', 'Wood', 'ឈើ'), $spec('Age', 'អាយុ', '8+', '8 ឆ្នាំឡើងទៅ')],
    ],
    [
        'category' => 'airplane', 'sku' => 'FC-AIR-003', 'brand' => 'Skyhop Models', 'price' => 34, 'stock' => 10,
        'name' => 'Skyhop Airliner Model 1:200', 'name_km' => 'គំរូយន្តហោះដឹកអ្នកដំណើរ Skyhop 1:200',
        'description' => 'A detailed metal model of a passenger plane, with a stand for your shelf.',
        'description_km' => 'គំរូយន្តហោះដឹកអ្នកដំណើរធ្វើពីដែក លម្អិតល្អ មានជើងទម្រសម្រាប់ដាក់លើធ្នើ។',
        'specs' => [$spec('Scale', 'មាត្រដ្ឋាន', '1:200'), $spec('Length', 'ប្រវែង', '28 cm', '28 សង់ទីម៉ែត្រ'), $spec('Material', 'សម្ភារៈ', 'Die-cast metal', 'ដែកចាក់ពុម្ព')],
    ],
];
