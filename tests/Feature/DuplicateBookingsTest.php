<?php

namespace Tests\Feature;

use App\Services\DuplicateBookings;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DuplicateBookingsTest extends TestCase
{
    private const DAY = '2026-11-04';

    private function rowsOf(string $userId): array
    {
        return DB::table('oder')->where('user', $userId)->get()->all();
    }

    public function test_served_and_missed_become_one_served_booking_and_the_pause_ends(): void
    {
        $p = $this->person(['Strikes' => 4, 'period_start' => '2026-11-01 12:00:00.000', 'blocked_until' => '2026-12-01 12:00:00.000']);
        foreach (['2026-11-01', '2026-11-02', '2026-11-03', self::DAY] as $day) {
            $this->order($p, $day, ['lunch'], ['no_show_lunch' => 1]);
            $served[] = $this->order($p, $day, ['lunch'], ['attended_lunch' => 1]);
        }
        DuplicateBookings::clean();

        $rows = $this->rowsOf($p->id);
        $this->assertEqualsCanonicalizing($served, array_column($rows, 'id'), 'the served rows stay');
        $this->assertSame([0], array_values(array_unique(array_map(fn ($r) => (int) $r->no_show_lunch, $rows))));
        $this->assertSame(0, $this->strikes($p));
        $this->assertNull(DB::table('user')->where('id', $p->id)->value('blocked_until'));
    }

    public function test_missed_twice_stays_missed_once(): void
    {
        $p = $this->person(['Strikes' => 2, 'period_start' => '2026-11-04 12:00:00.000']);
        $this->order($p, self::DAY, ['lunch'], ['no_show_lunch' => 1]);
        $this->order($p, self::DAY, ['lunch'], ['no_show_lunch' => 1]);
        DuplicateBookings::clean();
        $this->assertCount(1, $this->rowsOf($p->id));
        $this->assertSame(1, (int) $this->rowsOf($p->id)[0]->no_show_lunch);
        $this->assertSame(1, $this->strikes($p));
    }

    public function test_different_meals_are_all_kept(): void
    {
        $p = $this->person();
        $this->order($p, self::DAY, ['breakfast']);
        $this->order($p, self::DAY, ['dinner'], ['attended_dinner' => 1]);
        DuplicateBookings::clean();
        $this->assertCount(1, $this->rowsOf($p->id));
        $this->assertSame(['breakfast', 'dinner'], $this->meals($p, self::DAY));
        $this->assertSame(1, (int) $this->rowsOf($p->id)[0]->attended_dinner);
    }

    public function test_strikes_of_a_newer_period_are_left_alone(): void
    {
        $p = $this->person(['Strikes' => 1, 'period_start' => '2026-11-03 12:00:00.000']);
        $this->order($p, '2026-09-15', ['lunch'], ['no_show_lunch' => 1]);
        $this->order($p, '2026-09-15', ['lunch'], ['attended_lunch' => 1]);
        DuplicateBookings::clean();
        $this->assertCount(1, $this->rowsOf($p->id));
        $this->assertSame(1, $this->strikes($p));
    }

    public function test_single_bookings_are_not_touched_and_a_second_run_finds_nothing(): void
    {
        $p = $this->person(['Strikes' => 1, 'period_start' => '2026-11-03 12:00:00.000']);
        $this->order($p, '2026-11-03', ['lunch'], ['no_show_lunch' => 1]);
        $this->order($p, self::DAY, ['lunch']);
        $before = $this->rowsOf($p->id);
        DuplicateBookings::clean();
        $this->assertEquals($before, $this->rowsOf($p->id));
        $this->assertSame(1, $this->strikes($p));
        $this->assertSame([], DuplicateBookings::find());
    }

    public function test_the_system_page_lists_first_and_cleans_only_when_confirmed(): void
    {
        $dir = storage_path('framework/testing/clean-' . uniqid());
        config(['mealboard.backup_dir' => $dir]);
        $p = $this->person(['lastname' => 'BookedTwice']);
        $this->order($p, self::DAY, ['lunch'], ['no_show_lunch' => 1]);
        $this->order($p, self::DAY, ['lunch'], ['attended_lunch' => 1]);

        $this->actingAs($this->admin('admin'))->post('/system/duplicates', ['confirm' => 1])->assertForbidden();
        $super = $this->admin('super_admin');
        $this->actingAs($super)->get('/system')->assertOk()->assertSee('BookedTwice');
        $this->actingAs($super)->post('/system/duplicates')->assertSessionHas('system_status', fn ($s) => $s[0] === false);
        $this->assertCount(2, $this->rowsOf($p->id), 'looking changes nothing');

        $this->actingAs($super)->post('/system/duplicates', ['confirm' => 1])->assertRedirect('/system')->assertSessionHas('system_status', fn ($s) => $s[0] === true);
        $this->assertCount(1, $this->rowsOf($p->id));
        $files = glob($dir . '/before-cleaning-*.sql.gz');
        $this->assertCount(1, $files);
        $this->actingAs($super)->get('/system')->assertOk()->assertDontSee('BookedTwice');
        array_map('unlink', glob($dir . '/*'));
        rmdir($dir);
    }

    public function test_nothing_is_cleaned_when_the_backup_fails(): void
    {
        config(['mealboard.backup_dir' => __FILE__ . '/not-a-folder']);
        $p = $this->person();
        $this->order($p, self::DAY, ['lunch']);
        $this->order($p, self::DAY, ['lunch']);
        $this->actingAs($this->admin('super_admin'))->post('/system/duplicates', ['confirm' => 1])->assertSessionHas('system_status', fn ($s) => $s[0] === false);
        $this->assertCount(2, $this->rowsOf($p->id));
    }
}
