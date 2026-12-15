<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\BookingRules;
use App\Services\Departments;
use App\Services\Files;
use App\Services\MealTimes;
use App\Services\Standing;
use App\Services\UserImport;
use App\Support\TableReader;
use App\Support\Days;
use App\Support\Ids;
use App\Support\Roles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

/**
 * Admin: every account. Create and edit, which meals each person may book, strikes and pauses, active
 * switch, delete, import. Same rules as the PHP API (users.php) and the React Users page.
 */
class UserController extends Controller
{
    private const MEALS = ['breakfast' => 'Breakfast', 'lunch' => 'Lunch', 'dinner' => 'Dinner'];

    /** The people the search box and column filters (query string) currently match, before sorting and paging. */
    private function matching(Request $request): array
    {
        $rules = BookingRules::current();
        $me = $request->user();
        $q = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', 'all');

        $all = DB::table('user')->orderBy('firstname')->orderBy('lastname')->get();

        // Cheap fields for everyone (needed to filter and sort); the lunch slot is worked out below, for the shown page only.
        $rows = $all->map(fn ($u) => [
            'u' => $u,
            'name' => trim($u->firstname . ' ' . $u->lastname) ?: (string) $u->email,
            'role' => Roles::normalize($u->User_Type),
            'protected' => Roles::isProtected($u->User_Type),
            'locked' => !Roles::canManage($me->User_Type, $u->User_Type),
            'standing' => Standing::read($u, false, $rules),
        ]);

        $words = array_filter(preg_split('/\s+/', mb_strtolower($q)));
        $visible = $rows->filter(function ($r) use ($status, $words) {
            $active = (int) $r['u']->Status === 1;
            if (($status === 'active' && !$active) || ($status === 'inactive' && $active)) {
                return false;
            }
            if (!$words) {
                return true;
            }
            $haystack = mb_strtolower(implode(' ', [$r['name'], $r['u']->email, $r['u']->username, $r['u']->Department, $r['u']->Position]));
            return collect($words)->every(fn ($w) => str_contains($haystack, $w));
        })->values();

        // Column filters, Excel style: each column header edits some of these query parameters, so a filtered
        // list can be bookmarked or shared.
        $pick = fn (string $key, array $allowed, string $default = '') => in_array((string) $request->query($key, $default), $allowed, true) ? (string) $request->query($key, $default) : $default;
        $departmentNames = Departments::names();
        $chosen = array_values(array_filter(array_map('strval', (array) $request->query('department', [])), fn ($v) => $v !== ''));
        $filters = [
            'department' => array_values(array_intersect($chosen, array_merge($departmentNames, ['__none__']))),
            'position_q' => trim((string) $request->query('position_q', '')),
            'role' => $pick('role', ['employee', 'responsible', 'intern', 'manager', 'admin', 'super_admin', 'door']),
            'strikes' => $pick('strikes', ['any', 'clean', 'blocked']),
            'card' => $pick('card', ['with', 'without']),
            'empid' => $pick('empid', ['with', 'without']),
            'breakfast' => $pick('breakfast', ['yes', 'no']),
            'lunch' => $pick('lunch', ['yes', 'no']),
            'dinner' => $pick('dinner', ['yes', 'no']),
            'multiple' => $pick('multiple', ['yes', 'no']),
            'sort' => $pick('sort', ['name', 'name_desc', 'department', 'department_desc', 'position', 'position_desc', 'strikes', 'strikes_asc', 'newest'], 'name'),
            'per' => $pick('per', ['25', '50', '100', 'all'], '50'),
        ];
        $advanced = collect($filters)->except(['sort', 'per'])->filter(fn ($v) => $v !== '' && $v !== [])->count();
        $today = Days::today();
        $wantedDepartments = array_map('mb_strtolower', $filters['department']);
        $visible = $visible->filter(function ($r) use ($filters, $today, $wantedDepartments) {
            $u = $r['u'];
            if ($wantedDepartments !== []) {
                $dept = mb_strtolower(trim((string) $u->Department));
                if (!in_array($dept === '' ? '__none__' : $dept, $wantedDepartments, true)) {
                    return false;
                }
            }
            if ($filters['position_q'] !== '' && mb_stripos((string) $u->Position, $filters['position_q']) === false) {
                return false;
            }
            if ($filters['role'] !== '' && $r['role'] !== $filters['role']) {
                return false;
            }
            foreach (['breakfast' => 'Breakfast', 'lunch' => 'Lunch', 'dinner' => 'Dinner', 'multiple' => 'multiple_meals'] as $key => $column) {
                $on = (int) $u->{$column} === 1;
                if (($filters[$key] === 'yes' && !$on) || ($filters[$key] === 'no' && $on)) {
                    return false;
                }
            }
            $strikes = (int) $r['standing']['strikes'];
            $blocked = $r['standing']['blocked_until'] !== '' && $r['standing']['blocked_until'] > $today;
            if (($filters['strikes'] === 'any' && $strikes === 0) || ($filters['strikes'] === 'clean' && $strikes > 0) || ($filters['strikes'] === 'blocked' && !$blocked)) {
                return false;
            }
            foreach (['card' => 'card_id', 'empid' => 'id_user'] as $key => $column) {
                $has = (int) $u->{$column} > 0;
                if (($filters[$key] === 'with' && !$has) || ($filters[$key] === 'without' && $has)) {
                    return false;
                }
            }
            return true;
        })->values();

        return compact('rules', 'me', 'q', 'status', 'all', 'filters', 'advanced', 'departmentNames', 'visible');
    }

