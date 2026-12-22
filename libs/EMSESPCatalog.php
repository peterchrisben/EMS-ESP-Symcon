<?php

declare(strict_types=1);

/**
 * Fixed knowledge about EMS-ESP: areas of the form, the basic selection and how values are written.
 *
 * Every value is addressed by a key "<device>.<circuit>.<name>" or "<device>.<name>",
 * exactly as EMS-ESP names it in the API (e.g. "thermostat.hc1.seltemp", "boiler.hpcurrpower").
 */
final class EMSESPCatalog
{
    /** Areas in a fixed order. Each area is an instance "EMS-ESP Bereich" (until version 1.0: a list in the gateway). */
    public const AREAS = ['Heat', 'Dhw', 'Hc1', 'Hc2', 'Hc3', 'Hc4', 'Hc5', 'Hc6', 'Hc7', 'Hc8', 'Solar', 'Controller', 'Sensors', 'Other'];

    /** Area of the calculated values – an own instance, reported values never belong to it. */
    public const EVAL = 'Eval';

    /** Basic selection: created from the start so that one sees at once that data arrives. */
    public const BASIC = [
        'boiler.outdoortemp'  => ['Outside temperature', '°C'],
        'boiler.curflowtemp'  => ['Flow temperature', '°C'],
        'boiler.dhw.curtemp'  => ['Hot water temperature', '°C'],
        'boiler.hpcurrpower'  => ['Power consumption', 'W'],   // heat pumps
        'boiler.curburnpow'   => ['Burner output', '%']         // boilers (only if not a heat pump)
    ];

    /**
     * Further values that are ticked from the start once EMS-ESP reports them (key patterns, "hc#" = any heating circuit).
     * Chosen from the values a tester uses every day – settings and raw counters stay one tick away.
     */
    public const DEFAULTS = [
        'boiler.rettemp', 'boiler.syspress', 'boiler.hpcompon',               // heat pump / boiler
        'boiler.dhw.settemp', 'thermostat.dhw.settemp', 'thermostat.dhw.mode', 'boiler.dhw.onetime', // hot water
        'thermostat.hc#.seltemp', 'thermostat.hc#.mode', 'thermostat.hc#.targetflowtemp',
        'mixer.hc#.flowtemphc', 'mixer.hc#.valvestatus',                      // mixed circuits
        'thermostat.dampedoutdoortemp'                                        // controller
    ];

    /** Device types of EMS-ESP that are sensors of the gateway itself (other JSON layout). */
    public const SENSOR_DEVICES = ['temperaturesensor', 'analogsensor'];

    /** Sensors EMS-ESP sets up itself on BBQKees gateways (default names) – shown with a readable name. */
    public const SYSTEM_SENSORS = [
        'gateway_temperature' => 'Temperature of the gateway',
        'core_voltage'        => 'Core voltage of the gateway',
        'supply_voltage'      => 'Supply voltage of the gateway',
        'led'                 => 'LED of the gateway'
    ];

    /** Units of these sensors, in case the API does not deliver them (firmware: AnalogSensor::start, uom VOLTS). */
    public const SYSTEM_SENSOR_UNITS = ['core_voltage' => 'V', 'supply_voltage' => 'V'];

    /**
     * Switch times: EMS-ESP always writes them in English, also with German set (Thermostat::render_switchday,
     * "su 07:00 eco, 23:00 off", long programs shortened to "su 07:00e 23:00o"). Only these words are replaced –
     * anything unknown stays as it is.
     */
    public const SWITCH_DAYS = ['mo' => 'Mo', 'tu' => 'Tu', 'we' => 'We', 'th' => 'Th', 'fr' => 'Fr', 'sa' => 'Sa', 'su' => 'Su', 'all' => 'All'];
    public const SWITCH_MODES = ['off' => 'off', 'on' => 'on', 'eco' => 'Eco', 'eco+' => 'Eco+', 'comfort' => 'Comfort', 'not_set' => 'not set'];
    public const SWITCH_SHORT = ['o' => 'off', 'e' => 'eco', '+' => 'eco+', 'c' => 'comfort', 'n' => 'on'];

