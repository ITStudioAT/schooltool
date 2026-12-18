<?php

namespace App\Services\Matura;

use App\Models\MaturaEvent;
use App\Models\MaturaSession;
use App\Models\MaturaVisit;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class MaturaReportService
{
    public const EventLabels = [
        'request' => 'Gang angefordert', 'approve' => 'Platz freigegeben', 'depart' => 'Raum verlassen',
        'arrive' => 'An Station angekommen', 'enter' => 'Toilette betreten', 'exit' => 'Toilette verlassen',
        'return' => 'Im Raum zurück', 'cancel' => 'Storniert', 'void' => 'Fehlbuchung korrigiert',
        'return_without_toilet' => 'Zurück ohne Toilettengang', 'claim' => 'Aufsicht übernommen',
        'configured' => 'Matura eingerichtet', 'configuration_changed' => 'Konfiguration geändert',
        'access_created' => 'Zugang erstellt', 'access_revoked' => 'Zugang widerrufen',
    ];

    public const StatusLabels = [
        'requested' => 'Wartet im Raum', 'approved' => 'Freigegeben · Platz reserviert',
        'departed' => 'Unterwegs zur Station', 'arrived' => 'An der Zwischenstation',
        'toilet' => 'Auf der Toilette', 'returning' => 'Auf dem Rückweg',
        'completed' => 'Zurück im Raum', 'cancelled' => 'Storniert', 'voided' => 'Fehlbuchung',
    ];

    /** @param array<string, mixed> $actor
     * @return array<string, mixed>
     */
    public function state(MaturaSession $session, array $actor): array
    {
        $session->load(['rooms', 'assignedStudents', 'accesses']);
        $configuration = $session->setupConfiguration();
        $visits = $session->visits()->with(['student', 'room'])->whereIn('status', MaturaVisit::Active)->orderBy('id')->get();
        $accesses = $session->accesses->keyBy('id');
        $supervisor = function (?int $id) use ($accesses): ?array {
            $access = $accesses->get($id);

            return $access?->isValid() ? ['id' => $access->id, 'name' => $access->name] : null;
        };
        $roomId = $actor['room_id'];
        $currentId = $roomId === null ? $session->station_access_id : $session->rooms->firstWhere('id', $roomId)?->supervisor_access_id;
        $requested = $visits->where('status', 'requested');
        $nextRequest = $requested->first();
        $isManager = $actor['manager'];
        $ownsStation = $isManager || (int) $currentId === $actor['access_id'];
        $visibleVisits = match (true) {
            $isManager => $visits,
            ! $ownsStation => collect(),
            $roomId === null => $visits->whereIn('status', ['departed', 'arrived', 'toilet']),
            default => $visits->where('matura_room_id', $roomId),
        };
        $visibleRooms = $isManager ? $session->rooms : $session->rooms->where('id', $roomId);
        $studentFields = ['id', 'matura_room_id', 'name', 'class_name'];
        if ($isManager) {
            $studentFields[] = 'import116_id';
            $studentFields[] = 'matura_additional_student_id';
        }

        return [
            'session' => $session->only(['id', 'name', 'schoolyear_id', 'waiting_places', 'status']) + ['exam_date' => $session->exam_date->format('Y-m-d')] + $configuration,
            'actor' => $actor + ['owns_station' => $ownsStation, 'current_supervisor' => $supervisor($currentId), 'current_access_id' => $currentId],
            'rooms' => $visibleRooms->map(fn ($room): array => [
                'id' => $room->id, 'name' => $room->name,
                'student_count' => $session->assignedStudents->where('matura_room_id', $room->id)->count(),
                'away_count' => $visits->where('matura_room_id', $room->id)->whereIn('status', ['departed', 'arrived', 'toilet', 'returning'])->count(),
                'supervisor' => $supervisor($room->supervisor_access_id),
            ])->values(),
            'station_supervisor' => $isManager ? $supervisor($session->station_access_id) : null,
            'students' => $session->assignedStudents
                ->filter(fn ($student): bool => $isManager || ($ownsStation && $roomId !== null && $student->matura_room_id === $roomId))
                ->map(fn ($student): array => $student->only($studentFields))->values(),
            'visits' => $visibleVisits->map(fn (MaturaVisit $visit): array => $isManager
                ? $this->visit($visit)
                : collect($this->visit($visit))->only([
                    'id', 'student_id', 'room_id', 'student_name', 'class_name', 'room_name', 'status',
                    'requested_at', 'departed_at', 'arrived_at', 'entered_at', 'exited_at',
                ])->all())->values(),
            'toilet_count' => $visits->where('status', 'toilet')->count(),
            'requested_count' => $requested->count(),
            'next_request_room_id' => $nextRequest?->matura_room_id,
            'next_request_room_name' => $nextRequest?->room->name,
            'reserved' => $visits->whereIn('status', MaturaVisit::Reserved)->count(),
            'capacity' => $configuration['toilet_places'] + $session->waiting_places,
            'server_time' => now()->toIso8601String(),
            'accesses' => $actor['manager'] ? $session->accesses->map(fn ($access): array => $access->toArray() + ['valid' => $access->isValid()]) : [],
        ];
    }

    /** @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function report(MaturaSession $session, array $filters): array
    {
        $query = $session->visits()->with(['student', 'room'])->orderBy('requested_at')->orderBy('id');
        if (! empty($filters['room_id'])) {
            $session->rooms()->findOrFail($filters['room_id']);
            $query->where('matura_room_id', $filters['room_id']);
        }
        if (! empty($filters['student_id'])) {
            $session->assignedStudents()->findOrFail($filters['student_id']);
            $query->where('matura_student_id', $filters['student_id']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        $rows = $query->get()->map(fn (MaturaVisit $visit): array => $this->visit($visit));
        $byStudent = $rows->groupBy('student_id')->map(fn (Collection $group): array => [
            'name' => $group->first()['student_name'], 'room' => $group->first()['room_name'],
        ] + $this->summary($group))->values();
        $byRoom = $rows->groupBy('room_id')->map(fn (Collection $group): array => [
            'name' => $group->first()['room_name'],
        ] + $this->summary($group))->values();

        return [
            'session' => $session, 'rows' => $rows, 'summary' => $this->summary($rows),
            'students' => $byStudent, 'rooms' => $byRoom, 'filters' => $filters,
            'generated_at' => now()->toIso8601String(),
            'events' => $session->events()->where('action', '<>', MaturaEvent::StudentSelectionChanged)
                ->when($filters !== [], fn ($query) => $query->whereIn('matura_visit_id', $rows->pluck('id')))
                ->orderBy('id')->get(),
        ];
    }

    /** @return array<string, mixed> */
    public function visit(MaturaVisit $visit): array
    {
        $data = [
            'id' => $visit->id, 'student_id' => $visit->matura_student_id, 'room_id' => $visit->matura_room_id,
            'student_name' => $visit->student->name, 'class_name' => $visit->student->class_name, 'room_name' => $visit->room->name,
            'status' => $visit->status, 'status_label' => self::StatusLabels[$visit->status],
            'actual_visit' => $visit->entered_at !== null && $visit->voided_at === null,
            'correction_reason' => $visit->correction_reason,
        ];
        foreach (['requested', 'approved', 'departed', 'arrived', 'entered', 'exited', 'returned', 'cancelled', 'voided'] as $event) {
            $data[$event.'_at'] = $visit->{$event.'_at'}?->toIso8601String();
        }
        $data['toilet_seconds'] = $visit->voided_at ? null : $this->seconds($visit->entered_at, $visit->exited_at);
        $data['room_wait_seconds'] = $visit->voided_at ? null : $this->seconds($visit->requested_at, $visit->departed_at);
        $data['station_wait_seconds'] = $visit->voided_at ? null : $this->seconds($visit->arrived_at, $visit->entered_at);
        $data['absence_seconds'] = $visit->voided_at ? null : $this->seconds($visit->departed_at, $visit->returned_at);

        return $data;
    }

    private function seconds(?CarbonInterface $start, ?CarbonInterface $end): ?int
    {
        return $start && $end ? max(0, (int) $start->diffInSeconds($end)) : null;
    }

    /** @return array<string, int|null> */
    private function summary(Collection $rows): array
    {
        $actual = $rows->where('actual_visit', true);
        $durations = $actual->pluck('toilet_seconds')->filter(fn ($value): bool => $value !== null);
        $absence = $rows->pluck('absence_seconds')->filter(fn ($value): bool => $value !== null);

        return [
            'requests' => $rows->count(), 'actual_visits' => $actual->count(),
            'open' => $rows->whereIn('status', MaturaVisit::Active)->count(),
            'cancelled' => $rows->whereIn('status', ['cancelled', 'voided'])->count(),
            'completed_durations' => $durations->count(),
            'toilet_seconds' => $durations->isEmpty() ? null : $durations->sum(),
            'average_toilet_seconds' => $durations->isEmpty() ? null : (int) round($durations->avg()),
            'absence_seconds' => $absence->isEmpty() ? null : $absence->sum(),
        ];
    }
}
