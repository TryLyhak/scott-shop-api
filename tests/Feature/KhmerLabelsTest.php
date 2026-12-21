<?php

namespace Tests\Feature;

use App\Models\LoyaltyTransaction;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Support\Arr;
use Tests\TestCase;

// The Angular app shows permissions and provinces through keys it builds at run time
// ('admin.permissions.' + name), so its own key check cannot see them one by one.
// This test takes the REAL lists from the API (the seeded permissions and roles, the
// provinces in config/shop.php, the loyalty types) and checks that the Angular
// translation files (../ng_web/public/i18n) have an English and a Khmer label for each.
// It fails as soon as a permission or province is added without its labels.
class KhmerLabelsTest extends TestCase
{
    /** @return array<string, mixed> one translation file, flattened: 'orders.title' => 'Orders' */
    private function texts(string $file): array
    {
        $path = base_path('../ng_web/public/i18n/'.$file);
        if (! is_file($path)) {
            $this->markTestSkipped("The Angular app is not next to the API ({$path} not found).");
        }

        return Arr::dot(json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR));
    }

    /** @param  array<int, string>  $keys */
    private function assertLabelled(array $keys, string $file): void
    {
        foreach (['en', 'km'] as $language) {
            $texts = $this->texts(str_replace('{lang}', $language, $file));
            $missing = array_values(array_filter($keys, fn (string $key) => trim((string) ($texts[$key] ?? '')) === ''));
            $this->assertSame([], $missing, "No {$language} label in ".str_replace('{lang}', $language, $file));
        }
    }

    public function test_every_permission_and_role_has_a_label(): void
    {
        $permissions = Permission::pluck('name')->all();
        $this->assertNotEmpty($permissions);

        $this->assertLabelled(array_map(fn (string $name) => "permissions.{$name}", $permissions), 'admin/{lang}.json');
        $this->assertLabelled(
            Role::where('name', '!=', 'customer')->pluck('name')->map(fn (string $role) => "roles.{$role}")->all(),
            'admin/{lang}.json',
        );
    }

    public function test_every_province_has_a_label(): void
    {
        // The same key as utils/province.ts: "Siem Reap" -> "provinces.siem_reap"
        $keys = array_map(
            fn (string $name) => 'provinces.'.preg_replace('/[^a-z]+/', '_', strtolower(trim($name))),
            config('shop.provinces'),
        );
        $this->assertNotEmpty($keys);
        $this->assertSame($keys, array_unique($keys), 'Two provinces would share one translation key.');

        $this->assertLabelled($keys, '{lang}.json');
    }

    public function test_every_loyalty_type_has_a_label_and_a_note(): void
    {
        $types = LoyaltyTransaction::TYPES;
        $this->assertLabelled(array_map(fn (string $type) => "loyalty.type.{$type}", $types), '{lang}.json');

        // "adjusted" keeps the reason staff typed; every other type gets a translated note
        $system = array_diff($types, ['adjusted']);
        $this->assertLabelled(array_map(fn (string $type) => "loyalty.note.{$type}", $system), '{lang}.json');
    }
}
