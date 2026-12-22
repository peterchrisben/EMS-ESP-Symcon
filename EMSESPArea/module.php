<?php

declare(strict_types=1);

/*
 * EMS-ESP – Symcon module for heating systems and heat pumps with an EMS-ESP gateway
 * Copyright (c) 2026 Peter Chrisben – CC BY-NC-SA 4.0
 *
 * Area ("EMS-ESP Bereich"): one part of the heating system – heat pump or boiler, hot water, a heating circuit,
 * solar, controller or the sensors of the gateway. Hangs at the EMS-ESP gateway, creates the values ticked
 * in its list directly below itself (switchable ones too – the action of a variable goes to the instance
 * directly above it) and sends changes to the gateway.
 */

require_once __DIR__ . '/../libs/EMSESPVersion.php';
require_once __DIR__ . '/../libs/EMSESPCatalog.php';
require_once __DIR__ . '/../libs/EMSESPGUID.php';
require_once __DIR__ . '/../libs/EMSESPValues.php';
require_once __DIR__ . '/../libs/EMSESPStats.php';
require_once __DIR__ . '/../libs/EMSESPPush.php';

class EMSESPArea extends IPSModule
{
    use EMSESPValues {
        DisplayName as private ReportedName;
    }
    use EMSESPPush;

    private const STATUS_NO_GATEWAY = 201;
    private const LIST_ROWS = 15;
    private const TEXT_SUFFIX = '#text';   // list key of the text row of an operating time
    private const STATS_IDENT = 'calc_';   // ident prefix of the evaluation variables
    private const STATS_SIGNATURE = 'stats17'; // raise it when StatsDisplay changes
    private const CYCLES_MIN_STARTS = 4;   // the warning "minutes per start" needs this many starts a day
    private const STATS_POSITION = 9000;   // evaluation variables after the reported values
    /** Push messages of the area (targets are set in the gateway): name => [switch, title, text, placeholders, dialog]. */
    private const PUSH_MESSAGES = [
        'Starts' => ['Also send the warning as push message', 'Heating is cycling',
            '{Starts} starts today, on average {Laufzeit} per start – the heat source is cycling.',
            'Placeholders: {Starts} = starts today, {Laufzeit} = running time per start (e.g. "12 min"), {Schwelle} = warning from starts, {Minuten} = warning below minutes, {Arbeitszahl} = performance factor today. At most 256 characters.',
            'Push message for the cycling warning']
    ];
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    /** Data of the gateway, read once per call. */
    private ?array $data = null;
    private ?array $selection = null;
    private ?int $archive = null;

    public function Create()
    {
        parent::Create();
        $this->ConnectParent(EMSESPGUID::GATEWAY);

        $this->RegisterPropertyString('Area', '');
        $this->RegisterPropertyBoolean('AllowControl', false);
        $this->RegisterPropertyString('Values', '[]');
        // Evaluation (only area "Wärmepumpe" of a heat pump): which groups are offered in the list
        foreach (EMSESPStats::GROUPS_ON as $group => $on) {
            $this->RegisterPropertyBoolean('Eval' . $group, $on);
        }
        $this->RegisterPropertyInteger('StartsWarning', 0);  // warning from this many starts per day, 0 = off
        $this->RegisterPropertyInteger('CyclesMinutes', 0);  // warning below this many minutes per start (from 4 starts a day), 0 = off
        $this->RegisterPropertyInteger('ExtMeter', 0);       // own electricity meter of the heat pump (kWh, reading)
        $this->RegisterPropertyInteger('ExtPower', 0);       // own power measurement of the heat pump (W)
        $this->RegisterPropertyFloat('Price', 0);            // energy price in ct/kWh
        $this->RegisterPropertyInteger('PriceVar', 0);       // or a variable with the price
        $this->RegisterPropertyInteger('PriceUnit', 0);      // unit of the price variable: 0 = ct/kWh, 1 = €/kWh
        $this->RegisterPushProperties();                      // StartsPush, StartsPushTitle, StartsPushText

        $this->RegisterAttributeString('Signatures', '{}');   // ident => md5 of type and display, to update only on change
        $this->RegisterAttributeString('Defaults', '{}');     // selection taken over from the gateway (version 1.0)
        $this->RegisterAttributeBoolean('Adopted', false);
        $this->RegisterAttributeString('StartsWarned', '{}'); // day and starts of the last warning (for the all-clear)
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->data = null;
        $this->selection = null;
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        // Created by the configurator, the instance is often connected to the gateway only after ApplyChanges:
        // react to connecting and to the gateway becoming active, not only to "Apply changes"
        $this->RegisterMessage($this->InstanceID, FM_CONNECT);
        $this->RegisterMessage($this->InstanceID, FM_DISCONNECT);
        $this->WatchGateway();
        $this->SyncReferences();

        $area = $this->AreaName();
        $this->SetReceiveDataFilter($area === '' ? '.*"Area":"-none-".*' : '.*"Area":"(' . $area . '|\*)".*');
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        $this->Activate();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        switch ($Message) {
            case IPS_KERNELSTARTED:
            case FM_CONNECT:
            case FM_DISCONNECT:
                $this->ApplyChanges();
                break;
            case IM_CHANGESTATUS:
                if ($SenderID === (int) $this->GetBuffer('Gateway') && (int) ($Data[0] ?? 0) === 102) {
                    $this->Activate();
                }
                break;
        }
    }

