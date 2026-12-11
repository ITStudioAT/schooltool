<?php

namespace App\Services;

use App\Models\Schoolyear;
use App\Models\User;
use App\Support\SchoolyearDeletion;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class SchoolyearDeletionService
{
    public function __construct(
        private readonly ProfileSecurityConfirmation $confirmation,
        private readonly UserService $accounts,
    ) {}

    public function preview(array $context): array
    {
        $plan = $this->plan(DB::connection(), $context);

        return [
            'years' => array_column($plan, 'summary'),
            'preview' => $this->digest($plan),
        ];
    }

    public function remove(Request $request, User $actor, array $context): void
    {
        $connection = DB::connection();
        $connection->transaction(function () use ($connection, $request, $actor, $context): void {
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            SchoolyearDeletion::authorize($actor);
            abort_unless((int) $actor->school_id === $context['school_id'], 404);
            $plan = $this->plan($connection, $context, lock: true);
            abort_unless(hash_equals($this->digest($plan), $context['preview']), 409,
                'Die Auswahl oder ihre Abhängigkeiten wurden geändert. Laden Sie die Vorschau erneut.');
            foreach ($plan as $entry) {
                abort_if($entry['summary']['blocked'] !== null, 409, 'Mindestens ein Schuljahr wird noch verwendet.');
            }

            $this->confirmation->assertConfirmed($request, $actor, ProfileSecurityConfirmation::SCHOOLYEAR_DELETE,
                consume: true, context: $context);
            foreach ($plan as $entry) {
                $year = $entry['year'];
                $this->accounts->recordSecurityEvent($actor, 'schoolyear_deleted', $year->id, $entry['snapshot'],
                    ['deleted' => true, 'selection' => $context['ids']], $context['school_id']);
                $year->delete();
            }
        });
    }

    private function plan(Connection $connection, array $context, bool $lock = false): array
    {
        $years = Schoolyear::query()->where('school_id', $context['school_id'])->whereIn('id', $context['ids'])
            ->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get();
        abort_unless($years->count() === count($context['ids']), 404);
        $references = $this->references($connection);
        $today = now()->toDateString();

        return $years->map(function (Schoolyear $year) use ($connection, $references, $today, $lock): array {
            $reason = $this->blocker($connection, $year, $references, $today, $lock);

            return [
                'year' => $year,
                'snapshot' => $year->getRawOriginal(),
                'summary' => [
                    'id' => $year->id, 'name' => $year->name, 'from' => $year->from, 'until' => $year->until, 'blocked' => $reason,
                ],
            ];
        })->all();
    }

    private function blocker(Connection $connection, Schoolyear $year, array $references, string $today, bool $lock): ?string
    {
        if ($year->is_active || ($year->from && $year->until && $year->from <= $today && $year->until >= $today)) {
            return 'Dieses Schuljahr ist aktiv oder umfasst den heutigen Tag.';
        }

        foreach ($references as [$table, $column, $json]) {
            $query = $connection->table($table);
            if ($json) {
                $query->where('school_id', $year->school_id)->whereJsonContainsKey("{$column}->{$year->id}");
            } else {
                $query->where($column, $year->id);
            }
            if ($query->when($lock, fn ($query) => $query->lockForUpdate())->first([$column])) {
                return match ($table) {
                    'school_tools' => 'Dieses Schuljahr ist schulweit ausgewählt.',
                    'users' => 'Dieses Schuljahr ist in mindestens einem Konto ausgewählt oder gespeichert.',
                    default => 'Für dieses Schuljahr sind noch Daten gespeichert.',
                };
            }
        }

        return null;
    }

    /** @return list<array{string, string, bool}> */
    private function references(Connection $connection): array
    {
        $schema = $connection->getSchemaBuilder();
        $found = [];
        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $database = $connection->getDatabaseName();
            $rows = $connection->select(
                "SELECT c.TABLE_NAME, c.COLUMN_NAME FROM information_schema.COLUMNS c
                    INNER JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME
                    WHERE c.TABLE_SCHEMA = ? AND t.TABLE_TYPE = 'BASE TABLE'
                    AND (c.COLUMN_NAME REGEXP '(^|_)schoolyear_id$' OR (c.TABLE_NAME = 'users' AND c.COLUMN_NAME REGEXP '_by_schoolyear$'))
                UNION SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
                    WHERE TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME = 'schoolyears' AND REFERENCED_COLUMN_NAME = 'id'
                ORDER BY TABLE_NAME, COLUMN_NAME",
                [$database, $database],
            );
            foreach ($rows as $row) {
                $found[] = [$row->TABLE_NAME, $row->COLUMN_NAME, str_ends_with($row->COLUMN_NAME, '_by_schoolyear')];
            }

            return $found;
        }

        foreach ($schema->getTables() as $table) {
            $name = $table['name'];
            foreach ($schema->getColumnListing($name) as $column) {
                $json = $name === 'users' && str_ends_with($column, '_by_schoolyear');
                if ($json || preg_match('/(^|_)schoolyear_id$/', $column)) {
                    $found[$name.'.'.$column] = [$name, $column, $json];
                }
            }
            foreach ($schema->getForeignKeys($name) as $foreignKey) {
                if ($foreignKey['foreign_table'] === 'schoolyears' && $foreignKey['foreign_columns'] === ['id']) {
                    $column = $foreignKey['columns'][0];
                    $found[$name.'.'.$column] = [$name, $column, false];
                }
            }
        }

        return array_values($found);
    }

    private function digest(array $plan): string
    {
        $state = array_map(fn (array $entry): array => [$entry['snapshot'], $entry['summary']['blocked']], $plan);

        return hash_hmac('sha256', json_encode($state, JSON_THROW_ON_ERROR), Crypt::getKey());
    }
}
