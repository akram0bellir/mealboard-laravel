<?php

namespace Tests\Unit;

use App\Services\Bookings;
use App\Services\SeatPool;
use App\Services\Settings;
use App\Support\Ids;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The seat pool. The clock is Thursday 2026-11-05; the meal day is Friday 2026-11-06, so the booking deadline is
 * Thursday 14:00 and the pool closes Friday 10:00 (the defaults).
 */
class SeatPoolTest extends TestCase
{
    private const DAY = '2026-11-06';

    protected function setUp(): void
    {
        parent::setUp();
        Settings::put('seat_pool', ['on' => true, 'closeHour' => 10, 'listHour' => 11]);
        $row = (array) (DB::table('meun')->first() ?? []);
        DB::table('meun')->where('day', '>=', self::DAY . ' 00:00:00.000')->where('day', '<=', self::DAY . ' 23:59:59.999')->delete();
        DB::table('meun')->insert(array_merge($row, ['id' => Ids::new(), 'day' => self::DAY . ' 12:00:00.000', 'lunch_title' => 'Couscous']));
    }

    public function test_the_pool_is_closed_before_the_deadline_and_open_after_it(): void
    {
        $p = $this->person();
        $this->order($p, self::DAY, ['lunch']);
        $this->at('2026-11-05 13:59');
        $this->assertNotNull(SeatPool::offer($p, self::DAY, 'lunch'));
        $this->at('2026-11-05 14:00');
        $this->assertNull(SeatPool::offer($p, self::DAY, 'lunch'));
    }

    public function test_the_pool_is_closed_after_the_closing_hour(): void
    {
        $p = $this->person();
        $this->order($p, self::DAY, ['lunch']);
        $this->at('2026-11-06 10:00');
        $this->assertNotNull(SeatPool::offer($p, self::DAY, 'lunch'));
    }

    public function test_the_pool_does_nothing_when_it_is_switched_off(): void
    {
        Settings::put('seat_pool', ['on' => false]);
        $p = $this->person();
        $this->order($p, self::DAY, ['lunch']);
        $this->at('2026-11-05 15:00');
        $this->assertNotNull(SeatPool::offer($p, self::DAY, 'lunch'));
    }

    public function test_first_seat_goes_to_first_request_and_the_giver_gets_no_strike(): void
    {
        [$omar, $sara, $ali, $nour] = [$this->person(), $this->person(), $this->person(), $this->person()];
        $this->order($omar, self::DAY, ['lunch']);
        $this->order($sara, self::DAY, ['lunch']);

        $this->at('2026-11-05 15:00');
        $this->assertNull(SeatPool::offer($omar, self::DAY, 'lunch'));
        $this->at('2026-11-05 18:00');
        $this->assertNull(SeatPool::offer($sara, self::DAY, 'lunch'));
        $this->at('2026-11-05 20:00');
        $this->assertNull(SeatPool::request($ali, self::DAY, 'lunch'));
        $this->at('2026-11-06 08:00');
        $this->assertNull(SeatPool::request($nour, self::DAY, 'lunch'));

        $this->at('2026-11-06 09:59');
        $this->assertSame([], SeatPool::settle(), 'nothing is given out before the closing hour');
        $this->assertSame(['lunch'], $this->meals($omar, self::DAY));

        $this->at('2026-11-06 10:00');
        $this->assertSame(1, count(SeatPool::settle()));
        $this->assertSame([], $this->meals($omar, self::DAY));
        $this->assertSame([], $this->meals($sara, self::DAY));
        $this->assertSame(['lunch'], $this->meals($ali, self::DAY));
        $this->assertSame(['lunch'], $this->meals($nour, self::DAY));
        $this->assertSame(0, $this->strikes($omar));
        $this->assertSame(0, $this->strikes($sara));
        $this->assertSame([], SeatPool::settle(), 'it runs once');
    }