    /** Values and notices of the gateway. */
    public function ReceiveData($JSONString)
    {
        $data = json_decode($JSONString, true);
        $area = $this->AreaName();
        if (!is_array($data) || $area === '' || !in_array($data['Area'] ?? '', [$area, '*'], true)) {
            return '';
        }
        switch ($data['Event'] ?? '') {
            case 'refresh':
                $this->Activate();
                break;
            case 'values':
                if (!is_array($data['Values'] ?? null)) {
                    break;
                }
                if ($this->GetStatus() !== 102) {
                    $this->Activate(); // values arrive, but the area was not ready yet: fetch everything
                    break;
                }
                $this->MergeValues($data['Values']);
                foreach ($data['Values'] as $key => $value) {
                    $this->StoreValue((string) $key, $value);
                    $this->StoreTimeText((string) $key, $value);
                }
                break;
            case 'stats':
                if (!is_array($data['Stats'] ?? null) || $this->GetStatus() !== 102) {
                    break;
                }
                $known = $this->Data();
                $known['Stats'] = $data['Stats'];
                $this->data = $known;
                $this->SetBuffer('Data', json_encode($known, self::JSON_FLAGS));
                $this->StoreStats();
                $this->CheckStarts();
                break;
        }
        return '';
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Select':
                $this->SelectValues((string) $Value);
                return;
            case 'Details':
                $this->ShowDetails((string) $Value);
                return;
        }
        if ($this->HandlePushAction((string) $Ident, (string) $Value)) {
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
        if ($this->AreaName() !== '') {
            $this->Refresh();
        }
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $form['elements'] = $this->FillForm($form['elements']);
        return json_encode(EMSESPVersion::Append($form), self::JSON_FLAGS);
    }

    // ------------------------------------------------------------ data of the gateway

    /** Fetches the data of the gateway, takes over old variables once, creates the variables and sets the status. */
    private function Activate(): void
    {
        if ($this->AreaName() === '') {
            $this->SetStatusIfChanged(104);
            return;
        }
        if (!$this->Refresh()) {
            $this->SetStatusIfChanged(self::STATUS_NO_GATEWAY);
            return;
        }
        $this->AdoptOnce();
        $this->MaintainValues();
        $this->SendSettings();
        $this->SetStatusIfChanged(102);
    }

    /** The gateway calculates the evaluation: it needs the own meter, the price and the warnings of this area. */
    private function SendSettings(): void
    {
        if ($this->AreaName() !== 'Heat' || !$this->HasActiveParent()) {
            return;
        }
        $settings = ['Instance' => $this->InstanceID, 'StartsPush' => $this->ReadPropertyBoolean('StartsPush')];
        foreach (['ExtMeter', 'ExtPower', 'PriceVar', 'PriceUnit', 'StartsWarning', 'CyclesMinutes'] as $name) {
            $settings[$name] = $this->ReadPropertyInteger($name);
        }
        $settings['Price'] = $this->ReadPropertyFloat('Price');
        @$this->SendDataToParent(json_encode(['DataID' => EMSESPGUID::TO_GATEWAY, 'Function' => 'Settings', 'Settings' => $settings]));
    }

    /** Variables chosen in the form are references of this instance (Symcon warns before deleting them). */
    private function SyncReferences(): void
    {
        $wanted = [];
        foreach (['ExtMeter', 'ExtPower', 'PriceVar'] as $name) {
            $id = $this->ReadPropertyInteger($name);
            if ($id >= 10000) {
                $wanted[] = $id;
            }
        }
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

    /** Status changes of the connected gateway (it becomes active after a restart or a new connection). */
    private function WatchGateway(): void
    {
        $before = (int) $this->GetBuffer('Gateway');
        $now = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($before === $now) {
            return;
        }
        if ($before > 0) {
            $this->UnregisterMessage($before, IM_CHANGESTATUS);
        }
        if ($now > 0) {
            $this->RegisterMessage($now, IM_CHANGESTATUS);
        }
        $this->SetBuffer('Gateway', (string) $now);
    }

    /** Fetches keys, names, lists and values of this area from the gateway. */
    private function Refresh(): bool
    {
        if (!$this->HasActiveParent()) {
            return false;
        }
        $raw = @$this->SendDataToParent(json_encode(['DataID' => EMSESPGUID::TO_GATEWAY, 'Function' => 'Data', 'Area' => $this->AreaName()]));
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || !isset($data['Keys'])) {
            return false;
        }
        $this->SetBuffer('Data', (string) $raw);
        $this->data = $data;
        return true;
    }

    private function Data(): array
    {
        if ($this->data === null) {
            $data = json_decode($this->GetBuffer('Data'), true);
            $this->data = is_array($data) ? $data : [];
        }
        return $this->data;
    }

    private function MergeValues(array $values): void
    {
        $data = $this->Data();
        if ($data === []) {
            return;
        }
        $data['Values'] = array_merge(is_array($data['Values'] ?? null) ? $data['Values'] : [], $values);
        $this->data = $data;
        $this->SetBuffer('Data', json_encode($data, self::JSON_FLAGS));
    }

