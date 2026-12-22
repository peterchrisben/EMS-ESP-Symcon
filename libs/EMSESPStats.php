<?php

declare(strict_types=1);

/**
 * Evaluation of the heat source. Nothing is counted or stored by the module: every figure of a period comes from the
 * archive of Symcon (counters of EMS-ESP archived there as counter), "total" directly from the counters EMS-ESP reports.
 * Not archived = no figure and no chart. The archive is only read (EMSESPArchive), never set up.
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

    /** Ticked from the start in a new area "Auswertung". */
    public const DEFAULTS = [
        self::KIND_HP     => ['cop_day', 'cop_month', 'cop_total', 'starts_day', 'runtime_day'],
        self::KIND_BOILER => ['fuel_day', 'fuel_month', 'starts_day', 'runtime_day']
    ];

    /** Column "Group" of the list. */
    public const GROUP_NAMES = [
        'Cop' => 'Performance factor', 'Split' => 'Heating/hot water apart', 'Energy' => 'Heat and electricity', 'Defrost' => 'Defrosting',
        'Fuel' => 'Energy input', 'Cost' => 'Heating costs', 'Compare' => 'According to heat pump', 'Cycles' => 'Cycles'
    ];

    public const PERIODS = ['day', 'month', 'year'];

    /** Below this much electricity in a period no performance factor is shown (a few watt-hours give silly ratios). */
    public const MIN_POWER_KWH = 0.2;

    /** Bars in the history of the tile (running one included). */
    public const HISTORY = ['day' => 7, 'month' => 12, 'year' => 10];

    /** Key of the own electricity meter in the values (put there by the gateway). */
    public const EXT_KEY = 'ext.power';

    /** Fields of a record: required counters first, then optional ones (only if archived for the same time). */
    private const PARTS = [
        self::KIND_HP => [
            [['heat' => 'heat', 'power' => 'power'], ['defrost' => 'defrost', 'powerWp' => 'powerWp']],
            [['heatH' => 'heatHeat', 'powerH' => 'heatPower'], []],
            [['heatW' => 'dhwHeat', 'powerW' => 'dhwPower'], []]
        ],
        self::KIND_BOILER => [
            [['fuelH' => 'fuelHeat', 'fuelW' => 'fuelDhw'], []]
        ]
    ];

    /** Counters whose archives begin within this time (seconds) count as begun together. */
    private const SAME_START = 600;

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

    /** Ident prefix of the variables. */
    public const IDENT = 'calc_';

    /** Key of a result in the list of an area (never collides with an EMS-ESP key, those start with the device). */
    public const LIST_PREFIX = 'calc.';

    /** Groups of a kind. */
    public static function Groups(string $kind): array
    {
        return self::GROUPS[$kind] ?? [];
    }

    /** Which groups the system can deliver at all (counters reported, price set) – says nothing about the archive. */
    public static function Available(string $kind, array $values, bool $hasPrice = false): array
    {
        $available = [];
        foreach (self::Groups($kind) as $group) {
            $available[$group] = true;
            foreach (self::NEEDS[$group] as $counter) {
                if ($counter === 'cost') {
                    $ok = $hasPrice;
                    foreach (self::CostCounters($kind) as $energy) {
                        $ok = $ok && self::Choice($kind, $energy, $values) !== null;
                    }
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

    /** Counters the switched-on groups read from the archive ("power" = own meter or heat pump). */
    public static function CountersOf(string $kind, array $groups): array
    {
        $counters = [];
        foreach ($groups as $group) {
            foreach (self::NEEDS[$group] ?? [] as $counter) {
                foreach ($counter === 'cost' ? self::CostCounters($kind) : [$counter] as $name) {
                    $counters[$name] = true;
                }
            }
        }
        return array_keys($counters);
    }

    /**
     * Everything from the archive.
     *
     * @param array $ids   EMS-ESP key (or EXT_KEY) => variable, only created ones
     * @param array $price ['fixed' => ct/kWh] or ['var' => variable, 'factor' => to ct, 'now' => ct/kWh] or []
     * @param array $costs finished hours of the costs (kept in memory until the next hour, see VariableCosts)
     *
     * @return array Results, Tile {periods, history, cop7, since}, Counters {counter => [[key, state]]}
     */
    public static function Evaluate(string $kind, array $values, array $ids, EMSESPArchive $archive, int $now, array $price = [], int $outside = 0, array &$costs = []): array
    {
        $sources = [];
        $counters = [];
        foreach (array_merge(array_keys(self::COUNTERS[$kind]), $kind === self::KIND_HP ? ['power'] : []) as $counter) {
            [$sources[$counter], $counters[$counter]] = self::Source($kind, $counter, $values, $ids, $archive);
        }

        $periods = [];
        foreach (self::PERIODS as $period) {
            $periods[$period] = self::Record($kind, $sources, $archive, $period, self::Begin($period, $now), $now);
        }
        $periods['total'] = self::TotalRecord($kind, $values);

        $cost = self::Costs($kind, $sources, $archive, $periods, $price, $now, $costs);
        foreach ($cost as $period => $euro) {
            $periods[$period]['cost'] = $euro;
        }

        $history = [];
        foreach (self::HISTORY as $period => $count) {
            $list = [];
            for ($back = $count - 1; $back >= 0; $back--) {
                $begin = self::Begin($period, $now, $back);
                $record = $back === 0 ? $periods[$period] : self::Record($kind, $sources, $archive, $period, $begin, self::Begin($period, $now, $back - 1) - 1);
                unset($record['cost']);
                if ($record === []) {
                    continue; // not archived yet
                }
                $record['d'] = date(['day' => 'Y-m-d', 'month' => 'Y-m', 'year' => 'Y'][$period], $begin);
                $record['now'] = $back === 0;
                $average = $outside > 0 ? $archive->Average($outside, $period, $begin) : null;
                if ($average !== null) {
                    $record['out'] = round($average, 1);
                }
                $list[] = $record;
            }
            $history[$period . 's'] = $list;
        }

        $cycles = self::Part(['starts' => 'starts', 'runtime' => 'runtime'], [], $sources, $archive, 'day', self::Begin('day', $now), $now);
        $since = 0;
        foreach (array_values(self::PARTS[$kind][0][0]) as $counter) {
            foreach ($sources[$counter] ?? [] as $id) {
                $since = max($since, $archive->First($id));
            }
        }
        [$heat7, $power7] = self::LastDays($history['days']);
        return [
            'Results'  => self::Results($kind, $values, $periods, $cycles, self::Factor($heat7, $power7)),
            'Tile'     => ['periods' => $periods, 'history' => $history, 'cop7' => self::Factor($heat7, $power7), 'since' => $periods['day'] === [] ? 0 : $since],
            'Counters' => $counters
        ];
    }

    /** Flat results for the variables; what is not archived is missing. */
    private static function Results(string $kind, array $values, array $periods, array $cycles, ?float $cop7): array
    {
        $results = [];
        foreach (self::PERIODS as $period) {
            $r = $periods[$period];
            if ($kind === self::KIND_HP) {
                $results['cop_' . $period] = self::Factor($r['heat'] ?? null, $r['power'] ?? null);
                $results['copheat_' . $period] = self::Factor($r['heatH'] ?? null, $r['powerH'] ?? null);
                $results['copdhw_' . $period] = self::Factor($r['heatW'] ?? null, $r['powerW'] ?? null);
                $results['heat_' . $period] = $r['heat'] ?? null;
                $results['power_' . $period] = $r['power'] ?? null;
                $results['defrost_' . $period] = $r['defrost'] ?? null;
                $results['defrostshare_' . $period] = isset($r['defrost'], $r['heat']) ? ($r['heat'] > 0 ? round($r['defrost'] / $r['heat'] * 100, 1) : 0.0) : null;
                $results['powerwp_' . $period] = $r['powerWp'] ?? null;
            } else {
                $results['fuelheat_' . $period] = $r['fuelH'] ?? null;
                $results['fueldhw_' . $period] = $r['fuelW'] ?? null;
                $results['fuel_' . $period] = isset($r['fuelH'], $r['fuelW']) ? round($r['fuelH'] + $r['fuelW'], 2) : null;
            }
            $results['cost_' . $period] = $r['cost'] ?? null;
        }
        if ($kind === self::KIND_HP) {
            $total = $periods['total'];
            $results['cop_7d'] = $cop7;
            // the own meter does not count since commissioning – "total" stays according to the heat pump
            $results['cop_total'] = self::Factor($total['heat'] ?? null, $total['power'] ?? null);
            $results['copheat_total'] = self::Factor($total['heatH'] ?? null, $total['powerH'] ?? null);
            $results['copdhw_total'] = self::Factor($total['heatW'] ?? null, $total['powerW'] ?? null);
            if (self::Choice($kind, 'ext', $values) !== null) {
                $results['copwp_day'] = self::Factor($periods['day']['heat'] ?? null, $periods['day']['powerWp'] ?? null);
                $results['copwp_total'] = $results['cop_total'];
            }
        }
        if ($cycles !== []) {
            $results['starts_day'] = (int) round($cycles['starts']);
            $results['runtime_day'] = $cycles['starts'] >= 1 ? round($cycles['runtime'] / $cycles['starts'], 1) : 0.0;
        }
        return array_filter($results, static function ($value): bool {
            return $value !== null;
        });
    }

    /**
     * Variables of a counter that are read from the archive, and the state of each: ok, off (not archived), type
     * (archived as standard), missing (variable not created). Null if one of them is not ready. A further key
     * (electric heater, cooling, pool) is only needed once it has counted something.
     */
    private static function Source(string $kind, string $counter, array $values, array $ids, EMSESPArchive $archive): array
    {
        if ($counter === 'power') {
            $counter = self::Choice($kind, 'ext', $values) !== null ? 'ext' : 'powerWp';
        }
        $first = null;
        foreach (self::COUNTERS[$kind][$counter] ?? [] as $keys) {
            if (!is_numeric($values[$keys[0]] ?? null)) {
                continue;
            }
            $states = [];
            $variables = [];
            foreach ($keys as $index => $key) {
                if ($index > 0 && (float) ($values[$key] ?? 0) <= 0) {
                    continue;
                }
                $id = $ids[$key] ?? 0;
                $states[] = [$key, $archive->State($id)];
                $variables[] = $id;
            }
            if (array_filter($states, static function (array $state): bool { return $state[1] !== 'ok'; }) === []) {
                return [$variables, $states];
            }
            $first = $first ?? $states;
        }
        return [null, $first ?? []];
    }

    /** Figures of one period; [] if nothing is archived for it. */
    private static function Record(string $kind, array $sources, EMSESPArchive $archive, string $period, int $begin, int $end): array
    {
        $record = [];
        foreach (self::PARTS[$kind] as [$required, $optional]) {
            $record += self::Part($required, $optional, $sources, $archive, $period, $begin, $end);
        }
        return $record;
    }

    /**
     * Counters that belong together (e.g. heat and electricity) – always over the same time: if one archive begins
     * later within the period, all of them count from there on. Otherwise the ratio would be wrong.
     */
    private static function Part(array $required, array $optional, array $sources, EMSESPArchive $archive, string $period, int $begin, int $end): array
    {
        $firsts = [];
        foreach ($required as $counter) {
            if (empty($sources[$counter])) {
                return [];
            }
            foreach ($sources[$counter] as $id) {
                $firsts[] = $archive->First($id);
            }
        }
        $start = max($firsts);
        if (min($firsts) <= 0 || $start > $end) {
            return [];
        }
        $whole = $start - max($begin, min($firsts)) <= self::SAME_START;
        $from = $whole ? $begin : (int) ceil($start / 3600) * 3600;
        if ($from > $end) {
            return [];
        }
        $record = [];
        foreach ($required as $field => $counter) {
            $record[$field] = round($whole ? $archive->Period($sources[$counter], $period, $begin) : $archive->Growth($sources[$counter], $from, $end), 2);
        }
        foreach ($optional as $field => $counter) {
            foreach ($sources[$counter] ?? [0] as $id) {
                if ($id === 0 || $archive->First($id) <= 0 || $archive->First($id) > max($from, $start) + self::SAME_START) {
                    continue 2;
                }
            }
            $record[$field] = round($whole ? $archive->Period($sources[$counter], $period, $begin) : $archive->Growth($sources[$counter], $from, $end), 2);
        }
        return $record;
    }

    /** Costs of day, month and year in euro. */
    private static function Costs(string $kind, array $sources, EMSESPArchive $archive, array $periods, array $price, int $now, array &$cache): array
    {
        $ids = [];
        foreach (self::CostCounters($kind) as $counter) {
            if (empty($sources[$counter])) {
                return [];
            }
            $ids = array_merge($ids, $sources[$counter]);
        }
        $costs = [];
        if (isset($price['fixed'])) {
            foreach (self::PERIODS as $period) {
                $record = $periods[$period];
                $energy = $kind === self::KIND_HP ? ($record['power'] ?? null) : (isset($record['fuelH'], $record['fuelW']) ? $record['fuelH'] + $record['fuelW'] : null);
                if ($energy !== null) {
                    $costs[$period] = round($energy * $price['fixed'] / 100, 2);
                }
            }
            return $costs;
        }
        if (!isset($price['var']) || !$archive->IsLogged($price['var']) || $archive->First($price['var']) <= 0) {
            return [];
        }
        // Price variable: energy of each hour × average price of this hour. Finished hours stay in memory until the next hour.
        $hour = $now - $now % 3600;
        $signature = md5(json_encode([$ids, $price['var'], $price['factor'], $hour]));
        if (($cache['signature'] ?? '') !== $signature) {
            $begins = [];
            foreach (self::PERIODS as $period) {
                $begins[$period] = self::Begin($period, $now);
            }
            $sums = array_fill_keys(self::PERIODS, 0.0);
            $prices = $archive->Rows($price['var'], EMSESPArchive::HOUR, $begins['year'], $hour - 1);
            foreach ($ids as $id) {
                foreach ($archive->Rows($id, EMSESPArchive::HOUR, $begins['year'], $hour - 1) as $time => $energy) {
                    if (!isset($prices[$time])) {
                        continue; // price not archived yet
                    }
                    foreach ($begins as $period => $begin) {
                        if ($time >= $begin) {
                            $sums[$period] += $energy * $prices[$time] * $price['factor'] / 100;
                        }
                    }
                }
            }
            $cache = ['signature' => $signature, 'sums' => $sums];
        }
        $running = 0.0;
        foreach ($ids as $id) {
            $running += array_sum($archive->Rows($id, EMSESPArchive::HOUR, $hour, $now));
        }
        foreach (self::PERIODS as $period) {
            $costs[$period] = round($cache['sums'][$period] + $running * $price['now'] / 100, 2);
        }
        return $costs;
    }

    /** Counters the costs are counted on: electricity (heat pump) or energy input (boiler). */
    private static function CostCounters(string $kind): array
    {
        return $kind === self::KIND_HP ? ['power'] : ['fuelHeat', 'fuelDhw'];
    }

    /** Counter readings since commissioning, directly from EMS-ESP. */
    private static function TotalRecord(string $kind, array $values): array
    {
        $record = [];
        $fields = $kind === self::KIND_HP
            ? ['heat' => 'heat', 'power' => 'powerWp', 'heatH' => 'heatHeat', 'powerH' => 'heatPower', 'heatW' => 'dhwHeat', 'powerW' => 'dhwPower', 'defrost' => 'defrost']
            : ['fuelH' => 'fuelHeat', 'fuelW' => 'fuelDhw'];
        foreach ($fields as $field => $counter) {
            $keys = self::Choice($kind, $counter, $values);
            if ($keys === null) {
                continue;
            }
            $sum = 0.0;
            foreach ($keys as $key) {
                $sum += (float) $values[$key];
            }
            $record[$field] = round($sum, 2);
        }
        return $record;
    }

    /** Heat and electricity of the last 7 days including today. */
    private static function LastDays(array $days): array
    {
        $heat = null;
        $power = null;
        foreach ($days as $day) {
            if (isset($day['heat'], $day['power'])) {
                $heat += $day['heat'];
                $power += $day['power'];
            }
        }
        return [$heat, $power];
    }

    /** Start of the period a time falls in, or of the one n periods before. */
    public static function Begin(string $period, int $time, int $back = 0): int
    {
        $year = (int) date('Y', $time);
        $month = (int) date('n', $time);
        switch ($period) {
            case 'day':
                return mktime(0, 0, 0, $month, (int) date('j', $time) - $back, $year);
            case 'month':
                return mktime(0, 0, 0, $month - $back, 1, $year);
        }
        return mktime(0, 0, 0, 1, 1, $year - $back);
    }

    /** Heat ÷ electricity, 0 if there is too little electricity to say anything (shown as "–"). */
    public static function Factor(?float $heat, ?float $power): ?float
    {
        if ($heat === null || $power === null) {
            return null;
        }
        return $power >= self::MIN_POWER_KWH ? round($heat / $power, 2) : 0.0;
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
}
