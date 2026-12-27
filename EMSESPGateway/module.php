<?php

declare(strict_types=1);

/*
 * EMS-ESP – Symcon module for heating systems and heat pumps with an EMS-ESP gateway
 * Copyright (c) 2026 Peter Chrisben – CC BY-NC-SA 4.0
 *
 * Gateway: receives the values by MQTT (EMS-ESP sends them by itself, nothing is polled), fetches names,
 * units and selection lists once from the HTTP API (API key, reading is enough) and hands everything to the
 * areas ("EMS-ESP Bereich": heat pump, hot water, heating circuit 1 …). Commands of the areas go out here,
 * so that confirmation and the limit of 10 commands per minute stay in one place.
 */

require_once __DIR__ . '/../libs/EMSESPVersion.php';
require_once __DIR__ . '/../libs/EMSESPCatalog.php';
require_once __DIR__ . '/../libs/EMSESPGUID.php';
require_once __DIR__ . '/../libs/EMSESPValues.php';
require_once __DIR__ . '/../libs/EMSESPArchive.php';
require_once __DIR__ . '/../libs/EMSESPStats.php';
require_once __DIR__ . '/../libs/EMSESPFaults.php';
require_once __DIR__ . '/../libs/EMSESPPush.php';
require_once __DIR__ . '/../libs/EMSESPWarnings.php';
require_once __DIR__ . '/../libs/EMSESPCentral.php';
require_once __DIR__ . '/../libs/EMSESPKNX.php';
require_once __DIR__ . '/../libs/EMSESPTile.php';
require_once __DIR__ . '/../libs/EMSESPLogin.php';

class EMSESPGateway extends IPSModule
{
    use EMSESPValues;
    use EMSESPPush;
    use EMSESPWarnings;
    use EMSESPCentral;
    use EMSESPTile;
    use EMSESPLogin;

    /**
     * Variables of the central unit: key => [name, type, position, in the basic selection].
     * "Fault now" and "Maintenance" are only offered if the system reports the values.
     */
    private const CENTRAL = [
        'Connection'  => ['Connection', VARIABLETYPE_BOOLEAN, 0, true],
        'Status'      => ['Status', VARIABLETYPE_STRING, 1, true],
        'LastMessage' => ['Last message from EMS-ESP', VARIABLETYPE_INTEGER, 2, false],
        'Firmware'    => ['Firmware', VARIABLETYPE_STRING, 3, false],
        'FaultNow'    => ['Fault now', VARIABLETYPE_STRING, 4, true],
        'LastFault'   => ['Last fault', VARIABLETYPE_STRING, 5, true],
        'FaultCount'  => ['Faults since setup', VARIABLETYPE_INTEGER, 6, false],
        'FaultLog'    => ['Fault log', VARIABLETYPE_STRING, 7, false],
        'Maintenance' => ['Maintenance', VARIABLETYPE_STRING, 8, true]
    ];

    /** Push messages of the gateway: name => [switch, default title, default text, placeholders, dialog]. */
    private const PUSH_MESSAGES = [
        'Fault'       => ['New fault also as push message', 'Fault at the heating', '{Quelle}: {Code} ({Zusatzcode}), {Zeitraum} – {Bedeutung}',
            'Placeholders: {Quelle} = device that reports it, {Code} = code, {Zusatzcode} = additional code, {Zeitraum} = period as reported, {Bedeutung} = explanation from the fault code pack. At most 256 characters.',
            'Push message for a new fault'],
        'FaultOver'   => ['Fault over as push message', 'Fault is over', '{Quelle}: {Code} ({Zusatzcode}) is over, {Zeitraum} – {Bedeutung}',
            'Placeholders: {Quelle} = device that reports it, {Code} = code, {Zusatzcode} = additional code, {Zeitraum} = period as reported, {Bedeutung} = explanation from the fault code pack. At most 256 characters.',
            'Push message when a fault is over'],
        'Maintenance' => ['Maintenance due also as push message', 'Maintenance due', 'The heating reports: maintenance due ({Code}).',
            'Placeholder: {Code} = maintenance message (e.g. H03). At most 256 characters.',
            'Push message when maintenance is due'],
        'Offline'     => ['EMS-ESP offline as push message', 'EMS-ESP offline', 'EMS-ESP {Name} has been offline since {Seit}.',
            'Placeholders: {Name} = host name of EMS-ESP, {Seit} = time. At most 256 characters.',
            'Push message when EMS-ESP is offline'],
        'Silent'      => ['No messages for 10 minutes as push message', 'EMS-ESP sends nothing', 'No messages from EMS-ESP {Name} since {Seit} – please check MQTT.',
            'Placeholders: {Name} = host name of EMS-ESP, {Seit} = time of the last message. At most 256 characters.',
            'Push message when no messages arrive'],
        'Command'     => ['Command not taken over as push message', 'Command not taken over', '{Wert}: sent {Gesendet}, the system reports {Gemeldet}.',
            'Placeholders: {Wert} = name of the value, {Gesendet} = value sent, {Gemeldet} = value reported. At most 256 characters.',
            'Push message when a command is not taken over'],
        'Starts' => ['Also send the warning as push message', 'Heating is cycling',
            'On average only {Laufzeit} per start (warning below {Minuten} min), {Starts} starts today.',
            'Placeholders: {Starts} = starts today, {Laufzeit} = running time per start (e.g. "12 min"), {Schwelle} = warning from starts, {Minuten} = warning below minutes, {Arbeitszahl} = performance factor today. At most 256 characters.',
            'Push message "Heating is cycling"',
            null,
            ['Heat pump is cycling', 'Already {Starts} compressor starts today (warning from {Schwelle}), on average {Laufzeit} per start.',
                '{Starts} starts today, on average {Laufzeit} per start – the heat source is cycling.']],
        'Many' => ['Also send the warning as push message', 'Many starts',
            '{Starts} starts today (warning from {Schwelle}), on average {Laufzeit} per start.',
            'Placeholders: {Starts} = starts today, {Laufzeit} = running time per start (e.g. "12 min"), {Schwelle} = warning from starts, {Minuten} = warning below minutes, {Arbeitszahl} = performance factor today. At most 256 characters.',
            'Push message "Many starts"',
            ['{Laufzeit}', '{Starts} starts today (warning from {Schwelle}).']]
    ];

    private const STATUS_NO_PARENT = 201;
    private const STATUS_OFFLINE = 202;
    private const STATUS_SILENT = 203;

    private const WATCH_MS = 60000;
    private const SILENCE_MAX = 600;         // seconds without a message → status 203
    private const VERIFY_AFTER = 90;         // seconds until a command must show up in the reported values
    private const WRITES_PER_MINUTE = 10;    // like the default write protection of EMS-ESP
    private const HTTP_TIMEOUT = 15;
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
    private const LOAD_VERSION = 3;          // raise when LoadNames() fetches more – names are then loaded again after the update
    private const WEBFRONT = '{3565B1F2-8F7B-4311-A4B6-1BF1D868F39E}';
    private const PUSHOVER = '{CAA4B646-5571-4B72-8897-7A3739B25C99}'; // module "Pushover" (Store), function TUPO_SendMessage
    private const FAULT_PACKS_EVERY = 3600; // read the list of installed fault code packs at most hourly
    private const PUSH_TITLE_MAX = 32;       // longer titles and texts are cut by Symcon (VISU_PostNotification)
    private const PUSH_TEXT_MAX = 256;

