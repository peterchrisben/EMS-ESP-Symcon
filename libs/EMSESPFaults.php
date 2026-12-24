<?php

declare(strict_types=1);

/**
 * Faults: reading the "last fault" values of EMS-ESP and looking them up in a fault code pack.
 *
 * Fault code packs (github.com/emsesp/faultcodes) are installed by the user on the EMS-ESP gateway and read from
 * there – the module ships no texts (they remain the property of the manufacturers). The lookup follows the rules
 * of the pack format (FORMAT.md), so Symcon shows the same explanation as the EMS-ESP web interface.
 *
 * Plain arrays only, no Symcon functions – testable on its own.
 */
final class EMSESPFaults
{
    /** Entries kept in the fault log. */
    public const LOG_MAX = 50;

    /** Entries in the HTML table for the visualization. */
    public const HTML_MAX = 10;

    /** State of a fault: persists, is over, end unknown. */
    public const OPEN = 'open';
    public const OVER = 'over';
    public const LOST = 'lost';

    /**
     * "A11(1183) 18.12.2026 15:47-18.12.2026 16:01", " --(5192) 20.12.2026 08:29 - 20.12.2026 08:29",
     * "6A(227) 01.02.2026 10:00 (12 min)" → ['code' => 'A11', 'number' => 1183, 'period' => '18.12.2026 15:47 – 18.12.2026 16:01'].
     * Null if the text is no fault (empty, "0").
     */
    public static function Parse(string $raw): ?array
    {
        $raw = trim($raw);
        if ($raw === '' || $raw === '0') {
            return null;
        }
        if (!preg_match('/^(\S*?)\s*\((\d+)\)\s*(.*)$/u', $raw, $m)) {
            return ['code' => $raw, 'number' => null, 'period' => ''];
        }
        $period = trim($m[3]);
        if (preg_match('/^(\d{2}\.\d{2}\.\d{4} \d{2}:\d{2})\s*-\s*(\d{2}\.\d{2}\.\d{4} \d{2}:\d{2})$/', $period, $p)) {
            $period = $p[1] . ' – ' . $p[2];
        }
        return ['code' => $m[1] !== '' ? $m[1] : '--', 'number' => (int) $m[2], 'period' => $period];
    }

    /**
     * Beginning and end of a "last fault": ['start' => Unix time or 0, 'end' => Unix time or 0, 'state' => OPEN | OVER | ''].
     * EMS-ESP writes "… - now" while a fault persists, "… - 18.12.2026 16:01" or "… (12 min)" when it is over, and
     * "… - @uptime 1234 min" if the device had no clock at the end. Without a date (only operating time) nothing is known.
     */
    public static function Span(string $raw): array
    {
        $date = '(\d{2}\.\d{2}\.\d{4} \d{2}:\d{2})';
        $none = ['start' => 0, 'end' => 0, 'state' => ''];
        if (!preg_match('/\)\s*' . $date . '\s*(.*)$/', trim($raw), $m)) {
            return $none;
        }
        $start = self::Time($m[1]);
        $rest = trim($m[2]);
        if (preg_match('/^-\s*now$/i', $rest)) {
            return ['start' => $start, 'end' => 0, 'state' => self::OPEN];
        }
        if (preg_match('/^-\s*' . $date . '$/', $rest, $e)) {
            return ['start' => $start, 'end' => self::Time($e[1]), 'state' => self::OVER];
        }
        if (preg_match('/^\((\d+) min\)$/', $rest, $e)) {
            return ['start' => $start, 'end' => $start + (int) $e[1] * 60, 'state' => self::OVER];
        }
        return ['start' => $start, 'end' => 0, 'state' => strpos($rest, '@uptime') !== false ? self::OVER : ''];
    }

    private static function Time(string $text): int
    {
        $time = DateTime::createFromFormat('!d.m.Y H:i', $text);
        return $time === false ? 0 : $time->getTimestamp();
    }

