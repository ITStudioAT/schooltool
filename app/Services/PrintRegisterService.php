<?php

namespace App\Services;

use App\Models\Register;
use App\Models\User;
use App\Notifications\StandardEmail;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use Spatie\LaravelPdf\Enums\Format;
use Spatie\LaravelPdf\Facades\Pdf;
use Spatie\SimpleExcel\SimpleExcelWriter;
use Throwable;

class PrintRegisterService
{
    /** @param Closure(Register): string $render */
    public function sendExport(int $userId, int $registerId, Closure $render, string $label): void
    {
        $user = User::query()->findOrFail($userId);
        $register = $this->authorizeExport($user, $registerId);
        $path = $render($register);

        try {
            $recipient = User::query()->findOrFail($userId);
            $this->authorizeExport($recipient, $registerId);
            abort_unless($recipient->email === $user->email
                && $recipient->school_id === $user->school_id
                && $recipient->auth_session_version === $user->auth_session_version, 403);

            $school = $recipient->selectedSchool;
            Notification::route('mail', EmailAliasResolver::resolveConfigured($recipient->email))
                ->notifyNow(new StandardEmail([
                    'from_address' => config('schooltool.noreply_email'),
                    'from_name' => $school->long_name,
                    'logo' => asset('/storage/images/'.$school->logo),
                    'subject' => $register->name.': '.$label,
                    'markdown' => 'mails.admin.sendPrint',
                    'register_export_authorized_at_send' => true,
                ], [$path]));
        } finally {
            $this->removeExport($path);
        }
    }

    private function authorizeExport(User $user, int $registerId): Register
    {
        abort_if($user->isExplicitlyInactive(), 403);

        return app(RegisterService::class)->findViewableBy($user, $registerId);
    }

    /** @param Closure(string): void $write */
    private function writeExport(string $directory, string $filename, Closure $write): string
    {
        $folder = storage_path('app/private/'.$directory.'/'.Str::uuid());
        File::makeDirectory($folder, 0700, true);
        $path = $folder.DIRECTORY_SEPARATOR.$filename;

        try {
            $write($path);
        } catch (Throwable $exception) {
            $this->removeExport($path);

            throw $exception;
        }

        return $path;
    }

    private function removeExport(string $path): void
    {
        File::delete($path);
        @rmdir(dirname($path));
    }

    /** @param array<string, mixed> $values */
    private function textSafeRow(array $values): Row
    {
        return new Row(array_map(
            static fn (mixed $value): Cell => is_string($value) ? new StringCell($value, null) : Cell::fromValue($value),
            array_values($values),
        ));
    }

    public function printSupervisor(Register $register): string
    {
        $filename = Str::slug($register->name, '_').'_'.now()->format('Ymd_His').'_betreuer.pdf';

        $bookings = $register->bookings()
            ->with([
                'user:id,last_name,first_name,email,phone',
                'registerDate:id,register_id,date,from,to,supervisor',
            ])
            ->join('register_dates as rd', 'register_date_bookings.register_date_id', '=', 'rd.id')
            ->join('users', 'register_date_bookings.user_id', '=', 'users.id')
            ->orderBy('rd.supervisor')
            ->orderBy('rd.date')
            ->orderBy('rd.from')
            ->orderBy('users.last_name')
            ->select('register_date_bookings.*')
            ->get();

        $totalsBySupervisor = $bookings
            ->groupBy(fn ($b) => $b->registerDate->supervisor ?? '')
            ->map(fn ($group) => $group->sum(fn ($b) => 1 + count($b->siblings ?? [])))
            ->toArray();

        $totalCount = $bookings->sum(fn ($b) => 1 + count($b->siblings ?? []));

        $data = [
            'register_name' => $register->name,
            'bookings' => $bookings->toArray(),
            'totals_by_supervisor' => $totalsBySupervisor,
            'total_count' => $totalCount,
        ];

        $pdf = Pdf::view('pdfs.registerSupervisor', ['data' => $data])
            ->format(Format::A4)
            ->headerView('pdfs.registerSupervisor_header', ['title' => $data['register_name'].' - Betreuer'])
            ->footerView('pdfs.registerSupervisor_footer', ['long_name' => $register->school->long_name]);

        return $this->writeExport('pdf', $filename, $pdf->save(...));
    }