    /** State of the EMS bus as reported in the heartbeat. */
    public const BUS_STATES = [
        'connected'    => 'connected',
        'disconnected' => 'disconnected',
        'connecting'   => 'connecting',
        'txerror'      => 'send errors'
    ];

    /** Circuit tags of EMS-ESP (DeviceValueTAG_mqtt): hc1…hc8, dhw/dhw2…dhw10, ahs1, hs1…hs16, src1…src16. */
    public const CIRCUIT_PATTERN = '/^(hc[1-8]|dhw(?:[2-9]|10)?|ahs1|hs(?:[1-9]|1[0-6])|src(?:[1-9]|1[0-6]))$/';

    /** Digits shown per unit (EMS-ESP sends at most one decimal for temperatures and pressure). */
    public const DIGITS = ['°C' => 1, '°F' => 1, 'K' => 1, 'bar' => 1, 'kW' => 1, 'kWh' => 2, 'Wh' => 0, 'V' => 2, 'A' => 1];

    /**
     * Texts EMS-ESP uses for on/off in its languages (locale_translations.h, words "on"/"off" and "ON"/"OFF",
     * plus the formats true/false and 1/0). Compared in lower case.
     */
    public const BOOL_TRUE = ['on', 'true', '1', 'an', 'aan', 'på', 'włączono', 'wł.', 'açık', 'zap', 'be', '开', 'вкл.'];
    public const BOOL_FALSE = ['off', 'false', '0', 'aus', 'uit', 'av', 'wyłączono', 'wył.', 'kapalı', 'vyp', 'ki', '关', 'изкл.'];

    /** Area of a value: heating circuits and hot water by circuit, everything else by device. */
    public static function Area(string $device, string $circuit): string
    {
        if (preg_match('/^hc([1-8])$/', $circuit, $m)) {
            return 'Hc' . $m[1];
        }
        if (strncmp($circuit, 'dhw', 3) === 0) {
            return 'Dhw';
        }
        if (in_array($device, self::SENSOR_DEVICES, true)) {
            return 'Sensors';
        }
        if ($device === 'solar') {
            return 'Solar';
        }
        if ($device === 'thermostat' && $circuit === '') {
            return 'Controller';
        }
        if (in_array($device, ['boiler', 'heatpump', 'heatsource'], true) || $circuit === 'ahs1' || strncmp($circuit, 'hs', 2) === 0) {
            return 'Heat';
        }
        return 'Other';
    }

    /** Splits a key into device, circuit and name. */
    public static function Split(string $key): array
    {
        $parts = explode('.', $key);
        if (count($parts) === 3) {
            return $parts;
        }
        return [$parts[0], '', $parts[1] ?? ''];
    }

    /** Variable ident of a key (only letters, digits and underscore are allowed). */
    public static function Ident(string $key): string
    {
        return preg_replace('/[^A-Za-z0-9_]/', '_', str_replace('.', '_', $key));
    }

    /** Text EMS-ESP accepts for a value (enum by number, bool as 1/0 – independent of the language). */
    public static function CommandValue(string $type, $value): string
    {
        switch ($type) {
            case 'boolean':
                return $value ? '1' : '0';
            case 'enum':
                return (string) (int) $value;
            case 'number':
                $text = rtrim(rtrim(sprintf('%.4F', (float) $value), '0'), '.');
                return $text === '-0' ? '0' : $text;
        }
        return (string) $value;
    }

    /** Ticked from the start (besides the basic values): matches one of DEFAULTS. */
    public static function IsDefault(string $key): bool
    {
        $generic = preg_replace('/\.hc[1-8]\./', '.hc#.', $key);
        return in_array($generic, self::DEFAULTS, true);
    }
}
