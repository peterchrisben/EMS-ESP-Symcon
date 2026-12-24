<?php

declare(strict_types=1);

/*
 * EMS-ESP – Symcon module for heating systems and heat pumps with an EMS-ESP gateway
 * Copyright (c) 2026 Peter Chrisben – CC BY-NC-SA 4.0
 *
 * Area ("EMS-ESP Bereich"): one part of the heating system – heat pump or boiler, hot water, a heating circuit,
 * solar, controller or the sensors of the gateway. Hangs at the EMS-ESP gateway, creates the values ticked
 * in its list directly below itself (switchable ones too – the action of a variable goes to the instance
 * directly above it) and sends changes to the gateway. The area "Auswertung" holds the calculated values instead
 * (performance factor, costs, cycling) with their settings.
 */

require_once __DIR__ . '/../libs/EMSESPVersion.php';
require_once __DIR__ . '/../libs/EMSESPCatalog.php';
require_once __DIR__ . '/../libs/EMSESPGUID.php';
require_once __DIR__ . '/../libs/EMSESPValues.php';
require_once __DIR__ . '/../libs/EMSESPStats.php';
require_once __DIR__ . '/../libs/EMSESPPush.php';
require_once __DIR__ . '/../libs/EMSESPLinks.php';

class EMSESPArea extends IPSModule
{
    use EMSESPValues {
        DisplayName as private ReportedName;
    }
    use EMSESPPush;
    use EMSESPLinks;

    private const STATUS_NO_GATEWAY = 201;
    private const LIST_ROWS = 15;
    private const TEXT_SUFFIX = '#text';   // list key of the text row of an operating time
    private const STATS_SIGNATURE = 'stats17'; // raise it when StatsDisplay changes
    private const CYCLES_MIN_STARTS = 4;   // the warning "minutes per start" needs this many starts a day
    /** Push messages of the area (targets are set in the gateway): name => [switch, title, text, placeholders, dialog, [placeholder, text without it], [former titles and texts]]. */
    private const PUSH_MESSAGES = [
        // The first one keeps its name of the builds up to 23, when it was the text for both warnings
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
        $this->RegisterPropertyString('Links', '[]');        // switches and buttons in the house linked to values that can be on or off
        // Evaluation (area "Auswertung"; up to build 17 in the area "Wärmepumpe/Kessel")
        $this->RegisterPropertyInteger('StartsWarning', 0);  // warning from this many starts per day, 0 = off
        $this->RegisterPropertyInteger('CyclesMinutes', 0);  // warning below this many minutes per start (from 4 starts a day), 0 = off
        $this->RegisterPropertyInteger('ExtMeter', 0);       // own electricity meter of the heat pump (kWh, reading)
        $this->RegisterPropertyInteger('ExtPower', 0);       // own power measurement of the heat pump (W)
        $this->RegisterPropertyFloat('Price', 0);            // energy price in ct/kWh
        $this->RegisterPropertyInteger('PriceVar', 0);       // or a variable with the price
        $this->RegisterPropertyInteger('PriceUnit', 0);      // unit of the price variable: 0 = ct/kWh, 1 = €/kWh
        $this->RegisterPushProperties();                      // StartsPush… (cycling), ManyPush… (many starts)

        $this->RegisterAttributeString('Signatures', '{}');   // ident => md5 of type and display, to update only on change
        $this->RegisterAttributeString('Defaults', '{}');     // selection taken over from the gateway (version 1.0)
        $this->RegisterAttributeBoolean('Adopted', false);
        $this->RegisterAttributeBoolean('StatsMoved', false); // area "Wärmepumpe/Kessel": the evaluation has its own instance now
        $this->RegisterAttributeString('StartsWarned', '{}'); // day, starts and kinds of the last warnings (for the all-clear)
        $this->RegisterAttributeString('LinkRuns', '{}');     // values switched on by a link: what was set before, until when

        $this->RegisterTimer('LinkTimer', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'LinkTimer\', 0);');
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
        $this->WatchLinks();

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
            case VM_UPDATE:
                if (IPS_GetKernelRunlevel() === KR_READY) {
                    $this->LinkSwitched((int) $SenderID, $Data[0] ?? null, (bool) ($Data[1] ?? true));
                }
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
                $this->FollowLinks(array_map('strval', array_keys($data['Values'])));
                break;
            case 'create':
                $this->CreateValues(is_array($data['Keys'] ?? null) ? $data['Keys'] : []);
                break;
            case 'stats':
                if (!is_array($data['Stats'] ?? null)) {
                    break;
                }
                if ($this->GetStatus() !== 102) {
                    $this->Activate(); // e.g. after a module update: this area started before the gateway was ready
                    if ($this->GetStatus() !== 102) {
                        break;
                    }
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
            case 'ArchiveNow':
                $this->ArchiveNow();
                return;
            case 'LinkTimer':
                $this->LinkTimer();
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
            $this->Refresh(true);
        }
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $form['elements'] = $this->FillForm($this->IsEval() ? $this->EvalLayout($form['elements']) : $form['elements']);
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
        if ($this->IsEval()) {
            $this->SendSettings(); // first, the figures depend on them
        }
        if (!$this->Refresh()) {
            $this->SetStatusIfChanged(self::STATUS_NO_GATEWAY);
            return;
        }
        $this->AdoptOnce();
        $this->MaintainValues();
        if ($this->AreaName() === 'Heat') {
            if ((int) ($this->Data()['EvalInstance'] ?? 0) > 0) {
                $this->WriteAttributeBoolean('StatsMoved', true);
            } elseif (!$this->ReadAttributeBoolean('StatsMoved')) {
                $this->SendSettings(); // up to build 17 the evaluation was set here – goes on until "Auswertung" exists
                $this->SendWarned();
            }
        }
        $this->FollowLinks(array_map('strval', array_keys($this->Values())));
        $this->ScheduleLinks(); // after a restart: switch back what is due
        $this->SetStatusIfChanged(102);
    }

