<?php

declare(strict_types=1);

/**
 * Gateway: the warnings "Heating is cycling" and "Many starts" (section "Messages").
 *
 * Up to build 24 they were set in the area "Auswertung" (up to build 17 in the area "Wärmepumpe/Kessel"). A module must
 * not write the properties of the user, so the old settings stay in force until the user has taken them over here:
 * the button fills the fields, "Apply changes" saves them (attribute WarningsHere).
 */
trait EMSESPWarnings
{
    /** The warning "minutes per start" needs this many starts a day. */
    private static int $cyclesMinStarts = 4;

    private function RegisterWarnings(): void
    {
        $this->RegisterPropertyInteger('CyclesMinutes', 0);    // warning below this many minutes per start, 0 = off
        $this->RegisterPropertyInteger('StartsWarning', 0);    // warning from this many starts per day, 0 = off
        $this->RegisterAttributeBoolean('WarningsHere', false); // set once a limit was saved here: the old settings are done with
        $this->RegisterAttributeString('StartsWarned', '{}');  // day, starts and kinds of the last warnings (for the all-clear)
    }

    /** After "Apply changes": a limit set here ends the old settings of the area for good. */
    private function MaintainWarnings(): void
    {
        if (!$this->ReadAttributeBoolean('WarningsHere') && ($this->ReadPropertyInteger('CyclesMinutes') > 0 || $this->ReadPropertyInteger('StartsWarning') > 0)) {
            $this->WriteAttributeBoolean('WarningsHere', true);
        }
    }

    /** Area whose settings of build 24 or older are still in force, 0 = none. */
    private function OldWarningsArea(): int
    {
        $area = (int) ($this->HeatSettings()['Instance'] ?? 0);
        if ($area === 0 || $this->ReadAttributeBoolean('WarningsHere')) {
            return 0;
        }
        return (int) IPS_GetProperty($area, 'CyclesMinutes') > 0 || (int) IPS_GetProperty($area, 'StartsWarning') > 0 ? $area : 0;
    }

    /** Limits, push switches and texts in force: those set here, or the old ones of the area. */
    private function WarningSettings(): array
    {
        $area = $this->OldWarningsArea();
        $settings = [];
        foreach (['CyclesMinutes', 'StartsWarning', 'StartsPush', 'StartsPushTitle', 'StartsPushText', 'ManyPush', 'ManyPushTitle', 'ManyPushText'] as $name) {
            $settings[$name] = IPS_GetProperty($area > 0 ? $area : $this->InstanceID, $name);
        }
        return $settings;
    }

    /** Button: fills the fields with the old settings; they are saved with "Apply changes". */
    private function TakeOverWarnings(): void
    {
        if ($this->OldWarningsArea() === 0) {
            return;
        }
        $settings = $this->WarningSettings();
        foreach (['Starts', 'Many'] as $name) {
            // without placeholders filled in: an empty field or a former default text becomes the default text of today
            [$settings[$name . 'PushTitle'], $settings[$name . 'PushText']] = $this->PushTemplate($name, (string) $settings[$name . 'PushTitle'], (string) $settings[$name . 'PushText']);
        }
        foreach ($settings as $name => $value) {
            $this->UpdateFormField($name, 'value', $value);
        }
        $this->UpdateFormField('OldWarningsInfo', 'caption', $this->Translate('Filled in above – now "Apply changes".'));
    }

    private function OldWarningsText(int $area): string
    {
        $settings = $this->WarningSettings();
        $limits = [];
        if ($settings['CyclesMinutes'] > 0) {
            $limits[] = sprintf($this->Translate('below %d min per start'), $settings['CyclesMinutes']);
        }
        if ($settings['StartsWarning'] > 0) {
            $limits[] = sprintf($this->Translate('from %d starts a day'), $settings['StartsWarning']);
        }
        return sprintf($this->Translate('Set in the area "%s": %s. Stays in force until you take it over here.'), IPS_GetName($area), implode(', ', $limits));
    }

