<?php

declare(strict_types=1);

/**
 * The gateway as "central unit" (like the Miniserver instance of SYMLOX): own variables about the state of the
 * system, chosen in a list, plus fault log, explanations from the fault code pack of EMS-ESP and maintenance.
 *
 * Used by EMSESPGateway only (needs its constant CENTRAL and its helpers Values/Known/HttpGet/Host …).
 */
trait EMSESPCentral
{
    /** @var int|null Archive instance (looked up once per call) */
    private ?int $archiveID = null;

    // ------------------------------------------------------------ variables of the central unit

    /** Keys offered in the list: always the general ones, fault/maintenance only if the system reports them. */
    private function CentralKeys(): array
    {
        $keys = [];
        foreach (array_keys(self::CENTRAL) as $key) {
            if ($key === 'FaultNow' && $this->ErrorKeys() === []) {
                continue;
            }
            if ($key === 'Maintenance' && !$this->HasMaintenance()) {
                continue;
            }
            $keys[] = $key;
        }
        return $keys;
    }

    private function CentralSelection(): array
    {
        $selection = [];
        foreach (json_decode($this->ReadPropertyString('CentralValues'), true) ?? [] as $row) {
            if (is_array($row) && isset($row['Key'])) {
                $selection[(string) $row['Key']] = !empty($row['Show']);
            }
        }
        return $selection;
    }

    private function IsCentralShown(string $key): bool
    {
        return $this->CentralSelection()[$key] ?? self::CENTRAL[$key][3];
    }

    /** Rows of the list "Variables of the central unit" (Grundauswahl/Alle/Keine via $mode). */
    private function CentralRows(?string $mode = null): array
    {
        $rows = [];
        foreach ($this->CentralKeys() as $key) {
            $id = @$this->GetIDForIdent($key);
            $rows[] = [
                'Show'    => ['all' => true, 'none' => false, 'basic' => self::CENTRAL[$key][3]][$mode] ?? $this->IsCentralShown($key),
                'Name'    => $id !== false ? IPS_GetName($id) : $this->Translate(self::CENTRAL[$key][0]),
                'Value'   => $this->CentralValueText($key),
                'Archive' => $this->IsCentralArchived($key) ? $this->Translate('archived – stays') : '',
                'Key'     => $key
            ];
        }
        return $rows;
    }

    /** Creates the chosen variables, removes the others (archived ones stay), writes the values. */
    private function MaintainCentral(): void
    {
        $offered = $this->CentralKeys();
        foreach (self::CENTRAL as $key => [$name, $type, $position]) {
            $id = @$this->GetIDForIdent($key);
            if (!in_array($key, $offered, true) || !$this->IsCentralShown($key)) {
                if ($id !== false && !$this->IsCentralArchived($key)) {
                    $this->UnregisterVariable($key);
                }
                continue;
            }
            if ($id === false) {
                $this->MaintainVariable($key, $this->Translate($name), $type, $this->CentralDisplay($key), $position, true);
            }
        }
        $this->UpdateCentral();
        $this->UpdateFaultVariables();
    }

