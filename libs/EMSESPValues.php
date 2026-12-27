<?php

declare(strict_types=1);

/**
 * What a value of EMS-ESP is and how it is shown – shared by gateway and areas.
 * The using class delivers the data (Known, Meta, Values …) and whether control is allowed.
 */
trait EMSESPValues
{
    /** Keys of all values, in the order EMS-ESP reported them. */
    abstract protected function Known(): array;

    /** key => name, type, unit, options, writable … from the API. */
    abstract protected function Meta(): array;

    /** key => last reported value. */
    abstract protected function Values(): array;

    /** On/off texts of this EMS-ESP (learned from the API). */
    abstract protected function BoolWords(): array;

    /** key => name of a sensor of the gateway. */
    abstract protected function SensorNames(): array;

    /** key => unit of a sensor of the gateway. */
    abstract protected function SensorUnits(): array;

    /** Whether values may be changed from Symcon. */
    abstract protected function ControlAllowed(): bool;

    abstract protected function IsHeatPump(): bool;

    /** Type, unit and whether the value can be switched from Symcon. */
    protected function Definition(string $key): array
    {
        [$device] = EMSESPCatalog::Split($key);
        $meta = $this->Meta()[$key] ?? null;
        if ($meta === null) {
            if ($device === 'temperaturesensor') {
                return ['type' => 'number', 'unit' => '°C', 'writable' => false, 'options' => [], 'min' => null, 'max' => null];
            }
            if (isset(EMSESPCatalog::BASIC[$key])) {
                return ['type' => 'number', 'unit' => EMSESPCatalog::BASIC[$key][1], 'writable' => false, 'options' => [], 'min' => null, 'max' => null];
            }
            $raw = $this->Values()[$key] ?? null;
            $type = 'string';
            if (is_numeric($raw)) {
                $type = 'number';
            } elseif (is_bool($raw) || (is_string($raw) && $this->ToBool($raw) !== null)) {
                $type = 'boolean'; // e.g. the LED of the gateway ("on"/"off")
            }
            $unit = '';
            if ($type === 'number') {
                $sensor = (string) ($this->SensorNames()[$key] ?? '');
                $unit = (string) ($this->SensorUnits()[$key] ?? EMSESPCatalog::SYSTEM_SENSOR_UNITS[$sensor] ?? '');
            }
            return ['type' => $type, 'unit' => $unit, 'writable' => false, 'options' => [], 'min' => null, 'max' => null];
        }
        $type = in_array($meta['type'], ['boolean', 'enum', 'number'], true) ? $meta['type'] : 'string';
        return ['type' => $type, 'unit' => $meta['uom'], 'writable' => $this->ControlAllowed() && $this->Changeable($key), 'options' => $meta['enum'], 'min' => $meta['min'], 'max' => $meta['max']];
    }

    /** The system lets this value be changed, and the module can do it (whether it may is up to "Allow control"). */
    protected function Changeable(string $key): bool
    {
        $meta = $this->Meta()[$key] ?? null;
        if ($meta === null || !$meta['w']) {
            return false;
        }
        switch ($meta['type']) {
            case 'boolean':
                return true;
            case 'enum':
                return $meta['enum'] !== [];
            case 'number':
                return $meta['min'] !== null && $meta['max'] !== null;
        }
        return false;
    }

