<?php

declare(strict_types=1);

/*
 * Simulation of the EMS-ESP module without Symcon: php tests/sim.php [-v]
 * Uses real messages of a Buderus WLW186i with BC400 and mixer (EMS-ESP 3.10.0-dev.32, December 2026)
 * and /entities answers built from the entity list of the same system.
 */

require __DIR__ . '/SymconStubs.php';

$dir = dirname(__DIR__) . '/EMSESP';
Stub::$echoDebug = in_array('-v', $argv, true);
Stub::LoadLocale($dir);
Stub::LoadModule($dir);

/** Test variant: the API answers come from tests/data instead of the network. */
class EMSESPTest extends EMSESP
{
    public static array $api = [];      // path => [code, body]
    public static array $requests = [];

    protected function HttpGet(string $url, string $key): array
    {
        self::$requests[] = [$url, $key];
        $path = (string) parse_url($url, PHP_URL_PATH);
        return self::$api[$path] ?? [404, '{"message":"unknown"}'];
    }

    public function TestBuffer(string $name, string $value): void
    {
        $this->SetBuffer($name, $value);
    }

    public function TestGetBuffer(string $name): string
    {
        return $this->GetBuffer($name);
    }
}

$failed = 0;
$passed = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $failed, $passed;
    if ($ok) {
        $passed++;
        return;
    }
    $failed++;
    echo "FEHLER: $what" . ($detail !== '' ? " ($detail)" : '') . PHP_EOL;
}
function vid(int $inst, string $ident): int
{
    foreach (Stub::$objects as $id => $o) {
        if ($o['type'] === 'variable' && $o['parent'] === $inst && ($o['ident'] ?? '') === $ident) {
            return $id;
        }
    }
    return 0;
}
function val(int $inst, string $ident)
{
    $id = vid($inst, $ident);
    return $id ? Stub::$objects[$id]['value'] : '(fehlt)';
}
function receive(int $inst, string $topic, $payload, bool $retain = false): void
{
    Stub::$instances[$inst]->ReceiveData(json_encode([
        'DataID' => '{7F7632D9-FA40-4F38-8DEA-C83CD4325A32}', 'PacketType' => 3, 'QualityOfService' => 0,
        'Retain' => $retain, 'Topic' => $topic, 'Payload' => is_string($payload) ? $payload : json_encode($payload)
    ]));
}
function stefan(int $inst): void
{
    foreach (json_decode(file_get_contents(__DIR__ . '/data/mqtt_stefan.json'), true) as $m) {
        receive($inst, $m['Topic'], $m['Payload'], $m['Retain']);
    }
}
function form(int $inst): array
{
    $json = Stub::$instances[$inst]->GetConfigurationForm();
    $form = json_decode($json, true);
    if (!is_array($form)) {
        throw new Exception('Formular ist kein JSON');
    }
    return $form;
}
function findItem(array $items, string $name): ?array
{
    foreach ($items as $item) {
        if (($item['name'] ?? '') === $name) {
            return $item;
        }
        if (isset($item['items']) && ($found = findItem($item['items'], $name)) !== null) {
            return $found;
        }
    }
    return null;
}
function panels(array $form): array
{
    $captions = [];
    foreach ($form['elements'] as $item) {
        if (($item['type'] ?? '') === 'ExpansionPanel' && isset($item['items'][0]['name']) && strncmp($item['items'][0]['name'], 'Values', 6) === 0) {
            $captions[$item['items'][0]['name']] = $item['caption'];
        }
    }
    return $captions;
}
function rows(array $form, string $list): array
{
    $item = findItem($form['elements'], $list);
    return $item['values'] ?? [];
}
function row(array $form, string $list, string $key): ?array
{
    foreach (rows($form, $list) as $r) {
        if ($r['Key'] === $key) {
            return $r;
        }
    }
    return null;
}
function setProp(int $inst, string $name, $value): void
{
    IPS_SetProperty($inst, $name, $value);
    IPS_ApplyChanges($inst);
}
function select(int $inst, string $area, array $keys): void
{
    $rows = [];
    foreach ($keys as $key => $show) {
        $rows[] = ['Show' => $show, 'Key' => $key];
    }
    setProp($inst, 'Values' . $area, json_encode($rows));
}
function logs(string $needle): int
{
    return count(array_filter(Stub::$log, fn($l) => str_contains($l, '[LOG') && str_contains($l, $needle)));
}
function sent(int $inst): array
{
    $out = [];
    foreach (Stub::$instances[$inst]->sentToParent as $json) {
        $out[] = json_decode($json, true);
    }
    return $out;
}
/** Every input field in a form: caption at most 38 characters (Symcon 9.1). */
function longCaptions(array $node): array
{
    $inputs = ['ValidationTextBox', 'PasswordTextBox', 'NumberSpinner', 'Select', 'SelectVariable', 'SelectInstance', 'SelectObject'];
    $bad = [];
    if (isset($node['type']) && in_array($node['type'], $inputs, true) && mb_strlen((string) ($node['caption'] ?? '')) > 38) {
        $bad[] = $node['caption'];
    }
    foreach ($node as $value) {
        if (is_array($value)) {
            $bad = array_merge($bad, longCaptions($value));
        }
    }
    return $bad;
}