    public function index(Request $request): View
    {
        ['rules' => $rules, 'me' => $me, 'q' => $q, 'status' => $status, 'all' => $all, 'filters' => $filters, 'advanced' => $advanced, 'departmentNames' => $departmentNames, 'visible' => $visible] = $this->matching($request);
        $groups = MealTimes::groups();
        $deptRows = DB::table('department_rules')->get()->keyBy('department');

        $byDept = fn ($r) => mb_strtolower(trim((string) $r['u']->Department)) . '|' . mb_strtolower($r['name']);
        $byPosition = fn ($r) => mb_strtolower(trim((string) $r['u']->Position)) . '|' . mb_strtolower($r['name']);
        $visible = match ($filters['sort']) {
            'name_desc' => $visible->sortByDesc(fn ($r) => mb_strtolower($r['name']), SORT_NATURAL)->values(),
            'department' => $visible->sortBy($byDept, SORT_NATURAL)->values(),
            'department_desc' => $visible->sortByDesc($byDept, SORT_NATURAL)->values(),
            'position' => $visible->sortBy($byPosition, SORT_NATURAL)->values(),
            'position_desc' => $visible->sortByDesc($byPosition, SORT_NATURAL)->values(),
            'strikes' => $visible->sortByDesc(fn ($r) => (int) $r['standing']['strikes'])->values(),
            'strikes_asc' => $visible->sortBy(fn ($r) => (int) $r['standing']['strikes'])->values(),
            'newest' => $visible->sortByDesc(fn ($r) => (string) $r['u']->created)->values(),
            default => $visible,
        };

        // Pages: a thousand rows at once is slow to draw and hard to scan.
        $matches = $visible->count();
        $per = $filters['per'] === 'all' ? max(1, $matches) : (int) $filters['per'];
        $pages = max(1, (int) ceil($matches / $per));
        $page = max(1, min($pages, (int) $request->query('page', 1)));
        $visible = $visible->forPage($page, $per)->map(function ($r) use ($groups, $deptRows, $rules) {
            $u = $r['u'];
            $group = $u->Lunch ? MealTimes::resolve(null, $u, 'lunch', $deptRows->get($u->Department), $groups) : null;
            $own = trim((string) $u->lunch_group) !== '' && $group && $group->id === $u->lunch_group;
            $r['periodEnd'] = $r['standing']['period_start'] !== '' ? Days::add($r['standing']['period_start'], $rules->periodDays) : '';
            $r['lunch'] = $group ? "{$group->start}–{$group->end}" . ($own ? ' · ' . t('own') : '') : '';
            return $r;
        })->values();

        $dialog = null;
        $edit = null;
        if ($request->query('new')) {
            $dialog = 'new';
        } elseif ($request->query('import')) {
            $dialog = 'import';
        } elseif ($request->query('cards') && Roles::isSuper($me->User_Type)) {
            $dialog = 'cards';
        } elseif ($id = $request->query('edit')) {
            $edit = $all->firstWhere('id', $id);
            $dialog = $edit ? 'edit' : null;
        } elseif ($id = $request->query('delete')) {
            $edit = $all->firstWhere('id', $id);
            $dialog = $edit ? 'delete' : null;
        }

        $deptMeals = collect($departmentNames)->mapWithKeys(function ($d) use ($deptRows) {
            $row = $deptRows->get($d);
            return [$d => $row
                ? ['breakfast' => (int) $row->breakefast === 1, 'lunch' => (int) $row->lunch === 1, 'dinner' => (int) $row->dinner === 1]
                : ['breakfast' => false, 'lunch' => true, 'dinner' => false]];
        });

        return view('admin.users', [
            'rules' => $rules,
            'rows' => $visible,
            'matches' => $matches,
            'filters' => $filters,
            'advanced' => $advanced,
            'page' => $page,
            'pages' => $pages,
            'total' => $all->count(),
            'active' => $all->where('Status', 1)->count(),
            'strikes' => $all->sum('Strikes'),
            'q' => $q,
            'status' => $status,
            'isSuper' => Roles::isSuper($me->User_Type),
            'canEditRoles' => Roles::editableRoles($me->User_Type),
            'myId' => $me->id,
            'dialog' => $dialog,
            'edit' => $edit,
            'departments' => Departments::names(),
            'deptMeals' => $deptMeals,
            'groups' => $groups->values(),
            'deptGroups' => $deptRows,
            'roles' => Roles::editableRoles($me->User_Type),
            'meals' => self::MEALS,
            'defaultPassword' => (string) config('mealboard.default_password'),
            'flash' => session('users_flash'),
            'errors' => session('users_errors', []),
            'imported' => session('users_imported'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->save($request, null);
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $user = User::find($id);
        abort_if($user === null, 404);
        return $this->save($request, $user);
    }

    /** A row's quick controls. */
    public function strike(Request $request, string $id): RedirectResponse
    {
        $user = User::findOrFail($id);
        $delta = (int) $request->input('delta') >= 0 ? 1 : -1;
        $current = Standing::read($user)['strikes'];
        Standing::setStrikes($id, max(0, $current + $delta));
        return $this->back($id);
    }

    public function lift(string $id): RedirectResponse
    {
        User::findOrFail($id);
        Standing::liftBlock($id);
        return $this->back($id);
    }

    public function allow(Request $request, string $id): RedirectResponse
    {
        User::findOrFail($id);
        $meal = (string) $request->input('meal');
        $column = ['breakfast' => 'Breakfast', 'lunch' => 'Lunch', 'dinner' => 'Dinner', 'multiple' => 'multiple_meals'][$meal] ?? null;
        abort_if($column === null, 422);
        DB::table('user')->where('id', $id)->update([$column => $request->boolean('value') ? 1 : 0, 'updated' => Ids::now()]);
        return $this->back($id);
    }

    /** Change meal permissions and/or the department of everyone the current filters match, in one go. */
    public function bulk(Request $request): RedirectResponse
    {
        $back = '/users' . ($request->getQueryString() ? '?' . $request->getQueryString() : '');
        $m = $this->matching($request);
        if ($m['q'] === '' && $m['status'] === 'all' && $m['advanced'] === 0) {
            return redirect($back)->with('users_flash', 'Filter the list first, so you do not change everybody by mistake.');
        }

        $set = [];
        foreach (['breakfast' => 'Breakfast', 'lunch' => 'Lunch', 'dinner' => 'Dinner', 'multiple' => 'multiple_meals'] as $key => $column) {
            $value = (string) $request->input($key, '');
            if ($value === 'yes' || $value === 'no') {
                $set[$column] = $value === 'yes' ? 1 : 0;
            }
        }
        $department = trim((string) $request->input('department', ''));
        if ($department !== '') {
            abort_unless(in_array($department, $m['departmentNames'], true), 422);
            $set['Department'] = $department;
        }
        if ($set === []) {
            return redirect($back)->with('users_flash', 'Choose at least one thing to change.');
        }
        $set['updated'] = Ids::now();

        $ids = $m['visible']
            ->filter(fn ($r) => !$r['locked'] && $r['u']->id !== $m['me']->id)
            ->map(fn ($r) => $r['u']->id)->values();
        foreach ($ids->chunk(500) as $chunk) {
            DB::table('user')->whereIn('id', $chunk->all())->update($set);
        }
        $skipped = $m['visible']->count() - $ids->count();

        return redirect($back)->with('users_flash', "Updated {$ids->count()} people" . ($skipped ? " ({$skipped} skipped: your own account or higher roles)." : '.'));
    }

    public function active(Request $request, string $id): RedirectResponse
    {
        $user = User::findOrFail($id);
        $this->abortIfLocked($request, $user);
        DB::table('user')->where('id', $id)->update(['Status' => (int) $user->Status === 1 ? 0 : 1, 'updated' => Ids::now()]);
        return $this->back($id);
    }

    public function resetPassword(Request $request, string $id): RedirectResponse
    {
        $user = User::findOrFail($id);
        abort_unless(Roles::canManage($request->user()->User_Type, $user->User_Type), 403);
        abort_if($user->id === $request->user()->id, 403);

        DB::table('user')->where('id', $id)->update([
            'password' => Hash::make((string) config('mealboard.default_password')),
            'tokenKey' => bin2hex(random_bytes(15)),
            'updated' => Ids::now(),
        ]);
        DB::table('auth_tokens')->where('user_id', $id)->delete();

        return redirect('/users#u-' . $id)->with('users_flash', $user->fullName() . "'s password was reset. They must choose a new password at their next sign-in.");
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $user = User::findOrFail($id);
        $this->abortIfLocked($request, $user);
        if ($user->id === $request->user()->id) {
            return redirect('/users')->with('users_flash', "You can't delete your own account.");
        }
        DB::table('auth_tokens')->where('user_id', $id)->delete();
        DB::table('user')->where('id', $id)->delete();
        return redirect('/users')->with('users_flash', $user->fullName() . ' was deleted.');
    }

    /** A result the banner on the Users page shows as a failure (nothing was imported). */
    private function importFailure(string $message, ?string $name = null, ?int $size = null): array
    {
        return ['done' => 0, 'updated' => 0, 'created' => 0, 'skipped' => [], 'error' => $message, 'file' => $name ? ['name' => $name, 'size' => $size] : null];
    }

    /** Checks an uploaded file really arrived and is a table; returns an error message, or null when it is fine. */
    private function uploadProblem(?\Illuminate\Http\UploadedFile $file): ?string
    {
        if (!$file) {
            return null;
        }
        if (!$file->isValid()) {
            return match ($file->getError()) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is too big for the server (limit ' . ini_get('upload_max_filesize') . ').',
                UPLOAD_ERR_PARTIAL => 'The upload was interrupted. Please try again.',
                UPLOAD_ERR_NO_FILE => 'No file was received.',
                default => 'The file could not be uploaded (' . $file->getErrorMessage() . ').',
            };
        }
        $name = $file->getClientOriginalName();
        if (!in_array(TableReader::extension($name), ['xlsx', 'xlsm', 'ods', 'csv', 'tsv', 'txt'], true)) {
            return "\"{$name}\" is not a supported file. Use .xlsx, .ods, .csv, .tsv or .txt (an old .xls must be saved as .xlsx first).";
        }
        if ($file->getSize() === 0) {
            return "\"{$name}\" is empty.";
        }
        return null;
    }

    /** Runs an import on an uploaded file and keeps the file's name and size so the page can confirm it arrived. */
    private function runUpload(\Illuminate\Http\UploadedFile $file, callable $run): array
    {
        $name = $file->getClientOriginalName();
        $size = (int) $file->getSize();
        try {
            $result = $run($file->getRealPath(), $name);
        } catch (\Throwable $e) {
            report($e);
            return $this->importFailure('The file could not be read: ' . (config('app.debug') ? $e->getMessage() : 'it may be damaged or not a real spreadsheet.'), $name, $size);
        }
        $result['file'] = ['name' => $name, 'size' => $size];
        return $result;
    }

    /** Super admin only: a sheet that updates card ids (matched on ID utilisateur) and creates people who have no ID. */
    public function cards(Request $request): RedirectResponse
    {
        abort_unless(Roles::isSuper($request->user()->User_Type), 403);
        $file = $request->file('file');
        if (!$file) {
            return redirect('/users?cards=1')->with('users_imported', $this->importFailure('No file was received. Choose the Excel file first (if you did, it may be larger than the server allows).'));
        }
        if ($problem = $this->uploadProblem($file)) {
            return redirect('/users?cards=1')->with('users_imported', $this->importFailure($problem, $file->getClientOriginalName()));
        }
        return redirect('/users')->with('users_imported', $this->runUpload($file, fn ($path, $name) => UserImport::cards($path, $name)));
    }

    /** One user per line: first, last, email, department, position. */
    public function import(Request $request): RedirectResponse
    {
        $text = (string) $request->input('list');
        $file = $request->file('file');
        if (!$file && trim($text) === '') {
            return redirect('/users?import=1')->with('users_imported', $this->importFailure('Nothing to import: choose a file or paste a list.'));
        }
        if ($problem = $this->uploadProblem($file)) {
            return redirect('/users?import=1')->with('users_imported', $this->importFailure($problem, $file->getClientOriginalName()));
        }
        if ($file) {
            $name = $file->getClientOriginalName();
            $ext = TableReader::extension($name);
            // A spreadsheet is always the column-named import; a text file only when its first line names the columns.
            $named = in_array($ext, ['csv', 'tsv', 'txt'], true) && preg_match('/user_name|prenom/i', TableReader::firstLine($file->getRealPath()));
            if (in_array($ext, ['xlsx', 'xlsm', 'ods'], true) || $named) {
                return redirect('/users')->with('users_imported', $this->runUpload($file, fn ($path, $n) => UserImport::sheet($path, false, $n)));
            }
            $text .= "\n" . file_get_contents($file->getRealPath());
        }

        $deptRows = DB::table('department_rules')->get()->keyBy('department');
        $taken = DB::table('user')->whereNotNull('email')->pluck('email')->map(fn ($e) => mb_strtolower($e))->flip()->all();
        $done = 0;
        $skipped = [];

        foreach (preg_split('/\r?\n/', $text) as $i => $line) {
            $line = trim($line);
            if ($line === '' || preg_match('/^first\s*name/i', $line)) {
                continue;
            }
            [$first, $last, $email, $department, $position] = array_pad(array_map('trim', preg_split('/[,;\t]/', $line)), 5, '');
            $key = mb_strtolower($email);
            $reason = match (true) {
                $first === '' || $last === '' || $email === '' || $position === '' => 'Needs first name, last name, email, department, position',
                !filter_var($email, FILTER_VALIDATE_EMAIL) => "Invalid email \"{$email}\"",
                $department !== '' && !in_array($department, Departments::names(), true) => 'Department must be one of ' . implode(', ', Departments::names()),
                isset($taken[$key]) => "Duplicate email \"{$email}\"",
                default => null,
            };
            if ($reason !== null) {
                $skipped[] = ['line' => $i + 1, 'reason' => $reason];
                continue;
            }
            $taken[$key] = true;
            $department = $department ?: Departments::names()[0];
            $meals = $this->mealsOf($deptRows->get($department));
            $this->insertUser([
                'firstname' => $first, 'lastname' => $last, 'email' => $key, 'Department' => $department, 'Position' => $position,
                'Breakfast' => (int) $meals['breakfast'], 'Lunch' => (int) $meals['lunch'], 'Dinner' => (int) $meals['dinner'],
                'emailVisibility' => 1, 'Status' => 1, 'User_Type' => 'employee',
            ], (string) config('mealboard.default_password'));
            $done++;
        }

        return redirect('/users')->with('users_imported', ['done' => $done, 'skipped' => $skipped, 'file' => $file ? ['name' => $file->getClientOriginalName(), 'size' => (int) $file->getSize()] : null]);
    }

    private function save(Request $request, ?User $user): RedirectResponse
    {
        $me = $request->user();
        $isSuper = Roles::isSuper($me->User_Type);
        $editableRoles = Roles::editableRoles($me->User_Type);
        $back = $user ? "/users?edit={$user->id}" : '/users?new=1';
        $in = fn (string $key) => trim((string) $request->input($key));

        if ($user !== null && !Roles::canManage($me->User_Type, $user->User_Type)) {
            abort(403);
        }

        $first = $in('firstname');
        $last = $in('lastname');
        $position = $in('position');
        $email = mb_strtolower($in('email'));
        $username = $in('username');
        $department = $in('department');
        $password = (string) $request->input('password');
        $confirm = (string) $request->input('password_confirmation');
        // Only admins and super admins may set passwords; a manager's new users always start on the default one.
        if (!Roles::isAdmin($me->User_Type)) {
            $password = '';
            $confirm = '';
        }

        $filled = fn (string $value, string $column) => $value !== '' || ($user !== null && (string) $user->{$column} === $value);
        $errors = [];
        if (!$filled($first, 'firstname')) {
            $errors['firstname'] = 'Required.';
        }
        if (!$filled($last, 'lastname')) {
            $errors['lastname'] = 'Required.';
        }
        if (!$filled($position, 'Position')) {
            $errors['position'] = 'Required.';
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = "Not an e-mail address: {$email}";
        }
        if ($email !== '' && DB::table('user')->whereRaw('LOWER(email) = ?', [$email])->when($user, fn ($q) => $q->where('id', '<>', $user->id))->exists()) {
            $errors['email'] = 'A user with this email already exists.';
        }
        if ($username !== '' && !preg_match('/^[A-Za-z0-9._-]{3,32}$/', $username)) {
            $errors['username'] = '3 to 32 letters, digits, dots, dashes or underscores.';
        } elseif ($username !== '' && DB::table('user')->whereRaw('LOWER(username) = ?', [mb_strtolower($username)])->when($user, fn ($q) => $q->where('id', '<>', $user->id))->exists()) {
            $errors['username'] = 'A user with this username already exists.';
        }
        if ($email === '' && $username === '' && !($user && (string) $user->email !== '')) {
            $errors['email'] = 'Add an email or a username: the person signs in with one of them.';
        }
        if (!in_array($department, Departments::names(), true)) {
            $errors['department'] = 'Pick a department.';
        }
        if ($user === null && $password === '') {
            $password = (string) config('mealboard.default_password');
            $confirm = $password;
        }
        if ($password !== '' && mb_strlen($password) < 8) {
            $errors['password'] = 'At least 8 characters.';
        } elseif ($password !== '' && $password !== $confirm) {
            $errors['password'] = "Passwords don't match.";
        } elseif ($password !== '' && $password === (string) config('mealboard.default_password')) {
            $errors['password'] = 'Choose a password other than the default one.';
        }

        $role = $user ? Roles::normalize($user->User_Type) : 'employee';
        $asked = Roles::normalize((string) $request->input('User_Type', $role));
        if (in_array($asked, $editableRoles, true)) {
            $role = $asked;
        } elseif ($request->filled('User_Type')) {
            $errors['role'] = 'You cannot assign that user type.';
        }

        if ($errors !== []) {
            return redirect($back)->withInput($request->except('_token', 'password', 'password_confirmation'))->with('users_errors', $errors);
        }

        $groups = DB::table('meal_groups')->pluck('meal', 'id');
        $data = [
            'firstname' => $first, 'lastname' => $last, 'Position' => $position, 'Department' => $department,
            'email' => $email === '' ? null : $email,
            'username' => $username === '' ? null : $username,
            'sex' => $request->input('sex') === 'female' ? 1 : 0,
            'card_id' => $in('card_id') === '' ? null : (int) $in('card_id'),
            'id_user' => $in('id_user') === '' ? null : (int) $in('id_user'),
            'Breakfast' => $request->boolean('Breakfast') ? 1 : 0,
            'Lunch' => $request->boolean('Lunch') ? 1 : 0,
            'Dinner' => $request->boolean('Dinner') ? 1 : 0,
            'multiple_meals' => $request->boolean('multiple_meals') ? 1 : 0,
            'Status' => $request->boolean('Status') ? 1 : 0,
            'emailVisibility' => $request->boolean('emailVisibility') ? 1 : 0,
            'User_Type' => $role,
        ];
        if ($isSuper) {
            foreach (['breakfast', 'lunch', 'dinner'] as $meal) {
                $id = $in("{$meal}_group");
                $data["{$meal}_group"] = $id !== '' && $groups->has($id) && MealTimes::mealOf((string) $groups[$id]) === $meal ? $id : null;
            }
        }

        if ($user === null) {
            $id = $this->insertUser($data, $password);
        } else {
            $id = $user->id;
            $data['updated'] = Ids::now();
            if ($password !== '') {
                $data['password'] = Hash::make($password);
                $data['tokenKey'] = bin2hex(random_bytes(15));
                DB::table('auth_tokens')->where('user_id', $id)->delete();
            }
            DB::table('user')->where('id', $id)->update($data);
        }

        if ($file = $request->file('picter')) {
            try {
                DB::table('user')->where('id', $id)->update(['picter' => Files::store('user', $id, $file)]);
            } catch (\RuntimeException $e) {
                return redirect("/users?edit={$id}")->with('users_errors', ['picter' => $e->getMessage()]);
            }
        }

        $name = trim("{$first} {$last}");
        return redirect('/users#u-' . $id)->with('users_flash', $user ? "{$name} was updated." : "{$name} was created.");
    }

    private function insertUser(array $data, string $password, ?int $rounds = null): string
    {
        return UserImport::insertUser($data, $password, $rounds);
    }

    private function mealsOf(?object $row): array
    {
        return UserImport::mealsOf($row);
    }

    /** Accounts may only switch off or delete roles below their own level. */
    private function abortIfLocked(Request $request, User $user): void
    {
        abort_unless(Roles::canManage($request->user()->User_Type, $user->User_Type), 403);
    }

    private function back(string $id): RedirectResponse
    {
        return redirect()->back()->withFragment('u-' . $id);
    }
}
