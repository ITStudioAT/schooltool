<?php

namespace App\Console\Commands;

use App\Models\Licence;
use App\Models\LicenceModule;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;

#[Signature('schooltool:bind-licence-module {module? : Technical module key} {licence-id? : Existing licences.id}')]
#[Description('List module licence IDs or explicitly bind a previously unbound module by ID.')]
class BindLicenceModule extends Command
{
    public function handle(): int
    {
        $module = $this->argument('module');
        $licenceId = $this->argument('licence-id');

        if ($module === null && $licenceId === null) {
            $bindings = LicenceModule::query()->pluck('licence_id', 'module_key');
            $this->table(['Modul', 'Lizenz-ID'], array_map(
                fn (string $key): array => [$key, $bindings->get($key, 'nicht zugeordnet')],
                LicenceModule::KEYS,
            ));

            return self::SUCCESS;
        }

        if (! in_array($module, LicenceModule::KEYS, true) || ! is_string($licenceId)
            || ! filter_var($licenceId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
            $this->error('Gültigen Modulschlüssel und positive Lizenz-ID angeben.');

            return self::FAILURE;
        }

        $licence = Licence::query()->find((int) $licenceId);
        if (! $licence) {
            $this->error('Lizenz-ID nicht gefunden.');

            return self::FAILURE;
        }

        try {
            LicenceModule::query()->firstOrCreate(['module_key' => $module, 'licence_id' => $licence->id]);
        } catch (UniqueConstraintViolationException) {
            $this->error('Modul oder Lizenz-ID ist bereits anders zugeordnet. Die vorhandene Zuordnung bleibt unverändert.');

            return self::FAILURE;
        }

        $this->info("{$module} → Lizenz-ID {$licence->id}");

        return self::SUCCESS;
    }
}
