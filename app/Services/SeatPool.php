<?php

namespace App\Services;

use App\Models\User;
use App\Support\Days;
use App\Support\Ids;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The seat pool. The order goes to the company at the booking deadline (default 14:00 the day before). From then
 * until the closing hour on the meal day (default 10:00) a person who booked can open their seat, and a person who
 * did not book can ask for one. At the closing hour the first seat opened goes to the first person who asked.
 * The giver gets no strike; a seat nobody took stays with its owner (a no-show is a normal no-show).
 */
class SeatPool
{
    private const COLUMN = ['breakfast' => 'bool', 'lunch' => 'bool2', 'dinner' => 'bool3'];

    private const DISH = ['breakfast' => 'brakfast_title', 'lunch' => 'lunch_title', 'dinner' => 'Dinner_title'];

    /** on, closeHour (meal day), listHour (when the corrected order list goes out). */
    public static function settings(): array
    {
        $s = array_merge(['on' => false, 'closeHour' => 10, 'listHour' => 11, 'departments' => []], Settings::get('seat_pool'));
        return [
            'on' => (bool) $s['on'],
            'closeHour' => max(0, min(23, (int) $s['closeHour'])),
            'listHour' => max(0, min(23, (int) $s['listHour'])),
            'departments' => array_values(array_filter(array_map('strval', (array) $s['departments']))),
        ];
    }

    /** Is the pool available to this person: everyone when no department is chosen (a pilot lists the departments). */
    public static function allowed(User $user, array $s): bool
    {
        if ($s['departments'] === []) {
            return true;
        }
        $mine = mb_strtolower(trim((string) $user->Department));
        return in_array($mine, array_map(fn ($d) => mb_strtolower(trim($d)), $s['departments']), true);
    }

    public static function closeOf(string $day, array $s): CarbonImmutable
    {
        return Days::fromKey($day)->setTime($s['closeHour'], 0);
    }

    /** Is the pool open for this day right now: after the booking deadline, before the closing hour. */
    public static function window(string $day, BookingRules $rules, CarbonImmutable $now, array $s): bool
    {
        if (!$s['on'] || $rules->dayStatus($day, $now) === 'past') {
            return false;
        }
        return $now >= $rules->deadlineOf(Days::fromKey($day)) && $now < self::closeOf($day, $s);
    }

    /** The one day whose pool is open right now (the earliest, if several overlap); null when none is. */
    public static function openDay(BookingRules $rules, CarbonImmutable $now, array $s): ?string
    {
        if (!$s['on']) {
            return null;
        }
        for ($i = 0; $i <= $rules->deadlineDaysBefore + 1; $i++) {
            $day = Days::add($now->format('Y-m-d'), $i);
            if (self::window($day, $rules, $now, $s)) {
                return $day;
            }
        }
        return null;
    }

    /** The next time a pool opens: the meal day, when it opens and when it closes. @return ?array{day: string, opens: CarbonImmutable, closes: CarbonImmutable} */
    public static function nextOpening(BookingRules $rules, CarbonImmutable $now, array $s): ?array
    {
        for ($i = 0; $i <= $rules->deadlineDaysBefore + 2; $i++) {
            $day = Days::add($now->format('Y-m-d'), $i);
            $opens = $rules->deadlineOf(Days::fromKey($day));
            $closes = self::closeOf($day, $s);
            if ($opens > $now && $opens < $closes) {
                return ['day' => $day, 'opens' => $opens, 'closes' => $closes];
            }
        }
        return null;
    }

