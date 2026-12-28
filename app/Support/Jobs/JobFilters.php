<?php

namespace App\Support\Jobs;

use App\Enums\ApplianceType;
use App\Enums\JobStatus;
use App\Enums\UserRole;
use App\Enums\VisitStatus;
use App\Models\ServiceJob;
use App\Models\User;
use App\Support\Billing\DocumentPrint;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * "Filters" of every job search field (December 28 task): status, city, appliance brand, appliance type, technician and
 * period, with the text or without it, all at once. Their lists hold only what is in the jobs the person may open. The
 * parameters start with f_ so they do not mix with the table's own filters on All jobs.
 */
class JobFilters
{
    public const KEYS = ['status', 'city', 'brand', 'appliance', 'technician', 'from', 'to'];

    /** @var array<string, string> */
    public readonly array $values;

    /**
     * @param  array<string, mixed>  $input
     */
    public function __construct(private readonly User $user, array $input = [])
    {
        $values = [];
        foreach (self::KEYS as $key) {
            $value = is_scalar($input[$key] ?? null) ? trim((string) $input[$key]) : '';
            $ok = match ($key) {
                'status' => in_array($value, ['open', 'closed'], true),
                'appliance' => ApplianceType::tryFrom($value) !== null,
                // Only the office filters by person.
                'technician' => ctype_digit($value) && strlen($value) < 10 && self::byTechnician($user),
                'from', 'to' => preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $value, $d) === 1 && checkdate((int) $d[2], (int) $d[3], (int) $d[1]),
                default => mb_strlen($value) <= 100,
            };
            $values[$key] = $ok ? $value : '';
        }
        $this->values = $values;
    }

    public static function from(Request $request): self
    {
        return new self($request->user(), collect(self::KEYS)->mapWithKeys(fn (string $key) => [$key => $request->query("f_{$key}")])->all());
    }

    public static function byTechnician(User $user): bool
    {
        return $user->hasRole(UserRole::Owner, UserRole::Admin);
    }

    public function any(): bool
    {
        return array_filter($this->values, fn (string $value) => $value !== '') !== [];
    }

    /**
     * @param  Builder<ServiceJob>  $query
     * @param  list<JobStatus>  $closed
     */
    public function apply(Builder $query, array $closed): void
    {
        $value = $this->values;
        $statuses = array_map(fn (JobStatus $status) => $status->value, $closed);

        $query
            // A deleted job is neither open nor closed.
            ->when($value['status'] !== '', fn (Builder $q) => $q->whereNull('service_jobs.deleted_at')
                ->{$value['status'] === 'open' ? 'whereNotIn' : 'whereIn'}('service_jobs.status', $statuses))
            ->when($value['city'] !== '', fn (Builder $q) => $q->whereHas('property', fn (Builder $p) => $p->withTrashed()->whereRaw('lower(trim(city)) = ?', [mb_strtolower($value['city'])])))
            ->when($value['brand'] !== '', fn (Builder $q) => self::ofBrands($q, [$value['brand'], ...self::closeBrands($this->user, $value['brand'])]))
            ->when($value['appliance'] !== '', fn (Builder $q) => $q->where(fn (Builder $a) => $a
                ->whereHas('appliances', fn (Builder $own) => $own->withTrashed()->where('type', $value['appliance']))
                ->orWhere('service_jobs.appliance_category', $value['appliance'])))
            ->when($value['technician'] !== '', fn (Builder $q) => $q->where(fn (Builder $t) => $t
                ->whereHas('assignees', fn (Builder $a) => $a->where('users.id', (int) $value['technician']))
                ->orWhereHas('visits.assignees', fn (Builder $a) => $a->where('users.id', (int) $value['technician']))))
            ->when($value['from'] !== '' || $value['to'] !== '', fn (Builder $q) => $this->period($q));
    }

    /**
     * Jobs of these appliance brands, any letter case.
     *
     * @param  Builder<ServiceJob>  $query
     * @param  list<string>  $brands
     */
    public static function ofBrands(Builder $query, array $brands): void
    {
        $names = array_map(mb_strtolower(...), $brands);
        $marks = implode(', ', array_fill(0, count($names), '?'));

        $query->where(fn (Builder $q) => $q
            ->whereRaw("lower(trim(service_jobs.appliance_brand)) in ({$marks})", $names)
            ->orWhereHas('appliances', fn (Builder $a) => $a->withTrashed()->whereRaw("lower(trim(manufacturer)) in ({$marks})", $names)));
    }

    /**
     * Brands of the person's jobs spelled almost like the text: "Bloomberg" finds "Blomberg". Short words must match.
     *
     * @return list<string>
     */
    public static function closeBrands(User $user, string $text): array
    {
        $word = mb_strtolower(trim($text));
        $length = mb_strlen($word);
        if ($length < 5 || $length > 40 || preg_match('/\d/', $word) === 1) {
            return [];
        }
        $allowed = $length >= 8 ? 2 : 1;

        return array_values(array_filter(array_column(self::brands($user), 'value'), function (string $brand) use ($word, $allowed) {
            $name = mb_strtolower($brand);

            return $name !== $word && mb_strlen($name) >= 5 && levenshtein($word, $name) <= $allowed;
        }));
    }

    /**
     * What the screen shows: the values, their chips and whether to offer the Technician filter.
     *
     * @return array{values: array<string, string>, chips: list<array{key: string, label: string}>, by_technician: bool}
     */
    public function present(): array
    {
        $chips = [];
        foreach ($this->values as $key => $value) {
            if ($value !== '') {
                $chips[] = ['key' => $key, 'label' => match ($key) {
                    'status' => __("jobs.filter.{$value}"),
                    'appliance' => ApplianceType::from($value)->label(),
                    'technician' => currentCompany()->users()->whereKey((int) $value)->value('name') ?? '—',
                    'from', 'to' => __("jobs.filter.chip_{$key}", ['date' => DocumentPrint::date(CarbonImmutable::parse($value))]),
                    default => $value,
                }];
            }
        }

        return ['values' => $this->values, 'chips' => $chips, 'by_technician' => self::byTechnician($this->user)];
    }

    /**
     * The lists of the filters, from the jobs this person may open.
     *
     * @return array<string, list<array{value: string, label: string, count: int}>>
     */
    public static function options(User $user): array
    {
        $ids = self::visible($user);
        $cities = DB::table('service_jobs')->join('properties', 'properties.id', '=', 'service_jobs.property_id')
            ->whereIn('service_jobs.id', $ids)->whereRaw("trim(coalesce(properties.city, '')) != ''")
            ->selectRaw('min(trim(properties.city)) as name, count(*) as total')->groupByRaw('lower(trim(properties.city))')->get();
        $types = DB::table('service_jobs')->whereIn('id', $ids)->whereNotNull('appliance_category')->selectRaw('id as job, appliance_category as type')
            ->union(DB::table('job_appliance')->join('appliances', 'appliances.id', '=', 'job_appliance.appliance_id')
                ->whereIn('job_appliance.service_job_id', $ids)->selectRaw('job_appliance.service_job_id as job, appliances.type as type'))
            ->get()->countBy('type');
        $people = self::byTechnician($user) ? DB::table('users')
            ->joinSub(DB::table('job_visits')->join('job_visit_user', 'job_visit_user.job_visit_id', '=', 'job_visits.id')
                ->whereIn('job_visits.service_job_id', $ids)->selectRaw('job_visits.service_job_id as job, job_visit_user.user_id as person')
                ->union(DB::table('service_job_user')->whereIn('service_job_id', $ids)->selectRaw('service_job_id as job, user_id as person')), 'on_job', 'on_job.person', '=', 'users.id')
            ->selectRaw('users.id, users.name, count(*) as total')->groupBy('users.id', 'users.name')->get() : collect();

        $sorted = fn ($rows) => $rows->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();

        return [
            'city' => $sorted($cities->map(fn ($row) => ['value' => $row->name, 'label' => $row->name, 'count' => (int) $row->total])),
            'brand' => self::brands($user),
            'appliance' => $sorted($types->map(fn (int $count, string $type) => ['value' => $type, 'label' => ApplianceType::tryFrom($type)?->label() ?? $type, 'count' => $count])->values()),
            'technician' => $sorted($people->map(fn ($row) => ['value' => (string) $row->id, 'label' => $row->name, 'count' => (int) $row->total])),
        ];
    }

    /**
     * @return list<array{value: string, label: string, count: int}>
     */
    private static function brands(User $user): array
    {
        $ids = self::visible($user);
        $rows = DB::table('service_jobs')->whereIn('id', $ids)->whereRaw("trim(coalesce(appliance_brand, '')) != ''")->selectRaw('id as job, trim(appliance_brand) as name')
            ->union(DB::table('job_appliance')->join('appliances', 'appliances.id', '=', 'job_appliance.appliance_id')
                ->whereIn('job_appliance.service_job_id', $ids)->whereRaw("trim(coalesce(appliances.manufacturer, '')) != ''")
                ->selectRaw('job_appliance.service_job_id as job, trim(appliances.manufacturer) as name'))
            ->get();

        return $rows->groupBy(fn ($row) => mb_strtolower($row->name))
            ->map(fn ($same) => ['value' => (string) $same->countBy('name')->sortDesc()->keys()->first(), 'count' => $same->unique('job')->count()])
            ->map(fn (array $row) => ['value' => $row['value'], 'label' => $row['value'], 'count' => $row['count']])
            ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }

    /**
     * @return Builder<ServiceJob>
     */
    private static function visible(User $user): Builder
    {
        return ServiceJob::query()->visibleTo($user)->select('service_jobs.id');
    }

    /**
     * A visit within these days; a job without a visit by its day, or else the day it was created.
     *
     * @param  Builder<ServiceJob>  $query
     */
    private function period(Builder $query): void
    {
        $timezone = currentCompany()->timezone;
        [$from, $to] = [$this->values['from'], $this->values['to']];
        $start = $from === '' ? null : CarbonImmutable::parse($from, $timezone)->startOfDay()->utc();
        $end = $to === '' ? null : CarbonImmutable::parse($to, $timezone)->addDay()->startOfDay()->utc();
        $within = fn (Builder $q, string $column) => $q
            ->when($start, fn (Builder $b) => $b->where($column, '>=', $start))
            ->when($end, fn (Builder $b) => $b->where($column, '<', $end));
        $visits = fn (Builder $v) => $v->where('status', '!=', VisitStatus::Cancelled->value);

        $query->where(fn (Builder $q) => $q
            ->whereHas('visits', fn (Builder $v) => $within($visits($v), 'scheduled_start'))
            ->orWhere(fn (Builder $day) => $day->whereDoesntHave('visits', $visits)->whereNotNull('service_jobs.planned_date')
                ->when($from !== '', fn (Builder $b) => $b->where('service_jobs.planned_date', '>=', $from))
                ->when($to !== '', fn (Builder $b) => $b->where('service_jobs.planned_date', '<=', $to)))
            ->orWhere(fn (Builder $none) => $within($none->whereDoesntHave('visits', $visits)->whereNull('service_jobs.planned_date'), 'service_jobs.created_at')));
    }
}
