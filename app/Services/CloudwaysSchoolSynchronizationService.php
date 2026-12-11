<?php

namespace App\Services;

use App\Models\School;
use App\Models\User;
use Illuminate\Cache\LockTimeoutException;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CloudwaysSchoolSynchronizationService
{
    private const string SOURCE_CONNECTION = 'cloudways';

    private const int COPY_PLAN_TTL_SECONDS = 300;

    private const array LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '::1', '[::1]'];

    public function preview(School $school, User $actor): array
    {
        [$source, $target] = $this->connections();
        $this->assertLocalServer($target);
        $structure = $this->readStructure($source, $target, $school);
        $plan = bin2hex(random_bytes(32));
        Cache::put($this->copyPlanKey($school, $actor, $plan), $this->copyPlanDigest($structure), self::COPY_PLAN_TTL_SECONDS);

        return $this->summary(array_map(count(...), $structure)) + ['copy_plan' => $plan];
    }

    public function synchronize(School $school, User $actor, string $plan): array
    {
        [$source, $target] = $this->connections();

        try {
            return Cache::lock("cloudways-school-sync:{$school->id}", 300)
                ->block(1, function () use ($school, $actor, $plan, $source, $target): array {
                    $confirmedDigest = Cache::pull($this->copyPlanKey($school, $actor, $plan));
                    abort_unless(is_string($confirmedDigest), 409, 'Die Vorschau ist abgelaufen. Öffnen Sie eine neue Vorschau.');

                    $this->assertLocalServer($target);
                    $structure = $this->readStructure($source, $target, $school);
                    abort_unless(hash_equals($confirmedDigest, $this->copyPlanDigest($structure)),
                        409, 'Die Cloudways-Strukturdaten haben sich geändert. Öffnen Sie eine neue Vorschau.');

                    return $this->summary($this->appendStructure($target, $school, $actor, $structure));
                });
        } catch (LockTimeoutException) {
            abort(409, 'Für diese Schule läuft bereits eine Synchronisierung.');
        }
    }

    /** @return array{Connection, Connection} */
    private function connections(): array
    {
        abort_unless(app()->environment(['local', 'testing']), 403,
            'Cloudways-Synchronisierung ist nur in einer lokalen Umgebung erlaubt.');

        $configuration = config('database.connections.'.self::SOURCE_CONNECTION, []);
        foreach (['host', 'database', 'username', 'password'] as $key) {
            abort_unless(is_string($configuration[$key] ?? null) && trim($configuration[$key]) !== '', 503,
                'Die Cloudways-Datenbankverbindung ist nicht vollständig konfiguriert.');
        }

        abort_if(str_contains(DB::getDefaultConnection(), '::'), 409,
            'Für die lokale Zieldatenbank ist genau eine MySQL-Verbindung erforderlich.');

        $source = DB::connection(self::SOURCE_CONNECTION);
        $target = DB::connection();
        abort_unless($source->getDriverName() === 'mysql' && $target->getDriverName() === 'mysql',
            422, 'Die Synchronisierung unterstützt ausschließlich MySQL-Verbindungen.');

        $targetHost = $target->getConfig('host');
        abort_unless(is_string($targetHost) && in_array(strtolower($targetHost), self::LOOPBACK_HOSTS, true),
            409, 'Die Zieldatenbank muss auf diesem Gerät erreichbar sein (localhost oder Loopback-Adresse).');
        abort_if($target->getRawReadPdo() !== null || $target->getRawDirectPdo() !== null,
            409, 'Für die lokale Zieldatenbank ist genau eine MySQL-Verbindung erforderlich.');

        $sourceHost = strtolower($configuration['host']);
        $sameHost = $sourceHost === strtolower($targetHost) || in_array($sourceHost, self::LOOPBACK_HOSTS, true);
        abort_if($sameHost && (string) $source->getConfig('port') === (string) $target->getConfig('port')
            && strcasecmp($source->getDatabaseName(), $target->getDatabaseName()) === 0,
            409, 'Quell- und Zieldatenbank dürfen nicht identisch sein.');

        return [$source, $target];
    }

    private function assertLocalServer(Connection $target): void
    {
        $server = $target->selectOne('SELECT @@hostname as hostname, @@global.read_only as is_read_only', [], false);
        $localHost = gethostname();
        abort_unless(is_string($localHost) && is_string($server?->hostname)
            && strcasecmp($localHost, $server->hostname) === 0 && (int) $server->is_read_only === 0,
            409, 'Der schreibbare MySQL-Zielserver konnte diesem Gerät nicht zugeordnet werden.');
    }

    private function readStructure(Connection $source, Connection $target, School $school): array
    {
        $source->getPdo()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $source->beginTransaction();

        try {
            $sourceMigrations = $source->table('migrations')->orderBy('migration')->pluck('migration')->all();
            $targetMigrations = $target->table('migrations')->orderBy('migration')->pluck('migration')->all();
            abort_if($sourceMigrations !== $targetMigrations, 409, 'Cloudways und lokal verwenden nicht denselben Migrationsstand.');

            $this->assertSourceSchool($source, $school);

            return $this->captureStructure($source, (int) $school->id);
        } finally {
            $source->rollBack();
        }
    }

    private function assertSourceSchool(Connection $source, School $school): void
    {
        $matchingId = $source->table('schools')->where('id', $school->id);
        $remote = (clone $matchingId)->first(['deleted_at']);
        abort_unless($remote, 404, 'Die ausgewählte Schule wurde auf Cloudways nicht gefunden.');
        abort_if($remote->deleted_at !== null, 409, 'Die Schule ist auf Cloudways archiviert.');
        abort_unless($matchingId->where('long_name', $school->long_name)->where('short_name', $school->short_name)->exists(),
            409, 'Die lokale Schule stimmt nicht eindeutig mit der Cloudways-Schule überein.');
    }

    private function captureStructure(Connection $source, int $schoolId): array
    {
        $structure = ['schoolyears' => [], 'teaching_school_hours' => [], 'teaching_holidays' => []];
        $remoteYears = $source->table('schoolyears')->where('school_id', $schoolId)
            ->whereNotNull('from')->whereNotNull('until')->get(['id', 'from', 'until', 'sem_2_start']);
        $yearKeys = [];
        foreach ($remoteYears as $year) {
            if (! $this->validDate($year->from) || ! $this->validDate($year->until) || $year->from >= $year->until) {
                continue;
            }

            $key = $this->yearKey($year->from, $year->until);
            $semesterStart = $this->validDate($year->sem_2_start) && $year->sem_2_start > $year->from && $year->sem_2_start < $year->until
                ? $year->sem_2_start : null;
            $layout = ['from' => $year->from, 'until' => $year->until, 'sem_2_start' => $semesterStart];
            abort_if(isset($structure['schoolyears'][$key]) && $structure['schoolyears'][$key] !== $layout,
                409, 'Die Cloudways-Schuljahre sind anhand ihrer Zeiträume nicht eindeutig zuordenbar.');
            $structure['schoolyears'][$key] = $layout;
            $yearKeys[(int) $year->id] = $key;
        }

        $hours = $source->table('teaching_school_hours')->where('school_id', $schoolId)
            ->whereIn('schoolyear_id', array_keys($yearKeys))->whereBetween('hour', [1, 20])
            ->get(['schoolyear_id', 'hour', 'from', 'until']);
        foreach ($hours as $hour) {
            $period = (int) $hour->hour;
            if (! $this->validTime($hour->from) || ! $this->validTime($hour->until) || $hour->from >= $hour->until) {
                continue;
            }

            $year = $yearKeys[(int) $hour->schoolyear_id];
            $key = "{$year}/{$period}";
            $layout = ['year' => $year, 'hour' => $period, 'from' => $hour->from, 'until' => $hour->until];
            abort_if(isset($structure['teaching_school_hours'][$key]) && $structure['teaching_school_hours'][$key] !== $layout,
                409, 'Die Cloudways-Stundenzeiten sind anhand des Schuljahres nicht eindeutig zuordenbar.');
            $structure['teaching_school_hours'][$key] = $layout;
        }

        $holidays = $source->table('teaching_holidays')->where('school_id', $schoolId)->where('scope', 'school')
            ->whereNull('user_id')->whereIn('schoolyear_id', array_keys($yearKeys))->get(['schoolyear_id', 'date']);
        foreach ($holidays as $holiday) {
            $year = $yearKeys[(int) $holiday->schoolyear_id];
            $window = $structure['schoolyears'][$year];
            if ($this->validDate($holiday->date) && $holiday->date >= $window['from'] && $holiday->date <= $window['until']) {
                $structure['teaching_holidays']["{$year}/{$holiday->date}"] = ['year' => $year, 'date' => $holiday->date];
            }
        }

        return $structure;
    }

    private function appendStructure(Connection $target, School $school, User $actor, array $structure): array
    {
        return $target->transaction(function () use ($target, $school, $actor, $structure): array {
            $schoolId = (int) $school->id;
            $schoolRow = $target->table('schools')->where('id', $schoolId)->lockForUpdate()->first(['id', 'deleted_at']);
            abort_unless($schoolRow && $schoolRow->deleted_at === null, 409, 'Die lokale Schule wurde archiviert.');
            $localActor = User::on($target->getName())->whereKey($actor->id)->lockForUpdate()->first();
            abort_unless($localActor && $localActor->hasRole('super_admin') && ! $localActor->isExplicitlyInactive(), 403);

            $localYears = $target->table('schoolyears')->where('school_id', $schoolId)->lockForUpdate()
                ->get(['id', 'from', 'until'])->groupBy(fn (object $year): string => $this->yearKey($year->from, $year->until));
            $added = array_fill_keys(array_keys($structure), 0);
            $targetYearIds = [];
            $timestamps = ['created_at' => now(), 'updated_at' => now()];

            foreach ($structure['schoolyears'] as $key => $year) {
                $matches = $localYears->get($key, collect());
                abort_if($matches->count() > 1, 409, 'Mehrere lokale Schuljahre haben denselben Zeitraum.');
                if ($matches->isNotEmpty()) {
                    $targetYearIds[$key] = $matches->first()->id;

                    continue;
                }

                $targetYearIds[$key] = $target->table('schoolyears')->insertGetId($year + $timestamps + [
                    'school_id' => $schoolId,
                    'name' => substr($year['from'], 0, 4).'/'.substr($year['until'], 2, 2),
                    'is_active' => false,
                ]);
                $added['schoolyears']++;
            }

            $existingHours = $target->table('teaching_school_hours')->where('school_id', $schoolId)
                ->whereIn('schoolyear_id', $targetYearIds)->lockForUpdate()->get(['schoolyear_id', 'hour'])
                ->keyBy(fn (object $hour): string => "{$hour->schoolyear_id}/{$hour->hour}");
            foreach ($structure['teaching_school_hours'] as $hour) {
                $yearId = $targetYearIds[$hour['year']];
                if ($existingHours->has("{$yearId}/{$hour['hour']}")) {
                    continue;
                }

                $target->table('teaching_school_hours')->insert($timestamps + [
                    'school_id' => $schoolId, 'schoolyear_id' => $yearId, 'hour' => $hour['hour'],
                    'from' => $hour['from'], 'until' => $hour['until'],
                ]);
                $added['teaching_school_hours']++;
            }

            $existingHolidays = $target->table('teaching_holidays')->where('school_id', $schoolId)
                ->where('scope', 'school')->whereNull('user_id')->whereIn('schoolyear_id', $targetYearIds)
                ->lockForUpdate()->get(['schoolyear_id', 'date'])
                ->keyBy(fn (object $holiday): string => "{$holiday->schoolyear_id}/{$holiday->date}");
            foreach ($structure['teaching_holidays'] as $holiday) {
                $yearId = $targetYearIds[$holiday['year']];
                if ($existingHolidays->has("{$yearId}/{$holiday['date']}")) {
                    continue;
                }

                $target->table('teaching_holidays')->insert($timestamps + [
                    'school_id' => $schoolId, 'schoolyear_id' => $yearId, 'date' => $holiday['date'], 'scope' => 'school',
                ]);
                $added['teaching_holidays']++;
            }

            return $added;
        });
    }

    private function validDate(?string $date): bool
    {
        if (! is_string($date) || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) !== 1) {
            return false;
        }

        [$year, $month, $day] = array_map(intval(...), explode('-', $date));

        return checkdate($month, $day, $year);
    }

    private function validTime(string $time): bool
    {
        return preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d:00\z/', $time) === 1;
    }

    private function yearKey(?string $from, ?string $until): string
    {
        return "{$from}/{$until}";
    }

    private function copyPlanKey(School $school, User $actor, string $plan): string
    {
        return "cloudways-school-sync-structure-plan:{$school->id}:{$actor->id}:{$plan}";
    }

    private function copyPlanDigest(array $structure): string
    {
        foreach ($structure as &$rows) {
            ksort($rows, SORT_STRING);
        }

        return hash('sha256', json_encode($structure, JSON_THROW_ON_ERROR));
    }

    private function summary(array $counts): array
    {
        return ['tables' => count(array_filter($counts)), 'rows' => array_sum($counts), 'counts' => $counts, 'files_included' => false];
    }
}
