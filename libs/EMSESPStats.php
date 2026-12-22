<?php

declare(strict_types=1);

/**
 * Evaluation of the heat source from the counters EMS-ESP reports (they run since commissioning).
 *
 * Heat pump: performance factor (heat ÷ electricity) per day/month/year/7 days/total, heating and hot water apart,
 * heat and electricity, defrost energy and share, compressor starts and running time per start.
 * Boiler: energy input heating/hot water, burner starts and running time per start.
 * Both: costs (energy × price, with the price of the moment), and one record per day for the history.
 *
 * Electricity of a heat pump can come from an own meter: the gateway puts its reading as "ext.power" into the
 * values. Then "power" is the measured electricity, and the counters of the heat pump stay available as
 * "laut Wärmepumpe" (group Compare).
 *
 * The gateway keeps the counter readings at the start of each period ("bases") plus running sums (costs, outside
 * temperature) and the finished days, months and years. Everything here works on plain arrays – no Symcon
 * functions, so it can be tested on its own.
 */
final class EMSESPStats
{
    public const KIND_HP = 'hp';
    public const KIND_BOILER = 'boiler';

    /** Groups of results, each one switch in the area, per kind of heat source. */
    public const GROUPS = [
        self::KIND_HP     => ['Cop', 'Split', 'Energy', 'Defrost', 'Cost', 'Compare', 'Cycles'],
        self::KIND_BOILER => ['Fuel', 'Cost', 'Cycles']
    ];

    /** Groups switched on in a new area (they only offer rows in the list, nothing is created). */
    public const GROUPS_ON = ['Cop' => true, 'Split' => false, 'Energy' => false, 'Defrost' => false, 'Cost' => false, 'Compare' => false, 'Cycles' => true, 'Fuel' => true];

    public const PERIODS = ['day', 'month', 'year'];

    /** Below this much electricity in a period no performance factor is shown (a few watt-hours give silly ratios). */
    public const MIN_POWER_KWH = 0.2;

    /** Finished days, months and years that are kept for the history. */
    public const KEEP = ['days' => 62, 'months' => 24, 'years' => 10];

    /** Key of the own electricity meter in the values (put there by the gateway). */
    public const EXT_KEY = 'ext.power';

    /** Which variable the own meter is (put there by the gateway) – another meter must not be counted on from the old reading. */
    public const EXT_ID = 'ext.id';

    /**
     * Counters per kind, each with alternatives: the first one whose first key is reported is used, further keys
     * are added. Heat pump: the "nrg…"/"meter…" counters have two decimals, "nrgsupp…"/"nrgcons…" only whole kWh;
     * "meter…" of the compressor plus "metereheat…" of the electric heater = all electricity.
     * Boiler: "meter…" (measurement), "gasmeter…" or "nrg…2" – whichever the boiler reports.
     */
    public const COUNTERS = [
        self::KIND_HP => [
            'heat'      => [['boiler.nrgtotal'], ['boiler.nrgsupptotal']],
            'powerWp'   => [['boiler.metertotal'], ['boiler.nrgconstotal']],
            'heatHeat'  => [['boiler.nrgheat'], ['boiler.nrgsuppheating']],
            'heatPower' => [['boiler.meterheat', 'boiler.metereheatheat'], ['boiler.nrgconscompheating', 'boiler.auxelecheatnrgconsheating']],
            'dhwHeat'   => [['boiler.dhw.nrg'], ['boiler.dhw.nrgsupp']],
            'dhwPower'  => [['boiler.dhw.meter', 'boiler.dhw.metereheat'], ['boiler.dhw.nrgconscomp', 'boiler.dhw.auxelecheatnrgcons']],
            'defrost'   => [['boiler.nrgdefrost']],
            'ext'       => [[self::EXT_KEY]],
            'starts'    => [['boiler.totalcompstarts']],
            'runtime'   => [['boiler.uptimecompheating', 'boiler.dhw.uptimecomp', 'boiler.uptimecompcooling', 'boiler.uptimecomppool']]
        ],
        self::KIND_BOILER => [
            'fuelHeat'  => [['boiler.meterheat'], ['boiler.gasmeterheat'], ['boiler.nrgheat2']],
            'fuelDhw'   => [['boiler.dhw.meter'], ['boiler.dhw.gasmeter'], ['boiler.dhw.nrg2']],
            'starts'    => [['boiler.burnstarts']],
            'runtime'   => [['boiler.burnworkmin']]
        ]
    ];

