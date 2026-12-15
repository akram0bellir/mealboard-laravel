<?php

namespace App\View\Components;

use App\Services\Announcements;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\Component;
use Illuminate\View\View;

/** A popup with no close button: the person reads the announcements and clicks "I agree" to carry on. */
class AnnouncementPopup extends Component
{
    public array $items = [];

    public function __construct()
    {
        $this->items = Announcements::pendingFor(Auth::user());
    }

    public function shouldRender(): bool
    {
        return $this->items !== [];
    }

    public function render(): View
    {
        return view('components.announcement-popup');
    }
}
