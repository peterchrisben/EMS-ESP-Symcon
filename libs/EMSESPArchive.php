<?php

declare(strict_types=1);

/**
 * Reads the archive of Symcon (never writes or sets it up). One object per evaluation: what was read once is kept for
 * its lifetime only.
 */
final class EMSESPArchive
{
    /** Aggregation levels of AC_GetAggregatedValues. */
    public const HOUR = 0;
    private const LEVELS = ['day' => 1, 'month' => 3, 'year' => 4];

    /** How far back the levels are read (days, months, years of the history and the running period). */
    private const BACK = ['day' => 7, 'month' => 12, 'year' => 10];

    private const COUNTER = 1; // AC_GetAggregationType: 0 = standard, 1 = counter

    private int $archive;
    private int $now;
    private ?array $firsts = null;
    private array $rows = [];

    public function __construct(int $now)
    {
        $archives = IPS_GetInstanceListByModuleID(EMSESPGUID::ARCHIVE);
        $this->archive = $archives[0] ?? 0;
        $this->now = $now;
    }

    public function IsLogged(int $id): bool
    {
        return $this->archive > 0 && $id > 0 && IPS_VariableExists($id) && AC_GetLoggingStatus($this->archive, $id);
    }

    /** ok, type (archived as standard), off (not archived), missing (no variable). */
    public function State(int $id): string
    {
        if ($id <= 0 || !IPS_VariableExists($id)) {
            return 'missing';
        }
        if (!$this->IsLogged($id)) {
            return 'off';
        }
        return AC_GetAggregationType($this->archive, $id) === self::COUNTER ? 'ok' : 'type';
    }

    /** Time of the first archived value, 0 = none yet. */
    public function First(int $id): int
    {
        if ($this->firsts === null) {
            $this->firsts = [];
            foreach ($this->archive > 0 ? AC_GetAggregationVariables($this->archive, false) : [] as $entry) {
                $this->firsts[(int) $entry['VariableID']] = (int) $entry['FirstTime'];
            }
        }
        return $this->firsts[$id] ?? 0;
    }

    /** Aggregated values: start of the interval => average, or growth of a counter. */
    public function Rows(int $id, int $level, int $from, int $to): array
    {
        if ($from > $to) {
            return [];
        }
        $rows = [];
        foreach (@AC_GetAggregatedValues($this->archive, $id, $level, $from, $to, 0) ?: [] as $row) {
            $rows[(int) $row['TimeStamp']] = (float) $row['Avg'];
        }
        return $rows;
    }

    /**
     * Growth of the counters in one whole day, month or year. The running month and year are added up from their days:
     * the archive does not reliably have a row for them yet.
     */
    public function Period(array $ids, string $period, int $begin): float
    {
        if ($period !== 'day' && $begin === EMSESPStats::Begin($period, $this->now)) {
            return $this->Growth($ids, $begin, $this->now);
        }
        $sum = 0.0;
        foreach ($ids as $id) {
            $sum += $this->Level($id, $period)[$begin] ?? 0.0;
        }
        return $sum;
    }

    /** Average of a value (outside temperature) in one day, month or year. */
    public function Average(int $id, string $period, int $begin): ?float
    {
        return $this->IsLogged($id) ? ($this->Level($id, $period)[$begin] ?? null) : null;
    }

    /** Growth of the counters from a full hour on: hours up to midnight, then whole days. */
    public function Growth(array $ids, int $from, int $to): float
    {
        $midnight = EMSESPStats::Begin('day', $from, -1);
        $sum = 0.0;
        foreach ($ids as $id) {
            $sum += array_sum($this->Rows($id, self::HOUR, $from, min($to, $midnight - 1)));
            $sum += array_sum($this->Rows($id, self::LEVELS['day'], $midnight, $to));
        }
        return $sum;
    }

    private function Level(int $id, string $period): array
    {
        if (!isset($this->rows[$period][$id])) {
            $this->rows[$period][$id] = $this->Rows($id, self::LEVELS[$period], EMSESPStats::Begin($period, $this->now, self::BACK[$period] - 1), $this->now);
        }
        return $this->rows[$period][$id];
    }
}