    /**
     * Entries with start, end and state, and one entry per fault: up to build 21 the end of a fault was a second entry.
     * An open fault followed by another one of the same device is LOST – EMS-ESP reports only the last one, so its end is unknown.
     * $log is newest first.
     */
    public static function Normalize(array $log): array
    {
        $result = [];
        foreach ($log as $entry) {
            $entry = array_merge($entry, self::Span((string) ($entry['raw'] ?? '')));
            $same = self::Find($result, $entry);
            if ($same !== null) {
                // the newer entry knows the state, the older one when it was reported first
                $result[$same]['time'] = $entry['time'];
                $result[$same]['initial'] = !empty($entry['initial']);
                continue;
            }
            if ($entry['state'] === self::OPEN && in_array($entry['type'] ?? '', array_column($result, 'type'), true)) {
                $entry['state'] = self::LOST;
            }
            $result[] = $entry;
        }
        return $result;
    }

    /** Position of the entry about the same fault: same device, code, additional code and beginning. */
    public static function Find(array $log, array $fault): ?int
    {
        if ($fault['start'] === 0) {
            return null;
        }
        foreach ($log as $i => $entry) {
            if ($entry['start'] === $fault['start'] && $entry['code'] === $fault['code'] && $entry['number'] === $fault['number']
                && ($entry['type'] ?? '') === ($fault['type'] ?? '')) {
                return $i;
            }
        }
        return null;
    }

    /** Maintenance message according to the pack (severity "service" or class W "Wartungsmeldungen"), otherwise a fault. */
    public static function IsMaintenance(array $entry): bool
    {
        return ($entry['severity'] ?? '') === 'service' || ($entry['classID'] ?? '') === 'W';
    }

    /** "A11 (1183)", "-- (5192)", "H07". */
    public static function CodeText(array $fault): string
    {
        return $fault['number'] === null ? $fault['code'] : $fault['code'] . ' (' . $fault['number'] . ')';
    }

    /**
     * Looks a fault up in a pack. $device = ['brand' => …, 'product' => int|null, 'name' => …],
     * $boilerBrand = brand of the boiler/heat pump (for devices without brand, e.g. a controller).
     * Returns ['title', 'cause', 'remedy', 'class', 'classID', 'severity'] or null ("not in the database").
     */
    public static function Lookup(array $pack, string $code, ?int $number, array $device, string $boilerBrand): ?array
    {
        if (($pack['type'] ?? '') !== 'faultpack' || !is_array($pack['codes'] ?? null) || !self::BrandMatches($pack, $device, $boilerBrand)) {
            return null;
        }
        $code = strtoupper(trim($code));
        $plain = [];
        $scoped = [];
        foreach ($pack['codes'] as $row) {
            if (!is_array($row) || count($row) < 6 || strtoupper((string) $row[0]) !== $code) {
                continue;
            }
            $scope = (string) ($row[7] ?? '');
            if ($scope === '') {
                $plain[] = $row;
            } elseif (self::ScopeMatches($pack['scopes'][$scope] ?? null, $device)) {
                $scoped[] = $row;
            }
        }
        // Same code and additional code in both: the entry for the device's own product wins; without a matching
        // additional code the entry without one (null) applies
        $found = self::FindRow($scoped, $number) ?? self::FindRow($plain, $number) ?? self::FindRow($scoped, null) ?? self::FindRow($plain, null);
        if ($found === null) {
            return null;
        }
        $class = $pack['classes'][(string) $found[2]] ?? [];
        return [
            'title'    => trim((string) $found[3]),
            'cause'    => trim((string) $found[4]),
            'remedy'   => trim((string) $found[5]),
            'class'    => trim((string) ($class['title'] ?? '')),
            'classID'  => (string) $found[2],
            'severity' => (string) ($class['severity'] ?? '')
        ];
    }

    private static function FindRow(array $rows, ?int $number): ?array
    {
        foreach ($rows as $row) {
            if ($number === null ? $row[1] === null : ($row[1] !== null && (int) $row[1] === $number)) {
                return $row;
            }
        }
        return null;
    }

    /** Pack of the brand: the device's own brand, a brand the pack names, or – without brand – the brand of the boiler. */
    public static function BrandMatches(array $pack, array $device, string $boilerBrand): bool
    {
        $packBrand = strtolower((string) ($pack['brand'] ?? ''));
        $brand = strtolower(trim((string) ($device['brand'] ?? '')));
        $others = array_map('strtolower', (array) ($pack['applies']['brands'] ?? []));
        if ($brand !== '') {
            return $brand === $packBrand || in_array($brand, $others, true);
        }
        $boiler = strtolower(trim($boilerBrand));
        return !empty($pack['applies']['unbranded_with_boiler']) && ($boiler === $packBrand || in_array($boiler, $others, true));
    }

