<?php

declare(strict_types=1);

/**
 * Links of an area: a switch in the house (any switchable variable in Symcon) and an on/off value of the heating
 * system follow each other, without a script.
 * - Switch changes → command to EMS-ESP. System changes → the switch follows (needs an action at the variable).
 * - The system wins: after a restart, or if a command was not taken over, the switch shows what the system reports.
 * - Only with "Allow control".
 */
trait EMSESPLinks
{
    /** So long after a command the switch is not set back although the system still reports the old state. */
    private static int $linkWait = 90;

    /** Saved links: [['Switch' => variable, 'Key' => EMS-ESP key]], complete rows only. */
    private function Links(): array
    {
        $links = [];
        $rows = json_decode($this->ReadPropertyString('Links'), true);
        foreach (is_array($rows) ? $rows : [] as $row) {
            $switch = (int) ($row['Switch'] ?? 0);
            $key = (string) ($row['Key'] ?? '');
            if ($switch >= 10000 && $key !== '' && IPS_VariableExists($switch)) {
                $links[] = ['Switch' => $switch, 'Key' => $key];
            }
        }
        return $links;
    }

    /** Listens to the switches of the links, and no longer to removed ones. */
    private function WatchLinks(): void
    {
        $wanted = array_unique(array_column($this->Links(), 'Switch'));
        foreach ($this->GetMessageList() as $sender => $messages) {
            if (in_array(VM_UPDATE, $messages, true) && !in_array($sender, $wanted, true)) {
                $this->UnregisterMessage($sender, VM_UPDATE);
            }
        }
        foreach ($wanted as $id) {
            $this->RegisterMessage($id, VM_UPDATE);
        }
    }

    /** A switch was operated (or set by us – then it already matches and nothing is sent). */
    private function LinkSwitched(int $switch, bool $on): void
    {
        if (!$this->ReadPropertyBoolean('AllowControl') || $this->GetStatus() !== 102) {
            return;
        }
        foreach ($this->Links() as $link) {
            if ($link['Switch'] !== $switch) {
                continue;
            }
            $key = $link['Key'];
            $reported = $this->Convert($key, $this->Values()[$key] ?? null);
            if ($reported === null) {
                $this->SendDebug('Link', $key . ' is not reported yet', 0);
                continue;
            }
            $pending = $this->LinkPending();
            if ($on === (isset($pending[$key]) ? (bool) $pending[$key]['value'] : (bool) $reported)) {
                continue;
            }
            $pending[$key] = ['value' => $on, 'time' => time()];
            $this->SetBuffer('LinkPending', json_encode($pending));
            try {
                $this->WriteValue($key, $on);
            } catch (Exception $e) {
                unset($pending[$key]);
                $this->SetBuffer('LinkPending', json_encode($pending));
                $this->LogMessage(sprintf($this->Translate('Switch "%s": %s'), IPS_GetName($switch), $e->getMessage()), KL_WARNING);
            }
        }
    }

    /** The system reported values: the linked switches follow. */
    private function FollowLinks(array $keys): void
    {
        if (!$this->ReadPropertyBoolean('AllowControl')) {
            return;
        }
        $pending = $this->LinkPending();
        $before = $pending;
        $links = array_filter($this->Links(), static function (array $link) use ($keys): bool {
            return in_array($link['Key'], $keys, true);
        });
        foreach (array_unique(array_column($links, 'Key')) as $key) {
            $reported = $this->Convert($key, $this->Values()[$key] ?? null);
            if ($reported === null) {
                continue;
            }
            if (isset($pending[$key])) {
                if ((bool) $pending[$key]['value'] !== (bool) $reported && time() - (int) $pending[$key]['time'] < self::$linkWait) {
                    continue; // the command is on its way
                }
                unset($pending[$key]);
            }
            if ($pending !== $before) {
                $this->SetBuffer('LinkPending', json_encode($pending));
                $before = $pending;
            }
            foreach ($links as $link) {
                if ($link['Key'] === $key && (bool) GetValue($link['Switch']) !== (bool) $reported && $this->Switchable($link['Switch'])) {
                    @RequestAction($link['Switch'], (bool) $reported);
                }
            }
        }
    }

    private function LinkPending(): array
    {
        $pending = json_decode($this->GetBuffer('LinkPending'), true);
        return is_array($pending) ? $pending : [];
    }

    /** Has the variable an action (own or standard)? Without one it can only be read. */
    private function Switchable(int $id): bool
    {
        $variable = IPS_GetVariable($id);
        $custom = (int) ($variable['VariableCustomAction'] ?? 0);
        return $custom >= 10000 || ($custom === 0 && (int) ($variable['VariableAction'] ?? 0) >= 10000);
    }

    /** On/off values of this area that can be changed. */
    private function LinkOptions(): array
    {
        $options = [];
        foreach ($this->AreaKeys($this->AreaName()) as $key) {
            $meta = $this->Meta()[$key] ?? null;
            if ($meta !== null && $meta['type'] === 'boolean' && $meta['w']) {
                $options[] = ['caption' => $this->DisplayName($key), 'value' => $key];
            }
        }
        return $options;
    }

    /** Column "Direction" for each saved row. */
    private function LinkStates(): array
    {
        $rows = json_decode($this->ReadPropertyString('Links'), true);
        return array_map(function ($row): array {
            $id = (int) ($row['Switch'] ?? 0);
            if ($id < 10000 || !IPS_VariableExists($id)) {
                return ['State' => $this->Translate('select a switch')];
            }
            return ['State' => $this->Switchable($id) ? $this->Translate('both directions') : $this->Translate('only switch → system (variable has no action)')];
        }, is_array($rows) ? array_values($rows) : []);
    }
}
