<?php

namespace App\Console\Commands;

use App\Models\TeachingCourseStudentEntry;
use App\Models\TeachingCourseWork;
use App\Models\User;
use App\Services\OvhProductionStorage;
use App\Services\TeachingSokratesPdf;
use App\Services\TeachingStudentFiles;
use App\Services\TeachingWorkSubmissions;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;

#[Signature('teaching:move-student-files {school : School ID} {--apply : Copy, verify and switch file references} {--manifest : Show download URLs and SHA-256 for switched references} {--remove-source=* : Journal IDs verified through their normal downloads}')]
#[Description('Dry-run or move private portal submissions and Sokrates PDFs for one school')]
class MoveLegacyTeachingSubmissions extends Command
{
    public function handle(TeachingSokratesPdf $pdfs, OvhProductionStorage $ovh): int
    {
        $school = filter_var($this->argument('school'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $apply = $this->option('apply');
        $manifest = $this->option('manifest');
        $remove = array_unique($this->option('remove-source'));
        if ($school === false || (int) $apply + (int) $manifest + (int) ($remove !== []) > 1
            || collect($remove)->contains(fn (string $id): bool => ! Str::isUuid($id))) {
            $this->error('Provide one valid school ID and choose at most one action.');

            return self::INVALID;
        }

        $moves = DB::table('teaching_student_file_moves')->where('school_id', $school);
        $disk = TeachingWorkSubmissions::writeDisk();
        if (app()->isProduction() && ($apply || $remove !== []) && $disk !== TeachingWorkSubmissions::OVH_DISK) {
            $this->error('The production write disk must be ovh_submissions.');

            return self::FAILURE;
        }
        if ($manifest) {
            foreach ($moves->orderBy('id')->cursor() as $row) {
                $this->line(json_encode($this->manifestRow($row, $pdfs), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            }

            return self::SUCCESS;
        }
        if ($remove !== []) {
            $rows = $moves->whereIn('id', $remove)->get();
            if ($rows->count() !== count($remove)) {
                $this->error('One or more journal IDs do not belong to this school.');

                return self::FAILURE;
            }
            $failed = 0;
            foreach ($rows->groupBy(fn (object $row): string => TeachingWorkSubmissions::archiveKey($row->source_disk, $row->source_path)) as $group) {
                try {
                    $this->removeSource($group->first(), $remove, $pdfs);
                } catch (Throwable) {
                    $failed++;
                }
            }
            $this->line("Source groups blocked: {$failed}.");

            return $failed === 0 ? self::SUCCESS : self::FAILURE;
        }

        $verified = 0;
        $failed = 0;
        $works = TeachingCourseWork::query()->whereRelation('teachingCourse', 'school_id', $school)
            ->whereNotNull('status->portal_submissions');
        foreach ($works->lazyById(100) as $work) {
            foreach ($work->status['portal_submissions'] ?? [] as $index => $file) {
                try {
                    $verified += (int) DB::transaction(function () use ($work, $index, $file, $school, $disk, $apply, $ovh): bool {
                        $locked = TeachingCourseWork::query()->whereRelation('teachingCourse', 'school_id', $school)
                            ->lockForUpdate()->findOrFail($work->id);
                        $status = $locked->status;
                        if (($status['portal_submissions'][$index] ?? null) !== $file) {
                            throw new RuntimeException('Submission changed during the scan.');
                        }
                        $source = TeachingWorkSubmissions::storageReferenceFor($school, $locked->id, $file);
                        $student = (int) ($file['student_id'] ?? 0);
                        $directory = TeachingStudentFiles::submissionDirectory($school, $student, $locked->id);
                        if ($source && str_starts_with($source['path'], $directory.'/') && $source['disk'] === $disk) {
                            return false;
                        }
                        if (! $source || ! Str::isUuid($file['id'] ?? '') || ! User::query()->where('school_id', $school)->whereKey($student)->exists()) {
                            throw new RuntimeException('Invalid submission reference.');
                        }
                        $move = $this->transfer($school, 'submission', $locked->id, $file['id'], $source, $directory, $disk, '', $file, $apply, $ovh);
                        if ($apply) {
                            $status['portal_submissions'][$index] = [...$file, 'storage_disk' => $disk, 'file_path' => $move['target_path'],
                                'size' => $move['size'], 'sha256' => $move['sha256']];
                            $locked->update(['status' => $status]);
                        }

                        return true;
                    });
                } catch (Throwable) {
                    $failed++;
                    $this->warn("Submission in work {$work->id} requires review.");
                }
            }
        }

        $entries = TeachingCourseStudentEntry::query()->whereRelation('teachingCourse', 'school_id', $school)
            ->whereNotNull('sokrates_pdf_path');
        foreach ($entries->lazyById(100) as $entry) {
            try {
                $verified += (int) DB::transaction(function () use ($entry, $school, $disk, $apply, $pdfs, $ovh): bool {
                    $locked = TeachingCourseStudentEntry::query()->whereRelation('teachingCourse', 'school_id', $school)
                        ->lockForUpdate()->findOrFail($entry->id);
                    $source = $pdfs->storageReference($locked);
                    if ($source && $locked->sokrates_pdf_disk === $disk) {
                        return false;
                    }
                    if (! $source || ! User::query()->where('school_id', $school)->whereKey($locked->user_id)->exists()) {
                        throw new RuntimeException('Invalid Sokrates reference.');
                    }
                    $directory = TeachingSokratesPdf::directory($school, (int) $locked->user_id, $locked->id, $locked->type);
                    $move = $this->transfer($school, 'sokrates', $locked->id, null, $source, $directory, $disk, '.pdf', [], $apply, $ovh);
                    if ($apply) {
                        $locked->forceFill(['sokrates_pdf_disk' => $disk, 'sokrates_pdf_path' => $move['target_path']])->save();
                    }

                    return true;
                });
            } catch (Throwable) {
                $failed++;
                $this->warn("Sokrates entry {$entry->id} requires review.");
            }
        }

        $this->line(($apply ? 'Switched' : 'Ready in dry run').": {$verified}. Blocked: {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function transfer(int $school, string $kind, int $record, ?string $receipt, array $source, string $directory,
        string $disk, string $suffix, array $expected, bool $apply, OvhProductionStorage $ovh): array
    {
        $id = Uuid::uuid5(Uuid::NAMESPACE_URL, json_encode([$school, $kind, $record, $receipt, $source, $disk], JSON_THROW_ON_ERROR))->toString();
        $target = ['disk' => $disk, 'path' => "{$directory}/{$id}{$suffix}"];
        ['stream' => $stream, 'size' => $size, 'sha256' => $sha] = TeachingWorkSubmissions::verifiedContents($source, $expected);
        try {
            $exists = TeachingWorkSubmissions::submissionExists($disk, $target['path']);
            if ($apply && ! $exists) {
                if ($disk === TeachingWorkSubmissions::OVH_DISK) {
                    $ovh->restoreMissingSubmission($target['path'], $stream, $size);
                } elseif (! Storage::disk($disk)->put($target['path'], $stream, ['visibility' => 'private'])) {
                    throw new RuntimeException('Destination write failed.');
                }
            }
            if ($apply || $exists) {
                $this->verify($target, $size, $sha);
            }
        } finally {
            fclose($stream);
        }
        $move = [
            'id' => $id, 'school_id' => $school, 'kind' => $kind, 'record_id' => $record, 'receipt_id' => $receipt,
            'source_disk' => $source['disk'], 'source_path' => $source['path'], 'target_disk' => $disk, 'target_path' => $target['path'],
            'size' => $size, 'sha256' => $sha,
        ];
        if ($apply) {
            DB::table('teaching_student_file_moves')->insert($move);
        }

        return $move;
    }

    private function manifestRow(object $row, TeachingSokratesPdf $pdfs, bool $lock = false): array
    {
        $url = null;
        $target = null;
        $withdrawn = false;
        if ($row->kind === 'submission') {
            $work = TeachingCourseWork::query()->whereRelation('teachingCourse', 'school_id', $row->school_id)
                ->when($lock, fn ($query) => $query->lockForUpdate())->find($row->record_id);
            $file = collect($work?->status['portal_submissions'] ?? [])->firstWhere('id', $row->receipt_id);
            if ($work && $file) {
                $target = TeachingWorkSubmissions::storageReferenceFor($row->school_id, $work->id, $file);
                $withdrawn = ! empty($file['withdrawn_at']);
                $url = route('teaching.work-submissions.download', ['course_work' => $work, 'fileId' => $row->receipt_id], false);
            }
        } else {
            $entry = TeachingCourseStudentEntry::query()->whereRelation('teachingCourse', 'school_id', $row->school_id)
                ->when($lock, fn ($query) => $query->lockForUpdate())->find($row->record_id);
            if ($entry) {
                $target = $pdfs->storageReference($entry);
                $url = route('teaching.course-student-entries.sokrates-pdf', $entry->id, false);
            }
        }
        $current = $target === ['disk' => $row->target_disk, 'path' => $row->target_path];

        return [
            'journal_id' => $row->id, 'url' => $current ? $url : null,
            'expected_http' => $current ? ($withdrawn ? 404 : 200) : null,
            'sha256' => $row->sha256, 'bytes' => (int) $row->size, 'source_removed' => $row->removed_at !== null,
        ];
    }

    private function removeSource(object $row, array $selected, TeachingSokratesPdf $pdfs): void
    {
        if (Str::startsWith($row->source_path, ['teaching/synchronisation/', 'teaching/personal_restores/'])) {
            throw new RuntimeException('Shared legacy storage requires separate reference review.');
        }
        DB::transaction(function () use ($row, $selected, $pdfs): void {
            $journal = DB::table('teaching_student_file_moves')->where('source_disk', $row->source_disk)
                ->where('source_path', $row->source_path);
            $pending = $journal->whereNull('removed_at')->orderBy('id')->lockForUpdate()->get();
            if ($pending->isEmpty()) {
                return;
            }
            foreach ($pending as $move) {
                if (! in_array($move->id, $selected, true) || $this->manifestRow($move, $pdfs, lock: true)['url'] === null) {
                    throw new RuntimeException('The source has an unattested or superseded move.');
                }
                $this->verify(['disk' => $move->target_disk, 'path' => $move->target_path], (int) $move->size, $move->sha256);
            }
            $stillReferenced = $row->kind === 'submission'
                ? TeachingCourseWork::query()->whereJsonContains('status->portal_submissions', [['file_path' => $row->source_path]])->exists()
                : TeachingCourseStudentEntry::query()->where('sokrates_pdf_path', $row->source_path)->exists();
            if ($stillReferenced) {
                throw new RuntimeException('A current reference still points to the source.');
            }
            if (TeachingWorkSubmissions::submissionExists($row->source_disk, $row->source_path)) {
                $this->verify(['disk' => $row->source_disk, 'path' => $row->source_path], (int) $row->size, $row->sha256);
                if (! Storage::disk($row->source_disk)->delete($row->source_path)
                    || TeachingWorkSubmissions::submissionExists($row->source_disk, $row->source_path)) {
                    throw new RuntimeException('Source removal could not be confirmed.');
                }
            }
            $journal->update(['removed_at' => now()]);
        });
    }

    private function verify(array $reference, int $size, string $sha): void
    {
        ['stream' => $stream] = TeachingWorkSubmissions::verifiedContents($reference, ['size' => $size, 'sha256' => $sha]);
        fclose($stream);
    }
}
