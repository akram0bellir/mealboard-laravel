<?php

namespace App\Http\Controllers\Control;

use App\Services\Backup;
use App\Services\Cron;
use App\Services\Settings;
use Illuminate\Support\Facades\DB;

/**
 * Read-only logs and history for the control panel's "Logs" tab. Every source returns plain rows
 * (newest first), so the page can show them all with the same table.
 */
class ControlLogs
{
    public const SOURCES = [
        'app' => 'Application errors (laravel.log)',
        'control' => 'Control panel actions',
        'cron' => 'Cron runs',
        'backup' => 'Backups',
        'emails' => 'E-mails sent / failed',
        'signins' => 'Sign-ins and sessions',
        'bookings' => 'Booking history',
        'people' => 'People changes',
        'reports' => 'Reports and replies',
        'notifications' => 'Notifications sent',
    ];

    /** The log file is read from its end only: it can grow to hundreds of megabytes. */
    private const TAIL_BYTES = 2_000_000;

    /** An export reads further back and keeps long messages whole. */
    private bool $export = false;

    public function rows(string $source, string $q, string $level, int $limit, bool $export = false): array
    {
        $this->export = $export;
        $limit = max(10, min($export ? 50000 : 1000, $limit));
        $rows = match ($source) {
            'app' => $this->app($level, $limit * 2),
            'control' => array_map(fn ($e) => ['when' => ControlActions::msText((int) $e['at']), 'who' => (string) ($e['by'] ?? ''), 'action' => $e['action'], 'result' => $e['ok'] ? 'ok' : 'FAILED', 'details' => $e['summary']], Settings::get('control_log')),
            'cron' => array_map(fn ($e) => ['when' => ControlActions::msText((int) ($e['at'] ?? 0))] + array_map(fn ($v) => is_scalar($v) || $v === null ? $v : json_encode($v, JSON_UNESCAPED_UNICODE), array_diff_key($e, ['at' => 1])), Cron::log()),
            'backup' => array_map(fn ($l) => ['line' => $l], array_reverse(Backup::logTail(300))),
            'emails' => $this->emails($limit),
            'signins' => $this->signins($limit),
            'bookings' => $this->bookings($limit),
            'people' => $this->people($limit),
            'reports' => $this->reports($limit),
            'notifications' => $this->notifications($limit),
            default => throw new ControlError(422, 'Unknown log.'),
        };

        $needle = mb_strtolower(trim($q));
        if ($needle !== '') {
            $rows = array_values(array_filter($rows, fn ($r) => str_contains(mb_strtolower(implode(' ', array_map(fn ($v) => (string) $v, $r))), $needle)));
        }
        return array_slice($rows, 0, $limit);
    }