    private function CentralDisplay(string $key): array
    {
        switch ($key) {
            case 'Connection':
                return $this->BoolDisplay('disconnected', 'connected');
            case 'LastMessage':
                return ['PRESENTATION' => VARIABLE_PRESENTATION_DATE_TIME, 'DATE' => 1, 'MONTH_TEXT' => false, 'DAY_OF_THE_WEEK' => false, 'TIME' => 2];
            case 'FaultLog':
                return ['PRESENTATION' => VARIABLE_PRESENTATION_WEB_CONTENT, 'HTML_TYPE' => 0, 'PADDING' => false];
        }
        return ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION];
    }

    /** Values that change with every message: status, last message, firmware, current fault, maintenance. */
    private function UpdateCentral(): void
    {
        $this->SetCentral('Status', $this->StatusText());
        $last = (int) $this->GetBuffer('LastMessage');
        if ($last > 0) {
            $this->SetCentral('LastMessage', $last);
        }
        $this->SetCentral('Firmware', (string) ($this->ReadJson('Info')['version'] ?? ''));
        $error = $this->ErrorCode();
        $this->SetCentral('FaultNow', $error !== '' ? $error : $this->Translate('none'));
        if ($this->HasMaintenance()) {
            $this->SetCentral('Maintenance', $this->MaintenanceText());
        }
    }

    private function UpdateFaultVariables(): void
    {
        $log = $this->FaultLog();
        $last = $log[0] ?? null;
        $this->SetCentral('LastFault', $last === null ? $this->Translate('none') : $this->FaultLine($last));
        $this->SetCentral('FaultCount', count(array_filter($log, static function (array $entry): bool {
            return empty($entry['initial']);
        })));
        $this->SetCentral('FaultLog', EMSESPFaults::Html(
            $log,
            [$this->Translate('Reported'), $this->Translate('Device'), $this->Translate('Code'), $this->Translate('Period'), $this->Translate('Explanation')],
            $this->Translate('No faults since the setup.')
        ));
    }

    /** Writes a variable of the central unit if it exists and the value changed (or it was never written). */
    private function SetCentral(string $ident, $value): void
    {
        $id = @$this->GetIDForIdent($ident);
        if ($id === false) {
            return;
        }
        if (IPS_GetVariable($id)['VariableUpdated'] === 0 || $this->GetValue($ident) !== $value) {
            $this->SetValue($ident, $value);
        }
    }

    private function CentralValueText(string $key): string
    {
        switch ($key) {
            case 'Connection':
                return $this->GetStatus() === 102 && (int) $this->GetBuffer('LastMessage') > 0 ? $this->Translate('connected') : $this->Translate('disconnected');
            case 'Status':
                return $this->StatusText();
            case 'LastMessage':
                $last = (int) $this->GetBuffer('LastMessage');
                return $last > 0 ? date('d.m.Y H:i:s', $last) : '';
            case 'Firmware':
                return (string) ($this->ReadJson('Info')['version'] ?? '');
            case 'FaultNow':
                $error = $this->ErrorCode();
                return $error !== '' ? $error : $this->Translate('none');
            case 'LastFault':
                $last = $this->FaultLog()[0] ?? null;
                return $last === null ? $this->Translate('none') : $this->FaultLine($last);
            case 'FaultCount':
                return (string) count(array_filter($this->FaultLog(), static function (array $entry): bool {
                    return empty($entry['initial']);
                }));
            case 'FaultLog':
                return sprintf($this->Translate('%d entries'), count($this->FaultLog()));
            case 'Maintenance':
                return $this->MaintenanceText();
        }
        return '';
    }

    /** Short state for the variable "Status": like the overview line, without the age of the last message. */
    private function StatusText(): string
    {
        if ($this->BaseTopic() === '') {
            return $this->Translate('not set up');
        }
        if ($this->GetBuffer('Online') === 'offline') {
            return sprintf($this->Translate('EMS-ESP offline since %s'), date('d.m.Y H:i', (int) $this->GetBuffer('OfflineSince')));
        }
        $last = (int) $this->GetBuffer('LastMessage');
        if ($last === 0) {
            return $this->Translate('no data yet');
        }
        if (time() - $last > self::SILENCE_MAX) {
            return sprintf($this->Translate('No messages since %s'), date('d.m.Y H:i', $last));
        }
        $parts = [$this->Translate('Connected'), $this->SystemName()];
        $activity = $this->Activity();
        if ($activity !== '') {
            $parts[] = $activity;
        }
        return implode(' · ', $parts);
    }

    private function IsCentralArchived(string $ident): bool
    {
        $id = @$this->GetIDForIdent($ident);
        if ($id === false) {
            return false;
        }
        if ($this->archiveID === null) {
            $archives = IPS_GetInstanceListByModuleID(EMSESPGUID::ARCHIVE);
            $this->archiveID = $archives === [] ? 0 : $archives[0];
        }
        return $this->archiveID > 0 && AC_GetLoggingStatus($this->archiveID, $id);
    }

    // ------------------------------------------------------------ faults

    /** Keys of the current fault code (only if the system reports them). */
    private function ErrorKeys(): array
    {
        return array_values(array_intersect(['boiler.errorcode', 'thermostat.errorcode'], $this->Known()));
    }

    private function FaultLog(): array
    {
        return array_values(array_filter($this->ReadJson('Faults'), 'is_array'));
    }

    /**
     * New "last fault" of a device → entry in the log, warning and push. The fault a device reports when it is seen
     * for the first time is entered once as well, but without warning and push (it happened before the setup).
     */
    private function CheckFaults(array $flat): void
    {
        $seen = $this->ReadJson('LastCodes');
        $new = [];
        foreach ($flat as $key => $raw) {
            if (!preg_match('/^([a-z0-9]+)\.lastcode$/', (string) $key, $m) || !is_string($raw) || trim($raw) === '') {
                continue;
            }
            if (($seen[$key] ?? null) === trim($raw)) {
                continue;
            }
            $initial = !array_key_exists($key, $seen);
            $seen[$key] = trim($raw);
            $fault = EMSESPFaults::Parse($raw);
            if ($fault === null) {
                continue;
            }
            $new[] = $fault + ['time' => time(), 'type' => $m[1], 'device' => $this->AreaCaption($this->Area((string) $key)), 'raw' => trim($raw), 'initial' => $initial];
        }
        if ($new === []) {
            if ($seen !== $this->ReadJson('LastCodes')) {
                $this->WriteAttributeString('LastCodes', json_encode($seen, self::JSON_FLAGS));
            }
            return;
        }
        $this->WriteAttributeString('LastCodes', json_encode($seen, self::JSON_FLAGS));
        $new = $this->Explain($new);
        $log = array_slice(array_merge(array_reverse($new), $this->FaultLog()), 0, EMSESPFaults::LOG_MAX);
        $this->WriteAttributeString('Faults', json_encode($log, self::JSON_FLAGS));
        foreach ($new as $entry) {
            $this->SendDebug('Fault', $entry['raw'] . ($entry['initial'] ? ' (already there at the setup)' : ''), 0);
            if ($entry['initial']) {
                continue;
            }
            $this->LogMessage(sprintf($this->Translate('Fault reported: %s'), $this->FaultLine($entry)), KL_WARNING);
            $this->PushIfEnabled('Fault', $this->FaultFill($entry));
        }
        $this->UpdateFaultVariables();
    }

    /** "Regler: A11 (1183) · 18.12.2026 15:47 – 16:01 – explanation". */
    private function FaultLine(array $entry): string
    {
        $line = $entry['device'] . ': ' . EMSESPFaults::CodeText($entry);
        if ($entry['period'] !== '') {
            $line .= ' · ' . $entry['period'];
        }
        if (($entry['title'] ?? '') !== '') {
            $line .= ' – ' . $entry['title'];
        }
        return $line;
    }

    private function FaultFill(array $entry): array
    {
        return [
            '{Quelle}'      => $entry['device'],
            '{Code}'       => $entry['code'],
            '{Zusatzcode}' => $entry['number'] === null ? '' : (string) $entry['number'],
            '{Zeitraum}'   => $entry['period'],
            '{Bedeutung}'  => ($entry['title'] ?? '') !== '' ? $entry['title'] : $this->Translate('no explanation in the fault code pack')
        ];
    }

    /** Explanations from the fault code pack installed on the gateway (read on demand, nothing is shipped). */
    private function Explain(array $entries): array
    {
        $packs = $this->ReadJson('FaultPacks')['packs'] ?? [];
        $devices = $this->ReadJson('DeviceInfo');
        $boilerBrand = (string) ($devices['boiler'][0]['brand'] ?? '');
        $loaded = [];
        foreach ($entries as $i => $entry) {
            $device = $devices[$entry['type']][0] ?? ['brand' => '', 'product' => null, 'name' => ''];
            $brand = $device['brand'] !== '' ? $device['brand'] : $boilerBrand;
            $choice = $brand === '' ? null : EMSESPFaults::ChoosePack($packs, $brand, $this->Language());
            if ($choice === null) {
                continue;
            }
            $id = $choice['brand'] . '.' . $choice['lang'];
            if (!array_key_exists($id, $loaded)) {
                $loaded[$id] = $this->LoadFaultPack($choice['brand'], $choice['lang']);
            }
            if ($loaded[$id] === null) {
                continue;
            }
            $found = EMSESPFaults::Lookup($loaded[$id], $entry['code'], $entry['number'], $device, $boilerBrand);
            $entries[$i]['explained'] = true;
            if ($found !== null) {
                $entries[$i] = array_merge($entries[$i], $found);
            }
        }
        return $entries;
    }

    private function LoadFaultPack(string $brand, string $lang): ?array
    {
        $host = $this->Host();
        $key = trim($this->ReadPropertyString('ApiKey'));
        if ($host === '' || $key === '') {
            return null;
        }
        [$code, $body] = $this->HttpGet('http://' . $host . '/rest/faultPack?brand=' . rawurlencode($brand) . '&lang=' . rawurlencode($lang), $key);
        return $code === 200 ? EMSESPFaults::DecodePack($body) : null;
    }

    /** List of the packs installed on EMS-ESP (with names, hourly in Watch). Entries without explanation are looked up again. */
    private function LoadFaultPacks(): void
    {
        $host = $this->Host();
        $key = trim($this->ReadPropertyString('ApiKey'));
        if ($host === '' || $key === '') {
            return;
        }
        [$code, $body] = $this->HttpGet('http://' . $host . '/rest/faultPacks', $key);
        $before = $this->ReadJson('FaultPacks');
        $state = ['time' => time(), 'code' => $code, 'packs' => $code === 200 ? EMSESPFaults::PackList(json_decode($body, true)) : ($before['packs'] ?? [])];
        $this->WriteAttributeString('FaultPacks', json_encode($state, self::JSON_FLAGS));
        if ($state['packs'] === ($before['packs'] ?? []) || $state['packs'] === []) {
            return;
        }
        $log = $this->FaultLog();
        $open = array_filter($log, static function (array $entry): bool {
            return ($entry['title'] ?? '') === '';
        });
        if ($open === []) {
            return;
        }
        foreach ($this->Explain($open) as $i => $entry) {
            $log[$i] = $entry;
        }
        $this->WriteAttributeString('Faults', json_encode($log, self::JSON_FLAGS));
        $this->UpdateFaultVariables();
    }

    /** Line in the form about the fault code pack. */
    private function FaultPackInfo(): string
    {
        $state = $this->ReadJson('FaultPacks');
        if (!isset($state['code'])) {
            return $this->Translate('Fault code pack: not checked yet (needs the API key).');
        }
        if ($state['code'] !== 200 && ($state['packs'] ?? []) === []) {
            return sprintf($this->Translate('Fault code pack: the list of EMS-ESP could not be read (HTTP %d) – explanations are not available.'), $state['code']);
        }
        if (($state['packs'] ?? []) === []) {
            return $this->Translate('Fault code pack: none installed. Install it in EMS-ESP under Settings → Download/Upload – the explanations then also appear here.');
        }
        $names = array_map(static function (array $pack): string {
            return $pack['brand'] . ' (' . $pack['lang'] . ($pack['version'] !== '' ? ', ' . $pack['version'] : '') . ')';
        }, $state['packs']);
        return sprintf($this->Translate('Fault code pack of EMS-ESP: %s. The explanations come from the pack, without guarantee – follow the documentation of your product.'), implode(', ', $names));
    }

    /** Rows of the list "Fault log". */
    private function FaultRows(): array
    {
        $rows = [];
        foreach ($this->FaultLog() as $i => $entry) {
            $rows[] = [
                'Time'        => date('d.m.Y H:i', (int) $entry['time']) . (!empty($entry['initial']) ? ' *' : ''),
                'Device'      => $entry['device'],
                'Code'        => EMSESPFaults::CodeText($entry),
                'Period'      => $entry['period'],
                'Explanation' => ($entry['title'] ?? '') !== '' ? $entry['title'] : (!empty($entry['explained']) ? $this->Translate('not in the fault code pack') : ''),
                'Index'       => $i
            ];
        }
        return $rows;
    }

    /** Line under the fault log: cause and remedy of the selected entry. */
    private function FaultDetails(int $index): void
    {
        $entry = $this->FaultLog()[$index] ?? null;
        if ($entry === null) {
            return;
        }
        $parts = [sprintf($this->Translate('Reported as: %s'), $entry['raw'])];
        if (!empty($entry['initial'])) {
            $parts[] = $this->Translate('already there at the setup');
        }
        foreach (['class' => $this->Translate('Class'), 'cause' => $this->Translate('Possible cause'), 'remedy' => $this->Translate('Remedy')] as $field => $label) {
            if (($entry[$field] ?? '') !== '') {
                $parts[] = $label . ': ' . preg_replace('/\s*\n\s*/', ' ', $entry[$field]);
            }
        }
        $this->UpdateFormField('FaultDetails', 'caption', implode('  ·  ', $parts));
    }

    private function ClearFaults(): void
    {
        $this->WriteAttributeString('Faults', '[]');
        $this->UpdateFaultVariables();
        $this->ReloadForm();
    }

    // ------------------------------------------------------------ maintenance

    private function HasMaintenance(): bool
    {
        return array_intersect(['boiler.maintenance', 'boiler.maintenancemessage'], $this->Known()) !== [];
    }

    /** Maintenance message of the boiler/heat pump: "H03" etc. when due, "H00"/empty when not. */
    private function MaintenanceDue(): string
    {
        $message = $this->Values()['boiler.maintenancemessage'] ?? '';
        return is_string($message) && preg_match('/^H0*([1-9]\d*)$/', trim($message)) ? trim($message) : '';
    }

    /** "due (H03)", "on 18.12.2027", "in 1200 h", "no maintenance plan". */
    private function MaintenanceText(): string
    {
        $due = $this->MaintenanceDue();
        if ($due !== '') {
            return sprintf($this->Translate('due (%s)'), $due);
        }
        $values = $this->Values();
        if (!array_key_exists('boiler.maintenance', $values)) {
            return $this->Translate('not due');
        }
        // Plan off / by operating hours / by date – recognised by the text of the option, else by its position
        $raw = $values['boiler.maintenance'];
        $plan = $this->EnumIndex('boiler.maintenance', $raw);
        $text = $plan !== null ? (string) ($this->Meta()['boiler.maintenance']['enum'][$plan] ?? '') : (is_scalar($raw) ? (string) $raw : '');
        if ($plan === 0 || preg_match('/^(aus|off|0|false)$/i', trim($text))) {
            return $this->Translate('no maintenance plan');
        }
        $date = $values['boiler.maintenancedate'] ?? '';
        if ((preg_match('/dat/i', $text) || $plan === 2) && is_string($date) && trim($date) !== '') {
            return sprintf($this->Translate('on %s'), trim($date));
        }
        $time = $values['boiler.maintenancetime'] ?? null;
        if ((preg_match('/zeit|time|stunde|hour/i', $text) || $plan === 1) && is_numeric($time)) {
            $uom = trim((string) ($this->Meta()['boiler.maintenancetime']['uom'] ?? ''));
            return sprintf($this->Translate('in %s'), $this->Number((float) $time, 0) . ' ' . ($uom !== '' ? $uom : 'h'));
        }
        return $text;
    }

    /** Maintenance due → warning (and push), reset → all-clear. Marker in an attribute (survives a restart). */
    private function CheckMaintenance(array $flat): void
    {
        if (!array_key_exists('boiler.maintenancemessage', $flat)) {
            return;
        }
        $due = $this->MaintenanceDue();
        $before = $this->ReadAttributeString('MaintenanceDue');
        if ($due === $before) {
            return;
        }
        $this->WriteAttributeString('MaintenanceDue', $due);
        if ($due !== '') {
            $this->LogMessage(sprintf($this->Translate('Maintenance due (%s).'), $due), KL_WARNING);
            $this->PushIfEnabled('Maintenance', ['{Code}' => $due]);
        } elseif ($before !== '') {
            $this->LogMessage($this->Translate('Maintenance message reset – no maintenance due any more.'), KL_NOTIFY);
        }
    }

    /** Language of Symcon for the fault code pack ("de" if the module texts are translated to German). */
    private function Language(): string
    {
        return $this->Translate('Connection') !== 'Connection' ? 'de' : 'en';
    }
}