    /**
     * Everything the Seats page shows for one person: the single open day and, per meal of their plan, what they can do.
     * state: offered | requested | booked (can open the seat) | ask (can ask for one) | none (see note).
     */
    public static function pageFor(User $user): array
    {
        $rules = BookingRules::current();
        $now = Days::now();
        $s = self::settings();
        $page = ['on' => $s['on'] && self::allowed($user, $s), 'day' => null, 'closes' => null, 'meals' => [], 'next' => null, 'rules' => $rules, 'closeHour' => $s['closeHour']];
        if (!$page['on']) {
            return $page;
        }
        $day = self::openDay($rules, $now, $s);
        if ($day === null) {
            $page['next'] = self::nextOpening($rules, $now, $s);
            return $page;
        }

        $plan = MealPlan::for($user, $rules);
        [$bookings] = Bookings::forUser($user->id, $day);
        $booked = $bookings[$day] ?? [];
        [$offered, $requested] = self::mine($user->id, $day, $day);
        $free = self::free($day, $day)[$day] ?? [];
        $menu = DB::table('meun')->where('day', '>=', "$day 00:00:00.000")->where('day', '<=', "$day 23:59:59.999")->get();

        foreach ($plan['meals'] as $meal) {
            $dish = trim((string) ($menu->first(fn ($r) => trim((string) $r->{self::DISH[$meal]}) !== '')?->{self::DISH[$meal]} ?? ''));
            $why = null;
            $state = match (true) {
                in_array($meal, $offered[$day] ?? [], true) => 'offered',
                in_array($meal, $requested[$day] ?? [], true) => 'requested',
                in_array($meal, $booked, true) => 'booked',
                $dish === '' => 'none',
                default => ($why = Bookings::whyCannotBook($user, $day, $meal)) === null ? 'ask' : 'none',
            };
            $page['meals'][] = [
                'meal' => $meal, 'label' => $rules->mealLabel($meal), 'dish' => $dish, 'state' => $state, 'free' => (int) ($free[$meal] ?? 0),
                'note' => $state === 'none' ? ($dish === '' ? t('{meal} is not served that day.', ['meal' => $rules->mealLabel($meal)]) : (string) $why) : '',
            ];
        }
        $page['day'] = $day;
        $page['closes'] = self::closeOf($day, $s);
        return $page;
    }

    /** @return array{0: array<string, string[]>, 1: array<string, string[]>} this person's waiting offers and requests: day => meals */
    public static function mine(string $userId, string $from, string $to): array
    {
        $offers = [];
        $requests = [];
        $rows = DB::table('seat_pool')->where('user', $userId)->where('status', 'waiting')->whereBetween('day', [$from, $to])->get();
        foreach ($rows as $row) {
            if ($row->kind === 'offer') {
                $offers[$row->day][] = $row->meal;
            } else {
                $requests[$row->day][] = $row->meal;
            }
        }
        return [$offers, $requests];
    }

    /** Seats still free per day and meal (open offers minus open requests). @return array<string, array<string, int>> */
    public static function free(string $from, string $to): array
    {
        $count = [];
        $rows = DB::table('seat_pool')->where('status', 'waiting')->whereBetween('day', [$from, $to])
            ->selectRaw("day, meal, SUM(kind = 'offer') AS offers, SUM(kind = 'request') AS requests")->groupBy('day', 'meal')->get();
        foreach ($rows as $row) {
            $left = (int) $row->offers - (int) $row->requests;
            if ($left > 0) {
                $count[$row->day][$row->meal] = $left;
            }
        }
        return $count;
    }

    /** "I can't come": puts the booked meal in the pool. Returns the reason it was refused, or null. */
    public static function offer(User $user, string $day, string $meal): ?string
    {
        if ($closed = self::closedReason($day, $meal, $user)) {
            return $closed;
        }
        return DB::transaction(function () use ($user, $day, $meal) {
            $order = DB::table('oder')->where('user', $user->id)->where('date', '>=', "$day 00:00:00.000")->where('date', '<=', "$day 23:59:59.999")->lockForUpdate()->first();
            $column = self::COLUMN[$meal];
            if (!$order || (int) $order->{$column} !== 1 || (int) $order->{"attended_$meal"} === 1 || (int) $order->{"no_show_$meal"} === 1) {
                return t('You have no booking for this meal.');
            }
            if (self::waiting($user->id, $day, $meal)) {
                return t('You already have an open seat or a request for this meal.');
            }
            self::insert('offer', $user->id, $day, $meal);
            return null;
        });
    }

