<?php

// Executed in memory through the existing, host-verified MAIN SSH connection.
// Static, non-generic Register export: fixed tables, fixed shared columns, school-scoped rows only.

use App\Models\User;
use App\Services\LiveExportDatabaseGuard;
use Illuminate\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Support\Facades\Facade;

ini_set('display_errors', '0');
ini_set('log_errors', '0');
$stage = 'bootstrap';
try {
    $request = json_decode(base64_decode('__REGISTER_REQUEST__', true), true, 512, JSON_THROW_ON_ERROR);
    if (! is_array($request) || array_keys($request) !== ['school']
        || ! is_array($request['school']) || array_keys($request['school']) !== ['id', 'short_name', 'long_name']
        || ! is_int($request['school']['id']) || $request['school']['id'] <= 0
        || ! is_string($request['school']['short_name']) || ! is_string($request['school']['long_name'])) {
        throw new RuntimeException('Invalid school request.');
    }

    require getcwd().'/vendor/autoload.php';
    $app = require getcwd().'/bootstrap/app.php';
    $configurationPath = getcwd().'/bootstrap/cache/config.php';
    if (! is_file($configurationPath) || is_link($configurationPath) || realpath($configurationPath) !== $configurationPath) {
        throw new RuntimeException('A canonical existing live configuration cache is required.');
    }
    $configuration = require $configurationPath;
    $app->instance('config', new Repository($configuration));
    $app->instance('env', $configuration['app']['env']);
    $app->instance('db.factory', new ConnectionFactory($app));
    Facade::setFacadeApplication($app);
    // Do not boot application providers or filesystem adapters: neither may create live caches, logs or directories.
    if (! $app->environment('production') || filter_var(env('SCHOOLTOOL_PREVIEW_INSTANCE', false), FILTER_VALIDATE_BOOLEAN)) {
        throw new RuntimeException('The source must be MAIN production.');
    }

    $domainTables = ['registers', 'register_dates', 'register_date_bookings'];
    $baseTables = [...$domainTables, 'schools', 'schoolyears', 'school_tools', 'users', 'roles', 'model_has_roles'];
    $userColumns = ['id', 'school_id', 'register_id', 'email', 'first_name', 'last_name', 'phone', 'is_active'];
    $settingColumns = ['register_visible_admin', 'register_visible_user', 'register_user_comming_soon'];

    $stage = 'read_only_connection';
    $snapshot = $app->make(LiveExportDatabaseGuard::class)->withMainReadOnlyConnection(function (Connection $connection) use ($request, $domainTables, $baseTables, $userColumns, $settingColumns, &$stage): array {
        $stage = 'schema';
        $schemaTable = $connection->table('information_schema.TABLES')
            ->where('TABLE_SCHEMA', $connection->getDatabaseName())
            ->whereIn('TABLE_NAME', $baseTables)
            ->get(['TABLE_NAME', 'TABLE_TYPE', 'ENGINE']);
        $foundTables = $schemaTable->pluck('TABLE_NAME')->all();
        sort($foundTables, SORT_STRING);
        $expectedTables = $baseTables;
        sort($expectedTables, SORT_STRING);
        if ($foundTables !== $expectedTables) {
            throw new RuntimeException('Required InnoDB base tables are missing or duplicated.');
        }
        foreach ($schemaTable as $tableMeta) {
            if ($tableMeta->TABLE_TYPE !== 'BASE TABLE' || strcasecmp((string) $tableMeta->ENGINE, 'InnoDB') !== 0) {
                throw new RuntimeException('The scoped source must consist of InnoDB base tables.');
            }
        }

        $columns = [];
        foreach ($domainTables as $table) {
            $columnRows = $connection->table('information_schema.COLUMNS')
                ->where('TABLE_SCHEMA', $connection->getDatabaseName())
                ->where('TABLE_NAME', $table)
                ->orderBy('ORDINAL_POSITION')
                ->get(['COLUMN_NAME', 'EXTRA', 'GENERATION_EXPRESSION']);
            $names = [];
            foreach ($columnRows as $columnRow) {
                $name = (string) $columnRow->COLUMN_NAME;
                if (preg_match('/\A[a-zA-Z0-9_]+\z/', $name) !== 1
                    || preg_match('/\b(?:VIRTUAL|STORED|PERSISTENT) GENERATED\b/i', (string) $columnRow->EXTRA) === 1
                    || ($columnRow->GENERATION_EXPRESSION !== null && $columnRow->GENERATION_EXPRESSION !== '')) {
                    throw new RuntimeException('Generated or unsupported columns are not permitted.');
                }
                $names[] = $name;
            }
            sort($names, SORT_STRING);
            if (! in_array('id', $names, true) || ! in_array('school_id', $names, true)) {
                throw new RuntimeException('Required school and id columns are missing.');
            }
            $columns[$table] = $names;
        }

        $stage = 'school_identity';
        $schoolId = $request['school']['id'];
        $schoolRow = $connection->table('schools')->where('id', $schoolId)->first(['id', 'short_name', 'long_name']);
        if (! $schoolRow || $schoolRow->short_name === null || $schoolRow->long_name === null) {
            throw new RuntimeException('The source school is missing.');
        }
        $school = [
            'id' => (int) $schoolRow->id,
            'short_name' => (string) $schoolRow->short_name,
            'long_name' => (string) $schoolRow->long_name,
        ];
        if ($school !== $request['school']) {
            throw new RuntimeException('The source school identity differs.');
        }

        $stage = 'register_rows';
        $rowsByTable = [];
        foreach ($domainTables as $table) {
            $rows = $connection->table($table)
                ->where('school_id', $schoolId)
                ->orderBy('id')
                ->get($columns[$table])
                ->map(static function (object $row): array {
                    $data = (array) $row;
                    ksort($data, SORT_STRING);

                    return $data;
                })->all();
            usort($rows, static fn (array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);
            $rowsByTable[$table] = $rows;
        }

        $stage = 'register_integrity';
        $registerIds = array_map('intval', array_column($rowsByTable['registers'], 'id'));
        $dateIds = array_map('intval', array_column($rowsByTable['register_dates'], 'id'));
        $registerLookup = array_fill_keys($registerIds, true);
        $dateLookup = array_fill_keys($dateIds, true);

        // Internal references must stay inside the school's exported graph (in-memory check only).
        foreach ($rowsByTable['register_dates'] as $dateRow) {
            if (! isset($registerLookup[(int) $dateRow['register_id']])) {
                throw new RuntimeException('A register date references a foreign register.');
            }
        }
        foreach ($rowsByTable['register_date_bookings'] as $bookingRow) {
            if (! isset($registerLookup[(int) $bookingRow['register_id']])
                || ! isset($dateLookup[(int) $bookingRow['register_date_id']])) {
                throw new RuntimeException('A booking references a foreign register or date.');
            }
        }

        // Foreign school rows must never point into the exported registers or dates; existence checks only, no foreign contents.
        if ($registerIds !== []) {
            $foreignDate = $connection->table('register_dates')
                ->where('school_id', '!=', $schoolId)
                ->whereIn('register_id', $registerIds)
                ->exists();
            $foreignBookingByRegister = $connection->table('register_date_bookings')
                ->where('school_id', '!=', $schoolId)
                ->whereIn('register_id', $registerIds)
                ->exists();
            if ($foreignDate || $foreignBookingByRegister) {
                throw new RuntimeException('A foreign school row references exported registers.');
            }
        }
        if ($dateIds !== []) {
            $foreignBookingByDate = $connection->table('register_date_bookings')
                ->where('school_id', '!=', $schoolId)
                ->whereIn('register_date_id', $dateIds)
                ->exists();
            if ($foreignBookingByDate) {
                throw new RuntimeException('A foreign school booking references exported dates.');
            }
        }

        $stage = 'schoolyears';
        $yearIds = [];
        foreach ($domainTables as $table) {
            foreach ($rowsByTable[$table] as $row) {
                if ((int) $row['schoolyear_id'] > 0) {
                    $yearIds[(int) $row['schoolyear_id']] = true;
                }
            }
        }
        $yearIdList = array_map('intval', array_keys($yearIds));
        sort($yearIdList, SORT_NUMERIC);
        $schoolyears = [];
        if ($yearIdList !== []) {
            $schoolyears = $connection->table('schoolyears')
                ->where('school_id', $schoolId)
                ->whereIn('id', $yearIdList)
                ->orderBy('id')
                ->get(['id', 'school_id', 'name', 'from', 'until', 'sem_2_start'])
                ->map(static fn (object $row): array => [
                    'id' => (int) $row->id,
                    'school_id' => (int) $row->school_id,
                    'name' => $row->name,
                    'from' => $row->from,
                    'until' => $row->until,
                    'sem_2_start' => $row->sem_2_start,
                ])->all();
            $foundYearIds = array_map('intval', array_column($schoolyears, 'id'));
            sort($foundYearIds, SORT_NUMERIC);
            if ($foundYearIds !== $yearIdList) {
                throw new RuntimeException('Referenced schoolyears do not belong to the source school.');
            }
        }

        $stage = 'users';
        $roleRows = $connection->table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->join('users', 'users.id', '=', 'model_has_roles.model_id')
            ->where('users.school_id', $schoolId)
            ->where('model_has_roles.model_type', User::class)
            ->where('roles.name', 'register_user')
            ->where('roles.guard_name', 'web')
            ->get(['model_has_roles.model_id']);
        $registerUserIds = [];
        foreach ($roleRows as $roleRow) {
            $id = (int) $roleRow->model_id;
            if ($id > 0) {
                $registerUserIds[$id] = true;
            }
        }

        $candidateIds = $registerUserIds;
        foreach ($rowsByTable['register_date_bookings'] as $bookingRow) {
            $id = (int) $bookingRow['user_id'];
            if ($id > 0) {
                $candidateIds[$id] = true;
            }
        }
        $candidateIdList = array_map('intval', array_keys($candidateIds));
        sort($candidateIdList, SORT_NUMERIC);

        $users = [];
        foreach (array_chunk($candidateIdList, 1000) as $chunk) {
            if ($chunk === []) {
                continue;
            }
            $chunkUsers = $connection->table('users')
                ->where('school_id', $schoolId)
                ->whereIn('id', $chunk)
                ->orderBy('id')
                ->get($userColumns);
            foreach ($chunkUsers as $row) {
                $id = (int) $row->id;
                $users[] = [
                    'id' => $id,
                    'school_id' => (int) $row->school_id,
                    'register_id' => $row->register_id === null ? null : (int) $row->register_id,
                    'email' => $row->email,
                    'first_name' => $row->first_name,
                    'last_name' => $row->last_name,
                    'phone' => $row->phone,
                    'is_active' => $row->is_active === null ? null : (bool) $row->is_active,
                    'register_user' => isset($registerUserIds[$id]),
                ];
            }
        }
        usort($users, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        $stage = 'settings';
        // Select only these three columns in SQL; never read register_user_test_mode or other school_tools columns.
        $settingsRow = $connection->table('school_tools')->where('school_id', $schoolId)->first($settingColumns);
        $settings = [];
        foreach ($settingColumns as $column) {
            $settings[$column] = $settingsRow !== null && $settingsRow->{$column} !== null ? (bool) $settingsRow->{$column} : null;
        }

        return [
            'school' => $school,
            'tables' => [
                'registers' => $rowsByTable['registers'],
                'register_dates' => $rowsByTable['register_dates'],
                'register_date_bookings' => $rowsByTable['register_date_bookings'],
            ],
            'columns' => [
                'registers' => $columns['registers'],
                'register_dates' => $columns['register_dates'],
                'register_date_bookings' => $columns['register_date_bookings'],
            ],
            'schoolyears' => $schoolyears,
            'users' => $users,
            'settings' => $settings,
        ];
    });
    $stage = 'encoding';
    $json = json_encode($snapshot, JSON_THROW_ON_ERROR);
    if (strlen($json) > 16 * 1024 * 1024) {
        throw new RuntimeException('The register snapshot exceeds the bounded transfer size.');
    }
    echo $json;
} catch (Throwable) {
    file_put_contents('php://stderr', "Register read-only export failed at {$stage}; no data was imported.\n");
    exit(1);
}
