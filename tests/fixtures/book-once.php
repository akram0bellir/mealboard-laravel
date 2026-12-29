<?php

/**
 * One booking request in its own process, for DoubleBookingTest: a race needs two real database connections.
 * Arguments: apply|admin, user id, day. Prints "ready" just before it books and "done" after.
 */

use App\Models\User;
use App\Services\Bookings;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (DB::connection()->getDatabaseName() !== 'mealboard_test') {
    fwrite(STDERR, 'Refused: not on mealboard_test.');
    exit(1);
}

[, $how, $userId, $day] = $argv;
$now = CarbonImmutable::parse('2026-11-05 10:00', config('app.timezone'));
Carbon::setTestNow($now);
CarbonImmutable::setTestNow($now);
$user = User::findOrFail($userId);

echo "ready\n";
$how === 'admin' ? Bookings::adminAdd($userId, $day, ['lunch']) : Bookings::apply($user, [$day => ['book' => ['lunch']]]);
echo "done\n";