    /** A scope fits a device by its product id or by a word in its name. */
    public static function ScopeMatches($scope, array $device): bool
    {
        if (!is_array($scope)) {
            return false;
        }
        $product = $device['product'] ?? null;
        if ($product !== null && in_array((int) $product, array_map('intval', (array) ($scope['products'] ?? [])), true)) {
            return true;
        }
        $name = strtolower((string) ($device['name'] ?? ''));
        foreach ((array) ($scope['names'] ?? []) as $word) {
            if ($name !== '' && trim((string) $word) !== '' && strpos($name, strtolower((string) $word)) !== false) {
                return true;
            }
        }
        return false;
    }

    /** Pack file from the gateway: plain JSON or gzip. */
    public static function DecodePack(string $body): ?array
    {
        if (strncmp($body, "\x1f\x8b", 2) === 0) {
            $body = (string) @gzdecode($body);
        }
        $pack = json_decode($body, true);
        return is_array($pack) && ($pack['type'] ?? '') === 'faultpack' ? $pack : null;
    }

    /** Installed packs from the answer of /rest/faultPacks: [['brand', 'lang', 'version', 'count'], …] (tolerant of the layout). */
    public static function PackList($answer): array
    {
        $list = [];
        $walk = static function ($node) use (&$walk, &$list): void {
            if (!is_array($node)) {
                return;
            }
            if (isset($node['brand'], $node['lang']) && is_string($node['brand']) && is_string($node['lang'])) {
                $list[] = [
                    'brand'   => strtolower($node['brand']),
                    'lang'    => strtolower($node['lang']),
                    'version' => is_scalar($node['version'] ?? null) ? (string) $node['version'] : '',
                    'count'   => is_numeric($node['count'] ?? null) ? (int) $node['count'] : 0
                ];
                return;
            }
            foreach ($node as $child) {
                $walk($child);
            }
        };
        $walk($answer);
        return $list;
    }

    /** Language to use: the Symcon language, then English, then any pack of the brand. */
    public static function ChoosePack(array $packs, string $brand, string $language): ?array
    {
        $brand = strtolower($brand);
        $ofBrand = array_values(array_filter($packs, static function (array $pack) use ($brand): bool {
            return $pack['brand'] === $brand;
        }));
        foreach ([$language, 'en'] as $lang) {
            foreach ($ofBrand as $pack) {
                if ($pack['lang'] === $lang) {
                    return $pack;
                }
            }
        }
        return $ofBrand[0] ?? null;
    }

    /** HTML table of the newest entries for the visualization (no JavaScript, own class prefix). Rows: ['cells' => texts, 'open' => bool]. */
    public static function Html(array $rows, array $headers, string $empty): string
    {
        $style = '<style>.emsesp-faults{width:100%;border-collapse:collapse}'
            . '.emsesp-faults th,.emsesp-faults td{text-align:left;padding:4px 8px;border-bottom:1px solid rgba(128,128,128,.3);vertical-align:top}'
            . '.emsesp-faults th{font-weight:600}.emsesp-faults .open td{background:rgba(220,60,50,.2)}</style>';
        if ($rows === []) {
            return $style . '<div class="emsesp-faults">' . htmlspecialchars($empty) . '</div>';
        }
        $line = static function (string $tag, array $cells): string {
            return implode('', array_map(static function ($cell) use ($tag): string {
                return '<' . $tag . '>' . htmlspecialchars((string) $cell) . '</' . $tag . '>';
            }, $cells));
        };
        $html = $style . '<table class="emsesp-faults"><tr>' . $line('th', $headers) . '</tr>';
        foreach (array_slice($rows, 0, self::HTML_MAX) as $row) {
            $html .= ($row['open'] ? '<tr class="open">' : '<tr>') . $line('td', $row['cells']) . '</tr>';
        }
        return $html . '</table>';
    }
}
