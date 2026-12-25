<?php

declare(strict_types=1);

/*
 * EMS-ESP – Symcon module for heating systems and heat pumps with an EMS-ESP gateway
 * Copyright (c) 2026 Peter Chrisben – CC BY-NC-SA 4.0
 *
 * Configurator ("EMS-ESP Konfigurator"): hangs below the gateway and lists the areas the system reports
 * values for. "Create" makes an area instance – Symcon connects it to the gateway above the configurator.
 */

require_once __DIR__ . '/../libs/EMSESPVersion.php';
require_once __DIR__ . '/../libs/EMSESPGUID.php';

class EMSESPConfigurator extends IPSModule
{
    public function Create()
    {
        parent::Create();
        $this->ConnectParent(EMSESPGUID::GATEWAY);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        // The configurator needs no values of the gateway, only the notice that areas or names changed
        $this->SetReceiveDataFilter('.*"Area":"\\*".*');
        // Right after the installation the gateway is often not ready yet when the form opens
        $this->RegisterMessage($this->InstanceID, FM_CONNECT);
        $this->RegisterMessage($this->InstanceID, FM_DISCONNECT);
        $this->WatchGateway();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        switch ($Message) {
            case FM_CONNECT:
            case FM_DISCONNECT:
                $this->WatchGateway();
                $this->ReloadForm();
                break;
            case IM_CHANGESTATUS:
                if ($SenderID === (int) $this->GetBuffer('Gateway')) {
                    $this->ReloadForm(); // an open form shows the areas (or that they are missing) at once
                }
                break;
        }
    }

    public function ReceiveData($JSONString)
    {
        $this->ReloadForm();
        return '';
    }

    public function GetConfigurationForm()
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $areas = null;
        if ($this->HasActiveParent()) {
            $raw = @$this->SendDataToParent(json_encode(['DataID' => EMSESPGUID::TO_GATEWAY, 'Function' => 'Areas']));
            $areas = is_string($raw) ? json_decode($raw, true) : null;
        }
        if (!is_array($areas)) {
            $form['actions'][0]['caption'] = IPS_GetInstance($this->InstanceID)['ConnectionID'] > 0
                ? $this->Translate('Waiting for the EMS-ESP gateway … The areas appear by themselves as soon as it is connected.')
                : $this->Translate('No connection to the EMS-ESP gateway – check the gateway at the top ("Change gateway").');
            unset($form['actions'][1]);
            return json_encode(EMSESPVersion::Append($form), JSON_UNESCAPED_UNICODE);
        }
        if ($areas === []) {
            $form['actions'][0]['caption'] = $this->Translate('The gateway has no data from EMS-ESP yet – the areas appear as soon as values arrive.');
        }
        $form['actions'][1]['values'] = $this->Rows($areas);
        return json_encode(EMSESPVersion::Append($form), JSON_UNESCAPED_UNICODE);
    }

    /** Changes of the status of the connected gateway (also after "Change gateway"). */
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

    private function Rows(array $areas): array
    {
        $existing = $this->ExistingAreas();
        $rows = [];
        foreach ($areas as $entry) {
            $area = (string) ($entry['Area'] ?? '');
            $caption = (string) ($entry['Caption'] ?? $area);
            $rows[] = [
                'area'       => $caption,
                'count'      => (int) ($entry['Count'] ?? 0),
                'writable'   => (int) ($entry['Writable'] ?? 0),
                'instanceID' => $existing[$area] ?? 0,
                'create'     => [
                    'moduleID'      => EMSESPGUID::AREA,
                    'configuration' => ['Area' => $area] + (is_array($entry['Configuration'] ?? null) ? $entry['Configuration'] : []),
                    'name'          => $caption
                ]
            ];
            unset($existing[$area]);
        }
        // Area instances whose area the system no longer reports
        foreach ($existing as $instanceID) {
            $rows[] = [
                'area'       => IPS_GetName($instanceID) . ' ' . $this->Translate('(no values reported)'),
                'count'      => 0,
                'writable'   => 0,
                'instanceID' => $instanceID
            ];
        }
        return $rows;
    }

    /** Area => instance ID of all areas at the same gateway. */
    private function ExistingAreas(): array
    {
        $gateway = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        $result = [];
        foreach (IPS_GetInstanceListByModuleID(EMSESPGUID::AREA) as $id) {
            if (IPS_GetInstance($id)['ConnectionID'] === $gateway) {
                $result[(string) IPS_GetProperty($id, 'Area')] ??= $id;
            }
        }
        return $result;
    }
}
