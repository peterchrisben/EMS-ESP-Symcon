<?php

declare(strict_types=1);

/**
 * Links of an area: switches and buttons in the house operate a value of the heating system, without a script.
 * - Values: on/off values, and modes that know "off" and "on" (e.g. the mode of the circulation pump at the controller).
 * - Rows: LINK_FOLLOW = switch and system follow each other, LINK_ON = switch on, LINK_BACK = switch back.
 *   Buttons that send a text (string variable) need the text and one of the last two.
 * - Switching on remembers what was set before ("run"). After the running time, or with "switch back", exactly that is set
 *   again – a time program of the heating system then goes on as usual.
 * - The system wins: if somebody changes the value meanwhile, the run is over and the module leaves it alone.
 * - Only with "Allow control". Every operation and what came of it is in the debug window ("Link").
 */
trait EMSESPLinks
{
    private static int $linkFollow = 0;
    private static int $linkOn = 1;
    private static int $linkBack = 2;
    /** Pressed again during the running time: the time starts again, or it goes on and the press is ignored. */
    private static int $linkRestart = 0;
    private static int $linkGoOn = 1;
    /** So long after a command the switch is not set back although the system still reports the old state. */
    private static int $linkWait = 90;
    /** An update of a switch within this time after the module set it is its own echo. */
    private static int $linkEcho = 10;
    /** So often switching back is tried again if the system does not take it over. */
    private static int $linkTries = 3;

    /** Saved rows with a variable and a value: Switch, Key, Text, Action, Minutes (since build 21), Again (since build 23). */
    private function Links(): array
    {
        $links = [];
        foreach ($this->LinkRows() as $row) {
            if ($row['Switch'] >= 10000 && $row['Key'] !== '' && IPS_VariableExists($row['Switch'])) {
                $links[] = $row;
            }
        }
        return $links;
    }

