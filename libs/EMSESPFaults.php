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

    /** "A11 (1183)", "-- (5192)", "H07". */
    public static function CodeText(array $fault): string
    {
        return $fault['number'] === null ? $fault['code'] : $fault['code'] . ' (' . $fault['number'] . ')';
    }

    /**
     * Looks a fault up in a pack. $device = ['brand' => …, 'product' => int|null, 'name' => …],
     * $boilerBrand = brand of the boiler/heat pump (for devices without brand, e.g. a controller).
     * Returns ['title', 'cause', 'remedy', 'class', 'severity'] or null ("not in the database").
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

    /** HTML table of the newest entries for the visualization (no JavaScript, own class prefix). */
    public static function Html(array $log, array $headers, string $empty): string
    {
        $style = '<style>.emsesp-faults{width:100%;border-collapse:collapse}'
            . '.emsesp-faults th,.emsesp-faults td{text-align:left;padding:4px 8px;border-bottom:1px solid rgba(128,128,128,.3);vertical-align:top}'
            . '.emsesp-faults th{font-weight:600}</style>';
        if ($log === []) {
            return $style . '<div class="emsesp-faults">' . htmlspecialchars($empty) . '</div>';
        }
        $html = $style . '<table class="emsesp-faults"><tr>';
        foreach ($headers as $header) {
            $html .= '<th>' . htmlspecialchars($header) . '</th>';
        }
        $html .= '</tr>';
        foreach (array_slice($log, 0, self::HTML_MAX) as $entry) {
            $html .= '<tr><td>' . htmlspecialchars(date('d.m. H:i', (int) $entry['time'])) . '</td>'
                . '<td>' . htmlspecialchars((string) $entry['device']) . '</td>'
                . '<td>' . htmlspecialchars(self::CodeText($entry)) . '</td>'
                . '<td>' . htmlspecialchars((string) $entry['period']) . '</td>'
                . '<td>' . htmlspecialchars((string) ($entry['title'] ?? '')) . '</td></tr>';
        }
        return $html . '</table>';
    }
}
