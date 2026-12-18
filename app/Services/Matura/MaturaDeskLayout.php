<?php

namespace App\Services\Matura;

use Illuminate\Validation\ValidationException;

class MaturaDeskLayout
{
    public const MIN_DIMENSION = 4;

    public const MAX_DIMENSION = 24;

    public const DEFAULT_LAYOUT = ['columns' => 10, 'rows' => 8, 'desks' => []];

    /**
     * @param  array{columns: int, rows: int, desks: list<array{column: int, row: int, seats: int, orientation: string}>}  $layout
     * @return array{columns: int, rows: int, desks: list<array{column: int, row: int, seats: int, orientation: string}>}
     */
    public static function orderedFields(array $layout): array
    {
        return [
            'columns' => $layout['columns'],
            'rows' => $layout['rows'],
            'desks' => array_map(fn (array $desk): array => [
                'column' => $desk['column'],
                'row' => $desk['row'],
                'seats' => $desk['seats'],
                'orientation' => $desk['orientation'],
            ], $layout['desks']),
        ];
    }

    /** @param array{columns: int, rows: int, desks: list<array{column: int, row: int, seats: int, orientation: string}>} $layout */
    public static function validatePositions(array $layout): void
    {
        $occupied = [];
        foreach ($layout['desks'] as $desk) {
            $horizontal = $desk['orientation'] === 'horizontal';
            $width = $horizontal ? $desk['seats'] : 1;
            $height = $horizontal ? 1 : $desk['seats'];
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

    /** @param array<string, mixed> $layout */
    public static function revision(array $layout): string
    {
        return hash('sha256', json_encode($layout, JSON_THROW_ON_ERROR));
    }
}