    /** Counters a group needs – without them the switch is locked ("not reported by the system"). */
    public const NEEDS = [
        'Cop'     => ['heat', 'power'],
        'Split'   => ['heatHeat', 'heatPower', 'dhwHeat', 'dhwPower'],
        'Energy'  => ['heat', 'power'],
        'Defrost' => ['defrost', 'heat'],
        'Cost'    => ['cost'],
        'Compare' => ['ext', 'powerWp', 'heat'],
        'Cycles'  => ['starts', 'runtime'],
        'Fuel'    => ['fuelHeat', 'fuelDhw']
    ];

    /**
     * Results: key => [group, name, kind]. Kinds: cop (factor), kwh, percent, euro, count, minutes.
     * Order = order in the list and in the object tree. Names of the boiler come from BOILER_NAMES.
     */
    public const RESULTS = [
        'cop_day'          => ['Cop', 'Performance factor today', 'cop'],
        'cop_month'        => ['Cop', 'Performance factor this month', 'cop'],
        'cop_year'         => ['Cop', 'Performance factor this year', 'cop'],
        'cop_7d'           => ['Cop', 'Performance factor 7 days', 'cop'],
        'cop_total'        => ['Cop', 'Performance factor total', 'cop'],
        'copheat_day'      => ['Split', 'Performance factor heating today', 'cop'],
        'copheat_month'    => ['Split', 'Performance factor heating this month', 'cop'],
        'copheat_year'     => ['Split', 'Performance factor heating this year', 'cop'],
        'copheat_total'    => ['Split', 'Performance factor heating total', 'cop'],
        'copdhw_day'       => ['Split', 'Performance factor hot water today', 'cop'],
        'copdhw_month'     => ['Split', 'Performance factor hot water this month', 'cop'],
        'copdhw_year'      => ['Split', 'Performance factor hot water this year', 'cop'],
        'copdhw_total'     => ['Split', 'Performance factor hot water total', 'cop'],
        'heat_day'         => ['Energy', 'Heat today', 'kwh'],
        'heat_month'       => ['Energy', 'Heat this month', 'kwh'],
        'heat_year'        => ['Energy', 'Heat this year', 'kwh'],
        'power_day'        => ['Energy', 'Electricity today', 'kwh'],
        'power_month'      => ['Energy', 'Electricity this month', 'kwh'],
        'power_year'       => ['Energy', 'Electricity this year', 'kwh'],
        'defrost_day'      => ['Defrost', 'Defrost energy today', 'kwh'],
        'defrost_month'    => ['Defrost', 'Defrost energy this month', 'kwh'],
        'defrost_year'     => ['Defrost', 'Defrost energy this year', 'kwh'],
        'defrostshare_day' => ['Defrost', 'Defrost share today', 'percent'],
        'defrostshare_month' => ['Defrost', 'Defrost share this month', 'percent'],
        'defrostshare_year' => ['Defrost', 'Defrost share this year', 'percent'],
        'fuel_day'         => ['Fuel', 'Energy input today', 'kwh'],
        'fuel_month'       => ['Fuel', 'Energy input this month', 'kwh'],
        'fuel_year'        => ['Fuel', 'Energy input this year', 'kwh'],
        'fuelheat_day'     => ['Fuel', 'Energy input heating today', 'kwh'],
        'fuelheat_month'   => ['Fuel', 'Energy input heating this month', 'kwh'],
        'fuelheat_year'    => ['Fuel', 'Energy input heating this year', 'kwh'],
        'fueldhw_day'      => ['Fuel', 'Energy input hot water today', 'kwh'],
        'fueldhw_month'    => ['Fuel', 'Energy input hot water this month', 'kwh'],
        'fueldhw_year'     => ['Fuel', 'Energy input hot water this year', 'kwh'],
        'cost_day'         => ['Cost', 'Heating costs today', 'euro'],
        'cost_month'       => ['Cost', 'Heating costs this month', 'euro'],
        'cost_year'        => ['Cost', 'Heating costs this year', 'euro'],
        'powerwp_day'      => ['Compare', 'Electricity according to heat pump today', 'kwh'],
        'powerwp_month'    => ['Compare', 'Electricity according to heat pump this month', 'kwh'],
        'powerwp_year'     => ['Compare', 'Electricity according to heat pump this year', 'kwh'],
        'copwp_day'        => ['Compare', 'Performance factor according to heat pump today', 'cop'],
        'copwp_total'      => ['Compare', 'Performance factor according to heat pump total', 'cop'],
        'starts_day'       => ['Cycles', 'Compressor starts today', 'count'],
        'runtime_day'      => ['Cycles', 'Running time per start today', 'minutes']
    ];

