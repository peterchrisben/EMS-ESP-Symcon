<?php

declare(strict_types=1);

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
    private static int $knxVersion = 1;
    /** Unit of a number => role; every other unit is a plain number. */
    private static array $knxUnits = [
        '°C' => 'temperature', 'W' => 'power', 'kW' => 'power', 'Wh' => 'energy', 'kWh' => 'energy',
        'A' => 'current', 'V' => 'voltage', '%' => 'level'
    ];
    /** Kind of a result of the evaluation => role. */
    private static array $knxResults = ['kwh' => 'energy', 'percent' => 'level', 'count' => 'counter'];

    /** Description of the existing variables as JSON, '' without variables. */
    public function GetKNXDescription(): string
    {
        $variables = [];
        if ($this->IsEval()) {
            foreach (EMSESPStats::RESULTS as $result => [, , $kind]) {
                $variables[] = ['ident' => EMSESPStats::IDENT . $result, 'role' => self::$knxResults[$kind] ?? 'number'];
            }
        } elseif ($this->AreaName() !== '') {
            foreach ($this->AreaKeys($this->AreaName()) as $key) {
                $ident = EMSESPCatalog::Ident($key);
                $definition = $this->Definition($key);
                if ($this->KNXTypeFits($ident, $definition['type'])) {
                    $variables[] = ['ident' => $ident] + $this->KNXRole($key, $definition);
                }
                $variables[] = ['ident' => $ident . '_text', 'role' => 'text']; // operating time as text
            }
        }
        $variables = array_values(array_filter($variables, fn(array $variable): bool => @$this->GetIDForIdent($variable['ident']) !== false));
        if ($variables === []) {
            return '';
        }
        return (string) json_encode(['version' => self::$knxVersion, 'device' => $this->KNXDevice(), 'variables' => $variables], self::JSON_FLAGS);
    }

    /** Role of a value, with the meaning of the numbers or a datapoint type of its own where needed. */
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
                if ($unit === '%' && str_contains($name, 'hum')) {
                    return ['role' => 'humidity'];
                }
                if ($unit === '%' && ($definition['max'] ?? 0) > 100) {
                    return ['role' => 'number', 'dpt' => '5.004']; // percent up to 255, e.g. the power limit of the burner
                }
                return ['role' => $unit === '°C' && $changeable ? 'setpoint' : self::$knxUnits[$unit] ?? 'number'];
        }
        return ['role' => 'text'];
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
