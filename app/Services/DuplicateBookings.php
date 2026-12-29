<?php

namespace App\Services;

use App\Support\Ids;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Finds and cleans days a person was booked twice (two `oder` rows for one day, left by a "Confirm" sent twice
 * before Bookings handled one request at a time).
 *
 * The rows become one that keeps every booked meal. A meal served on either row is served: the "missed" mark of the
 * other row was wrong. Each "missed" mark that disappears gives its strike back, when it counted in the person's
 * current no-show period.
 */
class DuplicateBookings
{
    private const COLUMN = ['breakfast' => 'bool', 'lunch' => 'bool2', 'dinner' => 'bool3'];

    /**
     * What cleaning would do. Nothing is written.
     *
     * @return array<int, array{user: string, name: string, day: string, rows: int, meals: array<string, string>, wrongMissed: int, strikes: int}>
     */
    public static function find(): array
    {
        $groups = DB::table('oder')->whereNotNull('date')->where('user', '!=', '')
            ->selectRaw('`user`, LEFT(`date`, 10) AS d')->groupBy('user', 'd')->havingRaw('COUNT(*) > 1')
            ->orderByDesc('d')->orderBy('user')->get();
        $users = DB::table('user')->whereIn('id', $groups->pluck('user')->unique()->all())->get()->keyBy('id');

        $out = [];
        foreach ($groups as $g) {
            $rows = self::rows((string) $g->user, $g->d)->get();
            $merged = self::merge($rows);
            $u = $users->get($g->user);
            $meals = [];
            foreach (self::COLUMN as $meal => $column) {
                if ($merged['data'][$column] === 1) {
                    $meals[$meal] = $merged['data']["attended_$meal"] ? 'served' : ($merged['data']["no_show_$meal"] ? 'missed' : 'booked');
                }
            }
            $out[] = [
                'user' => (string) $g->user,
                'name' => $u ? (trim($u->firstname . ' ' . $u->lastname) ?: (string) $u->email) : t('Unknown user'),
                'day' => $g->d,
                'rows' => $rows->count(),
                'meals' => $meals,
                'wrongMissed' => $merged['wrongMissed'],
                'strikes' => $u ? Standing::read($u, false)['strikes'] : 0,
            ];
        }
        return $out;
    }

    /**
     * Cleans everything find() lists. The rows removed are written to the log.
     *
     * @return array{days: int, removed: int, strikes: int}
     */
    public static function clean(): array
    {
        $done = ['days' => 0, 'removed' => 0, 'strikes' => 0];
        foreach (self::find() as $g) {
            $r = Bookings::oneAtATime($g['user'], fn () => self::cleanDay($g['user'], $g['day']));
            if ($r['removed'] > 0) {
                $done['days']++;
                $done['removed'] += $r['removed'];
                $done['strikes'] += $r['strikes'];
            }
        }
        return $done;
    }

    /** @return array{removed: int, strikes: int} */
    private static function cleanDay(string $userId, string $day): array
    {
        $rows = self::rows($userId, $day)->lockForUpdate()->get(); // read again: a door may have marked one meanwhile
        if ($rows->count() < 2) {
            return ['removed' => 0, 'strikes' => 0];
        }
        $merged = self::merge($rows);
        $extra = $rows->filter(fn ($r) => (string) $r->id !== $merged['keep'])->values();
        DB::table('oder')->where('id', $merged['keep'])->update($merged['data'] + ['updated' => Ids::now()]);
        DB::table('oder')->whereIn('id', $extra->pluck('id')->all())->delete();

        $strikes = 0;
        for ($i = 0; $i < $merged['wrongMissed']; $i++) {
            $user = DB::table('user')->where('id', $userId)->first();
            $standing = $user ? Standing::read($user, false) : null;
            // Strikes of a period that is over are gone already: the ones there now are for other days.
            if ($standing === null || $standing['strikes'] <= 0 || $standing['period_start'] === '' || $day < $standing['period_start']) {
                break;
            }
            Standing::takeBackStrike($userId);
            $strikes++;
        }
        Log::info('Duplicate booking cleaned', ['before' => $rows->all(), 'kept' => $merged['keep'], 'strikes_given_back' => $strikes]);
        return ['removed' => $extra->count(), 'strikes' => $strikes];
    }

    private static function rows(string $userId, string $day): \Illuminate\Database\Query\Builder
    {
        return DB::table('oder')->where('user', $userId)->where('date', '>=', "$day 00:00:00.000")->where('date', '<=', "$day 23:59:59.999")->orderBy('created')->orderBy('id');
    }

    /** @return array{keep: string, data: array<string, mixed>, wrongMissed: int} */
    private static function merge(Collection $rows): array
    {
        // Keep the row the door knows as served, else the oldest one with a meal.
        $served = fn ($r) => (int) $r->attended_breakfast + (int) $r->attended_lunch + (int) $r->attended_dinner > 0;
        $booked = fn ($r) => (int) $r->bool + (int) $r->bool2 + (int) $r->bool3 > 0;
        $keep = $rows->first($served) ?? $rows->first($booked) ?? $rows->first();

        $data = [];
        $wrong = 0;
        foreach (self::COLUMN as $meal => $column) {
            $with = $rows->filter(fn ($r) => (int) $r->{$column} === 1);
            $missed = $with->filter(fn ($r) => (int) $r->{"no_show_$meal"} === 1)->count();
            $wasServed = $with->contains(fn ($r) => (int) $r->{"attended_$meal"} === 1);
            $data[$column] = $with->isEmpty() ? 0 : 1;
            $data["attended_$meal"] = $wasServed ? 1 : 0;
            $data["no_show_$meal"] = !$wasServed && $missed > 0 ? 1 : 0;
            $wrong += $missed - $data["no_show_$meal"];
        }
        foreach (['food', 'day_group', 'switched_by'] as $column) {
            $data[$column] = $keep->{$column} ?? $rows->pluck($column)->first(fn ($v) => $v !== null && $v !== '');
        }
        return ['keep' => (string) $keep->id, 'data' => $data, 'wrongMissed' => $wrong];
    }
}
