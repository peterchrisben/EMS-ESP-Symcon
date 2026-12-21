<?php

declare(strict_types=1);

/**
 * Evaluation of a heat pump from the counters EMS-ESP reports (they run since commissioning):
 * performance factor (heat ÷ electricity), heat and electricity per day/month/year, compressor starts and
 * running time per start. The gateway keeps the counter readings at the start of each period ("bases"),
 * the area "Wärmepumpe" creates the results as variables.
 *
 * Everything here works on plain arrays – no Symcon functions, so it can be tested on its own.
 */
final class EMSESPStats
{
    /** Groups of results, each one switch in the area. */
    public const GROUPS = ['Cop', 'Split', 'Energy', 'Cycles'];

    /** Groups switched on in a new area (they only offer rows in the list, nothing is created). */
    public const GROUPS_ON = ['Cop' => true, 'Split' => false, 'Energy' => false, 'Cycles' => true];

    public const PERIODS = ['day', 'month', 'year'];

    /** Below this much electricity in a period no performance factor is shown (a few watt-hours give silly ratios). */
    public const MIN_POWER_KWH = 0.2;

    /**
     * Counters, each with alternatives: the first one whose first key is reported is used, further keys are added.
     * The "nrg…"/"meter…" counters have two decimals, the "nrgsupp…"/"nrgcons…" counters only whole kWh.
     * "meter…" of the compressor plus "metereheat…" of the electric heater = all electricity.
     */
    public const COUNTERS = [
        'heat'      => [['boiler.nrgtotal'], ['boiler.nrgsupptotal']],
        'power'     => [['boiler.metertotal'], ['boiler.nrgconstotal']],
        'heatHeat'  => [['boiler.nrgheat'], ['boiler.nrgsuppheating']],
        'heatPower' => [['boiler.meterheat', 'boiler.metereheatheat'], ['boiler.nrgconscompheating', 'boiler.auxelecheatnrgconsheating']],
        'dhwHeat'   => [['boiler.dhw.nrg'], ['boiler.dhw.nrgsupp']],
        'dhwPower'  => [['boiler.dhw.meter', 'boiler.dhw.metereheat'], ['boiler.dhw.nrgconscomp', 'boiler.dhw.auxelecheatnrgcons']],
        'starts'    => [['boiler.totalcompstarts']],
        'runtime'   => [['boiler.uptimecompheating', 'boiler.dhw.uptimecomp', 'boiler.uptimecompcooling', 'boiler.uptimecomppool']]
    ];

    /** Counters a group needs – without them the switch is locked ("not reported by the system"). */
    public const NEEDS = [
        'Cop'    => ['heat', 'power'],
        'Split'  => ['heatHeat', 'heatPower', 'dhwHeat', 'dhwPower'],
        'Energy' => ['heat', 'power'],
        'Cycles' => ['starts', 'runtime']
    ];

    /**
     * Results: key => [group, name, kind]. Kinds: cop (factor), kwh, count, minutes.
     * Order = order in the list and in the object tree.
     */
    public const RESULTS = [
        'cop_day'       => ['Cop', 'Performance factor today', 'cop'],
        'cop_month'     => ['Cop', 'Performance factor this month', 'cop'],
        'cop_year'      => ['Cop', 'Performance factor this year', 'cop'],
        'cop_total'     => ['Cop', 'Performance factor total', 'cop'],
        'copheat_day'   => ['Split', 'Performance factor heating today', 'cop'],
        'copheat_month' => ['Split', 'Performance factor heating this month', 'cop'],
        'copheat_year'  => ['Split', 'Performance factor heating this year', 'cop'],
        'copheat_total' => ['Split', 'Performance factor heating total', 'cop'],
        'copdhw_day'    => ['Split', 'Performance factor hot water today', 'cop'],
        'copdhw_month'  => ['Split', 'Performance factor hot water this month', 'cop'],
        'copdhw_year'   => ['Split', 'Performance factor hot water this year', 'cop'],
        'copdhw_total'  => ['Split', 'Performance factor hot water total', 'cop'],
        'heat_day'      => ['Energy', 'Heat today', 'kwh'],
        'heat_month'    => ['Energy', 'Heat this month', 'kwh'],
        'heat_year'     => ['Energy', 'Heat this year', 'kwh'],
        'power_day'     => ['Energy', 'Electricity today', 'kwh'],
        'power_month'   => ['Energy', 'Electricity this month', 'kwh'],
        'power_year'    => ['Energy', 'Electricity this year', 'kwh'],
        'starts_day'    => ['Cycles', 'Compressor starts today', 'count'],
        'runtime_day'   => ['Cycles', 'Running time per start today', 'minutes']
    ];

    /** Key of a result in the list of an area (never collides with an EMS-ESP key, those start with the device). */
    public const LIST_PREFIX = 'calc.';