    /**
     * Two warnings, each at most once a day: "cycling" – from 4 starts on fewer minutes per start on average than set
     * (the rule of EMS-ESP: 10 min heat pump, 5 min burner) – and "many starts" – more starts per day than set.
     * The all-clear follows on the next day if a warning was given.
     */
    private function CheckWarnings(array $results, string $day): void
    {
        if (!is_numeric($results['starts_day'] ?? null)) {
            return; // not archived
        }
        $starts = (int) $results['starts_day'];
        $runtime = (float) ($results['runtime_day'] ?? 0); // 0 = none counted yet
        $before = $this->ReadJson('StartsWarned');
        $warned = $before;
        if (isset($warned['day']) && $warned['day'] !== $day) {
            $this->LogMessage(sprintf($this->Translate('%s: new day, the count of starts begins again (yesterday %d starts).'), $this->WarningSource(), (int) $warned['starts']), KL_NOTIFY);
            $warned = [];
        }
        // Up to build 23 there was one warning for both: it counts as given
        $given = $warned === [] ? [] : (array) ($warned['given'] ?? ['Starts', 'Many']);
        $settings = $this->WarningSettings();
        $minutes = (int) $settings['CyclesMinutes'];
        $limit = (int) $settings['StartsWarning'];
        if (!in_array('Starts', $given, true) && $minutes > 0 && $starts >= self::$cyclesMinStarts && $runtime > 0 && $runtime < $minutes) {
            $this->LogMessage(sprintf($this->Translate('%s: on average only %s per start today (%d starts, warning below %d min) – the heat source is cycling.'), $this->WarningSource(), $this->RuntimeText($runtime), $starts, $minutes), KL_WARNING);
            $this->PushWarning('Starts', $settings, $results);
            $given[] = 'Starts';
        }
        if (!in_array('Many', $given, true) && $limit > 0 && $starts >= $limit) {
            $this->LogMessage($runtime > 0
                ? sprintf($this->Translate('%s started %d times today (warning from %d) – on average %s per start.'), $this->WarningSource(), $starts, $limit, $this->RuntimeText($runtime))
                : sprintf($this->Translate('%s started %d times today (warning from %d).'), $this->WarningSource(), $starts, $limit), KL_WARNING);
            $this->PushWarning('Many', $settings, $results);
            $given[] = 'Many';
        }
        $warned = $given === [] ? [] : ['day' => $day, 'starts' => $starts, 'given' => $given]; // starts of the day for the all-clear
        if ($warned !== $before) {
            $this->WriteAttributeString('StartsWarned', json_encode((object) $warned));
        }
    }

    private function PushWarning(string $name, array $settings, array $results): void
    {
        if ($settings[$name . 'Push']) {
            $this->PushNow($name, (string) $settings[$name . 'PushTitle'], (string) $settings[$name . 'PushText'], $this->WarningValues($settings, $results));
        }
    }

    /** Placeholders of both warnings. */
    private function WarningValues(array $settings, array $results): array
    {
        $cop = (float) ($results['cop_day'] ?? 0);
        return [
            '{Starts}'      => (string) (int) ($results['starts_day'] ?? 0),
            '{Schwelle}'    => (string) $settings['StartsWarning'],
            '{Minuten}'     => (string) $settings['CyclesMinutes'],
            '{Laufzeit}'    => $this->RuntimeText((float) ($results['runtime_day'] ?? 0)),
            '{Arbeitszahl}' => $cop > 0 ? number_format($cop, 2, $this->Translate('.'), '') : '–'
        ];
    }

    private function RuntimeText(float $minutes): string
    {
        return $minutes > 0 ? round($minutes) . ' min' : '–';
    }

    /** "Kompressor" or "Brenner" – what starts. */
    private function WarningSource(): string
    {
        return $this->StatsKind() === EMSESPStats::KIND_BOILER ? $this->Translate('Burner') : $this->Translate('Compressor');
    }
}