    /** "I want a seat": joins the queue. Returns the reason it was refused, or null. */
    public static function request(User $user, string $day, string $meal): ?string
    {
        if ($closed = self::closedReason($day, $meal, $user)) {
            return $closed;
        }
        return DB::transaction(function () use ($user, $day, $meal) {
            if (self::waiting($user->id, $day, $meal)) {
                return t('You already have an open seat or a request for this meal.');
            }
            if ($why = Bookings::whyCannotBook($user, $day, $meal)) {
                return $why;
            }
            $dish = DB::table('meun')->where('day', '>=', "$day 00:00:00.000")->where('day', '<=', "$day 23:59:59.999")->where(self::DISH[$meal], '!=', '')->exists();
            if (!$dish) {
                return t('{meal} is not served that day.', ['meal' => BookingRules::current()->mealLabel($meal)]);
            }
            self::insert('request', $user->id, $day, $meal);
            return null;
        });
    }

    /** Takes an open seat or a request back (until the closing hour). */
    public static function withdraw(User $user, string $day, string $meal): ?string
    {
        if ($closed = self::closedReason($day, $meal, $user)) {
            return $closed;
        }
        $n = DB::table('seat_pool')->where('user', $user->id)->where('day', $day)->where('meal', $meal)->where('status', 'waiting')
            ->update(['status' => 'withdrawn', 'settled' => Ids::now()]);
        return $n > 0 ? null : t('Nothing to take back.');
    }

    /** Cron: gives the seats out once a day's closing hour has passed, then sends the corrected list. */
    public static function runCron(): array
    {
        $s = self::settings();
        if (!$s['on']) {
            return ['status' => 'off'];
        }
        $out = ['status' => 'ran', 'settled' => [], 'list' => ''];
        $out['settled'] = self::settle($s);
        $out['list'] = self::sendUpdatedList($s);
        return $out;
    }

    /** First seat opened -> first request made, for every day and meal whose pool has closed. */
    public static function settle(?array $s = null): array
    {
        $s ??= self::settings();
        $now = Days::now();
        $done = [];
        $groups = DB::table('seat_pool')->where('status', 'waiting')->where('day', '<=', Days::today())->select('day', 'meal')->distinct()->get();
        foreach ($groups as $g) {
            if ($now < self::closeOf($g->day, $s)) {
                continue;
            }
            $done[] = ['day' => $g->day, 'meal' => $g->meal] + self::settleOne($g->day, $g->meal);
        }
        return $done;
    }

    /** @return array{matched: int, unmatched: int} */
    private static function settleOne(string $day, string $meal): array
    {
        $notes = [];
        $matched = 0;
        $unmatched = 0;
        DB::transaction(function () use ($day, $meal, &$notes, &$matched, &$unmatched) {
            $rows = DB::table('seat_pool')->where('day', $day)->where('meal', $meal)->where('status', 'waiting')
                ->orderBy('created')->orderBy('id')->lockForUpdate()->get();
            $offers = $rows->where('kind', 'offer')->values()->all();
            $requests = $rows->where('kind', 'request')->values()->all();
            $stale = $day < Days::today(); // the cron was down: too late to move a meal that day, nothing changes
            $set = fn (string $id, array $data) => DB::table('seat_pool')->where('id', $id)->update($data + ['settled' => Ids::now()]);

            $next = 0;
            foreach ($requests as $request) {
                if ($stale || $next >= count($offers)) {
                    break;
                }
                $taker = User::find($request->user);
                if ($taker === null || Bookings::whyCannotBook($taker, $day, $meal) !== null) {
                    $set($request->id, ['status' => 'void']);
                    continue;
                }
                while ($next < count($offers)) {
                    $offer = $offers[$next++];
                    if (Bookings::transfer($offer->user, $request->user, $day, $meal)) {
                        $set($offer->id, ['status' => 'matched', 'partner' => $request->id]);
                        $set($request->id, ['status' => 'matched', 'partner' => $offer->id]);
                        $notes[] = [$offer->user, 'given'];
                        $notes[] = [$request->user, 'got'];
                        $matched++;
                        break;
                    }
                    $set($offer->id, ['status' => 'void']); // the booking is gone or already served
                }
            }

            foreach (DB::table('seat_pool')->where('day', $day)->where('meal', $meal)->where('status', 'waiting')->get() as $left) {
                $set($left->id, ['status' => 'unmatched']);
                $unmatched++;
                if ($left->kind === 'request') {
                    $notes[] = [$left->user, 'none'];
                }
            }
        });

        $rules = BookingRules::current();
        $vars = ['meal' => mb_strtolower($rules->mealLabel($meal)), 'date' => Days::format($day, true)];
        foreach ($notes as [$userId, $what]) {
            [$title, $text] = match ($what) {
                'got' => [t('You got a seat'), t('You have {meal} on {date}. Eat at your usual time.', $vars)],
                'given' => [t('Your seat was taken'), t('Someone took your {meal} on {date}. You do not need to come, and no strike is added.', $vars)],
                default => [t('No seat was free'), t('No seat was left for {meal} on {date}.', $vars)],
            };
            Notifier::send([$userId], $title, $text, 'Booking');
        }
        return ['matched' => $matched, 'unmatched' => $unmatched];
    }