    /** Display (presentation) of a value. */
    protected function Display(array $definition): array
    {
        switch ($definition['type']) {
            case 'boolean':
                return $definition['writable'] ? ['PRESENTATION' => VARIABLE_PRESENTATION_SWITCH] : $this->BoolDisplay('off', 'on');
            case 'enum':
                return $definition['writable'] ? $this->Enumeration($definition['options']) : $this->TextIntervals($definition['options']);
            case 'number':
                $unit = $definition['unit'];
                $digits = EMSESPCatalog::DIGITS[$unit] ?? 0;
                $suffix = $unit === '' ? '' : ' ' . $unit;
                if ($definition['writable']) {
                    return [
                        'PRESENTATION' => VARIABLE_PRESENTATION_SLIDER,
                        'MIN'          => (float) $definition['min'],
                        'MAX'          => (float) $definition['max'],
                        'STEP_SIZE'    => $unit === '°C' ? 0.5 : 1,
                        'DIGITS'       => $unit === '°C' ? 1 : 0,
                        'SUFFIX'       => $suffix,
                        'USAGE_TYPE'   => $unit === '°C' ? 0 : 5 // 0 = temperature, 5 = none
                    ];
                }
                return ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION, 'SUFFIX' => $suffix, 'DIGITS' => $digits];
        }
        return ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION];
    }

    /** Boolean without action: text for false and true. */
    protected function BoolDisplay(string $false, string $true): array
    {
        $options = [];
        foreach ([[false, $false], [true, $true]] as [$value, $caption]) {
            $options[] = [
                'Value' => $value, 'Caption' => $this->Translate($caption),
                'IconActive' => false, 'IconValue' => '',
                'ColorActive' => false, 'ColorValue' => -1
            ];
        }
        return ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION, 'OPTIONS' => json_encode($options, JSON_UNESCAPED_UNICODE)];
    }

    /** Integer with action: one option per text of EMS-ESP. */
    private function Enumeration(array $texts): array
    {
        $options = [];
        foreach (array_values($texts) as $value => $text) {
            $options[] = ['Value' => $value, 'Caption' => (string) $text, 'IconActive' => false, 'IconValue' => '', 'Color' => -1];
        }
        return ['PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION, 'OPTIONS' => json_encode($options, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)];
    }

    /** Integer without action: one interval per value with the text of EMS-ESP (shown as text, not as number). */
    private function TextIntervals(array $texts): array
    {
        $intervals = [];
        foreach (array_values($texts) as $value => $text) {
            $intervals[] = [
                'IntervalMinValue' => $value, 'IntervalMaxValue' => $value,
                'ConstantActive' => true, 'ConstantValue' => (string) $text,
                'ConversionFactor' => 1,
                'PrefixActive' => false, 'PrefixValue' => '', 'SuffixActive' => false, 'SuffixValue' => '',
                'DigitsActive' => false, 'DigitsValue' => 0,
                'IconActive' => false, 'IconValue' => '',
                'ColorActive' => false, 'ColorValue' => -1
            ];
        }
        return [
            'PRESENTATION'     => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
            'INTERVALS_ACTIVE' => true,
            'INTERVALS'        => json_encode($intervals, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
        ];
    }

    /** Name of a value as EMS-ESP calls it (in the language set there). */
    protected function DisplayName(string $key): string
    {
        if (isset(EMSESPCatalog::BASIC[$key])) {
            return $this->Translate(EMSESPCatalog::BASIC[$key][0]);
        }
        $sensor = $this->SensorNames()[$key] ?? null;
        if ($sensor !== null) {
            return isset(EMSESPCatalog::SYSTEM_SENSORS[$sensor]) ? $this->Translate(EMSESPCatalog::SYSTEM_SENSORS[$sensor]) : (string) $sensor;
        }
        return $this->Meta()[$key]['full'] ?? EMSESPCatalog::Split($key)[2];
    }

    /** A value can be selected if the module knows what it is (names loaded, basic value or sensor). */
    protected function Offered(string $key): bool
    {
        $meta = $this->Meta()[$key] ?? null;
        if ($meta !== null) {
            return $meta['r'] && $meta['type'] !== 'command';
        }
        return isset(EMSESPCatalog::BASIC[$key]) || in_array(EMSESPCatalog::Split($key)[0], EMSESPCatalog::SENSOR_DEVICES, true);
    }

    /** Part of the basic selection – burner output only for boilers, consumption only for heat pumps. */
    protected function IsBasic(string $key): bool
    {
        if (!isset(EMSESPCatalog::BASIC[$key])) {
            return EMSESPCatalog::IsDefault($key);
        }
        return $key !== 'boiler.curburnpow' || !$this->IsHeatPump();
    }

    protected function Area(string $key): string
    {
        [$device, $circuit] = EMSESPCatalog::Split($key);
        return EMSESPCatalog::Area($device, $circuit);
    }

    /** Offered keys of an area, in the order EMS-ESP reports them. */
    protected function AreaKeys(string $area): array
    {
        return array_values(array_filter($this->Known(), function (string $key) use ($area): bool {
            return $this->Area($key) === $area && $this->Offered($key);
        }));
    }

    protected function AreaCaption(string $area): string
    {
        if (preg_match('/^Hc(\d)$/', $area, $m)) {
            return sprintf($this->Translate('Heating circuit %d'), (int) $m[1]);
        }
        switch ($area) {
            case 'Heat':
                return $this->IsHeatPump() ? $this->Translate('Heat pump') : $this->Translate('Boiler');
            case 'Dhw':
                return $this->Translate('Hot water');
            case EMSESPCatalog::EVAL:
                return $this->Translate('Evaluation');
            case 'Solar':
                return $this->Translate('Solar');
            case 'Controller':
                return $this->Translate('Controller');
            case 'Sensors':
                return $this->Translate('Sensors of the gateway');
        }
        return $this->Translate('Further values');
    }

    /** Value in the type of the variable, or null if it cannot be used. */
    protected function Convert(string $key, $raw)
    {
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return null;
        }
        switch ($this->Definition($key)['type']) {
            case 'boolean':
                return $this->ToBool($raw);
            case 'enum':
                return $this->EnumIndex($key, $raw);
            case 'number':
                return is_numeric($raw) ? round((float) $raw, 4) : null;
            default:
                if (!is_scalar($raw)) {
                    return null;
                }
                $text = is_bool($raw) ? ($raw ? 'true' : 'false') : (string) $raw;
                return $this->IsSwitchTime($key) ? $this->SwitchTimeText($text) : $text;
        }
    }

    private function IsSwitchTime(string $key): bool
    {
        return str_contains(EMSESPCatalog::Split($key)[2], 'switchtime');
    }

    /** "su 07:00 eco, 23:00 off" → "So 07:00 Uhr Eco, 23:00 Uhr aus" (only known words; also expands the short form). */
    private function SwitchTimeText(string $text): string
    {
        // Short form of long programs: "su 07:00e 23:00o" → "su 07:00 eco, 23:00 off"
        if (preg_match('/^(.*?)((?:\s\d{2}:\d{2}[oe+cn])+)$/', $text, $m)) {
            preg_match_all('/(\d{2}:\d{2})([oe+cn])/', $m[2], $points, PREG_SET_ORDER);
            $text = $m[1] . ' ' . implode(', ', array_map(fn(array $p): string => $p[1] . ' ' . EMSESPCatalog::SWITCH_SHORT[$p[2]], $points));
        }
        $text = (string) preg_replace_callback('/(?<![\w+])(eco\+|[a-z_]+)(?![\w+])/', function (array $m): string {
            $word = $m[1];
            if (isset(EMSESPCatalog::SWITCH_DAYS[$word])) {
                return $this->Translate(EMSESPCatalog::SWITCH_DAYS[$word]);
            }
            if (isset(EMSESPCatalog::SWITCH_MODES[$word])) {
                return $this->Translate(EMSESPCatalog::SWITCH_MODES[$word]);
            }
            return $word;
        }, $text);
        // German: "05:00 Uhr". The locale file only knows German, so the translated Sunday tells the language.
        if ($this->Translate('Su') !== 'Su') {
            $text = (string) preg_replace('/(?<!\d)(\d{2}:\d{2})(?!\d)/', '$1 Uhr', $text);
        }
        return $text;
    }

    protected function ToBool($raw): ?bool
    {
        if (is_bool($raw)) {
            return $raw;
        }
        if (is_int($raw) || is_float($raw)) {
            return $raw != 0;
        }
        $text = mb_strtolower(trim((string) $raw));
        $learned = $this->BoolWords();
        if (array_key_exists($text, $learned)) {
            return (bool) $learned[$text];
        }
        if (in_array($text, EMSESPCatalog::BOOL_TRUE, true)) {
            return true;
        }
        if (in_array($text, EMSESPCatalog::BOOL_FALSE, true)) {
            return false;
        }
        return null;
    }

    /** Number of an option: EMS-ESP sends the text or (format "index") the number. */
    protected function EnumIndex(string $key, $raw): ?int
    {
        $options = $this->Meta()[$key]['enum'] ?? [];
        if (is_int($raw) || (is_string($raw) && ctype_digit($raw))) {
            $index = (int) $raw;
            return $index < count($options) ? $index : null;
        }
        $text = mb_strtolower(trim((string) $raw));
        foreach ($options as $index => $option) {
            if (mb_strtolower((string) $option) === $text) {
                return $index;
            }
        }
        return null;
    }

    protected function FormatValue(string $key, $value): string
    {
        if ($value === null) {
            return '';
        }
        $definition = $this->Definition($key);
        switch ($definition['type']) {
            case 'boolean':
                return $value ? $this->Translate('on') : $this->Translate('off');
            case 'enum':
                return (string) ($definition['options'][$value] ?? $value);
            case 'number':
                $unit = $definition['unit'];
                return $this->Number((float) $value, EMSESPCatalog::DIGITS[$unit] ?? (floor((float) $value) == $value ? 0 : 1)) . ($unit !== '' ? ' ' . $unit : '');
        }
        return (string) $value;
    }

    protected function Number(float $value, int $digits): string
    {
        return number_format($value, $digits, $this->Translate('.'), '');
    }

    protected function SameValue($a, $b): bool
    {
        if (is_float($a) || is_float($b)) {
            return $a !== null && $b !== null && abs((float) $a - (float) $b) < 0.001;
        }
        return $a === $b;
    }
}
