<?php

namespace App\View\Components;

use App\Services\SeatPool;
use App\Services\Standing;
use App\Support\Roles;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\Component;
use Illuminate\View\View;

/** The employee top bar: menu, language, no-show counter, notification badge. */
class TopBar extends Component
{
    public array $nav;

    public int $strikes = 0;

    public int $unread = 0;

    public function __construct()
    {
        $user = Auth::user();
        $pool = SeatPool::settings();
        $this->nav = Roles::isKitchen($user?->username) && !Roles::opensAdminSide($user?->User_Type) ? [
            ['href' => '/kitchen', 'label' => 'Kitchen counts'],
            ['href' => '/profile', 'label' => 'Profile'],
        ] : [
            ['href' => '/week', 'label' => 'Week'],
            ...($user !== null && $pool['on'] && SeatPool::allowed($user, $pool) ? [['href' => '/seats', 'label' => 'Seats']] : []),
            ...(Roles::opensAdminSide($user?->User_Type) ? [['href' => '/admin', 'label' => 'Admin']] : []),
            ...($user?->role() === 'responsible' ? [['href' => '/team', 'label' => 'My team']] : []),
            ['href' => '/notifications', 'label' => 'Notifications'],
            ['href' => '/report', 'label' => 'Report'],
            ['href' => '/profile', 'label' => 'Profile'],
        ];

        if ($user !== null) {
            $this->strikes = Standing::strikes($user);
            $this->unread = (int) DB::table('notifications')
                ->whereRaw('? MEMBER OF (recipients)', [$user->id]) // uses ix_notifications_recipients
                ->whereRaw('NOT (? MEMBER OF (read_by))', [$user->id])
                ->count();
        }
    }

    public function render(): View
    {
        return view('components.top-bar');
    }
}
