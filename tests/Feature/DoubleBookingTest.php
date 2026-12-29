<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Ids;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * "Confirm" sent twice at the same moment must give one booking. Two rows for one day meant one was served at the
 * door and the other marked missed, with a strike for somebody who came to eat.
 */
class DoubleBookingTest extends TestCase
{
    private const DAY = '2026-11-06';

    private ?User $person = null;

    /** Nothing is wrapped in a transaction here: the other process must see the rows. tearDown() removes them. */
    protected function connectionsToTransact(): array
    {
        return [];
    }

    /** Without the wrapping transaction the shared rules row must not be changed: the test database's own is used. */
    protected function rules(array $columns): void
    {
        $this->forgetRules();
    }

    protected function tearDown(): void
    {
        if ($this->person !== null) {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            DB::table('oder')->where('user', $this->person->id)->delete();
            DB::table('user')->where('id', $this->person->id)->delete();
        }
        parent::tearDown();
    }

    public static function ways(): array
    {
        return ['the person confirms' => ['apply'], 'an admin adds the meal' => ['admin']];
    }

    #[DataProvider('ways')]
    public function test_two_requests_at_the_same_moment_make_one_booking(string $how): void
    {
        $this->person = $this->person();
        $id = $this->person->id;

        // The first request: it holds the person's lock and has not saved its booking yet.
        DB::beginTransaction();
        DB::table('user')->where('id', $id)->lockForUpdate()->first();

        // The second request arrives meanwhile, on its own connection.
        $db = config('database.connections.mysql');
        $second = new Process([PHP_BINARY, base_path('tests/fixtures/book-once.php'), $how, $id, self::DAY], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_URL' => '', 'DB_HOST' => $db['host'], 'DB_PORT' => (string) $db['port'],
            'DB_DATABASE' => $db['database'], 'DB_USERNAME' => $db['username'], 'DB_PASSWORD' => (string) $db['password'],
        ], null, 30);
        $second->start();
        $second->waitUntil(fn ($type, $output) => str_contains($output, 'ready'));
        usleep(1_000_000); // ample time to book, if nothing makes it wait
        $waited = $second->isRunning();

        // The first request saves its booking and ends.
        $this->order($this->person, self::DAY, ['lunch']);
        DB::commit();
        $second->wait();

        $this->assertSame(0, $second->getExitCode(), $second->getOutput() . $second->getErrorOutput());
        $this->assertSame(1, DB::table('oder')->where('user', $id)->count(), 'one row per person per day');
        $this->assertSame(['lunch'], $this->meals($id, self::DAY));
        $this->assertTrue($waited, 'the second request waits for the first');
    }
}
