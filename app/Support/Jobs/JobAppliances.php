<?php

namespace App\Support\Jobs;

use App\Enums\ApplianceType;
use App\Models\Appliance;
use App\Models\ServiceJob;
use Illuminate\Support\Facades\DB;

/**
 * Several appliances in one booking (December 18 task): every appliance picked is its own appliance record at the
 * job's address, linked to the job (job_appliance) with its own problem, in the order it was picked. The job's
 * description holds them all in one line ("Dishwasher: loose. Dryer: check.") for search, texts and older screens.
 * Must run in a tenant context.
 *
 * A row: appliance_id (an appliance already at the address, or null), type, name (for "Other"), manufacturer,
 * model_number, serial_number, problem.
 */
class JobAppliances
{
    /** What the AI writes when no problem is named for an appliance. */
    public const NO_PROBLEM = 'Check';

    /**
     * Cleans the rows sent by a form or read by the AI: known keys, trimmed values, a valid type ("other" otherwise).
     *
     * @param  array<int, mixed>  $rows
     * @return list<array{appliance_id: int|null, type: string, name: string|null, manufacturer: string|null, model_number: string|null, serial_number: string|null, problem: string|null}>
     */
    public static function clean(array $rows): array
    {
        $text = fn ($value, int $max) => is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $max) : null;

        return array_values(array_map(fn (array $row) => [
            'appliance_id' => is_numeric($row['appliance_id'] ?? null) ? (int) $row['appliance_id'] : null,
            'type' => ApplianceType::tryFrom((string) ($row['type'] ?? ''))?->value ?? ApplianceType::Other->value,
            'name' => $text($row['name'] ?? null, 100),
            'manufacturer' => $text($row['manufacturer'] ?? ($row['brand'] ?? null), 100),
            'model_number' => $text($row['model_number'] ?? ($row['model'] ?? null), 100),
            'serial_number' => $text($row['serial_number'] ?? null, 100),
            'problem' => $text($row['problem'] ?? null, 2000),
        ], array_filter($rows, 'is_array')));
    }

    /**
     * The job's appliances become exactly these rows: appliances already linked or at the address are updated, the
     * others are added at the address; links not in the list are removed (the appliance stays at the address).
     *
     * @param  list<array<string, mixed>>  $rows  Cleaned rows (see clean()).
     */
    public static function sync(ServiceJob $job, array $rows): void
    {
        DB::transaction(function () use ($job, $rows) {
            $kept = [];
            // A row without an id (Edit by voice, a booking re-read) keeps the job's own appliance of that type, so its
            // brand, model and history stay; ids already named by other rows are not reused.
            $named = array_filter(array_column($rows, 'appliance_id'));
            $own = $job->appliances()->get(['appliances.id', 'appliances.type'])
                ->reject(fn (Appliance $a) => in_array($a->id, $named, true))->values();
            $rows = array_map(function (array $row) use (&$own) {
                if ($row['appliance_id'] === null && $row['type'] !== ApplianceType::Other->value) {
                    $index = $own->search(fn (Appliance $a) => $a->type->value === $row['type']);
                    if ($index !== false) {
                        $row['appliance_id'] = $own[$index]->id;
                        $own = $own->forget($index)->values();
                    }
                }

                return $row;
            }, $rows);

            foreach (array_values($rows) as $position => $row) {
                $appliance = $row['appliance_id'] !== null && ! in_array($row['appliance_id'], $kept, true)
                    ? Appliance::query()->where('property_id', $job->property_id)->find($row['appliance_id'])
                    : null;
                $appliance ??= new Appliance;
                // An appliance already at the address keeps what it has where the card left a field empty (a booking
                // links it without knowing its brand, model or serial number).
                $appliance->fill(['type' => $row['type'], ...array_filter([
                    'manufacturer' => $row['manufacturer'],
                    'model_number' => $row['model_number'],
                    'serial_number' => $row['serial_number'],
                ], fn ($value) => $value !== null || ! $appliance->exists)]);
                $appliance->name = $row['type'] === ApplianceType::Other->value ? $row['name'] : null;
                if (! $appliance->exists) {
                    $appliance->property()->associate($job->property_id);
                }
                $appliance->save();

                $pivot = ['problem' => $row['problem'], 'position' => $position];
                if ($job->appliances()->wherePivot('appliance_id', $appliance->id)->exists()) {
                    $job->appliances()->updateExistingPivot($appliance->id, $pivot);
                } else {
                    $job->appliances()->attach($appliance->id, $pivot);
                }
                $kept[] = $appliance->id;
            }

            $job->appliances()->detach(
                DB::table('job_appliance')->where('service_job_id', $job->id)->whereNotIn('appliance_id', $kept ?: [0])->pluck('appliance_id')->all()
            );
        });
    }

    /**
     * "Dishwasher: loose. Dryer: check. Garburator: check." — every appliance with its problem, in order.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public static function description(array $rows): ?string
    {
        $parts = array_map(function (array $row) {
            $label = self::label((string) $row['type'], $row['name'] ?? null);
            $problem = rtrim(trim((string) ($row['problem'] ?? '')), " \t\n.");

            return $problem === '' ? $label : $label.': '.self::lowerFirst($problem);
        }, $rows);

        return $parts === [] ? null : implode('. ', $parts).'.';
    }

    /**
     * Rebuilds the job's description from its appliances and their problems (after one appliance was edited).
     */
    public static function refreshDescription(ServiceJob $job): void
    {
        $rows = self::rows($job);

        if ($rows !== [] && collect($rows)->contains(fn (array $row) => filled($row['problem']))) {
            $job->description = self::description($rows);
            $job->save();
        }
    }

    /**
     * The job's appliances with their problems, in order (for the form and the job page).
     *
     * @return list<array{appliance_id: int, type: string, type_label: string, name: string|null, label: string, manufacturer: string|null, model_number: string|null, serial_number: string|null, problem: string|null}>
     */
    public static function rows(ServiceJob $job): array
    {
        $job->loadMissing('appliances');

        return $job->appliances->map(fn (Appliance $appliance) => [
            'appliance_id' => $appliance->id,
            'type' => $appliance->type->value,
            'type_label' => $appliance->type->label(),
            'name' => $appliance->name,
            'label' => $appliance->typeName(),
            'manufacturer' => $appliance->manufacturer,
            'model_number' => $appliance->model_number,
            'serial_number' => $appliance->serial_number,
            'problem' => $appliance->pivot?->problem,
        ])->values()->all();
    }

    /**
     * "Dishwasher, Dryer, Garburator" with the first one's problem, for job cards; null problem when none was saved
     * per appliance (old jobs keep their description).
     *
     * @return array{names: list<string>, problem: string|null}
     */
    public static function summary(ServiceJob $job): array
    {
        $rows = self::rows($job);

        return [
            'names' => array_values(array_map(fn (array $row) => $row['label'], $rows)),
            'problem' => $rows[0]['problem'] ?? null,
        ];
    }

    public static function label(string $type, ?string $name = null): string
    {
        $type = ApplianceType::tryFrom($type) ?? ApplianceType::Other;

        return $type === ApplianceType::Other && filled($name) ? trim((string) $name) : $type->label();
    }

    /** "Loose" -> "loose", but "LG door" and "ICE maker" stay as they are. */
    private static function lowerFirst(string $text): string
    {
        return preg_match('/^\p{Lu}\p{Ll}/u', $text) === 1 ? mb_strtolower(mb_substr($text, 0, 1)).mb_substr($text, 1) : $text;
    }
}
