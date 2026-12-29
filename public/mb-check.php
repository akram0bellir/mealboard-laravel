<?php
/**
 * One-time server check for MealBoard. Upload to public/, open  /mb-check.php?key=MB-7f3a91c2e4d8  once,
 * send the text it prints, then open  /mb-check.php?key=MB-7f3a91c2e4d8&delete=1  (or delete the file).
 * It prints no passwords and changes nothing (the one write test is rolled back).
 */
const KEY = 'MB-7f3a91c2e4d8';
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

if (!hash_equals(KEY, (string) ($_GET['key'] ?? ''))) {
    http_response_code(404);
    exit("Not found.\n");
}
if (($_GET['delete'] ?? '') === '1') {
    echo @unlink(__FILE__) ? "This check file has been deleted. Done.\n" : "Could not delete it: please delete public/mb-check.php by hand.\n";
    exit;
}

$root = dirname(__DIR__);
$line = fn (string $label, string $value) => print(str_pad($label, 46) . $value . "\n");
$mask = fn (string $s) => preg_replace(['/[A-Za-z0-9+\/=_-]{40,}/', '/password[^\s,;]*/i'], ['[long-value-hidden]', 'password=[hidden]'], $s);

echo "MealBoard server check  " . date('Y-m-d H:i:s T') . "\n" . str_repeat('=', 60) . "\n";

echo "\n[1] PHP\n";
$line('php version', PHP_VERSION);
foreach (['pdo_mysql', 'mbstring', 'openssl', 'fileinfo', 'ctype', 'json', 'tokenizer', 'xml', 'zip', 'gd'] as $ext) {
    $line("extension $ext", extension_loaded($ext) ? 'yes' : 'MISSING');
}
$line('memory_limit / max_exec', ini_get('memory_limit') . ' / ' . ini_get('max_execution_time') . 's');

echo "\n[2] Files on the server\n";
foreach (['vendor/autoload.php', 'bootstrap/app.php', '.env', 'public/build/manifest.json', 'database/sql/2026-12-03-announcements.sql', 'database/sql/2026-12-10-seat-pool.sql', 'app/Support/SchemaUpgrade.php', 'app/Http/Middleware/EnsureSchema.php', 'app/Services/SeatPool.php', 'app/Services/Announcements.php'] as $f) {
    $line($f, is_file("$root/$f") ? 'present' : 'MISSING');
}
$line('bootstrap/cache/config.php', is_file("$root/bootstrap/cache/config.php") ? 'PRESENT (old settings may be cached: delete it)' : 'absent (good)');
$line('bootstrap/cache/routes-v7.php', is_file("$root/bootstrap/cache/routes-v7.php") ? 'present (routes are cached)' : 'absent');

echo "\n[3] Folders the site must write to\n";
foreach (['storage', 'storage/logs', 'storage/framework', 'storage/framework/sessions', 'storage/framework/views', 'storage/framework/cache', 'storage/app', 'bootstrap/cache'] as $d) {
    $p = "$root/$d";
    if (!is_dir($p)) { $line($d, 'MISSING FOLDER'); continue; }
    $t = $p . '/.mb-write-test';
    $ok = @file_put_contents($t, 'x') !== false;
    if ($ok) { @unlink($t); }
    $line($d, ($ok ? 'writable' : 'NOT WRITABLE') . '  (perm ' . substr(sprintf('%o', fileperms($p)), -4) . ')');
}

echo "\n[4] Settings the site really uses\n";
try {
    require $root . '/vendor/autoload.php';
    $app = require $root . '/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $c = config('database.connections.mysql');
    $line('APP_ENV / APP_DEBUG', config('app.env') . ' / ' . (config('app.debug') ? 'true' : 'false'));
    $line('APP_URL', (string) config('app.url'));
    $line('session / cache driver', config('session.driver') . ' / ' . config('cache.default'));
    $line('session secure cookie', var_export(config('session.secure'), true));
    $line('DB host:port', $c['host'] . ':' . $c['port']);
    $line('DB name', (string) $c['database']);
    $line('DB user', (string) $c['username']);
    $pw = (string) $c['password'];
    $line('DB password', $pw === '' ? 'EMPTY' : (str_contains($pw, 'PUT_THE') ? 'STILL THE PLACEHOLDER TEXT  <-- replace it with the real password' : 'set (' . strlen($pw) . ' characters)'));
    $line('mail sending / timezone', var_export(config('mealboard.send_mail'), true) . ' / ' . config('app.timezone'));
} catch (Throwable $e) {
    echo "The site could not even start: " . $mask(get_class($e) . ': ' . $e->getMessage()) . "\n  at " . str_replace($root, '', $e->getFile()) . ':' . $e->getLine() . "\n";
    exit;
}

