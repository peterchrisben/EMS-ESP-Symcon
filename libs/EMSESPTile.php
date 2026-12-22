<?php

declare(strict_types=1);

/**
 * Tile of the gateway (HTML-SDK): overview of the whole system – what the heat source is doing, power,
 * outside/flow/hot water, heating circuits, today's evaluation, fault and maintenance, and the last 24 hours.
 *
 * History: every 10 minutes one point (power as the average of the 10 minutes, temperatures as the last value).
 * The module keeps the points itself in memory (buffer, no write to disk). If the variable of a value is archived
 * in an area, the curve comes from the archive instead – then it is complete also after a restart.
 * The archive is only read, never set up.
 */
trait EMSESPTile
{
    /** Length of one point of the history and of the whole history (seconds). */
    private static int $tileStep = 600;
    private static int $tileSpan = 86400;

    /** Curves of the history: name => key (power of a boiler: burner output in %). */
    private function TileSeries(): array
    {
        return [
            'p'    => $this->IsHeatPump() ? 'boiler.hpcurrpower' : 'boiler.curburnpow',
            'out'  => 'boiler.outdoortemp',
            'flow' => 'boiler.curflowtemp',
            'ret'  => 'boiler.rettemp',
            'dhw'  => 'boiler.dhw.curtemp'
        ];
    }

    /** After a message: count the 10 minutes on, send the tile soon (several topics arrive together). */
    private function TileCollect(): void
    {
        $now = time();
        $slot = intdiv($now, self::$tileStep) * self::$tileStep;
        $acc = json_decode($this->GetBuffer('TileAcc'), true);
        if (!is_array($acc) || !isset($acc['slot'])) {
            $acc = ['slot' => $slot, 'n' => 0, 'p' => 0.0, 'k' => []];
        }
        if ($acc['slot'] !== $slot) {
            $this->TileClosePoint($acc);
            $acc = ['slot' => $slot, 'n' => 0, 'p' => 0.0, 'k' => []];
        }
        $power = $this->TileNumber($this->TileSeries()['p']);
        if ($power !== null) {
            $acc['n']++;
            $acc['p'] += $power;
        }
        $kind = $this->TileKind();
        $acc['k'][$kind] = ($acc['k'][$kind] ?? 0) + 1;
        $this->SetBuffer('TileAcc', json_encode($acc));
        if ($this->GetTimerInterval('Tile') === 0) {
            $this->SetTimerInterval('Tile', 2000);
        }
    }

    /** Puts the finished 10 minutes into the history: [start, power, kind, outside, flow, return, hot water]. */
    private function TileClosePoint(array $acc): void
    {
        if (($acc['n'] ?? 0) === 0 && ($acc['k'] ?? []) === []) {
            return;
        }
        $kinds = $acc['k'] ?? [];
        arsort($kinds);
        $series = $this->TileSeries();
        $point = [
            (int) $acc['slot'],
            $acc['n'] > 0 ? round($acc['p'] / $acc['n'], 1) : null,
            (string) (array_key_first($kinds) ?? ''),
            $this->TileNumber($series['out']),
            $this->TileNumber($series['flow']),
            $this->TileNumber($series['ret']),
            $this->TileNumber($series['dhw'])
        ];
        $history = json_decode($this->GetBuffer('TileHistory'), true);
        $history = is_array($history) ? $history : [];
        $history[] = $point;
        $from = time() - self::$tileSpan;
        $history = array_values(array_filter($history, static function (array $entry) use ($from): bool {
            return $entry[0] >= $from;
        }));
        $this->SetBuffer('TileHistory', json_encode($history));
        $this->SetBuffer('TileArchive', ''); // read the archive again with the next sending
    }

    /** Sends the current state to all open tiles. */
    private function TileSend(): void
    {
        $this->SetTimerInterval('Tile', 0);
        $this->UpdateVisualizationValue(json_encode($this->TileData(), self::JSON_FLAGS));
    }