    /** Values read once per call (they do not change during a call). */
    private ?array $known = null;
    private ?array $meta = null;
    private ?array $values = null;

    public function Create()
    {
        parent::Create();
        $this->ConnectParent(EMSESPGUID::MQTT_SERVER);

        $this->RegisterPropertyString('BaseTopic', 'ems-esp');
        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyString('ApiKey', '');
        $this->RegisterPropertyBoolean('TimeText', false);   // operating times also as text in the areas
        $this->RegisterPropertyInteger('PushVisu1', 0);       // targets of push messages (tile visualization, WebFront, Pushover)
        $this->RegisterPropertyInteger('PushVisu2', 0);
        $this->RegisterPropertyString('CentralValues', '[]');  // selection of the variables of the central unit [{Show, Key}]
        $this->RegisterPropertyString('FaultUser', '');        // user of EMS-ESP for the fault code packs (sign-in)
        $this->RegisterPropertyString('FaultPassword', '');
        $this->RegisterPushProperties();
        $this->RegisterWarnings();
        // Up to version 1.0 the values were selected here. Kept, so that the areas can take over the selection.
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
        $this->RegisterAttributeString('LoadSignature', '');
        $this->RegisterAttributeString('LoadResult', '');
        $this->RegisterAttributeString('Stats', '{}');         // up to build 16: own counting – emptied, everything comes from the archive now
        $this->RegisterAttributeString('HeatSettings', '{}');  // settings of the area "Wärmepumpe/Kessel": own meter, price
        $this->RegisterAttributeString('DeviceInfo', '{}');    // device type => [{name, brand, product}] (fault code packs)
        $this->RegisterAttributeString('Faults', '[]');        // fault log, newest first
        $this->RegisterAttributeString('LastCodes', '{}');     // key "<device>.lastcode" => last text seen
        $this->RegisterAttributeString('FaultPacks', '{}');    // installed fault code packs of EMS-ESP {time, code, packs}
        $this->RegisterAttributeString('MaintenanceDue', '');  // maintenance message while due (for the all-clear)
        $this->RegisterAttributeString('SignIn', '{}');        // result of the last sign-in {user, code, time}
        $this->RegisterAttributeString('SignInSignature', ''); // user and password the result belongs to (hash)

        $this->RegisterTimer('Watch', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Watch\', \'\');');
        $this->RegisterTimer('Verify', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Verify\', \'\');');
        $this->RegisterTimer('Load', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Load\', \'\');');
        $this->RegisterTimer('Tile', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Tile\', \'\');');

        $this->SetVisualizationType(1); // own tile (HTML-SDK)
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->ResetCache();
        $this->RegisterMessage(0, IPS_KERNELSTARTED);

        $this->SyncReferences();

        $base = $this->BaseTopic();
        $this->SetReceiveDataFilter($base === '' ? '.*"Topic":"-nothing-".*' : '.*' . preg_quote($base, '/') . '.*');
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }

        $this->MaintainCentral();
        $this->MaintainWarnings();

