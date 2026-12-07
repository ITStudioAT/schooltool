<?php

use App\Models\User;
use App\Services\LiveExportDatabaseGuard;
use App\Services\TeachingSynchronisationFiles;
use Illuminate\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Encryption\EncryptionServiceProvider;
use Illuminate\Support\Facades\Facade;

$stage = 'bootstrap';
try {
    $request = json_decode(base64_decode('__MATERIALS_REQUEST__', true), true, 512, JSON_THROW_ON_ERROR);
    require getcwd().'/vendor/autoload.php';
    $app = require getcwd().'/bootstrap/app.php';
    $configPath = getcwd().'/bootstrap/cache/config.php';
    if (! is_file($configPath) || is_link($configPath) || realpath($configPath) !== $configPath) {
        throw new RuntimeException;
    }
    $configuration = require $configPath;
    $app->instance('config', new Repository($configuration));
    $app->instance('env', $configuration['app']['env']);
    $app->instance('db.factory', new ConnectionFactory($app));
    Facade::setFacadeApplication($app);
    if (! $app->environment('production')) {
        throw new RuntimeException;
    }

    $snapshot = $app->make(LiveExportDatabaseGuard::class)->withMainReadOnlyConnection(function (Connection $connection) use ($request, $configuration, $app, &$stage): array {
        $stage = 'account';
        $schoolId = (int) $request['school']['id'];
        $school = $connection->table('schools')->where('id', $schoolId)->first(['id', 'short_name', 'long_name']);
        if (! $school || (array) $school !== $request['school']) {
            throw new RuntimeException;
        }
        $accounts = $connection->table('users')->where('school_id', $schoolId)->where('email', $request['email'])
            ->where('is_active', true)->limit(2)->get(['id', 'email']);
        if ($accounts->count() !== 1 || strcasecmp(trim($accounts[0]->email), trim($request['email'])) !== 0) {
            throw new RuntimeException;
        }
        $userId = (int) $accounts[0]->id;
        if (! $connection->table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_id', $userId)->where('model_has_roles.model_type', (new User)->getMorphClass())
            ->where('roles.name', 'super_admin')->where('roles.guard_name', 'web')->exists()) {
            throw new RuntimeException;
        }

        $stage = 'materials';
        $selected = $request['selected'];
        $items = $connection->table('material_v2_items')->where('school_id', $schoolId)->where('user_id', $userId)
            ->whereNull('deleted_at')->when($selected, fn ($query) => $query->whereIn('id', $selected))
            ->orderBy('id')->get()->map(fn ($row): array => (array) $row)->keyBy('id');
        $attachments = $connection->table('material_v2_attachments')->whereIn('material_v2_item_id', $items->keys()->all())
            ->whereNull('deleted_at')->orderBy('id')->get()->map(fn ($row): array => (array) $row);
        $clusters = $connection->table('material_v2_clusters')->where('school_id', $schoolId)->where('user_id', $userId)
            ->whereIn('id', $items->pluck('material_v2_cluster_id')->filter()->unique()->all())->get(['id', 'name', 'normalized_name'])->keyBy('id');
        $attachmentsByItem = $attachments->groupBy('material_v2_item_id');
        $suggestions = $connection->table('material_v2_tag_suggestions')->whereIn('material_v2_attachment_id', $attachments->pluck('id')->all())
            ->orderBy('id')->get()->map(fn ($row): array => (array) $row)->groupBy('material_v2_attachment_id');
        $materials = $items->map(fn (array $item): array => [
            'item' => $item,
            'cluster' => isset($clusters[$item['material_v2_cluster_id']]) ? (array) $clusters[$item['material_v2_cluster_id']] : null,
            'attachments' => $attachmentsByItem->get($item['id'], collect())->map(fn (array $file): array => [
                ...$file, 'suggestions' => $suggestions->get($file['id'], collect())->all(),
            ])->all(),
        ])->all();

        if (! $selected) {
            return ['materials' => array_map(fn (array $material): array => [
                'id' => $material['item']['id'], 'title' => $material['item']['title'],
                'category' => $material['item']['category'] ?: $material['item']['system_category'],
                'attachments' => count($material['attachments']),
                'bytes' => array_sum(array_column($material['attachments'], 'size_bytes')),
                'fingerprint' => hash('sha256', json_encode($material, JSON_THROW_ON_ERROR)),
            ], array_values($materials))];
        }

        $stage = 'files';
        if ($attachments->sum('size_bytes') > $request['max_bytes']) {
            throw new RuntimeException;
        }
        $references = $attachments->map(function (array $attachment) use ($items): array {
            $item = $items[$attachment['material_v2_item_id']];
            $directory = "materials-v2/{$item['school_id']}/{$item['user_id']}/{$item['id']}/";
            if (! in_array($attachment['disk'], ['local', 's3'], true) || ! str_starts_with($attachment['path'], $directory)) {
                throw new RuntimeException;
            }

            return ['storage_disk' => $attachment['disk'], 'file_path' => $attachment['path']];
        })->all();
        // The private OVH disk decrypts its credentials on the application server.
        (new EncryptionServiceProvider($app))->register();
        $files = (new TeachingSynchronisationFiles)->capture(['materials_v2' => $references], $configuration['filesystems'], true);
        if (array_sum(array_column($files, 'size')) > $request['max_bytes']) {
            throw new RuntimeException;
        }

        return ['materials' => array_values($materials), 'files' => $files];
    });
    echo json_encode($snapshot, JSON_THROW_ON_ERROR);
} catch (Throwable) {
    fwrite(STDERR, "Materials read-only export failed at {$stage}.\n");
    exit(1);
}