$data = __DIR__ . '/data';
EMSESPTest::$api = [
    '/api/boiler/entities'     => [200, file_get_contents("$data/entities_boiler.json")],
    '/api/thermostat/entities' => [200, file_get_contents("$data/entities_thermostat.json")],
    '/api/mixer/entities'      => [200, file_get_contents("$data/entities_mixer.json")],
    // Sensors as EMS-ESP 3.10 describes them (TemperatureSensor/AnalogSensor::get_value_json)
    '/api/temperaturesensor/entities' => [200, json_encode(['gateway_temperature' => ['id' => '28_2A14_4932_2603', 'name' => 'gateway_temperature', 'fullname' => 'gateway_temperature', 'value' => 30.8, 'type' => 'number', 'uom' => '°C', 'readable' => true, 'writeable' => false, 'visible' => true, 'is_system' => true]])],
    '/api/analogsensor/entities' => [200, json_encode([
        'core_voltage'   => ['name' => 'core_voltage', 'fullname' => 'core_voltage', 'gpio' => 39, 'type' => 'number', 'value' => 3.37, 'readable' => true, 'writeable' => false, 'is_system' => true, 'offset' => 0, 'factor' => 0.00377136, 'uom' => 'V'],
        'supply_voltage' => ['name' => 'supply_voltage', 'fullname' => 'supply_voltage', 'gpio' => 36, 'type' => 'number', 'value' => 11.53, 'readable' => true, 'writeable' => false, 'is_system' => true, 'offset' => 0, 'factor' => 0.017, 'uom' => 'V'],
        'led'            => ['name' => 'led', 'fullname' => 'led', 'gpio' => 2, 'type' => 'number', 'value' => 0, 'readable' => true, 'writeable' => true, 'is_system' => false, 'min' => 0, 'max' => 1]
    ])],
    '/api/system/info'         => [200, json_encode(['system' => ['version' => '3.10.0-dev.32'], 'network' => ['network' => 'Ethernet', 'hostname' => 'ems-esp'], 'devices' => [
        ['type' => 'boiler', 'name' => 'XCU_THH/CS5800i, CS6800i, WLW176i, WLW186i', 'brand' => 'Buderus'],
        ['type' => 'thermostat', 'name' => 'BC400-HP/Rego 3000, UI800, Logamatic BC400', 'brand' => 'Buderus'],
        ['type' => 'mixer', 'name' => 'XCUMixer', 'brand' => 'Buderus'],
        ['type' => 'gateway', 'name' => 'MX400/MX400', 'brand' => 'Buderus']
    ]])]
];

// ------------------------------------------------------------------ 1. new instance without data
$id = Stub::CreateInstance('EMSESPTest');
$m = Stub::$instances[$id];
check('Status ohne Daten 102', Stub::$objects[$id]['status'] === 102, (string) Stub::$objects[$id]['status']);
check('Verbindung angelegt, aus', val($id, 'Connection') === false);
check('Watch-Timer läuft', $m->__timers()['Watch']['interval'] === 60000);
$f = form($id);
check('Infozeile ohne Daten', str_contains(findItem($f['elements'], 'Overview')['caption'], 'Noch keine Daten'), findItem($f['elements'], 'Overview')['caption']);
check('Verbindung aufgeklappt', findItem($f['elements'], 'ConnectionPanel')['expanded'] === true);
check('Keine Bereiche ohne Daten', panels($f) === []);
check('Versionszeile unten', str_contains(end($f['actions'])['caption'], 'EMS-ESP 1.0 (Build 4)'));
check('Kein Laden ohne Schlüssel', $m->__timers()['Load']['interval'] === 0);

