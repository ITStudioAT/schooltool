<?php

namespace App\Services\MaterialsV2;

use App\Models\MaterialV2Attachment;
use App\Models\MaterialV2Cluster;
use App\Models\MaterialV2Item;
use App\Models\MaterialV2TagSuggestion;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class MaterialV2CloudCopy
{
    public function __construct(private MaterialV2CloudSource $source, private MaterialV2CategoryService $categories) {}

    public function availableFor(User $actor): bool
    {
        if (! app()->environment('local') || ! $this->source->available()
            || ! $actor->hasRole('super_admin') || $actor->isImpersonated()) {
            return false;
        }

        $database = DB::connection()->getConfig();

        return $database['driver'] === 'mysql' && in_array($database['host'], ['127.0.0.1', 'localhost', '::1'], true)
            && empty($database['read']) && empty($database['write']) && empty($database['url'])
            && empty($database['unix_socket']) && empty($database['prefix'])
            && config('filesystems.disks.local.driver') === 'local';
    }

    public function preview(User $actor): array
    {
        $materials = $this->source->read($actor)['materials'];
        $existing = MaterialV2Item::query()->where('school_id', $actor->school_id)->where('user_id', $actor->id)
            ->whereIn('title', array_column($materials, 'title'))->pluck('title')->map(Str::lower(...))->flip();
        $token = Str::random(64);
        $saved = Cache::store('file')->put('materials-v2-cloud-copy:'.$token, [
            'scope' => $this->scope($actor),
            'fingerprints' => array_column($materials, 'fingerprint', 'id'),
            'bytes' => array_column($materials, 'bytes', 'id'),
        ], now()->addMinutes(15));
        if (! $saved) {
            throw new RuntimeException('Die Vorschau konnte lokal nicht gespeichert werden.');
        }

        return ['token' => $token, 'max_bytes' => MaterialV2CloudSource::MAX_BYTES,
            'materials' => array_map(fn (array $material): array => [
                ...Arr::except($material, ['fingerprint']), 'same_title' => $existing->has(Str::lower($material['title'])),
            ], $materials)];
    }

    /** @param list<int> $selected */
    public function apply(User $actor, string $token, array $selected): array
    {
        $cache = Cache::store('file');
        $key = 'materials-v2-cloud-copy:'.$token;
        $lock = $cache->lock('materials-v2-cloud-copy:actor:'.$actor->id, 180);
        if (! $lock->get()) {
            throw new RuntimeException('Für dieses Konto läuft bereits eine Übernahme.');
        }

        try {
            $preview = $cache->get($key);
            $selection = array_fill_keys($selected, true);
            if (($preview['scope'] ?? null) !== $this->scope($actor)
                || array_diff_key($selection, $preview['fingerprints']) !== []) {
                throw new RuntimeException('Diese Auswahl gehört zu keiner gültigen Vorschau. Lade sie erneut.');
            }
            if (array_sum(array_intersect_key($preview['bytes'], $selection)) > MaterialV2CloudSource::MAX_BYTES) {
                throw new RuntimeException('Die Auswahl enthält mehr als 64 MiB Anhänge. Teile sie in kleinere Übernahmen auf.');
            }

            $snapshot = $this->source->read($actor, $selected);
            $fingerprints = [];
            foreach ($snapshot['materials'] as $material) {
                $fingerprints[$material['item']['id']] = hash('sha256', json_encode($material, JSON_THROW_ON_ERROR));
            }
            $expected = array_intersect_key($preview['fingerprints'], $selection);
            ksort($expected);
            ksort($fingerprints);
            if ($fingerprints !== $expected || ! $cache->forget($key)) {
                throw new RuntimeException('Der LIVE-Bestand oder die Vorschau hat sich geändert. Lade die Vorschau erneut.');
            }

            return $this->writeCopies($actor, $snapshot);
        } finally {
            $lock->release();
        }
    }

    private function scope(User $actor): array
    {
        return ['actor' => $actor->id, 'school' => $actor->school_id, 'email_hash' => hash('sha256', Str::lower($actor->email))];
    }

    private function writeCopies(User $actor, array $snapshot): array
    {
        $disk = Storage::disk('local');
        $paths = [];
        try {
            return DB::transaction(function () use ($actor, $snapshot, $disk, &$paths): array {
                $owner = ['school_id' => $actor->school_id, 'user_id' => $actor->id];
                $itemColumns = array_diff([...(new MaterialV2Item)->getFillable(), 'created_at', 'updated_at'],
                    ['school_id', 'user_id', 'material_v2_cluster_id']);
                $attachmentColumns = array_diff([...(new MaterialV2Attachment)->getFillable(), 'created_at', 'updated_at'],
                    ['material_v2_item_id', 'disk', 'path']);
                $suggestionColumns = array_diff([...(new MaterialV2TagSuggestion)->getFillable(), 'created_at', 'updated_at'],
                    ['material_v2_item_id', 'material_v2_attachment_id']);
                $copied = 0;
                foreach ($snapshot['materials'] as $material) {
                    $attributes = Arr::only($material['item'], $itemColumns);
                    $sourceCategory = $this->categories->customCategory((new MaterialV2Item)->newFromBuilder($attributes));
                    if (filled($sourceCategory)) {
                        $attributes['category'] = $this->categories->create($actor, $sourceCategory)->name;
                    }
                    $cluster = $material['cluster'];
                    $clusterId = $cluster ? MaterialV2Cluster::query()->firstOrCreate(
                        $owner + ['normalized_name' => $cluster['normalized_name']], ['name' => $cluster['name']],
                    )->id : null;
                    $localOwner = $owner + ['material_v2_cluster_id' => $clusterId];
                    $candidates = MaterialV2Item::query()->where($localOwner)
                        ->where('title', $attributes['title'])->where('created_at', $attributes['created_at'] ?? null)
                        ->with('attachments.automaticTagSuggestions')->get();
                    if ($candidates->contains(fn (MaterialV2Item $candidate): bool => $this->matchesAttributes($candidate, $attributes)
                        && $this->matchesAttachments($candidate, $material['attachments'], $snapshot['files'], $disk, $attachmentColumns, $suggestionColumns))) {
                        continue;
                    }

                    $itemId = DB::table('material_v2_items')->insertGetId($localOwner + $attributes);
                    $copied++;

                    foreach ($material['attachments'] as $attachment) {
                        $file = $snapshot['files'][$attachment['disk'].':'.$attachment['path']] ?? null;
                        $contents = $file ? base64_decode($file['content'], true) : false;
                        if ($contents === false || strlen($contents) !== (int) $attachment['size_bytes']
                            || ! hash_equals($file['sha256'], hash('sha256', $contents))) {
                            throw new RuntimeException('Eine Anlage ist unvollständig oder ihre Prüfsumme stimmt nicht.');
                        }
                        $extension = pathinfo($attachment['path'], PATHINFO_EXTENSION);
                        $filename = Str::uuid().(ctype_alnum($extension) ? '.'.$extension : '');
                        $path = "materials-v2/{$actor->school_id}/{$actor->id}/{$itemId}/{$filename}";
                        $paths[] = $path;
                        if (! $disk->put($path, $contents) || ! hash_equals($file['sha256'], (string) hash_file('sha256', $disk->path($path)))) {
                            throw new RuntimeException('Eine Anlage konnte lokal nicht vollständig gespeichert werden.');
                        }
                        $attachmentId = DB::table('material_v2_attachments')->insertGetId([
                            'material_v2_item_id' => $itemId, 'disk' => 'local', 'path' => $path,
                        ] + Arr::only($attachment, $attachmentColumns));
                        foreach ($attachment['suggestions'] as $suggestion) {
                            DB::table('material_v2_tag_suggestions')->insert([
                                'material_v2_item_id' => $itemId, 'material_v2_attachment_id' => $attachmentId,
                            ] + Arr::only($suggestion, $suggestionColumns));
                        }
                    }
                }

                return ['materials' => $copied, 'attachments' => count($paths)];
            });
        } catch (Throwable $exception) {
            $disk->delete($paths);
            throw $exception;
        }
    }

    private function matchesAttributes(Model $candidate, array $attributes): bool
    {
        foreach ($attributes as $column => $value) {
            if ($candidate->getRawOriginal($column) !== $value) {
                return false;
            }
        }

        return true;
    }

    private function matchesAttachments(
        MaterialV2Item $candidate,
        array $attachments,
        array $files,
        FilesystemAdapter $disk,
        array $attachmentColumns,
        array $suggestionColumns,
    ): bool {
        if ($candidate->attachments->count() !== count($attachments)) {
            return false;
        }

        $localAttachments = $candidate->attachments->sortBy('id')->values();
        foreach ($attachments as $index => $attachment) {
            $localAttachment = $localAttachments[$index];
            $expectedHash = $files[$attachment['disk'].':'.$attachment['path']]['sha256'] ?? null;
            if ($localAttachment->disk !== 'local' || ! $expectedHash || ! $disk->exists($localAttachment->path)
                || ! $this->matchesAttributes($localAttachment, Arr::only($attachment, $attachmentColumns))
                || hash_file('sha256', $disk->path($localAttachment->path)) !== $expectedHash
                || $localAttachment->automaticTagSuggestions->count() !== count($attachment['suggestions'])) {
                return false;
            }

            $localSuggestions = $localAttachment->automaticTagSuggestions->sortBy('id')->values();
            foreach ($attachment['suggestions'] as $suggestionIndex => $suggestion) {
                if (! $this->matchesAttributes($localSuggestions[$suggestionIndex], Arr::only($suggestion, $suggestionColumns))) {
                    return false;
                }
            }
        }

        return true;
    }
}
