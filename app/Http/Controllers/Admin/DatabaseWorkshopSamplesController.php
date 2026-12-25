<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\GenerateDatabaseWorkshopSamplesRequest;
use Faker\Factory;
use Faker\Generator;
use Illuminate\Http\JsonResponse;
use LogicException;

class DatabaseWorkshopSamplesController extends Controller
{
    public function __invoke(GenerateDatabaseWorkshopSamplesRequest $request): JsonResponse
    {
        $count = (int) $request->validated('count');
        $locale = (string) $request->validated('locale');
        $profiles = $request->validated('profiles');

        $faker = Factory::create($locale);
        $rows = [];

        for ($rowIndex = 0; $rowIndex < $count; $rowIndex++) {
            $row = [];

            foreach ($profiles as $profile) {
                $value = $this->sampleValue(
                    $faker,
                    (string) $profile['kind'],
                    isset($profile['min']) ? (int) $profile['min'] : null,
                    isset($profile['max']) ? (int) $profile['max'] : null,
                );
                $limit = $profile['limit'] ?? null;

                $row[] = $limit !== null
                    ? mb_substr($value, 0, (int) $limit, 'UTF-8')
                    : $value;
            }

            $rows[] = $row;
        }

        return response()->json(['rows' => $rows])
            ->header('Cache-Control', 'private, no-store');
    }

    private function sampleValue(Generator $faker, string $kind, ?int $min, ?int $max): string
    {
        [$defaultMin, $defaultMax] = GenerateDatabaseWorkshopSamplesRequest::defaultRange($kind);
        $effectiveMin = $min ?? $defaultMin;
        $effectiveMax = $max ?? $defaultMax;

        return match ($kind) {
            'first_name' => $faker->firstName(),
            'last_name' => $faker->lastName(),
            'name' => $faker->name(),
            'email' => $faker->safeEmail(),
            'street' => $faker->streetAddress(),
            'postcode' => (string) $faker->postcode(),
            'city' => $faker->city(),
            'company' => $faker->company(),
            'word' => $faker->word(),
            'sentence' => $faker->sentence(),
            'integer' => (string) $faker->numberBetween($effectiveMin, $effectiveMax),
            'decimal' => number_format($faker->randomFloat(2, $effectiveMin, $effectiveMax), 2, '.', ''),
            'boolean' => $faker->boolean() ? '1' : '0',
            'date' => $faker->dateTimeBetween('2000-01-01', 'today')->format('Y-m-d'),
            'time' => $faker->time('H:i:s'),
            'datetime' => $faker->dateTimeBetween('2000-01-01', 'now')->format('Y-m-d H:i:s'),
            'year' => (string) $faker->numberBetween($effectiveMin, $effectiveMax),
            'hex' => $this->hexValue($faker),
            default => throw new LogicException('Unsupported sample profile kind.'),
        };
    }

    private function hexValue(Generator $faker): string
    {
        $hex = '';

        for ($i = 0; $i < 8; $i++) {
            $hex .= dechex($faker->numberBetween(0, 15));
        }

        return $hex;
    }
}