// ------------------------------------------------------------------ 2. Stefan's messages arrive (without API key)
receive($id, 'ems-esp/status', 'online', true);
receive($id, 'ems-esp/info', ['event' => 'connected', 'version' => '3.10.0-dev.32', 'systemName' => 'EMS-ESP', 'hostname' => 'ems-esp', 'network' => 'ethernet', 'IPv4 address' => '192.168.0.105/255.255.255.0'], true);
stefan($id);
check('Außentemperatur', val($id, 'boiler_outdoortemp') === 8.7, var_export(val($id, 'boiler_outdoortemp'), true));
check('Vorlauf', val($id, 'boiler_curflowtemp') === 26.2);
check('Warmwasser', val($id, 'boiler_dhw_curtemp') === 49.1);
check('Leistungsaufnahme WP', val($id, 'boiler_hpcurrpower') === 2903.0);
check('Brennerleistung bei WP nicht angelegt', vid($id, 'boiler_curburnpow') === 0);
check('Sonst nichts angelegt', count(array_filter(Stub::$objects, fn($o) => $o['type'] === 'variable' && $o['parent'] === $id)) === 5);
check('Namen deutsch', IPS_GetName(vid($id, 'boiler_hpcurrpower')) === 'Leistungsaufnahme');
check('Verbindung an', val($id, 'Connection') === true);
check('Status 102', Stub::$objects[$id]['status'] === 102);
$f = form($id);
$overview = findItem($f['elements'], 'Overview')['caption'];
check('Infozeile mit Gerät, Betrieb, Leistung, außen', str_contains($overview, 'Verbunden') && str_contains($overview, 'Logatherm WLW186i-12 TP70')
    && str_contains($overview, 'Warmwasser') && str_contains($overview, '2,9 kW') && str_contains($overview, 'außen 8,7 °C') && str_contains($overview, 'Meldung vor'), $overview);
check('Ohne Schlüssel: Bereiche Wärmepumpe, Warmwasser, Sensoren', array_keys(panels($f)) === ['ValuesHeat', 'ValuesDhw', 'ValuesSensors'], implode(',', array_keys(panels($f))));
check('Titel Wärmepumpe', str_starts_with(panels($f)['ValuesHeat'], 'Wärmepumpe – 3 von 4 Werten angelegt'), panels($f)['ValuesHeat']);
check('Hinweis auf weitere Werte', str_contains(findItem($f['elements'], 'ValuesInfo')['caption'], 'API-Schlüssel'), findItem($f['elements'], 'ValuesInfo')['caption']);
check('Sensoren mit lesbarem Namen', row($f, 'ValuesSensors', 'temperaturesensor.28_2A14_4932_2603')['Name'] === 'Temperatur Gateway', row($f, 'ValuesSensors', 'temperaturesensor.28_2A14_4932_2603')['Name']);
check('Eigener Sensorname bleibt', (function () {
    $other = Stub::CreateInstance('EMSESPTest');
    receive($other, 'ems-esp/analogsensor_data', ['33' => ['name' => 'Ruecklauf_Pool', 'value' => 1.5]]);
    return row(form($other), 'ValuesSensors', 'analogsensor.33')['Name'] === 'Ruecklauf_Pool';
})());
check('Adresse automatisch', str_contains(findItem($f['elements'], 'HostInfo')['caption'], '192.168.0.105'));
check('Systembereich', str_contains(findItem($f['elements'], 'SystemPanel')['caption'], '3.10.0-dev.32'), findItem($f['elements'], 'SystemPanel')['caption']);
check('Keine langen Beschriftungen', longCaptions($f) === [], implode(' | ', longCaptions($f)));
check('Alle-Bereiche-Knöpfe da', findItem($f['elements'], 'AllAreas') !== null);
check('Ohne Daten keine Alle-Knöpfe', findItem(form(Stub::CreateInstance('EMSESPTest'))['elements'], 'AllAreas') === null);

