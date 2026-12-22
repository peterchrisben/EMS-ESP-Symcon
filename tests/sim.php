<?php

declare(strict_types=1);

/*
 * Simulation of the EMS-ESP modules (gateway, configurator, areas) without Symcon: php tests/sim.php [-v]
 * Uses real messages of a Buderus WLW186i with BC400 and mixer (EMS-ESP 3.10.0-dev.32, December 2026)
 * and /entities answers built from the entity list of the same system.
 */

require __DIR__ . '/SymconStubs.php';

$root = dirname(__DIR__);
Stub::$echoDebug = in_array('-v', $argv, true);
$german = [];
foreach (['EMSESPGateway', 'EMSESPArea', 'EMSESPConfigurator'] as $module) {
    Stub::LoadLocale("$root/$module");
    $german += Stub::$translations;
    Stub::LoadModule("$root/$module");
}
Stub::$translations = $german;

/** Test variant: the API answers come from tests/data instead of the network. */
class EMSESPTest extends EMSESPGateway
{
    public static array $api = [];      // path => [code, body]
    public static array $requests = [];

    protected function HttpGet(string $url, string $key): array
    {
        self::$requests[] = [$url, $key];
        $path = (string) parse_url($url, PHP_URL_PATH);
        $answer = self::$api[$path] ?? [404, '{"message":"unknown"}'];
        return is_callable($answer) ? $answer($key) : $answer; // a function answers depending on key or token
    }

    public static array $posts = [];