    /** Names that differ for a boiler. */
    public const BOILER_NAMES = [
        'starts_day' => 'Burner starts today'
    ];

    /** Key of a result in the list of an area (never collides with an EMS-ESP key, those start with the device). */
    public const LIST_PREFIX = 'calc.';

    /** Identifier of the period a time falls in. */
    public static function PeriodId(string $period, int $time): string
    {
        return date(['day' => 'Y-m-d', 'month' => 'Y-m', 'year' => 'Y'][$period], $time);
    }

    /** Groups of a kind. */
    public static function Groups(string $kind): array
    {
        return self::GROUPS[$kind] ?? [];
    }

    /** All counter keys of the kind that can be used, with their current reading. */
    public static function Readings(string $kind, array $values): array
    {
        $readings = [];
        foreach (self::COUNTERS[$kind] ?? [] as $choices) {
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
     * Brings the state up to date.
     * - A new period starts with the current readings; the finished day goes into the history (and its month/year).
     * - A counter reported for the first time, or one that went backwards (reset), starts at its current reading.
     * - Costs: energy since the last call × price of now (ct/kWh, null = no price).
     * - Outside temperature: average per day.
     */
    public static function Update(string $kind, array $state, array $values, int $now, ?float $price = null, ?float $outside = null): array
    {
        $readings = self::Readings($kind, $values);
        if ($readings === []) {
            return $state;
        }
        if (!isset($state['since'])) {
            $state['since'] = $now;
        }
        if (($state['kind'] ?? $kind) !== $kind) {
            $state = ['since' => $now]; // the heat source changed: start again
        }
        $state['kind'] = $kind;

        if ($kind === self::KIND_HP) {
            $state = self::CountPower($state, $values);
        }

        // Costs of the energy since the last call (not across a change of the meter)
        $energy = self::CostEnergy($kind, $values);
        if ($energy !== null) {
            $source = $kind === self::KIND_HP ? self::PowerSource($values) : 'fuel';
            $last = ($state['costSource'] ?? '') === $source ? ($state['costLast'] ?? null) : null;
            $state['costSource'] = $source;
            if ($price !== null && $price > 0 && is_numeric($last) && $energy >= $last && $energy - $last < 100) {
                $euro = ($energy - $last) * $price / 100;
                foreach (self::PERIODS as $period) {
                    if (($state[$period]['id'] ?? '') === self::PeriodId($period, $now)) {
                        $state[$period]['cost'] = round(($state[$period]['cost'] ?? 0) + $euro, 4);
                    }
                }
            }
            $state['costLast'] = $energy;
        }

        foreach (self::PERIODS as $period) {
            $id = self::PeriodId($period, $now);
            if (($state[$period]['id'] ?? '') !== $id) {
                if ($period === 'day' && isset($state['day']['id'])) {
                    $state = self::CloseDay($kind, $state, $values);
                }
                $state[$period] = ['id' => $id, 'base' => $readings, 'cost' => 0.0, 'power' => 0.0];
                continue;
            }
            foreach ($readings as $key => $reading) {
                if (!isset($state[$period]['base'][$key]) || $reading < $state[$period]['base'][$key]) {
                    $state[$period]['base'][$key] = $reading;
                }
            }
        }
        if ($outside !== null) {
            $state['day']['outSum'] = round(($state['day']['outSum'] ?? 0) + $outside, 2);
            $state['day']['outN'] = ($state['day']['outN'] ?? 0) + 1;
        }
        return $state;
    }

    /**
     * Adds the electricity since the last call to day, month and year. Counted step by step and not from a base reading,
     * so that the meter may change within a period: until then the heat pump counts, from then on the own meter.
     */
    private static function CountPower(array $state, array $values): array
    {
        foreach (self::PERIODS as $period) {
            if (isset($state[$period]['base']) && !isset($state[$period]['power'])) {
                // state of an older build: so far according to the heat pump
                $state[$period]['power'] = round(self::Delta(self::KIND_HP, 'powerWp', $period, $state, $values) ?? 0.0, 4);
                unset($state['powerSource']);
            }
        }
        $reading = self::Total(self::KIND_HP, 'power', $values);
        if ($reading === null) {
            return $state;
        }
        $step = self::PowerStep($state, $values);
        foreach (self::PERIODS as $period) {
            if (isset($state[$period]['power'])) {
                $state[$period]['power'] = round($state[$period]['power'] + $step, 4);
            }
        }
        $state['powerSource'] = self::PowerSource($values);
        $state['powerLast'] = $reading;
        return $state;
    }

    /** Electricity since the last call – 0 if the meter was changed or reset. */
    private static function PowerStep(array $state, array $values): float
    {
        $reading = self::Total(self::KIND_HP, 'power', $values);
        if ($reading === null || !isset($state['powerLast']) || ($state['powerSource'] ?? '') !== self::PowerSource($values)) {
            return 0.0;
        }
        return max(0.0, $reading - (float) $state['powerLast']);
    }

    /** Name of the meter the electricity comes from at the moment. */
    private static function PowerSource(array $values): string
    {
        if (self::Choice(self::KIND_HP, 'ext', $values) !== null) {
            return self::EXT_KEY . ':' . ($values[self::EXT_ID] ?? '');
        }
        return implode('+', self::Choice(self::KIND_HP, 'powerWp', $values) ?? []);
    }

    /** The finished day as a record in the history, added to its month and year. */
    private static function CloseDay(string $kind, array $state, array $values): array
    {
        $record = self::Record($kind, $state, $values, 'day');
        $record['d'] = $state['day']['id'];
        $days = $state['days'] ?? [];
        $days[] = $record;
        $state['days'] = array_slice($days, -self::KEEP['days']);
        foreach (['months' => 7, 'years' => 4] as $list => $length) {
            $id = substr($record['d'], 0, $length);
            $entries = $state[$list] ?? [];
            $last = count($entries) - 1;
            if ($last < 0 || $entries[$last]['d'] !== $id) {
                $entries[] = ['d' => $id];
                $last++;
            }
            $entries[$last] = self::AddRecord($entries[$last], $record);
            $state[$list] = array_slice($entries, -self::KEEP[$list]);
        }
        return $state;
    }

    /** Sums of a period (energy, starts, costs) as a plain record. */
    private static function Record(string $kind, array $state, array $values, string $period): array
    {
        $record = [];
        $counters = $kind === self::KIND_HP
            ? ['heat' => 'heat', 'power' => 'power', 'heatH' => 'heatHeat', 'powerH' => 'heatPower', 'heatW' => 'dhwHeat', 'powerW' => 'dhwPower', 'defrost' => 'defrost', 'powerWp' => 'powerWp']
            : ['fuelH' => 'fuelHeat', 'fuelW' => 'fuelDhw'];
        foreach ($counters + ['starts' => 'starts', 'runtime' => 'runtime'] as $field => $counter) {
            $delta = self::Delta($kind, $counter, $period, $state, $values);
            if ($delta !== null) {
                $record[$field] = round($delta, 2);
            }
        }
        if (isset($state[$period]['cost'])) {
            $record['cost'] = round((float) $state[$period]['cost'], 2);
        }
        if ($period === 'day' && ($state['day']['outN'] ?? 0) > 0) {
            $record['out'] = round($state['day']['outSum'] / $state['day']['outN'], 1);
            $record['outN'] = $state['day']['outN'];
        }
        return $record;
    }

    private static function AddRecord(array $sum, array $record): array
    {
        foreach ($record as $field => $value) {
            if ($field === 'd' || $field === 'outN') {
                continue;
            }
            if ($field === 'out') {
                // average of the days, weighted by their number of readings
                $n = (int) ($record['outN'] ?? 1);
                $sum['outSum'] = round(($sum['outSum'] ?? 0) + $value * $n, 2);
                $sum['outN'] = ($sum['outN'] ?? 0) + $n;
                $sum['out'] = round($sum['outSum'] / $sum['outN'], 1);
                continue;
            }
            $sum[$field] = round(($sum[$field] ?? 0) + $value, 2);
        }
        return $sum;
    }

    /** Which groups the system can deliver (all counters they need are reported, a price is set for costs). */
    public static function Available(string $kind, array $values, bool $hasPrice = false): array
    {
        $available = [];
        foreach (self::Groups($kind) as $group) {
            $available[$group] = true;
            foreach (self::NEEDS[$group] as $counter) {
                if ($counter === 'cost') {
                    $ok = $hasPrice && self::CostEnergy($kind, $values) !== null;
                } else {
                    $ok = self::Choice($kind, $counter, $values) !== null;
                }
                if (!$ok) {
                    $available[$group] = false;
                }
            }
        }
        return $available;
    }

    /** All results (only those whose counters are reported). Current period = the one the state was updated for. */
    public static function Compute(string $kind, array $state, array $values): array
    {
        $results = [];
        if ($kind === self::KIND_HP) {
            foreach (['' => ['heat', 'power'], 'heat' => ['heatHeat', 'heatPower'], 'dhw' => ['dhwHeat', 'dhwPower'], 'wp' => ['heat', 'powerWp']] as $part => [$heat, $power]) {
                foreach (self::PERIODS as $period) {
                    $results['cop' . $part . '_' . $period] = self::Factor(
                        self::Delta($kind, $heat, $period, $state, $values),
                        self::Delta($kind, $power, $period, $state, $values)
                    );
                }
                // the own meter does not count since commissioning – "total" stays according to the heat pump
                $results['cop' . $part . '_total'] = self::Factor(self::Total($kind, $heat, $values), self::Total($kind, $power === 'power' ? 'powerWp' : $power, $values));
            }
            $results['cop_7d'] = self::Factor(...self::LastDays($kind, $state, $values, 7));
            foreach (self::PERIODS as $period) {
                $heat = self::Delta($kind, 'heat', $period, $state, $values);
                $defrost = self::Delta($kind, 'defrost', $period, $state, $values);
                $results['heat_' . $period] = self::Rounded($heat, 2);
                $results['power_' . $period] = self::Rounded(self::Delta($kind, 'power', $period, $state, $values), 2);
                $results['powerwp_' . $period] = self::Rounded(self::Delta($kind, 'powerWp', $period, $state, $values), 2);
                $results['defrost_' . $period] = self::Rounded($defrost, 2);
                $results['defrostshare_' . $period] = $defrost === null || $heat === null ? null : ($heat > 0 ? round($defrost / $heat * 100, 1) : 0.0);
            }
            unset($results['copwp_month'], $results['copwp_year']);
            if (self::Choice($kind, 'ext', $values) === null) {
                // without an own meter "laut Wärmepumpe" is the same as the main values
                foreach (array_keys($results) as $key) {
                    if (strpos($key, 'wp_') !== false) {
                        unset($results[$key]);
                    }
                }
            }
        } else {
            foreach (self::PERIODS as $period) {
                $heat = self::Delta($kind, 'fuelHeat', $period, $state, $values);
                $dhw = self::Delta($kind, 'fuelDhw', $period, $state, $values);
                $results['fuelheat_' . $period] = self::Rounded($heat, 2);
                $results['fueldhw_' . $period] = self::Rounded($dhw, 2);
                $results['fuel_' . $period] = $heat === null || $dhw === null ? null : round($heat + $dhw, 2);
            }
        }
        foreach (self::PERIODS as $period) {
            if (isset($state[$period]['cost'])) {
                $results['cost_' . $period] = round((float) $state[$period]['cost'], 2);
            }
        }
        $starts = self::Delta($kind, 'starts', 'day', $state, $values);
        $runtime = self::Delta($kind, 'runtime', 'day', $state, $values);
        $results['starts_day'] = $starts === null ? null : (int) round($starts);
        $results['runtime_day'] = $starts === null || $runtime === null ? null : ($starts >= 1 ? round($runtime / $starts, 1) : 0.0);
        return array_filter($results, static function ($value): bool {
            return $value !== null;
        });
    }

    /**
     * Figures for the tile: per period (day, month, year, total) and part (all, heat, dhw) the energies,
     * plus the history of days, months and years (finished ones plus the running one).
     */
    public static function Tile(string $kind, array $state, array $values): array
    {
        $periods = [];
        foreach (array_merge(self::PERIODS, ['total']) as $period) {
            $periods[$period] = $period === 'total' ? self::TotalRecord($kind, $values) : self::Record($kind, $state, $values, $period);
        }
        $today = self::Record($kind, $state, $values, 'day');
        $today['d'] = (string) ($state['day']['id'] ?? date('Y-m-d'));
        $history = [];
        foreach (['days' => 7, 'months' => 12, 'years' => 10] as $list => $count) {
            $entries = $state[$list] ?? [];
            $length = ['days' => 10, 'months' => 7, 'years' => 4][$list];
            $current = substr($today['d'], 0, $length);
            $last = count($entries) - 1;
            if ($list === 'days') {
                $entries[] = $today;
            } elseif ($last >= 0 && $entries[$last]['d'] === $current) {
                $entries[$last] = self::AddRecord($entries[$last], $today);
            } else {
                $entries[] = self::AddRecord(['d' => $current], $today);
            }
            $history[$list] = array_values(array_map(static function (array $entry): array {
                unset($entry['outSum'], $entry['outN']);
                return $entry;
            }, array_slice($entries, -$count)));
        }
        [$heat7, $power7] = self::LastDays($kind, $state, $values, 7);
        return ['periods' => $periods, 'history' => $history, 'cop7' => self::Factor($heat7, $power7), 'since' => (int) ($state['since'] ?? 0)];
    }

    /** Counter readings since commissioning as a record (no costs, no starts per period). */
    private static function TotalRecord(string $kind, array $values): array
    {
        $record = [];
        $counters = $kind === self::KIND_HP
            ? ['heat' => 'heat', 'power' => 'power', 'heatH' => 'heatHeat', 'powerH' => 'heatPower', 'heatW' => 'dhwHeat', 'powerW' => 'dhwPower', 'defrost' => 'defrost', 'powerWp' => 'powerWp']
            : ['fuelH' => 'fuelHeat', 'fuelW' => 'fuelDhw'];
        foreach ($counters as $field => $counter) {
            if ($counter === 'power' && self::Choice($kind, 'ext', $values) !== null) {
                continue; // the own meter does not count since commissioning – "total" stays "laut Wärmepumpe"
            }
            $total = self::Total($kind, $counter, $values);
            if ($total !== null) {
                $record[$field] = round($total, 2);
            }
        }
        if (!isset($record['power']) && isset($record['powerWp'])) {
            $record['power'] = $record['powerWp'];
        }
        return $record;
    }

    /** Heat and electricity of the last n days including today. */
    private static function LastDays(string $kind, array $state, array $values, int $n): array
    {
        $today = self::Record($kind, $state, $values, 'day');
        $heat = $today['heat'] ?? null;
        $power = $today['power'] ?? null;
        if ($heat === null || $power === null) {
            return [null, null];
        }
        foreach (array_slice($state['days'] ?? [], -($n - 1)) as $day) {
            $heat += (float) ($day['heat'] ?? 0);
            $power += (float) ($day['power'] ?? 0);
        }
        return [$heat, $power];
    }

    /** Energy the costs are counted on: electricity (heat pump) or energy input (boiler). */
    private static function CostEnergy(string $kind, array $values): ?float
    {
        if ($kind === self::KIND_HP) {
            return self::Total($kind, 'power', $values);
        }
        $heat = self::Total($kind, 'fuelHeat', $values);
        $dhw = self::Total($kind, 'fuelDhw', $values);
        return $heat === null && $dhw === null ? null : (float) $heat + (float) $dhw;
    }

    /** Heat ÷ electricity, 0 if there is too little electricity to say anything (shown as "–"). */
    public static function Factor(?float $heat, ?float $power): ?float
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

    /** Keys of the first alternative of a counter that is reported ("power" = own meter, else the heat pump). */
    private static function Choice(string $kind, string $counter, array $values): ?array
    {
        if ($counter === 'power') {
            return self::Choice($kind, 'ext', $values) ?? self::Choice($kind, 'powerWp', $values);
        }
        foreach (self::COUNTERS[$kind][$counter] ?? [] as $keys) {
            if (isset($values[$keys[0]]) && is_numeric($values[$keys[0]])) {
                return array_values(array_filter($keys, static function (string $key) use ($values): bool {
                    return isset($values[$key]) && is_numeric($values[$key]);
                }));
            }
        }
        return null;
    }

    private static function Total(string $kind, string $counter, array $values): ?float
    {
        $keys = self::Choice($kind, $counter, $values);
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
    private static function Delta(string $kind, string $counter, string $period, array $state, array $values): ?float
    {
        $keys = self::Choice($kind, $counter, $values);
        $base = $state[$period]['base'] ?? null;
        if ($keys === null || !is_array($base)) {
            return null;
        }
        if ($counter === 'power' && isset($state[$period]['power'])) {
            return $state[$period]['power'] + self::PowerStep($state, $values);
        }
        $sum = 0.0;
        foreach ($keys as $key) {
            $sum += max(0.0, (float) $values[$key] - (float) ($base[$key] ?? $values[$key]));
        }
        return $sum;
    }
}