// ------------------------------------------------------------------ 3. API key → names and lists
setProp($id, 'ApiKey', 'emsesp_0123456789abcdef0123456789abcdef01234567');
check('Laden geplant', $m->__timers()['Load']['interval'] === 5000);
Stub::FireTimer($id, 'Load');
check('Laden-Timer wieder aus', $m->__timers()['Load']['interval'] === 0);
check('Abfragen mit Bearer-Schlüssel', count(EMSESPTest::$requests) === 6 && EMSESPTest::$requests[0][1] === 'emsesp_0123456789abcdef0123456789abcdef01234567');
check('Adresse aus info', str_starts_with(EMSESPTest::$requests[0][0], 'http://192.168.0.105/api/'), EMSESPTest::$requests[0][0]);
$f = form($id);
check('Ergebnis geladen', str_contains(findItem($f['elements'], 'LoadResult')['caption'], 'geladen (boiler, thermostat, mixer)'), findItem($f['elements'], 'LoadResult')['caption']);
check('Bereiche mit Schlüssel', array_keys(panels($f)) === ['ValuesHeat', 'ValuesDhw', 'ValuesHc1', 'ValuesHc2', 'ValuesController', 'ValuesSensors'], implode(',', array_keys(panels($f))));
check('Mischer in Heizkreis 2', row($f, 'ValuesHc2', 'mixer.hc2.flowtemphc') !== null);
check('Warmwasser vom Regler im Bereich Warmwasser', row($f, 'ValuesDhw', 'thermostat.dhw.mode') !== null);
check('Befehle (reset) nicht angeboten', row($f, 'ValuesHeat', 'boiler.reset') === null);
check('Fehlende Werte nicht angeboten', row($f, 'ValuesHeat', 'boiler.hppowerlimit') === null);
check('Name aus EMS-ESP', row($f, 'ValuesHc1', 'thermostat.hc1.mode')['Name'] === 'HK1 Betriebsart');
check('Wert als Text', row($f, 'ValuesHc1', 'thermostat.hc1.mode')['Value'] === 'Manuell', row($f, 'ValuesHc1', 'thermostat.hc1.mode')['Value']);
check('Änderbar markiert', row($f, 'ValuesHc1', 'thermostat.hc1.mode')['Access'] === 'ja');
check('Basiswert bleibt angehakt', row($f, 'ValuesHeat', 'boiler.outdoortemp')['Show'] === true);
check('Name der Basis bleibt', IPS_GetName(vid($id, 'boiler_curflowtemp')) === 'Vorlauftemperatur');
check('Liste mit Auswahl-Ereignis (9.1)', str_contains(findItem($f['elements'], 'ValuesHc1')['onSelectionChanged'], "\$ValuesHc1['Key']"));
check('Gerätenamen im Systembereich', str_contains(findItem($f['elements'], 'SystemInfo')['caption'], 'Buderus XCUMixer'));
check('Keine langen Beschriftungen (mit Listen)', longCaptions($f) === []);
check('Fenster neu geladen', $m->reloads > 0);
check('Mit Namen kein Hinweis auf API-Schlüssel', !str_contains(findItem($f['elements'], 'ValuesInfo')['caption'], 'API-Schlüssel'), findItem($f['elements'], 'ValuesInfo')['caption']);
check('Spannung mit Einheit V', row($f, 'ValuesSensors', 'analogsensor.36')['Value'] === '11,53 V', (string) row($f, 'ValuesSensors', 'analogsensor.36')['Value']);
check('Versorgungsspannung lesbar', row($f, 'ValuesSensors', 'analogsensor.36')['Name'] === 'Versorgungsspannung Gateway');
select($id, 'Sensors', ['analogsensor.36' => true, 'analogsensor.02' => true]);
check('Spannung als Zahl mit V', val($id, 'analogsensor_36') === 11.53 && (Stub::$objects[vid($id, 'analogsensor_36')]['profile']['SUFFIX'] ?? '') === ' V');
check('LED als Ein/Aus', val($id, 'analogsensor_02') === false, var_export(val($id, 'analogsensor_02'), true));
select($id, 'Sensors', ['analogsensor.36' => false, 'analogsensor.02' => false]);

