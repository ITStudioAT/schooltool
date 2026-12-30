<?php

namespace App\Services;

use App\Models\School;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class RegisterSynchronisationService
{
    private const array PROFILE = ['first_name', 'last_name', 'phone'];

    public static function allowsRequest(Request $request): bool
    {
        if (! in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            || ! in_array($request->getHost(), ['localhost', '127.0.0.1', '[::1]'], true)) {
            return false;
        }

        foreach ($request->headers->keys() as $header) {
            if (str_starts_with($header, 'x-forwarded-') || in_array($header, ['forwarded', 'via', 'x-real-ip', 'cf-connecting-ip'], true)) {
                return false;
            }
        }

        return static::hasLocalTarget();
    }

    protected static function hasLocalTarget(): bool
    {
        if (PHP_OS_FAMILY !== 'Windows' || ! app()->environment('local')) {
            return false;
        }

        $connection = DB::connection()->getConfig();

        return in_array($connection['driver'] ?? null, ['mysql', 'mariadb'], true)
            && in_array($connection['host'] ?? null, ['127.0.0.1', 'localhost', '::1'], true)
            && empty($connection['read']) && empty($connection['write']) && empty($connection['url'])
            && empty($connection['unix_socket']) && empty($connection['prefix']);
    }

    public function __construct(private RegisterLiveSource $source) {}

    public function preview(User $actor): array
    {
        $this->authorize($actor);
        $school = School::query()->findOrFail($actor->school_id);
        $online = $this->snapshot($school);
        $local = $this->localState($school);
        $this->plan($online, $local, $school);
        $token = Str::random(64);
        abort_unless(Cache::store('file')->put($this->cacheKey($token), [
            'actor' => $actor->id,
            'school' => $school->id,
            'online' => $this->fingerprint($online),
            'local' => $this->fingerprint($local),
        ], now()->addMinutes(15)), 503);

        return [
            'token' => $token,
            'school' => $school->long_name,
            'local' => $this->counts($local, count(array_filter($local['roles'], fn (array $roles): bool => in_array($local['role'], $roles, true)))),
            'online' => $this->counts($online, count(array_filter($online['users'], fn (array $user): bool => $user['register_user']))),
        ];
    }

    public function apply(User $actor, string $token): void
    {
        $this->authorize($actor);
        $cache = Cache::store('file');
        $cache->lock('register-sync:apply:'.$actor->school_id, 240)->block(2, function () use ($cache, $actor, $token): void {
            $key = $this->cacheKey($token);
            $preview = $cache->get($key);
            $this->check(is_array($preview) && $preview['actor'] === $actor->id && $preview['school'] === $actor->school_id,
                'Die Vorschau ist abgelaufen, wurde bereits verwendet oder gehört zu einer anderen Schule. Bitte erneut prüfen.');
            // Consume before any write, even on failure. A retry always starts with a new preview.
            abort_unless($cache->forget($key), 503);
            $school = School::query()->findOrFail($actor->school_id);
            $online = $this->snapshot($school);
            $this->check(hash_equals($preview['online'], $this->fingerprint($online)),
                'Der Online-Stand wurde seit der Vorschau geändert. Bitte erneut prüfen.');

            DB::transaction(function () use ($actor, $school, $online, $preview): void {
                $school = School::query()->lockForUpdate()->findOrFail($school->id);
                $currentActor = User::query()->lockForUpdate()->find($actor->id);
                abort_unless($currentActor && $currentActor->school_id === $school->id && $currentActor->hasRole('super_admin'), 403);
                $local = $this->localState($school, true);
                $this->check(hash_equals($preview['local'], $this->fingerprint($local)),
                    'Die lokalen Daten wurden seit der Vorschau geändert. Bitte erneut prüfen.');

                $this->replace($school->id, $online, $local, $this->plan($online, $local, $school));
            });
        });
    }

    private function authorize(User $actor): void
    {
        abort_unless($actor->hasRole('super_admin') && static::hasLocalTarget(), 403);
    }

    private function cacheKey(string $token): string
    {
        return 'register-sync:preview:'.hash('sha256', $token);
    }

    private function snapshot(School $school): array
    {
        try {
            return $this->source->snapshot($school);
        } catch (RuntimeException) {
            throw ValidationException::withMessages([
                'synchronisation' => 'Der Online-Stand konnte nicht sicher gelesen werden. Bitte SSH-Zugang und Cloudways-Stand prüfen.',
            ]);
        }
    }

    private function fingerprint(array $snapshot): string
    {
        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    private function counts(array $state, int $users): array
    {
        return [
            'registers' => count($state['tables']['registers']),
            'dates' => count($state['tables']['register_dates']),
            'bookings' => count($state['tables']['register_date_bookings']),
            'users' => $users,
        ];
    }

    private function scoped(string $table, int $schoolId): Builder
    {
        return DB::table($table)->where('school_id', $schoolId);
    }

    private function localState(School $school, bool $lock = false): array
    {
        $schoolId = $school->id;
        $this->checkLocalSchema();
        $rows = fn (Builder $query, array $columns = ['*']): array => ($lock ? $query->lockForUpdate() : $query)
            ->get($columns)->map(fn (object $row): array => (array) $row)->all();

        $state = ['school' => $this->schoolIdentity($school), 'tables' => [], 'columns' => []];
        foreach (RegisterLiveSource::TABLES as $table) {
            $columns = Schema::getColumnListing($table);
            sort($columns, SORT_STRING);
            $state['columns'][$table] = $columns;
            $state['tables'][$table] = $rows($this->scoped($table, $schoolId)->orderBy('id'), $columns);
        }

        $registerIds = $this->scoped('registers', $schoolId)->select('id');
        $dateIds = $this->scoped('register_dates', $schoolId)->select('id');
        $external = fn (string $table): Builder => DB::table($table)->where(function (Builder $query) use ($schoolId): void {
            $query->where('school_id', '<>', $schoolId)->orWhereNull('school_id');
        });
        $this->check(! $external('users')->whereIn('register_id', clone $registerIds)->exists()
            && ! $external('register_dates')->whereIn('register_id', clone $registerIds)->exists()
            && ! $external('register_date_bookings')->where(function (Builder $query) use ($registerIds, $dateIds): void {
                $query->whereIn('register_id', $registerIds)->orWhereIn('register_date_id', $dateIds);
            })->exists(), 'Lokale Anmeldedaten werden von einer anderen Schule verwendet. Eine Übernahme ist nicht sicher.');

        $state['schoolyears'] = $rows($this->scoped('schoolyears', $schoolId)->orderBy('id'), ['id', 'from', 'until']);
        $state['users'] = $rows($this->scoped('users', $schoolId)->orderBy('id'), ['id', 'email', 'register_id', ...self::PROFILE]);
        $roles = $rows(DB::table('roles')->where('name', 'register_user')->where('guard_name', 'web'), ['id']);
        $this->check(count($roles) === 1, 'Die lokale Anmeldetool-Benutzerrolle fehlt oder ist nicht eindeutig.');
        $state['role'] = (int) $roles[0]['id'];
        $model = (new User)->getMorphClass();
        $state['roles'] = [];
        foreach ($rows(DB::table('model_has_roles')->where('model_type', $model)
            ->whereIn('model_id', $this->scoped('users', $schoolId)->select('id'))->orderBy('model_id')->orderBy('role_id'), ['model_id', 'role_id']) as $row) {
            $state['roles'][$row['model_id']][] = (int) $row['role_id'];
        }
        $settings = $rows($this->scoped('school_tools', $schoolId), ['id', ...RegisterLiveSource::SETTING_COLUMNS]);
        $this->check(count($settings) === 1, 'Die lokalen Schuleinstellungen fehlen oder sind nicht eindeutig.');
        $state['settings'] = $settings[0];

        return $state;
    }

    private function checkLocalSchema(): void
    {
        $schema = DB::connection()->getDatabaseName();
        $tables = [...RegisterLiveSource::TABLES, 'schools', 'schoolyears', 'users', 'roles', 'model_has_roles', 'school_tools'];
        $supported = DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', $schema)->whereIn('TABLE_NAME', $tables)
            ->where('TABLE_TYPE', 'BASE TABLE')->where('ENGINE', 'InnoDB')->count();
        $triggers = DB::table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA', $schema)
            ->whereIn('EVENT_OBJECT_TABLE', $tables)->exists();
        $outsideReferences = DB::table('information_schema.KEY_COLUMN_USAGE')->where('REFERENCED_TABLE_SCHEMA', $schema)
            ->whereIn('REFERENCED_TABLE_NAME', RegisterLiveSource::TABLES)->where(function (Builder $query) use ($schema): void {
                $query->where('TABLE_SCHEMA', '<>', $schema)->orWhereNotIn('TABLE_NAME', RegisterLiveSource::TABLES);
            })->exists();
        $this->check($supported === count($tables) && ! $triggers && ! $outsideReferences,
            'Das lokale Datenbankschema erlaubt keine sichere, transaktionale Übernahme.');
    }

    private function schoolIdentity(School $school): array
    {
        return $school->only(['id', 'short_name', 'long_name']);
    }

    private function plan(array $online, array $local, School $school): array
    {
        $schoolId = $school->id;
        $this->check(($online['school'] ?? null) === $this->schoolIdentity($school)
            && array_keys($online['settings'] ?? []) === RegisterLiveSource::SETTING_COLUMNS
            && count(array_filter($online['settings'], is_bool(...))) === count(RegisterLiveSource::SETTING_COLUMNS),
            'Schulidentität oder Anmeldetool-Einstellungen stimmen nicht mit der Quelle überein.');
        $groups = [];
        foreach (RegisterLiveSource::TABLES as $table) {
            $columns = $local['columns'][$table];
            $this->check(($online['columns'][$table] ?? null) === $columns,
                'Das lokale und das Online-Datenbankschema des Anmeldetools unterscheiden sich.');
            $groups[$table] = $this->indexedRows($online['tables'][$table] ?? null, $schoolId, $columns);
        }
        $years = $this->indexedRows($online['schoolyears'] ?? null, $schoolId);
        $users = $this->indexedRows($online['users'] ?? null, $schoolId, [...RegisterLiveSource::USER_FIELDS, 'register_user']);
        $localYears = collect($local['schoolyears'])->groupBy(fn (array $year): string => $this->yearKey($year));
        $yearMap = [];
        $sourceYearKeys = [];
        foreach ($years as $id => $year) {
            $this->check(Arr::has($year, ['name', 'from', 'until', 'sem_2_start']) && $year['from'] && $year['until'],
                'Ein Online-Schuljahr hat keinen vollständigen Zeitraum.');
            $yearKey = $this->yearKey($year);
            $matches = $localYears->get($yearKey, collect());
            $this->check($matches->count() <= 1 && ! isset($sourceYearKeys[$yearKey]),
                'Ein Schuljahr kann anhand seines Zeitraums nicht eindeutig zugeordnet werden.');
            $sourceYearKeys[$yearKey] = true;
            $yearMap[$id] = $matches->first()['id'] ?? null;
        }

        $localUsers = collect($local['users'])->groupBy(fn (array $user): string => $this->identityKey($user['email']));
        $userMap = [];
        $sourceUserKeys = [];
        foreach ($users as $id => $user) {
            $key = $this->identityKey($user['email']);
            $matches = $localUsers->get($key, collect());
            $this->check($key !== '' && $matches->count() <= 1 && ! isset($sourceUserKeys[$key]) && is_bool($user['register_user']),
                'Ein Anmeldetool-Konto kann anhand seiner E-Mail-Adresse nicht eindeutig zugeordnet werden.');
            $sourceUserKeys[$key] = true;
            $userMap[$id] = $matches->first()['id'] ?? null;
            $this->check(! $user['register_user'] || $user['register_id'] === null || isset($groups['registers'][$user['register_id']]),
                'Ein Anmeldetool-Konto verweist auf ein fehlendes oder fremdes Anmeldesystem.');
        }

        foreach ($groups['registers'] as $register) {
            $this->check(array_key_exists($register['schoolyear_id'], $yearMap), 'Ein Anmeldesystem verweist auf ein fehlendes Schuljahr.');
        }
        foreach ($groups['register_dates'] as $date) {
            $register = $groups['registers'][$date['register_id']] ?? null;
            $this->check($register && (int) $register['schoolyear_id'] === (int) $date['schoolyear_id'],
                'Ein Termin gehört nicht zu einem passenden Anmeldesystem und Schuljahr.');
        }
        foreach ($groups['register_date_bookings'] as $booking) {
            $date = $groups['register_dates'][$booking['register_date_id']] ?? null;
            $this->check($date && (int) $date['register_id'] === (int) $booking['register_id']
                && (int) $date['schoolyear_id'] === (int) $booking['schoolyear_id'] && isset($users[$booking['user_id']]),
                'Eine Buchung enthält eine fehlende oder schulübergreifende Termin- oder Benutzerzuordnung.');
        }

        return ['years' => $yearMap, 'users' => $userMap];
    }

    private function indexedRows(mixed $rows, int $schoolId, ?array $columns = null): array
    {
        $this->check(is_array($rows) && array_is_list($rows), 'Der Online-Stand ist unvollständig.');
        $indexed = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            $this->check(is_array($row) && $id > 0 && ! isset($indexed[$id]) && (int) ($row['school_id'] ?? 0) === $schoolId
                && ($columns === null || (count($row) === count($columns) && Arr::has($row, $columns))),
                'Der Online-Stand enthält eine Zeile außerhalb des erwarteten Schulkontexts oder Schemas.');
            $indexed[$id] = $row;
        }

        return $indexed;
    }

    private function yearKey(array $year): string
    {
        return $year['from'].'/'.$year['until'];
    }

    private function identityKey(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    private function replace(int $schoolId, array $online, array $local, array $plan): void
    {
        foreach ($online['schoolyears'] as $year) {
            $plan['years'][$year['id']] ??= DB::table('schoolyears')->insertGetId([
                ...Arr::only($year, ['name', 'from', 'until', 'sem_2_start']),
                'school_id' => $schoolId, 'is_active' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $oldRegisters = $this->scoped('registers', $schoolId)->select('id');
        $this->scoped('users', $schoolId)->where(function (Builder $query) use ($local, $oldRegisters): void {
            $query->whereIn('register_id', $oldRegisters)
                ->orWhereIn('id', $this->memberIds($local['role']));
        })->whereNotNull('register_id')->update(['register_id' => null]);
        foreach (array_reverse(RegisterLiveSource::TABLES) as $table) {
            $this->scoped($table, $schoolId)->delete();
        }

        $registers = [];
        foreach ($online['tables']['registers'] as $row) {
            $registers[$row['id']] = DB::table('registers')->insertGetId([
                ...Arr::except($row, 'id'), 'schoolyear_id' => $plan['years'][$row['schoolyear_id']],
            ]);
        }
        $dates = [];
        foreach ($online['tables']['register_dates'] as $row) {
            $dates[$row['id']] = DB::table('register_dates')->insertGetId([
                ...Arr::except($row, 'id'), 'schoolyear_id' => $plan['years'][$row['schoolyear_id']],
                'register_id' => $registers[$row['register_id']],
            ]);
        }

        $model = (new User)->getMorphClass();
        DB::table('model_has_roles')->where('role_id', $local['role'])->where('model_type', $model)
            ->whereIn('model_id', $this->scoped('users', $schoolId)->select('id'))->delete();
        $members = [];
        foreach ($online['users'] as $user) {
            $id = $plan['users'][$user['id']];
            $selection = $user['register_user'] ? ['register_id' => $registers[$user['register_id']] ?? null] : [];
            $profile = Arr::only($user, self::PROFILE);
            if ($id === null) {
                $id = DB::table('users')->insertGetId([
                    ...$profile, ...$selection, 'school_id' => $schoolId, 'email' => $user['email'],
                    'is_active' => $user['is_active'],
                    'password' => null, 'created_at' => now(), 'updated_at' => now(),
                ]);
            } else {
                // Profiles and security state on shared accounts belong to the local installation.
                $onlyRegistration = ($local['roles'][$id] ?? []) === [$local['role']];
                $updates = $onlyRegistration ? [...$profile, ...$selection] : $selection;
                if ($updates !== []) {
                    $this->scoped('users', $schoolId)->where('id', $id)->update($updates);
                }
            }
            $plan['users'][$user['id']] = $id;
            if ($user['register_user']) {
                $members[] = ['model_type' => $model, 'model_id' => $id, 'role_id' => $local['role']];
            }
        }
        foreach (array_chunk($members, 250) as $batch) {
            DB::table('model_has_roles')->insert($batch);
        }

        foreach (array_chunk($online['tables']['register_date_bookings'], 250) as $batch) {
            DB::table('register_date_bookings')->insert(array_map(fn (array $row): array => [
                ...Arr::except($row, 'id'), 'schoolyear_id' => $plan['years'][$row['schoolyear_id']],
                'register_id' => $registers[$row['register_id']], 'register_date_id' => $dates[$row['register_date_id']],
                'user_id' => $plan['users'][$row['user_id']],
            ], $batch));
        }
        $this->scoped('school_tools', $schoolId)->where('id', $local['settings']['id'])->update($online['settings']);
    }

    private function memberIds(int $roleId): Builder
    {
        return DB::table('model_has_roles')->where('model_type', (new User)->getMorphClass())->where('role_id', $roleId)->select('model_id');
    }

    private function check(bool $valid, string $message): void
    {
        if (! $valid) {
            throw ValidationException::withMessages(['synchronisation' => $message]);
        }
    }
}
