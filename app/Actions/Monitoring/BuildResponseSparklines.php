<?php

declare(strict_types=1);

namespace App\Actions\Monitoring;

use App\Models\Check;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class BuildResponseSparklines
{
    /**
     * One average response time per hour per service over the last day, oldest first.
     *
     * Aggregated in SQL rather than in PHP (STAT-21). Selecting the raw rows and
     * thinning them afterwards meant hydrating every check from the last 24 hours on
     * every page load, roughly 13,000 models at a dozen services on a 60 second
     * interval. Grouping by the hour caps it at 24 rows per service.
     *
     * Each bucket is keyed 'YYYY-MM-DD HH' on every driver, see hourBucket().
     *
     * @return array<int, list<int>> keyed by service id
     */
    public function handle(): array
    {
        return Cache::remember('response-sparklines', 60, fn (): array => $this->build());
    }

    /** @return array<int, list<int>> */
    private function build(): array
    {
        // Latency views plot only checks that got a response: a failed connection
        // records 0ms, which would otherwise drag the average toward an impossibly
        // fast request.
        $rows = Check::query()
            ->selectRaw('service_id')
            ->selectRaw(self::hourBucket(DB::connection()->getDriverName()).' as hour')
            ->selectRaw('avg(response_time_ms) as average_ms')
            ->where('checked_at', '>=', CarbonImmutable::now()->subDay())
            ->whereNotNull('status_code')
            ->groupBy('service_id', 'hour')
            ->orderBy('service_id')
            ->orderBy('hour')
            ->toBase()
            ->get();

        $series = [];

        foreach ($rows as $row) {
            $series[$this->toInt($row->service_id)][] = $this->toInt($row->average_ms);
        }

        return $series;
    }

    /**
     * SQL that truncates checked_at to its hour as the string 'YYYY-MM-DD HH'.
     *
     * SQLite stores the timestamp as text, so the first 13 characters are the hour.
     * PostgreSQL stores a real timestamp, where substr() does not exist, so it is
     * formatted instead. Both produce the same key, which keeps the ordering by hour
     * identical across drivers.
     *
     * @return literal-string
     */
    public static function hourBucket(string $driver): string
    {
        return match ($driver) {
            'pgsql' => "to_char(checked_at, 'YYYY-MM-DD HH24')",
            'mysql', 'mariadb' => "date_format(checked_at, '%Y-%m-%d %H')",
            default => 'substr(checked_at, 1, 13)',
        };
    }

    /** avg() comes back as a float or a numeric string depending on the driver. */
    private function toInt(mixed $value): int
    {
        return is_numeric($value) ? (int) round((float) $value) : 0;
    }
}
