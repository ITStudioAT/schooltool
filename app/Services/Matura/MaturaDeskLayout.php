<?php

namespace App\Services\Matura;

use Illuminate\Validation\ValidationException;

class MaturaDeskLayout
{
    public const MIN_DIMENSION = 4;

    public const MAX_DIMENSION = 24;

    public const DEFAULT_LAYOUT = ['columns' => 10, 'rows' => 8, 'desks' => []];

    /**
     * @param  array{columns: int, rows: int, desks: list<array{column: int, row: int, seats: int, orientation: string, usable_seats?: list<int>}>}  $layout
     * @return array{columns: int, rows: int, desks: list<array{column: int, row: int, seats: int, orientation: string, usable_seats?: list<int>}>}
     */
    public static function orderedFields(array $layout): array
    {
        return [
            'columns' => $layout['columns'],
            'rows' => $layout['rows'],
            'desks' => array_map(function (array $desk): array {
                $usableSeats = $desk['usable_seats'] ?? [];
                sort($usableSeats, SORT_NUMERIC);

                return [
                    'column' => $desk['column'],
                    'row' => $desk['row'],
                    'seats' => $desk['seats'],
                    'orientation' => $desk['orientation'],
                    ...($usableSeats === [] ? [] : ['usable_seats' => $usableSeats]),
                ];
            }, $layout['desks']),
        ];
    }

    /** @param array{columns: int, rows: int, desks: list<array{column: int, row: int, seats: int, orientation: string, usable_seats?: list<int>}>} $layout */
    public static function validatePositions(array $layout): void
    {
        $occupied = [];
        foreach ($layout['desks'] as $desk) {
            $usableSeats = $desk['usable_seats'] ?? [];
            if (max([0, ...$usableSeats]) > $desk['seats'] || count(array_unique($usableSeats)) !== count($usableSeats)) {
                throw ValidationException::withMessages(['layout.desks' => 'Belegbare Sitzplätze müssen zum Tisch gehören und eindeutig sein.']);
            }

            ['width' => $width, 'height' => $height] = self::tableDimensions($desk);
            $columnEnd = $desk['column'] + $width;
            $rowEnd = $desk['row'] + $height;
            if ($columnEnd > $layout['columns'] || $rowEnd > $layout['rows']) {
                throw ValidationException::withMessages(['layout.desks' => 'Jeder Tisch muss vollständig im Raster stehen.']);
            }

            for ($row = $desk['row']; $row < $rowEnd; $row++) {
                for ($column = $desk['column']; $column < $columnEnd; $column++) {
                    $cell = $row * $layout['columns'] + $column;
                    if (isset($occupied[$cell])) {
                        throw ValidationException::withMessages(['layout.desks' => 'Tische dürfen sich nicht überlappen.']);
                    }
                    $occupied[$cell] = true;
                }
            }
        }
    }

    /** @param array<string, mixed>|null $layout */
    public static function validateCapacity(?array $layout, ?int $capacity): void
    {
        if ($capacity === null) {
            return;
        }

        $count = self::usableSeatCount($layout);
        if ($count > $capacity) {
            throw ValidationException::withMessages(['capacity' => "{$count} Sitzplätze sind als belegbar markiert. Die maximale Belegung beträgt {$capacity}."]);
        }
    }

    /**
     * @param  array<string, mixed>|null  $layout
     * @return array{columns: int, rows: int, tables: list<array{column: int, row: int, width: int, height: int, usable_seats: list<int>}>, status: string}|null
     */
    public static function preview(?array $layout, ?int $capacity): ?array
    {
        if (empty($layout['desks'])) {
            return null;
        }

        return [
            'columns' => $layout['columns'],
            'rows' => $layout['rows'],
            'tables' => array_map(fn (array $desk): array => [
                'column' => $desk['column'],
                'row' => $desk['row'],
                ...self::tableDimensions($desk),
                'usable_seats' => $desk['usable_seats'] ?? [],
            ], $layout['desks']),
            'status' => $capacity !== null && self::usableSeatCount($layout) >= $capacity ? 'complete' : 'started',
        ];
    }

    /**
     * @param  array{orientation: string, seats: int}  $desk
     * @return array{width: int, height: int}
     */
    private static function tableDimensions(array $desk): array
    {
        return $desk['orientation'] === 'horizontal'
            ? ['width' => $desk['seats'], 'height' => 1]
            : ['width' => 1, 'height' => $desk['seats']];
    }

    /** @param array<string, mixed>|null $layout */
    private static function usableSeatCount(?array $layout): int
    {
        return array_sum(array_map(fn (array $desk): int => count($desk['usable_seats'] ?? []), $layout['desks'] ?? []));
    }

    /**
     * @param  array<string, mixed>|null  $layout
     * @return list<string>
     */
    public static function usableSeatPositions(?array $layout): array
    {
        $positions = [];
        foreach ($layout['desks'] ?? [] as $desk) {
            $horizontal = $desk['orientation'] === 'horizontal';
            foreach ($desk['usable_seats'] ?? [] as $seat) {
                $row = $desk['row'] + ($horizontal ? 0 : $seat - 1);
                $column = $desk['column'] + ($horizontal ? $seat - 1 : 0);
                $positions[] = "{$row}:{$column}";
            }
        }

        return $positions;
    }

    /** @param array<string, mixed> $layout */
    public static function revision(array $layout): string
    {
        return hash('sha256', json_encode($layout, JSON_THROW_ON_ERROR));
    }
}