    private function LinkRows(): array
    {
        $rows = json_decode($this->ReadPropertyString('Links'), true);
        return array_map(static function ($row): array {
            return [
                'Switch'  => (int) ($row['Switch'] ?? 0),
                'Key'     => (string) ($row['Key'] ?? ''),
                'Text'    => trim((string) ($row['Text'] ?? '')),
                'Action'  => (int) ($row['Action'] ?? self::$linkFollow),
                'Minutes' => max(0, (int) ($row['Minutes'] ?? 0)),
                'Again'   => (int) ($row['Again'] ?? self::$linkRestart)
            ];
        }, is_array($rows) ? array_values($rows) : []);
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

    // ------------------------------------------------------------ from the house to the system

    /** A switch or button was operated. $changed is false if it sent the same value again. */
    private function LinkSwitched(int $switch, $value, bool $changed): void
    {
        $this->SendDebug('Link', sprintf('#%d operated: %s (%s)', $switch, json_encode($value, JSON_UNESCAPED_UNICODE), $changed ? 'changed' : 'same value again'), 0);
        if (!$this->ReadPropertyBoolean('AllowControl') || $this->GetStatus() !== 102) {
            $this->SendDebug('Link', 'ignored: control not allowed or no connection to the gateway', 0);
            return;
        }
        if ($this->IsLinkEcho($switch, $value)) {
            $this->SendDebug('Link', 'ignored: set by the module itself', 0);
            return;
        }
        foreach ($this->Links() as $link) {
            if ($link['Switch'] !== $switch) {
                continue;
            }
            $command = $this->LinkCommand($link, $value);
            if ($command === null) {
                continue;
            }
            // A switch that repeats its state must not prolong the running time, a button pressed again does (if wanted)
            $prolong = $link['Again'] !== self::$linkGoOn && ($changed || $link['Action'] !== self::$linkFollow);
            try {
                $command ? $this->LinkTurnOn($link['Key'], $link['Minutes'], $prolong) : $this->LinkTurnBack($link['Key'], $link['Action'] === self::$linkFollow);
            } catch (Exception $e) {
                $this->LogMessage(sprintf($this->Translate('Switch "%s": %s'), IPS_GetName($switch), $e->getMessage()), KL_WARNING);
            }
        }
    }

    /** What the row does with this value: true = on, false = back, null = nothing. */
    private function LinkCommand(array $link, $value): ?bool
    {
        if (is_bool($value)) {
            if ($link['Action'] === self::$linkFollow) {
                return $value;
            }
            return $value ? $link['Action'] === self::$linkOn : null;
        }
        if (!is_string($value) || $link['Text'] === '' || $link['Action'] === self::$linkFollow || !$this->IsLinkText($link, $value)) {
            return null;
        }
        return $link['Action'] === self::$linkOn;
    }

    /** The text the button sends ("single") or the one Symcon shows for it ("Einmal"). */
    private function IsLinkText(array $link, string $value): bool
    {
        $texts = [$value];
        if (GetValue($link['Switch']) === $value) {
            $texts[] = (string) @GetValueFormatted($link['Switch']);
        }
        foreach ($texts as $text) {
            if (mb_strtolower(trim($text)) === mb_strtolower($link['Text'])) {
                return true;
            }
        }
        return false;
    }

    private function LinkTurnOn(string $key, int $minutes, bool $prolong): void
    {
        $current = $this->LinkCurrent($key);
        $on = $this->LinkStateValue($key, true);
        if ($current === null || $on === null) {
            $this->SendDebug('Link', $key . ' is not reported yet', 0);
            return;
        }
        $runs = $this->LinkRuns();
        $until = $minutes > 0 ? time() + $minutes * 60 : 0;
        if ($current === $on) {
            // Already on: only the time of an own run starts again, a value set by somebody else is left alone
            if (isset($runs[$key]) && $prolong) {
                $runs[$key] = ['before' => $runs[$key]['before'], 'until' => $until, 'tries' => 0];
                $this->SaveLinkRuns($runs);
                $this->SendDebug('Link', $key . ' already on, time starts again: ' . $this->LinkUntil($until), 0);
                return;
            }
            $this->SendDebug('Link', $key . ' already on, ' . (isset($runs[$key]) ? 'time goes on: ' . $this->LinkUntil($runs[$key]['until']) : 'not by the module: left alone'), 0);
            return;
        }
        $this->LinkWrite($key, $on);
        // Pressed again while switching back: what was set before the run counts, not "on"
        $runs[$key] = ['before' => $current, 'until' => $until, 'tries' => 0];
        $this->SaveLinkRuns($runs);
        $this->SendDebug('Link', sprintf('%s switched on (before: %s): %s', $key, $this->FormatValue($key, $current), $this->LinkUntil($until)), 0);
    }

    /** Sets again what was set before. Without a run only on/off values and followed switches go off. */
    private function LinkTurnBack(string $key, bool $follow): void
    {
        $current = $this->LinkCurrent($key);
        if ($current === null) {
            $this->SendDebug('Link', $key . ' is not reported yet', 0);
            return;
        }
        if ($current !== $this->LinkStateValue($key, true)) {
            $this->SendDebug('Link', $key . ' is not on: nothing to switch back', 0);
            return;
        }
        $runs = $this->LinkRuns();
        if (isset($runs[$key])) {
            $target = $runs[$key]['before'];
        } elseif ($follow || is_bool($current)) {
            $target = $this->LinkStateValue($key, false);
        } else {
            $this->SendDebug('Link', $key . ' was not switched on by the module', 0);
            return;
        }
        $this->LinkWrite($key, $target);
        $this->SendDebug('Link', $key . ' switched back to ' . $this->FormatValue($key, $target), 0);
        if (isset($runs[$key])) {
            // The run ends when the system reports it; until then the timer looks after it
            $runs[$key]['until'] = time() + self::$linkWait;
            $runs[$key]['tries'] = 1;
            $this->SaveLinkRuns($runs);
        }
    }

    /** Timer: running time over, or the system has not taken over switching back. */
    private function LinkTimer(): void
    {
        $runs = $this->LinkRuns();
        foreach ($runs as $key => $run) {
            if ($run['until'] === 0 || $run['until'] > time()) {
                continue;
            }
            if (!$this->ReadPropertyBoolean('AllowControl')) {
                $this->LogMessage(sprintf($this->Translate('"%s" was not switched back: control is not allowed any more.'), $this->DisplayName($key)), KL_WARNING);
                unset($runs[$key]);
                continue;
            }
            $current = $this->GetStatus() === 102 ? $this->LinkCurrent($key) : null;
            if ($current !== null && $current !== $this->LinkStateValue($key, true)) {
                unset($runs[$key]); // already switched by somebody else
                continue;
            }
            if ($run['tries'] >= self::$linkTries) {
                $this->LogMessage(sprintf($this->Translate('"%s" could not be switched back – please check it at the heating system.'), $this->DisplayName($key)), KL_WARNING);
                unset($runs[$key]);
                continue;
            }
            $runs[$key]['until'] = time() + self::$linkWait;
            if ($current === null) {
                continue; // no connection at the moment: does not count as a try
            }
            try {
                $this->LinkWrite($key, $run['before']);
                $runs[$key]['tries'] = $run['tries'] + 1;
                $this->SendDebug('Link', sprintf('%s: time is over, switched back to %s (try %d)', $key, $this->FormatValue($key, $run['before']), $runs[$key]['tries']), 0);
            } catch (Exception $e) {
                // e.g. too many commands: goes on trying, but says so once
                if (empty($run['warned'])) {
                    $this->LogMessage(sprintf($this->Translate('"%s" not switched back yet, trying again: %s'), $this->DisplayName($key), $e->getMessage()), KL_WARNING);
                    $runs[$key]['warned'] = true;
                }
            }
        }
        $this->SaveLinkRuns($runs);
    }

    private function LinkWrite(string $key, $value): void
    {
        $pending = $this->LinkPending();
        $before = $pending;
        $pending[$key] = ['value' => $value, 'time' => time()];
        $this->SetBuffer('LinkPending', json_encode($pending));
        try {
            $this->WriteValue($key, $value);
        } catch (Exception $e) {
            $this->SetBuffer('LinkPending', json_encode($before));
            throw $e;
        }
    }

    // ------------------------------------------------------------ from the system to the house

    /** The system reported values: runs end if somebody else switched, the linked switches follow. */
    private function FollowLinks(array $keys): void
    {
        if (!$this->ReadPropertyBoolean('AllowControl')) {
            return;
        }
        $links = $this->Links();
        $runs = $this->LinkRuns();
        $left = $runs;
        foreach (array_unique(array_merge(array_column($links, 'Key'), array_map('strval', array_keys($runs)))) as $key) {
            if (!in_array($key, $keys, true)) {
                continue;
            }
            $reported = $this->Convert($key, $this->Values()[$key] ?? null);
            if ($reported === null) {
                continue;
            }
            $pending = $this->LinkPending();
            if (isset($pending[$key])) {
                if ($pending[$key]['value'] !== $reported) {
                    continue; // the command is on its way
                }
                unset($pending[$key]);
                $this->SetBuffer('LinkPending', json_encode($pending));
            }
            $on = $reported === $this->LinkStateValue($key, true);
            if (!$on && isset($left[$key])) {
                $this->SendDebug('Link', $key . ' reported as ' . $this->FormatValue($key, $reported) . ': done', 0);
                unset($left[$key]);
            }
            foreach ($links as $link) {
                if ($link['Key'] === $key) {
                    $this->FollowLink($link, $on);
                }
            }
        }
        if ($left !== $runs) {
            $this->SaveLinkRuns($left);
        }
    }

    private function FollowLink(array $link, bool $on): void
    {
        $value = GetValue($link['Switch']);
        if (!is_bool($value) || $value === $on || !$this->Switchable($link['Switch'])) {
            return;
        }
        // "switch on" only goes off again by itself – so a button does not look pressed for ever
        if ($link['Action'] === self::$linkFollow || ($link['Action'] === self::$linkOn && !$on)) {
            $this->SetBuffer('LinkEcho' . $link['Switch'], json_encode(['value' => $on, 'time' => time()]));
            @RequestAction($link['Switch'], $on);
        }
    }

    /** Did the module set the switch itself just now? */
    private function IsLinkEcho(int $switch, $value): bool
    {
        $echo = json_decode($this->GetBuffer('LinkEcho' . $switch), true);
        if (!is_array($echo)) {
            return false;
        }
        $this->SetBuffer('LinkEcho' . $switch, '');
        return $echo['value'] === $value && time() - (int) $echo['time'] < self::$linkEcho;
    }

    // ------------------------------------------------------------ states

    /** Value of a key: the command on its way counts, otherwise what the system reported. */
    private function LinkCurrent(string $key)
    {
        return $this->LinkPending()[$key]['value'] ?? $this->Convert($key, $this->Values()[$key] ?? null);
    }

    /** "On" or "off" of a key in the type of its variable; null if it does not know it. */
    private function LinkStateValue(string $key, bool $on)
    {
        $definition = $this->Definition($key);
        if ($definition['type'] === 'boolean') {
            return $on;
        }
        if ($definition['type'] !== 'enum') {
            return null;
        }
        foreach (array_values($definition['options']) as $index => $text) {
            $text = mb_strtolower(trim((string) $text));
            if (!is_numeric($text) && in_array($text, $on ? EMSESPCatalog::BOOL_TRUE : EMSESPCatalog::BOOL_FALSE, true)) {
                return $index;
            }
        }
        return null;
    }

    /** Commands the system has not confirmed yet (key => value, time); too old ones do not count any more. */
    private function LinkPending(): array
    {
        $pending = json_decode($this->GetBuffer('LinkPending'), true);
        return array_filter(is_array($pending) ? $pending : [], static function (array $entry): bool {
            return time() - (int) $entry['time'] < self::$linkWait;
        });
    }

    /** Values the module switched on: key => before, until (0 = without time), tries of switching back, warned. Kept over a restart. */
    private function LinkRuns(): array
    {
        return $this->ReadJson('LinkRuns');
    }

    private function SaveLinkRuns(array $runs): void
    {
        $this->WriteAttributeString('LinkRuns', $runs === [] ? '{}' : json_encode($runs));
        $this->ScheduleLinks();
    }

    /** Timer for the run that ends next. */
    private function ScheduleLinks(): void
    {
        $times = array_filter(array_column($this->LinkRuns(), 'until'));
        $this->SetTimerInterval('LinkTimer', 0); // so that it starts again even with the same interval
        if ($times !== []) {
            $this->SetTimerInterval('LinkTimer', max(1, min($times) - time()) * 1000);
        }
    }

    private function LinkUntil(int $until): string
    {
        return $until > 0 ? 'until ' . date('H:i:s', $until) : 'without time';
    }

    /** Has the variable an action (own or standard)? Without one it can only be read. */
    private function Switchable(int $id): bool
    {
        $variable = IPS_GetVariable($id);
        $custom = (int) ($variable['VariableCustomAction'] ?? 0);
        return $custom >= 10000 || ($custom === 0 && (int) ($variable['VariableAction'] ?? 0) >= 10000);
    }

    // ------------------------------------------------------------ form

    /** Changeable values of this area that can be switched on and off. */
    private function LinkOptions(): array
    {
        $options = [];
        foreach ($this->AreaKeys($this->AreaName()) as $key) {
            if (!empty($this->Meta()[$key]['w']) && $this->LinkStateValue($key, true) !== null && $this->LinkStateValue($key, false) !== null) {
                $options[] = ['caption' => $this->DisplayName($key), 'value' => $key];
            }
        }
        return $options;
    }

    /** Column "State" for each saved row, and the columns that rows saved by former builds do not have yet. */
    private function LinkStates(): array
    {
        return array_map(function (array $row): array {
            return ['Text' => $row['Text'], 'Action' => $row['Action'], 'Minutes' => $row['Minutes'], 'Again' => $row['Again'], 'State' => $this->LinkState($row)];
        }, $this->LinkRows());
    }

    private function LinkState(array $row): string
    {
        if ($row['Switch'] < 10000 || !IPS_VariableExists($row['Switch'])) {
            return $this->Translate('select a switch or button');
        }
        $isText = IPS_GetVariable($row['Switch'])['VariableType'] === VARIABLETYPE_STRING;
        if ($isText && $row['Text'] === '') {
            return $this->Translate('enter the text of the button');
        }
        if ($isText && $row['Action'] === self::$linkFollow) {
            return $this->Translate('choose "switch on" or "switch back"');
        }
        $run = $this->LinkRuns()[$row['Key']] ?? null;
        if ($run !== null && $row['Action'] !== self::$linkBack) {
            $before = $this->FormatValue($row['Key'], $run['before']);
            return $run['until'] > 0
                ? sprintf($this->Translate('on until %s, then "%s"'), date('H:i', $run['until']), $before)
                : sprintf($this->Translate('on, before "%s"'), $before);
        }
        if ($isText) {
            return sprintf($this->Translate('waits for "%s"'), $row['Text']);
        }
        if ($row['Action'] !== self::$linkFollow) {
            return sprintf($this->Translate('waits for "%s"'), $this->Translate('on'));
        }
        return $this->Switchable($row['Switch']) ? $this->Translate('both directions') : $this->Translate('only switch → system (variable has no action)');
    }
}