    public function test_extra_requests_get_nothing_and_extra_seats_stay_with_their_owner(): void
    {
        [$a, $b, $c, $d] = [$this->person(), $this->person(), $this->person(), $this->person()];
        $this->order($a, self::DAY, ['lunch']);
        $this->order($b, self::DAY, ['lunch']);

        $this->at('2026-11-05 15:00');
        SeatPool::offer($a, self::DAY, 'lunch');
        SeatPool::offer($b, self::DAY, 'lunch');
        SeatPool::request($c, self::DAY, 'lunch');

        $this->at('2026-11-06 10:00');
        SeatPool::settle();
        $this->assertSame(['lunch'], $this->meals($c, self::DAY));
        $this->assertSame([], $this->meals($a, self::DAY));
        $this->assertSame(['lunch'], $this->meals($b, self::DAY), 'nobody took this seat: it stays booked');
        $this->assertSame([], $this->meals($d, self::DAY));

        // More requests than seats.
        $e = $this->person();
        $f = $this->person();
        $g = $this->person();
        $this->order($e, '2026-11-07', ['lunch']);
        DB::table('meun')->insert(array_merge((array) DB::table('meun')->first(), ['id' => Ids::new(), 'day' => '2026-11-07 12:00:00.000', 'lunch_title' => 'Rice']));
        $this->at('2026-11-06 15:00');
        SeatPool::offer($e, '2026-11-07', 'lunch');
        SeatPool::request($f, '2026-11-07', 'lunch');
        SeatPool::request($g, '2026-11-07', 'lunch');
        $this->at('2026-11-07 10:00');
        SeatPool::settle();
        $this->assertSame(['lunch'], $this->meals($f, '2026-11-07'));
        $this->assertSame([], $this->meals($g, '2026-11-07'));
    }

    public function test_a_withdrawn_seat_or_request_is_not_matched(): void
    {
        [$a, $b] = [$this->person(), $this->person()];
        $this->order($a, self::DAY, ['lunch']);
        $this->at('2026-11-05 15:00');
        SeatPool::offer($a, self::DAY, 'lunch');
        SeatPool::request($b, self::DAY, 'lunch');
        $this->assertNull(SeatPool::withdraw($a, self::DAY, 'lunch'));

        $this->at('2026-11-06 10:00');
        SeatPool::settle();
        $this->assertSame(['lunch'], $this->meals($a, self::DAY));
        $this->assertSame([], $this->meals($b, self::DAY));
    }

    public function test_who_can_ask_for_a_seat(): void
    {
        [$booked, $free] = [$this->person(), $this->person()];
        $this->order($booked, self::DAY, ['dinner']);
        $this->at('2026-11-05 15:00');
        $this->assertNotNull(SeatPool::request($booked, self::DAY, 'lunch'), 'a one-meal plan with another meal that day');
        $this->assertNull(SeatPool::request($free, self::DAY, 'lunch'));
        $this->assertNotNull(SeatPool::request($free, self::DAY, 'lunch'), 'only one request per meal');
        $this->assertNotNull(SeatPool::offer($free, self::DAY, 'lunch'), 'no booking to open');
    }

    public function test_a_pilot_for_chosen_departments_leaves_the_others_out(): void
    {
        Settings::put('seat_pool', ['on' => true, 'closeHour' => 10, 'listHour' => 11, 'departments' => ['IT']]);
        [$it, $other, $itAsker] = [$this->person(['Department' => 'IT']), $this->person(['Department' => 'Kitchen']), $this->person(['Department' => 'it'])];
        $this->order($it, self::DAY, ['lunch']);
        $this->order($other, self::DAY, ['lunch']);
        $this->at('2026-11-05 15:00');

        $this->assertNotNull(SeatPool::offer($other, self::DAY, 'lunch'), 'not in the pilot');
        $this->assertNull(SeatPool::offer($it, self::DAY, 'lunch'));
        $this->assertNull(SeatPool::request($itAsker, self::DAY, 'lunch'), 'the department name is not case sensitive');

        $this->actingAs($other)->get('/week')->assertOk()->assertDontSee('/seats');
        $this->actingAs($other)->get('/seats')->assertOk()->assertSee('The seat pool is not open for you.')->assertDontSee('Give up my meal');
        $this->actingAs($it)->get('/week')->assertOk()->assertSee('/seats');
        $this->actingAs($it)->get('/seats')->assertOk()->assertSee('Take it back');
    }

