<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuthAndAccessTest extends TestCase
{
    public function test_an_employee_signs_in_and_lands_on_the_week(): void
    {
        $p = $this->person();
        $this->post('/login', ['email' => $p->email, 'password' => 'test12345'])->assertRedirect('/week');
        $this->assertAuthenticatedAs($p);
    }

    public function test_sign_in_works_with_a_username_and_any_letter_case(): void
    {
        $p = $this->person();
        $this->post('/login', ['email' => strtoupper($p->username), 'password' => 'test12345'])->assertRedirect('/week');
    }

    public function test_an_admin_lands_on_the_dashboard(): void
    {
        $a = $this->admin();
        $this->post('/login', ['email' => $a->email, 'password' => 'test12345'])->assertRedirect('/admin');
    }

    public function test_wrong_password_is_refused(): void
    {
        $p = $this->person();
        $this->post('/login', ['email' => $p->email, 'password' => 'nope'])->assertRedirect('/')->assertSessionHas('login_error');
        $this->assertGuest();
    }

    public function test_five_wrong_tries_lock_the_account_for_a_while(): void
    {
        $p = $this->person();
        foreach (range(1, 5) as $i) {
            $this->post('/login', ['email' => $p->email, 'password' => 'wrong'.$i]);
        }
        $this->post('/login', ['email' => $p->email, 'password' => 'test12345'])->assertSessionHas('login_error');
        $this->assertGuest();
        $this->assertStringContainsString('Too many', session('login_error'));
    }

    public function test_a_switched_off_account_cannot_sign_in(): void
    {
        $p = $this->person(['Status' => 0]);
        $this->post('/login', ['email' => $p->email, 'password' => 'test12345'])->assertSessionHas('login_error');
        $this->assertGuest();
    }

    public function test_the_door_account_cannot_use_the_website(): void
    {
        $p = $this->person(['User_Type' => 'door']);
        $this->post('/login', ['email' => $p->email, 'password' => 'test12345'])->assertSessionHas('login_error');
        $this->assertGuest();
    }

    public function test_the_default_password_must_be_changed_first(): void
    {
        $p = $this->person(['password' => password_hash(config('mealboard.default_password'), PASSWORD_BCRYPT)]);
        $this->post('/login', ['email' => $p->email, 'password' => config('mealboard.default_password')])->assertRedirect('/');
        $this->assertGuest();
        $this->assertSame($p->id, session('first_login'));
    }

    public function test_admin_and_manager_can_reset_passwords_only_for_managed_roles(): void
    {
        $employee = $this->person();
        $manager = $this->admin('manager');
        $admin = $this->admin('admin');

        $this->actingAs($manager)->post("/users/{$employee->id}/reset-password")->assertRedirect('/users#u-' . $employee->id);
        $this->assertTrue(password_verify((string) config('mealboard.default_password'), (string) DB::table('user')->where('id', $employee->id)->value('password')));
        $this->actingAs($manager)->post("/users/{$admin->id}/reset-password")->assertForbidden();

        $this->actingAs($admin)->post("/users/{$manager->id}/reset-password")->assertRedirect('/users#u-' . $manager->id);
        $this->actingAs($admin)->post("/users/{$admin->id}/reset-password")->assertForbidden();
    }

    public function test_a_manager_cannot_change_a_password_when_editing_a_user(): void
    {
        $employee = $this->person();
        $before = (string) DB::table('user')->where('id', $employee->id)->value('password');

        $this->actingAs($this->admin('manager'))->post("/users/{$employee->id}", [
            'firstname' => 'A', 'lastname' => 'B', 'position' => 'P', 'email' => $employee->email,
            'department' => \App\Services\Departments::names()[0], 'Status' => 1,
            'password' => 'newpassword1', 'password_confirmation' => 'newpassword1',
        ]);

        $this->assertSame($before, (string) DB::table('user')->where('id', $employee->id)->value('password'));
    }

    public function test_guests_are_sent_to_the_login_page(): void
    {
        foreach (['/week', '/profile', '/admin', '/users', '/system'] as $url) {
            $this->get($url)->assertRedirect('/');
        }
    }

    public function test_sign_out_ends_the_session(): void
    {
        $this->actingAs($this->person())->post('/logout');
        $this->assertGuest();
    }

    public function test_an_employee_never_sees_the_admin_side(): void
    {
        $e = $this->person();
        foreach (['/week', '/notifications', '/report', '/profile'] as $url) {
            $this->actingAs($e)->get($url)->assertOk();
        }
        foreach (['/admin', '/users', '/diners', '/settings', '/system', '/invoices'] as $url) {
            $this->actingAs($e)->get($url)->assertRedirect('/week');
        }
    }

    public function test_the_admin_side_never_shows_the_employee_pages(): void
    {
        $this->actingAs($this->admin())->get('/week')->assertOk();
        $this->actingAs($this->admin('manager'))->get('/week')->assertOk();
        $this->actingAs($this->admin('super_admin'))->get('/week')->assertOk();
    }

    public function test_a_manager_opens_every_admin_page_but_not_super_admin_pages(): void
    {
        $m = $this->admin('manager');
        foreach (['/admin', '/meals', '/users', '/attendance', '/serve', '/reports', '/statistics', '/invoices', '/penalties', '/admain_notifications'] as $url) {
            $this->actingAs($m)->get($url)->assertOk();
        }
        $this->actingAs($m)->get('/settings')->assertDontSee('Department rules');
        $this->actingAs($m)->get('/system')->assertForbidden();
    }

    public function test_a_manager_cannot_book_people_but_admins_can(): void
    {
        $p = $this->person();
        $m = $this->admin('manager');
        $this->actingAs($m)->get('/diners')->assertForbidden();
        $this->actingAs($m)->post('/diners', ['date' => '2026-11-06', 'users' => [$p->id], 'meals' => ['lunch']])->assertForbidden();
        $this->actingAs($m)->get('/admin')->assertOk()->assertDontSee('href="/diners"', false);
        $this->actingAs($this->admin('admin'))->get('/diners')->assertOk();
        $this->actingAs($this->admin('super_admin'))->get('/diners')->assertOk();
    }

    public function test_apply_department_rules_gives_the_meals_to_everyone_in_it(): void
    {
        $name = \App\Services\Departments::names()[0];
        $id = (string) \Illuminate\Support\Facades\DB::table('department_rules')->where('department', $name)->value('id');
        $in = $this->person(['Department' => $name, 'Breakfast' => 0, 'Lunch' => 0, 'Dinner' => 1]);
        $out = $this->person(['Department' => 'Elsewhere', 'Breakfast' => 0, 'Lunch' => 0, 'Dinner' => 1]);

        $this->actingAs($this->admin('manager'))->post("/settings/departments/{$id}/apply", ['meals' => [$id => ['lunch' => 1]]])->assertForbidden();
        $this->actingAs($this->admin('admin'))->post("/settings/departments/{$id}/apply", ['meals' => [$id => ['breakfast' => 1, 'lunch' => 1]]])->assertRedirect('/settings#departments');
        $this->actingAs($this->admin('admin'))->get('/settings')->assertOk()->assertSee('Department rules')->assertDontSee('/settings/smtp', false);
        $this->actingAs($this->admin('admin'))->post('/settings/smtp', [])->assertForbidden();

        $u = \Illuminate\Support\Facades\DB::table('user')->where('id', $in->id)->first();
        $this->assertSame([1, 1, 0], [(int) $u->Breakfast, (int) $u->Lunch, (int) $u->Dinner]);
        $o = \Illuminate\Support\Facades\DB::table('user')->where('id', $out->id)->first();
        $this->assertSame([0, 0, 1], [(int) $o->Breakfast, (int) $o->Lunch, (int) $o->Dinner]);
    }

    public function test_the_shared_kitchen_login_lands_on_the_kitchen_counts(): void
    {
        $k = $this->person(['username' => 'kitchen', 'password' => password_hash('Secret-pass-9', PASSWORD_BCRYPT)]);
        $this->post('/login', ['email' => 'kitchen', 'password' => 'Secret-pass-9'])->assertRedirect('/kitchen');
        $this->actingAs($k)->get('/kitchen')->assertOk();
        $this->actingAs($k)->get('/profile')->assertOk()->assertSee('href="/kitchen"', false);
        $this->assertTrue(\App\Support\Roles::isKitchen('Kitchen'));
        $this->assertFalse(\App\Support\Roles::isKitchen('akram'));
    }

    public function test_an_admin_opens_everything_but_the_super_admin_pages(): void
    {
        $a = $this->admin('admin');
        foreach (['/admin', '/meals', '/users', '/diners', '/attendance', '/serve', '/reports', '/statistics', '/invoices', '/penalties', '/admain_notifications'] as $url) {
            $this->actingAs($a)->get($url)->assertOk();
        }
        $this->actingAs($a)->get('/system')->assertForbidden();
        $this->actingAs($a)->post('/system/cron')->assertForbidden();
        $this->actingAs($this->admin('manager'))->post('/settings/prices', ['price' => ['lunch' => 1]])->assertForbidden();
        $this->actingAs($a)->get('/settings')->assertOk()->assertSee('/settings/prices', false);
    }

    public function test_the_super_admin_opens_settings_and_system(): void
    {
        $s = $this->admin('super_admin');
        foreach (['/settings', '/system'] as $url) {
            $this->actingAs($s)->get($url)->assertOk();
        }
    }

    public function test_only_staff_can_use_the_admin_actions(): void
    {
        $e = $this->person();
        $order = $this->order($e, '2026-11-04', ['lunch']);
        $this->actingAs($e)->post("/attendance/{$order}", ['meals' => 'lunch'])->assertRedirect('/week');
        $this->assertSame(0, (int) DB::table('oder')->where('id', $order)->value('no_show_lunch'));
        $this->actingAs($e)->post('/diners', ['date' => '2026-11-06', 'users' => [$e->id], 'meals' => ['lunch']])->assertRedirect('/week');
        $this->assertSame([], $this->meals($e, '2026-11-06'));
    }
}
