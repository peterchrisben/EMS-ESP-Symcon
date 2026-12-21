<?php

declare(strict_types=1);

/*
 * EMS-ESP – Symcon module for heating systems and heat pumps with an EMS-ESP gateway
 * Copyright (c) 2026 Peter Chrisben – CC BY-NC-SA 4.0
 *
 * Values arrive by MQTT (EMS-ESP sends them by itself, nothing is polled). The HTTP API of EMS-ESP is
 * only used once to fetch names, units and selection lists (needs an API key, reading is enough).
 */

require_once __DIR__ . '/../libs/EMSESPVersion.php';
require_once __DIR__ . '/../libs/EMSESPCatalog.php';

class EMSESP extends IPSModule
{
    private const MQTT_SERVER = '{C6D2AEB3-6E1F-4B2E-8E69-3A1A00246850}';
    private const MQTT_TX = '{043EA491-0325-4ADD-8FC2-A30C8EEB4D3F}';
    private const ARCHIVE = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';

    private const STATUS_NO_PARENT = 201;
    private const STATUS_OFFLINE = 202;
    private const STATUS_SILENT = 203;

    private const WATCH_MS = 60000;
    private const SILENCE_MAX = 600;         // seconds without a message → status 203
    private const VERIFY_AFTER = 90;         // seconds until a command must show up in the reported values
    private const WRITES_PER_MINUTE = 10;    // like the default write protection of EMS-ESP
    private const HTTP_TIMEOUT = 15;
    private const LIST_ROWS = 15;
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
    private const LOAD_VERSION = 2;          // raise when LoadNames() fetches more – names are then loaded again after the update

    /** Values read once per call (they do not change during a call). */
    private ?array $known = null;
    private ?array $meta = null;
    private ?array $selection = null;
    private ?array $values = null;
    private ?int $archive = null;

    public function Create()
    {
        parent::Create();
        $this->ConnectParent(self::MQTT_SERVER);

        $this->RegisterPropertyString('BaseTopic', 'ems-esp');
        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyString('ApiKey', '');
        $this->RegisterPropertyBoolean('AllowControl', false);
        foreach (EMSESPCatalog::AREAS as $area) {
            $this->RegisterPropertyString('Values' . $area, '[]');
        }

        $this->RegisterAttributeString('Known', '[]');         // keys of all values EMS-ESP reported, in order of arrival
        $this->RegisterAttributeString('Meta', '{}');          // key => name, type, unit, options … from the API
        $this->RegisterAttributeString('BoolWords', '{}');     // on/off texts of this EMS-ESP, learned from the API
        $this->RegisterAttributeString('SensorNames', '{}');   // key => name of the sensor (from the MQTT message)
        $this->RegisterAttributeString('SensorUnits', '{}');   // key => unit of the sensor (from the API)
        $this->RegisterAttributeString('Devices', '{}');       // device type => brand and name (from the API)
        $this->RegisterAttributeString('Info', '{}');          // version, host name and address (topic "info")
        $this->RegisterAttributeString('Signatures', '{}');    // ident => md5 of type and display, to update only on change
        $this->RegisterAttributeString('LoadSignature', '');
        $this->RegisterAttributeString('LoadResult', '');

        $this->RegisterTimer('Watch', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Watch\', \'\');');
        $this->RegisterTimer('Verify', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Verify\', \'\');');
        $this->RegisterTimer('Load', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Load\', \'\');');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->ResetCache();
        $this->RegisterMessage(0, IPS_KERNELSTARTED);

        $base = $this->BaseTopic();
        $this->SetReceiveDataFilter($base === '' ? '.*"Topic":"-nothing-".*' : '.*' . preg_quote($base, '/') . '.*');
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }

        $this->RegisterVariableBoolean('Connection', $this->Translate('Connection'), $this->BoolDisplay('disconnected', 'connected'), 0);
        $this->MaintainValues();