    /** The gateway calculates the evaluation: it needs the own meter, the price and the warnings of this area. */
    private function SendSettings(): void
    {
        if (!$this->HasActiveParent()) {
            return;
        }
        $settings = ['Instance' => $this->InstanceID, 'StartsPush' => $this->ReadPropertyBoolean('StartsPush'), 'ManyPush' => $this->ReadPropertyBoolean('ManyPush')];
        foreach (['ExtMeter', 'ExtPower', 'PriceVar', 'PriceUnit', 'StartsWarning', 'CyclesMinutes'] as $name) {
            $settings[$name] = $this->ReadPropertyInteger($name);
        }
        $settings['Price'] = $this->ReadPropertyFloat('Price');
        @$this->SendDataToParent(json_encode(['DataID' => EMSESPGUID::TO_GATEWAY, 'Function' => 'Settings', 'Settings' => $settings]));
    }

    /** The gateway keeps the day of the last warning, so that the area "Auswertung" does not warn again on the day of the move. */
    private function SendWarned(): void
    {
        if (!$this->IsEval() && $this->HasActiveParent()) {
            @$this->SendDataToParent(json_encode(['DataID' => EMSESPGUID::TO_GATEWAY, 'Function' => 'Warned', 'Warned' => $this->ReadJson('StartsWarned')]));
        }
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
        $wanted = array_unique(array_merge($wanted, array_column($this->Links(), 'Switch')));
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
    private function Refresh(bool $fresh = false): bool
    {
        if (!$this->HasActiveParent()) {
            return false;
        }
        $raw = @$this->SendDataToParent(json_encode(['DataID' => EMSESPGUID::TO_GATEWAY, 'Function' => 'Data', 'Area' => $this->AreaName(), 'Fresh' => $fresh]));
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
        if (is_array($result['Warned'] ?? null) && $result['Warned'] !== []) {
            $this->WriteAttributeString('StartsWarned', json_encode($result['Warned'])); // already warned today: not a second time
        }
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

    /** Creates variables the evaluation needs (its button archives them at once – archived ones stay without a tick). */
    private function CreateValues(array $keys): void
    {
        if (!$this->Refresh()) {
            return;
        }
        $signatures = $this->ReadJson('Signatures');
        foreach ($this->AreaKeys($this->AreaName()) as $order => $key) {
            if (in_array($key, $keys, true)) {
                $this->EnsureVariable($key, ($order + 1) * 10, $signatures);
            }
        }
        $this->WriteAttributeString('Signatures', json_encode($signatures));
    }

    private function EnsureVariable(string $key, int $position, array &$signatures): void
    {
        $ident = EMSESPCatalog::Ident($key);
        $definition = $this->Definition($key);
        $signature = md5((string) json_encode($definition, self::JSON_FLAGS));
        $id = @$this->GetIDForIdent($ident);
        // A switchable variable moved here from another instance still points to that one
        $foreign = $id !== false && $definition['writable'] && (int) IPS_GetVariable($id)['VariableAction'] !== $this->InstanceID;
        if ($id !== false && !$foreign && ($signatures[$ident] ?? '') === $signature) {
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

    // ------------------------------------------------------------ evaluation

    private function IsEval(): bool
    {
        return $this->AreaName() === EMSESPCatalog::EVAL;
    }

    /** Data of the evaluation from the gateway – in the area "Auswertung", until it exists in "Wärmepumpe/Kessel". */
    private function Stats(): ?array
    {
        $stats = $this->Data()['Stats'] ?? null;
        $here = $this->IsEval() || ($this->AreaName() === 'Heat' && !$this->ReadAttributeBoolean('StatsMoved'));
        return $here && is_array($stats) ? $stats : null;
    }

    /** Heat pump or boiler. */
    private function StatsKind(): string
    {
        return $this->IsHeatPump() ? EMSESPStats::KIND_HP : EMSESPStats::KIND_BOILER;
    }

    /** Name of a result ("Brennerstarts" at a boiler). */
    private function StatsName(string $result): string
    {
        $name = $this->StatsKind() === EMSESPStats::KIND_BOILER ? (EMSESPStats::BOILER_NAMES[$result] ?? EMSESPStats::RESULTS[$result][1]) : EMSESPStats::RESULTS[$result][1];
        return $this->Translate($name);
    }

    /** Results offered in the list: what the system can deliver, and whatever already exists. */
    private function StatsKeys(): array
    {
        $keys = [];
        foreach (EMSESPStats::RESULTS as $result => [$group]) {
            if (!in_array($group, EMSESPStats::Groups($this->StatsKind()), true)) {
                continue;
            }
            if (!empty($this->Stats()['Available'][$group]) || @$this->GetIDForIdent(EMSESPStats::IDENT . $result) !== false) {
                $keys[] = $result;
            }
        }
        return $keys;
    }

    /** Groups the ticked results (and the cycling warning) need figures of a period for. */
    private function StatsGroups(): array
    {
        $groups = [];
        foreach ($this->StatsKeys() as $result) {
            if ($this->IsShown(EMSESPStats::LIST_PREFIX . $result) && !str_ends_with($result, '_total')) {
                $groups[EMSESPStats::RESULTS[$result][0]] = true; // "total" comes directly from EMS-ESP
            }
        }
        if ($this->ReadPropertyInteger('StartsWarning') > 0 || $this->ReadPropertyInteger('CyclesMinutes') > 0) {
            $groups['Cycles'] = true;
        }
        return array_keys($groups);
    }

    private function StatsResult(string $result)
    {
        return $this->Stats()['Results'][$result] ?? null;
    }

    /**
     * Creates or removes the evaluation variables; archived ones stay. Removed is only what is not ticked – never
     * because the counters are missing for a moment (after a restart the values of EMS-ESP come a little later).
     */
    private function MaintainStats(array &$signatures): void
    {
        if (!$this->IsEval()) {
            $this->StoreStats(); // variables from before build 18: go on until the area "Auswertung" takes them over
            return;
        }
        $offered = $this->StatsKeys();
        $order = 0;
        foreach (EMSESPStats::RESULTS as $result => [, , $kind]) {
            $order++;
            $ident = EMSESPStats::IDENT . $result;
            $id = @$this->GetIDForIdent($ident);
            if (!$this->IsShown(EMSESPStats::LIST_PREFIX . $result)) {
                if ($id !== false && !$this->IsArchived($ident)) {
                    $this->UnregisterVariable($ident);
                    unset($signatures[$ident]);
                }
                continue;
            }
            if ($id === false && !in_array($result, $offered, true)) {
                continue;
            }
            if ($id === false || ($signatures[$ident] ?? '') !== self::STATS_SIGNATURE) {
                $type = $kind === 'count' ? VARIABLETYPE_INTEGER : VARIABLETYPE_FLOAT;
                $name = $id !== false ? IPS_GetName($id) : $this->StatsName($result);
                $position = $id !== false ? (int) IPS_GetObject($id)['ObjectPosition'] : $order * 10;
                $this->MaintainVariable($ident, $name, $type, $this->StatsDisplay($kind), $position, true);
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
        $ident = EMSESPStats::IDENT . $result;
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
     * Two warnings, each at most once a day: "cycling" – from 4 starts on fewer minutes per start on average than set
     * (the rule of EMS-ESP: 10 min heat pump, 5 min burner) – and "many starts" – more starts per day than set.
     * The all-clear follows on the next day if a warning was given.
     */
    private function CheckStarts(): void
    {
        $stats = $this->Stats();
        $starts = $this->StatsResult('starts_day');
        if ($stats === null || !is_numeric($starts) || ($stats['Day'] ?? '') === '') {
            return;
        }
        $starts = (int) $starts;
        $day = (string) $stats['Day'];
        $before = $this->ReadJson('StartsWarned');
        $warned = $before;
        if (isset($warned['day']) && $warned['day'] !== $day) {
            $this->LogMessage(sprintf($this->Translate('%s: new day, the count of starts begins again (yesterday %d starts).'), $this->Source(), (int) $warned['starts']), KL_NOTIFY);
            $warned = [];
        }
        // Up to build 23 there was one warning for both: it counts as given
        $given = $warned === [] ? [] : (array) ($warned['given'] ?? ['Starts', 'Many']);
        $runtime = $this->StatsResult('runtime_day');
        $runtime = is_numeric($runtime) ? (float) $runtime : 0.0; // 0 = none counted yet
        $minutes = $this->ReadPropertyInteger('CyclesMinutes');
        $limit = $this->ReadPropertyInteger('StartsWarning');
        if (!in_array('Starts', $given, true) && $minutes > 0 && $starts >= self::CYCLES_MIN_STARTS && $runtime > 0 && $runtime < $minutes) {
            $this->LogMessage(sprintf($this->Translate('%s: on average only %s per start today (%d starts, warning below %d min) – the heat source is cycling.'), $this->Source(), $this->StatsText('runtime_day'), $starts, $minutes), KL_WARNING);
            $this->PushIfEnabled('Starts', $this->PushValues('Starts'));
            $given[] = 'Starts';
        }
        if (!in_array('Many', $given, true) && $limit > 0 && $starts >= $limit) {
            $this->LogMessage($runtime > 0
                ? sprintf($this->Translate('%s started %d times today (warning from %d) – on average %s per start.'), $this->Source(), $starts, $limit, $this->StatsText('runtime_day'))
                : sprintf($this->Translate('%s started %d times today (warning from %d).'), $this->Source(), $starts, $limit), KL_WARNING);
            $this->PushIfEnabled('Many', $this->PushValues('Many'));
            $given[] = 'Many';
        }
        $warned = $given === [] ? [] : ['day' => $day, 'starts' => $starts, 'given' => $given]; // starts of the day for the all-clear
        if ($warned !== $before) {
            $this->WriteAttributeString('StartsWarned', json_encode((object) $warned));
            $this->SendWarned();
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
            return $this->Selection()[$key] ?? $this->ReadJson('Defaults')[$key]
                ?? ($this->ReadJson('Defaults') === [] && in_array(substr($key, strlen(EMSESPStats::LIST_PREFIX)), EMSESPStats::DEFAULTS[$this->StatsKind()], true));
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
        foreach ($this->IsEval() ? $this->StatsKeys() : [] as $result) {
            $key = EMSESPStats::LIST_PREFIX . $result;
            $ident = EMSESPStats::IDENT . $result;
            $id = @$this->GetIDForIdent($ident);
            $basic = in_array($result, EMSESPStats::DEFAULTS[$this->StatsKind()], true);
            $rows[] = [
                'Show'    => ['all' => true, 'none' => false, 'basic' => $basic][$mode] ?? $this->IsShown($key),
                'Group'   => $this->Translate(EMSESPStats::GROUP_NAMES[EMSESPStats::RESULTS[$result][0]]),
                'Name'    => $id !== false ? IPS_GetName($id) : $this->StatsName($result),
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
                    $show = $this->IsShown($key) || $this->IsArchived($ident); // archived ones stay in any case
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
        $keys = $this->IsEval() ? $this->StatsKeys() : ($this->AreaName() !== '' ? $this->AreaKeys($this->AreaName()) : []);
        foreach ($items as $item) {
            if (isset($item['items'])) {
                $item['items'] = $this->FillForm($item['items']);
            }
            if (in_array($item['name'] ?? '', ['ArchivePanel', 'PricePanel', 'CyclesPanel', 'ResultsPanel', 'HowPanel'], true) && (!$this->IsEval() || $this->Stats() === null)) {
                continue;
            }
            switch ($item['name'] ?? '') {
                case 'EvalHint':
                    if ($this->AreaName() !== 'Heat' || $this->Data() === []) {
                        continue 2;
                    }
                    break;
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
                case 'EvalOpen':
                    $target = (int) ($this->Data()['EvalInstance'] ?? 0);
                    $item['caption'] = $target > 0 ? $this->Translate('Open evaluation') : $this->Translate('Open configurator');
                    $target = $target > 0 ? $target : (int) ($this->Data()['Configurator'] ?? 0);
                    $item['objectID'] = $target;
                    $item['visible'] = $target > 0;
                    break;
                case 'ArchivePanel':
                    $missing = count(array_filter($this->ArchiveEntries(), static function (array $entry): bool { return $entry['State'] !== 'ok'; }));
                    $item['caption'] = $this->ArchiveCaption($missing);
                    $item['expanded'] = $missing > 0;
                    break;
                case 'ArchiveButtonRow':
                    $item['visible'] = $this->ArchiveOpen() !== [];
                    break;
                case 'PricePanel':
                    if ($this->StatsKind() !== EMSESPStats::KIND_HP) {
                        $item['caption'] = $this->Translate('Energy price');
                    }
                    break;
                case 'LinkTitle':
                case 'LinkInfo':
                case 'LinkHint':
                    if ($this->LinkOptions() === []) {
                        continue 2;
                    }
                    break;
                case 'Links':
                    $options = $this->LinkOptions();
                    if ($options === []) {
                        continue 2;
                    }
                    foreach ($item['columns'] as &$column) {
                        if ($column['name'] === 'Key') {
                            $column['add'] = $options[0]['value'];
                            $column['edit']['options'] = $options;
                        }
                    }
                    unset($column);
                    $item['values'] = $this->LinkStates();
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
                case 'CurvesArchive':
                    foreach ($this->ArchiveEntries() as $index => $entry) {
                        if ($entry['Curve'] === ($item['name'] === 'CurvesArchive')) {
                            $result[] = ['type' => 'Label', 'name' => 'ArchiveLine' . $index, 'caption' => $this->ArchiveLine($entry)];
                        }
                    }
                    continue 2;
                case 'PushTargetInfo':
                    $item['caption'] = $this->PushTargetText();
                    break;
                case 'PushRowStarts':
                    $item = $this->PushElements('Starts');
                    break;
                case 'PushRowMany':
                    $item = $this->PushElements('Many');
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
        foreach (array_merge(EMSESPCatalog::AREAS, [EMSESPCatalog::EVAL]) as $area) {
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
        if ($this->IsEval()) {
            return $this->EvalOverview();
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
        return implode('  ·  ', $parts);
    }

    private function EvalOverview(): string
    {
        $parts = ['● ' . $this->AreaCaption(EMSESPCatalog::EVAL)];
        if (empty($this->Data()['Connected'])) {
            $parts[] = sprintf($this->Translate('gateway "%s" receives no data'), (string) ($this->Data()['Gateway'] ?? ''));
        }
        $entries = $this->ArchiveEntries();
        $ok = count(array_filter($entries, static function (array $entry): bool { return $entry['State'] === 'ok'; }));
        $parts[] = $ok === count($entries) ? $this->Translate('everything archived') : sprintf($this->Translate('%d of %d archived'), $ok, count($entries));
        $today = [];
        if ($this->StatsText('starts_day') !== '') {
            $today[] = sprintf($this->Translate('%s starts'), $this->StatsText('starts_day'));
        }
        if ($this->StatsText('cop_day') !== '') {
            $today[] = sprintf($this->Translate('performance factor %s'), $this->StatsText('cop_day'));
        } elseif ($this->StatsText('fuel_day') !== '') {
            $today[] = $this->StatsText('fuel_day');
        }
        if ($today !== []) {
            $parts[] = $this->Translate('today') . ' ' . implode(', ', $today);
        }
        return implode('  ·  ', $parts);
    }

    /** Order of the form in the area "Auswertung": the list of values moves into its own panel, reported values and control are left out. */
    private function EvalLayout(array $elements): array
    {
        $take = [];
        foreach ($elements as $index => $element) {
            $name = $element['name'] ?? '';
            if ($name === 'Values') {
                $element['columns'] = array_values(array_filter($element['columns'], static function (array $column): bool { return $column['name'] !== 'Access'; }));
                array_splice($element['columns'], 1, 0, [['caption' => 'Group', 'name' => 'Group', 'width' => '220px']]);
                unset($element['onSelectionChanged']);
            }
            if ($name === 'Values' || $name === 'Buttons') {
                $take[] = $element;
            }
            if (in_array($name, ['Values', 'Buttons', 'Details', 'ValuesInfo', 'ControlPanel', 'EvalHint'], true)) {
                unset($elements[$index]);
            }
        }
        foreach ($elements as &$element) {
            if (($element['name'] ?? '') === 'ResultsPanel') {
                $element['items'] = array_merge($element['items'], $take);
            }
        }
        unset($element);
        return array_values($elements);
    }

    // ------------------------------------------------------------ archive (area "Auswertung")

    /**
     * What has to be archived: counters of the ticked results, price variable, values of the curves in the tile.
     * Each: Key, Id, Name, State, Curve, Counter (archive as counter or as standard).
     */
    private function ArchiveEntries(): array
    {
        $stats = $this->Stats();
        if ($stats === null) {
            return [];
        }
        $entries = [];
        $groups = $this->StatsGroups();
        foreach (EMSESPStats::CountersOf($this->StatsKind(), $groups) as $counter) {
            foreach ($stats['Counters'][$counter] ?? [] as $entry) {
                $entries[$entry['Key']] = $entry + ['Curve' => false, 'Counter' => true];
            }
        }
        if (in_array('Cost', $groups, true)) {
            $variable = (int) ($stats['PriceVar'] ?? 0);
            if ($variable > 0) {
                $entries['price'] = ['Key' => 'price', 'Id' => $variable, 'Name' => IPS_GetName($variable), 'State' => empty($stats['PriceOk']) ? 'off' : 'ok', 'Curve' => false, 'Counter' => false];
            } elseif (empty($stats['HasPrice'])) {
                $entries['price'] = ['Key' => 'price', 'Id' => 0, 'Name' => $this->Translate('Price'), 'State' => 'price', 'Curve' => false, 'Counter' => false];
            }
        }
        foreach ($stats['Curves'] ?? [] as $entry) {
            $entries['curve.' . $entry['Key']] = $entry + ['Curve' => true, 'Counter' => false];
        }
        return array_values($entries);
    }

    /** Entries the button can do something about. */
    private function ArchiveOpen(): array
    {
        return array_filter($this->ArchiveEntries(), static function (array $entry): bool {
            return in_array($entry['State'], ['missing', 'off', 'type'], true);
        });
    }

    private function ArchiveLine(array $entry): string
    {
        $texts = [
            'ok'      => $entry['Curve'] || !$entry['Counter'] ? $this->Translate('archived') : $this->Translate('archived as counter'),
            'type'    => $this->Translate('archived as standard instead of counter'),
            'off'     => $this->Translate('not archived'),
            'missing' => empty($this->Data()['NamesLoaded']) ? $this->Translate('not created – needs the API key in the gateway') : $this->Translate('not created'),
            'noarea'  => $this->Translate('its area is missing – create it in the configurator'),
            'price'   => $this->Translate('enter a price below')
        ];
        return ($entry['State'] === 'ok' ? '✓ ' : '✗ ') . $entry['Name'] . ' – ' . ($texts[$entry['State']] ?? '');
    }

    private function ArchiveCaption(int $missing): string
    {
        return $missing === 0 ? $this->Translate('Archive – everything archived') : sprintf($this->Translate('Archive – %d missing'), $missing);
    }

    /**
     * Button "Archive missing ones now" (the form asks before): creates missing variables in their areas and switches
     * on logging – counters as counter, everything else as standard. Only on this click, never by itself.
     */
    private function ArchiveNow(): void
    {
        if (!$this->IsEval() || !$this->Refresh(true)) {
            return;
        }
        $archives = IPS_GetInstanceListByModuleID(EMSESPGUID::ARCHIVE);
        if ($archives === []) {
            return;
        }
        $missing = array_column(array_filter($this->ArchiveOpen(), static function (array $entry): bool { return $entry['State'] === 'missing'; }), 'Key');
        if ($missing !== []) {
            $this->SendDataToParent(json_encode(['DataID' => EMSESPGUID::TO_GATEWAY, 'Function' => 'CreateValues', 'Keys' => array_values(array_unique($missing))]));
            $this->Refresh(true);
        }
        $done = 0;
        foreach ($this->ArchiveOpen() as $entry) {
            if ($entry['Id'] <= 0 || !IPS_VariableExists($entry['Id'])) {
                continue;
            }
            $wrongType = $entry['State'] === 'type';
            if (!$wrongType) {
                AC_SetLoggingStatus($archives[0], $entry['Id'], true);
            }
            if ($entry['Counter']) {
                AC_SetAggregationType($archives[0], $entry['Id'], 1);
                if ($wrongType) {
                    @AC_ReAggregateVariable($archives[0], $entry['Id']); // values from before count, too
                }
            }
            $done++;
        }
        $this->Refresh(true);
        $entries = $this->ArchiveEntries();
        $open = 0;
        foreach ($entries as $index => $entry) {
            $open += $entry['State'] !== 'ok' ? 1 : 0;
            $this->UpdateFormField('ArchiveLine' . $index, 'caption', $this->ArchiveLine($entry));
        }
        $this->UpdateFormField('ArchivePanel', 'caption', $this->ArchiveCaption($open));
        $this->UpdateFormField('ArchiveButtonRow', 'visible', $this->ArchiveOpen() !== []);
        $this->UpdateFormField('Overview', 'caption', $this->EvalOverview());
        $this->LogMessage(sprintf($this->Translate('Archiving switched on for %d variables.'), $done), KL_NOTIFY);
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
        return $name . $this->DeviceSuffix($key);
    }

    /** Heat source and controller call some values the same ("Zirkulationspumpenmodus"): the device behind the name tells them apart. */
    private function DeviceSuffix(string $key): string
    {
        [$device] = EMSESPCatalog::Split($key);
        if (!in_array($device, ['boiler', 'thermostat'], true)) {
            return '';
        }
        $twin = ($device === 'boiler' ? 'thermostat' : 'boiler');
        foreach ($this->Meta() as $other => $meta) {
            if (EMSESPCatalog::Split((string) $other)[0] === $twin && $this->ReportedName((string) $other) === $this->ReportedName($key)
                && $this->Area((string) $other) === $this->Area($key) && $this->Offered((string) $other)) {
                return ' (' . ($device === 'thermostat' ? $this->Translate('Controller') : $this->AreaCaption('Heat')) . ')';
            }
        }
        return '';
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
        return in_array($area, EMSESPCatalog::AREAS, true) || $area === EMSESPCatalog::EVAL ? $area : '';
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