    public function printDate(Register $register): string
    {
        $filename = Str::slug($register->name, '_').'_'.now()->format('Ymd_His').'_betreuer.pdf';

        $bookings = $register->bookings()
            ->with([
                'user:id,last_name,first_name,email,phone',
                'registerDate:id,register_id,date,from,to,supervisor',
            ])
            ->join('register_dates as rd', 'register_date_bookings.register_date_id', '=', 'rd.id')
            ->join('users', 'register_date_bookings.user_id', '=', 'users.id')
            ->orderBy('rd.date')
            ->orderBy('rd.supervisor')
            ->orderBy('rd.from')
            ->orderBy('users.last_name')
            ->select('register_date_bookings.*')
            ->get();

        $totalsByDate = $bookings
            ->groupBy(fn ($b) => $b->registerDate->date ?? '')
            ->map(fn ($group) => $group->sum(fn ($b) => 1 + count($b->siblings ?? [])))
            ->toArray();

        $totalCount = $bookings->sum(fn ($b) => 1 + count($b->siblings ?? []));

        $data = [
            'register_name' => $register->name,
            'bookings' => $bookings->toArray(),
            'totals_by_date' => $totalsByDate,
            'total_count' => $totalCount,
        ];

        // info($data['bookings']);

        $pdf = Pdf::view('pdfs.registerDate', ['data' => $data])
            ->format(Format::A4)
            ->headerView('pdfs.registerDate_header', ['title' => $data['register_name'].' - Datum'])
            ->footerView('pdfs.registerDate_footer', ['long_name' => $register->school->long_name]);

        return $this->writeExport('pdf', $filename, $pdf->save(...));
    }

    public function printExcel(Register $register): string
    {
        $filename = Str::slug($register->name, '_').'_'.now()->format('Ymd_His').'.xlsx';

        $bookings = $register->bookings()
            ->with([
                'user:id,last_name,first_name,email,phone',
                'registerDate:id,register_id,date,from,to,supervisor',
            ])
            ->join('register_dates as rd', 'register_date_bookings.register_date_id', '=', 'rd.id')
            ->join('users', 'register_date_bookings.user_id', '=', 'users.id')
            ->orderBy('rd.date')
            ->orderBy('rd.from')
            ->orderBy('rd.supervisor')
            ->orderBy('users.last_name')
            ->select('register_date_bookings.*') // keep main table clean
            ->get();

        return $this->writeExport('excel', $filename, fn (string $path) => $this->writeExcel($path, $bookings));
    }

    private function writeExcel(string $path, Collection $bookings): void
    {
        $excel = SimpleExcelWriter::create($path)
            ->addHeader(
                [
                    'Art',
                    'Datum',
                    'Von',
                    'Bis',
                    'Betreuer',
                    'Kind N.n.',
                    'Kind V.n.',
                    'Geb-Datum',
                    'Nachname',
                    'Vorname',
                    'Email',
                    'Telefon',
                ]
            );

        foreach ($bookings as $booking) {
            $baseRow = [
                'Art' => 'Kind',
                'Datum' => $booking->registerDate->date,
                'Von' => $booking->registerDate->from,
                'Bis' => $booking->registerDate->to,
                'Betreuer' => $booking->registerDate->supervisor,
                'Kind N.n.' => $booking->student_last_name,
                'Kind V.n.' => $booking->student_first_name,
                'Geb-Datum' => $booking->student_birthdate,
                'Nachname' => $booking->user->last_name,
                'Vorname' => $booking->user->first_name,
                'Email' => $booking->user->email,
                'Telefon' => $booking->user->phone,
            ];

            $excel->addRow($this->textSafeRow($baseRow));

            foreach ($booking->siblings ?? [] as $sibling) {
                $excel->addRow($this->textSafeRow([
                    'Art' => 'Geschwister',
                    'Datum' => $booking->registerDate->date,
                    'Von' => $booking->registerDate->from,
                    'Bis' => $booking->registerDate->to,
                    'Betreuer' => $booking->registerDate->supervisor,
                    'Kind N.n.' => $sibling['last_name'] ?? '',
                    'Kind V.n.' => $sibling['first_name'] ?? '',
                    'Geb-Datum' => $sibling['birthdate'] ?? '',
                    'Nachname' => $booking->user->last_name,
                    'Vorname' => $booking->user->first_name,
                    'Email' => $booking->user->email,
                    'Telefon' => $booking->user->phone,
                ]));
            }
        }

        $excel->close();
    }
}