// ------------------------------------------------------------------ 4. select values (read only)
select($id, 'Hc1', ['thermostat.hc1.mode' => true, 'thermostat.hc1.seltemp' => true, 'thermostat.hc1.switchtime' => true]);
select($id, 'Heat', ['boiler.outdoortemp' => true, 'boiler.curflowtemp' => true, 'boiler.hpcurrpower' => true, 'boiler.hpactivity' => true, 'boiler.heatingactive' => true, 'boiler.heatingactivated' => true, 'boiler.hptc1' => true, 'boiler.nrgconstotal' => true]);
check('Betriebsart als Zahl 1', val($id, 'thermostat_hc1_mode') === 1, var_export(val($id, 'thermostat_hc1_mode'), true));
check('Betriebsart ohne Aktion', Stub::$objects[vid($id, 'thermostat_hc1_mode')]['action'] === 0);
check('Betriebsart als Text-Intervalle', isset(Stub::$objects[vid($id, 'thermostat_hc1_mode')]['profile']['INTERVALS']));
check('Kompressoraktivität 3 (Warmwasser)', val($id, 'boiler_hpactivity') === 3);
check('Heizen aktiv aus (Text „aus“)', val($id, 'boiler_heatingactive') === false);
check('Heizbetrieb aktiviert an (Text „an“)', val($id, 'boiler_heatingactivated') === true);
check('Wärmeträgervorlauf', val($id, 'boiler_hptc1') === 61.4);
check('Schaltzeit auf Deutsch', val($id, 'thermostat_hc1_switchtime') === 'So 08:00 Uhr Komfort, 23:00 Uhr Eco', (string) val($id, 'thermostat_hc1_switchtime'));
check('Schaltzeit in der Liste auf Deutsch', row(form($id), 'ValuesHc1', 'thermostat.hc1.switchtime')['Value'] === 'So 08:00 Uhr Komfort, 23:00 Uhr Eco');
receive($id, 'ems-esp/thermostat_data', ['hc1' => ['switchtime' => 'we 05:30c 07:00e 16:00c 22:00e 23:00o']]);
check('Kurzform ausgeschrieben', val($id, 'thermostat_hc1_switchtime') === 'Mi 05:30 Uhr Komfort, 07:00 Uhr Eco, 16:00 Uhr Komfort, 22:00 Uhr Eco, 23:00 Uhr aus', (string) val($id, 'thermostat_hc1_switchtime'));
receive($id, 'ems-esp/thermostat_data', ['hc1' => ['switchtime' => 'mo 06:00 21.5, 22:00 eco+']]);
check('Temperatur und Eco+', val($id, 'thermostat_hc1_switchtime') === 'Mo 06:00 Uhr 21.5, 22:00 Uhr Eco+', (string) val($id, 'thermostat_hc1_switchtime'));
receive($id, 'ems-esp/thermostat_data', ['hc1' => ['switchtime' => 'fr not_set']]);
check('Nicht gesetzt', val($id, 'thermostat_hc1_switchtime') === 'Fr nicht gesetzt');
receive($id, 'ems-esp/thermostat_data', ['hc1' => ['switchtime' => '00 mo 06:00 on']]);
check('Älteres Format mit Nummer', val($id, 'thermostat_hc1_switchtime') === '00 Mo 06:00 Uhr an');
receive($id, 'ems-esp/thermostat_data', ['hc1' => ['switchtime' => 'su 08:00 boost']]);
check('Unbekanntes bleibt', val($id, 'thermostat_hc1_switchtime') === 'So 08:00 Uhr boost');
check('Solltemperatur 20', val($id, 'thermostat_hc1_seltemp') === 20.0);
check('Solltemperatur ohne Schieberegler', (Stub::$objects[vid($id, 'thermostat_hc1_seltemp')]['profile']['SUFFIX'] ?? '') === ' °C');
check('Zähler mit kWh', (Stub::$objects[vid($id, 'boiler_nrgconstotal')]['profile']['SUFFIX'] ?? '') === ' kWh');
check('Abwahl der Basis entfernt Variable', (function () use ($id) {
    select($id, 'Dhw', ['boiler.dhw.curtemp' => false]);
    return vid($id, 'boiler_dhw_curtemp') === 0;
})());
Stub::$archived[vid($id, 'boiler_hptc1')] = true;
select($id, 'Heat', ['boiler.outdoortemp' => true, 'boiler.curflowtemp' => false, 'boiler.hptc1' => false]);
check('Archivierte Variable bleibt', vid($id, 'boiler_hptc1') !== 0);
check('Andere abgewählt entfernt', vid($id, 'boiler_hpactivity') === 0 && vid($id, 'boiler_curflowtemp') === 0);
$f = form($id);
check('Archiv-Spalte', row($f, 'ValuesHeat', 'boiler.hptc1')['Archive'] === 'archiviert – bleibt erhalten');
select($id, 'Heat', ['boiler.outdoortemp' => true, 'boiler.hpactivity' => true, 'boiler.heatingactivated' => true, 'boiler.hpcurrpower' => true]);

