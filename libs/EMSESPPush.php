<?php

declare(strict_types=1);

/**
 * Push messages with a text the user can edit (pattern of the module rules, section 7).
 *
 * The using class lists its messages in the constant PUSH_MESSAGES:
 *   name => [caption of the switch, default title, default text, help text with the placeholders, caption of the dialog,
 *            optional: [placeholder, default text to use while this placeholder has no value],
 *            optional: list of default titles and texts of former builds]
 * (English, German in locale.json). Per message the class gets the properties <name>Push (bool, off),
 * <name>PushTitle and <name>PushText (default texts), and in the form a switch plus the button
 * "Edit text …" with a dialog (title, text, placeholders, preview, default text, send test).
 *
 * The class supplies the current values of the placeholders (PushValues) and the way to send (DeliverPush).
 */
trait EMSESPPush
{
    /** Current values of the placeholders of a message, e.g. ['{Starts}' => '7'] (for preview and test). */
    abstract protected function PushValues(string $name): array;

    /** Sends to the targets; returns ['sent' => names, 'errors' => texts]. */
    abstract protected function DeliverPush(string $title, string $text): array;

    private function RegisterPushProperties(): void
    {
        foreach (self::PUSH_MESSAGES as $name => [, $title, $text]) {
            $this->RegisterPropertyBoolean($name . 'Push', false);
            $this->RegisterPropertyString($name . 'PushTitle', $this->Translate($title));
            $this->RegisterPropertyString($name . 'PushText', $this->Translate($text));
        }
    }

    /** Switch and button "Edit text …" of one message (one row). */
    private function PushElements(string $name, bool $enabled = true, string $note = ''): array
    {
        [$caption, , , $help] = self::PUSH_MESSAGES[$name];
        $fields = 'json_encode([\'' . $name . '\', $' . $name . 'PushTitle, $' . $name . 'PushText])';
        $switch = ['type' => 'CheckBox', 'name' => $name . 'Push', 'caption' => $this->Translate($caption) . ($note !== '' ? ' – ' . $note : '')];
        if (!$enabled) {
            $switch['enabled'] = false;
        }
        return [
            'type'  => 'RowLayout',
            'items' => [
                $switch,
                [
                    'type'    => 'PopupButton',
                    'caption' => $this->Translate('Edit text …'),
                    'enabled' => $enabled,
                    'popup'   => [
                        'caption' => $this->Translate(self::PUSH_MESSAGES[$name][4]),
                        'items'   => [
                            [
                                'type'   => 'RowLayout',
                                'valign' => 'bottom',
                                'items'  => [
                                    ['type' => 'ValidationTextBox', 'name' => $name . 'PushTitle', 'caption' => $this->Translate('Title'), 'width' => '420px',
                                        'onChange' => 'IPS_RequestAction($id, \'PushPreview\', ' . $fields . ');'],
                                    ['type' => 'Label', 'caption' => $this->Translate('at most 32 characters'), 'italic' => true]
                                ]
                            ],
                            ['type' => 'ValidationTextBox', 'name' => $name . 'PushText', 'caption' => $this->Translate('Text'), 'width' => '820px',
                                'onChange' => 'IPS_RequestAction($id, \'PushPreview\', ' . $fields . ');'],
                            ['type' => 'Label', 'caption' => $this->Translate($help), 'italic' => true],
                            ['type' => 'Label', 'name' => $name . 'PushPreview',
                                'caption' => $this->PushPreviewText($name, $this->ReadPropertyString($name . 'PushTitle'), $this->ReadPropertyString($name . 'PushText'))],
                            [
                                'type'  => 'RowLayout',
                                'items' => [
                                    ['type' => 'Button', 'caption' => $this->Translate('Default text'), 'onClick' => 'IPS_RequestAction($id, \'PushDefault\', \'' . $name . '\');'],
                                    ['type' => 'Button', 'caption' => $this->Translate('Send test'), 'onClick' => 'IPS_RequestAction($id, \'PushTest\', ' . $fields . ');']
                                ]
                            ],
                            ['type' => 'Label', 'name' => $name . 'PushTestResult', 'caption' => ''],
                            ['type' => 'Label', 'caption' => $this->Translate('Takes effect after "Apply changes".'), 'italic' => true]
                        ]
                    ]
                ]
            ]
        ];
    }