        if ($base === '') {
            $this->SetTimerInterval('Watch', 0);
            $this->SetTimerInterval('Load', 0);
            $this->SetStatusIfChanged(104);
            $this->UpdateConnection(false);
            return;
        }
        if ($this->GetBuffer('Started') === '') {
            $this->SetBuffer('Started', (string) time());
        }
        $this->SetTimerInterval('Watch', self::WATCH_MS);
        $this->Watch();
        $this->ScheduleLoad();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
        }
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Watch':
                $this->Watch();
                return;
            case 'Verify':
                $this->VerifyPending();
                return;
            case 'Load':
                $this->SetTimerInterval('Load', 0);
                $this->LoadNames();
                return;
            case 'Select':
                [$area, $mode] = array_pad(explode('|', (string) $Value), 2, '');
                $this->SelectValues($area, $mode);
                return;
            case 'Details':
                $this->ShowDetails((string) $Value);
                return;
        }
        $key = $this->KeyForIdent((string) $Ident);
        if ($key === null) {
            throw new Exception('Invalid ident: ' . $Ident);
        }
        $this->WriteValue($key, $Value);
    }

    public function GetConfigurationForm()
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $form['elements'] = $this->FillForm($form['elements']);
        return json_encode(EMSESPVersion::Append($form), self::JSON_FLAGS);
    }

    public function ReceiveData($JSONString)
    {
        $data = json_decode($JSONString, true);
        $base = $this->BaseTopic();
        if (!is_array($data) || !isset($data['Topic']) || $base === '') {
            return '';
        }
        $topic = (string) $data['Topic'];
        if (strncmp($topic, $base . '/', strlen($base) + 1) !== 0) {
            return '';
        }
        $sub = substr($topic, strlen($base) + 1);
        $raw = (string) ($data['Payload'] ?? '');

        if ($sub === 'status') {
            $this->SendDebug('MQTT ' . $sub, $raw, 0);
            $this->HandleStatus(strtolower(trim($raw)));
            return '';
        }
        if ($sub === 'info' || $sub === 'heartbeat') {
            $this->SendDebug('MQTT ' . $sub, $raw, 0);
            $payload = $this->DecodePayload($raw);
            if ($sub === 'info') {
                $this->HandleInfo($payload);
            } elseif (is_array($payload)) {
                $this->SetBuffer('Heartbeat', json_encode($payload, self::JSON_FLAGS));
            }
            $this->MarkMessage();
            return '';
        }
        // Device data: "<device>_data", in the format "single topic per circuit" also "<device>_data_<circuit>"
        if (preg_match('/^([a-z]+)_data(?:_([a-z0-9]+))?$/', $sub, $m)) {
            $this->SendDebug('MQTT ' . $sub, $raw, 0);
            $this->HandleData($m[1], $m[2] ?? '', $this->DecodePayload($raw));
            $this->MarkMessage();
        }
        // Everything else (commands, also our own, "response", single value topics) is not needed
        return '';
    }

    /**
     * Fetches names, units and selection lists of all values from the API of EMS-ESP.
     * Needs an API key (reading is enough). Called automatically when a device is new or the key changes.
     */
    public function LoadNames(): bool
    {
        $host = $this->Host();
        $key = trim($this->ReadPropertyString('ApiKey'));
        if ($host === '') {
            return $this->LoadFailed($this->Translate('The address of EMS-ESP is not known yet. Enter it under "Connection".'));
        }
        if ($key === '') {
            return $this->LoadFailed($this->Translate('Enter an API key of EMS-ESP first.'));
        }
        $devices = $this->DeviceTypes();
        if ($devices === []) {
            return $this->LoadFailed($this->Translate('No data from EMS-ESP yet – there is nothing to load.'));
        }

        $meta = [];
        $words = [];
        $loaded = [];
        foreach ($devices as $device) {
            [$code, $body] = $this->HttpGet('http://' . $host . '/api/' . $device . '/entities', $key);
            if ($code === 401 || $code === 403) {
                return $this->LoadFailed($this->Translate('EMS-ESP refused the API key.'));
            }
            $entities = $code === 200 ? json_decode($body, true) : null;
            if (!is_array($entities)) {
                $this->SendDebug('API ' . $device, 'HTTP ' . $code . ': ' . substr($body, 0, 200), 0);
                if ($code === 0) {
                    return $this->LoadFailed(sprintf($this->Translate('EMS-ESP at %s does not answer.'), $host));
                }
                continue;
            }
            foreach ($entities as $name => $info) {
                if (!is_array($info)) {
                    continue;
                }
                [$circuit, $short] = strpos((string) $name, '.') !== false ? explode('.', (string) $name, 2) : ['', (string) $name];
                $meta[$this->Key($device, $circuit, $short)] = $this->MetaFromApi($short, $info);
                if (($info['type'] ?? '') === 'boolean' && isset($info['bool']) && is_string($info['value'] ?? null)) {
                    $words[mb_strtolower(trim($info['value']))] = (bool) $info['bool'];
                }
            }
            $loaded[] = $device;
        }
        if ($loaded === []) {
            return $this->LoadFailed($this->Translate('EMS-ESP did not deliver any names.'));
        }

        $this->WriteAttributeString('Meta', json_encode($meta, self::JSON_FLAGS));
        $this->WriteAttributeString('BoolWords', json_encode(array_merge($this->ReadJson('BoolWords'), $words), self::JSON_FLAGS));
        $this->LoadSensorUnits($host, $key);
        $this->LoadDeviceNames($host, $key);
        $unknown = array_values(array_filter($this->Known(), function (string $known) use ($meta): bool {
            return !isset($meta[$known]) && !in_array(EMSESPCatalog::Split($known)[0], EMSESPCatalog::SENSOR_DEVICES, true);
        }));
        if ($unknown !== []) {
            // Reported via MQTT, but not described by the API – not offered (helps to find mismatching keys)
            $this->SendDebug('Without names', implode(', ', $unknown), 0);
        }
        $this->WriteAttributeString('LoadSignature', $this->LoadSignature());
        $this->WriteAttributeString('LoadResult', sprintf($this->Translate('Names and lists of %d values loaded (%s) – %s'), count($meta), implode(', ', $loaded), date('d.m.Y H:i')));
        $this->ResetCache();
        $this->MaintainValues();
        $this->ReloadForm();
        return true;
    }

    // ------------------------------------------------------------ messages

    private function HandleStatus(string $state): void
    {
        if ($state !== 'online' && $state !== 'offline') {
            return;
        }
        $before = $this->GetBuffer('Online');
        $this->SetBuffer('Online', $state);
        if ($state === 'offline') {
            $this->SetBuffer('OfflineSince', (string) time());
            if ($before === 'online') {
                $this->LogMessage($this->Translate('EMS-ESP is offline.'), KL_WARNING);
            }
        } else {
            $this->MarkMessage();
            if ($before === 'offline') {
                $this->LogMessage($this->Translate('EMS-ESP is online again.'), KL_NOTIFY);
            }
        }
        $this->Watch();
    }

    private function HandleInfo($payload): void
    {
        if (!is_array($payload)) {
            return;
        }
        $info = $this->ReadJson('Info');
        foreach (['version' => 'version', 'systemName' => 'name', 'hostname' => 'hostname', 'network' => 'network'] as $from => $to) {
            if (isset($payload[$from]) && is_scalar($payload[$from])) {
                $info[$to] = (string) $payload[$from];
            }
        }
        if (isset($payload['IPv4 address']) && is_string($payload['IPv4 address'])) {
            $info['ip'] = explode('/', $payload['IPv4 address'])[0]; // "192.168.0.105/255.255.255.0"
        }
        if ($info !== $this->ReadJson('Info')) {
            $this->WriteAttributeString('Info', json_encode($info, self::JSON_FLAGS));
            $this->ScheduleLoad();
        }
    }

    private function HandleData(string $device, string $circuit, $payload): void
    {
        if (!is_array($payload)) {
            return;
        }
        $flat = [];
        if (in_array($device, EMSESPCatalog::SENSOR_DEVICES, true)) {
            $names = $this->ReadJson('SensorNames');
            $namesBefore = $names;
            foreach ($payload as $id => $entry) {
                if (is_array($entry)) {
                    $key = $this->Key($device, '', (string) $id);
                    $flat[$key] = $entry['temp'] ?? $entry['value'] ?? null;
                    if (isset($entry['name']) && is_string($entry['name'])) {
                        $names[$key] = $entry['name'];
                    }
                }
            }
            if ($names !== $namesBefore) {
                $this->WriteAttributeString('SensorNames', json_encode($names, self::JSON_FLAGS));
            }
        } else {
            foreach ($payload as $name => $value) {
                if (is_array($value)) {
                    if (preg_match(EMSESPCatalog::CIRCUIT_PATTERN, (string) $name)) {
                        foreach ($value as $inner => $innerValue) {
                            if (!is_array($innerValue)) {
                                $flat[$this->Key($device, (string) $name, (string) $inner)] = $innerValue;
                            }
                        }
                    }
                    continue;
                }
                $flat[$this->Key($device, $circuit, (string) $name)] = $value;
            }
        }
        if ($flat === []) {
            return;
        }

        $values = $this->Values();
        foreach ($flat as $key => $value) {
            $values[$key] = $value;
        }
        $this->values = $values;
        $this->SetBuffer('Values', json_encode($values, self::JSON_FLAGS));

        $new = $this->AddKnown(array_keys($flat));
        if ($new !== []) {
            $this->MaintainValues();
            if (array_diff($this->DeviceTypes(), $this->LoadedDevices()) !== []) {
                $this->ScheduleLoad();
            }
        }
        foreach ($flat as $key => $value) {
            $this->StoreValue($key, $value);
        }
        $this->ConfirmPending($flat);
    }

    private function MarkMessage(): void
    {
        $this->SetBuffer('LastMessage', (string) time());
        $status = $this->GetStatus();
        if ($status === self::STATUS_SILENT || ($status === self::STATUS_OFFLINE && $this->GetBuffer('Online') !== 'offline')) {
            $this->Watch();
        } elseif ($status === 102) {
            $this->UpdateConnection(true);
        }
    }

    /** Status of the instance and the variable "Connection" – every minute and after changes. */
    private function Watch(): void
    {
        $before = $this->GetStatus();
        if ($this->BaseTopic() === '') {
            $status = 104;
        } elseif (!$this->HasActiveParent()) {
            $status = self::STATUS_NO_PARENT;
        } elseif ($this->GetBuffer('Online') === 'offline') {
            $status = self::STATUS_OFFLINE;
        } else {
            $last = (int) $this->GetBuffer('LastMessage');
            $since = $last > 0 ? $last : (int) $this->GetBuffer('Started');
            $status = $since > 0 && time() - $since > self::SILENCE_MAX ? self::STATUS_SILENT : 102;
        }
        if ($status === self::STATUS_SILENT && $before !== self::STATUS_SILENT) {
            $this->LogMessage(sprintf($this->Translate('No messages from EMS-ESP for %d minutes.'), intdiv(self::SILENCE_MAX, 60)), KL_WARNING);
        } elseif ($status === 102 && $before === self::STATUS_SILENT) {
            $this->LogMessage($this->Translate('EMS-ESP sends data again.'), KL_NOTIFY);
        }
        $this->SetStatusIfChanged($status);
        $this->UpdateConnection($status === 102 && (int) $this->GetBuffer('LastMessage') > 0);
        if ($status === 102) {
            $this->ScheduleLoad(); // e.g. after a module update that loads more from the API
        }
    }

    private function UpdateConnection(bool $connected): void
    {
        if (@$this->GetIDForIdent('Connection') !== false && $this->GetValue('Connection') !== $connected) {
            $this->SetValue('Connection', $connected);
        }
    }

    // ------------------------------------------------------------ values

    /** Converts a reported value to the type of its variable and writes it, if the variable exists. */
    private function StoreValue(string $key, $raw): void
    {
        $ident = EMSESPCatalog::Ident($key);
        $id = @$this->GetIDForIdent($ident);
        if ($id === false) {
            return;
        }
        $value = $this->Convert($key, $raw);
        if ($value === null) {
            if ($raw !== null && $raw !== '') {
                $this->SendDebug('Unknown value', $key . ' = ' . json_encode($raw, self::JSON_FLAGS), 0);
            }
            return;
        }
        if (IPS_GetVariable($id)['VariableUpdated'] === 0 || $this->GetValue($ident) !== $value) {
            $this->SetValue($ident, $value);
        }
    }

    /** Value in the type of the variable, or null if it cannot be used. */
    private function Convert(string $key, $raw)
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

    /** "su 07:00 eco, 23:00 off" → "So 07:00 Eco, 23:00 aus" (only known words; also expands the short form). */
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

    private function ToBool($raw): ?bool
    {
        if (is_bool($raw)) {
            return $raw;
        }
        if (is_int($raw) || is_float($raw)) {
            return $raw != 0;
        }
        $text = mb_strtolower(trim((string) $raw));
        $learned = $this->ReadJson('BoolWords');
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
    private function EnumIndex(string $key, $raw): ?int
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

    /** Creates, updates or removes the variables according to the selection. */
    private function MaintainValues(): void
    {
        $selection = $this->Selection();
        $signatures = $this->ReadJson('Signatures');
        $before = $signatures;
        foreach ($this->Known() as $order => $key) {
            if (!$this->Offered($key)) {
                continue;
            }
            $ident = EMSESPCatalog::Ident($key);
            $exists = @$this->GetIDForIdent($ident) !== false;
            if ($selection[$key] ?? $this->IsBasic($key)) {
                $this->EnsureVariable($key, $order, $signatures);
            } elseif ($exists && !$this->IsArchived($ident)) {
                $this->UnregisterVariable($ident);
                unset($signatures[$ident]);
            }
        }
        if ($signatures !== $before) {
            $this->WriteAttributeString('Signatures', json_encode($signatures));
        }
    }

    private function EnsureVariable(string $key, int $order, array &$signatures): void
    {
        $ident = EMSESPCatalog::Ident($key);
        $definition = $this->Definition($key);
        $signature = md5((string) json_encode($definition, self::JSON_FLAGS));
        $id = @$this->GetIDForIdent($ident);
        if ($id !== false && ($signatures[$ident] ?? '') === $signature) {
            return;
        }
        $type = [
            'boolean' => VARIABLETYPE_BOOLEAN,
            'enum'    => VARIABLETYPE_INTEGER,
            'number'  => VARIABLETYPE_FLOAT,
            'string'  => VARIABLETYPE_STRING
        ][$definition['type']];
        if ($id !== false && IPS_GetVariable($id)['VariableType'] !== $type) {
            // Never change the type of an existing variable (archive and links depend on it)
            $this->SendDebug('Type differs', $key, 0);
            return;
        }
        // An existing variable keeps the name and position the user gave it
        $name = $id !== false ? IPS_GetName($id) : $this->DisplayName($key);
        $position = $id !== false ? (int) IPS_GetObject($id)['ObjectPosition'] : 1000 * (array_search($this->Area($key), EMSESPCatalog::AREAS, true) + 1) + $order;
        $this->MaintainVariable($ident, $name, $type, $this->Display($key, $definition), $position, true);
        if ($definition['writable']) {
            $this->EnableAction($ident);
        } else {
            $this->DisableAction($ident);
        }
        $signatures[$ident] = $signature;
        if ($id === false && array_key_exists($key, $this->Values())) {
            $this->StoreValue($key, $this->Values()[$key]);
        }
    }

    /** Type, unit and whether the value can be switched from Symcon. */
    private function Definition(string $key): array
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
                $sensor = (string) ($this->ReadJson('SensorNames')[$key] ?? '');
                $unit = (string) ($this->ReadJson('SensorUnits')[$key] ?? EMSESPCatalog::SYSTEM_SENSOR_UNITS[$sensor] ?? '');
            }
            return ['type' => $type, 'unit' => $unit, 'writable' => false, 'options' => [], 'min' => null, 'max' => null];
        }
        $type = in_array($meta['type'], ['boolean', 'enum', 'number'], true) ? $meta['type'] : 'string';
        $writable = $meta['w'] && $this->ReadPropertyBoolean('AllowControl') && $type !== 'string'
            && ($type !== 'enum' || $meta['enum'] !== [])
            && ($type !== 'number' || ($meta['min'] !== null && $meta['max'] !== null));
        return ['type' => $type, 'unit' => $meta['uom'], 'writable' => $writable, 'options' => $meta['enum'], 'min' => $meta['min'], 'max' => $meta['max']];
    }

    /** Display (presentation) of a value. */
    private function Display(string $key, array $definition): array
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
    private function BoolDisplay(string $false, string $true): array
    {
        $options = [];
        foreach ([[false, $false], [true, $true]] as [$value, $caption]) {
            $options[] = [
                'Value' => $value, 'Caption' => $this->Translate($caption),
                'IconActive' => false, 'IconValue' => '',
                'ColorActive' => false, 'ColorValue' => -1
            ];
        }
        return ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION, 'OPTIONS' => json_encode($options, self::JSON_FLAGS)];
    }

    /** Integer with action: one option per text of EMS-ESP. */
    private function Enumeration(array $texts): array
    {
        $options = [];
        foreach (array_values($texts) as $value => $text) {
            $options[] = ['Value' => $value, 'Caption' => (string) $text, 'IconActive' => false, 'IconValue' => '', 'Color' => -1];
        }
        return ['PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION, 'OPTIONS' => json_encode($options, self::JSON_FLAGS)];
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
            'INTERVALS'        => json_encode($intervals, self::JSON_FLAGS)
        ];
    }

    private function DisplayName(string $key): string
    {
        if (isset(EMSESPCatalog::BASIC[$key])) {
            return $this->Translate(EMSESPCatalog::BASIC[$key][0]);
        }
        $sensor = $this->ReadJson('SensorNames')[$key] ?? null;
        if ($sensor !== null) {
            return isset(EMSESPCatalog::SYSTEM_SENSORS[$sensor]) ? $this->Translate(EMSESPCatalog::SYSTEM_SENSORS[$sensor]) : $sensor;
        }
        return $this->Meta()[$key]['full'] ?? EMSESPCatalog::Split($key)[2];
    }

    /** A value appears in the lists if the module knows what it is (names loaded, basic value or sensor). */
    private function Offered(string $key): bool
    {
        $meta = $this->Meta()[$key] ?? null;
        if ($meta !== null) {
            return $meta['r'] && $meta['type'] !== 'command';
        }
        return isset(EMSESPCatalog::BASIC[$key]) || in_array(EMSESPCatalog::Split($key)[0], EMSESPCatalog::SENSOR_DEVICES, true);
    }

    /** Part of the basic selection – burner output only for boilers, consumption only for heat pumps. */
    private function IsBasic(string $key): bool
    {
        if (!isset(EMSESPCatalog::BASIC[$key])) {
            return false;
        }
        return $key !== 'boiler.curburnpow' || !in_array('boiler.hpcurrpower', $this->Known(), true);
    }

    private function IsHeatPump(): bool
    {
        foreach ($this->Known() as $key) {
            if (strncmp($key, 'boiler.hp', 9) === 0) {
                return true;
            }
        }
        return false;
    }

    private function IsArchived(string $ident): bool
    {
        $id = @$this->GetIDForIdent($ident);
        if ($id === false) {
            return false;
        }
        if ($this->archive === null) {
            $archives = IPS_GetInstanceListByModuleID(self::ARCHIVE);
            $this->archive = $archives === [] ? 0 : $archives[0];
        }
        return $this->archive > 0 && AC_GetLoggingStatus($this->archive, $id);
    }

    // ------------------------------------------------------------ control

    private function WriteValue(string $key, $value): void
    {
        if (!$this->ReadPropertyBoolean('AllowControl')) {
            throw new Exception($this->Translate('Control is not allowed. Tick "Allow control" in the instance first.'));
        }
        $definition = $this->Definition($key);
        if (!$definition['writable']) {
            throw new Exception($this->Translate('This value cannot be changed.'));
        }
        if ($definition['type'] === 'number' && ((float) $value < (float) $definition['min'] || (float) $value > (float) $definition['max'])) {
            throw new Exception(sprintf($this->Translate('The value must be between %s and %s.'), $definition['min'], $definition['max']));
        }
        if ($definition['type'] === 'enum' && ((int) $value < 0 || (int) $value >= count($definition['options']))) {
            throw new Exception($this->Translate('This value cannot be changed.'));
        }
        if (!$this->HasActiveParent()) {
            throw new Exception($this->Translate('The MQTT server is not active.'));
        }
        $times = array_values(array_filter(json_decode($this->GetBuffer('WriteTimes'), true) ?? [], static function ($time): bool {
            return time() - (int) $time < 60;
        }));
        if (count($times) >= self::WRITES_PER_MINUTE) {
            throw new Exception(sprintf($this->Translate('Too many commands: EMS-ESP accepts at most %d per minute. Try again in a moment.'), self::WRITES_PER_MINUTE));
        }

        [$device, $circuit, $name] = EMSESPCatalog::Split($key);
        $topic = $this->BaseTopic() . '/' . $device . ($circuit !== '' ? '/' . $circuit : '') . '/' . $name;
        $payload = EMSESPCatalog::CommandValue($definition['type'], $value);
        $this->Publish($topic, $payload);
        $times[] = time();
        $this->SetBuffer('WriteTimes', json_encode($times));

        $pending = $this->Pending();
        $pending[$key] = ['expected' => $this->Convert($key, $payload), 'sent' => $this->FormatValue($key, $this->Convert($key, $payload)), 'time' => time()];
        $this->SetBuffer('Pending', json_encode($pending, self::JSON_FLAGS));
        $this->SetTimerInterval('Verify', 10000);
    }

    /** A command counts as done when EMS-ESP reports the new value. */
    private function ConfirmPending(array $flat): void
    {
        $pending = $this->Pending();
        if ($pending === []) {
            return;
        }
        foreach ($pending as $key => $entry) {
            if (array_key_exists($key, $flat) && $this->SameValue($this->Convert($key, $flat[$key]), $entry['expected'])) {
                $this->SendDebug('Confirmed', $key . ' = ' . $entry['sent'], 0);
                unset($pending[$key]);
            }
        }
        $this->SetBuffer('Pending', json_encode($pending, self::JSON_FLAGS));
        if ($pending === []) {
            $this->SetTimerInterval('Verify', 0);
        }
    }

    private function VerifyPending(): void
    {
        $pending = $this->Pending();
        foreach ($pending as $key => $entry) {
            if (time() - (int) $entry['time'] < self::VERIFY_AFTER) {
                continue;
            }
            $now = array_key_exists($key, $this->Values()) ? $this->FormatValue($key, $this->Convert($key, $this->Values()[$key])) : '–';
            $id = @$this->GetIDForIdent(EMSESPCatalog::Ident($key));
            $name = $id !== false ? IPS_GetName($id) : $this->DisplayName($key);
            $this->LogMessage(sprintf($this->Translate('EMS-ESP did not take over "%s": sent %s, reported %s.'), $name, $entry['sent'], $now), KL_WARNING);
            unset($pending[$key]);
        }
        $this->SetBuffer('Pending', json_encode($pending, self::JSON_FLAGS));
        if ($pending === []) {
            $this->SetTimerInterval('Verify', 0);
        }
    }

    private function Pending(): array
    {
        $pending = json_decode($this->GetBuffer('Pending'), true);
        return is_array($pending) ? $pending : [];
    }

    private function SameValue($a, $b): bool
    {
        if (is_float($a) || is_float($b)) {
            return $a !== null && $b !== null && abs((float) $a - (float) $b) < 0.001;
        }
        return $a === $b;
    }

    private function Publish(string $topic, string $payload): void
    {
        $this->SendDebug('Send ' . $topic, $payload, 0);
        // Never retained: EMS-ESP ignores retained commands (they would run again on every reconnect)
        $this->SendDataToParent(json_encode([
            'DataID'           => self::MQTT_TX,
            'PacketType'       => 3,
            'QualityOfService' => 0,
            'Retain'           => false,
            'Topic'            => $topic,
            'Payload'          => $payload
        ]));
    }

    // ------------------------------------------------------------ names from the API

    private function MetaFromApi(string $short, array $info): array
    {
        $uom = isset($info['uom']) && is_string($info['uom']) ? trim($info['uom']) : '';
        return [
            'full' => isset($info['fullname']) && is_string($info['fullname']) && $info['fullname'] !== '' ? $info['fullname'] : $short,
            'type' => isset($info['type']) && is_string($info['type']) ? $info['type'] : '',
            'uom'  => $uom,
            'enum' => isset($info['enum']) && is_array($info['enum']) ? array_values(array_map('strval', $info['enum'])) : [],
            'w'    => !empty($info['writeable']),
            'r'    => !array_key_exists('readable', $info) || !empty($info['readable']),
            'min'  => isset($info['min']) && is_numeric($info['min']) ? $info['min'] + 0 : null,
            'max'  => isset($info['max']) && is_numeric($info['max']) ? $info['max'] + 0 : null
        ];
    }

    /** Brand and name of the EMS devices for the overview (optional, errors are ignored). */
    private function LoadDeviceNames(string $host, string $key): void
    {
        [$code, $body] = $this->HttpGet('http://' . $host . '/api/system/info', $key);
        $info = $code === 200 ? json_decode($body, true) : null;
        if (!is_array($info) || !is_array($info['devices'] ?? null)) {
            return;
        }
        $devices = [];
        foreach ($info['devices'] as $device) {
            if (is_array($device) && isset($device['type'], $device['name']) && is_string($device['type'])) {
                $name = trim(($device['brand'] ?? '') . ' ' . $device['name']);
                $devices[strtolower($device['type'])][] = $name;
            }
        }
        $this->WriteAttributeString('Devices', json_encode($devices, self::JSON_FLAGS));

        // Version and host name also from the API: the retained "info" message does not always reach a new instance
        $stored = $this->ReadJson('Info');
        $merged = $stored;
        foreach ([['system', 'version', 'version'], ['network', 'hostname', 'hostname'], ['network', 'network', 'network']] as [$group, $from, $to]) {
            if (!isset($merged[$to]) && isset($info[$group][$from]) && is_scalar($info[$group][$from])) {
                $merged[$to] = (string) $info[$group][$from];
            }
        }
        if ($merged !== $stored) {
            $this->WriteAttributeString('Info', json_encode($merged, self::JSON_FLAGS));
        }
    }

    /** Units of the gateway's own sensors (MQTT sends only the value). Errors are ignored. */
    private function LoadSensorUnits(string $host, string $key): void
    {
        $byName = [];
        foreach ($this->ReadJson('SensorNames') as $sensorKey => $name) {
            $byName[EMSESPCatalog::Split($sensorKey)[0] . '|' . $name] = $sensorKey;
        }
        $units = [];
        foreach (EMSESPCatalog::SENSOR_DEVICES as $device) {
            if (!$this->HasDevice($device)) {
                continue;
            }
            [$code, $body] = $this->HttpGet('http://' . $host . '/api/' . $device . '/entities', $key);
            $entities = $code === 200 ? json_decode($body, true) : null;
            if (!is_array($entities)) {
                $this->SendDebug('API ' . $device, 'HTTP ' . $code . ': ' . substr($body, 0, 200), 0);
                continue;
            }
            foreach ($entities as $name => $info) {
                $sensorKey = $byName[$device . '|' . $name] ?? null;
                if ($sensorKey !== null && is_array($info) && isset($info['uom']) && is_string($info['uom']) && trim($info['uom']) !== '') {
                    $units[$sensorKey] = trim($info['uom']);
                }
            }
        }
        $this->WriteAttributeString('SensorUnits', json_encode($units, self::JSON_FLAGS));
    }

    private function HasDevice(string $device): bool
    {
        foreach ($this->Known() as $known) {
            if (EMSESPCatalog::Split($known)[0] === $device) {
                return true;
            }
        }
        return false;
    }

    private function LoadFailed(string $text): bool
    {
        $this->WriteAttributeString('LoadResult', $text);
        $this->SendDebug('API', $text, 0);
        $this->UpdateFormField('LoadResult', 'caption', $text);
        return false;
    }

    /** Loads the names again after a few seconds when a device is new, or address or key changed. */
    private function ScheduleLoad(): void
    {
        if (trim($this->ReadPropertyString('ApiKey')) === '' || $this->Host() === '' || $this->DeviceTypes() === []) {
            return;
        }
        if ($this->ReadAttributeString('LoadSignature') !== $this->LoadSignature()) {
            $this->SetTimerInterval('Load', 5000);
        }
    }

    private function LoadSignature(): string
    {
        return md5(self::LOAD_VERSION . '|' . $this->Host() . '|' . trim($this->ReadPropertyString('ApiKey')) . '|' . implode(',', $this->DeviceTypes()));
    }

    /** Device types the names were loaded for. */
    private function LoadedDevices(): array
    {
        $devices = [];
        foreach (array_keys($this->Meta()) as $key) {
            $devices[EMSESPCatalog::Split($key)[0]] = true;
        }
        return array_keys($devices);
    }

    /** Reads a URL of the API of EMS-ESP. Returns [HTTP code, body]; code 0 = no answer. */
    protected function HttpGet(string $url, string $key): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => self::HTTP_TIMEOUT,
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $key, 'Accept: application/json']
        ]);
        $body = curl_exec($curl);
        $code = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        $this->SendDebug('API ' . parse_url($url, PHP_URL_PATH), 'HTTP ' . $code, 0);
        return [$body === false ? 0 : $code, is_string($body) ? $body : ''];
    }

    // ------------------------------------------------------------ selection and form

    /** Saved selection of all areas: key => ticked. */
    private function Selection(): array
    {
        if ($this->selection !== null) {
            return $this->selection;
        }
        $selection = [];
        foreach (EMSESPCatalog::AREAS as $area) {
            $rows = json_decode($this->ReadPropertyString('Values' . $area), true);
            foreach (is_array($rows) ? $rows : [] as $row) {
                if (isset($row['Key']) && is_string($row['Key'])) {
                    $selection[$row['Key']] = (bool) ($row['Show'] ?? false);
                }
            }
        }
        return $this->selection = $selection;
    }

    /** Offered keys of an area, in the order EMS-ESP reports them. */
    private function AreaKeys(string $area): array
    {
        return array_values(array_filter($this->Known(), function (string $key) use ($area): bool {
            return $this->Offered($key) && $this->Area($key) === $area;
        }));
    }

    private function Area(string $key): string
    {
        [$device, $circuit] = EMSESPCatalog::Split($key);
        return EMSESPCatalog::Area($device, $circuit);
    }

    private function SelectionRows(string $area, ?string $mode = null): array
    {
        $selection = $this->Selection();
        $rows = [];
        foreach ($this->AreaKeys($area) as $key) {
            $ident = EMSESPCatalog::Ident($key);
            $id = @$this->GetIDForIdent($ident);
            switch ($mode) {
                case 'all':
                    $show = true;
                    break;
                case 'none':
                    $show = false;
                    break;
                case 'basic':
                    $show = $this->IsBasic($key);
                    break;
                default:
                    $show = $selection[$key] ?? $this->IsBasic($key);
            }
            $rows[] = [
                'Show'    => $show,
                'Name'    => $id !== false ? IPS_GetName($id) : $this->DisplayName($key),
                'Value'   => $id !== false ? GetValueFormatted($id) : $this->FormatValue($key, $this->Convert($key, $this->Values()[$key] ?? null)),
                'Access'  => ($this->Meta()[$key]['w'] ?? false) ? $this->Translate('yes') : '',
                'Archive' => $this->IsArchived($ident) ? $this->Translate('archived – stays') : '',
                'Key'     => $key
            ];
        }
        return $rows;
    }

    /** Buttons "Basic selection", "All", "None" – for one area or all ("*"); takes effect with "Apply changes". */
    private function SelectValues(string $area, string $mode): void
    {
        if (!in_array($mode, ['basic', 'all', 'none'], true)) {
            return;
        }
        foreach ($area === '*' ? EMSESPCatalog::AREAS : [$area] as $target) {
            if (in_array($target, EMSESPCatalog::AREAS, true) && $this->AreaKeys($target) !== []) {
                $this->UpdateFormField('Values' . $target, 'values', json_encode($this->SelectionRows($target, $mode), self::JSON_FLAGS));
            }
        }
    }

    /** Line under a list with details of the selected value (List "onSelectionChanged", Symcon 9.1). */
    private function ShowDetails(string $key): void
    {
        if (!in_array($key, $this->Known(), true)) {
            return;
        }
        [$device, $circuit, $name] = EMSESPCatalog::Split($key);
        $meta = $this->Meta()[$key] ?? null;
        $parts = [$device . '/' . ($circuit !== '' ? $circuit . '/' : '') . $name];
        if ($meta !== null) {
            $type = $meta['type'];
            if ($meta['enum'] !== []) {
                $type .= ': ' . implode(', ', $meta['enum']);
            } elseif ($meta['uom'] !== '') {
                $type .= ' (' . $meta['uom'] . ')';
            }
            $parts[] = $type;
            if ($meta['w']) {
                $parts[] = $meta['min'] !== null && $meta['max'] !== null
                    ? sprintf($this->Translate('changeable %s … %s'), $meta['min'], $meta['max'])
                    : $this->Translate('changeable');
            }
        }
        $parts[] = sprintf($this->Translate('reported: %s'), json_encode($this->Values()[$key] ?? null, self::JSON_FLAGS));
        $this->UpdateFormField('Details' . $this->Area($key), 'caption', implode('  ·  ', $parts));
    }

    private function FillForm(array $items): array
    {
        $result = [];
        foreach ($items as $item) {
            if (isset($item['items'])) {
                $item['items'] = $this->FillForm($item['items']);
            }
            switch ($item['name'] ?? '') {
                case 'Areas':
                    foreach ($this->AreaPanels() as $panel) {
                        $result[] = $panel;
                    }
                    continue 2;
                case 'Overview':
                    $item['caption'] = $this->OverviewText();
                    break;
                case 'ConnectionPanel':
                    $ready = (int) $this->GetBuffer('LastMessage') > 0 && trim($this->ReadPropertyString('ApiKey')) !== '';
                    $item['expanded'] = !$ready;
                    $item['caption'] = $ready ? $this->Translate('Connection (receiving data)') : $this->Translate('Connection');
                    break;
                case 'HostInfo':
                    $ip = $this->ReadJson('Info')['ip'] ?? '';
                    $item['caption'] = $ip !== ''
                        ? sprintf($this->Translate('Empty = automatic (EMS-ESP reports %s).'), $ip)
                        : $this->Translate('Empty = automatic, as soon as EMS-ESP reports its address.');
                    break;
                case 'LoadResult':
                    $item['caption'] = $this->ReadAttributeString('LoadResult');
                    break;
                case 'ValuesInfo':
                    $item['caption'] = $this->ValuesInfoText();
                    break;
                case 'AllAreas':
                    // Buttons for all areas only when there is more than one area
                    if (count(array_filter(EMSESPCatalog::AREAS, function (string $area): bool {
                        return $this->AreaKeys($area) !== [];
                    })) < 2) {
                        continue 2;
                    }
                    break;
                case 'ControlPanel':
                    $item['caption'] = $this->ReadPropertyBoolean('AllowControl') ? $this->Translate('Control – allowed') : $this->Translate('Control – not allowed');
                    break;
                case 'SystemPanel':
                    $item['caption'] = $this->SystemCaption();
                    break;
                case 'SystemInfo':
                    $item['caption'] = $this->SystemText();
                    break;
            }
            $result[] = $item;
        }
        return $result;
    }

    private function AreaPanels(): array
    {
        $panels = [];
        foreach (EMSESPCatalog::AREAS as $area) {
            $keys = $this->AreaKeys($area);
            if ($keys === []) {
                continue;
            }
            $created = 0;
            foreach ($keys as $key) {
                if (@$this->GetIDForIdent(EMSESPCatalog::Ident($key)) !== false) {
                    $created++;
                }
            }
            $panels[] = [
                'type'    => 'ExpansionPanel',
                'caption' => sprintf($this->Translate('%s – %d of %d values created'), $this->AreaCaption($area), $created, count($keys)),
                'items'   => [
                    [
                        'type'                        => 'List',
                        'name'                        => 'Values' . $area,
                        'rowCount'                    => min(max(count($keys), 3), self::LIST_ROWS),
                        'add'                         => false,
                        'delete'                      => false,
                        'loadValuesFromConfiguration' => false,
                        'onSelectionChanged'          => 'IPS_RequestAction($id, \'Details\', $Values' . $area . '[\'Key\']);',
                        'columns'                     => [
                            ['caption' => $this->Translate('Create'), 'name' => 'Show', 'width' => '90px', 'edit' => ['type' => 'CheckBox']],
                            ['caption' => $this->Translate('Name'), 'name' => 'Name', 'width' => 'auto', 'quickFilter' => true],
                            ['caption' => $this->Translate('Value'), 'name' => 'Value', 'width' => '200px'],
                            ['caption' => $this->Translate('Changeable'), 'name' => 'Access', 'width' => '130px'],
                            ['caption' => $this->Translate('Archive'), 'name' => 'Archive', 'width' => '190px'],
                            ['caption' => 'Key', 'name' => 'Key', 'visible' => false, 'save' => true]
                        ],
                        'values'                      => $this->SelectionRows($area)
                    ],
                    ['type' => 'Label', 'name' => 'Details' . $area, 'caption' => $this->Translate('Click a value to see what EMS-ESP reports about it.'), 'italic' => true],
                    [
                        'type'  => 'RowLayout',
                        'items' => [
                            ['type' => 'Button', 'caption' => $this->Translate('Basic selection'), 'onClick' => 'IPS_RequestAction($id, \'Select\', \'' . $area . '|basic\');'],
                            ['type' => 'Button', 'caption' => $this->Translate('All'), 'onClick' => 'IPS_RequestAction($id, \'Select\', \'' . $area . '|all\');'],
                            ['type' => 'Button', 'caption' => $this->Translate('None'), 'onClick' => 'IPS_RequestAction($id, \'Select\', \'' . $area . '|none\');']
                        ]
                    ]
                ]
            ];
        }
        return $panels;
    }

    private function AreaCaption(string $area): string
    {
        if (preg_match('/^Hc(\d)$/', $area, $m)) {
            return sprintf($this->Translate('Heating circuit %d'), (int) $m[1]);
        }
        switch ($area) {
            case 'Heat':
                return $this->IsHeatPump() ? $this->Translate('Heat pump') : $this->Translate('Boiler');
            case 'Dhw':
                return $this->Translate('Hot water');
            case 'Solar':
                return $this->Translate('Solar');
            case 'Controller':
                return $this->Translate('Controller');
            case 'Sensors':
                return $this->Translate('Sensors of the gateway');
        }
        return $this->Translate('Further values');
    }

    private function ValuesInfoText(): string
    {
        // Only without names from the API: then the API key is what is missing. With names, hidden values are
        // commands or values EMS-ESP marks as not readable – nothing the user could do about them.
        $hidden = 0;
        if ($this->Meta() === []) {
            foreach ($this->Known() as $key) {
                if (!$this->Offered($key)) {
                    $hidden++;
                }
            }
        }
        if ($this->Known() === []) {
            return $this->Translate('The values appear here as soon as EMS-ESP sends data.');
        }
        $text = $this->Translate('Only a few values are created from the start, so that one sees at once that data arrives. Tick what you need – only areas your system reports are shown.');
        if ($hidden > 0) {
            $text .= ' ' . sprintf($this->Translate('%d further values are reported: enter an API key under "Connection" to select them.'), $hidden);
        }
        return $text;
    }

    /** Status line at the top of the form. */
    private function OverviewText(): string
    {
        if ($this->BaseTopic() === '') {
            return $this->Translate('Enter the base topic of EMS-ESP to start.');
        }
        if (!$this->HasActiveParent()) {
            return $this->Translate('The MQTT server is not active. Select or open it via "Change gateway" at the top.');
        }
        if ($this->GetBuffer('Online') === 'offline') {
            return '● ' . sprintf($this->Translate('EMS-ESP offline since %s'), date('d.m.Y H:i', (int) $this->GetBuffer('OfflineSince')));
        }
        $last = (int) $this->GetBuffer('LastMessage');
        if ($last === 0) {
            return '● ' . sprintf($this->Translate('No data yet – check the base topic "%s" and the MQTT settings in EMS-ESP.'), $this->BaseTopic());
        }
        if (time() - $last > self::SILENCE_MAX) {
            return '● ' . sprintf($this->Translate('No messages since %s'), date('d.m.Y H:i', $last));
        }

        $values = $this->Values();
        $parts = ['● ' . $this->Translate('Connected'), $this->SystemName()];
        $activity = $this->Activity();
        if ($activity !== '') {
            $parts[] = $activity;
        }
        if (isset($values['boiler.hpcurrpower']) && is_numeric($values['boiler.hpcurrpower'])) {
            $parts[] = $this->Number((float) $values['boiler.hpcurrpower'] / 1000, 1) . ' kW';
        } elseif (isset($values['boiler.curburnpow']) && is_numeric($values['boiler.curburnpow'])) {
            $parts[] = sprintf($this->Translate('burner %s %%'), $this->Number((float) $values['boiler.curburnpow'], 0));
        }
        if (isset($values['boiler.outdoortemp']) && is_numeric($values['boiler.outdoortemp'])) {
            $parts[] = sprintf($this->Translate('outside %s °C'), $this->Number((float) $values['boiler.outdoortemp'], 1));
        }
        $error = $this->ErrorCode();
        if ($error !== '') {
            $parts[] = sprintf($this->Translate('fault %s'), $error);
        }
        $age = time() - $last;
        $parts[] = $age < 120 ? sprintf($this->Translate('message %d s ago'), $age) : sprintf($this->Translate('last message %s'), date('H:i', $last));
        return implode('  ·  ', $parts);
    }

    /** Name of the heat source: name of the indoor unit of heat pumps, else the device name from the API. */
    private function SystemName(): string
    {
        $values = $this->Values();
        if (isset($values['boiler.hpiduname']) && is_string($values['boiler.hpiduname']) && trim($values['boiler.hpiduname']) !== '') {
            return trim($values['boiler.hpiduname']);
        }
        $devices = $this->ReadJson('Devices');
        if (isset($devices['boiler'][0])) {
            return (string) $devices['boiler'][0];
        }
        return $this->IsHeatPump() ? $this->Translate('Heat pump') : $this->Translate('Boiler');
    }

    /** What the heat source is doing: heat pumps report it directly, boilers by "heating active" / "hot water active". */
    private function Activity(): string
    {
        $values = $this->Values();
        if (isset($values['boiler.hpactivity'])) {
            $raw = $values['boiler.hpactivity'];
            $index = $this->EnumIndex('boiler.hpactivity', $raw);
            return $index !== null ? (string) $this->Meta()['boiler.hpactivity']['enum'][$index] : (is_scalar($raw) ? (string) $raw : '');
        }
        if (isset($values['boiler.tapwateractive']) && $this->ToBool($values['boiler.tapwateractive'])) {
            return $this->Translate('hot water');
        }
        if (isset($values['boiler.heatingactive'])) {
            return $this->ToBool($values['boiler.heatingactive']) ? $this->Translate('heating') : $this->Translate('standby');
        }
        return '';
    }

    /** Current fault of the heat source or the controller (only if one is reported). */
    private function ErrorCode(): string
    {
        foreach (['boiler.errorcode', 'thermostat.errorcode'] as $key) {
            $code = $this->Values()[$key] ?? null;
            if (is_string($code) && trim($code, " -\t") !== '' && trim($code) !== '0') {
                return trim($code);
            }
        }
        return '';
    }

    private function SystemCaption(): string
    {
        $info = $this->ReadJson('Info');
        $count = count($this->DeviceTypes());
        if (!isset($info['version'])) {
            return $this->Translate('EMS-ESP gateway');
        }
        return sprintf($this->Translate('EMS-ESP %s – %d devices'), $info['version'], $count);
    }

    private function SystemText(): string
    {
        $info = $this->ReadJson('Info');
        $lines = [];
        if (isset($info['hostname']) || isset($info['ip'])) {
            $lines[] = trim(($info['hostname'] ?? '') . ' ' . (isset($info['ip']) ? '(' . $info['ip'] . ')' : '') . ' ' . ($info['network'] ?? ''));
        }
        $devices = $this->ReadJson('Devices');
        foreach ($this->DeviceTypes() as $type) {
            $lines[] = '• ' . $type . (isset($devices[$type]) ? ': ' . implode(', ', $devices[$type]) : '');
        }
        $heartbeat = json_decode($this->GetBuffer('Heartbeat'), true);
        if (is_array($heartbeat)) {
            $state = (string) ($heartbeat['bus_status'] ?? '?');
            $bus = sprintf($this->Translate('EMS bus: %s'), isset(EMSESPCatalog::BUS_STATES[$state]) ? $this->Translate(EMSESPCatalog::BUS_STATES[$state]) : $state);
            if (!empty($heartbeat['writesskipped']) || !empty($heartbeat['writeslimited'])) {
                $bus .= ' · ' . sprintf($this->Translate('write protection held back %d commands'), (int) ($heartbeat['writesskipped'] ?? 0) + (int) ($heartbeat['writeslimited'] ?? 0));
            }
            $lines[] = $bus;
        }
        return $lines === [] ? $this->Translate('No information from EMS-ESP yet.') : implode("\n", $lines);
    }

    // ------------------------------------------------------------ helpers

    /** Device types EMS-ESP reports (without its own sensors). */
    private function DeviceTypes(): array
    {
        $devices = [];
        foreach ($this->Known() as $key) {
            $device = EMSESPCatalog::Split($key)[0];
            if (!in_array($device, EMSESPCatalog::SENSOR_DEVICES, true)) {
                $devices[$device] = true;
            }
        }
        return array_keys($devices);
    }

    private function Known(): array
    {
        if ($this->known === null) {
            $known = json_decode($this->ReadAttributeString('Known'), true);
            $this->known = is_array($known) ? $known : [];
        }
        return $this->known;
    }

    /** Remembers keys reported for the first time; returns them. */
    private function AddKnown(array $keys): array
    {
        $known = $this->Known();
        $new = array_values(array_diff($keys, $known));
        if ($new !== []) {
            $this->known = array_merge($known, $new);
            $this->WriteAttributeString('Known', json_encode($this->known, self::JSON_FLAGS));
        }
        return $new;
    }

    private function Meta(): array
    {
        if ($this->meta === null) {
            $this->meta = $this->ReadJson('Meta');
        }
        return $this->meta;
    }

    /** Last reported value of every key (lost on a restart; EMS-ESP sends its data topics retained). */
    private function Values(): array
    {
        if ($this->values === null) {
            $values = json_decode($this->GetBuffer('Values'), true);
            $this->values = is_array($values) ? $values : [];
        }
        return $this->values;
    }

    private function KeyForIdent(string $ident): ?string
    {
        foreach ($this->Known() as $key) {
            if (EMSESPCatalog::Ident($key) === $ident) {
                return $key;
            }
        }
        return null;
    }

    private function Key(string $device, string $circuit, string $name): string
    {
        return $device . '.' . ($circuit !== '' ? $circuit . '.' : '') . $name;
    }

    private function FormatValue(string $key, $value): string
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

    private function Number(float $value, int $digits): string
    {
        return number_format($value, $digits, $this->Translate('.'), '');
    }

    private function ReadJson(string $attribute): array
    {
        $value = json_decode($this->ReadAttributeString($attribute), true);
        return is_array($value) ? $value : [];
    }

    private function DecodePayload(string $raw)
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        $value = json_decode($raw, true);
        if ($value === null && strtolower($raw) !== 'null') {
            $value = json_decode(mb_convert_encoding($raw, 'ISO-8859-1', 'UTF-8'), true);
        }
        return $value ?? $raw;
    }

    private function BaseTopic(): string
    {
        return trim(trim($this->ReadPropertyString('BaseTopic')), '/');
    }

    /** Address for the API: entered by the user, else the one EMS-ESP reports in its topic "info". */
    private function Host(): string
    {
        $host = trim($this->ReadPropertyString('Host'));
        $host = preg_replace('#^https?://#i', '', $host);
        return rtrim($host !== '' ? $host : (string) ($this->ReadJson('Info')['ip'] ?? ''), '/');
    }

    private function ResetCache(): void
    {
        $this->known = null;
        $this->meta = null;
        $this->selection = null;
        $this->values = null;
    }

    private function SetStatusIfChanged(int $status): void
    {
        if ($this->GetStatus() !== $status) {
            $this->SetStatus($status);
        }
    }
}