// ------------------------------------------------------------------ 5. buttons and details (9.1)
IPS_RequestAction($id, 'Select', 'Hc1|all');
$fields = $m->__formFields();
$hc1 = json_decode($fields['ValuesHc1']['values'] ?? '[]', true);
check('Alle in Heizkreis 1', $hc1 !== [] && count(array_filter($hc1, fn($r) => $r['Show'])) === count($hc1));
IPS_RequestAction($id, 'Select', '*|basic');
$fields = $m->__formFields();
$heat = json_decode($fields['ValuesHeat']['values'], true);
check('Grundauswahl Wärmepumpe', array_column(array_filter($heat, fn($r) => $r['Show']), 'Key') === ['boiler.outdoortemp', 'boiler.curflowtemp', 'boiler.hpcurrpower'], implode(',', array_column(array_filter($heat, fn($r) => $r['Show']), 'Key')));
check('Grundauswahl Heizkreis 1 leer', count(array_filter(json_decode($fields['ValuesHc1']['values'], true), fn($r) => $r['Show'])) === 0);
IPS_RequestAction($id, 'Details', 'thermostat.hc1.mode');
$details = $m->__formFields()['DetailsHc1']['caption'] ?? '';
check('Details zum Wert', str_contains($details, 'thermostat/hc1/mode') && str_contains($details, 'aus, Manuell, auto') && str_contains($details, 'änderbar'), $details);
IPS_RequestAction($id, 'Details', 'boiler.nrgconstotal');
check('Details Zähler', str_contains($m->__formFields()['DetailsHeat']['caption'], 'number (kWh)'), $m->__formFields()['DetailsHeat']['caption']);

// ------------------------------------------------------------------ 6. control
$threw = '';
try {
    IPS_RequestAction($id, 'thermostat_hc1_mode', 2); // without approval the variable has no action
} catch (Exception $e) {
    $threw = $e->getMessage();
}
check('Ohne Freigabe abgelehnt', str_contains($threw, 'nicht freigegeben'), $threw);
setProp($id, 'AllowControl', true);
check('Betriebsart mit Aktion', Stub::$objects[vid($id, 'thermostat_hc1_mode')]['action'] === $id);
check('Betriebsart als Aufzählung', (Stub::$objects[vid($id, 'thermostat_hc1_mode')]['profile']['PRESENTATION'] ?? '') === VARIABLE_PRESENTATION_ENUMERATION);
check('Solltemperatur als Schieberegler 0–30', (Stub::$objects[vid($id, 'thermostat_hc1_seltemp')]['profile']['MAX'] ?? 0) === 30.0);
check('Schalter für Heizbetrieb', (Stub::$objects[vid($id, 'boiler_heatingactivated')]['profile']['PRESENTATION'] ?? '') === VARIABLE_PRESENTATION_SWITCH);
check('Nur-Lese-Wert ohne Aktion', Stub::$objects[vid($id, 'boiler_hpactivity')]['action'] === 0);
check('Name bleibt bei neuer Darstellung', IPS_GetName(vid($id, 'thermostat_hc1_mode')) === 'HK1 Betriebsart');
IPS_SetName(vid($id, 'thermostat_hc1_seltemp'), 'Wohnzimmer Soll');
setProp($id, 'AllowControl', true);

$m->sentToParent = [];
RequestAction(vid($id, 'thermostat_hc1_mode'), 2);
$out = sent($id);
check('Befehl Betriebsart', count($out) === 1 && $out[0]['Topic'] === 'ems-esp/thermostat/hc1/mode' && $out[0]['Payload'] === '2' && $out[0]['Retain'] === false, json_encode($out));
check('Variable wartet auf Bestätigung', val($id, 'thermostat_hc1_mode') === 1);
check('Prüf-Timer an', $m->__timers()['Verify']['interval'] === 10000);
receive($id, 'ems-esp/thermostat_data', ['hc1' => ['mode' => 'auto', 'seltemp' => 20]]);
check('Bestätigt: auto = 2', val($id, 'thermostat_hc1_mode') === 2);
check('Prüf-Timer aus', $m->__timers()['Verify']['interval'] === 0);

RequestAction(vid($id, 'thermostat_hc1_seltemp'), 21.5);
check('Befehl Solltemperatur', end($m->sentToParent) !== false && json_decode(end($m->sentToParent), true)['Payload'] === '21.5');
RequestAction(vid($id, 'boiler_heatingactivated'), false);
check('Befehl Ein/Aus als 0', json_decode(end($m->sentToParent), true)['Payload'] === '0' && json_decode(end($m->sentToParent), true)['Topic'] === 'ems-esp/boiler/heatingactivated');
$threw = '';
try {
    RequestAction(vid($id, 'thermostat_hc1_seltemp'), 35);
} catch (Exception $e) {
    $threw = $e->getMessage();
}
check('Außerhalb des Bereichs abgelehnt', str_contains($threw, 'zwischen 0 und 30'), $threw);

