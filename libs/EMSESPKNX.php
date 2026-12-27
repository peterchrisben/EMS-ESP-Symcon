<?php

declare(strict_types=1);

/** Description for connect2KNX: parts the area and the gateway share. */
final class EMSESPKNXFormat
{
    private const VERSION = 1;
    /** Units of time in the languages of EMS-ESP (locale_translations.h, words seconds/minutes/hours) => as connect2KNX wants them. */
    private const TIME_UNITS = [
        's'   => ['s', 'seconds', 'sekunden', 'seconden', 'sekunder', 'sekund', 'secondes', 'saniye', 'secondi', 'sekundy', 'másodperc', '秒', 'секунди'],
        'min' => ['min', 'minutes', 'minuten', 'minuter', 'minut', 'minutter', 'dakika', 'minuti', 'minúty', 'minuty', 'perc', '分钟', 'минути'],
        'h'   => ['h', 'hours', 'stunden', 'uren', 'timmar', 'godzin', 'timer', 'heures', 'saat', 'ore', 'hodiny', 'óra', '小时', 'часа']
    ];

    /** @param array[] $variables each with ident and role; '' without variables */
    public static function Encode(string $device, array $variables): string
    {
        if ($variables === []) {
            return '';
        }
        return (string) json_encode(
            ['version' => self::VERSION, 'device' => $device, 'variables' => array_values($variables)],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    /** 's', 'min' or 'h', '' if the unit is no time. */
    public static function TimeUnit(string $unit): string
    {
        foreach (self::TIME_UNITS as $short => $words) {
            if (in_array(mb_strtolower($unit), $words, true)) {
                return $short;
            }
        }
        return '';
    }
}

/**
 * Area: description of its variables for connect2KNX (interface version 1,
 * https://github.com/peterchrisben/connect2KNX-Dokumentation, SCHNITTSTELLE.md).
 *
 * Only says what a variable is. It works on the data in memory: creates nothing, changes nothing, asks nobody.
 * The role follows from the definition of the value and not from "Allow control" – otherwise it would change when
 * the control is allowed. Whether a value can be operated from the bus, connect2KNX sees by the action of the variable.
 */
trait EMSESPKNX
{
    /** Unit of a number => role; times see KNXTime, every other unit is a plain number. */
    private static array $knxUnits = [
        '°C' => 'temperature', 'W' => 'power', 'kW' => 'power', 'Wh' => 'energy', 'kWh' => 'energy',
        'A' => 'current', 'mA' => 'current', 'V' => 'voltage', 'mV' => 'voltage', '%' => 'level'
    ];
    /** Times that only count up (names of EMS-ESP): operating times of burner, compressor, pumps, fans. Others may run down. */
    private static string $knxOperatingTimes = '/uptime|(workm(in)?|worktime|operatingtime|usedtime)$/';
    /** Times of day as minutes or hours since midnight. */
    private static string $knxClockTimes = '/^(silent(from|to)|lownoise(start|stop)|pumpkickhour|disinfect(time|hour)|dailyheattime)$/';
    /** Kind of a result of the evaluation => role. */
    private static array $knxResults = [
        'kwh' => ['role' => 'energy'], 'percent' => ['role' => 'level'], 'count' => ['role' => 'counter'], 'minutes' => ['role' => 'duration', 'unit' => 'min']
    ];

    /** Description of the existing variables as JSON, '' without variables or, right after the start, while the module does not know all of them yet. */
    public function GetKNXDescription(): string
    {
        $variables = [];
        if ($this->AreaName() === '' || $this->Data() === []) {
            return ''; // e.g. right after the start of Symcon
        }
        // Also in the area "Wärmepumpe/Kessel": there they stay until the area "Auswertung" is created
        foreach (EMSESPStats::RESULTS as $result => [, , $kind]) {
            $variables[] = ['ident' => EMSESPStats::IDENT . $result] + (self::$knxResults[$kind] ?? ['role' => 'number']);
        }
        if (!$this->IsEval()) {
            foreach ($this->AreaKeys($this->AreaName()) as $key) {
                $ident = EMSESPCatalog::Ident($key);
                $definition = $this->Definition($key);
                if ($this->KNXTypeFits($ident, $definition['type'])) {
                    $variables[] = ['ident' => $ident] + $this->KNXRole($key, $definition);
                } elseif ($this->Values() === [] && @$this->GetIDForIdent($ident) !== false) {
                    // No value of this area yet (Symcon has just started): better nothing than an incomplete list.
                    // Later only this variable is left out – the system may never report it again.
                    return '';
                }
                $variables[] = ['ident' => $ident . '_text', 'role' => 'text']; // operating time as text
            }
        }
        $variables = array_filter($variables, fn(array $variable): bool => @$this->GetIDForIdent($variable['ident']) !== false);
        return EMSESPKNXFormat::Encode($this->KNXDevice(), $variables);
    }

    /** Role of a value, with the meaning of the numbers, unit or maximum where needed. */
    private function KNXRole(string $key, array $definition): array
    {
        $changeable = $this->Changeable($key);
        switch ($definition['type']) {
            case 'boolean':
                return ['role' => $changeable ? 'switch' : 'state'];
            case 'enum':
                $role = ['role' => $changeable ? 'mode' : 'status'];
                // as object: PHP would turn 0, 1, 2 … into a list without numbers
                return $definition['options'] === [] ? $role : $role + ['values' => (object) array_map('strval', array_values($definition['options']))];
            case 'number':
                $name = EMSESPCatalog::Split($key)[2];
                $unit = $definition['unit'];
                if ($unit === '' && !$changeable && preg_match('/starts(hp)?$/', $name)) {
                    return ['role' => 'counter'];
                }
                $time = EMSESPKNXFormat::TimeUnit($unit);
                if ($time !== '') {
                    return $this->KNXTime($name, $time, $definition);
                }
                if ($unit === '%' && str_contains($name, 'hum')) {
                    return ['role' => 'humidity'];
                }
                if ($unit === '%' && ($definition['max'] ?? 0) > 100) {
                    return ['role' => 'level', 'max' => (int) $definition['max']]; // up to 255, e.g. the power limit of the burner
                }
                return ['role' => $unit === '°C' && $changeable ? 'setpoint' : self::$knxUnits[$unit] ?? 'number'];
        }
        return ['role' => 'text'];
    }

    /** Operating time, time of day (a plain number without unit) or duration. */
    private function KNXTime(string $name, string $unit, array $definition): array
    {
        if (preg_match(self::$knxOperatingTimes, $name)) {
            return ['role' => 'counter', 'unit' => $unit];
        }
        if (preg_match(self::$knxClockTimes, $name) || ($definition['min'] ?? 0) < 0) {
            return ['role' => 'number']; // a duration on the bus has no sign, e.g. the clock offset
        }
        return ['role' => 'duration', 'unit' => $unit];
    }

    /** Without the names of EMS-ESP (or after a change there) the definition may not fit to the variable: say nothing then. */
    private function KNXTypeFits(string $ident, string $type): bool
    {
        $id = @$this->GetIDForIdent($ident);
        return $id !== false && IPS_GetVariable($id)['VariableType'] === self::VARIABLE_TYPES[$type];
    }

    private function KNXDevice(): string
    {
        $area = $this->AreaName();
        if (str_starts_with($area, 'Hc')) {
            return $this->Translate('Heating circuit');
        }
        if ($area === 'Heat' && !$this->IsHeatPump()) {
            return $this->Translate('Heating boiler');
        }
        return $area === 'Solar' ? $this->Translate('Solar system') : $this->AreaCaption($area);
    }
}
