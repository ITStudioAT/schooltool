<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $legacyNames = [
            'Anmeldetool' => ['Anmeldetool', 'Anmelde-Tool'],
            'Lehrertool' => ['Lehrertool', 'Unterrichts-Tool'],
            'Materialientool' => ['Materialientool', 'Materialien-Tool'],
            'Restaurant' => ['Restaurant', 'Restaurant-Tool'],
            'ABA' => ['ABA'],
            'StudentsTimetables' => ['StudentsTimetables', 'SEPP'],
        ];

        DB::transaction(function () use ($legacyNames): void {
            $boundIds = DB::table('licence_modules')->pluck('licence_id', 'module_key');
            $licences = DB::table('licences')->get(['id', 'name', 'licence_model'])->map(function (object $licence): object {
                $model = json_decode($licence->licence_model ?? 'null', true);
                $licence->legacy_key = $model['tool_key'] ?? null;

                return $licence;
            });

            foreach ($legacyNames as $module => $names) {
                if ($boundIds->has($module)) {
                    continue;
                }

                $matches = $licences->filter(fn (object $licence): bool => $licence->legacy_key === $module);
                if ($matches->isEmpty()) {
                    foreach ($names as $name) {
                        $matches = $licences->filter(fn (object $licence): bool => $licence->legacy_key === null
                            && strcasecmp((string) $licence->name, $name) === 0);
                        if ($matches->isNotEmpty()) {
                            break;
                        }
                    }
                }

                if ($matches->count() > 1 || ($matches->count() === 1 && $boundIds->contains($matches->first()->id))) {
                    Log::warning('Uneindeutige Alt-Lizenzzuordnung; explizite Zuordnung per Lizenz-ID erforderlich.', ['module' => $module]);

                    continue;
                }

                if ($matches->count() === 1) {
                    $licenceId = $matches->first()->id;
                    DB::table('licence_modules')->insert(['module_key' => $module, 'licence_id' => $licenceId]);
                    $boundIds->put($module, $licenceId);
                }
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Keep explicit bindings when rolling back only the backfill. The schema migration owns the table.
    }
};
