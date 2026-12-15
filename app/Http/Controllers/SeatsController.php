<?php

namespace App\Http\Controllers;

use App\Services\BookingRules;
use App\Services\SeatPool;
use App\Support\Days;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The seat pool page. It has its own page, apart from the week, and works on one day only: the meal day whose pool is
 * open right now (from the booking deadline until the closing hour). The day is never taken from the request, so
 * nobody can mix two days up.
 */
class SeatsController extends Controller
{
    public function show(Request $request): View
    {
        return view('pages.seats', SeatPool::pageFor($request->user()) + ['dialog' => session('outcome')]);
    }

    /** "Open seat" / "Book from pool" / "Take it back": asks first. */
    public function dialog(Request $request, string $act): View|RedirectResponse
    {
        $page = SeatPool::pageFor($request->user());
        $meal = (string) $request->input('meal');
        if ($page['day'] === null || !in_array($meal, BookingRules::MEALS, true)) {
            return redirect('/seats');
        }
        $vars = [
            'meal' => mb_strtolower($page['rules']->mealLabel($meal)),
            'date' => Days::format($page['day'], true),
            'hour' => $page['closes']->format('H:i'),
        ];
        $text = match ($act) {
            'offer' => [
                'title' => t('Give up your meal?'),
                'body' => t('Your {meal} on {date} goes to the seat pool. If someone takes it you are free and get no strike. If nobody takes it by {hour}, the booking stays yours.', $vars),
                'confirm' => t('Give up my meal'),
            ],
            'request' => [
                'title' => t('Book from the pool?'),
                'body' => t('You join the queue for {meal} on {date}. At {hour} the first seat opened goes to the first person who asked. You will be told if you got one.', $vars),
                'confirm' => t('Book from pool'),
            ],
            default => [
                'title' => t('Take it back?'),
                'body' => t('Your open seat or request for {meal} on {date} is removed from the pool.', $vars),
                'confirm' => t('Take back'),
            ],
        };

        return view('pages.seats', $page + ['dialog' => $text + [
            'kind' => 'confirm', 'danger' => false, 'back' => '/seats',
            'action' => "/seats/{$act}", 'fields' => ['meal' => $meal],
        ]]);
    }

    public function act(Request $request, string $act): RedirectResponse
    {
        $user = $request->user();
        $meal = (string) $request->input('meal');
        $s = SeatPool::settings();
        $day = SeatPool::allowed($user, $s) ? SeatPool::openDay(BookingRules::current(), Days::now(), $s) : null;

        $error = $day === null
            ? t('The seat pool is not open right now.')
            : match ($act) {
                'offer' => SeatPool::offer($user, $day, $meal),
                'request' => SeatPool::request($user, $day, $meal),
                default => SeatPool::withdraw($user, $day, $meal),
            };
        $title = match ($act) {
            'offer' => t('Your meal is given up'),
            'request' => t('You are in the queue'),
            default => t('Taken back'),
        };

        return redirect('/seats')->with('outcome', $error === null
            ? ['kind' => 'outcome', 'tone' => 'success', 'back' => '/seats', 'title' => $title,
               'message' => $act === 'withdraw' ? null : t('The seats are given out at {hour}. You will get a notification.', ['hour' => sprintf('%02d:00', $s['closeHour'])])]
            : ['kind' => 'outcome', 'tone' => 'error', 'back' => '/seats', 'title' => t('Nothing changed'), 'message' => $error]);
    }
}
