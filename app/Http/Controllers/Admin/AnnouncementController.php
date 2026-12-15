<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Announcements;
use App\Support\Ids;
use App\Support\Roles;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** Super admin: write announcements everyone has to agree to, and see who still has not. */
class AnnouncementController extends Controller
{
    public function index(Request $request): View
    {
        $this->onlySuper($request);

        $rows = DB::table('announcements')->orderByDesc('created')->limit(50)->get();
        $acks = DB::table('announcement_acks')->whereIn('announcement_id', $rows->pluck('id'))->get()->groupBy('announcement_id');

        $items = $rows->map(function ($a) use ($acks) {
            $agreed = $acks->get($a->id, collect())->pluck('user_id')->flip();
            $audience = Announcements::audience($a);
            $waiting = $audience->reject(fn ($u) => $agreed->has($u->id))->values();
            return [
                'id' => $a->id,
                'title' => $a->title,
                'message' => $a->message,
                'active' => (int) $a->active === 1,
                'sentAt' => CarbonImmutable::parse($a->created . ' UTC')->setTimezone(config('app.timezone')),
                'total' => $audience->count(),
                'agreed' => $audience->count() - $waiting->count(),
                'waiting' => $waiting->map(fn ($u) => trim($u->firstname . ' ' . $u->lastname) . ($u->Department ? ' · ' . $u->Department : ''))->sort()->values()->all(),
            ];
        })->all();

        return view('admin.announcements', ['items' => $items, 'status' => session('announcement_status')]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->onlySuper($request);
        $title = trim((string) $request->input('title'));
        $message = trim((string) $request->input('message'));
        if ($title === '' || $message === '') {
            return redirect('/announcements')->withInput()->with('announcement_status', 'Write a title and a message first.');
        }
        $now = Ids::now();
        DB::table('announcements')->insert([
            'id' => Ids::new(),
            'title' => mb_substr($title, 0, 120),
            'message' => mb_substr($message, 0, 2000),
            'active' => 1,
            'sent_by' => $request->user()->id,
            'created' => $now,
            'updated' => $now,
        ]);
        return redirect('/announcements')->with('announcement_status', 'Sent. Everyone will see it, and has to agree, the next time a page opens.');
    }

    /** Withdraws an announcement: people who haven't agreed yet are no longer asked. */
    public function stop(Request $request, string $id): RedirectResponse
    {
        $this->onlySuper($request);
        DB::table('announcements')->where('id', $id)->update(['active' => 0, 'updated' => Ids::now()]);
        return redirect('/announcements')->with('announcement_status', 'Withdrawn. Nobody is asked about it any more.');
    }

    /** "I agree", from the popup. */
    public function agree(Request $request): RedirectResponse
    {
        Announcements::agree($request->user());
        return redirect()->back();
    }

    private function onlySuper(Request $request): void
    {
        abort_unless(Roles::isSuper($request->user()->User_Type), 403);
    }
}