    /** Entries of storage/logs/laravel.log (daily files too), newest first. */
    private function app(string $level, int $limit): array
    {
        $files = array_merge(glob(storage_path('logs/laravel*.log')) ?: []);
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        $out = [];
        foreach (array_slice($files, 0, 3) as $file) {
            $size = (int) filesize($file);
            $fh = @fopen($file, 'rb');
            if (!$fh) {
                continue;
            }
            fseek($fh, max(0, $size - ($this->export ? self::TAIL_BYTES * 10 : self::TAIL_BYTES)));
            $text = (string) stream_get_contents($fh);
            fclose($fh);
            // Cut at the first complete entry when we started in the middle of one.
            $parts = preg_split('/^(?=\[\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2})/m', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach (array_reverse($parts) as $entry) {
                if (!preg_match('/^\[(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2})[^\]]*\]\s+(\w+)\.(\w+):\s*(.*)$/s', $entry, $m)) {
                    continue;
                }
                $lvl = strtoupper($m[3]);
                if ($level !== '' && $lvl !== strtoupper($level)) {
                    continue;
                }
                $lines = explode("\n", rtrim($m[4]));
                $out[] = [
                    'when' => str_replace('T', ' ', $m[1]),
                    'level' => $lvl,
                    'message' => mb_substr(trim((string) preg_replace('/\s*\{"exception".*$/s', '', $lines[0])), 0, $this->export ? 5000 : 400),
                    'where' => $this->firstFrame($lines),
                ];
                if (count($out) >= $limit) {
                    break 2;
                }
            }
        }
        return $out;
    }

    private function firstFrame(array $lines): string
    {
        foreach ($lines as $line) {
            if (preg_match('/^#\d+\s+(.*?[\\\\\/](?:app|routes)[\\\\\/].*)$/', trim($line), $m)) {
                return mb_substr(str_replace(base_path() . DIRECTORY_SEPARATOR, '', $m[1]), 0, 200);
            }
        }
        return '';
    }

    private function emails(int $limit): array
    {
        return DB::table('pending_emails')->select('created', 'to_address', 'subject', 'attempts', 'sent_at', 'error')
            ->orderByDesc('created')->limit($limit)->get()
            ->map(fn ($r) => ['when' => (string) $r->created, 'to' => $r->to_address, 'subject' => $r->subject, 'status' => $r->sent_at ? 'sent ' . $r->sent_at : ($r->error ? 'FAILED' : 'waiting'), 'tries' => (int) $r->attempts, 'error' => (string) $r->error])->all();
    }

    private function signins(int $limit): array
    {
        $rows = [];
        foreach (DB::table('login_attempts')->orderByDesc('first_at')->limit($limit)->get() as $r) {
            $rows[] = ['when' => (string) $r->first_at, 'kind' => 'wrong password tries', 'who' => (string) $r->attempt_key, 'details' => $r->fails . ' fails' . ($r->blocked_until ? ', blocked until ' . $r->blocked_until : '')];
        }
        $names = $this->names();
        foreach (DB::table('auth_tokens')->orderByDesc('created')->limit($limit)->get() as $r) {
            $rows[] = ['when' => (string) $r->created, 'kind' => 'app session', 'who' => $names[$r->user_id] ?? (string) $r->user_id, 'details' => trim((string) $r->device) . ' · expires ' . $r->expires];
        }
        usort($rows, fn ($a, $b) => strcmp($b['when'], $a['when']));
        return $rows;
    }

    /** Who booked what and when: the newest changes to bookings first. */
    private function bookings(int $limit): array
    {
        $names = $this->names();
        return DB::table('oder')->orderByDesc('updated')->limit($limit)->get()->map(function ($r) use ($names) {
            $meals = array_filter(['breakfast' => $r->bool, 'lunch' => $r->bool2, 'dinner' => $r->bool3]);
            $served = array_filter(['breakfast' => $r->attended_breakfast, 'lunch' => $r->attended_lunch, 'dinner' => $r->attended_dinner]);
            $miss = array_filter(['breakfast' => $r->no_show_breakfast, 'lunch' => $r->no_show_lunch, 'dinner' => $r->no_show_dinner]);
            return [
                'changed' => (string) $r->updated,
                'person' => $names[$r->user] ?? (string) $r->user,
                'meal day' => substr((string) $r->date, 0, 10),
                'booked' => implode(', ', array_keys($meals)),
                'served' => implode(', ', array_keys($served)),
                'no-show' => implode(', ', array_keys($miss)),
                'by' => $r->switched_by ? ($names[$r->switched_by] ?? (string) $r->switched_by) : '',
                'created' => (string) $r->created,
            ];
        })->all();
    }

    private function people(int $limit): array
    {
        return DB::table('user')->orderByDesc('updated')->limit($limit)->get()->map(fn ($u) => [
            'changed' => (string) $u->updated,
            'person' => trim($u->firstname . ' ' . $u->lastname) ?: (string) $u->email,
            'role' => (string) $u->User_Type,
            'department' => (string) $u->Department,
            'active' => (int) $u->Status === 1 ? 'yes' : 'NO',
            'meals' => implode('/', array_filter([$u->Breakfast ? 'B' : '', $u->Lunch ? 'L' : '', $u->Dinner ? 'D' : '', $u->multiple_meals ? 'multi' : ''])),
            'created' => (string) $u->created,
        ])->all();
    }

    private function reports(int $limit): array
    {
        $names = $this->names();
        return DB::table('reports')->orderByDesc('created')->limit($limit)->get()->map(fn ($r) => [
            'when' => (string) $r->created,
            'from' => $names[$r->user] ?? (string) $r->user,
            'about' => substr((string) $r->meal_date, 0, 10) . ' ' . $r->meal,
            'title' => mb_substr((string) $r->title, 0, 120),
            'read' => $r->read ? 'yes' : 'no',
            'reply' => mb_substr((string) $r->reply, 0, 160),
        ])->all();
    }

    private function notifications(int $limit): array
    {
        $names = $this->names();
        return DB::table('notifications')->orderByDesc('created')->limit($limit)->get()->map(fn ($n) => [
            'when' => (string) $n->created,
            'by' => $names[$n->sent_by] ?? (string) $n->sent_by,
            'to' => (string) $n->audience,
            'title' => mb_substr((string) $n->title, 0, 120),
            'read by' => count((array) json_decode((string) $n->read_by, true)),
        ])->all();
    }

    private function names(): array
    {
        static $cache = null;
        return $cache ??= DB::table('user')->select('id', 'firstname', 'lastname', 'email')->get()
            ->mapWithKeys(fn ($u) => [$u->id => trim($u->firstname . ' ' . $u->lastname) ?: (string) $u->email])->all();
    }
}