    /** Once, at the hour the admin chose: the order list again, with the new names, when seats changed hands today. */
    public static function sendUpdatedList(array $s): string
    {
        $day = Days::today();
        if ((int) Days::now()->format('G') < max($s['listHour'], $s['closeHour'])) {
            return 'Not yet time.';
        }
        if (DB::table('seat_pool')->where('day', $day)->where('status', 'waiting')->exists()) {
            return 'Seats are not given out yet.';
        }
        $swaps = DB::table('seat_pool')->where('day', $day)->where('kind', 'request')->where('status', 'matched')->count();
        if ($swaps === 0) {
            return 'No seat changed hands.';
        }
        $recipients = (array) (Settings::get('daily_orders')['recipients'] ?? []);
        if ($recipients === [] || !Mailer::isOn()) {
            return 'No receivers, or e-mail is off.';
        }
        $log = Settings::get('seat_pool_sent');
        $nowMs = (int) round(microtime(true) * 1000);
        if (!empty($log[$day]['at'])) {
            return "Already sent for {$day}.";
        }
        if (isset($log[$day]['tried']) && $nowMs - (int) $log[$day]['tried'] < 600000) {
            return 'Failed a moment ago: waiting.';
        }
        $log[$day] = ['tried' => $nowMs, 'at' => null];
        Settings::put('seat_pool_sent', array_slice($log, -10, null, true));
        try {
            DayOrders::send($day, $recipients, $swaps);
            $log[$day]['at'] = $nowMs;
            Settings::put('seat_pool_sent', array_slice($log, -10, null, true));
            return "Sent the updated list for {$day}.";
        } catch (\Throwable $e) {
            return 'Failed: ' . $e->getMessage();
        }
    }

    private static function closedReason(string $day, string $meal, ?User $user = null): ?string
    {
        if ($user !== null && !self::allowed($user, self::settings())) {
            return t('The seat pool is not open for your department yet.');
        }
        if (!isset(self::COLUMN[$meal]) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            return t('Unknown meal.');
        }
        $s = self::settings();
        if (!self::window($day, BookingRules::current(), Days::now(), $s)) {
            return t('The seat pool is not open for this day.');
        }
        return null;
    }

    private static function waiting(string $userId, string $day, string $meal): bool
    {
        return DB::table('seat_pool')->where('user', $userId)->where('day', $day)->where('meal', $meal)->where('status', 'waiting')->exists();
    }

    private static function insert(string $kind, string $userId, string $day, string $meal): void
    {
        DB::table('seat_pool')->insert(['id' => Ids::new(), 'kind' => $kind, 'user' => $userId, 'day' => $day, 'meal' => $meal, 'status' => 'waiting', 'created' => Ids::now()]);
    }
}
