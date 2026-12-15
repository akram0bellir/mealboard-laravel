<?php

namespace App\Services;

use App\Support\Ids;
use App\Support\Roles;
use Illuminate\Support\Facades\DB;

/**
 * Announcements from a super admin that every person must agree to before using the app.
 * Super admins (they write them), door accounts and the shared kitchen login are never asked.
 * A person is only asked about announcements sent after their account was created.
 * If the tables are not there yet (database/sql/2026-12-03-announcements.sql not run), nobody is asked.
 */
class Announcements
{
    /** @var array<string, array> per request, by user id */
    private static array $memo = [];

    public static function appliesTo(?object $user): bool
    {
        if ($user === null) {
            return false;
        }
        return !Roles::isSuper($user->User_Type) && !Roles::isDoor($user->User_Type) && !Roles::isKitchen($user->username ?? null);
    }

    /** What this person still has to agree to, oldest first. @return list<array{id: string, title: string, message: string}> */
    public static function pendingFor(?object $user): array
    {
        if (!self::appliesTo($user)) {
            return [];
        }
        $key = (string) $user->id;
        if (isset(self::$memo[$key])) {
            return self::$memo[$key];
        }
        try {
            $query = DB::table('announcements')->where('active', 1)
                ->whereNotIn('id', DB::table('announcement_acks')->where('user_id', $user->id)->select('announcement_id'))
                ->orderBy('created');
            if (!empty($user->created)) {
                $query->where('created', '>=', (string) $user->created);
            }
            $rows = $query->get(['id', 'title', 'message'])->map(fn ($r) => ['id' => $r->id, 'title' => $r->title, 'message' => $r->message])->all();
        } catch (\Illuminate\Database\QueryException) {
            $rows = [];
        }
        return self::$memo[$key] = $rows;
    }

    /** "I agree": records it for everything the person was shown. */
    public static function agree(object $user): int
    {
        $pending = self::pendingFor($user);
        $now = Ids::now();
        foreach ($pending as $a) {
            DB::table('announcement_acks')->insertOrIgnore(['announcement_id' => $a['id'], 'user_id' => $user->id, 'agreed_at' => $now]);
        }
        unset(self::$memo[(string) $user->id]);
        return count($pending);
    }

    /** People who have to agree to this announcement (active, subject to the rules above). */
    public static function audience(object $announcement)
    {
        return DB::table('user')->where('Status', 1)->where('created', '<=', $announcement->created)->get(['id', 'firstname', 'lastname', 'username', 'Department', 'User_Type'])
            ->filter(fn ($u) => self::appliesTo($u))->values();
    }
}