    public function test_the_pool_has_one_open_day_between_the_deadline_and_the_closing_hour(): void
    {
        $rules = \App\Services\BookingRules::current();
        $s = SeatPool::settings();
        $open = fn (string $at) => SeatPool::openDay($rules, \Carbon\CarbonImmutable::parse($at, config('app.timezone')), $s);

        $this->assertNull($open('2026-11-05 13:59'), 'before the 14:00 deadline');
        $this->assertSame('2026-11-06', $open('2026-11-05 14:00'));
        $this->assertSame('2026-11-06', $open('2026-11-06 09:59'));
        $this->assertNull($open('2026-11-06 10:00'), 'closed at the closing hour');
        $this->assertNull($open('2026-11-06 13:59'));
        $this->assertSame('2026-11-07', $open('2026-11-06 14:00'), 'the next day opens, and only that day');
        $next = SeatPool::nextOpening($rules, \Carbon\CarbonImmutable::parse('2026-11-05 11:00', config('app.timezone')), $s);
        $this->assertSame('2026-11-06', $next['day']);
        $this->assertSame('14:00', $next['opens']->format('H:i'));
    }

    public function test_the_seats_page_works_on_the_open_day_only_whatever_the_request_says(): void
    {
        $p = $this->person();
        $this->order($p, self::DAY, ['lunch']);
        $this->order($p, '2026-11-07', ['lunch']);
        $this->at('2026-11-05 15:00');

        $this->actingAs($p)->get('/seats')->assertOk()->assertSee('Give up my meal');
        $this->actingAs($p)->post('/seats/offer', ['meal' => 'lunch', 'day' => '2026-11-07', 'date' => '2026-11-07'])->assertRedirect('/seats');
        $this->assertSame(1, DB::table('seat_pool')->where('user', $p->id)->count());
        $this->assertSame(self::DAY, DB::table('seat_pool')->where('user', $p->id)->value('day'), 'the day comes from the clock, never from the request');

        $this->at('2026-11-06 10:00');
        $this->actingAs($p)->get('/seats')->assertOk()->assertSee('The pool is closed')->assertDontSee('Give up my meal');
        $this->actingAs($p)->post('/seats/withdraw', ['meal' => 'lunch'])->assertRedirect('/seats');
        $this->assertSame('waiting', DB::table('seat_pool')->where('user', $p->id)->value('status'), 'too late to take it back');
    }

    public function test_a_meal_already_served_cannot_be_opened(): void
    {
        $p = $this->person();
        $this->order($p, self::DAY, ['lunch'], ['attended_lunch' => 1]);
        $this->at('2026-11-05 15:00');
        $this->assertNotNull(SeatPool::offer($p, self::DAY, 'lunch'));
    }

    public function test_transfer_moves_the_meal_and_keeps_the_other_meals(): void
    {
        [$a, $b] = [$this->person(['multiple_meals' => 1]), $this->person()];
        $this->order($a, self::DAY, ['breakfast', 'lunch']);
        $this->assertTrue(Bookings::transfer($a->id, $b->id, self::DAY, 'lunch'));
        $this->assertSame(['breakfast'], $this->meals($a, self::DAY));
        $this->assertSame(['lunch'], $this->meals($b, self::DAY));
        $this->assertFalse(Bookings::transfer($a->id, $b->id, self::DAY, 'lunch'));
    }
}