// not confirmed → warning after 90 s
$pending = json_decode($m->TestGetBuffer('Pending'), true);
foreach ($pending as &$p) {
    $p['time'] -= 100;
}
unset($p);
$m->TestBuffer('Pending', json_encode($pending));
receive($id, 'ems-esp/boiler_data', ['heatingactivated' => 'aus']);
Stub::FireTimer($id, 'Verify');
check('Bestätigter Befehl ohne Warnung', logs('heatingactivated') === 0 && logs('Heizbetrieb aktiviert') === 0);
check('Warnung: Soll nicht übernommen', logs('„Wohnzimmer Soll“ nicht übernommen: gesendet 21,5 °C, gemeldet 20,0 °C') === 1, implode("\n", array_slice(Stub::$log, -5)));

// rate limit
$m->TestBuffer('WriteTimes', json_encode(array_fill(0, 10, time())));
$threw = '';
try {
    RequestAction(vid($id, 'thermostat_hc1_mode'), 1);
} catch (Exception $e) {
    $threw = $e->getMessage();
}
check('Schreibbremse 10/min', str_contains($threw, 'höchstens 10 pro Minute'), $threw);
$m->TestBuffer('WriteTimes', '[]');

// ------------------------------------------------------------------ 7. other formats of EMS-ESP
receive($id, 'ems-esp/thermostat_data_hc1', ['mode' => 1, 'seltemp' => 19.5]);
check('Format je Kreis + Enum als Zahl', val($id, 'thermostat_hc1_mode') === 1 && val($id, 'thermostat_hc1_seltemp') === 19.5);
receive($id, 'ems-esp/boiler_data', ['heatingactivated' => true, 'hpactivity' => 'Heizen']);
check('Bool als true', val($id, 'boiler_heatingactivated') === true);
receive($id, 'ems-esp/boiler_data', ['heatingactivated' => 0]);
check('Bool als 0', val($id, 'boiler_heatingactivated') === false);
receive($id, 'ems-esp/boiler_data', ['heatingactivated' => 'ON']);
check('Bool als ON', val($id, 'boiler_heatingactivated') === true);
receive($id, 'ems-esp/boiler_data', ['hpactivity' => 'gibtsnicht']);
check('Unbekannter Text ändert nichts', val($id, 'boiler_hpactivity') === 1);
receive($id, 'ems-esp/thermostat/hc1/mode', '2');
check('Eigene Befehle werden ignoriert', val($id, 'thermostat_hc1_mode') === 1);
receive($id, 'andere/boiler_data', ['outdoortemp' => 99]);
check('Fremdes Basis-Topic ignoriert', val($id, 'boiler_outdoortemp') !== 99.0);

// ------------------------------------------------------------------ 8. offline, silence
Stub::$log = [];
receive($id, 'ems-esp/status', 'offline', true);
check('Offline: Status 202', Stub::$objects[$id]['status'] === 202);
check('Offline: Verbindung aus', val($id, 'Connection') === false);
check('Offline gemeldet', logs('[WARNING] Das EMS-ESP ist offline.') === 1);
check('Infozeile offline', str_contains(findItem(form($id)['elements'], 'Overview')['caption'], 'EMS-ESP offline seit'));
receive($id, 'ems-esp/status', 'online', true);
check('Wieder online', Stub::$objects[$id]['status'] === 102 && val($id, 'Connection') === true && logs('[NOTIFY] Das EMS-ESP ist wieder online.') === 1);
$m->TestBuffer('LastMessage', (string) (time() - 700));
Stub::FireTimer($id, 'Watch');
check('Stille: Status 203', Stub::$objects[$id]['status'] === 203 && logs('Seit 10 Minuten keine Meldungen') === 1);
check('Stille: Verbindung aus', val($id, 'Connection') === false);
receive($id, 'ems-esp/heartbeat', ['bus_status' => 'connected', 'writesskipped' => 2]);
check('Daten wieder da', Stub::$objects[$id]['status'] === 102 && logs('[NOTIFY] Das EMS-ESP sendet wieder Daten.') === 1);
check('Schreibschutz im Systembereich', str_contains(findItem(form($id)['elements'], 'SystemInfo')['caption'], 'Schreibschutz hat 2 Befehle'));
check('Busstatus übersetzt', str_contains(findItem(form($id)['elements'], 'SystemInfo')['caption'], 'EMS-Bus: verbunden'), findItem(form($id)['elements'], 'SystemInfo')['caption']);
Stub::$parentActive = false;
Stub::FireTimer($id, 'Watch');
check('MQTT-Server aus: 201', Stub::$objects[$id]['status'] === 201);
Stub::$parentActive = true;
Stub::FireTimer($id, 'Watch');