    /** Buttons and text fields of the dialog. Returns false if the ident is not one of them. */
    private function HandlePushAction(string $ident, string $value): bool
    {
        switch ($ident) {
            case 'PushPreview':
                [$name, $title, $text] = $this->PushFields($value);
                if ($name !== '') {
                    $this->UpdateFormField($name . 'PushPreview', 'caption', $this->PushPreviewText($name, $title, $text));
                }
                return true;
            case 'PushDefault':
                if (isset(self::PUSH_MESSAGES[$value])) {
                    [, $title, $text] = self::PUSH_MESSAGES[$value];
                    $this->UpdateFormField($value . 'PushTitle', 'value', $this->Translate($title));
                    $this->UpdateFormField($value . 'PushText', 'value', $this->Translate($text));
                    $this->UpdateFormField($value . 'PushPreview', 'caption', $this->PushPreviewText($value, '', ''));
                }
                return true;
            case 'PushTest':
                [$name, $title, $text] = $this->PushFields($value);
                if ($name !== '') {
                    [$title, $text] = $this->PushMessage($name, $title, $text, $this->PushValues($name));
                    $this->UpdateFormField($name . 'PushTestResult', 'caption', $this->PushResultText($this->DeliverPush($title, $text)));
                }
                return true;
        }
        return false;
    }

    /** Sends a message if its switch is on; delivery problems go to the log. */
    private function PushIfEnabled(string $name, array $fill): void
    {
        if (!$this->ReadPropertyBoolean($name . 'Push')) {
            return;
        }
        $this->PushNow($name, $this->ReadPropertyString($name . 'PushTitle'), $this->ReadPropertyString($name . 'PushText'), $fill);
    }

    private function PushNow(string $name, string $title, string $text, array $fill): void
    {
        [$title, $text] = $this->PushMessage($name, $title, $text, $fill);
        foreach ($this->DeliverPush($title, $text)['errors'] as $error) {
            $this->LogMessage(sprintf($this->Translate('Push message not sent: %s'), $error), KL_WARNING);
        }
    }

    /** Title and text with their placeholders; empty fields and default texts of former builds become the default text. */
    private function PushTemplate(string $name, string $title, string $text): array
    {
        [, $defaultTitle, $defaultText] = self::PUSH_MESSAGES[$name];
        $title = trim($title) !== '' ? $title : $this->Translate($defaultTitle);
        $text = trim($text) !== '' ? $text : $this->Translate($defaultText);
        // The default text of a former build was saved with "Apply changes" – it is still a default text, not an own one
        $former = array_map([$this, 'Translate'], self::PUSH_MESSAGES[$name][6] ?? []);
        return [in_array($title, $former, true) ? $this->Translate($defaultTitle) : $title, in_array($text, $former, true) ? $this->Translate($defaultText) : $text];
    }

    /** Title and text with the placeholders filled in. */
    private function PushMessage(string $name, string $title, string $text, array $fill): array
    {
        [$title, $text] = $this->PushTemplate($name, $title, $text);
        $defaultText = self::PUSH_MESSAGES[$name][2];
        [$needed, $short] = self::PUSH_MESSAGES[$name][5] ?? ['', ''];
        if ($needed !== '' && $text === $this->Translate($defaultText) && in_array(trim((string) ($fill[$needed] ?? '')), ['', '–'], true)) {
            $text = $this->Translate($short);
        }
        $fill = array_map(static function ($value): string {
            return trim((string) $value) !== '' ? (string) $value : '–';
        }, $fill);
        return [strtr($title, $fill), strtr($text, $fill)];
    }

    private function PushPreviewText(string $name, string $title, string $text): string
    {
        [$title, $text] = $this->PushMessage($name, $title, $text, $this->PushValues($name));
        return sprintf($this->Translate('Preview: %s – %s'), mb_substr($title, 0, 32), mb_substr($text, 0, 256));
    }

    /** Name, title and text from the form fields of the dialog (also before "Apply changes"). */
    private function PushFields(string $value): array
    {
        $fields = json_decode($value, true);
        if (!is_array($fields) || !isset(self::PUSH_MESSAGES[(string) ($fields[0] ?? '')])) {
            return ['', '', ''];
        }
        return [(string) $fields[0], (string) ($fields[1] ?? ''), (string) ($fields[2] ?? '')];
    }

    private function PushResultText(array $result): string
    {
        $parts = [];
        if ($result['sent'] !== []) {
            $parts[] = sprintf($this->Translate('Test sent to %s – %s'), implode(', ', $result['sent']), date('H:i'));
        }
        return implode(' · ', array_merge($parts, $result['errors']));
    }
}