    /** Identifier of the period a time falls in. */
    public static function PeriodId(string $period, int $time): string
    {
        return date(['day' => 'Y-m-d', 'month' => 'Y-m', 'year' => 'Y'][$period], $time);
    }

    /** All counter keys that can be used, with their current reading. */
    public static function Readings(array $values): array
    {
        $readings = [];
        foreach (self::COUNTERS as $choices) {
            foreach ($choices as $keys) {
                foreach ($keys as $key) {
                    if (isset($values[$key]) && is_numeric($values[$key])) {
                        $readings[$key] = (float) $values[$key];
                    }
                }
            }
        }
        return $readings;
    }

    /**
     * Brings the bases up to date: a new period starts with the current readings; a counter reported for the
     * first time, or one that went backwards (reset), starts at its current reading.
     * Returns the new state; unchanged state = nothing to save.
     */
    public static function Update(array $state, array $values, int $now): array
    {
        $readings = self::Readings($values);
        if ($readings === []) {
            return $state;
        }
        if (!isset($state['since'])) {
            $state['since'] = $now;
        }
        foreach (self::PERIODS as $period) {
            $id = self::PeriodId($period, $now);
            if (($state[$period]['id'] ?? '') !== $id) {
                $state[$period] = ['id' => $id, 'base' => $readings];
                continue;
            }
            foreach ($readings as $key => $reading) {
                if (!isset($state[$period]['base'][$key]) || $reading < $state[$period]['base'][$key]) {
                    $state[$period]['base'][$key] = $reading;
                }
            }
        }
        return $state;
    }

    /** Which groups the system can deliver (all counters they need are reported). */
    public static function Available(array $values): array
    {
        $available = [];
        foreach (self::NEEDS as $group => $counters) {
            $available[$group] = true;
            foreach ($counters as $counter) {
                if (self::Choice($counter, $values) === null) {
                    $available[$group] = false;
                }
            }
        }
        return $available;
    }

    /** All results (only those whose counters are reported). Current period = the one the state was updated for. */
    public static function Compute(array $state, array $values): array
    {
        $results = [];
        foreach (['' => ['heat', 'power'], 'heat' => ['heatHeat', 'heatPower'], 'dhw' => ['dhwHeat', 'dhwPower']] as $part => [$heat, $power]) {
            foreach (self::PERIODS as $period) {
                $results['cop' . $part . '_' . $period] = self::Factor(
                    self::Delta($heat, $period, $state, $values),
                    self::Delta($power, $period, $state, $values)
                );
            }
            $results['cop' . $part . '_total'] = self::Factor(self::Total($heat, $values), self::Total($power, $values));
        }
        foreach (self::PERIODS as $period) {
            $results['heat_' . $period] = self::Rounded(self::Delta('heat', $period, $state, $values), 2);
            $results['power_' . $period] = self::Rounded(self::Delta('power', $period, $state, $values), 2);
        }
        $starts = self::Delta('starts', 'day', $state, $values);
        $runtime = self::Delta('runtime', 'day', $state, $values);
        $results['starts_day'] = $starts === null ? null : (int) round($starts);
        $results['runtime_day'] = $starts === null || $runtime === null ? null : ($starts >= 1 ? round($runtime / $starts, 1) : 0.0);
        return array_filter($results, static function ($value): bool {
            return $value !== null;
        });
    }

    /** Heat ÷ electricity, 0 if there is too little electricity to say anything (shown as "–"). */
    private static function Factor(?float $heat, ?float $power): ?float
    {
        if ($heat === null || $power === null) {
            return null;
        }
        return $power >= self::MIN_POWER_KWH ? round($heat / $power, 2) : 0.0;
    }

    private static function Rounded(?float $value, int $digits): ?float
    {
        return $value === null ? null : round($value, $digits);
    }

    /** Keys of the first alternative of a counter that is reported. */
    private static function Choice(string $counter, array $values): ?array
    {
        foreach (self::COUNTERS[$counter] as $keys) {
            if (isset($values[$keys[0]]) && is_numeric($values[$keys[0]])) {
                return array_values(array_filter($keys, static function (string $key) use ($values): bool {
                    return isset($values[$key]) && is_numeric($values[$key]);
                }));
            }
        }
        return null;
    }

    private static function Total(string $counter, array $values): ?float
    {
        $keys = self::Choice($counter, $values);
        if ($keys === null) {
            return null;
        }
        $sum = 0.0;
        foreach ($keys as $key) {
            $sum += (float) $values[$key];
        }
        return $sum;
    }

    /** Growth of a counter since the start of the period (never below 0). */
    private static function Delta(string $counter, string $period, array $state, array $values): ?float
    {
        $keys = self::Choice($counter, $values);
        $base = $state[$period]['base'] ?? null;
        if ($keys === null || !is_array($base)) {
            return null;
        }
        $sum = 0.0;
        foreach ($keys as $key) {
            $sum += max(0.0, (float) $values[$key] - (float) ($base[$key] ?? $values[$key]));
        }
        return $sum;
    }
}