echo "\n[5] Database\n";
try {
    $pdo = Illuminate\Support\Facades\DB::connection()->getPdo();
    $line('connection', 'OK  (server ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . ')');
} catch (Throwable $e) {
    $line('connection', 'FAILED');
    echo '  ' . $mask($e->getMessage()) . "\n";
    echo "\nRESULT: the site cannot log in to the database. Fix DB_HOST / DB_PORT / DB_DATABASE / DB_USERNAME / DB_PASSWORD in the server .env.\n";
    exit;
}
$DB = Illuminate\Support\Facades\DB::class;
$schema = Illuminate\Support\Facades\Schema::class;
foreach (['user', 'login_attempts', 'oder', 'auth_tokens', 'notifications', '_mealboard_settings', 'announcements', 'announcement_acks', 'seat_pool'] as $t) {
    try {
        $n = $schema::hasTable($t) ? number_format($DB::table($t)->count()) . ' rows' : 'MISSING TABLE';
    } catch (Throwable $e) { $n = 'ERROR: ' . $mask(substr($e->getMessage(), 0, 120)); }
    $line("table $t", $n);
}
// a write test that is always rolled back
try {
    $DB::beginTransaction();
    $DB::table('login_attempts')->insert(['attempt_key' => 'mb-check-' . bin2hex(random_bytes(4)), 'fails' => 1, 'first_at' => gmdate('Y-m-d H:i:s') . '.000', 'blocked_until' => null]);
    $DB::rollBack();
    $line('write permission (rolled back)', 'OK');
} catch (Throwable $e) {
    try { $DB::rollBack(); } catch (Throwable $x) {}
    $line('write permission', 'FAILED');
    echo '  ' . $mask(substr($e->getMessage(), 0, 300)) . "\n";
}
try {
    $line('may create tables', 'testing...');
    $DB::unprepared('CREATE TABLE IF NOT EXISTS `mb_check_tmp` (`a` int)');
    $DB::unprepared('DROP TABLE `mb_check_tmp`');
    echo "\r" . str_pad('may create tables', 46) . "yes (test table created and removed)                \n";
} catch (Throwable $e) {
    echo "\r" . str_pad('may create tables', 46) . "NO: " . $mask(substr($e->getMessage(), 0, 160)) . "\n";
}

echo "\n[6] Automatic table creation (SchemaUpgrade)\n";
foreach (['schema-upgrade.done', 'schema-upgrade.failed'] as $m) {
    $p = "$root/storage/framework/$m";
    $line($m, is_file($p) ? 'present: ' . $mask(trim((string) file_get_contents($p))) : 'not there');
}

echo "\n[7] Last errors in storage/logs/laravel.log\n";
$log = "$root/storage/logs/laravel.log";
if (!is_file($log)) {
    echo "  no log file yet\n";
} else {
    $size = filesize($log);
    $tail = (string) file_get_contents($log, false, null, max(0, $size - 120000));
    preg_match_all('/^\[(\d{4}-\d\d-\d\d[^\]]*)\] (\w+)\.ERROR: (.{0,420})/m', $tail, $m, PREG_SET_ORDER);
    $line('log size', number_format($size / 1024) . ' KB');
    foreach (array_slice($m, -4) as $e) {
        echo "  [{$e[1]}] " . $mask(preg_replace('/\s+/', ' ', $e[3])) . "\n";
    }
    if (!$m) { echo "  no ERROR lines in the last part of the log\n"; }
}
echo "\nDone. Now open  /mb-check.php?key=" . KEY . "&delete=1  to remove this file.\n";