        if ($base === '') {
            $this->SetTimerInterval('Watch', 0);
            $this->SetTimerInterval('Load', 0);
            $this->SetStatusIfChanged(104);
            $this->UpdateConnection(false);
            return;
        }
        $this->CheckSignInChange();
        if ($this->GetBuffer('Started') === '') {
            $this->SetBuffer('Started', (string) time());
        }
        if ($this->ReadAttributeString('Stats') !== '{}') {
            $this->WriteAttributeString('Stats', '{}'); // up to build 16
        }
        $this->SetBuffer('StatsCache', '');
        $this->SetTimerInterval('Watch', self::WATCH_MS);
        $this->Watch();
        $this->ScheduleLoad();
        $this->NotifyAreas(); // settings such as "operating times as text" apply to the areas at once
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
            case 'Tile':
                $this->TileSend();
                return;
            case 'Load':
                $this->SetTimerInterval('Load', 0);
                $this->LoadNames();
                return;
            case 'TargetTest':
                $this->TargetTest((string) $Value);
                return;
            case 'TargetKind':
                $field = json_decode((string) $Value, true);
                if (is_array($field) && in_array($field[0] ?? '', ['PushVisu1Kind', 'PushVisu2Kind'], true)) {
                    $this->UpdateFormField((string) $field[0], 'caption', $this->TargetKindText((int) ($field[1] ?? 0)));
                }
                return;
            case 'CentralSelect':
                $this->UpdateFormField('CentralValues', 'values', json_encode($this->CentralRows((string) $Value), self::JSON_FLAGS));
                return;
            case 'FaultDetails':
                $this->FaultDetails((int) $Value);
                return;
            case 'ClearFaults':
                $this->ClearFaults();
                return;
            case 'SignInTest':
                $this->SignInTest((string) $Value);
                return;
            case 'TakeOverWarnings':
                $this->TakeOverWarnings();
                return;
        }
        if ($this->HandlePushAction((string) $Ident, (string) $Value)) {
            return;
        }
        throw new Exception('Invalid ident: ' . $Ident);
    }

    /** Tile of the gateway: overview of the whole system (HTML-SDK). */
    public function GetVisualizationTile(): string
    {
        return $this->TileHtml((string) file_get_contents(__DIR__ . '/module.html'));
    }

    public function GetConfigurationForm()
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $form['elements'] = $this->FillForm($form['elements']);
        $form['actions'] = $this->FillForm($form['actions']);
        return json_encode(EMSESPVersion::Append($form), self::JSON_FLAGS);
    }

    /** Messages of the MQTT server. */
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

    /** Requests of the areas and the configurator. */
    public function ForwardData($JSONString)
    {
        $data = json_decode($JSONString, true);
        if (!is_array($data)) {
            return '';
        }
        switch ($data['Function'] ?? '') {
            case 'Data':
                if (!empty($data['Fresh'])) {
                    $this->SetBuffer('StatsCache', ''); // a form was opened: show the archive as it is now
                }
                return json_encode($this->AreaData((string) ($data['Area'] ?? '')), self::JSON_FLAGS);
            case 'Areas':
                return json_encode($this->AreaList(), self::JSON_FLAGS);
            case 'Write':
                try {
                    $this->WriteValue((string) ($data['Key'] ?? ''), $data['Value'] ?? null, (string) ($data['Name'] ?? ''));
                } catch (Exception $e) {
                    return json_encode(['error' => $e->getMessage()], self::JSON_FLAGS);
                }
                return json_encode(['ok' => true]);
            case 'CreateValues':
                $this->CreateValues(is_array($data['Keys'] ?? null) ? $data['Keys'] : []);
                return json_encode(['ok' => true]);
            case 'Adopt':
                return json_encode($this->Adopt((string) ($data['Area'] ?? ''), (int) ($data['Target'] ?? 0)), self::JSON_FLAGS);
            case 'Warned':
                if ($this->ReadJson('StartsWarned') === [] && is_array($data['Warned'] ?? null)) {
                    $this->WriteAttributeString('StartsWarned', json_encode((object) $data['Warned'])); // of the area, up to build 24
                }
                return json_encode(['ok' => true]);
            case 'Push':
                return json_encode($this->SendPush((string) ($data['Title'] ?? ''), (string) ($data['Text'] ?? '')), self::JSON_FLAGS);
            case 'Settings':
                $settings = is_array($data['Settings'] ?? null) ? $data['Settings'] : [];
                if ($this->EvalInstance() > 0 && (int) ($settings['Instance'] ?? 0) !== $this->EvalInstance()) {
                    return json_encode(['ok' => false]); // the area "Auswertung" has taken over
                }
                if (json_encode($settings) !== $this->ReadAttributeString('HeatSettings')) {
                    $this->WriteAttributeString('HeatSettings', json_encode($settings, self::JSON_FLAGS));
                    $this->SetBuffer('StatsCache', '');
                }
                return json_encode(['ok' => true]);
        }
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
        $this->WriteAttributeString('BoolWords', json_encode(array_merge($this->BoolWords(), $words), self::JSON_FLAGS));
        $this->LoadSensorUnits($host, $key);
        $this->LoadDeviceNames($host, $key);
        $this->LoadFaultPacks();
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
        $this->NotifyAreas();
        $this->ReloadForm();
        return true;
    }

    /**
     * Creates the "EMS-ESP Konfigurator" at this gateway (button with confirmation in the form) and returns its ID.
     * If there is one already, returns that one. Symcon puts it under "Konfigurator Instanzen" by itself.
     */
    public function CreateConfigurator(): int
    {
        $existing = $this->ConfiguratorID();
        if ($existing > 0) {
            return $existing;
        }
        $id = IPS_CreateInstance(EMSESPGUID::CONFIGURATOR);
        // Connect to this gateway – with several gateways Symcon could otherwise pick another one
        if (IPS_GetInstance($id)['ConnectionID'] !== $this->InstanceID) {
            if (IPS_GetInstance($id)['ConnectionID'] > 0) {
                IPS_DisconnectInstance($id);
            }
            IPS_ConnectInstance($id, $this->InstanceID);
        }
        IPS_SetName($id, $this->Translate('EMS-ESP Configurator'));
        $this->LogMessage(sprintf($this->Translate('Configurator created (%d).'), $id), KL_NOTIFY);
        $this->ReloadForm();
        return $id;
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
                $this->PushIfEnabled('Offline', $this->PushValues('Offline'));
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
        $namesChanged = false;
        if (in_array($device, EMSESPCatalog::SENSOR_DEVICES, true)) {
            $names = $this->SensorNames();
            foreach ($payload as $id => $entry) {
                if (is_array($entry)) {
                    $key = $this->Key($device, '', (string) $id);
                    $flat[$key] = $entry['temp'] ?? $entry['value'] ?? null;
                    if (isset($entry['name']) && is_string($entry['name'])) {
                        $names[$key] = $entry['name'];
                    }
                }
            }
            if ($names !== $this->SensorNames()) {
                $this->WriteAttributeString('SensorNames', json_encode($names, self::JSON_FLAGS));
                $namesChanged = true;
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
        if ($new !== [] || $namesChanged) {
            $this->NotifyAreas();
            $this->MaintainCentral(); // e.g. "Maintenance" is offered once the system reports it
            if (array_diff($this->DeviceTypes(), $this->LoadedDevices()) !== []) {
                $this->ScheduleLoad();
            }
        }
        $byArea = [];
        foreach ($flat as $key => $value) {
            $byArea[$this->Area($key)][$key] = $value;
        }
        foreach ($byArea as $area => $areaValues) {
            $this->SendDataToChildren(json_encode(['DataID' => EMSESPGUID::TO_AREA, 'Area' => $area, 'Event' => 'values', 'Values' => $areaValues], self::JSON_FLAGS));
        }
        if ($device === 'boiler') {
            $stats = $this->StatsData();
            $this->SendDataToChildren(json_encode(['DataID' => EMSESPGUID::TO_AREA, 'Area' => $this->EvalInstance() > 0 ? EMSESPCatalog::EVAL : 'Heat', 'Event' => 'stats', 'Stats' => $stats], self::JSON_FLAGS));
            $this->CheckWarnings((array) $stats['Results'], $stats['Day']);
        }
        $this->ConfirmPending($flat);
        $this->CheckFaults($flat);
        $this->CheckMaintenance($flat);
        $this->UpdateCentral();
        $this->TileCollect();
    }

    /** Tells areas and configurator that keys, names or lists changed – they fetch their data again. */
    private function NotifyAreas(): void
    {
        $this->SendDataToChildren(json_encode(['DataID' => EMSESPGUID::TO_AREA, 'Area' => '*', 'Event' => 'refresh']));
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
            $this->PushIfEnabled('Silent', $this->PushValues('Silent'));
        } elseif ($status === 102 && $before === self::STATUS_SILENT) {
            $this->LogMessage($this->Translate('EMS-ESP sends data again.'), KL_NOTIFY);
        }
        $this->SetStatusIfChanged($status);
        $this->UpdateConnection($status === 102 && (int) $this->GetBuffer('LastMessage') > 0);
        if ($status === 102) {
            $this->ScheduleLoad(); // e.g. after a module update that loads more from the API
            if (time() - (int) ($this->ReadJson('FaultPacks')['time'] ?? 0) > self::FAULT_PACKS_EVERY) {
                $this->LoadFaultPacks(); // a pack installed later is found within an hour
            }
        }
        $this->UpdateCentral();
        $this->TileSend(); // connection, and the curve goes on also without messages
    }

    private function UpdateConnection(bool $connected): void
    {
        if (@$this->GetIDForIdent('Connection') !== false && $this->GetValue('Connection') !== $connected) {
            $this->SetValue('Connection', $connected);
        }
    }

    // ------------------------------------------------------------ areas

    /** Everything an area needs: its keys, names, lists and values. */
    private function AreaData(string $area): array
    {
        $keys = array_values(array_filter($this->Known(), function (string $key) use ($area): bool {
            return $this->Area($key) === $area;
        }));
        $meta = array_intersect_key($this->Meta(), array_flip($keys));
        return [
            'Keys'        => $keys,
            'Meta'        => (object) $meta,
            'Values'      => (object) array_intersect_key($this->Values(), array_flip($keys)),
            'BoolWords'   => (object) $this->BoolWords(),
            'SensorNames' => (object) array_intersect_key($this->SensorNames(), array_flip($keys)),
            'SensorUnits' => (object) array_intersect_key($this->SensorUnits(), array_flip($keys)),
            'HeatPump'    => $this->IsHeatPump(),
            'NamesLoaded' => $this->Meta() !== [],
            'Connected'   => $this->GetStatus() === 102 && (int) $this->GetBuffer('LastMessage') > 0,
            'Gateway'     => IPS_GetName($this->InstanceID),
            'TimeText'    => $this->ReadPropertyBoolean('TimeText'),
            // Up to build 17 the evaluation belonged to the area "Wärmepumpe/Kessel" – it stays there until "Auswertung" exists
            'Stats'       => $area === ($this->EvalInstance() > 0 ? EMSESPCatalog::EVAL : 'Heat') && $this->HasBoiler() ? $this->StatsData() : null,
            'EvalInstance' => $this->EvalInstance(),
            'Configurator' => $this->ConfiguratorID(),
            'Warnings'    => array_filter(array_intersect_key($this->WarningSettings(), ['CyclesMinutes' => 0, 'StartsWarning' => 0])) !== []
        ];
    }

    // ------------------------------------------------------------ push messages

    /** Selected targets that exist. */
    private function PushTargets(?array $ids = null): array
    {
        $ids = $ids ?? [$this->ReadPropertyInteger('PushVisu1'), $this->ReadPropertyInteger('PushVisu2')];
        return array_values(array_unique(array_filter($ids, static function ($id): bool {
            return is_int($id) && $id >= 10000 && IPS_InstanceExists($id);
        })));
    }

    /** What a target is: 'webfront', 'pushover', 'tile' (tile visualization) or '' (not supported). */
    private function TargetKind(int $id): string
    {
        if ($id < 10000 || !IPS_InstanceExists($id)) {
            return '';
        }
        $module = IPS_GetInstance($id)['ModuleInfo'];
        $name = (string) ($module['ModuleName'] ?? '');
        if ($module['ModuleID'] === self::WEBFRONT || stripos($name, 'WebFront') !== false) {
            return 'webfront';
        }
        if ($module['ModuleID'] === self::PUSHOVER || stripos($name, 'Pushover') !== false) {
            return 'pushover';
        }
        return stripos($name, 'Visu') !== false || stripos($name, 'Tile') !== false || stripos($name, 'Kachel') !== false ? 'tile' : '';
    }

    /** Text next to a target field: what the module recognised. */
    private function TargetKindText(int $id): string
    {
        if ($id < 10000) {
            return '';
        }
        $kind = $this->TargetKind($id);
        return [
            'tile'     => $this->Translate('tile visualization'),
            'webfront' => 'WebFront',
            'pushover' => 'Pushover',
            ''         => $this->Translate('is not supported')
        ][$kind];
    }

    /**
     * Sends a push message to the targets set here (for every area). Symcon sends it to all devices of a
     * visualization that have "Receive notifications" ticked, Pushover to the devices of the Pushover account.
     * Returns the names it went to and the errors.
     */
    private function SendPush(string $title, string $text, ?array $targets = null): array
    {
        $title = mb_substr(trim($title), 0, self::PUSH_TITLE_MAX);
        $text = mb_substr(trim($text), 0, self::PUSH_TEXT_MAX);
        $result = ['sent' => [], 'errors' => []];
        $targets = $this->PushTargets($targets);
        if ($targets === []) {
            $result['errors'][] = $this->Translate('No target is set in the gateway (section "Notifications").');
            return $result;
        }
        foreach ($targets as $id) {
            $name = IPS_GetName($id);
            $kind = $this->TargetKind($id);
            $function = ['webfront' => 'WFC_PushNotification', 'pushover' => 'TUPO_SendMessage', 'tile' => 'VISU_PostNotification'][$kind] ?? '';
            if ($function !== '' && !function_exists($function)) {
                $result['errors'][] = sprintf($this->Translate('Push to "%s" failed.'), $name);
                continue;
            }
            try {
                switch ($kind) {
                    case 'webfront':
                        $ok = WFC_PushNotification($id, $title, $text, '', 0);
                        break;
                    case 'pushover':
                        $ok = TUPO_SendMessage($id, $title, $text, 0);
                        break;
                    case 'tile':
                        $ok = VISU_PostNotification($id, $title, $text, 'Info', 0);
                        break;
                    default:
                        $result['errors'][] = sprintf($this->Translate('"%s" is not a tile visualization, WebFront or Pushover instance.'), $name);
                        continue 2;
                }
            } catch (Throwable $e) {
                $ok = false;
                $this->SendDebug('Push ' . $name, $e->getMessage(), 0);
            }
            if ($ok === false) {
                $result['errors'][] = sprintf($this->Translate('Push to "%s" failed.'), $name);
            } else {
                $result['sent'][] = $name;
            }
        }
        return $result;
    }

    /** Button "Send test push" – with the targets as they are in the form (also before "Apply changes"). */
    private function TargetTest(string $selection): void
    {
        $ids = json_decode($selection, true);
        $result = $this->SendPush('EMS-ESP Test', $this->Translate('Test message of the EMS-ESP gateway – push messages arrive.'), is_array($ids) ? array_map('intval', $ids) : null);
        $this->UpdateFormField('PushResult', 'caption', $this->PushResultText($result));
    }

    protected function DeliverPush(string $title, string $text): array
    {
        return $this->SendPush($title, $text);
    }

    /** Values of the placeholders for preview and test: from the current state, else an example. */
    protected function PushValues(string $name): array
    {
        $host = (string) ($this->ReadJson('Info')['hostname'] ?? 'ems-esp');
        switch ($name) {
            case 'Starts':
            case 'Many':
                return $this->WarningValues($this->WarningSettings(), $this->HasBoiler() ? $this->Evaluation()['Results'] : []);
            case 'Fault':
            case 'FaultOver':
                $last = $this->LastFault();
                return $last !== null ? $this->FaultFill($last)
                    : ['{Quelle}' => $this->Translate('Controller'), '{Code}' => 'A11', '{Zusatzcode}' => '1010', '{Zeitraum}' => date('d.m.Y H:i'), '{Bedeutung}' => $this->Translate('no explanation in the fault code pack')];
            case 'Maintenance':
                $due = $this->MaintenanceDue();
                return ['{Code}' => $due !== '' ? $due : 'H03'];
            case 'Offline':
                $since = (int) $this->GetBuffer('OfflineSince');
                return ['{Name}' => $host, '{Seit}' => date('d.m.Y H:i', $since > 0 ? $since : time())];
            case 'Silent':
                $last = (int) $this->GetBuffer('LastMessage');
                return ['{Name}' => $host, '{Seit}' => date('d.m.Y H:i', $last > 0 ? $last : time())];
            case 'Command':
                return ['{Wert}' => $this->Translate('Operating mode'), '{Gesendet}' => 'Eco', '{Gemeldet}' => $this->Translate('comfort')];
        }
        return [];
    }

    /** The visualizations are objects outside this instance: register them, so that Symcon warns before deleting them. */
    private function SyncReferences(): void
    {
        $wanted = array_filter([$this->ReadPropertyInteger('PushVisu1'), $this->ReadPropertyInteger('PushVisu2')], static function (int $id): bool {
            return $id >= 10000;
        });
        foreach ($this->GetReferenceList() as $id) {
            if (!in_array($id, $wanted, true)) {
                $this->UnregisterReference($id);
            }
        }
        foreach ($wanted as $id) {
            if (!in_array($id, $this->GetReferenceList(), true)) {
                $this->RegisterReference($id);
            }
        }
    }

    /** Evaluation of the heat source for the area "Wärmepumpe/Kessel" – all figures come from the archive of Symcon. */
    private function StatsData(): array
    {
        $stats = $this->Evaluation();
        return [
            'Kind'      => $this->StatsKind(),
            'Results'   => (object) $stats['Results'],
            'Available' => EMSESPStats::Available($this->StatsKind(), $this->StatsValues(), true),
            'HasPrice'  => $this->StatsPrice() !== [],
            'PriceVar'  => $this->StatsPrice()['var'] ?? 0,
            'Curves'    => $stats['Curves'],
            'Day'       => date('Y-m-d'),
            'Counters'  => $stats['Counters'],
            'PriceOk'   => $stats['PriceOk'],
            'Ext'       => isset($this->StatsValues()[EMSESPStats::EXT_KEY])
        ];
    }

    /** Reads the archive at most once a minute; in between the result stays in memory (nothing is saved). */
    private function Evaluation(): array
    {
        $now = time();
        $minute = intdiv($now, 60);
        $cache = json_decode($this->GetBuffer('StatsCache'), true);
        if (is_array($cache) && $cache['minute'] === $minute && $cache['kind'] === $this->StatsKind()) {
            return $cache['data'];
        }
        $archive = new EMSESPArchive($now);
        $values = $this->StatsValues();
        $price = $this->StatsPrice();
        $costs = json_decode($this->GetBuffer('StatsCosts'), true) ?: [];
        $data = EMSESPStats::Evaluate($this->StatsKind(), $values, $this->StatsVariables(), $archive, $now, $price, $this->ValueVariable('boiler.outdoortemp'), $costs);
        foreach ($data['Counters'] as $counter => $states) {
            foreach ($states as $index => [$key, $state]) {
                $data['Counters'][$counter][$index] = $this->ArchiveEntry($key, $key === EMSESPStats::EXT_KEY ? (int) ($this->HeatSettings()['ExtMeter'] ?? 0) : $this->ValueVariable($key), $state);
            }
        }
        $data['Curves'] = $this->CurveEntries($archive);
        $data['PriceOk'] = !isset($price['var']) || $archive->IsLogged($price['var']);
        $this->SetBuffer('StatsCosts', json_encode($costs));
        $this->SetBuffer('StatsCache', json_encode(['minute' => $minute, 'kind' => $this->StatsKind(), 'data' => $data]));
        return $data;
    }

    /** Variables of the counters: EMS-ESP key => variable in its area; own meter. */
    private function StatsVariables(): array
    {
        $ids = [EMSESPStats::EXT_KEY => (int) ($this->HeatSettings()['ExtMeter'] ?? 0)];
        foreach (EMSESPStats::COUNTERS[$this->StatsKind()] as $choices) {
            foreach (array_merge(...$choices) as $key) {
                if ($key !== EMSESPStats::EXT_KEY && ($id = $this->ValueVariable($key)) > 0) {
                    $ids[$key] = $id;
                }
            }
        }
        return $ids;
    }

    /** Variable of a value in its area, 0 = not created. */
    private function ValueVariable(string $key): int
    {
        $area = $this->AreaInstances()[$this->Area($key)] ?? 0;
        return $area > 0 ? (int) @IPS_GetObjectIDByIdent(EMSESPCatalog::Ident($key), $area) : 0;
    }

    /** A variable the archive is needed for: key, variable, name and state (ok, type, off, missing, noarea). */
    private function ArchiveEntry(string $key, int $id, string $state): array
    {
        if ($state === 'missing' && $key !== EMSESPStats::EXT_KEY && !isset($this->AreaInstances()[$this->Area($key)])) {
            $state = 'noarea';
        }
        return ['Key' => $key, 'Id' => $id, 'Name' => $this->CounterName($key), 'State' => $state];
    }

    /** Values of the 24-hour curves in the tile (archived as standard is fine). */
    private function CurveEntries(EMSESPArchive $archive): array
    {
        $entries = [];
        foreach ($this->TileSeries() as $name => $key) {
            $power = $name === 'p' && $this->IsHeatPump() ? (int) ($this->HeatSettings()['ExtPower'] ?? 0) : 0;
            if ($power === 0 && !in_array($key, $this->Known(), true)) {
                continue;
            }
            $id = $power > 0 ? $power : $this->ValueVariable($key);
            $state = $archive->State($id);
            $entry = $this->ArchiveEntry($key, $id, $state === 'type' ? 'ok' : $state);
            if ($power > 0 && IPS_VariableExists($power)) {
                $entry['Name'] = IPS_GetName($power);
            }
            $entries[] = $entry;
        }
        return $entries;
    }

    /** Asks the areas to create variables (button "archive now" of the evaluation). */
    private function CreateValues(array $keys): void
    {
        $byArea = [];
        foreach ($keys as $key) {
            if (in_array($key, $this->Known(), true)) {
                $byArea[$this->Area($key)][] = $key;
            }
        }
        foreach ($byArea as $area => $areaKeys) {
            $this->SendDataToChildren(json_encode(['DataID' => EMSESPGUID::TO_AREA, 'Area' => $area, 'Event' => 'create', 'Keys' => $areaKeys]));
        }
    }

    /** Instance "Auswertung" at this gateway, 0 = none. */
    private function EvalInstance(): int
    {
        return $this->AreaInstances()[EMSESPCatalog::EVAL] ?? 0;
    }

    /** "Gesamtenergie (Wärmepumpe)" – how the user finds the counter. */
    private function CounterName(string $key): string
    {
        if ($key === EMSESPStats::EXT_KEY) {
            $meter = (int) ($this->HeatSettings()['ExtMeter'] ?? 0);
            return IPS_VariableExists($meter) ? IPS_GetName($meter) : $this->Translate('own electricity meter');
        }
        $id = $this->ValueVariable($key);
        return ($id > 0 ? IPS_GetName($id) : $this->DisplayName($key)) . ' (' . $this->AreaCaption($this->Area($key)) . ')';
    }

    /** Heat pump or boiler (the boiler device of EMS-ESP stands for both). */
    private function StatsKind(): string
    {
        return $this->IsHeatPump() ? EMSESPStats::KIND_HP : EMSESPStats::KIND_BOILER;
    }

    private function HasBoiler(): bool
    {
        foreach ($this->Known() as $key) {
            if (strncmp($key, 'boiler.', 7) === 0) {
                return true;
            }
        }
        return false;
    }

    /** Settings of the evaluation (own meter, price) – its area sends them; gone with the instance. */
    private function HeatSettings(): array
    {
        $settings = $this->ReadJson('HeatSettings');
        return IPS_InstanceExists((int) ($settings['Instance'] ?? 0)) ? $settings : [];
    }

    /** Values of EMS-ESP plus the reading of the own electricity meter (kWh) of a heat pump. */
    private function StatsValues(): array
    {
        $values = $this->Values();
        $meter = (int) ($this->HeatSettings()['ExtMeter'] ?? 0);
        if ($this->IsHeatPump() && $meter >= 10000 && IPS_VariableExists($meter)) {
            $reading = GetValue($meter);
            if (is_numeric($reading)) {
                $values[EMSESPStats::EXT_KEY] = (float) $reading;
            }
        }
        return $values;
    }

    /** Price: ['var', 'factor' (to ct), 'now' (ct/kWh)] of the price variable, else ['fixed' => ct/kWh], [] = no price. */
    private function StatsPrice(): array
    {
        $settings = $this->HeatSettings();
        $variable = (int) ($settings['PriceVar'] ?? 0);
        if ($variable >= 10000 && IPS_VariableExists($variable) && is_numeric(GetValue($variable))) {
            $factor = (int) ($settings['PriceUnit'] ?? 0) === 1 ? 100 : 1;
            return ['var' => $variable, 'factor' => $factor, 'now' => (float) GetValue($variable) * $factor];
        }
        $price = (float) ($settings['Price'] ?? 0);
        return $price > 0 ? ['fixed' => $price] : [];
    }

    /** Current power of the own meter in W (for the tile), null if none is set. */
    private function ExtPower(): ?float
    {
        $variable = (int) ($this->HeatSettings()['ExtPower'] ?? 0);
        if ($variable < 10000 || !IPS_VariableExists($variable) || !is_numeric(GetValue($variable))) {
            return null;
        }
        return (float) GetValue($variable);
    }

    /** Areas the system reports values for (for the configurator). */
    private function AreaList(): array
    {
        $list = [];
        foreach (EMSESPCatalog::AREAS as $area) {
            $keys = $this->AreaKeys($area);
            if ($keys === []) {
                continue;
            }
            $list[] = [
                'Area'     => $area,
                'Caption'  => $this->AreaCaption($area),
                'Count'    => count($keys),
                'Writable' => count(array_filter($keys, fn(string $key): bool => (bool) ($this->Meta()[$key]['w'] ?? false)))
            ];
        }
        if ($this->HasBoiler()) {
            $available = EMSESPStats::Available($this->StatsKind(), $this->StatsValues(), true);
            $list[] = [
                'Area'          => EMSESPCatalog::EVAL,
                'Caption'       => $this->AreaCaption(EMSESPCatalog::EVAL),
                'Count'         => count(array_filter(EMSESPStats::RESULTS, static fn(array $result): bool => !empty($available[$result[0]]))),
                'Writable'      => 0,
                'Configuration' => $this->EvalConfiguration()
            ];
        }
        return $list;
    }

    /** Settings and ticked results the area "Wärmepumpe/Kessel" had up to build 17 – the configurator hands them to the new instance. */
    private function EvalConfiguration(): array
    {
        $heat = $this->AreaInstances()['Heat'] ?? 0;
        if ($heat === 0) {
            return [];
        }
        $configuration = [];
        foreach (['StartsWarning', 'CyclesMinutes', 'ExtMeter', 'ExtPower', 'Price', 'PriceVar', 'PriceUnit', 'StartsPush', 'StartsPushTitle', 'StartsPushText'] as $name) {
            $configuration[$name] = IPS_GetProperty($heat, $name);
        }
        $rows = [];
        $found = false;
        foreach (array_keys(EMSESPStats::RESULTS) as $result) {
            $exists = @IPS_GetObjectIDByIdent(EMSESPStats::IDENT . $result, $heat) !== false;
            $found = $found || $exists;
            $rows[] = ['Show' => $exists, 'Key' => EMSESPStats::LIST_PREFIX . $result];
        }
        if ($found) {
            $configuration['Values'] = json_encode($rows);
        }
        return $configuration;
    }

    /** Area instances connected to this gateway: area => instance ID. */
    private function AreaInstances(): array
    {
        $result = [];
        foreach (IPS_GetInstanceListByModuleID(EMSESPGUID::AREA) as $id) {
            if (IPS_GetInstance($id)['ConnectionID'] === $this->InstanceID) {
                $area = (string) IPS_GetProperty($id, 'Area');
                $result[$area] ??= $id;
            }
        }
        return $result;
    }

    /**
     * Up to version 1.0 the variables lay directly under the gateway. A new area takes over those of its area
     * (same ID, archive stays) and the selection made here.
     */
    private function Adopt(string $area, int $target): array
    {
        if ($area === EMSESPCatalog::EVAL) {
            return $this->AdoptResults($target);
        }
        $selection = [];
        $rows = in_array($area, EMSESPCatalog::AREAS, true) ? json_decode($this->ReadPropertyString('Values' . $area), true) : [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (isset($row['Key']) && is_string($row['Key'])) {
                $selection[$row['Key']] = (bool) ($row['Show'] ?? false);
            }
        }
        $moved = 0;
        if ($target > 0 && IPS_InstanceExists($target) && IPS_GetInstance($target)['ConnectionID'] === $this->InstanceID) {
            foreach ($this->Known() as $key) {
                if ($this->Area($key) !== $area) {
                    continue;
                }
                $id = @IPS_GetObjectIDByIdent(EMSESPCatalog::Ident($key), $this->InstanceID);
                if ($id !== false && IPS_VariableExists($id)) {
                    IPS_SetParent($id, $target);
                    $selection[$key] = true;
                    $moved++;
                }
            }
        }
        if ($moved > 0) {
            $this->LogMessage(sprintf($this->Translate('%d variables of "%s" moved to the area instance (same ID, archive stays).'), $moved, $this->AreaCaption($area)), KL_NOTIFY);
        }
        return ['Moved' => $moved, 'Selection' => (object) $selection];
    }

    /** The calculated values move from the area "Wärmepumpe/Kessel" (up to build 17) to "Auswertung": same ID, archive and links stay. */
    private function AdoptResults(int $target): array
    {
        $selection = [];
        $heat = $this->AreaInstances()['Heat'] ?? 0;
        if ($heat > 0 && $target === $this->EvalInstance()) {
            foreach (array_keys(EMSESPStats::RESULTS) as $result) {
                $id = @IPS_GetObjectIDByIdent(EMSESPStats::IDENT . $result, $heat);
                if ($id !== false && IPS_VariableExists($id)) {
                    IPS_SetParent($id, $target);
                    $selection[EMSESPStats::LIST_PREFIX . $result] = true;
                }
            }
            $this->SendDataToChildren(json_encode(['DataID' => EMSESPGUID::TO_AREA, 'Area' => 'Heat', 'Event' => 'refresh']));
        }
        if ($selection !== []) {
            $this->LogMessage(sprintf($this->Translate('%d variables of "%s" moved to the area instance (same ID, archive stays).'), count($selection), $this->AreaCaption(EMSESPCatalog::EVAL)), KL_NOTIFY);
        }
        return [
            'Moved'     => count($selection),
            'Selection' => (object) $selection
        ];
    }

    /** Configurator connected to this gateway, 0 = none. */
    private function ConfiguratorID(): int
    {
        foreach (IPS_GetInstanceListByModuleID(EMSESPGUID::CONFIGURATOR) as $id) {
            if (IPS_GetInstance($id)['ConnectionID'] === $this->InstanceID) {
                return $id;
            }
        }
        return 0;
    }

    /** Variables from version 1.0 that still lie under the gateway. */
    private function OldVariables(): int
    {
        $count = 0;
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $id) {
            if (IPS_VariableExists($id) && !array_key_exists(IPS_GetObject($id)['ObjectIdent'], self::CENTRAL)) {
                $count++;
            }
        }
        return $count;
    }

    // ------------------------------------------------------------ control

    private function WriteValue(string $key, $value, string $name): void
    {
        if (!in_array($key, $this->Known(), true)) {
            throw new Exception($this->Translate('This value cannot be changed.'));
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

        [$device, $circuit, $short] = EMSESPCatalog::Split($key);
        $topic = $this->BaseTopic() . '/' . $device . ($circuit !== '' ? '/' . $circuit : '') . '/' . $short;
        $payload = EMSESPCatalog::CommandValue($definition['type'], $value);
        $this->Publish($topic, $payload);
        $times[] = time();
        $this->SetBuffer('WriteTimes', json_encode($times));

        $pending = $this->Pending();
        $expected = $this->Convert($key, $payload);
        $pending[$key] = ['expected' => $expected, 'sent' => $this->FormatValue($key, $expected), 'name' => $name !== '' ? $name : $this->DisplayName($key), 'time' => time()];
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
            $this->LogMessage(sprintf($this->Translate('EMS-ESP did not take over "%s": sent %s, reported %s.'), $entry['name'] ?? $key, $entry['sent'], $now), KL_WARNING);
            $this->PushIfEnabled('Command', ['{Wert}' => $entry['name'] ?? $key, '{Gesendet}' => $entry['sent'], '{Gemeldet}' => $now]);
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

    private function Publish(string $topic, string $payload): void
    {
        $this->SendDebug('Send ' . $topic, $payload, 0);
        // Never retained: EMS-ESP ignores retained commands (they would run again on every reconnect)
        $this->SendDataToParent(json_encode([
            'DataID'           => EMSESPGUID::MQTT_TX,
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
        $details = [];
        foreach ($info['devices'] as $device) {
            if (is_array($device) && isset($device['type'], $device['name']) && is_string($device['type'])) {
                $brand = is_string($device['brand'] ?? null) ? trim($device['brand']) : '';
                $name = trim($brand . ' ' . $device['name']);
                $devices[strtolower($device['type'])][] = $name;
                // Brand and product id: which fault code pack and which of its entries apply to the device
                $product = $device['productID'] ?? $device['productid'] ?? $device['product_id'] ?? null;
                $details[strtolower($device['type'])][] = ['name' => (string) $device['name'], 'brand' => $brand, 'product' => is_numeric($product) ? (int) $product : null];
            }
        }
        $this->WriteAttributeString('Devices', json_encode($devices, self::JSON_FLAGS));
        $this->WriteAttributeString('DeviceInfo', json_encode($details, self::JSON_FLAGS));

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
        foreach ($this->SensorNames() as $sensorKey => $name) {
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

    protected function HttpPost(string $url, string $json): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $json,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => self::HTTP_TIMEOUT,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json']
        ]);
        $body = curl_exec($curl);
        $code = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        $this->SendDebug('POST ' . parse_url($url, PHP_URL_PATH), 'HTTP ' . $code, 0); // never the body: it holds the password
        return [$body === false ? 0 : $code, is_string($body) ? $body : ''];
    }

    /** All messages of the module in one place: name · section where it is set · condition · push. */
    private function MessagesOverview(): array
    {
        $on = $this->Translate('push on');
        $off = $this->Translate('push off');
        $faults = $this->Translate('Faults and maintenance');
        $here = $this->Translate('Messages');
        $warnings = $this->WarningSettings();
        $minutes = (int) $warnings['CyclesMinutes'];
        $starts = (int) $warnings['StartsWarning'];
        $lines = [
            [$this->Translate('New fault'), $faults, $this->Translate('new entry in "last fault" of a device'), $this->ReadPropertyBoolean('FaultPush')],
            [$this->Translate('Fault over'), $faults, $this->Translate('the device reports the end of the fault'), $this->ReadPropertyBoolean('FaultOverPush')],
            [$this->Translate('Maintenance due'), $faults, $this->Translate('maintenance message of the boiler or maintenance code'), $this->ReadPropertyBoolean('MaintenancePush')],
            [$this->Translate('EMS-ESP offline'), $here, $this->Translate('EMS-ESP leaves MQTT'), $this->ReadPropertyBoolean('OfflinePush')],
            [$this->Translate('No messages'), $here, $this->Translate('10 minutes nothing from EMS-ESP'), $this->ReadPropertyBoolean('SilentPush')],
            [$this->Translate('Command not taken over'), $here, $this->Translate('the system reports another value'), $this->ReadPropertyBoolean('CommandPush')],
            [$this->Translate('Heating is cycling'), $here, $minutes > 0 ? sprintf($this->Translate('below %d min per start'), $minutes) : $this->Translate('off'), $warnings['StartsPush']],
            [$this->Translate('Many starts'), $here, $starts > 0 ? sprintf($this->Translate('from %d starts a day'), $starts) : $this->Translate('off'), $warnings['ManyPush']]
        ];
        return array_map(function (array $line) use ($on, $off): string {
            return '• ' . $line[0] . '  ·  ' . $line[1] . '  ·  ' . $line[2] . '  ·  ' . ($line[3] ? $on : $off);
        }, $lines);
    }

    // ------------------------------------------------------------ form

    private function FillForm(array $items): array
    {
        $result = [];
        foreach ($items as $item) {
            if (isset($item['items'])) {
                $item['items'] = $this->FillForm($item['items']);
            }
            switch ($item['name'] ?? '') {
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
                case 'AreasInfo':
                    $item['caption'] = $this->AreasInfoText();
                    break;
                case 'CreateConfigurator':
                    $item['visible'] = $this->ConfiguratorID() === 0;
                    break;
                case 'OpenConfigurator':
                    $id = $this->ConfiguratorID();
                    if ($id === 0) {
                        continue 2;
                    }
                    $item['objectID'] = $id;
                    break;
                case 'Areas':
                    $item['values'] = $this->AreaRows();
                    if ($item['values'] === []) {
                        continue 2;
                    }
                    $item['rowCount'] = count($item['values']);
                    break;
                case 'TimeTextInfo':
                    $item['caption'] = $this->TimeTextInfo();
                    break;
                case 'OldVariables':
                    $old = $this->OldVariables();
                    if ($old === 0) {
                        continue 2;
                    }
                    $item['caption'] = sprintf($this->Translate('%d variables from version 1.0 still lie under the gateway. A newly created area takes over those of its area (same ID, archive stays).'), $old);
                    break;
                case 'SystemPanel':
                    $item['caption'] = $this->SystemCaption();
                    break;
                case 'SystemInfo':
                    $item['caption'] = $this->SystemText();
                    break;
                case 'CentralPanel':
                    $created = count(array_filter($this->CentralKeys(), function (string $key): bool {
                        return @$this->GetIDForIdent($key) !== false;
                    }));
                    $item['caption'] = sprintf($this->Translate('Variables of the central unit (%d of %d created)'), $created, count($this->CentralKeys()));
                    break;
                case 'CentralValues':
                    $item['values'] = $this->CentralRows();
                    $item['rowCount'] = count($item['values']);
                    break;
                case 'PushVisu1Kind':
                    $item['caption'] = $this->TargetKindText($this->ReadPropertyInteger('PushVisu1'));
                    break;
                case 'PushVisu2Kind':
                    $item['caption'] = $this->TargetKindText($this->ReadPropertyInteger('PushVisu2'));
                    break;
                case 'PushRowFault':
                case 'PushRowFaultOver':
                case 'PushRowOffline':
                case 'PushRowSilent':
                case 'PushRowCommand':
                case 'PushRowStarts':
                case 'PushRowMany':
                    $item = $this->PushElements(substr($item['name'], 7));
                    break;
                case 'PushRowMaintenance':
                    // as maintenance message, or as a code the fault code pack calls maintenance
                    $reported = in_array('boiler.maintenancemessage', $this->Known(), true) || ($this->ReadJson('FaultPacks')['packs'] ?? []) !== [];
                    $item = $this->PushElements('Maintenance', $reported, $reported ? '' : $this->Translate('not reported by the system'));
                    break;
                case 'MessagesOverview':
                    foreach ($this->MessagesOverview() as $line) {
                        $result[] = ['type' => 'Label', 'caption' => $line];
                    }
                    continue 2;
                case 'CyclesMinutesInfo':
                    $item['caption'] = $this->StatsKind() === EMSESPStats::KIND_HP
                        ? $this->Translate('0 = off. EMS-ESP marks a day below 10 min per start as cycling (heat pump).')
                        : $this->Translate('0 = off. EMS-ESP marks a day below 5 min per start as cycling (burner).');
                    break;
                case 'OldWarnings':
                    if ($this->OldWarningsArea() === 0) {
                        continue 2;
                    }
                    break;
                case 'OldWarningsInfo':
                    $area = $this->OldWarningsArea();
                    $item['caption'] = $area > 0 ? $this->OldWarningsText($area) : '';
                    break;
                case 'FaultTargetInfo':
                    $targets = array_map('IPS_GetName', $this->PushTargets());
                    $item['caption'] = $targets === [] ? $this->Translate('Push: no target set yet (section "Notifications").')
                        : sprintf($this->Translate('Push goes to: %s – set under "Notifications".'), implode(', ', $targets));
                    break;
                case 'FaultPackInfo':
                    $item['caption'] = $this->FaultPackInfo();
                    break;
                case 'FaultLogPanel':
                    $item['caption'] = sprintf($this->Translate('Fault log (%d entries)'), count($this->FaultLog()));
                    break;
                case 'FaultLog':
                    $item['values'] = $this->FaultRows();
                    break;
            }
            $result[] = $item;
        }
        return $result;
    }

    /** How many text variables the switch "operating times as text" concerns (created operating times per area). */
    private function TimeTextInfo(): string
    {
        $parts = [];
        $total = 0;
        foreach ($this->AreaInstances() as $area => $id) {
            $count = 0;
            foreach (IPS_GetChildrenIDs($id) as $child) {
                $key = $this->KeyForIdent(IPS_GetObject($child)['ObjectIdent']);
                $meta = $key !== null ? ($this->Meta()[$key] ?? null) : null;
                if ($meta !== null && $meta['type'] === 'number' && !$meta['w'] && in_array(mb_strtolower((string) $meta['uom']), ['min', 'minutes', 'minuten'], true)) {
                    $count++;
                }
            }
            if ($count > 0) {
                $parts[] = $this->AreaCaption($area) . ' ' . $count;
                $total += $count;
            }
        }
        if ($total === 0) {
            return $this->Translate('No operating times created yet – tick them in the areas (e.g. heat pump: total operating time).');
        }
        return sprintf($this->Translate('Concerns currently %d created values: %s.'), $total, implode(', ', $parts));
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

    private function AreasInfoText(): string
    {
        if ($this->Known() === []) {
            return $this->Translate('The areas appear here as soon as EMS-ESP sends data.');
        }
        $text = $this->Translate('The values are created by the areas (heat pump, hot water, heating circuits …). The areas are created in the EMS-ESP Konfigurator – the list below is only an overview.');
        if ($this->Meta() === []) {
            $text .= ' ' . $this->Translate('Without API key the areas only offer the basic values and the sensors – enter it under "Connection".');
        }
        return $text;
    }

    private function AreaRows(): array
    {
        $instances = $this->AreaInstances();
        $rows = [];
        foreach ($this->AreaList() as $entry) {
            $id = $instances[$entry['Area']] ?? 0;
            $created = 0;
            if ($id > 0) {
                foreach (IPS_GetChildrenIDs($id) as $child) {
                    $created += IPS_VariableExists($child) ? 1 : 0;
                }
            }
            $rows[] = [
                'Area'     => $entry['Caption'],
                'Count'    => $entry['Count'],
                'Instance' => $id > 0 ? sprintf('%s (%d)', IPS_GetName($id), $id) : $this->Translate('– none yet'),
                'Created'  => $id > 0 ? (string) $created : ''
            ];
        }
        return $rows;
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

    // ------------------------------------------------------------ data (EMSESPValues) and helpers

    protected function Known(): array
    {
        if ($this->known === null) {
            $known = json_decode($this->ReadAttributeString('Known'), true);
            $this->known = is_array($known) ? $known : [];
        }
        return $this->known;
    }

    protected function Meta(): array
    {
        if ($this->meta === null) {
            $this->meta = $this->ReadJson('Meta');
        }
        return $this->meta;
    }

    /** Last reported value of every key (lost on a restart; EMS-ESP sends its data topics retained). */
    protected function Values(): array
    {
        if ($this->values === null) {
            $values = json_decode($this->GetBuffer('Values'), true);
            $this->values = is_array($values) ? $values : [];
        }
        return $this->values;
    }

    protected function BoolWords(): array
    {
        return $this->ReadJson('BoolWords');
    }

    protected function SensorNames(): array
    {
        return $this->ReadJson('SensorNames');
    }

    protected function SensorUnits(): array
    {
        return $this->ReadJson('SensorUnits');
    }

    /** The gateway checks only what EMS-ESP allows – the approval is given in each area. */
    protected function ControlAllowed(): bool
    {
        return true;
    }

    protected function IsHeatPump(): bool
    {
        foreach ($this->Known() as $key) {
            if (strncmp($key, 'boiler.hp', 9) === 0) {
                return true;
            }
        }
        return false;
    }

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

    private function Key(string $device, string $circuit, string $name): string
    {
        return $device . '.' . ($circuit !== '' ? $circuit . '.' : '') . $name;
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
        $this->values = null;
    }

    private function SetStatusIfChanged(int $status): void
    {
        if ($this->GetStatus() !== $status) {
            $this->SetStatus($status);
        }
    }
}