    /** Once: take over the variables of this area that lay under the gateway up to version 1.0. */
    private function AdoptOnce(): void
    {
        if ($this->ReadAttributeBoolean('Adopted')) {
            return;
        }
        $raw = @$this->SendDataToParent(json_encode(['DataID' => EMSESPGUID::TO_GATEWAY, 'Function' => 'Adopt', 'Area' => $this->AreaName(), 'Target' => $this->InstanceID]));
        $result = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($result)) {
            return;
        }
        $this->WriteAttributeString('Defaults', json_encode($result['Selection'] ?? [], self::JSON_FLAGS));
        $this->WriteAttributeBoolean('Adopted', true);
        $this->selection = null;
    }

    // ------------------------------------------------------------ variables

    /** Creates, updates or removes the variables according to the selection. */
    private function MaintainValues(): void
    {
        $signatures = $this->ReadJson('Signatures');
        $before = $signatures;
        foreach ($this->AreaKeys($this->AreaName()) as $order => $key) {
            $ident = EMSESPCatalog::Ident($key);
            if ($this->IsShown($key)) {
                $this->EnsureVariable($key, ($order + 1) * 10, $signatures);
            } elseif (@$this->GetIDForIdent($ident) !== false && !$this->IsArchived($ident)) {
                $this->UnregisterVariable($ident);
                unset($signatures[$ident]);
            }
            if ($this->IsOperatingTime($key)) {
                $this->MaintainTimeText($key, ($order + 1) * 10, $signatures);
            }
        }
        $this->MaintainStats($signatures);
        if ($signatures !== $before) {
            $this->WriteAttributeString('Signatures', json_encode($signatures));
        }
    }

    private function EnsureVariable(string $key, int $position, array &$signatures): void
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
        $position = $id !== false ? (int) IPS_GetObject($id)['ObjectPosition'] : $position;
        $this->MaintainVariable($ident, $name, $type, $this->Display($definition), $position, true);
        if ($definition['writable']) {
            $this->EnableAction($ident);
        } else {
            $this->DisableAction($ident);
        }
        $signatures[$ident] = $signature;
        // New, taken over or with a new type of display: bring the value up to date (writes only on change)
        if (array_key_exists($key, $this->Values())) {
            $this->StoreValue($key, $this->Values()[$key]);
        }
    }

    /**
     * Operating time also as text ("51 Tage 9 Std 36 Min"): a second variable with the same name directly below
     * the one in minutes (a neighbour, not a child). The variable in minutes stays as it is (archive, charts).
     */
    private function MaintainTimeText(string $key, int $position, array &$signatures): void
    {
        $textKey = $key . self::TEXT_SUFFIX;
        $ident = EMSESPCatalog::Ident($key) . '_text';
        $id = @$this->GetIDForIdent($ident);
        if (!$this->TimeTextEnabled() || !$this->IsShown($textKey)) {
            if ($id !== false && !$this->IsArchived($ident)) {
                $this->UnregisterVariable($ident);
                unset($signatures[$ident]);
            }
            return;
        }
        if ($id === false) {
            $minutes = @$this->GetIDForIdent(EMSESPCatalog::Ident($key));
            $name = $minutes !== false ? IPS_GetName($minutes) : $this->DisplayName($key);
            $position = ($minutes !== false ? (int) IPS_GetObject($minutes)['ObjectPosition'] : $position) + 1;
            $this->MaintainVariable($ident, $name, VARIABLETYPE_STRING, ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION], $position, true);
            $signatures[$ident] = 'text';
        }
        $this->StoreTimeText($key, $this->Values()[$key] ?? null);
    }

    private function StoreTimeText(string $key, $raw): void
    {
        $ident = EMSESPCatalog::Ident($key) . '_text';
        if (!is_numeric($raw) || @$this->GetIDForIdent($ident) === false) {
            return;
        }
        $text = $this->TimeText((float) $raw);
        if (IPS_GetVariable($this->GetIDForIdent($ident))['VariableUpdated'] === 0 || $this->GetValue($ident) !== $text) {
            $this->SetValue($ident, $text);
        }
    }

    /** Minutes as "51 Tage 9 Std 36 Min", "9 Std 36 Min" or "36 Min". */
    private function TimeText(float $minutes): string
    {
        $total = (int) round(max(0.0, $minutes));
        $days = intdiv($total, 1440);
        $hours = intdiv($total % 1440, 60);
        $rest = $total % 60;
        $parts = [];
        if ($days > 0) {
            $parts[] = sprintf($days === 1 ? $this->Translate('%d day') : $this->Translate('%d days'), $days);
        }
        if ($days > 0 || $hours > 0) {
            $parts[] = sprintf($this->Translate('%d h'), $hours);
        }
        $parts[] = sprintf($this->Translate('%d min'), $rest);
        return implode(' ', $parts);
    }

    /** Operating times: values EMS-ESP reports in minutes and that cannot be changed (settings in minutes stay as they are). */
    private function IsOperatingTime(string $key): bool
    {
        $meta = $this->Meta()[$key] ?? null;
        return $meta !== null && $meta['type'] === 'number' && !$meta['w'] && in_array(mb_strtolower((string) $meta['uom']), ['min', 'minutes', 'minuten'], true);
    }

    private function TimeTextEnabled(): bool
    {
        return !empty($this->Data()['TimeText']);
    }

    // ------------------------------------------------------------ evaluation (heat pump)

    /** Data of the evaluation from the gateway – only in the area "Wärmepumpe" of a heat pump. */
    private function Stats(): ?array
    {
        $stats = $this->Data()['Stats'] ?? null;
        return $this->AreaName() === 'Heat' && is_array($stats) ? $stats : null;
    }

    /** Heat pump or boiler. */
    private function StatsKind(): string
    {
        return (string) ($this->Stats()['Kind'] ?? EMSESPStats::KIND_HP);
    }

    /** Group of this kind of heat source, switched on in this area and deliverable by the system. */
    private function GroupOn(string $group): bool
    {
        $stats = $this->Stats();
        return $stats !== null && in_array($group, EMSESPStats::Groups($this->StatsKind()), true)
            && !empty($stats['Available'][$group]) && $this->ReadPropertyBoolean('Eval' . $group);
    }

    /** Name of a result ("Brennerstarts" at a boiler). */
    private function StatsName(string $result): string
    {
        $name = $this->StatsKind() === EMSESPStats::KIND_BOILER ? (EMSESPStats::BOILER_NAMES[$result] ?? EMSESPStats::RESULTS[$result][1]) : EMSESPStats::RESULTS[$result][1];
        return $this->Translate($name);
    }

    /** Results offered in the list (groups switched on), in their fixed order. */
    private function StatsKeys(): array
    {
        $keys = [];
        foreach (EMSESPStats::RESULTS as $result => [$group]) {
            if ($this->GroupOn($group)) {
                $keys[] = $result;
            }
        }
        return $keys;
    }

    private function StatsResult(string $result)
    {
        return $this->Stats()['Results'][$result] ?? null;
    }

    /** Creates or removes the evaluation variables; archived ones stay (like the reported values). */
    private function MaintainStats(array &$signatures): void
    {
        $offered = $this->StatsKeys();
        $order = 0;
        foreach (EMSESPStats::RESULTS as $result => [, , $kind]) {
            $order++;
            $ident = self::STATS_IDENT . $result;
            $id = @$this->GetIDForIdent($ident);
            if (!in_array($result, $offered, true) || !$this->IsShown(EMSESPStats::LIST_PREFIX . $result)) {
                if ($id !== false && !$this->IsArchived($ident)) {
                    $this->UnregisterVariable($ident);
                    unset($signatures[$ident]);
                }
                continue;
            }
            if ($id === false || ($signatures[$ident] ?? '') !== self::STATS_SIGNATURE) {
                $type = $kind === 'count' ? VARIABLETYPE_INTEGER : VARIABLETYPE_FLOAT;
                $this->MaintainVariable($ident, $this->StatsName($result), $type, $this->StatsDisplay($kind), self::STATS_POSITION + $order, true);
                $signatures[$ident] = self::STATS_SIGNATURE;
            }
            $this->StoreStat($result);
        }
    }

    private function StoreStats(): void
    {
        foreach (array_keys(EMSESPStats::RESULTS) as $result) {
            $this->StoreStat($result);
        }
    }

    private function StoreStat(string $result): void
    {
        $ident = self::STATS_IDENT . $result;
        $id = @$this->GetIDForIdent($ident);
        $value = $this->StatsResult($result);
        if ($id === false || $this->Stats() === null) {
            return;
        }
        $value = $value ?? 0; // not archived: "–"
        $value = IPS_GetVariable($id)['VariableType'] === VARIABLETYPE_INTEGER ? (int) $value : (float) $value;
        if (IPS_GetVariable($id)['VariableUpdated'] === 0 || $this->GetValue($ident) !== $value) {
            $this->SetValue($ident, $value);
        }
    }

    /** 0 shows "–": nothing in the period yet, or the counters are not archived. */
    private function StatsDisplay(string $kind): array
    {
        switch ($kind) {
            case 'cop':
                return $this->DashDisplay('', 2);
            case 'minutes':
                return $this->DashDisplay(' min', 0);
            case 'kwh':
                return $this->DashDisplay(' kWh', 2);
            case 'percent':
                return $this->DashDisplay(' %', 1);
            case 'euro':
                return $this->DashDisplay(' €', 2);
        }
        return $this->DashDisplay('', 0);
    }

    private function DashDisplay(string $suffix, int $digits): array
    {
        $dash = [
            'IntervalMinValue' => 0, 'IntervalMaxValue' => 0,
            'ConstantActive' => true, 'ConstantValue' => '–',
            'ConversionFactor' => 1,
            'PrefixActive' => false, 'PrefixValue' => '', 'SuffixActive' => false, 'SuffixValue' => '',
            'DigitsActive' => false, 'DigitsValue' => 0,
            'IconActive' => false, 'IconValue' => '',
            'ColorActive' => false, 'ColorValue' => -1
        ];
        return [
            'PRESENTATION'     => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
            'SUFFIX'           => $suffix,
            'DIGITS'           => $digits,
            'INTERVALS_ACTIVE' => true,
            'INTERVALS'        => json_encode([$dash], JSON_UNESCAPED_UNICODE)
        ];
    }

    /** Text of a result for list and overview ("4,21", "38,40 kWh", "7", "52 min", "–"). */
    private function StatsText(string $result): string
    {
        $value = $this->StatsResult($result);
        if (!is_numeric($value)) {
            return '';
        }
        $kind = EMSESPStats::RESULTS[$result][2];
        if ((float) $value === 0.0 && in_array($kind, ['cop', 'minutes'], true)) {
            return '–';
        }
        $digits = ['cop' => 2, 'kwh' => 2, 'percent' => 1, 'euro' => 2, 'count' => 0, 'minutes' => 0][$kind];
        $text = number_format((float) $value, $digits, $this->Translate('.'), '');
        return $text . ['cop' => '', 'kwh' => ' kWh', 'percent' => ' %', 'euro' => ' €', 'count' => '', 'minutes' => ' min'][$kind];
    }

    /**
     * Warning when the heat source cycles (once a day): more starts per day than set, or – from 4 starts on – fewer
     * minutes per start on average than set (the rule of EMS-ESP: 10 min heat pump, 5 min burner). The all-clear
     * follows on the next day if a warning was given.
     */
    private function CheckStarts(): void
    {
        $stats = $this->Stats();
        $starts = $this->StatsResult('starts_day');
        if ($stats === null || !is_numeric($starts) || ($stats['Day'] ?? '') === '') {
            return;
        }
        $day = (string) $stats['Day'];
        $warned = $this->ReadJson('StartsWarned');
        if (isset($warned['day']) && $warned['day'] !== $day) {
            $this->LogMessage(sprintf($this->Translate('%s: new day, the count of starts begins again (yesterday %d starts).'), $this->Source(), (int) $warned['starts']), KL_NOTIFY);
            $this->WriteAttributeString('StartsWarned', '{}');
            $warned = [];
        }
        $runtime = $this->StatsResult('runtime_day');
        $limit = $this->ReadPropertyInteger('StartsWarning');
        $minutes = $this->ReadPropertyInteger('CyclesMinutes');
        $tooMany = $limit > 0 && (int) $starts >= $limit;
        $tooShort = $minutes > 0 && (int) $starts >= self::CYCLES_MIN_STARTS && is_numeric($runtime) && (float) $runtime < $minutes;
        if (!$tooMany && !$tooShort) {
            return;
        }
        if (!isset($warned['day'])) {
            $text = $tooMany
                ? sprintf($this->Translate('%s started %d times today (warning from %d) – on average %s per start. Many short runs point to cycling.'), $this->Source(), (int) $starts, $limit, $this->StatsText('runtime_day'))
                : sprintf($this->Translate('%s: on average only %s per start today (%d starts, warning below %d min) – the heat source is cycling.'), $this->Source(), $this->StatsText('runtime_day'), (int) $starts, $minutes);
            $this->LogMessage($text, KL_WARNING);
            $this->PushIfEnabled('Starts', $this->PushValues('Starts'));
        }
        $now = ['day' => $day, 'starts' => (int) $starts];
        if ($now !== $warned) {
            $this->WriteAttributeString('StartsWarned', json_encode($now)); // starts of the day for the all-clear
        }
    }

    /** "Kompressor" or "Brenner" – what starts. */
    private function Source(): string
    {
        return $this->StatsKind() === EMSESPStats::KIND_BOILER ? $this->Translate('Burner') : $this->Translate('Compressor');
    }

    // ------------------------------------------------------------ push messages (targets are set in the gateway)

    protected function PushValues(string $name): array
    {
        $starts = $this->StatsText('starts_day');
        return [
            '{Starts}'      => $starts !== '' ? $starts : '0',
            '{Schwelle}'    => (string) $this->ReadPropertyInteger('StartsWarning'),
            '{Minuten}'     => (string) $this->ReadPropertyInteger('CyclesMinutes'),
            '{Laufzeit}'    => $this->StatsText('runtime_day'),
            '{Arbeitszahl}' => $this->StatsText('cop_day')
        ];
    }

    /** Sends through the gateway; returns ['sent' => names, 'errors' => texts]. */
    protected function DeliverPush(string $title, string $text): array
    {
        $raw = $this->HasActiveParent() ? @$this->SendDataToParent(json_encode(['DataID' => EMSESPGUID::TO_GATEWAY, 'Function' => 'Push', 'Title' => $title, 'Text' => $text], self::JSON_FLAGS)) : null;
        $result = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($result)) {
            return ['sent' => [], 'errors' => [$this->Translate('The EMS-ESP gateway did not answer.')]];
        }
        return ['sent' => (array) ($result['sent'] ?? []), 'errors' => (array) ($result['errors'] ?? [])];
    }

    /** Where the push messages go – the visualizations are set in the gateway. */
    private function PushTargetText(): string
    {
        $targets = $this->DataList('PushTargets');
        if ($targets === []) {
            return $this->Translate('No target is set in the gateway yet ("Notifications").');
        }
        return sprintf($this->Translate('Set the target in the gateway under "Notifications" – currently: %s.'), implode(', ', $targets));
    }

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

    private function IsArchived(string $ident): bool
    {
        $id = @$this->GetIDForIdent($ident);
        if ($id === false) {
            return false;
        }
        if ($this->archive === null) {
            $archives = IPS_GetInstanceListByModuleID(EMSESPGUID::ARCHIVE);
            $this->archive = $archives === [] ? 0 : $archives[0];
        }
        return $this->archive > 0 && AC_GetLoggingStatus($this->archive, $id);
    }

    /** Changes go out via the gateway; the variable changes when EMS-ESP reports the new value. */
    private function WriteValue(string $key, $value): void
    {
        if (!$this->ReadPropertyBoolean('AllowControl')) {
            throw new Exception($this->Translate('Control is not allowed. Tick "Allow control" in the area first.'));
        }
        if (!$this->Definition($key)['writable']) {
            throw new Exception($this->Translate('This value cannot be changed.'));
        }
        if (!$this->HasActiveParent()) {
            throw new Exception($this->Translate('The EMS-ESP gateway is not active.'));
        }
        $id = @$this->GetIDForIdent(EMSESPCatalog::Ident($key));
        $raw = $this->SendDataToParent(json_encode([
            'DataID'   => EMSESPGUID::TO_GATEWAY,
            'Function' => 'Write',
            'Key'      => $key,
            'Value'    => $value,
            'Name'     => $id !== false ? IPS_GetName($id) : $this->DisplayName($key)
        ], self::JSON_FLAGS));
        $result = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($result)) {
            throw new Exception($this->Translate('The EMS-ESP gateway did not answer.'));
        }
        if (isset($result['error'])) {
            throw new Exception((string) $result['error']);
        }
    }

    // ------------------------------------------------------------ selection and form

    /** Saved selection: key => ticked. */
    private function Selection(): array
    {
        if ($this->selection !== null) {
            return $this->selection;
        }
        $selection = [];
        $rows = json_decode($this->ReadPropertyString('Values'), true);
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (isset($row['Key']) && is_string($row['Key'])) {
                $selection[$row['Key']] = (bool) ($row['Show'] ?? false);
            }
        }
        return $this->selection = $selection;
    }

    /** Ticked in the list – or, never saved, as taken over from the gateway or in the basic selection. */
    private function IsShown(string $key): bool
    {
        if (strncmp($key, EMSESPStats::LIST_PREFIX, strlen(EMSESPStats::LIST_PREFIX)) === 0) {
            return $this->Selection()[$key] ?? false; // evaluation: offered, but nothing ticked from the start
        }
        if (str_ends_with($key, self::TEXT_SUFFIX)) {
            // Text row: ticked for every operating time that is created, until changed in the list
            return $this->Selection()[$key] ?? $this->IsShown(substr($key, 0, -strlen(self::TEXT_SUFFIX)));
        }
        return $this->Selection()[$key] ?? $this->ReadJson('Defaults')[$key] ?? $this->IsBasic($key);
    }

    private function SelectionRows(?string $mode = null): array
    {
        $rows = [];
        foreach ($this->StatsKeys() as $result) {
            $key = EMSESPStats::LIST_PREFIX . $result;
            $ident = self::STATS_IDENT . $result;
            $id = @$this->GetIDForIdent($ident);
            $rows[] = [
                'Show'    => ['all' => true, 'none' => false, 'basic' => false][$mode] ?? $this->IsShown($key),
                'Name'    => sprintf($this->Translate('%s · calculated'), $id !== false ? IPS_GetName($id) : $this->StatsName($result)),
                'Value'   => $this->StatsText($result) !== '' ? $this->StatsText($result) : '–',
                'Access'  => '',
                'Archive' => $this->IsArchived($ident) ? $this->Translate('archived – stays') : '',
                'Key'     => $key
            ];
        }
        foreach ($this->AreaKeys($this->AreaName()) as $key) {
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
                    $show = $this->IsShown($key);
            }
            $rows[] = [
                'Show'    => $show,
                'Name'    => $id !== false ? IPS_GetName($id) : $this->DisplayName($key),
                'Value'   => $id !== false ? GetValueFormatted($id) : $this->FormatValue($key, $this->Convert($key, $this->Values()[$key] ?? null)),
                'Access'  => ($this->Meta()[$key]['w'] ?? false) ? $this->Translate('yes') : '',
                'Archive' => $this->IsArchived($ident) ? $this->Translate('archived – stays') : '',
                'Key'     => $key
            ];
            if ($this->TimeTextEnabled() && $this->IsOperatingTime($key)) {
                $textKey = $key . self::TEXT_SUFFIX;
                $raw = $this->Values()[$key] ?? null;
                $rows[] = [
                    'Show'    => ['all' => true, 'none' => false, 'basic' => false][$mode] ?? $this->IsShown($textKey),
                    'Name'    => sprintf($this->Translate('%s · as text'), $id !== false ? IPS_GetName($id) : $this->DisplayName($key)),
                    'Value'   => is_numeric($raw) ? $this->TimeText((float) $raw) : '',
                    'Access'  => '',
                    'Archive' => $this->IsArchived($ident . '_text') ? $this->Translate('archived – stays') : '',
                    'Key'     => $textKey
                ];
            }
        }
        return $rows;
    }

    /** Buttons "Basic selection", "All", "None" – take effect with "Apply changes". */
    private function SelectValues(string $mode): void
    {
        if (in_array($mode, ['basic', 'all', 'none'], true)) {
            $this->UpdateFormField('Values', 'values', json_encode($this->SelectionRows($mode), self::JSON_FLAGS));
        }
    }

    /** Line under the list with details of the selected value (List "onSelectionChanged", Symcon 9.1). */
    private function ShowDetails(string $key): void
    {
        if (strncmp($key, EMSESPStats::LIST_PREFIX, strlen(EMSESPStats::LIST_PREFIX)) === 0) {
            $this->UpdateFormField('Details', 'caption', $this->Translate('Calculated from the counters in the archive of Symcon – see "Evaluation" above.'));
            return;
        }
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
        $this->UpdateFormField('Details', 'caption', implode('  ·  ', $parts));
    }

    private function FillForm(array $items): array
    {
        $result = [];
        $keys = $this->AreaName() !== '' ? $this->AreaKeys($this->AreaName()) : [];
        foreach ($items as $item) {
            if (isset($item['items'])) {
                $item['items'] = $this->FillForm($item['items']);
            }
            switch ($item['name'] ?? '') {
                case 'Overview':
                    $item['caption'] = $this->OverviewText();
                    break;
                case 'Area':
                    $item['options'] = $this->AreaOptions();
                    break;
                case 'ValuesInfo':
                    $item['caption'] = $this->ValuesInfoText();
                    break;
                case 'Values':
                    if ($keys === []) {
                        continue 2;
                    }
                    $item['values'] = $this->SelectionRows();
                    $item['rowCount'] = min(max(count($keys), 3), self::LIST_ROWS);
                    break;
                case 'Details':
                case 'Buttons':
                    if ($keys === []) {
                        continue 2;
                    }
                    break;
                case 'StatsPanel':
                case 'CyclesPanel':
                    if ($this->Stats() === null) {
                        continue 2;
                    }
                    break;
                case 'EvalCop':
                case 'EvalSplit':
                case 'EvalEnergy':
                case 'EvalDefrost':
                case 'EvalFuel':
                case 'EvalCost':
                case 'EvalCompare':
                case 'EvalCycles':
                    $group = substr($item['name'], 4);
                    if (!in_array($group, EMSESPStats::Groups($this->StatsKind()), true)) {
                        continue 2;
                    }
                    if (empty($this->Stats()['Available'][$group])) {
                        $item['enabled'] = false;
                        $reasons = ['Cost' => $this->Translate('set a price below'), 'Compare' => $this->Translate('needs an own electricity meter')];
                        $item['caption'] = $this->Translate($item['caption']) . ' – ' . ($reasons[$group] ?? $this->Translate('not reported by the system'));
                    }
                    break;
                case 'ExtTitle':
                case 'ExtInfo':
                case 'ExtMeterRow':
                case 'ExtPowerRow':
                    if ($this->StatsKind() !== EMSESPStats::KIND_HP) {
                        continue 2;
                    }
                    break;
                case 'PriceTitle':
                    $item['caption'] = $this->StatsKind() === EMSESPStats::KIND_HP ? $this->Translate('Electricity price') : $this->Translate('Energy price (gas or oil per kWh)');
                    break;
                case 'CyclesMinutesInfo':
                    $item['caption'] = $this->StatsKind() === EMSESPStats::KIND_HP
                        ? $this->Translate('0 = off. EMS-ESP marks a day below 10 min per start as cycling (heat pump).')
                        : $this->Translate('0 = off. EMS-ESP marks a day below 5 min per start as cycling (burner).');
                    break;
                case 'StatsHow':
                    if ($this->StatsKind() === EMSESPStats::KIND_BOILER) {
                        $item['caption'] = $this->Translate('Energy input = growth of the counters of the boiler for heating and hot water in the period. Costs = energy input × price. Running time per start = burner running time ÷ burner starts.');
                    }
                    break;
                case 'StatsArchive':
                    foreach ($this->ArchiveLines() as $line) {
                        $result[] = ['type' => 'Label', 'caption' => $line];
                    }
                    continue 2;
                case 'PushTargetInfo':
                    $item['caption'] = $this->PushTargetText();
                    break;
                case 'PushRowStarts':
                    $item = $this->PushElements('Starts');
                    break;
                case 'ControlPanel':
                    $item['caption'] = $this->ReadPropertyBoolean('AllowControl') ? $this->Translate('Control – allowed') : $this->Translate('Control – not allowed');
                    break;
            }
            $result[] = $item;
        }
        return $result;
    }

    private function AreaOptions(): array
    {
        $options = [['caption' => $this->Translate('– please select –'), 'value' => '']];
        foreach (EMSESPCatalog::AREAS as $area) {
            $options[] = ['caption' => $this->AreaCaption($area), 'value' => $area];
        }
        return $options;
    }

    private function OverviewText(): string
    {
        $area = $this->AreaName();
        if ($area === '') {
            return $this->Translate('Select the area – usually the configurator sets it.');
        }
        $data = $this->Data();
        if ($data === [] || !$this->HasActiveParent()) {
            return '● ' . $this->Translate('No connection to the EMS-ESP gateway – check the gateway at the top ("Change gateway").');
        }
        $keys = $this->AreaKeys($area);
        $created = 0;
        foreach ($keys as $key) {
            $created += @$this->GetIDForIdent(EMSESPCatalog::Ident($key)) !== false ? 1 : 0;
        }
        $parts = ['● ' . $this->AreaCaption($area), sprintf($this->Translate('%d of %d values created'), $created, count($keys))];
        $parts[] = $this->ReadPropertyBoolean('AllowControl') ? $this->Translate('control allowed') : $this->Translate('display only');
        if (empty($data['Connected'])) {
            $parts[] = sprintf($this->Translate('gateway "%s" receives no data'), (string) ($data['Gateway'] ?? ''));
        }
        $today = [];
        if ($this->GroupOn('Cycles') && $this->StatsText('starts_day') !== '') {
            $today[] = sprintf($this->Translate('%s starts'), $this->StatsText('starts_day'));
        }
        if ($this->GroupOn('Cop') && $this->StatsText('cop_day') !== '') {
            $today[] = sprintf($this->Translate('performance factor %s'), $this->StatsText('cop_day'));
        }
        if ($today !== []) {
            $parts[] = $this->Translate('today') . ' ' . implode(', ', $today);
        }
        return implode('  ·  ', $parts);
    }

    /** One line per counter the switched-on evaluations need: archived or what is still to do. */
    private function ArchiveLines(): array
    {
        $stats = $this->Stats();
        if ($stats === null) {
            return [];
        }
        $groups = array_values(array_filter(EMSESPStats::Groups($this->StatsKind()), function (string $group): bool {
            return $this->GroupOn($group);
        }));
        $texts = [
            'ok'      => $this->Translate('archived as counter'),
            'type'    => $this->Translate('archived as standard – please change to counter'),
            'off'     => $this->Translate('not archived – please archive as counter'),
            'missing' => $this->Translate('not created – tick it in its area, then archive as counter')
        ];
        $lines = [];
        foreach (EMSESPStats::CountersOf($this->StatsKind(), $groups) as $counter) {
            foreach ($stats['Counters'][$counter] ?? [] as $entry) {
                $lines[$entry['Name']] = ($entry['State'] === 'ok' ? '✓ ' : '✗ ') . $entry['Name'] . ' – ' . ($texts[$entry['State']] ?? '');
            }
        }
        if (in_array('Cost', $groups, true) && empty($stats['PriceOk'])) {
            $lines['price'] = '✗ ' . $this->Translate('Price variable – not archived, without it no heating costs');
        }
        return array_values($lines);
    }

    private function ValuesInfoText(): string
    {
        if ($this->Data() === []) {
            return '';
        }
        if ($this->AreaKeys($this->AreaName()) === []) {
            return $this->Translate('EMS-ESP reports no values for this area (yet).');
        }
        $text = $this->Translate('Tick what should be created – the variables lie directly below this instance, switchable ones too.');
        if (empty($this->Data()['NamesLoaded'])) {
            $text .= ' ' . $this->Translate('Without API key in the gateway only the basic values and the sensors are offered.');
        }
        return $text;
    }

    // ------------------------------------------------------------ data (EMSESPValues) and helpers

    protected function Known(): array
    {
        return $this->DataList('Keys');
    }

    protected function Meta(): array
    {
        return $this->DataList('Meta');
    }

    protected function Values(): array
    {
        return $this->DataList('Values');
    }

    protected function BoolWords(): array
    {
        return $this->DataList('BoolWords');
    }

    protected function SensorNames(): array
    {
        return $this->DataList('SensorNames');
    }

    protected function SensorUnits(): array
    {
        return $this->DataList('SensorUnits');
    }

    protected function ControlAllowed(): bool
    {
        return $this->ReadPropertyBoolean('AllowControl');
    }

    protected function IsHeatPump(): bool
    {
        return !empty($this->Data()['HeatPump']);
    }

    /**
     * Name without the circuit in front: the instance already says which circuit it is
     * ("Betriebsart" instead of "HK1 Betriebsart"). Only if every value of the circuit starts with the same word.
     */
    protected function DisplayName(string $key): string
    {
        $name = $this->ReportedName($key);
        $prefix = $this->CircuitPrefix();
        if ($prefix !== '' && strncmp($name, $prefix . ' ', strlen($prefix) + 1) === 0 && EMSESPCatalog::Split($key)[1] !== '') {
            $name = substr($name, strlen($prefix) + 1);
        }
        return $name;
    }

    private function CircuitPrefix(): string
    {
        $area = $this->AreaName();
        if ($area !== 'Dhw' && !preg_match('/^Hc\d$/', $area)) {
            return '';
        }
        $prefix = null;
        $count = 0;
        foreach ($this->Meta() as $key => $meta) {
            if (EMSESPCatalog::Split($key)[1] === '') {
                continue;
            }
            $first = strtok((string) $meta['full'], ' ');
            if ($prefix === null) {
                $prefix = $first;
            } elseif ($first !== $prefix) {
                return '';
            }
            $count++;
        }
        return $count >= 2 && is_string($prefix) ? $prefix : '';
    }

    private function DataList(string $name): array
    {
        $value = $this->Data()[$name] ?? [];
        return is_array($value) ? $value : [];
    }

    private function AreaName(): string
    {
        $area = $this->ReadPropertyString('Area');
        return in_array($area, EMSESPCatalog::AREAS, true) ? $area : '';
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

    private function ReadJson(string $attribute): array
    {
        $value = json_decode($this->ReadAttributeString($attribute), true);
        return is_array($value) ? $value : [];
    }

    private function SetStatusIfChanged(int $status): void
    {
        if ($this->GetStatus() !== $status) {
            $this->SetStatus($status);
        }
    }
}