// ------------------------------------------------------------------ 9. API errors
EMSESPTest::$api['/api/boiler/entities'] = [401, '{"message":"authentication failed"}'];
check('Abgelehnter Schlüssel', EMSESP_LoadNames($id) === false && str_contains(findItem(form($id)['elements'], 'LoadResult')['caption'], 'abgelehnt'));
check('Alte Namen bleiben', row(form($id), 'ValuesHc1', 'thermostat.hc1.mode')['Name'] === 'HK1 Betriebsart');
EMSESPTest::$api['/api/boiler/entities'] = [0, ''];
check('Keine Antwort', EMSESP_LoadNames($id) === false && str_contains(findItem(form($id)['elements'], 'LoadResult')['caption'], 'antwortet nicht'));

// ------------------------------------------------------------------ 10. boiler instead of heat pump, empty topic
$b = Stub::CreateInstance('EMSESPTest');
receive($b, 'ems-esp/boiler_data', ['outdoortemp' => 3.5, 'curflowtemp' => 55.2, 'curburnpow' => 40, 'heatingactive' => 'on', 'tapwateractive' => 'off', 'dhw' => ['curtemp' => 48.0]]);
check('Kessel: Brennerleistung angelegt', val($b, 'boiler_curburnpow') === 40.0 && vid($b, 'boiler_hpcurrpower') === 0);
$ov = findItem(form($b)['elements'], 'Overview')['caption'];
check('Kessel: Infozeile', str_contains($ov, 'Kessel') && str_contains($ov, 'heizt') && str_contains($ov, 'Brenner 40 %'), $ov);
check('Kessel: Bereichstitel', str_starts_with(panels(form($b))['ValuesHeat'], 'Kessel'));
receive($b, 'ems-esp/boiler_data', ['errorcode' => '-H(212)']);
check('Störung in der Infozeile', str_contains(findItem(form($b)['elements'], 'Overview')['caption'], 'Störung -H(212)'));
setProp($b, 'BaseTopic', '');
check('Leeres Basis-Topic: 104', Stub::$objects[$b]['status'] === 104);

// ------------------------------------------------------------------ 11. no retained info message (Stefan's system): version from the API
EMSESPTest::$api['/api/boiler/entities'] = [200, file_get_contents("$data/entities_boiler.json")];
$n = Stub::CreateInstance('EMSESPTest');
stefan($n);
setProp($n, 'Host', '192.168.0.105');
setProp($n, 'ApiKey', 'emsesp_0123456789abcdef0123456789abcdef01234567');
Stub::FireTimer($n, 'Load');
$caption = findItem(form($n)['elements'], 'SystemPanel')['caption'];
check('Ohne info: Version aus der API', str_contains($caption, '3.10.0-dev.32'), $caption . ' / ' . findItem(form($n)['elements'], 'LoadResult')['caption']);

// ------------------------------------------------------------------ 12. volts without API, names again after a module update
$v = Stub::CreateInstance('EMSESPTest');
stefan($v);
check('Spannung ohne API mit V', row(form($v), 'ValuesSensors', 'analogsensor.39')['Value'] === '3,37 V', (string) row(form($v), 'ValuesSensors', 'analogsensor.39')['Value']);
setProp($v, 'Host', '192.168.0.105');
setProp($v, 'ApiKey', 'emsesp_0123456789abcdef0123456789abcdef01234567');
Stub::FireTimer($v, 'Load');
Stub::FireTimer($v, 'Watch');
check('Kein erneutes Laden ohne Grund', Stub::$instances[$v]->__timers()['Load']['interval'] === 0);
Stub::$instances[$v]->__setAttr('LoadSignature', 'Build 3');
Stub::FireTimer($v, 'Watch');
check('Nach Update Namen neu laden', Stub::$instances[$v]->__timers()['Load']['interval'] === 5000);

// ------------------------------------------------------------------ 13. translations
check('Keine fehlenden Übersetzungen', Stub::$missingTranslations === [], implode(' | ', array_keys(Stub::$missingTranslations)));

echo "$passed Prüfungen bestanden, $failed fehlgeschlagen" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
