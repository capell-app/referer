<?php

declare(strict_types=1);

namespace Capell\Referer\Actions;

use Capell\Core\Models\Site;
use Capell\Core\Support\TableName;
use Capell\Referer\Data\RefererReportData;
use Capell\Referer\Data\RefererReportRowData;
use Capell\Referer\Data\RefererWindowData;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;
use UnexpectedValueException;

/**
 * @phpstan-type CachedRow array{sourceKey: string, label: string, count: int, share: float}
 * @phpstan-type CachedReport array{rows: list<CachedRow>, measuredRequests: int, generatedAt: string, collectionStartedOn: string|null, availableThroughOn: string|null, available: bool}
 */
final class BuildRefererReportAction
{
    use AsFake;
    use AsObject;

    private const string CACHED_DATE_FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(private readonly RefererHealthSignal $healthSignal) {}

    public static function cacheKey(int|string $siteId, RefererWindowData $window): string
    {
        return 'capell-referer.report-values.' . $siteId . '.' . $window->cacheKey();
    }

    public static function lockKey(int|string $siteId, RefererWindowData $window): string
    {
        return 'capell-referer.refresh.' . $siteId . '.' . $window->cacheKey();
    }

    public function handle(Site $site, RefererWindowData $window): RefererReportData
    {
        $siteId = $this->siteKey($site);
        $key = self::cacheKey($siteId, $window);
        $ttl = $this->positiveConfigInteger('capell-referer.cache_ttl_seconds', 60);

        try {
            /** @var CachedReport|false $cached */
            $cached = Cache::lock(self::lockKey($siteId, $window), 5)->get(
                function () use ($key, $siteId, $ttl, $window): mixed {
                    return Cache::remember($key, now()->addSeconds($ttl), function () use ($siteId, $window): array {
                        try {
                            return $this->toCacheArray($this->build($siteId, $window));
                        } catch (Throwable) {
                            return $this->toCacheArray($this->unavailableReport($window));
                        }
                    });
                },
            );
        } catch (Throwable) {
            return $this->unavailableReport($window);
        }

        if (! is_array($cached)) {
            return $this->unavailableReport($window);
        }

        $report = $this->fromCacheArray($cached, $window);

        if (! $report->available || ! $this->healthSignal->hasRecentWriteFailure()) {
            return $report;
        }

        return new RefererReportData(
            rows: $report->rows,
            measuredRequests: $report->measuredRequests,
            window: $report->window,
            generatedAt: $report->generatedAt,
            collectionStartedOn: $report->collectionStartedOn,
            availableThroughOn: $report->availableThroughOn,
            collectionInterrupted: true,
        );
    }

    /**
     * Plain values, not the report itself: Laravel's default cache setting cannot read an object back.
     *
     * @return CachedReport
     */
    private function toCacheArray(RefererReportData $report): array
    {
        return [
            'rows' => array_values($report->rows->map(static fn (RefererReportRowData $row): array => [
                'sourceKey' => $row->sourceKey,
                'label' => $row->label,
                'count' => $row->count,
                'share' => $row->share,
            ])->all()),
            'measuredRequests' => $report->measuredRequests,
            'generatedAt' => $report->generatedAt->format(self::CACHED_DATE_FORMAT),
            'collectionStartedOn' => $report->collectionStartedOn?->format(self::CACHED_DATE_FORMAT),
            'availableThroughOn' => $report->availableThroughOn?->format(self::CACHED_DATE_FORMAT),
            'available' => $report->available,
        ];
    }

    /** @param  CachedReport  $cached */
    private function fromCacheArray(array $cached, RefererWindowData $window): RefererReportData
    {
        return new RefererReportData(
            rows: new Collection(array_map(static fn (array $row): RefererReportRowData => new RefererReportRowData(
                sourceKey: $row['sourceKey'],
                label: $row['label'],
                count: $row['count'],
                share: $row['share'],
            ), $cached['rows'])),
            measuredRequests: $cached['measuredRequests'],
            window: $window,
            generatedAt: CarbonImmutable::parse($cached['generatedAt'], 'UTC'),
            collectionStartedOn: $this->dateOrNull($cached['collectionStartedOn']),
            availableThroughOn: $this->dateOrNull($cached['availableThroughOn']),
            available: $cached['available'],
        );
    }

    private function build(int|string $siteId, RefererWindowData $window): RefererReportData
    {
        $query = $window->allTime
            ? DB::table(TableName::resolve('referer_source_totals'))->where('site_id', $siteId)
            : DB::table(TableName::resolve('referer_daily_counts'))
                ->where('site_id', $siteId)
                ->whereBetween('date', [$window->startsOn?->toDateString(), $window->endsOn?->toDateString()]);

        $rows = $query
            ->select('source_key', DB::raw('SUM(count) as count'))
            ->groupBy('source_key')
            ->get()
            ->map(static fn (object $row): array => [
                'source_key' => (string) $row->source_key,
                'count' => (int) $row->count,
            ])
            ->sort(static fn (array $left, array $right): int => $left['count'] === $right['count']
                ? $left['source_key'] <=> $right['source_key']
                : $right['count'] <=> $left['count'])
            ->values();
        $total = 0;
        foreach ($rows as $row) {
            $total += (int) $row['count'];
        }

        $collectionStartedOn = DB::table(TableName::resolve('referer_source_totals'))->where('site_id', $siteId)->min('collection_started_on');
        $dates = DB::table(TableName::resolve('referer_daily_counts'))->where('site_id', $siteId);

        $availableThroughOn = $dates->max('date');

        /** @var Collection<int, RefererReportRowData> $reportRows */
        $reportRows = $rows->map(static fn (array $row): RefererReportRowData => new RefererReportRowData(
            sourceKey: $row['source_key'],
            label: (string) __('capell-referer::sources.' . $row['source_key']),
            count: $row['count'],
            share: $total > 0 ? ($row['count'] / $total) * 100 : 0.0,
        ));

        return new RefererReportData(
            rows: $reportRows,
            measuredRequests: $total,
            window: $window,
            generatedAt: CarbonImmutable::now('UTC'),
            collectionStartedOn: $this->dateOrNull($collectionStartedOn),
            availableThroughOn: $this->dateOrNull($availableThroughOn),
        );
    }

    private function dateOrNull(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value, 'UTC') : null;
    }

    private function siteKey(Site $site): int|string
    {
        $key = $site->getKey();

        if (! is_int($key) && ! is_string($key)) {
            throw new UnexpectedValueException('A site must have an integer or string key.');
        }

        return $key;
    }

    private function positiveConfigInteger(string $key, int $fallback): int
    {
        $value = config($key, $fallback);

        return is_int($value) && $value > 0 ? $value : $fallback;
    }

    private function unavailableReport(RefererWindowData $window): RefererReportData
    {
        return new RefererReportData(
            rows: collect(),
            measuredRequests: 0,
            window: $window,
            generatedAt: CarbonImmutable::now('UTC'),
            collectionStartedOn: null,
            availableThroughOn: null,
            available: false,
        );
    }
}