    /** First display of a tile: the page (module.html of the gateway) with the current state. */
    private function TileHtml(string $html): string
    {
        $data = json_encode($this->TileData(), self::JSON_FLAGS | JSON_HEX_TAG | JSON_HEX_AMP);
        return str_replace('</body>', '<script>handleMessage(' . json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP) . ');</script></body>', $html);
    }

    /** Everything the tile shows, as plain values – the page only draws. */
    private function TileData(): array
    {
        $values = $this->Values();
        $heatPump = $this->IsHeatPump();
        $connected = $this->GetStatus() === 102 && (int) $this->GetBuffer('LastMessage') > 0;
        $kind = $connected ? $this->TileKind() : 'offline';

        $sub = [];
        if ($heatPump && ($speed = $this->TileNumber('boiler.hpcompspd')) !== null) {
            $sub[] = sprintf($this->Translate('Compressor %s %%'), $this->Number($speed, 0));
        }
        $measured = $heatPump ? $this->ExtPower() : null;
        if ($measured !== null) {
            $sub[] = $this->Translate('measured');
        }
        $sub[] = $connected ? $this->Translate('connected') : $this->StatusText();

        $data = [
            'dec'   => $this->Translate('.'),
            'l'     => $this->TileLabels(),
            'kind'  => $kind,
            'state' => $this->TileKindText($kind),
            'sub'   => implode(' · ', $sub),
            'p'     => $measured ?? $this->TileNumber($this->TileSeries()['p']),
            'pUnit' => $heatPump ? 'W' : '%',
            'speed' => $heatPump ? $this->TileNumber('boiler.hpcompspd') : $this->TileNumber('boiler.curburnpow'),
            'out'   => $this->TileNumber('boiler.outdoortemp'),
            'damp'  => $this->TileNumber('thermostat.dampedoutdoortemp'),
            'flow'  => $this->TileNumber('boiler.curflowtemp'),
            'ret'   => $this->TileNumber('boiler.rettemp'),
            'dhw'   => $this->TileNumber('boiler.dhw.curtemp'),
            'dhwSet' => $this->TileNumber('boiler.dhw.settemp') ?? $this->TileNumber('thermostat.dhw.settemp'),
            'dhwMode' => $this->TileText('thermostat.dhw.mode'),
            'hc'    => $this->TileCircuits(),
            'today' => $this->TileToday(),
            'energy' => $this->TileEnergy(),
            'fault' => $this->TileFault(),
            'maint' => $this->HasMaintenance() ? $this->MaintenanceText() : '',
            'press' => $this->TileNumber('boiler.syspress'),
            'hist'  => $this->TileHistory()
        ];
        if (!array_key_exists('boiler.dhw.curtemp', $values)) {
            $data['dhw'] = null;
        }
        return $data;
    }

    /** What the heat source is doing: heat, dhw, defrost, cool, pool, alarm, standby. */
    private function TileKind(): string
    {
        $values = $this->Values();
        if (isset($values['boiler.hpactivity'])) {
            // Order of EMS-ESP: off, heating, cooling, hot water, pool, pool heating, defrost, compressor alarm
            $index = $this->EnumIndex('boiler.hpactivity', $values['boiler.hpactivity']);
            if ($index !== null) {
                return ['standby', 'heat', 'cool', 'dhw', 'pool', 'pool', 'defrost', 'alarm'][$index] ?? 'standby';
            }
            $text = mb_strtolower((string) $values['boiler.hpactivity']);
            foreach (['defrost' => '/abtau|defrost/', 'dhw' => '/warm|hot|dhw/', 'cool' => '/kühl|cool/', 'pool' => '/pool/', 'alarm' => '/alarm/', 'heat' => '/heiz|heat/'] as $kind => $pattern) {
                if (preg_match($pattern . 'u', $text)) {
                    return $kind;
                }
            }
            return 'standby';
        }
        if (isset($values['boiler.tapwateractive']) && $this->ToBool($values['boiler.tapwateractive'])) {
            return 'dhw';
        }
        if (isset($values['boiler.heatingactive']) && $this->ToBool($values['boiler.heatingactive'])) {
            return 'heat';
        }
        return 'standby';
    }

    private function TileKindText(string $kind): string
    {
        switch ($kind) {
            case 'heat':
                return $this->Translate('Heating');
            case 'dhw':
                return $this->Translate('Hot water');
            case 'defrost':
                return $this->Translate('Defrosting');
            case 'cool':
                return $this->Translate('Cooling');
            case 'pool':
                return $this->Translate('Pool');
            case 'alarm':
                return $this->Translate('Compressor alarm');
            case 'offline':
                return $this->Translate('No connection');
        }
        return $this->Translate('Standby');
    }

    /** Heating circuits the system reports. */
    private function TileCircuits(): array
    {
        $circuits = [];
        for ($i = 1; $i <= 8; $i++) {
            $hc = 'hc' . $i;
            if ($this->AreaKeys('Hc' . $i) === []) {
                continue;
            }
            $mixed = $this->TileNumber('mixer.' . $hc . '.flowtemphc') !== null;
            $type = $this->TileText('thermostat.' . $hc . '.heatingtype');
            $circuits[] = [
                'name'  => $this->AreaCaption('Hc' . $i),
                'mode'  => trim(implode(' · ', array_filter([$this->TileText('thermostat.' . $hc . '.mode'), $this->TileText('thermostat.' . $hc . '.hpoperatingstate')]))),
                'floor' => (bool) preg_match('/fu(ß|ss)boden|floor|vloer/iu', $type),
                'room'  => $this->TileNumber('thermostat.' . $hc . '.seltemp'),
                'flow'  => $mixed ? $this->TileNumber('mixer.' . $hc . '.flowtemphc') : $this->TileNumber('thermostat.' . $hc . '.targetflowtemp'),
                'set'   => $mixed ? $this->TileNumber('mixer.' . $hc . '.flowsettemp') : null,
                'calc'  => !$mixed,
                'valve' => $this->TileNumber('mixer.' . $hc . '.valvestatus')
            ];
        }
        return $circuits;
    }

    /** Evaluation of today: heat pump performance factor, heat and electricity; boiler energy input; starts. */
    private function TileToday(): ?array
    {
        if (!$this->HasBoiler()) {
            return null;
        }
        $kind = $this->StatsKind();
        $results = EMSESPStats::Compute($kind, $this->StatsState(), $this->StatsValues());
        $minutes = (int) ($this->HeatSettings()['CyclesMinutes'] ?? 0);
        $starts = $results['starts_day'] ?? null;
        $runtime = $results['runtime_day'] ?? null;
        $today = [
            'kind'    => $kind,
            'starts'  => $starts,
            'runtime' => $runtime,
            'cycling' => $minutes > 0 && $starts !== null && $starts >= 4 && $runtime !== null && $runtime < $minutes,
            'cost'    => $this->StatsPrice() !== null ? ($results['cost_day'] ?? null) : null
        ];
        if ($kind === EMSESPStats::KIND_HP) {
            if (!isset($results['heat_day'], $results['power_day'])) {
                return null;
            }
            $today += ['cop' => $results['cop_day'] ?? null, 'heat' => $results['heat_day'], 'power' => $results['power_day']];
        } else {
            $today += ['fuel' => $results['fuel_day'] ?? null, 'fuelHeat' => $results['fuelheat_day'] ?? null, 'fuelDhw' => $results['fueldhw_day'] ?? null];
        }
        return $today;
    }

    /** Page "Energie": periods, parts and history (see EMSESPStats::Tile). */
    private function TileEnergy(): ?array
    {
        if (!$this->HasBoiler()) {
            return null;
        }
        $kind = $this->StatsKind();
        $values = $this->StatsValues();
        $energy = EMSESPStats::Tile($kind, $this->StatsState(), $values);
        $energy['kind'] = $kind;
        $energy['ext'] = isset($values[EMSESPStats::EXT_KEY]);
        $energy['price'] = $this->StatsPrice() !== null;
        $energy['sinceText'] = $energy['since'] > 0 ? date('d.m.Y', $energy['since']) : '';
        return $energy;
    }

    /** A fault reported by the system right now, or a new one of the last 24 hours. */
    private function TileFault(): ?array
    {
        $now = $this->ErrorCode();
        if ($now !== '') {
            return ['code' => $now, 'text' => '', 'time' => ''];
        }
        foreach ($this->FaultLog() as $entry) {
            if (!empty($entry['initial'])) {
                continue;
            }
            if (time() - (int) $entry['time'] > self::$tileSpan) {
                break;
            }
            return [
                'code' => $entry['device'] . ': ' . EMSESPFaults::CodeText($entry),
                'text' => (string) ($entry['title'] ?? ''),
                'time' => date('H:i', (int) $entry['time'])
            ];
        }
        return null;
    }

    /**
     * The last 24 hours, one point per 10 minutes: {from, step, p, k, out, flow, ret, dhw}.
     * Archive first (if the variable is archived in an area), else the module's own points.
     */
    private function TileHistory(): array
    {
        $step = self::$tileStep;
        $end = intdiv(time(), $step) * $step;
        $from = $end - self::$tileSpan;
        $own = [];
        $history = json_decode($this->GetBuffer('TileHistory'), true);
        foreach (is_array($history) ? $history : [] as $point) {
            $own[(int) $point[0]] = $point;
        }
        $archive = $this->TileArchive($from, $end);
        $columns = ['p' => 1, 'out' => 3, 'flow' => 4, 'ret' => 5, 'dhw' => 6];
        $result = ['from' => $from, 'step' => $step, 'k' => []];
        foreach ($columns as $name => $column) {
            $result[$name] = [];
        }
        for ($slot = $from; $slot < $end; $slot += $step) {
            foreach ($columns as $name => $column) {
                $result[$name][] = $archive[$name][$slot] ?? ($own[$slot][$column] ?? null);
            }
            $result['k'][] = $own[$slot][2] ?? '';
        }
        $result['arch'] = array_keys(array_filter($archive));
        return $result;
    }

    /** Points from the archive per curve: name => [slot => value]; cached until the next 10 minutes. */
    private function TileArchive(int $from, int $end): array
    {
        $cache = json_decode($this->GetBuffer('TileArchive'), true);
        if (is_array($cache) && ($cache['end'] ?? 0) === $end) {
            return $cache['data'];
        }
        $data = [];
        $archives = IPS_GetInstanceListByModuleID(EMSESPGUID::ARCHIVE);
        if ($archives !== [] && function_exists('AC_GetAggregatedValues')) {
            $areas = $this->AreaInstances();
            foreach ($this->TileSeries() as $name => $key) {
                $area = $areas[$this->Area($key)] ?? 0;
                $id = $area > 0 ? @IPS_GetObjectIDByIdent(EMSESPCatalog::Ident($key), $area) : false;
                if ($id === false || !AC_GetLoggingStatus($archives[0], $id)) {
                    continue;
                }
                $points = [];
                // 5-minute aggregation, two of them make one point (average)
                foreach (@AC_GetAggregatedValues($archives[0], $id, 5, $from, $end - 1, 0) ?: [] as $row) {
                    $slot = intdiv((int) $row['TimeStamp'], self::$tileStep) * self::$tileStep;
                    $points[$slot][] = (float) $row['Avg'];
                }
                $data[$name] = array_map(static function (array $list): float {
                    return round(array_sum($list) / count($list), 1);
                }, $points);
            }
        }
        $this->SetBuffer('TileArchive', json_encode(['end' => $end, 'data' => $data]));
        return $data;
    }

    private function TileNumber(string $key): ?float
    {
        $value = $this->Values()[$key] ?? null;
        return is_numeric($value) ? (float) $value : null;
    }

    private function TileText(string $key): string
    {
        $values = $this->Values();
        if (!array_key_exists($key, $values)) {
            return '';
        }
        // EMS-ESP sends texts in its own language – shown as they are; numbers (index) via the list of the API
        $raw = $values[$key];
        if (is_string($raw) && trim($raw) !== '' && !is_numeric($raw)) {
            return trim($raw);
        }
        return $this->FormatValue($key, $this->Convert($key, $raw));
    }

    /** Texts of the tile (the page has none of its own). */
    private function TileLabels(): array
    {
        return [
            'out'     => $this->Translate('Outside'),
            'flow'    => $this->Translate('Flow'),
            'dhw'     => $this->Translate('Hot water'),
            'dhwShort' => $this->Translate('HW'),
            'damped'  => $this->Translate('damped %s'),
            'set'     => $this->Translate('set %s'),
            'calc'    => $this->Translate('flow calc. %s'),
            'flowHc'  => $this->Translate('flow %s'),
            'mixer'   => $this->Translate('mixer'),
            'today'   => $this->Translate('Today'),
            'cop'     => $this->Translate('performance factor'),
            'starts'  => $this->Translate('%s starts'),
            'elec'    => $this->Translate('electricity'),
            'env'     => $this->Translate('from the environment'),
            'heat'    => $this->Translate('= heat %s'),
            'noFault' => $this->Translate('No fault'),
            'fault'   => $this->Translate('Fault'),
            'maint'   => $this->Translate('maintenance %s'),
            'hist'    => $this->Translate('Power 24 h'),
            'histMax' => $this->Translate('max %s'),
            'now'     => $this->Translate('now'),
            'filling' => $this->Translate('The curve fills up over the day.'),
            'tabMain' => $this->Translate('Overview'),
            'tabEnergy' => $this->Translate('Energy'),
            'pDay'    => $this->Translate('Today'),
            'pMonth'  => $this->Translate('Month'),
            'pYear'   => $this->Translate('Year'),
            'pTotal'  => $this->Translate('Total'),
            'partAll' => $this->Translate('All'),
            'partHeat' => $this->Translate('Heating'),
            'partDhw' => $this->Translate('Hot water'),
            'copName' => $this->Translate('performance factor'),
            'copEms'  => $this->Translate('(in EMS-ESP: COP)'),
            'meter'   => $this->Translate('(meter)'),
            'wpSays'  => $this->Translate('according to heat pump: electricity %s · %s'),
            'defrost' => $this->Translate('of which defrosting %s'),
            'costs'   => $this->Translate('Heating costs'),
            'history' => $this->Translate('History'),
            'hDay'    => $this->Translate('Day'),
            'cop7'    => $this->Translate('7 days: performance factor %s'),
            'avgOut'  => $this->Translate('Ø %s outside'),
            'input'   => $this->Translate('energy input'),
            'perStart' => $this->Translate('Ø %s per start'),
            'noData'  => $this->Translate('No figures yet – they come with the next messages of the heat source.'),
            'since'   => $this->Translate('counted since %s'),
            'todayW'  => $this->Translate('today')
        ];
    }
}
