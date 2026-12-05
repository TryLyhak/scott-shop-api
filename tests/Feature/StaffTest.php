<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StaffTest extends TestCase
{
    // A staff member with a role that holds exactly these permissions
    private function makeStaffWith(array $permissions): User
    {
        $role = Role::create(['name' => 'custom-' . Str::random(6), 'display_name' => 'Custom']);
        $role->permissions()->attach(Permission::whereIn('name', $permissions)->pluck('id'));

        $user = User::factory()->create();
        $user->roles()->attach($role);

        return $user->fresh();
    }

    private function newStaffData(array $overrides = []): array
    {
        return array_merge([
            'name'     => 'New Staff',
            'email'    => 'new.staff@test.com',
            'phone'    => '012 345 678',
            'password' => 'Str0ngPassw0rd',
            'roles'    => ['order_staff'],
        ], $overrides);
    }

    public function test_only_the_super_admin_can_manage_staff(): void
    {
        $target = $this->makeStaff('order_staff');

        $this->getJson('/api/v1/admin/staff')->assertUnauthorized();

        $others = [
            $this->makeCustomer(),
            $this->makeStaff('store_manager'),
            $this->makeStaff('product_manager'),
            $this->makeStaff('customer_support'),
            $this->makeStaff('order_staff'),
        ];

        foreach ($others as $user) {
            Sanctum::actingAs($user);

            $this->getJson('/api/v1/admin/staff')->assertForbidden();
            $this->getJson("/api/v1/admin/staff/{$target->id}")->assertForbidden();
            $this->postJson('/api/v1/admin/staff', $this->newStaffData())->assertForbidden();
            $this->patchJson("/api/v1/admin/staff/{$target->id}", ['name' => 'X'])->assertForbidden();
            $this->postJson("/api/v1/admin/staff/{$target->id}/reset-password", ['password' => 'Str0ngPassw0rd'])->assertForbidden();
            $this->getJson('/api/v1/admin/roles')->assertForbidden();
        }

        $this->assertDatabaseCount('audit_logs', 0);

        Sanctum::actingAs($this->makeStaff('super_admin'));

        $this->getJson('/api/v1/admin/staff')->assertOk();
        $this->getJson('/api/v1/admin/roles')->assertOk();
    }

    public function test_the_list_shows_staff_with_their_roles_and_never_customers(): void
    {
        $admin = $this->makeStaff('super_admin');
        $manager = $this->makeStaff('store_manager');
        $this->makeCustomer(['email' => 'customer@test.com']);
        User::factory()->create(['email' => 'norole@test.com']); // an account with no role at all

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/v1/admin/staff')->assertOk()->assertJsonCount(2, 'data');
        $rows = collect($response->json('data'))->keyBy('id');

        $this->assertTrue($rows[$admin->id]['is_you']);
        $this->assertFalse($rows[$manager->id]['is_you']);
        $this->assertSame('store_manager', $rows[$manager->id]['roles'][0]['name']);
        $this->assertSame('Store Manager', $rows[$manager->id]['roles'][0]['display_name']);
        $response->assertJsonMissingPath('data.0.password');
    }

    public function test_the_list_can_be_searched_filtered_sorted_and_paged(): void
    {
        $admin = $this->makeStaff('super_admin');
        $admin->update(['name' => 'Root Admin', 'email' => 'root.admin@test.com']);

        $alice = $this->makeStaff('order_staff');
        $alice->update(['name' => 'Alice Staff', 'email' => 'alice.staff@test.com', 'phone' => '011 222 333']);

        $bob = $this->makeStaff('product_manager');
        $bob->update(['name' => 'Bob Staff', 'email' => 'bob.staff@test.com', 'is_active' => false]);

        Sanctum::actingAs($admin);

        $names = fn(string $query) => collect($this->getJson("/api/v1/admin/staff?{$query}")->assertOk()->json('data'))
            ->pluck('name')->all();

        $this->assertSame(['Alice Staff'], $names('search=Alice'));
        $this->assertSame(['Bob Staff'], $names('search=bob.staff'));
        $this->assertSame(['Alice Staff'], $names('search=' . urlencode('011 222')));

        $this->assertSame(['Alice Staff'], $names('role=order_staff'));
        $this->assertSame(['Bob Staff'], $names('is_active=0'));
        $this->assertCount(2, $names('is_active=1'));

        $this->assertSame(['Alice Staff', 'Bob Staff', 'Root Admin'], $names('sort=name'));

        $this->getJson('/api/v1/admin/staff?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3);

        $this->getJson('/api/v1/admin/staff?role=banana')->assertUnprocessable();
        $this->getJson('/api/v1/admin/staff?sort=banana')->assertUnprocessable();
        $this->getJson('/api/v1/admin/staff?per_page=500')->assertUnprocessable();
    }

    public function test_a_staff_page_shows_the_roles_and_every_permission(): void
    {
        $staff = $this->makeStaff('order_staff');

        Sanctum::actingAs($this->makeStaff('super_admin'));

        $response = $this->getJson("/api/v1/admin/staff/{$staff->id}")
            ->assertOk()
            ->assertJsonPath('data.roles.0.name', 'order_staff')
            ->assertJsonMissingPath('data.password');

        $this->assertContains('orders.view', $response->json('data.permissions'));
        $this->assertNotContains('products.view', $response->json('data.permissions'));
    }

    public function test_a_customer_account_cannot_be_reached_through_the_staff_routes(): void
    {
        $customer = $this->makeCustomer(['password' => 'Password123']);

        Sanctum::actingAs($this->makeStaff('super_admin'));

        $this->getJson("/api/v1/admin/staff/{$customer->id}")->assertNotFound();
        $this->patchJson("/api/v1/admin/staff/{$customer->id}", ['roles' => ['super_admin']])->assertNotFound();
        $this->postJson("/api/v1/admin/staff/{$customer->id}/reset-password", ['password' => 'BrandNew1Password'])->assertNotFound();
        $this->getJson('/api/v1/admin/staff/99999')->assertNotFound();

        // The customer was not promoted, and the password was not changed
        $this->assertFalse($customer->fresh()->hasRole('super_admin'));
        $this->assertTrue(Hash::check('Password123', $customer->fresh()->password));
    }

    public function test_a_staff_account_can_be_created_and_works_with_only_its_roles(): void
    {
        $admin = $this->makeStaff('super_admin');

        Sanctum::actingAs($admin);

        $response = $this->postJson('/api/v1/admin/staff', $this->newStaffData(['roles' => ['order_staff', 'customer_support']]))
            ->assertCreated()
            ->assertJsonPath('data.email', 'new.staff@test.com')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonMissingPath('data.password');

        $roleNames = collect($response->json('data.roles'))->pluck('name')->sort()->values()->all();
        $this->assertSame(['customer_support', 'order_staff'], $roleNames);

        // The password is stored hashed
        $user = User::where('email', 'new.staff@test.com')->firstOrFail();
        $this->assertTrue(Hash::check('Str0ngPassw0rd', $user->password));
        $this->assertNotSame('Str0ngPassw0rd', $user->password);

        // The audit trail has it, and never the password
        $log = AuditLog::where('action', 'staff.created')->firstOrFail();
        $this->assertSame($admin->id, $log->user_id);
        $this->assertSame($user->id, $log->subject_id);
        $this->assertStringNotContainsString('Str0ngPassw0rd', json_encode($log->toArray()));

        // The new staff member can sign in, and may do only what their roles allow
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/v1/auth/login', ['email' => 'new.staff@test.com', 'password' => 'Str0ngPassw0rd'])
            ->assertOk()
            ->json('token');

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/admin/orders')->assertOk();
        $this->withToken($token)->getJson('/api/v1/admin/products')->assertForbidden();
        $this->withToken($token)->getJson('/api/v1/admin/staff')->assertForbidden();
    }

    public function test_creating_a_staff_account_is_validated(): void
    {
        $this->makeCustomer(['email' => 'taken@test.com']);

        Sanctum::actingAs($this->makeStaff('super_admin'));

        $cases = [
            'a used email'          => [['email' => 'taken@test.com'], 'email'],
            'a bad email'           => [['email' => 'not-an-email'], 'email'],
            'a short password'      => [['password' => 'Ab1'], 'password'],
            'a password without digits'  => [['password' => 'OnlyLettersHere'], 'password'],
            'a password without letters' => [['password' => '1234567890123'], 'password'],
            'no name'               => [['name' => ''], 'name'],
            'no roles'              => [['roles' => []], 'roles'],
            'the customer role'     => [['roles' => ['customer']], 'roles.0'],
            'an unknown role'       => [['roles' => ['wizard']], 'roles.0'],
            'the same role twice'   => [['roles' => ['order_staff', 'order_staff']], 'roles.0'],
            'a very long phone'     => [['phone' => str_repeat('1', 30)], 'phone'],
        ];

        foreach ($cases as [$overrides, $field]) {
            $this->postJson('/api/v1/admin/staff', $this->newStaffData($overrides))
                ->assertUnprocessable()
                ->assertJsonValidationErrors($field);
        }

        $this->assertDatabaseMissing('users', ['email' => 'new.staff@test.com']);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_the_profile_of_a_staff_member_can_be_edited_and_is_recorded(): void
    {
        $staff = $this->makeStaff('order_staff');
        $staff->update(['name' => 'Old Name', 'email' => 'old@test.com', 'phone' => null]);

        Sanctum::actingAs($this->makeStaff('super_admin'));

        $body = ['name' => 'New Name', 'email' => 'new@test.com', 'phone' => '012 999 888'];

        $this->patchJson("/api/v1/admin/staff/{$staff->id}", $body)
            ->assertOk()
            ->assertJsonPath('data.name', 'New Name');

        $fresh = $staff->fresh();
        $this->assertSame('New Name', $fresh->name);
        $this->assertSame('new@test.com', $fresh->email);
        $this->assertSame('012 999 888', $fresh->phone);

        $log = AuditLog::where('action', 'staff.updated')->firstOrFail();
        $this->assertSame('Old Name', $log->metadata['changes']['name']['from']);
        $this->assertSame('New Name', $log->metadata['changes']['name']['to']);

        // Sending the same values again changes nothing and adds no entry
        $this->patchJson("/api/v1/admin/staff/{$staff->id}", $body)->assertOk();
        $this->assertSame(1, AuditLog::where('action', 'staff.updated')->count());
    }

    public function test_an_email_must_stay_unique_when_editing(): void
    {
        $first = $this->makeStaff('order_staff');
        $second = $this->makeStaff('product_manager');
        $customer = $this->makeCustomer(['email' => 'customer@test.com']);

        Sanctum::actingAs($this->makeStaff('super_admin'));

        // A staff member may keep their own email
        $this->patchJson("/api/v1/admin/staff/{$first->id}", ['email' => $first->email, 'name' => 'Renamed'])->assertOk();

        // But not take another account's
        $this->patchJson("/api/v1/admin/staff/{$first->id}", ['email' => $second->email])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->patchJson("/api/v1/admin/staff/{$first->id}", ['email' => $customer->email])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_the_roles_of_a_staff_member_can_be_changed_and_apply_at_once(): void
    {
        $staff = $this->makeStaff('order_staff');
        $this->assertTrue($staff->hasPermission('orders.update_status'));

        Sanctum::actingAs($this->makeStaff('super_admin'));

        $this->patchJson("/api/v1/admin/staff/{$staff->id}", ['roles' => ['product_manager', 'customer_support']])
            ->assertOk();

        $fresh = $staff->fresh();
        $this->assertFalse($fresh->hasRole('order_staff'));
        $this->assertTrue($fresh->hasRole('product_manager'));
        $this->assertTrue($fresh->hasPermission('products.view'));
        $this->assertFalse($fresh->hasPermission('orders.update_status'));

        $log = AuditLog::where('action', 'staff.roles_changed')->firstOrFail();
        $this->assertSame(['order_staff'], $log->metadata['from']);
        $this->assertSame(['customer_support', 'product_manager'], $log->metadata['to']);
    }

    public function test_only_staff_roles_can_be_given(): void
    {
        $staff = $this->makeStaff('order_staff');

        Sanctum::actingAs($this->makeStaff('super_admin'));

        foreach ([['customer'], ['wizard'], [], ['order_staff', 'order_staff']] as $roles) {
            $this->patchJson("/api/v1/admin/staff/{$staff->id}", ['roles' => $roles])->assertUnprocessable();
        }

        $this->assertTrue($staff->fresh()->hasRole('order_staff'));
        $this->assertSame(1, $staff->fresh()->roles()->count());
        $this->assertSame(0, AuditLog::where('action', 'staff.roles_changed')->count());
    }

    public function test_nobody_can_change_their_own_roles_or_status(): void
    {
        $admin = $this->makeStaff('super_admin');
        $this->makeStaff('super_admin'); // a second one, so "the last super admin" is not the reason

        Sanctum::actingAs($admin);

        $this->patchJson("/api/v1/admin/staff/{$admin->id}", ['roles' => ['order_staff']])
            ->assertUnprocessable()->assertJsonValidationErrors('roles');

        $this->patchJson("/api/v1/admin/staff/{$admin->id}", ['is_active' => false])
            ->assertUnprocessable()->assertJsonValidationErrors('is_active');

        // Sending the roles they already have is not a change, and the profile can still be edited
        $this->patchJson("/api/v1/admin/staff/{$admin->id}", ['roles' => ['super_admin']])->assertOk();
        $this->patchJson("/api/v1/admin/staff/{$admin->id}", ['name' => 'Changed Name', 'phone' => '012 000 111'])
            ->assertOk();

        $fresh = $admin->fresh();
        $this->assertTrue($fresh->hasRole('super_admin'));
        $this->assertTrue((bool) $fresh->is_active);
        $this->assertSame('Changed Name', $fresh->name);

        $this->assertSame(0, AuditLog::where('action', 'staff.roles_changed')->count());
        $this->assertSame(0, AuditLog::where('action', 'staff.deactivated')->count());
    }

    public function test_the_last_active_super_admin_cannot_be_removed(): void
    {
        $onlySuper = $this->makeStaff('super_admin');

        // Allowed to manage staff, but not a Super Administrator
        $actor = $this->makeStaffWith(['staff.manage']);

        Sanctum::actingAs($actor);

        $this->patchJson("/api/v1/admin/staff/{$onlySuper->id}", ['is_active' => false])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('is_active')
            ->assertJsonFragment(['There must always be at least one active Super Administrator.']);

        $this->patchJson("/api/v1/admin/staff/{$onlySuper->id}", ['roles' => ['order_staff']])
            ->assertUnprocessable()->assertJsonValidationErrors('roles');

        $this->assertTrue($onlySuper->fresh()->hasRole('super_admin'));
        $this->assertTrue((bool) $onlySuper->fresh()->is_active);

        // With a second active super admin, the first can be deactivated
        $second = $this->makeStaff('super_admin');
        $this->patchJson("/api/v1/admin/staff/{$onlySuper->id}", ['is_active' => false])->assertOk();

        // And now the second one is the last: protected, because an inactive super admin does not count
        $this->patchJson("/api/v1/admin/staff/{$second->id}", ['is_active' => false])
            ->assertUnprocessable()->assertJsonValidationErrors('is_active');
        $this->assertTrue((bool) $second->fresh()->is_active);
    }

    public function test_deactivating_a_staff_member_signs_them_out_and_is_recorded_once(): void
    {
        $admin = $this->makeStaff('super_admin');
        $staff = $this->makeStaff('order_staff');
        $staff->update(['password' => 'Password123']);
        $token = $staff->createToken('auth-token')->plainTextToken;
        $staff->createToken('phone');

        Sanctum::actingAs($admin);

        $this->patchJson("/api/v1/admin/staff/{$staff->id}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->assertFalse((bool) $staff->fresh()->is_active);
        $this->assertSame(0, $staff->tokens()->count());

        // Repeating it changes nothing and adds no entry
        $this->patchJson("/api/v1/admin/staff/{$staff->id}", ['is_active' => false])->assertOk();
        $this->assertSame(1, AuditLog::where('action', 'staff.deactivated')->count());

        // The old token no longer works, and a new sign-in is refused
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['email' => $staff->email, 'password' => 'Password123'])->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();

        // Activating it again is recorded too
        $this->app['auth']->forgetGuards();
        $this->withToken('')->flushHeaders();
        Sanctum::actingAs($admin);

        $this->patchJson("/api/v1/admin/staff/{$staff->id}", ['is_active' => true])->assertOk();
        $this->patchJson("/api/v1/admin/staff/{$staff->id}", ['is_active' => true])->assertOk();

        $this->assertTrue((bool) $staff->fresh()->is_active);
        $this->assertSame(1, AuditLog::where('action', 'staff.activated')->count());
    }

    public function test_a_password_can_be_reset_and_the_staff_member_is_signed_out(): void
    {
        $admin = $this->makeStaff('super_admin');
        $staff = $this->makeStaff('order_staff');
        $staff->update(['password' => 'OldPassw0rd123']);
        $staff->createToken('auth-token');

        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/admin/staff/{$staff->id}/reset-password", ['password' => 'BrandNew1Password'])
            ->assertOk();

        $fresh = $staff->fresh();
        $this->assertTrue(Hash::check('BrandNew1Password', $fresh->password));
        $this->assertFalse(Hash::check('OldPassw0rd123', $fresh->password));
        $this->assertSame(0, $staff->tokens()->count());

        // The entry exists, and never contains the new password
        $log = AuditLog::where('action', 'staff.password_reset')->firstOrFail();
        $this->assertSame($admin->id, $log->user_id);
        $this->assertStringNotContainsString('BrandNew1Password', json_encode($log->toArray()));
    }

    public function test_a_password_reset_is_validated_and_never_for_oneself(): void
    {
        $admin = $this->makeStaff('super_admin');
        $staff = $this->makeStaff('order_staff');
        $staff->update(['password' => 'OldPassw0rd123']);

        Sanctum::actingAs($admin);

        foreach (['short1', 'OnlyLettersHere', '1234567890123', ''] as $weak) {
            $this->postJson("/api/v1/admin/staff/{$staff->id}/reset-password", ['password' => $weak])
                ->assertUnprocessable()->assertJsonValidationErrors('password');
        }

        $this->postJson("/api/v1/admin/staff/{$admin->id}/reset-password", ['password' => 'BrandNew1Password'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');

        $this->assertTrue(Hash::check('OldPassw0rd123', $staff->fresh()->password));
        $this->assertSame(0, AuditLog::where('action', 'staff.password_reset')->count());
    }

    public function test_the_roles_overview_lists_the_staff_roles_with_their_permissions(): void
    {
        $this->makeStaff('order_staff');
        $this->makeStaff('order_staff');

        Sanctum::actingAs($this->makeStaff('super_admin'));

        $response = $this->getJson('/api/v1/admin/roles')->assertOk()->assertJsonCount(5, 'data');
        $roles = collect($response->json('data'))->keyBy('name');

        // The customer role is not a staff role
        $this->assertFalse($roles->has('customer'));

        $this->assertCount(Permission::count(), $roles['super_admin']['permissions']);
        $this->assertContains('orders.view', $roles['order_staff']['permissions']);
        $this->assertNotContains('products.view', $roles['order_staff']['permissions']);

        $this->assertSame(2, $roles['order_staff']['users_count']);
        $this->assertSame(1, $roles['super_admin']['users_count']);
    }
}