    protected function HttpPost(string $url, string $json): array
    {
        self::$posts[] = [(string) parse_url($url, PHP_URL_PATH), $json];
        $answer = self::$api['POST ' . parse_url($url, PHP_URL_PATH)] ?? [404, ''];
        return is_callable($answer) ? $answer($json) : $answer;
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
/** Element or action of a form by name. */
function item(array $form, string $name): ?array
{
    return findItem($form['elements'], $name) ?? findItem($form['actions'] ?? [], $name);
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
/** Rows of the configurator: area caption => row. */
function configRows(int $configurator): array
{
    $rows = [];
    foreach (form($configurator)['actions'][1]['values'] ?? [] as $r) {
        $rows[$r['area']] = $r;
    }
    return $rows;
}
function rows(array $form, string $list): array
{
    $item = item($form, $list);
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
/** Ticks values in an area (property "Values" of the area instance). */
function select(int $area, array $keys): void
{
    $rows = [];
    foreach ($keys as $key => $show) {
        $rows[] = ['Show' => $show, 'Key' => $key];
    }
    setProp($area, 'Values', json_encode($rows));
}
function area(int $gateway, string $area): int
{
    return Stub::CreateInstance('EMSESPArea', ['Area' => $area], 0, $gateway);
}
function vars(int $inst): array
{
    return array_values(array_map(fn($o) => $o['ident'], array_filter(Stub::$objects, fn($o) => $o['type'] === 'variable' && $o['parent'] === $inst)));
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

$key = 'emsesp_0123456789abcdef0123456789abcdef01234567';

// ------------------------------------------------------------------ 1. new gateway without data
$gw = Stub::CreateInstance('EMSESPTest');
$m = Stub::$instances[$gw];
check('Status ohne Daten 102', Stub::$objects[$gw]['status'] === 102, (string) Stub::$objects[$gw]['status']);
check('Verbindung angelegt, aus', val($gw, 'Connection') === false);
check('Watch-Timer läuft', $m->__timers()['Watch']['interval'] === 60000);
$f = form($gw);
check('Infozeile ohne Daten', str_contains(item($f, 'Overview')['caption'], 'Noch keine Daten'), item($f, 'Overview')['caption']);
check('Verbindung aufgeklappt', item($f, 'ConnectionPanel')['expanded'] === true);
check('Ohne Daten keine Bereichsliste', item($f, 'Areas') === null);
check('Hinweis ohne Daten', str_contains(item($f, 'AreasInfo')['caption'], 'sobald das EMS-ESP Daten sendet'));
check('Versionszeile unten', str_contains(end($f['actions'])['caption'], 'EMS-ESP 1.1 (Build 16)'), end($f['actions'])['caption']);
check('Kein Laden ohne Schlüssel', $m->__timers()['Load']['interval'] === 0);
check('Knopf „Konfigurator anlegen“ sichtbar', item($f, 'CreateConfigurator')['visible'] === true && str_contains(item($f, 'CreateConfigurator')['confirm'] ?? '', 'EMS-ESP Konfigurator'));
check('Ohne Konfigurator kein Öffnen-Knopf', item($f, 'OpenConfigurator') === null);
$cfg = Stub::CreateInstance('EMSESPConfigurator', [], 0, $gw);
check('Mit Konfigurator: Öffnen statt Anlegen', item(form($gw), 'CreateConfigurator')['visible'] === false && item(form($gw), 'OpenConfigurator')['objectID'] === $cfg);
check('Konfigurator ohne Daten: Hinweis', str_contains(form($cfg)['actions'][0]['caption'], 'noch keine Daten'), form($cfg)['actions'][0]['caption']);

// ------------------------------------------------------------------ 2. Stefan's messages arrive (without API key)
receive($gw, 'ems-esp/status', 'online', true);
receive($gw, 'ems-esp/info', ['event' => 'connected', 'version' => '3.10.0-dev.32', 'systemName' => 'EMS-ESP', 'hostname' => 'ems-esp', 'network' => 'ethernet', 'IPv4 address' => '192.168.0.105/255.255.255.0'], true);
stefan($gw);
check('Gateway: Grundauswahl der Zentrale', vars($gw) === ['Connection', 'Status', 'LastFault', 'Maintenance'], implode(',', vars($gw)));
check('Verbindung an', val($gw, 'Connection') === true);
$f = form($gw);
$overview = item($f, 'Overview')['caption'];
check('Infozeile mit Gerät, Betrieb, Leistung, außen', str_contains($overview, 'Verbunden') && str_contains($overview, 'Logatherm WLW186i-12 TP70')
    && str_contains($overview, 'Warmwasser') && str_contains($overview, '2,9 kW') && str_contains($overview, 'außen 8,7 °C') && str_contains($overview, 'Meldung vor'), $overview);
check('Bereichsliste ohne Schlüssel', array_column(rows($f, 'Areas'), 'Area') === ['Wärmepumpe', 'Warmwasser', 'Sensoren des Gateways'], implode(',', array_column(rows($f, 'Areas'), 'Area')));
check('Noch keine Bereichs-Instanz', rows($f, 'Areas')[0]['Instance'] === '– noch keiner');
check('Hinweis auf API-Schlüssel', str_contains(item($f, 'AreasInfo')['caption'], 'API-Schlüssel'));
check('Adresse automatisch', str_contains(item($f, 'HostInfo')['caption'], '192.168.0.105'));
check('Systembereich', str_contains(item($f, 'SystemPanel')['caption'], '3.10.0-dev.32'), item($f, 'SystemPanel')['caption']);
check('Keine langen Beschriftungen (Gateway)', longCaptions($f) === [], implode(' | ', longCaptions($f)));
check('Keine alten Variablen gemeldet', item($f, 'OldVariables') === null);

$rowsCfg = configRows($cfg);
check('Konfigurator: Bereiche', array_keys($rowsCfg) === ['Wärmepumpe', 'Warmwasser', 'Sensoren des Gateways'], implode(',', array_keys($rowsCfg)));
check('Konfigurator: Anlegen mit Bereich und Name, ohne Ort-Vorschlag', ($rowsCfg['Wärmepumpe']['create'] ?? null) === ['moduleID' => '{EDF8C266-A6E2-4144-94D2-E099CAABADF3}', 'configuration' => ['Area' => 'Heat'], 'name' => 'Wärmepumpe'], json_encode($rowsCfg['Wärmepumpe'] ?? null));
check('Konfigurator: noch nicht angelegt', $rowsCfg['Wärmepumpe']['instanceID'] === 0);

$heat = area($gw, 'Heat');
check('Bereich Status 102', Stub::$objects[$heat]['status'] === 102);
check('Wärmepumpe: Grundwerte', vars($heat) === ['boiler_outdoortemp', 'boiler_curflowtemp', 'boiler_hpcurrpower'], implode(',', vars($heat)));
check('Außentemperatur', val($heat, 'boiler_outdoortemp') === 8.7, var_export(val($heat, 'boiler_outdoortemp'), true));
check('Leistungsaufnahme WP', val($heat, 'boiler_hpcurrpower') === 2903.0);
check('Namen deutsch', IPS_GetName(vid($heat, 'boiler_hpcurrpower')) === 'Leistungsaufnahme');
$dhw = area($gw, 'Dhw');
check('Warmwasser: Grundwert', vars($dhw) === ['boiler_dhw_curtemp'] && val($dhw, 'boiler_dhw_curtemp') === 49.1);
receive($gw, 'ems-esp/boiler_data', ['outdoortemp' => 9.1, 'dhw' => ['curtemp' => 49.5]]);
check('Neue Werte kommen im Bereich an', val($heat, 'boiler_outdoortemp') === 9.1 && val($dhw, 'boiler_dhw_curtemp') === 49.5);
$sensors = area($gw, 'Sensors');
check('Sensoren ohne Grundauswahl', vars($sensors) === []);
$f = form($sensors);
check('Sensor mit lesbarem Namen', row($f, 'Values', 'temperaturesensor.28_2A14_4932_2603')['Name'] === 'Temperatur Gateway');
check('Spannung ohne API mit V', row($f, 'Values', 'analogsensor.39')['Value'] === '3,37 V', (string) row($f, 'Values', 'analogsensor.39')['Value']);
check('Hinweis Bereich ohne Schlüssel', str_contains(item($f, 'ValuesInfo')['caption'], 'Ohne API-Schlüssel'));
check('Keine langen Beschriftungen (Bereich)', longCaptions($f) === [], implode(' | ', longCaptions($f)));
check('Bereich: Versionszeile', str_contains(end($f['actions'])['caption'], 'EMS-ESP 1.1'));
$rowsCfg = configRows($cfg);
check('Konfigurator erkennt angelegte Bereiche', $rowsCfg['Wärmepumpe']['instanceID'] === $heat && $rowsCfg['Warmwasser']['instanceID'] === $dhw);
$f = form($gw);
check('Gateway zeigt Bereichs-Instanz und Anzahl', rows($f, 'Areas')[0]['Instance'] === sprintf('EMSESPArea (%d)', $heat) && rows($f, 'Areas')[0]['Created'] === '3', json_encode(rows($f, 'Areas')[0]));
$other = Stub::CreateInstance('EMSESPTest');
receive($other, 'ems-esp/analogsensor_data', ['33' => ['name' => 'Ruecklauf_Pool', 'value' => 1.5]]);
check('Eigener Sensorname bleibt', row(form(area($other, 'Sensors')), 'Values', 'analogsensor.33')['Name'] === 'Ruecklauf_Pool');
check('Andere Gateways stören nicht', configRows($cfg)['Wärmepumpe']['instanceID'] === $heat);

// ------------------------------------------------------------------ 3. API key → names and lists
setProp($gw, 'ApiKey', $key);
check('Laden geplant', $m->__timers()['Load']['interval'] === 5000);
Stub::FireTimer($gw, 'Load');
check('Laden-Timer wieder aus', $m->__timers()['Load']['interval'] === 0);
$apiCalls = array_values(array_filter(EMSESPTest::$requests, fn($r) => str_contains($r[0], '/api/')));
check('Abfragen mit Bearer-Schlüssel', count($apiCalls) === 6 && $apiCalls[0][1] === $key, json_encode(array_column(EMSESPTest::$requests, 0)));
check('Adresse aus info', str_starts_with($apiCalls[0][0], 'http://192.168.0.105/api/'), $apiCalls[0][0]);
check('Fehlercode-Pakete abgefragt', in_array('http://192.168.0.105/rest/faultPacks', array_column(EMSESPTest::$requests, 0), true));
$f = form($gw);
check('Ergebnis geladen', str_contains(item($f, 'LoadResult')['caption'], 'geladen (boiler, thermostat, mixer)'), item($f, 'LoadResult')['caption']);
check('Bereiche mit Schlüssel', array_column(rows($f, 'Areas'), 'Area') === ['Wärmepumpe', 'Warmwasser', 'Heizkreis 1', 'Heizkreis 2', 'Regler', 'Sensoren des Gateways'], implode(',', array_column(rows($f, 'Areas'), 'Area')));
check('Gerätenamen im Systembereich', str_contains(item($f, 'SystemInfo')['caption'], 'Buderus XCUMixer'));
check('Konfigurator mit Heizkreisen', isset(configRows($cfg)['Heizkreis 1'], configRows($cfg)['Regler']));
check('Konfigurator: Anzahl änderbar', configRows($cfg)['Heizkreis 1']['writable'] > 10 && configRows($cfg)['Sensoren des Gateways']['writable'] === 0);
$hc1 = area($gw, 'Hc1');
$hc2 = area($gw, 'Hc2');
$f = form($hc1);
check('Heizkreis 1: Grundauswahl Raumtemperatur, Betriebsart, berechneter Vorlauf', vars($hc1) === ['thermostat_hc1_seltemp', 'thermostat_hc1_mode', 'thermostat_hc1_targetflowtemp'], implode(',', vars($hc1)));
check('Heizkreis 2 (Mischer): auch Vorlauf HK und Mischerposition', count(vars($hc2)) === 5 && in_array('mixer_hc2_valvestatus', vars($hc2), true), implode(',', vars($hc2)));
check('Name ohne „HK1 “', row($f, 'Values', 'thermostat.hc1.mode')['Name'] === 'Betriebsart', row($f, 'Values', 'thermostat.hc1.mode')['Name']);
check('Wert als Text', row($f, 'Values', 'thermostat.hc1.mode')['Value'] === 'Manuell', row($f, 'Values', 'thermostat.hc1.mode')['Value']);
check('Änderbar markiert', row($f, 'Values', 'thermostat.hc1.mode')['Access'] === 'ja');
check('Liste mit Auswahl-Ereignis (9.1)', str_contains(item($f, 'Values')['onSelectionChanged'], "\$Values['Key']"));
check('Infozeile Bereich', str_contains(item($f, 'Overview')['caption'], 'Heizkreis 1') && str_contains(item($f, 'Overview')['caption'], '3 von') && str_contains(item($f, 'Overview')['caption'], 'nur Anzeige'), item($f, 'Overview')['caption']);
$w = vars($dhw); sort($w);
check('Warmwasser nach dem Laden: Temperatur, Solltemperatur, Betriebsart, Einmalladung', $w === ['boiler_dhw_curtemp', 'boiler_dhw_onetime', 'boiler_dhw_settemp', 'thermostat_dhw_mode'], implode(',', $w));
check('Regler: gedämpfte Außentemperatur', vars(area($gw, 'Controller')) === ['thermostat_dampedoutdoortemp'], implode(',', vars(area($gw, 'Controller'))));
check('Mischer in Heizkreis 2', row(form($hc2), 'Values', 'mixer.hc2.flowtemphc') !== null);
check('Warmwasser vom Regler im Bereich Warmwasser', row(form($dhw), 'Values', 'thermostat.dhw.mode') !== null);
check('Befehle (reset) nicht angeboten', row(form($heat), 'Values', 'boiler.reset') === null);
check('Basiswert bleibt angehakt', row(form($heat), 'Values', 'boiler.outdoortemp')['Show'] === true);
check('Name der Basis bleibt', IPS_GetName(vid($heat, 'boiler_curflowtemp')) === 'Vorlauftemperatur');
check('Mit Namen kein Hinweis auf API-Schlüssel', !str_contains(item(form($hc1), 'ValuesInfo')['caption'], 'API-Schlüssel'));
check('Spannung mit Einheit V', row(form($sensors), 'Values', 'analogsensor.36')['Value'] === '11,53 V');
check('Versorgungsspannung lesbar', row(form($sensors), 'Values', 'analogsensor.36')['Name'] === 'Versorgungsspannung Gateway');
select($sensors, ['analogsensor.36' => true, 'analogsensor.02' => true]);
check('Spannung als Zahl mit V', val($sensors, 'analogsensor_36') === 11.53 && (Stub::$objects[vid($sensors, 'analogsensor_36')]['profile']['SUFFIX'] ?? '') === ' V');
check('LED als Ein/Aus', val($sensors, 'analogsensor_02') === false, var_export(val($sensors, 'analogsensor_02'), true));
check('Fenster des Gateways neu geladen', $m->reloads > 0);

// ------------------------------------------------------------------ 4. select values (read only)
select($hc1, ['thermostat.hc1.mode' => true, 'thermostat.hc1.seltemp' => true, 'thermostat.hc1.switchtime' => true]);
select($heat, ['boiler.outdoortemp' => true, 'boiler.curflowtemp' => true, 'boiler.hpcurrpower' => true, 'boiler.hpactivity' => true, 'boiler.heatingactive' => true, 'boiler.heatingactivated' => true, 'boiler.hptc1' => true, 'boiler.nrgconstotal' => true]);
check('Variablen direkt unter dem Bereich', Stub::$objects[vid($hc1, 'thermostat_hc1_mode')]['parent'] === $hc1);
check('Neue Variable ohne „HK1 “', IPS_GetName(vid($hc1, 'thermostat_hc1_mode')) === 'Betriebsart');
check('Betriebsart als Zahl 1', val($hc1, 'thermostat_hc1_mode') === 1, var_export(val($hc1, 'thermostat_hc1_mode'), true));
check('Betriebsart ohne Aktion', Stub::$objects[vid($hc1, 'thermostat_hc1_mode')]['action'] === 0);
check('Betriebsart als Text-Intervalle', isset(Stub::$objects[vid($hc1, 'thermostat_hc1_mode')]['profile']['INTERVALS']));
check('Kompressoraktivität 3 (Warmwasser)', val($heat, 'boiler_hpactivity') === 3);
check('Heizen aktiv aus (Text „aus“)', val($heat, 'boiler_heatingactive') === false);
check('Heizbetrieb aktiviert an (Text „an“)', val($heat, 'boiler_heatingactivated') === true);
check('Wärmeträgervorlauf', val($heat, 'boiler_hptc1') === 61.4);
check('Schaltzeit auf Deutsch', val($hc1, 'thermostat_hc1_switchtime') === 'So 08:00 Uhr Komfort, 23:00 Uhr Eco', (string) val($hc1, 'thermostat_hc1_switchtime'));
check('Schaltzeit in der Liste auf Deutsch', row(form($hc1), 'Values', 'thermostat.hc1.switchtime')['Value'] === 'So 08:00 Uhr Komfort, 23:00 Uhr Eco');
foreach ([
    'we 05:30c 07:00e 16:00c 22:00e 23:00o' => 'Mi 05:30 Uhr Komfort, 07:00 Uhr Eco, 16:00 Uhr Komfort, 22:00 Uhr Eco, 23:00 Uhr aus',
    'mo 06:00 21.5, 22:00 eco+'              => 'Mo 06:00 Uhr 21.5, 22:00 Uhr Eco+',
    'fr not_set'                             => 'Fr nicht gesetzt',
    '00 mo 06:00 on'                         => '00 Mo 06:00 Uhr an',
    'su 08:00 boost'                         => 'So 08:00 Uhr boost'
] as $sent => $expected) {
    receive($gw, 'ems-esp/thermostat_data', ['hc1' => ['switchtime' => $sent]]);
    check('Schaltzeit „' . $sent . '“', val($hc1, 'thermostat_hc1_switchtime') === $expected, (string) val($hc1, 'thermostat_hc1_switchtime'));
}
check('Solltemperatur 20', val($hc1, 'thermostat_hc1_seltemp') === 20.0);
check('Solltemperatur ohne Schieberegler', (Stub::$objects[vid($hc1, 'thermostat_hc1_seltemp')]['profile']['SUFFIX'] ?? '') === ' °C');
check('Zähler mit kWh', (Stub::$objects[vid($heat, 'boiler_nrgconstotal')]['profile']['SUFFIX'] ?? '') === ' kWh');
select($dhw, ['boiler.dhw.curtemp' => false]);
check('Abwahl der Basis entfernt Variable', vid($dhw, 'boiler_dhw_curtemp') === 0);
Stub::$archived[vid($heat, 'boiler_hptc1')] = true;
select($heat, ['boiler.outdoortemp' => true, 'boiler.curflowtemp' => false, 'boiler.hptc1' => false]);
check('Archivierte Variable bleibt', vid($heat, 'boiler_hptc1') !== 0);
check('Andere abgewählt entfernt', vid($heat, 'boiler_hpactivity') === 0 && vid($heat, 'boiler_curflowtemp') === 0);
check('Archiv-Spalte', row(form($heat), 'Values', 'boiler.hptc1')['Archive'] === 'archiviert – bleibt erhalten');
select($heat, ['boiler.outdoortemp' => true, 'boiler.hpactivity' => true, 'boiler.heatingactivated' => true, 'boiler.hpcurrpower' => true]);

// ------------------------------------------------------------------ 5. buttons and details (9.1)
$a = Stub::$instances[$hc1];
IPS_RequestAction($hc1, 'Select', 'all');
$list = json_decode($a->__formFields()['Values']['values'] ?? '[]', true);
check('Alle in Heizkreis 1', $list !== [] && count(array_filter($list, fn($r) => $r['Show'])) === count($list));
IPS_RequestAction($heat, 'Select', 'basic');
$list = json_decode(Stub::$instances[$heat]->__formFields()['Values']['values'], true);
check('Grundauswahl Wärmepumpe', array_column(array_filter($list, fn($r) => $r['Show']), 'Key') === ['boiler.outdoortemp', 'boiler.curflowtemp', 'boiler.rettemp', 'boiler.syspress', 'boiler.hpcompon', 'boiler.hpcurrpower'], implode(',', array_column(array_filter($list, fn($r) => $r['Show']), 'Key')));
IPS_RequestAction($hc1, 'Details', 'thermostat.hc1.mode');
$details = $a->__formFields()['Details']['caption'] ?? '';
check('Details zum Wert', str_contains($details, 'thermostat/hc1/mode') && str_contains($details, 'aus, Manuell, auto') && str_contains($details, 'änderbar'), $details);
IPS_RequestAction($heat, 'Details', 'boiler.nrgconstotal');
check('Details Zähler', str_contains(Stub::$instances[$heat]->__formFields()['Details']['caption'], 'number (kWh)'));

// ------------------------------------------------------------------ 6. control
$threw = '';
try {
    IPS_RequestAction($hc1, 'thermostat_hc1_mode', 2); // without approval the variable has no action
} catch (Exception $e) {
    $threw = $e->getMessage();
}
check('Ohne Freigabe abgelehnt', str_contains($threw, 'nicht freigegeben'), $threw);
setProp($hc1, 'AllowControl', true);
setProp($heat, 'AllowControl', true);
check('Betriebsart mit Aktion des Bereichs', Stub::$objects[vid($hc1, 'thermostat_hc1_mode')]['action'] === $hc1);
check('Betriebsart als Aufzählung', (Stub::$objects[vid($hc1, 'thermostat_hc1_mode')]['profile']['PRESENTATION'] ?? '') === VARIABLE_PRESENTATION_ENUMERATION);
check('Solltemperatur als Schieberegler 0–30', (Stub::$objects[vid($hc1, 'thermostat_hc1_seltemp')]['profile']['MAX'] ?? 0) === 30.0);
check('Schalter für Heizbetrieb', (Stub::$objects[vid($heat, 'boiler_heatingactivated')]['profile']['PRESENTATION'] ?? '') === VARIABLE_PRESENTATION_SWITCH);
check('Nur-Lese-Wert ohne Aktion', Stub::$objects[vid($heat, 'boiler_hpactivity')]['action'] === 0);
check('Warmwasser ohne Freigabe weiter nur Anzeige', Stub::$objects[vid($sensors, 'analogsensor_36')]['action'] === 0);
IPS_SetName(vid($hc1, 'thermostat_hc1_seltemp'), 'Wohnzimmer Soll');

$m->sentToParent = [];
RequestAction(vid($hc1, 'thermostat_hc1_mode'), 2);
$out = sent($gw);
check('Befehl Betriebsart über das Gateway', count($out) === 1 && $out[0]['Topic'] === 'ems-esp/thermostat/hc1/mode' && $out[0]['Payload'] === '2' && $out[0]['Retain'] === false, json_encode($out));
check('Variable wartet auf Bestätigung', val($hc1, 'thermostat_hc1_mode') === 1);
check('Prüf-Timer an', $m->__timers()['Verify']['interval'] === 10000);
receive($gw, 'ems-esp/thermostat_data', ['hc1' => ['mode' => 'auto', 'seltemp' => 20]]);
check('Bestätigt: auto = 2', val($hc1, 'thermostat_hc1_mode') === 2);
check('Prüf-Timer aus', $m->__timers()['Verify']['interval'] === 0);
RequestAction(vid($hc1, 'thermostat_hc1_seltemp'), 21.5);
check('Befehl Solltemperatur', json_decode(end($m->sentToParent), true)['Payload'] === '21.5');
RequestAction(vid($heat, 'boiler_heatingactivated'), false);
check('Befehl Ein/Aus als 0', json_decode(end($m->sentToParent), true)['Payload'] === '0' && json_decode(end($m->sentToParent), true)['Topic'] === 'ems-esp/boiler/heatingactivated');
$threw = '';
try {
    RequestAction(vid($hc1, 'thermostat_hc1_seltemp'), 35);
} catch (Exception $e) {
    $threw = $e->getMessage();
}
check('Außerhalb des Bereichs abgelehnt (Meldung vom Gateway)', str_contains($threw, 'zwischen 0 und 30'), $threw);
$pending = json_decode($m->TestGetBuffer('Pending'), true);
foreach ($pending as &$p) {
    $p['time'] -= 100;
}
unset($p);
$m->TestBuffer('Pending', json_encode($pending));
receive($gw, 'ems-esp/boiler_data', ['heatingactivated' => 'aus']);
Stub::FireTimer($gw, 'Verify');
check('Bestätigter Befehl ohne Warnung', logs('Heizbetrieb aktiviert') === 0);
check('Warnung mit eigenem Namen', logs('„Wohnzimmer Soll“ nicht übernommen: gesendet 21,5 °C, gemeldet 20,0 °C') === 1, implode("\n", array_slice(Stub::$log, -5)));
$m->TestBuffer('WriteTimes', json_encode(array_fill(0, 10, time())));
$threw = '';
try {
    RequestAction(vid($hc1, 'thermostat_hc1_mode'), 1);
} catch (Exception $e) {
    $threw = $e->getMessage();
}
check('Schreibbremse 10/min für alle Bereiche', str_contains($threw, 'höchstens 10 pro Minute'), $threw);
$m->TestBuffer('WriteTimes', '[]');

// ------------------------------------------------------------------ 7. other formats of EMS-ESP
receive($gw, 'ems-esp/thermostat_data_hc1', ['mode' => 1, 'seltemp' => 19.5]);
check('Format je Kreis + Enum als Zahl', val($hc1, 'thermostat_hc1_mode') === 1 && val($hc1, 'thermostat_hc1_seltemp') === 19.5);
receive($gw, 'ems-esp/boiler_data', ['heatingactivated' => true, 'hpactivity' => 'Heizen']);
check('Bool als true', val($heat, 'boiler_heatingactivated') === true);
receive($gw, 'ems-esp/boiler_data', ['heatingactivated' => 0]);
check('Bool als 0', val($heat, 'boiler_heatingactivated') === false);
receive($gw, 'ems-esp/boiler_data', ['heatingactivated' => 'ON']);
check('Bool als ON', val($heat, 'boiler_heatingactivated') === true);
receive($gw, 'ems-esp/boiler_data', ['hpactivity' => 'gibtsnicht']);
check('Unbekannter Text ändert nichts', val($heat, 'boiler_hpactivity') === 1);
receive($gw, 'ems-esp/thermostat/hc1/mode', '2');
check('Eigene Befehle werden ignoriert', val($hc1, 'thermostat_hc1_mode') === 1);
receive($gw, 'andere/boiler_data', ['outdoortemp' => 99]);
check('Fremdes Basis-Topic ignoriert', val($heat, 'boiler_outdoortemp') !== 99.0);
$hc1Updates = Stub::$objects[vid($hc1, 'thermostat_hc1_mode')]['updated'];
receive($gw, 'ems-esp/boiler_data', ['outdoortemp' => 9.3]);
check('Bereich bekommt nur seine Werte', val($heat, 'boiler_outdoortemp') === 9.3 && Stub::$objects[vid($hc1, 'thermostat_hc1_mode')]['updated'] === $hc1Updates);

// ------------------------------------------------------------------ 8. offline, silence
Stub::$log = [];
receive($gw, 'ems-esp/status', 'offline', true);
check('Offline: Status 202', Stub::$objects[$gw]['status'] === 202);
check('Offline: Verbindung aus', val($gw, 'Connection') === false);
check('Offline gemeldet', logs('[WARNING] Das EMS-ESP ist offline.') === 1);
check('Infozeile offline', str_contains(item(form($gw), 'Overview')['caption'], 'EMS-ESP offline seit'));
check('Bereich zeigt: Gateway ohne Daten', str_contains(item(form($hc1), 'Overview')['caption'], 'bekommt keine Daten'), item(form($hc1), 'Overview')['caption']);
receive($gw, 'ems-esp/status', 'online', true);
check('Wieder online', Stub::$objects[$gw]['status'] === 102 && val($gw, 'Connection') === true && logs('[NOTIFY] Das EMS-ESP ist wieder online.') === 1);
$m->TestBuffer('LastMessage', (string) (time() - 700));
Stub::FireTimer($gw, 'Watch');
check('Stille: Status 203', Stub::$objects[$gw]['status'] === 203 && logs('Seit 10 Minuten keine Meldungen') === 1);
receive($gw, 'ems-esp/heartbeat', ['bus_status' => 'connected', 'writesskipped' => 2]);
check('Daten wieder da', Stub::$objects[$gw]['status'] === 102 && logs('[NOTIFY] Das EMS-ESP sendet wieder Daten.') === 1);
check('Schreibschutz im Systembereich', str_contains(item(form($gw), 'SystemInfo')['caption'], 'Schreibschutz hat 2 Befehle'));
check('Busstatus übersetzt', str_contains(item(form($gw), 'SystemInfo')['caption'], 'EMS-Bus: verbunden'));
Stub::$parentActive = false;
Stub::FireTimer($gw, 'Watch');
check('MQTT-Server aus: 201', Stub::$objects[$gw]['status'] === 201);
check('Bereich ohne Gateway: 201', (function () use ($gw) {
    $x = area($gw, 'Controller');
    return Stub::$objects[$x]['status'] === 201;
})());
Stub::$parentActive = true;
Stub::FireTimer($gw, 'Watch');

// ------------------------------------------------------------------ 9. API errors
EMSESPTest::$api['/api/boiler/entities'] = [401, '{"message":"authentication failed"}'];
check('Abgelehnter Schlüssel', EMSESP_LoadNames($gw) === false && str_contains(item(form($gw), 'LoadResult')['caption'], 'abgelehnt'));
check('Alte Namen bleiben', row(form($hc1), 'Values', 'thermostat.hc1.mode')['Name'] === 'Betriebsart');
EMSESPTest::$api['/api/boiler/entities'] = [0, ''];
check('Keine Antwort', EMSESP_LoadNames($gw) === false && str_contains(item(form($gw), 'LoadResult')['caption'], 'antwortet nicht'));
EMSESPTest::$api['/api/boiler/entities'] = [200, file_get_contents("$data/entities_boiler.json")];

// ------------------------------------------------------------------ 10. boiler instead of heat pump, empty topic, no area
$b = Stub::CreateInstance('EMSESPTest');
receive($b, 'ems-esp/boiler_data', ['outdoortemp' => 3.5, 'curflowtemp' => 55.2, 'curburnpow' => 40, 'heatingactive' => 'on', 'tapwateractive' => 'off', 'dhw' => ['curtemp' => 48.0]]);
$bh = area($b, 'Heat');
check('Kessel: Brennerleistung angelegt', val($bh, 'boiler_curburnpow') === 40.0 && vid($bh, 'boiler_hpcurrpower') === 0);
$ov = item(form($b), 'Overview')['caption'];
check('Kessel: Infozeile', str_contains($ov, 'Kessel') && str_contains($ov, 'heizt') && str_contains($ov, 'Brenner 40 %'), $ov);
check('Kessel: Bereichsname', rows(form($b), 'Areas')[0]['Area'] === 'Kessel');
receive($b, 'ems-esp/boiler_data', ['errorcode' => '-H(212)']);
check('Störung in der Infozeile', str_contains(item(form($b), 'Overview')['caption'], 'Störung -H(212)'));
setProp($b, 'BaseTopic', '');
check('Leeres Basis-Topic: 104', Stub::$objects[$b]['status'] === 104);
$none = Stub::CreateInstance('EMSESPArea', [], 0, $gw);
check('Bereich ohne Auswahl: 104', Stub::$objects[$none]['status'] === 104);
check('Bereich ohne Auswahl: keine Liste', item(form($none), 'Values') === null);

// ------------------------------------------------------------------ 11. no retained info message (Stefan's system): version from the API
$n = Stub::CreateInstance('EMSESPTest');
stefan($n);
setProp($n, 'Host', '192.168.0.105');
setProp($n, 'ApiKey', $key);
Stub::FireTimer($n, 'Load');
$caption = item(form($n), 'SystemPanel')['caption'];
check('Ohne info: Version aus der API', str_contains($caption, '3.10.0-dev.32'), $caption);

// ------------------------------------------------------------------ 12. names again after a module update
Stub::FireTimer($n, 'Watch');
check('Kein erneutes Laden ohne Grund', Stub::$instances[$n]->__timers()['Load']['interval'] === 0);
Stub::$instances[$n]->__setAttr('LoadSignature', 'Build 3');
Stub::FireTimer($n, 'Watch');
check('Nach Update Namen neu laden', Stub::$instances[$n]->__timers()['Load']['interval'] === 5000);

// ------------------------------------------------------------------ 13. update from version 1.0: variables lie under the gateway
$old = Stub::CreateInstance('EMSESPTest', ['ValuesHeat' => json_encode([['Show' => true, 'Key' => 'boiler.hptc1'], ['Show' => false, 'Key' => 'boiler.curflowtemp']])]);
stefan($old);
$oldIds = [];
foreach (['boiler_outdoortemp' => 2, 'boiler_hptc1' => 2, 'boiler_dhw_curtemp' => 2] as $ident => $type) {
    $vid = Stub_CreateVariable($type, 1.0, $ident);
    Stub::$objects[$vid]['parent'] = $old;
    Stub::$objects[$vid]['ident'] = $ident;
    Stub::$objects[$vid]['pos'] = 1007;
    $oldIds[$ident] = $vid;
}
Stub::$archived[$oldIds['boiler_hptc1']] = true;
check('Gateway meldet alte Variablen', str_contains((string) item(form($old), 'OldVariables')['caption'], '3 Variablen aus Version 1.0'));
Stub::$log = [];
$oh = area($old, 'Heat');
check('Umzug: gleiche IDs im Bereich', Stub::$objects[$oldIds['boiler_outdoortemp']]['parent'] === $oh && Stub::$objects[$oldIds['boiler_hptc1']]['parent'] === $oh);
check('Umzug: Warmwasser bleibt beim Gateway', Stub::$objects[$oldIds['boiler_dhw_curtemp']]['parent'] === $old);
check('Umzug: keine doppelten Variablen', count(array_filter(vars($oh), fn($i) => $i === 'boiler_outdoortemp')) === 1);
check('Umzug: Auswahl übernommen', vid($oh, 'boiler_hptc1') === $oldIds['boiler_hptc1'] && vid($oh, 'boiler_curflowtemp') === 0 && vid($oh, 'boiler_hpcurrpower') !== 0, implode(',', vars($oh)));
check('Umzug: Name und Position bleiben', IPS_GetName($oldIds['boiler_outdoortemp']) === 'boiler_outdoortemp' && Stub::$objects[$oldIds['boiler_outdoortemp']]['pos'] === 1007);
check('Umzug: Wert läuft weiter', val($oh, 'boiler_outdoortemp') === 8.7);
check('Umzug gemeldet', logs('2 Variablen von „Wärmepumpe“ in die Bereichs-Instanz verschoben') === 1, implode("\n", Stub::$log));
check('Umzug nur einmal', (function () use ($oh, $old) {
    IPS_ApplyChanges($oh);
    return logs('Variablen von') === 1;
})());
check('Gateway meldet Rest', str_contains((string) item(form($old), 'OldVariables')['caption'], '1 Variablen aus Version 1.0'));
check('Warmwasser-Bereich übernimmt den Rest', (function () use ($old, $oldIds) {
    $od = area($old, 'Dhw');
    return Stub::$objects[$oldIds['boiler_dhw_curtemp']]['parent'] === $od && item(form($old), 'OldVariables') === null;
})());

// ------------------------------------------------------------------ 14. configurator from the gateway (button)
$g2 = Stub::CreateInstance('EMSESPTest');
stefan($g2);
Stub::$autoConnect['{4D7C97C8-22CF-4D92-ABD0-64C124D79919}'] = $gw; // Symcon could pick another gateway
Stub::$log = [];
$c2 = EMSESP_CreateConfigurator($g2);
check('Konfigurator angelegt und mit diesem Gateway verbunden', IPS_GetInstance($c2)['ConnectionID'] === $g2, (string) IPS_GetInstance($c2)['ConnectionID']);
check('Konfigurator heißt „EMS-ESP Konfigurator“', IPS_GetName($c2) === 'EMS-ESP Konfigurator');
check('Anlegen gemeldet', logs('Konfigurator angelegt') === 1);
check('Kein zweiter Konfigurator', EMSESP_CreateConfigurator($g2) === $c2);
check('Formular: Öffnen-Knopf', item(form($g2), 'OpenConfigurator')['objectID'] === $c2 && item(form($g2), 'CreateConfigurator')['visible'] === false);
check('Neuer Konfigurator zeigt die Bereiche', isset(configRows($c2)['Wärmepumpe']));
check('Übersicht heißt so (form.json, Symcon übersetzt)', item(form($g2), 'Areas')['caption'] === 'Overview of the areas');

// ------------------------------------------------------------------ 15. area connected only after creating (configurator, Stefan 21.12.)
$late = Stub::CreateInstance('EMSESPArea', ['Area' => 'Hc2'], 0, 0);
check('Ohne Verbindung: 201', Stub::$objects[$late]['status'] === 201);
IPS_ConnectInstance($late, $gw);
Stub::$instances[$late]->MessageSink(time(), $late, FM_CONNECT, []);
check('Nach dem Verbinden aktiv, ohne „Übernehmen“', Stub::$objects[$late]['status'] === 102);
check('Gateway-Status wird beobachtet', in_array(IM_CHANGESTATUS, Stub::$instances[$late]->GetMessageList()[$gw] ?? [], true));
Stub::$objects[$late]['status'] = 201;
receive($gw, 'ems-esp/mixer_data', ['hc2' => ['flowtemphc' => 30.5]]);
check('Werte kommen an: Bereich wird aktiv', Stub::$objects[$late]['status'] === 102);
Stub::$objects[$late]['status'] = 201;
Stub::$instances[$late]->MessageSink(time(), $gw, IM_CHANGESTATUS, [102, 0]);
check('Gateway wird aktiv: Bereich auch', Stub::$objects[$late]['status'] === 102);

// ------------------------------------------------------------------ 16. operating times also as text (Stefan's wish 21.12.)
$f = form($gw);
check('Abschnitt Anzeige im oberen Teil', findItem($f['elements'], 'TimeText') !== null);
check('Ohne Schalter keine Text-Zeilen', row(form($heat), 'Values', 'boiler.uptimetotal#text') === null);
check('Hinweis ohne angelegte Betriebszeiten', str_contains(item($f, 'TimeTextInfo')['caption'], 'Noch keine Betriebszeiten'), item($f, 'TimeTextInfo')['caption']);
select($heat, ['boiler.outdoortemp' => true, 'boiler.uptimetotal' => true, 'boiler.uptimecompheating' => true, 'boiler.pumpdelay' => true]);
check('Anzahl betroffener Werte', item(form($gw), 'TimeTextInfo')['caption'] === 'Betrifft zurzeit 2 angelegte Werte: Wärmepumpe 2.', item(form($gw), 'TimeTextInfo')['caption']);
setProp($gw, 'TimeText', true);
$up = vid($heat, 'boiler_uptimetotal');
$upText = vid($heat, 'boiler_uptimetotal_text');
check('Text-Variable angelegt', $upText !== 0 && Stub::$objects[$upText]['vtype'] === 3);
check('Text: Tage, Std, Min', val($heat, 'boiler_uptimetotal_text') === '2 Tage 2 Std 32 Min', (string) val($heat, 'boiler_uptimetotal_text'));
check('Gleicher Name wie die Minuten-Variable', IPS_GetName($upText) === IPS_GetName($up));
check('Direkt darunter, kein Kind', Stub::$objects[$upText]['parent'] === $heat && Stub::$objects[$upText]['pos'] === Stub::$objects[$up]['pos'] + 1);
check('Minuten-Variable bleibt Zahl', val($heat, 'boiler_uptimetotal') === 3032.0);
check('Einstellung in Minuten bekommt keinen Text', vid($heat, 'boiler_pumpdelay_text') === 0 && row(form($heat), 'Values', 'boiler.pumpdelay#text') === null);
$f = form($heat);
check('Text-Zeile in der Tabelle „· als Text“', row($f, 'Values', 'boiler.uptimetotal#text')['Name'] === 'Gesamtbetriebszeit Wärmepumpe · als Text' && row($f, 'Values', 'boiler.uptimetotal#text')['Show'] === true, json_encode(row($f, 'Values', 'boiler.uptimetotal#text')));
$keys = array_column(rows($f, 'Values'), 'Key');
check('Text-Zeile direkt unter der Minuten-Zeile', array_search('boiler.uptimetotal#text', $keys, true) === array_search('boiler.uptimetotal', $keys, true) + 1);
check('Text-Zeile für nicht angelegte Zeit nicht angehakt', row($f, 'Values', 'boiler.uptimecompcooling#text') === null || row($f, 'Values', 'boiler.uptimecompcooling#text')['Show'] === false);
receive($gw, 'ems-esp/boiler_data', ['uptimetotal' => 74016]);
check('Text folgt dem Wert', val($heat, 'boiler_uptimetotal_text') === '51 Tage 9 Std 36 Min', (string) val($heat, 'boiler_uptimetotal_text'));
receive($gw, 'ems-esp/boiler_data', ['uptimetotal' => 576]);
check('Unter einem Tag', val($heat, 'boiler_uptimetotal_text') === '9 Std 36 Min');
receive($gw, 'ems-esp/boiler_data', ['uptimetotal' => 36]);
check('Unter einer Stunde', val($heat, 'boiler_uptimetotal_text') === '36 Min');
receive($gw, 'ems-esp/boiler_data', ['uptimetotal' => 1440]);
check('Genau ein Tag', val($heat, 'boiler_uptimetotal_text') === '1 Tag 0 Std 0 Min');
select($heat, ['boiler.outdoortemp' => true, 'boiler.uptimetotal' => true, 'boiler.uptimetotal#text' => false, 'boiler.uptimecompheating' => true]);
check('Text-Zeile einzeln abwählbar', vid($heat, 'boiler_uptimetotal_text') === 0 && vid($heat, 'boiler_uptimecompheating_text') !== 0);
setProp($gw, 'TimeText', false);
check('Schalter aus: Text-Variablen weg', vid($heat, 'boiler_uptimecompheating_text') === 0 && row(form($heat), 'Values', 'boiler.uptimecompheating#text') === null);
check('Minuten-Variablen bleiben', vid($heat, 'boiler_uptimetotal') !== 0 && vid($heat, 'boiler_uptimecompheating') !== 0);

// ------------------------------------------------------------------ 17. evaluation: performance factor and cycling (Build 9)
// Pure functions first: periods, counter reset, too little electricity, alternatives of the counters
$base = ['boiler.nrgtotal' => 100.0, 'boiler.metertotal' => 30.0, 'boiler.totalcompstarts' => 10, 'boiler.uptimecompheating' => 600];
$t1 = mktime(12, 0, 0, 3, 31, 2027);
$st = EMSESPStats::Update('hp', [], $base, $t1);
check('Zählbeginn gemerkt', $st['since'] === $t1 && $st['day']['id'] === '2027-03-31' && $st['month']['id'] === '2027-03' && $st['year']['id'] === '2027');
$later = ['boiler.nrgtotal' => 112.0, 'boiler.metertotal' => 33.0, 'boiler.totalcompstarts' => 13, 'boiler.uptimecompheating' => 690];
$r = EMSESPStats::Compute('hp', EMSESPStats::Update('hp', $st, $later, $t1 + 3600), $later);
check('Arbeitszahl Tag 12 ÷ 3', $r['cop_day'] === 4.0 && $r['cop_year'] === 4.0, json_encode($r));
check('Arbeitszahl gesamt aus den Zählerständen', $r['cop_total'] === round(112 / 33, 2));
check('Starts und Laufzeit je Start', $r['starts_day'] === 3 && $r['runtime_day'] === 30.0, json_encode($r));
check('Wärme/Strom Tag', $r['heat_day'] === 12.0 && $r['power_day'] === 3.0);
check('Ohne Zähler für Heizen kein Ergebnis', !isset($r['copheat_day']));
$st2 = EMSESPStats::Update('hp', $st, $later, mktime(0, 0, 10, 4, 1, 2027));
check('Neuer Tag und Monat: Basis = aktueller Stand', $st2['day']['id'] === '2027-04-01' && $st2['month']['base']['boiler.nrgtotal'] === 112.0 && $st2['year']['base']['boiler.nrgtotal'] === 100.0);
$r = EMSESPStats::Compute('hp', $st2, $later);
check('Neuer Tag: zu wenig Strom → 0 („–“), keine Starts → Laufzeit 0', $r['cop_day'] === 0.0 && $r['starts_day'] === 0 && $r['runtime_day'] === 0.0);
$reset = EMSESPStats::Update('hp', $st, ['boiler.nrgtotal' => 5.0] + $base, $t1 + 60);
check('Zähler zurückgesetzt: neue Basis', $reset['day']['base']['boiler.nrgtotal'] === 5.0);
$whole = ['boiler.nrgsupptotal' => 471, 'boiler.nrgconstotal' => 145];
check('Ersatzzähler (ganze kWh)', EMSESPStats::Compute('hp', EMSESPStats::Update('hp', [], $whole, $t1), $whole)['cop_total'] === round(471 / 145, 2));
check('Getrennt nicht verfügbar ohne Warmwasser-Zähler', EMSESPStats::Available('hp', $base) === ['Cop' => true, 'Split' => false, 'Energy' => true, 'Defrost' => false, 'Cost' => false, 'Compare' => false, 'Cycles' => true], json_encode(EMSESPStats::Available('hp', $base)));

// In the modules: Stefan's heat pump
$f = form($heat);
check('Abschnitt Auswertung im Bereich Wärmepumpe', item($f, 'StatsPanel') !== null && findItem(item($f, 'StatsPanel')['items'], 'EvalCop') !== null);
check('Kein Abschnitt in anderen Bereichen', item(form(area($gw, 'Hc1')), 'StatsPanel') === null);
check('Getrennt freigegeben (Anlage meldet die Zähler)', (item($f, 'EvalSplit')['enabled'] ?? true) === true);
check('Gezählt seit …', str_starts_with(item($f, 'StatsSince')['caption'], 'Gezählt seit '), item($f, 'StatsSince')['caption']);
$calc = array_values(array_filter(rows($f, 'Values'), fn($r) => str_starts_with($r['Key'], 'calc.')));
check('Ab Werk: Arbeitszahl (5) und Takt (2) in der Liste', array_column($calc, 'Key') === ['calc.cop_day', 'calc.cop_month', 'calc.cop_year', 'calc.cop_7d', 'calc.cop_total', 'calc.starts_day', 'calc.runtime_day'], json_encode(array_column($calc, 'Key')));
check('Berechnete Zeilen ganz oben', rows($f, 'Values')[0]['Key'] === 'calc.cop_day');
check('Nicht angehakt, Name „· berechnet“', $calc[0]['Show'] === false && $calc[0]['Name'] === 'Arbeitszahl heute · berechnet', json_encode($calc[0]));
check('Nichts angelegt', array_filter(vars($heat), fn($i) => str_starts_with($i, 'calc_')) === []);
check('Arbeitszahl gesamt sofort', row($f, 'Values', 'calc.cop_total')['Value'] === '3,23', row($f, 'Values', 'calc.cop_total')['Value']);
check('Heute noch nichts: „–“', row($f, 'Values', 'calc.cop_day')['Value'] === '–');

receive($gw, 'ems-esp/boiler_data', [
    'nrgtotal' => 509.49, 'metertotal' => 154.94, 'nrgheat' => 449.02, 'meterheat' => 135.07,
    'totalcompstarts' => 21, 'uptimecompheating' => 2389,
    'dhw' => ['nrg' => 60.46, 'meter' => 19.86, 'uptimecomp' => 627]
]);
$selection = [];
foreach (rows(form($heat), 'Values') as $r) {
    $selection[$r['Key']] = $r['Show'];
}
select($heat, ['calc.cop_day' => true, 'calc.starts_day' => true, 'calc.runtime_day' => true] + $selection);
check('Angehakt: Variablen angelegt', vid($heat, 'calc_cop_day') !== 0 && vid($heat, 'calc_starts_day') !== 0 && vid($heat, 'calc_runtime_day') !== 0 && vid($heat, 'calc_cop_year') === 0);
check('Arbeitszahl heute 38,4 ÷ 9,1', val($heat, 'calc_cop_day') === 4.22, var_export(val($heat, 'calc_cop_day'), true));
check('Starts heute (Integer)', val($heat, 'calc_starts_day') === 7 && Stub::$objects[vid($heat, 'calc_starts_day')]['vtype'] === 1);
check('Laufzeit je Start 364 ÷ 7', val($heat, 'calc_runtime_day') === 52.0, var_export(val($heat, 'calc_runtime_day'), true));
check('Name ohne „berechnet“', IPS_GetName(vid($heat, 'calc_cop_day')) === 'Arbeitszahl heute');
check('0 wird als „–“ angezeigt', str_contains(Stub::$objects[vid($heat, 'calc_cop_day')]['profile']['INTERVALS'] ?? '', '"ConstantValue":"–"'));
check('Hinter den gemeldeten Werten', Stub::$objects[vid($heat, 'calc_cop_day')]['pos'] > 9000);
check('Überblick: heute Starts und Arbeitszahl', str_contains(item(form($heat), 'Overview')['caption'], 'heute 7 Starts, Arbeitszahl 4,22'), item(form($heat), 'Overview')['caption']);
$f = form($heat);
check('Getrennt aus: keine Heizen-Zeilen', row($f, 'Values', 'calc.copheat_day') === null);
setProp($heat, 'EvalSplit', true);
check('Getrennt an: Heizen 30 ÷ 7, Warmwasser 8,4 ÷ 2,1', row(form($heat), 'Values', 'calc.copheat_day')['Value'] === '4,29' && row(form($heat), 'Values', 'calc.copdhw_day')['Value'] === '4,00', json_encode(row(form($heat), 'Values', 'calc.copdhw_day')));
Stub::$instances[$heat]->RequestAction('Details', 'calc.cop_day');
check('Details: gerechnet', str_contains(Stub::$instances[$heat]->__formFields()['Details']['caption'] ?? '', 'gerechnet'), Stub::$instances[$heat]->__formFields()['Details']['caption'] ?? '');

// Warning about cycling: once a day, all-clear on the next day
check('Warnschwelle ab Werk aus', IPS_GetProperty($heat, 'StartsWarning') === 0 && logs('gestartet') === 0);
setProp($heat, 'StartsWarning', 5);
receive($gw, 'ems-esp/boiler_data', ['totalcompstarts' => 22]);
check('Warnung über der Schwelle', logs('[WARNING] Kompressor heute schon 8-mal gestartet (Warnung ab 5)') === 1, implode(' | ', array_slice(Stub::$log, -3)));
receive($gw, 'ems-esp/boiler_data', ['totalcompstarts' => 23]);
check('Nur einmal am Tag', logs('gestartet') === 1);
// Next day: the gateway starts a new day (its state says yesterday), the area warned yesterday
$state = json_decode(Stub::$instances[$gw]->__getAttr('Stats'), true);
$state = json_decode(Stub::$instances[$gw]->TestGetBuffer('StatsWork'), true) ?: $state;
$state['day']['id'] = '2000-01-01';
Stub::$instances[$gw]->__setAttr('Stats', json_encode($state));
Stub::$instances[$gw]->TestBuffer('StatsWork', '');
Stub::$instances[$heat]->__setAttr('StartsWarned', json_encode(['day' => '2000-01-01', 'starts' => 9]));
receive($gw, 'ems-esp/boiler_data', ['totalcompstarts' => 23]);
check('Neuer Tag: Erledigt-Meldung', logs('[NOTIFY] Kompressor: neuer Tag, die Starts werden wieder neu gezählt (gestern 9 Starts)') === 1 && val($heat, 'calc_starts_day') === 0, implode(' | ', array_slice(Stub::$log, -3)));
check('Neuer Tag: Arbeitszahl heute „–“', val($heat, 'calc_cop_day') === 0.0);
receive($gw, 'ems-esp/boiler_data', ['totalcompstarts' => 24]);
check('Erledigt nur einmal', logs('neuer Tag') === 1);

// Push messages: targets in the gateway, switch and own text at the warning (Build 10)
$visu = Stub::NewID();
Stub::$objects[$visu] = ['type' => 'instance', 'parent' => 0, 'name' => 'ERICHips (Kachel)', 'class' => 'Visualization', 'module' => '{B5B875BB-9B76-45FD-4E67-2607E45B3AC4}', 'status' => 102];
$wf = Stub::NewID();
Stub::$objects[$wf] = ['type' => 'instance', 'parent' => 0, 'name' => 'ERICHips', 'class' => 'WebFront', 'module' => '{3565B1F2-8F7B-4311-A4B6-1BF1D868F39E}', 'status' => 102];
$f = form($gw);
check('Gateway: Abschnitt Benachrichtigungen', item($f, 'PushVisu1') !== null && item($f, 'PushVisu2') !== null && item($f, 'PushResult') !== null);
check('Bereich: Hinweis ohne Ziel', item(form($heat), 'PushTargetInfo')['caption'] === 'Im Gateway ist noch kein Ziel eingestellt („Benachrichtigungen“).', item(form($heat), 'PushTargetInfo')['caption']);
check('Push-Schalter ab Werk aus, Standardtext', IPS_GetProperty($heat, 'StartsPush') === false && IPS_GetProperty($heat, 'StartsPushTitle') === 'Heizung taktet');
Stub::$instances[$gw]->RequestAction('TargetTest', json_encode([0, 0]));
check('Test-Push ohne Ziel: Hinweis', str_contains(Stub::$instances[$gw]->__formFields()['PushResult']['caption'] ?? '', 'kein Ziel'));
Stub::$instances[$gw]->RequestAction('TargetTest', json_encode([$visu, $wf]));
check('Test-Push an beide (Feldwerte vor dem Übernehmen)', count(Stub::$pushes) === 2 && Stub::$pushes[0][0] === 'visu' && Stub::$pushes[1][0] === 'webfront', json_encode(Stub::$pushes));
check('Ergebniszeile', str_starts_with(Stub::$instances[$gw]->__formFields()['PushResult']['caption'], 'Test gesendet an ERICHips (Kachel), ERICHips – '));
IPS_SetProperty($gw, 'PushVisu1', $visu);
IPS_ApplyChanges($gw);
check('Ziel als Referenz angemeldet', in_array($visu, Stub::$instances[$gw]->__references(), true));
check('Bereich nennt das Ziel', item(form($heat), 'PushTargetInfo')['caption'] === 'Ziel einstellen im Gateway unter „Benachrichtigungen“ – zurzeit: ERICHips (Kachel).', item(form($heat), 'PushTargetInfo')['caption']);
check('Dialog mit Titel und Text im eigenen Feld „Takt-Warnung“', str_contains(json_encode(item(form($heat), 'CyclesPanel')), '"StartsPushText"') && !str_contains(json_encode(item(form($heat), 'StatsPanel')), '"StartsPushText"'));
Stub::$pushes = [];
Stub::$instances[$heat]->RequestAction('PushPreview', json_encode(['Starts', 'Takt!', '{Starts} Starts, Schwelle {Schwelle}, {Laufzeit}, AZ {Arbeitszahl}']));
check('Vorschau mit Platzhaltern', (Stub::$instances[$heat]->__formFields()['StartsPushPreview']['caption'] ?? '') === 'Vorschau: Takt! – 1 Starts, Schwelle 5, –, AZ –', Stub::$instances[$heat]->__formFields()['StartsPushPreview']['caption'] ?? '');
Stub::$instances[$heat]->RequestAction('PushDefault', 'Starts');
check('Standardtext zurück', (Stub::$instances[$heat]->__formFields()['StartsPushText']['value'] ?? '') === 'Heute {Starts} Starts, im Schnitt {Laufzeit} je Start – die Heizung taktet.');
Stub::$instances[$heat]->RequestAction('PushTest', json_encode(['Starts', 'Test Takt', 'Heute {Starts}']));
check('Test aus dem Dialog über das Gateway', Stub::$pushes === [['visu', $visu, 'Test Takt', 'Heute 1']], json_encode(Stub::$pushes));
check('Test-Ergebnis im Dialog', str_starts_with(Stub::$instances[$heat]->__formFields()['StartsPushTestResult']['caption'] ?? '', 'Test gesendet an ERICHips (Kachel)'));
Stub::$pushes = [];
IPS_SetProperty($heat, 'StartsPush', true);
IPS_SetProperty($heat, 'StartsPushTitle', '');
IPS_ApplyChanges($heat);
receive($gw, 'ems-esp/boiler_data', ['totalcompstarts' => 30]);
check('Warnung als Push (leerer Titel → Standard)', Stub::$pushes === [['visu', $visu, 'Heizung taktet', 'Heute 7 Starts, im Schnitt – je Start – die Heizung taktet.']], json_encode(Stub::$pushes, JSON_UNESCAPED_UNICODE));
receive($gw, 'ems-esp/boiler_data', ['totalcompstarts' => 31]);
check('Push nur einmal am Tag', count(Stub::$pushes) === 1);

// Switch off: the rows and (not archived) variables go
setProp($heat, 'EvalCop', false);
check('Arbeitszahl aus: Variable und Zeilen weg', vid($heat, 'calc_cop_day') === 0 && row(form($heat), 'Values', 'calc.cop_day') === null);
check('Takt bleibt', vid($heat, 'calc_starts_day') !== 0);

// ------------------------------------------------------------------ 18. central unit, faults, fault code pack, maintenance, more push (Build 11)
// Pure functions with an invented pack (the real packs are the property of the manufacturers – not in the repo)
$pack = [
    'type' => 'faultpack', 'format' => 1, 'brand' => 'buderus', 'lang' => 'de', 'version' => 'test',
    'applies' => ['unbranded_with_boiler' => true],
    'classes' => ['A' => ['title' => 'Testklasse', 'severity' => 'warn']],
    'scopes' => ['hp' => ['name' => 'Testwärmepumpe', 'products' => [8]]],
    'codes' => [
        ['A11', 801, 'A', 'Allgemeiner Testfehler', 'Ursache 801', 'Maßnahme 801'],
        ['A11', 1183, 'A', 'Testfehler nur Wärmepumpe', 'Ursache 1183', 'Maßnahme 1183', '', 'hp'],
        ['H07', null, 'A', 'Test ohne Zusatzcode', '', '']
    ]
];
$hp = ['brand' => 'Buderus', 'product' => 8, 'name' => 'XCU_THH'];
$rc = ['brand' => '', 'product' => 200, 'name' => 'BC400'];
check('Zerlegen „Letzter Fehler“', EMSESPFaults::Parse('A11(1183) 18.12.2026 15:47-18.12.2026 16:01') === ['code' => 'A11', 'number' => 1183, 'period' => '18.12.2026 15:47 – 18.12.2026 16:01']);
check('Zerlegen ohne Code', EMSESPFaults::Parse(' --(5192) 20.12.2026 08:29 - 20.12.2026 08:29')['code'] === '--');
check('Paket: Eintrag mit Scope für die Wärmepumpe', EMSESPFaults::Lookup($pack, 'A11', 1183, $hp, 'Buderus')['title'] === 'Testfehler nur Wärmepumpe');
check('Paket: Scope passt nicht zum Regler → nicht in der Datenbank (wie EMS-ESP)', EMSESPFaults::Lookup($pack, 'A11', 1183, $rc, 'Buderus') === null);
check('Paket: Regler ohne Marke nutzt die Kesselmarke', EMSESPFaults::Lookup($pack, 'a11', 801, $rc, 'Buderus')['cause'] === 'Ursache 801');
check('Paket: andere Marke → nichts', EMSESPFaults::Lookup($pack, 'A11', 801, ['brand' => 'Junkers', 'product' => 1, 'name' => ''], 'Junkers') === null);
check('Paket: Eintrag ohne Zusatzcode als Ersatz', EMSESPFaults::Lookup($pack, 'H07', 55, $hp, 'Buderus')['title'] === 'Test ohne Zusatzcode');
check('Paket gzip', EMSESPFaults::DecodePack(gzencode(json_encode($pack)))['version'] === 'test');
check('Paketliste tolerant', EMSESPFaults::PackList(['packs' => [['brand' => 'Buderus', 'lang' => 'de', 'version' => 'v1', 'count' => 3]], 'free' => 1]) === [['brand' => 'buderus', 'lang' => 'de', 'version' => 'v1', 'count' => 3]]);

// Gateway as central unit
$f = form($gw);
$central = array_column(rows($f, 'CentralValues'), 'Key');
check('Zentrale: Liste ohne „Störung jetzt“ (Anlage meldet keinen Fehlercode)', !in_array('FaultNow', $central, true) && in_array('Maintenance', $central, true), implode(',', $central));
check('Zentrale: Titel mit Anzahl', str_starts_with(item($f, 'CentralPanel')['caption'], 'Variablen der Zentrale ('), item($f, 'CentralPanel')['caption']);
check('Status-Variable', str_starts_with((string) val($gw, 'Status'), 'Verbunden · Logatherm WLW186i-12 TP70'), (string) val($gw, 'Status'));
check('Wartung: kein Wartungsplan', val($gw, 'Maintenance') === 'kein Wartungsplan', (string) val($gw, 'Maintenance'));
check('Push-Zeilen im Formular', findItem($f['elements'], 'FaultPush') !== null && findItem($f['elements'], 'OfflinePush') !== null && findItem($f['elements'], 'CommandPush') !== null);
$maint = findItem($f['elements'], 'MaintenancePush');
check('Wartung fällig: gesperrt, Anlage meldet keine Wartungsmeldung', ($maint['enabled'] ?? true) === false && str_contains($maint['caption'], 'meldet die Anlage nicht'), json_encode($maint, JSON_UNESCAPED_UNICODE));

// Fault log: the faults seen at the setup are entered once, without warning or push
$log = json_decode(Stub::$instances[$gw]->__getAttr('Faults'), true);
check('Protokoll: beide Geräte beim Einrichten', count($log) === 2 && $log[0]['initial'] && $log[1]['initial'], json_encode($log, JSON_UNESCAPED_UNICODE));
check('Keine Warnung für alte Störungen', logs('Störung gemeldet') === 0);
check('Letzte Störung', str_contains((string) val($gw, 'LastFault'), 'A11 (1183)') || str_contains((string) val($gw, 'LastFault'), '-- (5192)'), (string) val($gw, 'LastFault'));
check('Paket-Hinweis ohne Antwort', str_contains(item(form($gw), 'FaultPackInfo')['caption'], 'Fehlercode-Paket'), item(form($gw), 'FaultPackInfo')['caption']);

// Fault code pack installed on EMS-ESP, Pushover as second target
EMSESPTest::$api['/rest/faultPacks'] = [200, json_encode(['packs' => [['brand' => 'buderus', 'lang' => 'de', 'version' => 'test', 'count' => 3]]])];
EMSESPTest::$api['/rest/faultPack'] = [200, gzencode(json_encode($pack))];
$state = json_decode(Stub::$instances[$gw]->__getAttr('DeviceInfo'), true);
$state['boiler'] = [['name' => 'XCU_THH', 'brand' => 'Buderus', 'product' => 8]];
$state['thermostat'] = [['name' => 'BC400', 'brand' => '', 'product' => 200]];
Stub::$instances[$gw]->__setAttr('DeviceInfo', json_encode($state));
Stub::$instances[$gw]->__setAttr('FaultPacks', json_encode(['time' => 0]));
Stub::FireTimer($gw, 'Watch');
check('Paket-Hinweis mit Paket', str_contains(item(form($gw), 'FaultPackInfo')['caption'], 'Paket buderus (de, Stand test)'), item(form($gw), 'FaultPackInfo')['caption']);
$po = Stub::NewID();
Stub::$objects[$po] = ['type' => 'instance', 'parent' => 0, 'name' => 'Pushover Stefan', 'class' => 'Pushover', 'module' => '{CAA4B646-5571-4B72-8897-7A3739B25C99}', 'status' => 102];
IPS_SetProperty($gw, 'PushVisu2', $po);
IPS_SetProperty($gw, 'FaultPush', true);
IPS_SetProperty($gw, 'OfflinePush', true);
IPS_ApplyChanges($gw);
check('Ziel erkannt: Pushover', item(form($gw), 'PushVisu2Kind')['caption'] === 'Pushover' && item(form($gw), 'PushVisu1Kind')['caption'] === 'Kachel-Visualisierung', item(form($gw), 'PushVisu2Kind')['caption'] . ' / ' . item(form($gw), 'PushVisu1Kind')['caption']);
Stub::$instances[$gw]->RequestAction('TargetKind', json_encode(['PushVisu1Kind', $heat]));
check('Ziel nicht unterstützt', (Stub::$instances[$gw]->__formFields()['PushVisu1Kind']['caption'] ?? '') === 'wird nicht unterstützt');
Stub::$pushes = [];
receive($gw, 'ems-esp/thermostat_data', ['lastcode' => 'A11(801) 22.12.2026 06:10-22.12.2026 06:12']);
$log = json_decode(Stub::$instances[$gw]->__getAttr('Faults'), true);
check('Neue Störung im Protokoll mit Erklärung', count($log) === 3 && $log[0]['title'] === 'Allgemeiner Testfehler' && empty($log[0]['initial']), json_encode($log[0], JSON_UNESCAPED_UNICODE));
check('Warnung im Meldungsfenster', logs('[WARNING] Störung gemeldet: Regler: A11 (801) · 22.12.2026 06:10 – 22.12.2026 06:12 – Allgemeiner Testfehler') === 1, implode(' | ', array_slice(Stub::$log, -2)));
check('Push an Kachel-Visu und Pushover', count(Stub::$pushes) === 2 && Stub::$pushes[1][0] === 'pushover'
    && Stub::$pushes[1][3] === 'Regler: A11 (801), 22.12.2026 06:10 – 22.12.2026 06:12 – Allgemeiner Testfehler', json_encode(Stub::$pushes, JSON_UNESCAPED_UNICODE));
check('Gleicher Fehler noch einmal: nichts Neues', (function () use ($gw) {
    receive($gw, 'ems-esp/thermostat_data', ['lastcode' => 'A11(801) 22.12.2026 06:10-22.12.2026 06:12']);
    return count(json_decode(Stub::$instances[$gw]->__getAttr('Faults'), true)) === 3;
})());
$f = form($gw);
check('Protokoll im Formular', rows($f, 'FaultLog')[0]['Explanation'] === 'Allgemeiner Testfehler' && str_ends_with(rows($f, 'FaultLog')[2]['Time'], ' *'));
Stub::$instances[$gw]->RequestAction('FaultDetails', 0);
check('Details: Ursache und Maßnahme', str_contains(Stub::$instances[$gw]->__formFields()['FaultDetails']['caption'] ?? '', 'Mögliche Ursache: Ursache 801'));

// Choose all variables of the central unit: fault log as web content
Stub::$instances[$gw]->RequestAction('CentralSelect', 'all');
$all = json_decode(Stub::$instances[$gw]->__formFields()['CentralValues']['values'] ?? '[]', true);
IPS_SetProperty($gw, 'CentralValues', json_encode(array_map(fn($r) => ['Show' => $r['Show'], 'Key' => $r['Key']], $all)));
IPS_ApplyChanges($gw);
check('Alle Variablen der Zentrale', vid($gw, 'FaultLog') !== 0 && vid($gw, 'FaultCount') !== 0 && vid($gw, 'LastMessage') !== 0 && vid($gw, 'Firmware') !== 0, implode(',', vars($gw)));
check('Störungen seit Einrichten = 1', val($gw, 'FaultCount') === 1);
check('Protokoll als Webinhalt', (Stub::$objects[vid($gw, 'FaultLog')]['profile']['PRESENTATION'] ?? '') === VARIABLE_PRESENTATION_WEB_CONTENT && str_contains((string) val($gw, 'FaultLog'), '<table class="emsesp-faults">'));
check('Keine alten Variablen trotz Zentrale', item(form($gw), 'OldVariables') === null);

// Maintenance: plan by date, due, reset
receive($gw, 'ems-esp/boiler_data', ['maintenance' => 'Datum', 'maintenancedate' => '18.12.2027']);
check('Wartung am Datum', val($gw, 'Maintenance') === 'am 18.12.2027', (string) val($gw, 'Maintenance'));
IPS_SetProperty($gw, 'MaintenancePush', true);
IPS_ApplyChanges($gw);
Stub::$pushes = [];
receive($gw, 'ems-esp/boiler_data', ['maintenancemessage' => 'H03']);
check('Wartung fällig: Warnung, Push, Text', logs('[WARNING] Wartung fällig (H03)') === 1 && count(Stub::$pushes) === 2 && val($gw, 'Maintenance') === 'fällig (H03)', (string) val($gw, 'Maintenance'));
receive($gw, 'ems-esp/boiler_data', ['maintenancemessage' => 'H00']);
check('Wartung zurückgesetzt: Erledigt', logs('[NOTIFY] Wartungsmeldung zurückgesetzt') === 1 && val($gw, 'Maintenance') === 'am 18.12.2027');

// Gateway messages as push
Stub::$pushes = [];
receive($gw, 'ems-esp/status', 'offline');
check('Offline als Push', count(Stub::$pushes) === 2 && Stub::$pushes[0][2] === 'EMS-ESP offline', json_encode(Stub::$pushes, JSON_UNESCAPED_UNICODE));
receive($gw, 'ems-esp/status', 'online');
check('Wieder online: kein Push', count(Stub::$pushes) === 2);
Stub::$instances[$gw]->RequestAction('PushPreview', json_encode(['Command', '', '']));
check('Vorschau Befehl (leer = Standardtext)', (Stub::$instances[$gw]->__formFields()['CommandPushPreview']['caption'] ?? '') === 'Vorschau: Befehl nicht übernommen – Betriebsart: gesendet Eco, die Anlage meldet Komfort.', Stub::$instances[$gw]->__formFields()['CommandPushPreview']['caption'] ?? '');
Stub::$instances[$gw]->RequestAction('ClearFaults', '');
check('Protokoll leeren', json_decode(Stub::$instances[$gw]->__getAttr('Faults'), true) === [] && val($gw, 'LastFault') === 'keine');

// ------------------------------------------------------------------ 19. tile of the gateway (Build 13)
function tileData(int $gw): array
{
    $html = Stub::$instances[$gw]->GetVisualizationTile();
    preg_match('/handleMessage\((".*")\);<\/script><\/body>/s', $html, $m);
    return json_decode(json_decode($m[1] ?? '""', true) ?? '', true) ?? [];
}
receive($gw, 'ems-esp/boiler_data', ['hpactivity' => 'Heizen', 'hpcurrpower' => 1834, 'hpcompspd' => 49, 'syspress' => 1.5]);
check('Kachel: Timer zum Senden gestartet', Stub::$instances[$gw]->__timers()['Tile']['interval'] === 2000);
Stub::FireTimer($gw, 'Tile');
check('Kachel: Timer wieder aus, Daten gesendet', Stub::$instances[$gw]->__timers()['Tile']['interval'] === 0 && count(array_filter(Stub::$log, fn($l) => str_starts_with($l, '[VISU]'))) > 0);
$t = tileData($gw);
check('Kachel: Seite mit Daten', ($t['kind'] ?? '') === 'heat' && $t['state'] === 'Heizen' && $t['p'] == 1834 && $t['pUnit'] === 'W', json_encode([$t['kind'] ?? null, $t['state'] ?? null, $t['p'] ?? null], JSON_UNESCAPED_UNICODE));
check('Kachel: Untertitel', $t['sub'] === 'Kompressor 49 % · verbunden', $t['sub']);
check('Kachel: Warmwasser mit Soll und Betriebsart', $t['dhwSet'] == 53 && $t['dhwMode'] === 'Eco+', json_encode([$t['dhwSet'], $t['dhwMode']], JSON_UNESCAPED_UNICODE));
check('Kachel: zwei Heizkreise, HK2 Fußboden mit Mischer', $t['hc'][0]['mode'] === 'Manuell · Heizen' && count($t['hc']) === 2 && $t['hc'][1]['floor'] && !$t['hc'][0]['floor'] && $t['hc'][1]['valve'] !== null && $t['hc'][0]['calc'], json_encode($t['hc'], JSON_UNESCAPED_UNICODE));
check('Kachel: Heute aus der Auswertung', isset($t['today']['heat'], $t['today']['power']));
check('Kachel: keine Störung, Wartung und Druck', $t['fault'] === null && $t['maint'] === 'am 18.12.2027' && $t['press'] == 1.5, json_encode([$t['fault'], $t['maint'], $t['press']], JSON_UNESCAPED_UNICODE));
check('Kachel: 144 Punkte je Kurve', count($t['hist']['p']) === 144 && count($t['hist']['out']) === 144 && count($t['hist']['k']) === 144);
check('Kachel: Texte deutsch', $t['l']['out'] === 'Außen' && $t['dec'] === ',');
// Own history: ten minutes ago a point was closed
$slot = intdiv(time(), 600) * 600;
Stub::$instances[$gw]->TestBuffer('TileAcc', json_encode(['slot' => $slot - 600, 'n' => 2, 'p' => 3000.0, 'k' => ['dhw' => 2]]));
receive($gw, 'ems-esp/boiler_data', ['hpcurrpower' => 1800]);
$t = tileData($gw);
check('Kachel: eigener Punkt (Mittel 1500 W, Warmwasser)', end($t['hist']['p']) == 1500 && end($t['hist']['k']) === 'dhw', json_encode(array_slice($t['hist']['p'], -2)));
// Archive: outside temperature archived in the area → curve from the archive
$out = vid($heat, 'boiler_outdoortemp');
Stub::$archived[$out] = true;
Stub::$aggregated[$out] = [['TimeStamp' => $slot - 300, 'Avg' => 5.0], ['TimeStamp' => $slot - 600, 'Avg' => 7.0], ['TimeStamp' => $slot - 3600, 'Avg' => 4.0]];
Stub::$instances[$gw]->TestBuffer('TileArchive', '');
$t = tileData($gw);
check('Kachel: Außen aus dem Archiv (zwei 5-Minuten-Werte → Mittel)', end($t['hist']['out']) == 6 && $t['hist']['out'][138] == 4 && in_array('out', $t['hist']['arch'], true), json_encode(array_slice($t['hist']['out'], -7)));
check('Kachel: nicht archivierte Kurve aus dem eigenen Speicher', !in_array('p', $t['hist']['arch'], true) && end($t['hist']['p']) == 1500);
// Fault of today in the foot
$log = json_decode(Stub::$instances[$gw]->__getAttr('Faults'), true);
array_unshift($log, ['time' => time() - 60, 'type' => 'thermostat', 'device' => 'Regler', 'code' => 'A11', 'number' => 801, 'period' => '', 'raw' => '', 'initial' => false, 'title' => 'Systemstörung Bedieneinheit']);
Stub::$instances[$gw]->__setAttr('Faults', json_encode($log));
$t = tileData($gw);
check('Kachel: Störung von heute im Fuß', ($t['fault']['code'] ?? '') === 'Regler: A11 (801)' && $t['fault']['text'] === 'Systemstörung Bedieneinheit', json_encode($t['fault'], JSON_UNESCAPED_UNICODE));
file_put_contents(sys_get_temp_dir() . '/emsesp_tile.html', Stub::$instances[$gw]->GetVisualizationTile());
// Offline
receive($gw, 'ems-esp/status', 'offline');
check('Kachel: offline', tileData($gw)['kind'] === 'offline' && tileData($gw)['state'] === 'Keine Verbindung');
receive($gw, 'ems-esp/status', 'online');

// ------------------------------------------------------------------ 20. sign-in for the fault code packs (Build 14)
// Like EMS-ESP 3.10: the packs only after a sign-in, the API key gets 401
$list = json_encode(['packs' => [['brand' => 'buderus', 'lang' => 'de', 'version' => '2026-12-20', 'count' => 3]]]);
EMSESPTest::$api['/rest/faultPacks'] = fn(string $key) => $key === 'jwt-1' || $key === 'jwt-2' ? [200, $list] : [401, ''];
EMSESPTest::$api['/rest/faultPack'] = fn(string $key) => $key === 'jwt-1' || $key === 'jwt-2' ? [200, gzencode(json_encode($pack))] : [401, ''];
$tokens = ['jwt-1'];
EMSESPTest::$api['POST /rest/signIn'] = function (string $json) use (&$tokens) {
    $in = json_decode($json, true);
    return $in['username'] === 'symcon' && $in['password'] === 'geheim' ? [200, json_encode(['access_token' => array_shift($tokens) ?? 'jwt-x'])] : [401, ''];
};
Stub::$instances[$gw]->__setAttr('FaultPacks', json_encode(['time' => 0]));
Stub::FireTimer($gw, 'Watch');
$f = form($gw);
check('Anmeldung: ohne Benutzer „noch nicht eingerichtet“ (API-Schlüssel → 401)', item($f, 'FaultPackInfo')['caption'] === 'Noch nicht eingerichtet – das EMS-ESP gibt seine Fehlercode-Pakete nur nach einer Anmeldung heraus.', item($f, 'FaultPackInfo')['caption']);
$popup = json_encode($f['elements']);
check('Anmeldung: Felder im Popup', str_contains($popup, '"name":"FaultUser"') && str_contains($popup, '"type":"PasswordTextBox","name":"FaultPassword"'));
Stub::$instances[$gw]->RequestAction('SignInTest', json_encode(['symcon', 'falsch']));
check('Anmeldung prüfen: falsches Passwort', (Stub::$instances[$gw]->__formFields()['SignInResult']['caption'] ?? '') === 'Anmeldung abgelehnt – Benutzer oder Passwort falsch.', Stub::$instances[$gw]->__formFields()['SignInResult']['caption'] ?? '');
Stub::$instances[$gw]->RequestAction('SignInTest', json_encode(['', '']));
check('Anmeldung prüfen: leer', (Stub::$instances[$gw]->__formFields()['SignInResult']['caption'] ?? '') === 'Bitte Benutzer und Passwort eintragen.');
$tokens = ['jwt-1', 'jwt-1'];
Stub::$instances[$gw]->RequestAction('SignInTest', json_encode(['symcon', 'geheim']));
check('Anmeldung prüfen: ok mit Paket', (Stub::$instances[$gw]->__formFields()['SignInResult']['caption'] ?? '') === 'Angemeldet · 1 Paket(e) gefunden: buderus (de, Stand 2026-12-20).', Stub::$instances[$gw]->__formFields()['SignInResult']['caption'] ?? '');
// Apply the user: the list is read with the token, open entries get their explanation
$log = json_decode(Stub::$instances[$gw]->__getAttr('Faults'), true);
array_unshift($log, ['time' => time(), 'type' => 'thermostat', 'device' => 'Regler', 'code' => 'A11', 'number' => 801, 'period' => '', 'raw' => '', 'initial' => true]);
Stub::$instances[$gw]->__setAttr('Faults', json_encode($log));
$tokens = ['jwt-1'];
EMSESPTest::$posts = [];
IPS_SetProperty($gw, 'FaultUser', 'symcon');
IPS_SetProperty($gw, 'FaultPassword', 'geheim');
IPS_ApplyChanges($gw);
$f = form($gw);
check('Anmeldung: Zeile „angemeldet als“', item($f, 'FaultPackInfo')['caption'] === 'Angemeldet als „symcon“ · Paket buderus (de, Stand 2026-12-20).', item($f, 'FaultPackInfo')['caption']);
check('Anmeldung: alte Störung bekommt ihre Erklärung', (json_decode(Stub::$instances[$gw]->__getAttr('Faults'), true)[0]['title'] ?? '') === 'Allgemeiner Testfehler');
check('Anmeldung: einmal angemeldet', count(EMSESPTest::$posts) === 1, (string) count(EMSESPTest::$posts));
// Token is kept; when EMS-ESP rejects it (401), the module signs in once more
EMSESPTest::$api['/rest/faultPacks'] = fn(string $key) => $key === 'jwt-2' ? [200, $list] : [401, ''];
$tokens = ['jwt-2'];
Stub::$instances[$gw]->__setAttr('FaultPacks', json_encode(['time' => 0, 'code' => 200, 'packs' => []]));
Stub::FireTimer($gw, 'Watch');
check('Anmeldung: abgelaufenes Token → neu angemeldet', count(EMSESPTest::$posts) === 2 && str_starts_with(item(form($gw), 'FaultPackInfo')['caption'], 'Angemeldet als „symcon“'), (string) count(EMSESPTest::$posts));
// Wrong password applied: clear text in the line
IPS_SetProperty($gw, 'FaultPassword', 'falsch');
IPS_ApplyChanges($gw);
check('Anmeldung: falsches Passwort in der Zeile', item(form($gw), 'FaultPackInfo')['caption'] === 'Anmeldung als „symcon“ hat nicht geklappt: Anmeldung abgelehnt – Benutzer oder Passwort falsch.', item(form($gw), 'FaultPackInfo')['caption']);
check('Passwort nie im Debug oder Log', count(array_filter(Stub::$log, fn($l) => str_contains($l, 'geheim') || str_contains($l, 'falsch"'))) === 0);
IPS_SetProperty($gw, 'FaultUser', '');
IPS_SetProperty($gw, 'FaultPassword', '');
IPS_ApplyChanges($gw);

// ------------------------------------------------------------------ 21. Build 15: energy, own meter, costs, boiler, messages
// Pure functions: defrost, costs, history, 7 days, own meter
$t = mktime(10, 0, 0, 5, 10, 2027);
$v0 = ['boiler.nrgtotal' => 100.0, 'boiler.metertotal' => 30.0, 'boiler.nrgdefrost' => 4.0, 'boiler.totalcompstarts' => 10, 'boiler.uptimecompheating' => 600];
$s = EMSESPStats::Update('hp', [], $v0, $t, 30.0, 5.0);
$v1 = ['boiler.nrgtotal' => 120.0, 'boiler.metertotal' => 35.0, 'boiler.nrgdefrost' => 5.0] + $v0;
$s = EMSESPStats::Update('hp', $s, $v1, $t + 3600, 30.0, 7.0);
$r = EMSESPStats::Compute('hp', $s, $v1);
check('Abtauen heute 1 kWh, Anteil 5 %', $r['defrost_day'] === 1.0 && $r['defrostshare_day'] === 5.0, json_encode($r));
check('Kosten 5 kWh × 30 ct = 1,50 €', $r['cost_day'] === 1.5 && $r['cost_month'] === 1.5, json_encode($r));
check('Verfügbar: Kosten nur mit Preis', EMSESPStats::Available('hp', $v1, true)['Cost'] === true && EMSESPStats::Available('hp', $v1, false)['Cost'] === false);
// next day: day closed into the history
$v2 = ['boiler.nrgtotal' => 160.0, 'boiler.metertotal' => 45.0] + $v1;
$s = EMSESPStats::Update('hp', $s, $v2, mktime(0, 0, 5, 5, 11, 2027), 30.0, 3.0);
check('Tag im Verlauf: Wärme 60, Strom 15, Ø 6° außen', ($s['days'][0]['d'] ?? '') === '2027-05-10' && $s['days'][0]['heat'] == 60 && $s['days'][0]['power'] == 15 && $s['days'][0]['out'] == 6, json_encode($s['days'] ?? []));
check('Monat summiert', ($s['months'][0]['d'] ?? '') === '2027-05' && $s['months'][0]['heat'] === 60.0);
$v3 = ['boiler.nrgtotal' => 180.0, 'boiler.metertotal' => 50.0] + $v2;
$r = EMSESPStats::Compute('hp', $s, $v3);
check('7 Tage: (60 + 20) ÷ (15 + 5)', $r['cop_7d'] === 4.0, json_encode($r['cop_7d'] ?? null));
$tile = EMSESPStats::Tile('hp', $s, $v3);
check('Kachel: Tage gestern + heute, Gesamt aus Zählern', count($tile['history']['days']) === 2 && $tile['history']['days'][1]['heat'] === 20.0 && $tile['periods']['total']['heat'] === 180.0, json_encode($tile['history']['days']));
// own meter: electricity from it, heat pump as comparison
$e0 = $v3 + [EMSESPStats::EXT_KEY => 1000.0];
$s2 = EMSESPStats::Update('hp', [], $e0, $t);
$e1 = ['boiler.nrgtotal' => 190.0, 'boiler.metertotal' => 52.0, EMSESPStats::EXT_KEY => 1003.0] + $e0;
$r = EMSESPStats::Compute('hp', EMSESPStats::Update('hp', $s2, $e1, $t + 600), $e1);
check('Eigener Zähler: 10 ÷ 3, laut WP 10 ÷ 2', $r['cop_day'] === round(10 / 3, 2) && $r['copwp_day'] === 5.0 && $r['powerwp_day'] === 2.0 && $r['power_day'] === 3.0, json_encode($r));
check('Ohne eigenen Zähler keine „laut WP“-Werte', !isset(EMSESPStats::Compute('hp', $s, $v3)['copwp_day']));
check('Vergleich nur mit eigenem Zähler verfügbar', EMSESPStats::Available('hp', $e1)['Compare'] === true && EMSESPStats::Available('hp', $v3)['Compare'] === false);
// own meter chosen, changed and removed within a period (Build 16)
$x = mktime(10, 0, 0, 12, 22, 2026);
$hp = fn(float $heat, float $wp, ?float $ext = null, int $id = 1) => ['boiler.nrgtotal' => $heat, 'boiler.metertotal' => $wp] + ($ext === null ? [] : [EMSESPStats::EXT_KEY => $ext, EMSESPStats::EXT_ID => $id]);
$m0 = EMSESPStats::Update('hp', [], $hp(100, 30), $x, 30.0);
$m1 = EMSESPStats::Update('hp', $m0, $hp(400, 120), $x + 100, 30.0);
$m2 = EMSESPStats::Update('hp', $m1, $hp(400, 120, 150), $x + 200, 30.0);
$r = EMSESPStats::Compute('hp', $m2, $hp(400, 120, 150));
check('Zähler mitten im Zeitraum gewählt: Arbeitszahl springt nicht', $r['cop_day'] === 3.33 && $r['cop_year'] === 3.33, json_encode($r));
check('Kosten springen beim Umstellen nicht', $r['cost_day'] === 27.0, json_encode($r['cost_day']));
$m3 = EMSESPStats::Update('hp', $m2, $hp(433, 130, 161), $x + 300, 30.0);
$r = EMSESPStats::Compute('hp', $m3, $hp(433, 130, 161));
check('Danach zählt der eigene Zähler: 333 ÷ (90 + 11)', $r['power_day'] === 101.0 && $r['cop_month'] === 3.3 && $r['cop_7d'] === 3.3 && $r['cost_day'] === 30.3, json_encode($r));
check('Gesamt bleibt laut Wärmepumpe', $r['cop_total'] === round(433 / 130, 2), json_encode($r['cop_total']));
$m4 = EMSESPStats::Update('hp', $m3, $hp(433, 130, 9000, 2), $x + 400, 30.0);
check('Anderer Zähler: kein Sprung', EMSESPStats::Compute('hp', $m4, $hp(433, 130, 9000, 2))['power_day'] === 101.0);
$m5 = EMSESPStats::Update('hp', $m4, $hp(433, 130), $x + 500, 30.0);
$m5 = EMSESPStats::Update('hp', $m5, $hp(443, 133), $x + 600, 30.0);
check('Zähler entfernt: weiter laut Wärmepumpe', EMSESPStats::Compute('hp', $m5, $hp(443, 133))['power_day'] === 104.0);
$m6 = EMSESPStats::Update('hp', $m5, $hp(450, 135), $x + 86400, 30.0);
check('Neuer Tag beginnt bei 0, Vortag im Verlauf', EMSESPStats::Compute('hp', $m6, $hp(450, 135))['power_day'] === 0.0 && $m6['days'][0]['power'] == 106, json_encode($m6['days']));
$old = $m3; // state of Build 15: no counted electricity yet, meter already chosen
foreach (['day', 'month', 'year'] as $period) {
    unset($old[$period]['power']);
}
unset($old['powerSource'], $old['powerLast'], $old['costSource']);
$old = EMSESPStats::Update('hp', $old, $hp(433, 130, 161), $x + 700, 30.0);
check('Stand aus Build 15 korrigiert sich', EMSESPStats::Compute('hp', $old, $hp(433, 130, 161))['cop_year'] === 3.33);
// boiler: energy input and burner
$b0 = ['boiler.meterheat' => 20000.0, 'boiler.dhw.meter' => 8000.0, 'boiler.burnstarts' => 5000, 'boiler.burnworkmin' => 90000, 'boiler.gasmeterheat' => 1.0];
$sb = EMSESPStats::Update('boiler', [], $b0, $t, 12.0);
$b1 = ['boiler.meterheat' => 20010.5, 'boiler.dhw.meter' => 8002.0, 'boiler.burnstarts' => 5004, 'boiler.burnworkmin' => 90016] + $b0;
$sb = EMSESPStats::Update('boiler', $sb, $b1, $t + 3600, 12.0);
$r = EMSESPStats::Compute('boiler', $sb, $b1);
check('Kessel: Energieeinsatz 10,5 + 2 (Messung vor Gaszähler)', $r['fuelheat_day'] === 10.5 && $r['fueldhw_day'] === 2.0 && $r['fuel_day'] === 12.5, json_encode($r));
check('Kessel: Brennerstarts 4, Laufzeit 4 min', $r['starts_day'] === 4 && $r['runtime_day'] === 4.0);
check('Kessel: Kosten 12,5 kWh × 12 ct', $r['cost_day'] === 1.5, json_encode($r['cost_day'] ?? null));
check('Kessel: keine Arbeitszahl', !isset($r['cop_day']) && EMSESPStats::Available('boiler', $b1, true) === ['Fuel' => true, 'Cost' => true, 'Cycles' => true]);
check('Wechsel der Art: Neubeginn', !isset(EMSESPStats::Update('hp', $sb, $v0, $t + 7200)['days']) && EMSESPStats::Update('hp', $sb, $v0, $t + 7200)['kind'] === 'hp');

// In the modules: Stefan's heat pump with own meter and price
$meter = Stub::NewID();
Stub::$objects[$meter] = ['type' => 'variable', 'parent' => 0, 'name' => 'Shelly WP Energie', 'ident' => '', 'vtype' => 2, 'value' => 500.0, 'pos' => 0, 'profile' => []];
$power = Stub::NewID();
Stub::$objects[$power] = ['type' => 'variable', 'parent' => 0, 'name' => 'Shelly WP Leistung', 'ident' => '', 'vtype' => 2, 'value' => 1912.0, 'pos' => 0, 'profile' => []];
$f = form($heat);
check('Auswertung: Zähler-Felder bei der Wärmepumpe', findItem($f['elements'], 'ExtMeter') !== null && findItem($f['elements'], 'EvalFuel') === null);
check('Kosten gesperrt ohne Preis', (findItem($f['elements'], 'EvalCost')['enabled'] ?? true) === false && str_contains(findItem($f['elements'], 'EvalCost')['caption'], 'Preis unten eintragen'));
check('Takt-Warnung eigenes Feld mit Vorschlag 10 min', item($f, 'CyclesPanel') !== null && str_contains(findItem($f['elements'], 'CyclesMinutesInfo')['caption'], '10 min'));
IPS_SetProperty($heat, 'ExtMeter', $meter);
IPS_SetProperty($heat, 'ExtPower', $power);
IPS_SetProperty($heat, 'Price', 30.0);
IPS_SetProperty($heat, 'EvalCost', true);
IPS_SetProperty($heat, 'EvalCompare', true);
IPS_SetProperty($heat, 'CyclesMinutes', 10);
IPS_ApplyChanges($heat);
check('Einstellungen im Gateway', (json_decode(Stub::$instances[$gw]->__getAttr('HeatSettings'), true)['ExtMeter'] ?? 0) === $meter);
check('Zähler als Referenz angemeldet', in_array($meter, Stub::$instances[$heat]->__references(), true) && in_array($power, Stub::$instances[$heat]->__references(), true));
receive($gw, 'ems-esp/boiler_data', ['nrgtotal' => 520.0]);
Stub::$objects[$meter]['value'] = 502.0;
receive($gw, 'ems-esp/boiler_data', ['nrgtotal' => 528.0]);
$f = form($heat);
check('Kosten und Vergleich freigegeben', (findItem($f['elements'], 'EvalCost')['enabled'] ?? true) === true && (findItem($f['elements'], 'EvalCompare')['enabled'] ?? true) === true);
check('Kosten heute 2 kWh × 30 ct', row($f, 'Values', 'calc.cost_day')['Value'] === '0,60 €', json_encode(row($f, 'Values', 'calc.cost_day')));
check('Vergleich: Strom laut Wärmepumpe', row($f, 'Values', 'calc.powerwp_day') !== null);
$t = tileData($gw);
check('Kachel: Leistung vom Zähler, „gemessen“', $t['p'] == 1912 && str_contains($t['sub'], 'gemessen'), $t['sub']);
check('Kachel: Seite Energie mit eigenem Zähler und Preis', ($t['energy']['kind'] ?? '') === 'hp' && $t['energy']['ext'] === true && $t['energy']['price'] === true && isset($t['energy']['periods']['total']['heat']));
check('Kachel: Heute mit Laufzeit, Takten (unter 10 min)', isset($t['today']['runtime']) && $t['today']['kind'] === 'hp');
// Gateway: messages in one place
$f = form($gw);
check('Gateway: Benachrichtigungen nur Ziele', !str_contains(json_encode(item($f, 'NotifyPanel')), 'OfflinePush') && str_contains(json_encode(item($f, 'MessagesPanel')), 'OfflinePush'));
check('Übersicht nennt Takten im Bereich', str_contains(json_encode(item($f, 'MessagesPanel'), JSON_UNESCAPED_UNICODE), 'Takten  ·  Bereich') && str_contains(json_encode(item($f, 'MessagesPanel'), JSON_UNESCAPED_UNICODE), 'unter 10 min je Start'), json_encode(item($f, 'MessagesPanel'), JSON_UNESCAPED_UNICODE));
check('Knopf öffnet den Bereich', (findItem($f['elements'], 'OpenHeatArea')['objectID'] ?? 0) === $heat);

// A gas boiler (ralf): own gateway, no heat pump keys
$gw2 = Stub::CreateInstance('EMSESPTest');
receive($gw2, 'ems-esp/status', 'online');
receive($gw2, 'ems-esp/boiler_data', ['curflowtemp' => 30.2, 'rettemp' => 29.6, 'syspress' => 1.5, 'curburnpow' => 0, 'outdoortemp' => 6.1,
    'burnstarts' => 31234, 'burnworkmin' => 812345, 'meterheat' => 20873.0, 'servicecode' => '-H', 'servicecodenumber' => 200,
    'dhw' => ['curtemp' => 53.4, 'meter' => 8749.0]]);
$heat2 = area($gw2, 'Heat');
$f = form($heat2);
check('Kessel: Energieeinsatz statt Arbeitszahl, keine Zähler-Felder', findItem($f['elements'], 'EvalFuel') !== null && findItem($f['elements'], 'EvalCop') === null && findItem($f['elements'], 'ExtMeter') === null);
check('Kessel: Preis heißt Energiepreis, Takten 5 min', str_contains(json_encode($f, JSON_UNESCAPED_UNICODE), 'Energiepreis (Gas oder Öl je kWh)') && str_contains(findItem($f['elements'], 'CyclesMinutesInfo')['caption'], '5 min'));
receive($gw2, 'ems-esp/boiler_data', ['meterheat' => 20875.5, 'burnstarts' => 31237, 'burnworkmin' => 812354, 'dhw' => ['meter' => 8750.0]]);
check('Kessel: Liste mit Energieeinsatz und Brennerstarts', row(form($heat2), 'Values', 'calc.fuel_day')['Value'] === '3,50 kWh' && row(form($heat2), 'Values', 'calc.starts_day')['Name'] === 'Brennerstarts heute · berechnet', json_encode(row(form($heat2), 'Values', 'calc.starts_day'), JSON_UNESCAPED_UNICODE));
$t = tileData($gw2);
check('Kessel-Kachel: Heute Energieeinsatz, Seite Energie', ($t['today']['kind'] ?? '') === 'boiler' && $t['today']['fuel'] === 3.5 && $t['energy']['kind'] === 'boiler', json_encode($t['today']));
setProp($heat2, 'CyclesMinutes', 5);
receive($gw2, 'ems-esp/boiler_data', ['burnstarts' => 31238, 'burnworkmin' => 812356]);
check('Kessel taktet: Warnung (4 Starts, Ø 2,8 min)', logs('[WARNING] Brenner: heute im Schnitt nur 3 min je Start (4 Starts, Warnung unter 5 min)') === 1, implode(' | ', array_slice(Stub::$log, -3)));
file_put_contents(sys_get_temp_dir() . '/emsesp_tile_boiler.html', Stub::$instances[$gw2]->GetVisualizationTile());
file_put_contents(sys_get_temp_dir() . '/emsesp_tile.html', Stub::$instances[$gw]->GetVisualizationTile());

// ------------------------------------------------------------------ 22. translations
check('Keine fehlenden Übersetzungen', Stub::$missingTranslations === [], implode(' | ', array_keys(Stub::$missingTranslations)));

echo "$passed Prüfungen bestanden, $failed fehlgeschlagen" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
