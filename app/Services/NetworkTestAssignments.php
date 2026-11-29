<?php

namespace App\Services;

use App\Models\NetworkTest;
use Generator;
use Illuminate\Support\Arr;

class NetworkTestAssignments
{
    public function make(NetworkTest $test): array
    {
        $used = ['device' => [], 'additional' => [], 'pair' => []];
        foreach ($test->attempts()->get(['questions']) as $attempt) {
            $device = $this->signature($attempt->questions['device']);
            $additional = $this->signature($attempt->questions['additional']);
            $used['device'][$device] = true;
            $used['additional'][$additional] = true;
            $used['pair']["$device/$additional"] = true;
        }

        $pools = array_map(fn (array $pool): array => Arr::shuffle(array_map(
            fn (array $question): array => Arr::only($question, ['id', 'question']),
            $pool,
        )), $test->question_pools);
        $counts = $test->question_counts;
        $device = $this->draw($pools['device'], $counts['device'], $used['device']);
        $additional = $this->draw($pools['additional'], $counts['additional'], $used['additional']);
        if (! isset($used['pair'][$this->signature($device).'/'.$this->signature($additional)])) {
            return ['device' => $device, 'additional' => $additional];
        }

        // A full pair can still be new after both individual pools have repeated.
        foreach ($this->combinations($pools['device'], $counts['device']) as $candidateDevice) {
            $key = $this->signature($candidateDevice);
            foreach ($this->combinations($pools['additional'], $counts['additional']) as $candidateAdditional) {
                if (! isset($used['pair'][$key.'/'.$this->signature($candidateAdditional)])) {
                    return ['device' => $candidateDevice, 'additional' => $candidateAdditional];
                }
            }
        }

        return ['device' => $device, 'additional' => $additional];
    }

    public function roomLayout(): array
    {
        // Keep the four-room topology and adequate wall lengths at the smallest viewport.
        $firstRow = random_int(29, 36);
        $secondRow = random_int(29, 36);

        return [
            'office_width' => random_int(59, 70),
            'room_rows' => [$firstRow, $secondRow, 100 - $firstRow - $secondRow],
            'doors' => [random_int(38, 62), random_int(38, 62), random_int(38, 62)],
            'entrance' => random_int(35, 65),
        ];
    }

    private function draw(array $pool, int $count, array $used): array
    {
        foreach ($this->combinations($pool, $count) as $selection) {
            if (! isset($used[$this->signature($selection)])) {
                return $selection;
            }
        }

        return array_slice($pool, 0, $count);
    }

    private function signature(array $questions): string
    {
        $ids = array_column($questions, 'id');
        sort($ids, SORT_NUMERIC);

        return implode(',', $ids);
    }

    private function combinations(array $pool, int $count): Generator
    {
        if ($count === 0) {
            yield [];

            return;
        }

        $last = count($pool) - 1;
        $positions = range(0, $count - 1);
        do {
            yield array_map(fn (int $position): array => $pool[$position], $positions);
            $cursor = $count - 1;
            while ($cursor >= 0 && $positions[$cursor] === $last - ($count - 1 - $cursor)) {
                $cursor--;
            }
            if ($cursor < 0) {
                return;
            }
            $positions[$cursor]++;
            for ($next = $cursor + 1; $next < $count; $next++) {
                $positions[$next] = $positions[$next - 1] + 1;
            }
        } while (true);
    }
}
