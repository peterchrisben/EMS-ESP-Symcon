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
check('Versionszeile unten', str_contains(end($f['actions'])['caption'], 'EMS-ESP 1.1 (Build 27)'), end($f['actions'])['caption']);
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
check('Bereichsliste ohne Schlüssel', array_column(rows($f, 'Areas'), 'Area') === ['Wärmepumpe', 'Warmwasser', 'Sensoren des Gateways', 'Auswertung'], implode(',', array_column(rows($f, 'Areas'), 'Area')));
check('Noch keine Bereichs-Instanz', rows($f, 'Areas')[0]['Instance'] === '– noch keiner');
check('Hinweis auf API-Schlüssel', str_contains(item($f, 'AreasInfo')['caption'], 'API-Schlüssel'));
check('Adresse automatisch', str_contains(item($f, 'HostInfo')['caption'], '192.168.0.105'));
check('Systembereich', str_contains(item($f, 'SystemPanel')['caption'], '3.10.0-dev.32'), item($f, 'SystemPanel')['caption']);
check('Keine langen Beschriftungen (Gateway)', longCaptions($f) === [], implode(' | ', longCaptions($f)));
check('Keine alten Variablen gemeldet', item($f, 'OldVariables') === null);

$rowsCfg = configRows($cfg);
check('Konfigurator: Bereiche', array_keys($rowsCfg) === ['Wärmepumpe', 'Warmwasser', 'Sensoren des Gateways', 'Auswertung'], implode(',', array_keys($rowsCfg)));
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
check('Bereiche mit Schlüssel', array_column(rows($f, 'Areas'), 'Area') === ['Wärmepumpe', 'Warmwasser', 'Heizkreis 1', 'Heizkreis 2', 'Regler', 'Sensoren des Gateways', 'Auswertung'], implode(',', array_column(rows($f, 'Areas'), 'Area')));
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
// Right after the installation the gateway is not ready yet: the open form loads again by itself (Stefan 25.12.)
Stub::$parentActive = false;
$waiting = form($c2);
check('Konfigurator wartet auf das Gateway', str_starts_with($waiting['actions'][0]['caption'], 'Warte auf das EMS-ESP Gateway'), $waiting['actions'][0]['caption']);
Stub::$parentActive = true;
IPS_ApplyChanges($c2);
check('Konfigurator beobachtet das Gateway', in_array(IM_CHANGESTATUS, Stub::$instances[$c2]->GetMessageList()[$g2] ?? [], true));
$reloads = Stub::$instances[$c2]->reloads;
Stub::$instances[$c2]->MessageSink(time(), $g2, IM_CHANGESTATUS, [102, 201]);
check('Konfigurator lädt nach, sobald das Gateway bereit ist', Stub::$instances[$c2]->reloads === $reloads + 1);
receive($g2, 'ems-esp/boiler_data', ['syspress' => 1.4]);
check('Werte allein laden das Fenster nicht neu', Stub::$instances[$c2]->reloads === $reloads + 1);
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
/** Archives a variable (as counter) with values from the past: [time => value]. */
function archive(int $id, array $values, bool $counter = true): void
{
    Stub::$archived[$id] = true;
    Stub::$counter[$id] = $counter;
    Stub::$raw[$id] = $values;
}
/** A message like in reality: variables follow, the archive logs them, a minute later the evaluation reads it. */
function feed(int $gw, array $payload = []): void
{
    Stub::$instances[$gw]->TestBuffer('StatsCache', '');
    receive($gw, 'ems-esp/boiler_data', $payload);
    foreach (Stub::$raw as $id => $values) {
        Stub::$raw[$id][time()] = Stub::$objects[$id]['value'];
    }
    Stub::$instances[$gw]->TestBuffer('StatsCache', '');
    Stub::$instances[$gw]->TestBuffer('TileArchive', '');
    receive($gw, 'ems-esp/boiler_data', $payload);
}
/** Free variable for the tests of the pure functions. */
function loose(array $values, bool $counter = true): int
{
    $id = Stub::NewID();
    Stub::$objects[$id] = ['type' => 'variable', 'parent' => 0, 'name' => 'Test', 'ident' => '', 'vtype' => 2, 'value' => end($values), 'pos' => 0, 'profile' => []];
    archive($id, $values, $counter);
    return $id;
}
function evaluate(string $kind, array $values, array $ids, int $now, array $price = [], int $outside = 0, array &$costs = []): array
{
    return EMSESPStats::Evaluate($kind, $values, $ids, new EMSESPArchive($now), $now, $price, $outside, $costs);
}
$at = fn(string $text): int => strtotime($text);
$now = $at('2027-05-11 12:30');
// heat and electricity archived since last year; 9 May: 40/10, 10 May: 60/15, today 20/5
$h = loose([$at('2026-12-30 12:00') => 1000.0, $at('2026-12-31 12:00') => 1010.0, $at('2027-04-20 12:00') => 1110.0, $at('2027-05-09 12:00') => 1150.0, $at('2027-05-10 12:00') => 1210.0, $at('2027-05-11 10:00') => 1230.0]);
$w = loose([$at('2026-12-30 12:00') => 300.0, $at('2026-12-31 12:00') => 303.0, $at('2027-04-20 12:00') => 333.0, $at('2027-05-09 12:00') => 343.0, $at('2027-05-10 12:00') => 358.0, $at('2027-05-11 10:00') => 363.0]);
$v = ['boiler.nrgtotal' => 1230.0, 'boiler.metertotal' => 363.0];
$ids = ['boiler.nrgtotal' => $h, 'boiler.metertotal' => $w];
$e = evaluate('hp', $v, $ids, $now, ['fixed' => 30.0]);
$r = $e['Results'];
check('Archiv: heute 20 ÷ 5, Monat 120 ÷ 30, Jahr 220 ÷ 60', $r['cop_day'] === 4.0 && $r['heat_month'] === 120.0 && $r['power_month'] === 30.0 && $r['heat_year'] === 220.0 && $r['power_year'] === 60.0, json_encode($r));
check('Archiv: 7 Tage 120 ÷ 30', $r['cop_7d'] === 4.0);
check('Gesamt direkt vom EMS-ESP', $r['cop_total'] === round(1230 / 363, 2));
check('Kosten fester Preis: 5 / 30 / 60 kWh × 30 ct', $r['cost_day'] === 1.5 && $r['cost_month'] === 9.0 && $r['cost_year'] === 18.0, json_encode($r));
$hist = $e['Tile']['history'];
check('Verlauf aus dem Archiv: 7 Tage, 6 Monate, 2 Jahre', count($hist['days']) === 7 && count($hist['months']) === 6 && count($hist['years']) === 2 && $hist['days'][5]['heat'] === 60.0 && $hist['years'][0]['heat'] === 10.0 && $hist['days'][6]['now'], json_encode($hist['months']));
// corrected in the archive → corrected in the evaluation
$raw = Stub::$raw[$h];
Stub::$raw[$h][$at('2027-05-10 12:00')] = 1160.0;
Stub::$raw[$h][$at('2027-05-11 10:00')] = 1180.0;
check('Korrektur im Archiv wirkt sofort', evaluate('hp', $v, $ids, $now)['Results']['heat_month'] === 70.0);
Stub::$raw[$h] = $raw;
// not archived, as standard, not created: nothing except "total"
Stub::$archived[$w] = false;
$e = evaluate('hp', $v, $ids, $now, ['fixed' => 30.0]);
check('Nicht archiviert: nur „gesamt“, keine Kosten, kein Verlauf', array_keys($e['Results']) === ['cop_total'] && $e['Tile']['history'] === ['days' => [], 'months' => [], 'years' => []] && $e['Tile']['periods']['day'] === [], json_encode($e['Results']));
check('Zustand je Zähler', $e['Counters']['power'] === [['boiler.metertotal', 'off']] && $e['Counters']['heat'] === [['boiler.nrgtotal', 'ok']], json_encode($e['Counters']));
Stub::$archived[$w] = true;
Stub::$counter[$w] = false;
check('Als Standard archiviert zählt nicht', evaluate('hp', $v, $ids, $now)['Counters']['power'][0][1] === 'type');
Stub::$counter[$w] = true;
check('Nicht angelegt', evaluate('hp', $v, ['boiler.nrgtotal' => $h], $now)['Counters']['power'][0][1] === 'missing');
// own meter archived only since yesterday 14:20: heat and electricity over the same time
$x = loose([$at('2027-05-10 14:20') => 9000.0, $at('2027-05-10 16:00') => 9002.0, $at('2027-05-11 10:00') => 9006.0]);
Stub::$raw[$h][$at('2027-05-10 16:30')] = 1217.0;
Stub::$raw[$h][$at('2027-05-11 10:00')] = 1233.0;
$ve = $v + [EMSESPStats::EXT_KEY => 9006.0];
$r = evaluate('hp', $ve, $ids + [EMSESPStats::EXT_KEY => $x], $now)['Results'];
check('Eigener Zähler später archiviert: gleicher Zeitraum (23 ÷ 6), kein Sprung', $r['cop_day'] === 4.0 && $r['heat_month'] === 23.0 && $r['power_month'] === 6.0 && $r['cop_year'] === round(23 / 6, 2), json_encode($r));
check('Eigener Zähler: gesamt laut Wärmepumpe', $r['cop_total'] === round(1230 / 363, 2) && $r['copwp_day'] === 3.2 && $r['powerwp_day'] === 5.0, json_encode($r));
Stub::$archived[$x] = false;
check('Eigener Zähler nicht archiviert: keine Werte', !isset(evaluate('hp', $ve, $ids + [EMSESPStats::EXT_KEY => $x], $now)['Results']['cop_day']));
Stub::$raw[$h] = $raw;
// price variable: each hour with its price
$p = loose([$at('2027-05-10 12:00') => 0.20, $at('2027-05-11 10:00') => 0.40, $at('2027-05-11 12:00') => 0.10], false);
$price = ['var' => $p, 'factor' => 100, 'now' => 10.0];
$costs = [];
$r = evaluate('hp', $v, $ids, $now, $price, 0, $costs)['Results'];
check('Preis-Variable: heute 5 × 40 ct, Monat dazu 15 × 20 ct', $r['cost_day'] === 2.0 && $r['cost_month'] === 5.0, json_encode($r));
check('Preis-Variable: zweiter Aufruf gleich', evaluate('hp', $v, $ids, $now, $price, 0, $costs)['Results']['cost_month'] === 5.0);
Stub::$archived[$p] = false;
check('Preis-Variable nicht archiviert: keine Kosten', !isset(evaluate('hp', $v, $ids, $now, $price)['Results']['cost_day']));
// further counter only needed once it has counted
$v2 = $v + ['boiler.nrgheat' => 1.0, 'boiler.meterheat' => 1.0, 'boiler.metereheatheat' => 0, 'boiler.dhw.nrg' => 1.0, 'boiler.dhw.meter' => 1.0];
check('E-Heizer mit 0 wird nicht verlangt', count(evaluate('hp', $v2, $ids, $now)['Counters']['heatPower']) === 1 && count(evaluate('hp', ['boiler.metereheatheat' => 3] + $v2, $ids, $now)['Counters']['heatPower']) === 2);
$whole = ['boiler.nrgsupptotal' => 471, 'boiler.nrgconstotal' => 145];
check('Ersatzzähler (ganze kWh)', evaluate('hp', $whole, [], $now)['Results']['cop_total'] === round(471 / 145, 2));
check('Getrennt nicht verfügbar ohne Warmwasser-Zähler', EMSESPStats::Available('hp', $v + ['boiler.totalcompstarts' => 1, 'boiler.uptimecompheating' => 1]) === ['Cop' => true, 'Split' => false, 'Energy' => true, 'Defrost' => false, 'Cost' => false, 'Compare' => false, 'Cycles' => true]);
// boiler
$b = [loose([$at('2027-05-10 12:00') => 20000.0, $at('2027-05-11 08:00') => 20010.5]), loose([$at('2027-05-10 12:00') => 8000.0, $at('2027-05-11 08:00') => 8002.0]), loose([$at('2027-05-10 12:00') => 5000, $at('2027-05-11 08:00') => 5004]), loose([$at('2027-05-10 12:00') => 90000, $at('2027-05-11 08:00') => 90016])];
$vb = ['boiler.meterheat' => 20010.5, 'boiler.dhw.meter' => 8002.0, 'boiler.burnstarts' => 5004, 'boiler.burnworkmin' => 90016, 'boiler.gasmeterheat' => 1.0];
$r = evaluate('boiler', $vb, ['boiler.meterheat' => $b[0], 'boiler.dhw.meter' => $b[1], 'boiler.burnstarts' => $b[2], 'boiler.burnworkmin' => $b[3]], $now, ['fixed' => 12.0])['Results'];
check('Kessel: Energieeinsatz, Starts, Laufzeit, Kosten', $r['fuel_day'] === 12.5 && $r['fuelheat_day'] === 10.5 && $r['starts_day'] === 4 && $r['runtime_day'] === 4.0 && $r['cost_day'] === 1.5 && !isset($r['cop_day']), json_encode($r));
Stub::$raw = [];

// In the modules: Stefan's heat pump. Up to build 17 the evaluation lay in the area "Wärmepumpe"
check('Wärmepumpe: Hinweis statt Auswertung', item(form($heat), 'EvalHint') !== null && item(form($heat), 'ArchivePanel') === null && item(form($heat), 'WarningsHint') === null && item(form($heat), 'Price') === null);
Stub::$objects[$oldCop = Stub::NewID()] = ['type' => 'variable', 'parent' => $heat, 'name' => 'Meine Arbeitszahl', 'ident' => 'calc_cop_day', 'vtype' => 2, 'value' => 1.0, 'pos' => 77, 'profile' => [], 'action' => 0, 'changed' => 1, 'updated' => 1];
Stub::$objects[$oldTotal = Stub::NewID()] = ['type' => 'variable', 'parent' => $heat, 'name' => 'Arbeitszahl gesamt', 'ident' => 'calc_cop_total', 'vtype' => 2, 'value' => 1.0, 'pos' => 78, 'profile' => [], 'action' => 0, 'changed' => 1, 'updated' => 1];
IPS_SetProperty($heat, 'Price', 28.5);
IPS_ApplyChanges($heat);
receive($gw, 'ems-esp/boiler_data', ['syspress' => 1.5]);
check('Vor dem Umzug: alte Werte laufen weiter', val($heat, 'calc_cop_total') === 3.23 && vid($heat, 'calc_cop_day') === $oldCop, json_encode(val($heat, 'calc_cop_total')));
// Warned today in the area "Wärmepumpe" already (attribute of build 17): the gateway learns it when the area starts
$warnedToday = ['day' => date('Y-m-d'), 'starts' => 5];
Stub::$instances[$heat]->__setAttr('StartsWarned', json_encode($warnedToday));
IPS_ApplyChanges($heat);
$configurator = Stub::CreateInstance('EMSESPConfigurator', [], 0, $gw);
$create = configRows($configurator)['Auswertung']['create'] ?? null;
check('Konfigurator bietet „Auswertung“ mit den alten Einstellungen an', $create !== null && $create['configuration']['Area'] === 'Eval' && $create['configuration']['Price'] === 28.5, json_encode($create));
$eval = Stub::CreateInstance('EMSESPArea', $create['configuration'], 0, $gw);
check('Umzug: gleiche ID, Name und Position bleiben', vid($eval, 'calc_cop_day') === $oldCop && vid($eval, 'calc_cop_total') === $oldTotal && vid($heat, 'calc_cop_day') === 0 && IPS_GetName($oldCop) === 'Meine Arbeitszahl' && Stub::$objects[$oldCop]['pos'] === 77);
check('Umzug: heute schon gewarnt liegt beim Gateway', json_decode(Stub::$instances[$gw]->__getAttr('StartsWarned'), true) === $warnedToday && Stub::$instances[$heat]->__getAttr('StartsWarned') === '{}', Stub::$instances[$gw]->__getAttr('StartsWarned'));
IPS_SetProperty($eval, 'StartsWarning', 1); // set in the area up to build 24: still in force
IPS_ApplyChanges($eval);
$checkWarnings = new ReflectionMethod('EMSESPGateway', 'CheckWarnings');
$checkWarnings->setAccessible(true);
$stats = function (int $starts, float $runtime, string $day = '') use ($gw, $checkWarnings): void {
    $checkWarnings->invoke(Stub::$instances[$gw], ['starts_day' => $starts, 'runtime_day' => $runtime], $day !== '' ? $day : date('Y-m-d'));
};
$warnings = logs('gestartet');
$stats(10, 91.0);
check('Umzug: keine zweite Warnung am selben Tag', logs('gestartet') === $warnings && json_decode(Stub::$instances[$gw]->__getAttr('StartsWarned'), true)['starts'] === 10 && logs('im Schnitt nur') === 0, Stub::$instances[$gw]->__getAttr('StartsWarned'));
Stub::$instances[$gw]->__setAttr('StartsWarned', '{}');
IPS_SetProperty($eval, 'StartsWarning', 0);
IPS_ApplyChanges($eval);
check('Umzug: nur was vorher da war', count(array_filter(vars($eval), fn($i) => str_starts_with($i, 'calc_'))) === 2, json_encode(vars($eval)));
check('Einstellungen kommen jetzt von der Auswertung', json_decode(Stub::$instances[$gw]->__getAttr('HeatSettings'), true)['Instance'] === $eval);
IPS_ApplyChanges($heat);
check('Wärmepumpe redet nicht mehr mit', json_decode(Stub::$instances[$gw]->__getAttr('HeatSettings'), true)['Instance'] === $eval && Stub::$instances[$heat]->__getAttr('StatsMoved') === true);
$open = item(form($heat), 'EvalOpen');
check('Wärmepumpe: Knopf öffnet die Auswertung', ($open['objectID'] ?? 0) === $eval && $open['caption'] === 'Auswertung öffnen', json_encode($open));
// After a restart the values are missing for a moment: nothing may be deleted
Stub::$instances[$gw]->TestBuffer('Values', '{}');
$restart = new ReflectionProperty('EMSESPGateway', 'values');
$restart->setAccessible(true);
$kept = $restart->getValue(Stub::$instances[$gw]);
$restart->setValue(Stub::$instances[$gw], null);
IPS_ApplyChanges($eval);
check('Neustart ohne Werte: Variablen bleiben', vid($eval, 'calc_cop_day') === $oldCop);
$restart->setValue(Stub::$instances[$gw], $kept);
Stub::$instances[$gw]->TestBuffer('Values', json_encode($kept));
IPS_SetName($oldCop, 'Arbeitszahl heute');
// After an update the area can start before the gateway is ready: it comes back with the next message (Stefan 23.12.)
Stub::$objects[$eval]['status'] = 201;
receive($gw, 'ems-esp/boiler_data', ['syspress' => 1.6]);
check('Auswertung kommt nach „Keine Verbindung“ von selbst zurück', Stub::$objects[$eval]['status'] === 102, (string) Stub::$objects[$eval]['status']);
IPS_SetProperty($eval, 'Price', 0.0);
$fresh = Stub::CreateInstance('EMSESPArea', ['Area' => 'Eval'], 0, Stub::CreateInstance('EMSESPTest'));
unset(Stub::$objects[$fresh], Stub::$instances[$fresh]);
IPS_ApplyChanges($eval);
$f = form($eval);
check('Auswertung: Abschnitte wie im Bild', array_values(array_filter(array_column($f['elements'], 'name'))) === ['Overview', 'ArchivePanel', 'PricePanel', 'WarningsHint', 'ResultsPanel', 'HowPanel'], json_encode(array_column($f['elements'], 'name')));
check('Kein Abschnitt in anderen Bereichen', item(form(area($gw, 'Hc1')), 'ArchivePanel') === null && item(form(area($gw, 'Hc1')), 'EvalHint') === null);
$panel = json_encode(item($f, 'ArchivePanel'), JSON_UNESCAPED_UNICODE);
check('Archiv: sagt, was fehlt, Knopf da', str_contains($panel, '✗ Gesamtenergie (Wärmepumpe) – nicht angelegt') && item($f, 'ArchiveButtonRow')['visible'] === true && str_contains(item($f, 'ArchivePanel')['caption'], 'fehlen'), $panel);
$calc = rows($f, 'Values');
check('Liste: nur berechnete Werte, mit Gruppe', array_filter($calc, fn($r) => !str_starts_with($r['Key'], 'calc.')) === [] && row($f, 'Values', 'calc.cop_day')['Group'] === 'Arbeitszahl' && row($f, 'Values', 'calc.cost_day') !== null && row($f, 'Values', 'calc.powerwp_day') === null, json_encode(array_column($calc, 'Key')));
check('Arbeitszahl gesamt sofort, heute „–“', row($f, 'Values', 'calc.cop_total')['Value'] === '3,23' && row($f, 'Values', 'calc.cop_day')['Value'] === '–');

// create the counters, archive them (last value yesterday), then the values of today
select($eval, array_fill_keys(['calc.cop_day', 'calc.cop_total', 'calc.starts_day', 'calc.runtime_day', 'calc.copheat_day', 'calc.copdhw_day'], true));
check('Angehakt: Variablen angelegt, ohne Archiv „–“ (0)', vid($eval, 'calc_starts_day') !== 0 && vid($eval, 'calc_cop_year') === 0 && val($eval, 'calc_cop_day') === 0.0 && val($eval, 'calc_starts_day') === 0);
$dhwArea = $dhw;
Stub::$instances[$eval]->RequestAction('ArchiveNow', '');
$made = [vid($heat, 'boiler_nrgtotal'), vid($heat, 'boiler_metertotal'), vid($heat, 'boiler_totalcompstarts'), vid($dhw, 'boiler_dhw_nrg'), vid($dhw, 'boiler_dhw_uptimecomp')];
check('Knopf: Zähler in ihren Bereichen angelegt und als Zähler archiviert', !in_array(0, $made, true) && array_filter($made, fn($id) => empty(Stub::$archived[$id]) || empty(Stub::$counter[$id])) === [], json_encode($made));
$out = vid($heat, 'boiler_outdoortemp');
check('Knopf: Kurven als Standard archiviert', !empty(Stub::$archived[$out]) && empty(Stub::$counter[$out]));
check('Knopf: Formular sofort ✓', str_starts_with(Stub::$instances[$eval]->__formFields()['ArchiveLine0']['caption'] ?? '', '✓') && Stub::$instances[$eval]->__formFields()['ArchivePanel']['caption'] === 'Archiv – alles archiviert' && Stub::$instances[$eval]->__formFields()['ArchiveButtonRow']['visible'] === false, json_encode(Stub::$instances[$eval]->__formFields(), JSON_UNESCAPED_UNICODE));
IPS_ApplyChanges($heat);
check('Archivierte Zähler bleiben, in der Liste angehakt', vid($heat, 'boiler_nrgtotal') === $made[0] && row(form($heat), 'Values', 'boiler.nrgtotal')['Show'] === true);
check('Abtauen nicht angehakt: nicht verlangt', vid($heat, 'boiler_nrgdefrost') === 0);
$yesterday = strtotime('today') - 7200;
foreach (Stub::$raw as $id => $values) {
    Stub::$raw[$id] = [$yesterday => Stub::$objects[$id]['value']];
}
feed($gw, [
    'nrgtotal' => 509.49, 'metertotal' => 154.94, 'nrgheat' => 449.02, 'meterheat' => 135.07,
    'totalcompstarts' => 21, 'uptimecompheating' => 2389,
    'dhw' => ['nrg' => 60.46, 'meter' => 19.86, 'uptimecomp' => 627]
]);
check('Arbeitszahl heute 38,4 ÷ 9,1', val($eval, 'calc_cop_day') === 4.22, var_export(val($eval, 'calc_cop_day'), true));
check('Starts heute (Integer)', val($eval, 'calc_starts_day') === 7 && Stub::$objects[vid($eval, 'calc_starts_day')]['vtype'] === 1);
$evaluated = json_decode(Stub::$instances[$gw]->ForwardData(json_encode(['Function' => 'Data', 'Area' => 'Eval'])), true)['Stats']['Results'] ?? [];
check('Heizen/Warmwasser getrennt: Monat und Jahr ohne Archivzeile des laufenden Zeitraums', ($evaluated['copheat_month'] ?? 0) > 0 && ($evaluated['copdhw_year'] ?? 0) > 0 && $evaluated['copheat_month'] === $evaluated['copheat_day'], json_encode($evaluated));
check('Laufzeit je Start 364 ÷ 7', val($eval, 'calc_runtime_day') === 52.0, var_export(val($eval, 'calc_runtime_day'), true));
check('Name ohne „berechnet“', IPS_GetName(vid($eval, 'calc_cop_day')) === 'Arbeitszahl heute');
check('0 wird als „–“ angezeigt', str_contains(Stub::$objects[vid($eval, 'calc_starts_day')]['profile']['INTERVALS'] ?? '', '"ConstantValue":"–"'));
check('Überblick: heute Starts und Arbeitszahl', str_contains(item(form($eval), 'Overview')['caption'], 'heute 7 Starts, Arbeitszahl 4,22'), item(form($eval), 'Overview')['caption']);
$f = form($eval);
check('Formular: archiviert', str_contains(json_encode(item($f, 'ArchivePanel')['items'], JSON_UNESCAPED_UNICODE), '✓ Gesamtenergie (Wärmepumpe) – als Zähler archiviert') && item($f, 'ArchivePanel')['expanded'] === false, json_encode(item($f, 'ArchivePanel'), JSON_UNESCAPED_UNICODE));
check('Getrennt an: Heizen 30 ÷ 7, Warmwasser 8,4 ÷ 2,1', row(form($eval), 'Values', 'calc.copheat_day')['Value'] === '4,29' && row(form($eval), 'Values', 'calc.copdhw_day')['Value'] === '4,00', json_encode(row(form($eval), 'Values', 'calc.copdhw_day')));
check('Modul speichert nichts', Stub::$instances[$gw]->__getAttr('Stats') === '{}');

// Warning about cycling: once a day, all-clear on the next day
check('Warnschwelle ab Werk aus', IPS_GetProperty($eval, 'StartsWarning') === 0 && logs('gestartet') === 0);
setProp($eval, 'StartsWarning', 5); // up to build 24: the old settings of the area stay in force until they are taken over
feed($gw, ['totalcompstarts' => 22]);
check('Warnung über der Schwelle', logs('[WARNING] Kompressor heute schon 7-mal gestartet (Warnung ab 5)') === 1, implode(' | ', array_slice(Stub::$log, -3)));
feed($gw, ['totalcompstarts' => 23]);
check('Nur einmal am Tag', logs('gestartet') === 1);
// Next day: the archive has everything so far on yesterday, the area warned yesterday
foreach (Stub::$raw as $id => $values) {
    Stub::$raw[$id] = [$yesterday => end($values)];
}
Stub::$instances[$gw]->__setAttr('StartsWarned', json_encode(['day' => '2000-01-01', 'starts' => 9]));
feed($gw, ['totalcompstarts' => 23]);
check('Neuer Tag: Erledigt-Meldung', logs('[NOTIFY] Kompressor: neuer Tag, die Starts werden wieder neu gezählt (gestern 9 Starts)') === 1 && val($eval, 'calc_starts_day') === 0, implode(' | ', array_slice(Stub::$log, -3)));
check('Neuer Tag: Arbeitszahl heute „–“', val($eval, 'calc_cop_day') === 0.0);
feed($gw, ['totalcompstarts' => 24]);
check('Erledigt nur einmal', logs('neuer Tag') === 1);

// Push messages: targets in the gateway, switch and own text at the warning (Build 10)
$visu = Stub::NewID();
Stub::$objects[$visu] = ['type' => 'instance', 'parent' => 0, 'name' => 'ERICHips (Kachel)', 'class' => 'Visualization', 'module' => '{B5B875BB-9B76-45FD-4E67-2607E45B3AC4}', 'status' => 102];
$wf = Stub::NewID();
Stub::$objects[$wf] = ['type' => 'instance', 'parent' => 0, 'name' => 'ERICHips', 'class' => 'WebFront', 'module' => '{3565B1F2-8F7B-4311-A4B6-1BF1D868F39E}', 'status' => 102];
$f = form($gw);
check('Gateway: Abschnitt Benachrichtigungen', item($f, 'PushVisu1') !== null && item($f, 'PushVisu2') !== null && item($f, 'PushResult') !== null);
check('Push-Schalter ab Werk aus, Standardtext', IPS_GetProperty($gw, 'StartsPush') === false && IPS_GetProperty($gw, 'ManyPush') === false && IPS_GetProperty($gw, 'StartsPushTitle') === 'Heizung taktet');
Stub::$instances[$gw]->RequestAction('TargetTest', json_encode([0, 0]));
check('Test-Push ohne Ziel: Hinweis', str_contains(Stub::$instances[$gw]->__formFields()['PushResult']['caption'] ?? '', 'kein Ziel'));
Stub::$instances[$gw]->RequestAction('TargetTest', json_encode([$visu, $wf]));
check('Test-Push an beide (Feldwerte vor dem Übernehmen)', count(Stub::$pushes) === 2 && Stub::$pushes[0][0] === 'visu' && Stub::$pushes[1][0] === 'webfront', json_encode(Stub::$pushes));
check('Ergebniszeile', str_starts_with(Stub::$instances[$gw]->__formFields()['PushResult']['caption'], 'Test gesendet an ERICHips (Kachel), ERICHips – '));
IPS_SetProperty($gw, 'PushVisu1', $visu);
IPS_ApplyChanges($gw);
check('Ziel als Referenz angemeldet', in_array($visu, Stub::$instances[$gw]->__references(), true));
check('Dialog mit Titel und Text unter „Meldungen“', str_contains(json_encode(item(form($gw), 'MessagesPanel')), '"StartsPushText"') && str_contains(json_encode(item(form($gw), 'MessagesPanel')), '"ManyPushText"') && findItem(form($eval)['elements'], 'StartsPush') === null);
Stub::$pushes = [];
Stub::$instances[$gw]->RequestAction('PushPreview', json_encode(['Starts', 'Takt!', '{Starts} Starts, Schwelle {Schwelle}, {Laufzeit}, AZ {Arbeitszahl}']));
check('Vorschau mit Platzhaltern', (Stub::$instances[$gw]->__formFields()['StartsPushPreview']['caption'] ?? '') === 'Vorschau: Takt! – 1 Starts, Schwelle 5, –, AZ –', Stub::$instances[$gw]->__formFields()['StartsPushPreview']['caption'] ?? '');
Stub::$instances[$gw]->RequestAction('PushDefault', 'Starts');
check('Standardtext zurück', (Stub::$instances[$gw]->__formFields()['StartsPushText']['value'] ?? '') === 'Im Schnitt nur {Laufzeit} je Start (Warnung unter {Minuten} min), heute {Starts} Starts.');
Stub::$instances[$gw]->RequestAction('PushTest', json_encode(['Starts', 'Test Takt', 'Heute {Starts}']));
check('Test aus dem Dialog über das Gateway', Stub::$pushes === [['visu', $visu, 'Test Takt', 'Heute 1']], json_encode(Stub::$pushes));
check('Test-Ergebnis im Dialog', str_starts_with(Stub::$instances[$gw]->__formFields()['StartsPushTestResult']['caption'] ?? '', 'Test gesendet an ERICHips (Kachel)'));
Stub::$pushes = [];
IPS_SetProperty($eval, 'StartsPush', true); // cycling only: must stay silent here
IPS_SetProperty($eval, 'ManyPush', true);
IPS_SetProperty($eval, 'ManyPushTitle', '');
IPS_ApplyChanges($eval);
feed($gw, ['totalcompstarts' => 30]);
check('Warnung als Push (leerer Titel → Standard)', Stub::$pushes === [['visu', $visu, 'Viele Starts', 'Heute 7 Starts (Warnung ab 5).']], json_encode(Stub::$pushes, JSON_UNESCAPED_UNICODE));
feed($gw, ['totalcompstarts' => 31]);
check('Push nur einmal am Tag', count(Stub::$pushes) === 1);
check('Meldung ohne Laufzeit: kein „im Schnitt –“', logs('7-mal gestartet (Warnung ab 5).') === 1 && logs('im Schnitt –') === 0, implode(' | ', array_slice(Stub::$log, -3)));

// Untick: the variable goes
select($eval, ['calc.cop_day' => false, 'calc.cop_total' => true, 'calc.starts_day' => true, 'calc.runtime_day' => true, 'calc.cost_day' => true]);
check('Häkchen weg: Variable weg, Zeile bleibt', vid($eval, 'calc_cop_day') === 0 && row(form($eval), 'Values', 'calc.cop_day')['Show'] === false);
check('Takt bleibt', vid($eval, 'calc_starts_day') !== 0);
check('Heizkosten ohne Preis: Hinweis', str_contains(json_encode(item(form($eval), 'ArchivePanel'), JSON_UNESCAPED_UNICODE), '✗ Preis – unten eintragen'));

// ------------------------------------------------------------------ 18. central unit, faults, fault code pack, maintenance, more push (Build 11)
// Pure functions with an invented pack (the real packs are the property of the manufacturers – not in the repo)
$pack = [
    'type' => 'faultpack', 'format' => 1, 'brand' => 'buderus', 'lang' => 'de', 'version' => 'test',
    'applies' => ['unbranded_with_boiler' => true],
    'classes' => ['A' => ['title' => 'Testklasse', 'severity' => 'warn'], '18' => ['title' => 'Testwartung', 'severity' => 'service']],
    'scopes' => ['hp' => ['name' => 'Testwärmepumpe', 'products' => [8]]],
    'codes' => [
        ['A11', 801, 'A', 'Allgemeiner Testfehler', 'Ursache 801', 'Maßnahme 801'],
        ['A11', 1183, 'A', 'Testfehler nur Wärmepumpe', 'Ursache 1183', 'Maßnahme 1183', '', 'hp'],
        ['H07', null, 'A', 'Test ohne Zusatzcode', '', ''],
        ['H03', 1013, '18', 'Testwartung fällig', '', '']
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
check('Neuer Schalter: Störung erledigt', findItem($f['elements'], 'FaultOverPush') !== null);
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
// Beginning and end of a fault are one entry (Build 22)
$faults = fn() => json_decode(Stub::$instances[$gw]->__getAttr('Faults'), true);
$code = fn(string $raw) => receive($gw, 'ems-esp/thermostat_data', ['lastcode' => $raw]);
$year = date('Y');
check('Zeitraum: besteht, vorbei, Dauer, ohne Uhr', EMSESPFaults::Span('A11(1) 24.12.2026 15:47 - now')['state'] === 'open'
    && EMSESPFaults::Span('A11(1) 24.12.2026 15:47-24.12.2026 16:01')['end'] === strtotime('2026-12-24 16:01')
    && EMSESPFaults::Span('A11(1) 24.12.2026 15:47 (12 min)')['end'] === strtotime('2026-12-24 15:59')
    && EMSESPFaults::Span('A11(1) 24.12.2026 15:47 - @uptime 55 min')['state'] === 'over'
    && EMSESPFaults::Span('A11(1) @uptime 12 - 55 min')['start'] === 0);
IPS_SetProperty($gw, 'FaultOverPush', true);
IPS_ApplyChanges($gw);
$n = count($faults());
$warned = logs('Störung gemeldet');
Stub::$pushes = [];
$code("A11(801) 23.12.$year 10:00 - now");
$r = rows(form($gw), 'FaultLog')[0];
check('Offene Störung: Stand, Art, rot', $r['State'] === 'besteht seit 23.12. 10:00' && $r['Kind'] === 'Störung' && $r['rowColor'] === '#FFC0C0', json_encode($r, JSON_UNESCAPED_UNICODE));
check('Offene Störung: eine Warnung, Push „seit“', logs('Störung gemeldet') === $warned + 1 && count(Stub::$pushes) === 2 && str_contains(Stub::$pushes[1][3], "seit 23.12.$year 10:00"), json_encode(Stub::$pushes, JSON_UNESCAPED_UNICODE));
check('Letzte Störung mit Stand', str_contains((string) val($gw, 'LastFault'), 'besteht seit 23.12. 10:00'), (string) val($gw, 'LastFault'));
check('Webinhalt: offene Zeile hervorgehoben', str_contains((string) val($gw, 'FaultLog'), '<tr class="open">'));
Stub::$pushes = [];
$code("A11(801) 23.12.$year 10:00-23.12.$year 10:20");
$r = rows(form($gw), 'FaultLog')[0];
check('Störung vorbei: derselbe Eintrag, erledigt', count($faults()) === $n + 1 && $r['State'] === 'erledigt 23.12. 10:20' && !isset($r['rowColor']), json_encode($r, JSON_UNESCAPED_UNICODE));
check('Störung vorbei: Erledigt-Meldung und eigener Push, keine neue Warnung', logs('[NOTIFY] Störung erledigt: Regler: A11 (801)') === 1 && logs('Störung gemeldet') === $warned + 1
    && count(Stub::$pushes) === 2 && str_contains(Stub::$pushes[1][3], 'ist erledigt'), json_encode(Stub::$pushes, JSON_UNESCAPED_UNICODE));
$code("A11(1183) 23.12.$year 11:00 - now");
$code("A11(801) 23.12.$year 12:00 - now");
check('Nächste Störung davor: Ende unbekannt', rows(form($gw), 'FaultLog')[1]['State'] === 'Ende unbekannt' && rows(form($gw), 'FaultLog')[0]['State'] === 'besteht seit 23.12. 12:00');
$code("A11(1183) 23.12.$year 11:00-23.12.$year 11:30");
check('Ende kommt doch noch', rows(form($gw), 'FaultLog')[1]['State'] === 'erledigt 23.12. 11:30' && count($faults()) === $n + 3);
Stub::$pushes = [];
$code("A11(801) 23.12.$year 10:00-23.12.$year 10:20");
check('Ältere Störung wieder angezeigt: nichts', count($faults()) === $n + 3 && Stub::$pushes === []);
$code("A11(801) 23.12.$year 12:00-23.12.$year 12:10");
// Maintenance code by the class of the pack
Stub::$pushes = [];
$count = val($gw, 'FaultCount');
$warned = logs('Störung gemeldet');
$due = logs('Wartung fällig (H03)');
receive($gw, 'ems-esp/boiler_data', ['maintenancemessage' => 'H00']);
$code("H03(1013) 23.12.$year 13:00 - now");
check('Wartungscode: Art Wartung, Push Wartung statt Störung', rows(form($gw), 'FaultLog')[0]['Kind'] === 'Wartung' && logs('Störung gemeldet') === $warned
    && logs('Wartung fällig (H03)') === $due + 1 && count(Stub::$pushes) === 2 && val($gw, 'FaultCount') === $count, json_encode(Stub::$pushes, JSON_UNESCAPED_UNICODE));
receive($gw, 'ems-esp/boiler_data', ['maintenancemessage' => 'H03']);
check('Wartung auf beiden Wegen: nur eine Meldung', logs('Wartung fällig (H03)') === $due + 1 && count(Stub::$pushes) === 2);
$code("H03(1013) 23.12.$year 13:00-23.12.$year 14:00");
receive($gw, 'ems-esp/boiler_data', ['maintenancemessage' => 'H00']);
check('Wartung erledigt', logs('[NOTIFY] Wartungsmeldung erledigt') === 1);
// Log saved by build 21: two entries for one fault become one, with the time it was reported first
$merged = EMSESPFaults::Normalize([
    ['time' => 200, 'type' => 'thermostat', 'device' => 'Regler', 'code' => 'A11', 'number' => 1183, 'period' => '', 'raw' => 'A11(1183) 24.12.2026 15:47-24.12.2026 16:01', 'initial' => false],
    ['time' => 100, 'type' => 'thermostat', 'device' => 'Regler', 'code' => 'A11', 'number' => 1183, 'period' => '', 'raw' => 'A11(1183) 24.12.2026 15:47 - now', 'initial' => false]
]);
check('Altes Protokoll: zwei Einträge werden einer', count($merged) === 1 && $merged[0]['time'] === 100 && $merged[0]['state'] === 'over');
check('Wartung zurückgesetzt: Erledigt', logs('[NOTIFY] Wartungsmeldung zurückgesetzt') === 2 && val($gw, 'Maintenance') === 'am 18.12.2027');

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
foreach ([vid($heat, 'boiler_hpcurrpower'), vid($heat, 'boiler_outdoortemp'), vid($heat, 'boiler_curflowtemp'), vid($heat, 'boiler_rettemp'), vid($dhw, 'boiler_dhw_curtemp')] as $id) {
    unset(Stub::$archived[$id], Stub::$raw[$id]); // curves: not archived again
}
Stub::$instances[$gw]->TestBuffer('TileArchive', '');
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
check('Kachel: ohne Archiv keine Kurven', array_keys($t['hist']) === ['from', 'step'], json_encode(array_keys($t['hist'])));
check('Kachel: Texte deutsch', $t['l']['out'] === 'Außen' && $t['dec'] === ',');
$slot = intdiv(time(), 600) * 600;
// Archive: outside temperature archived in the area → curve from the archive
$out = vid($heat, 'boiler_outdoortemp');
Stub::$archived[$out] = true;
Stub::$aggregated[$out] = [['TimeStamp' => $slot - 300, 'Avg' => 5.0], ['TimeStamp' => $slot - 600, 'Avg' => 7.0], ['TimeStamp' => $slot - 3600, 'Avg' => 4.0]];
Stub::$instances[$gw]->TestBuffer('TileArchive', '');
$t = tileData($gw);
check('Kachel: Außen aus dem Archiv (zwei 5-Minuten-Werte → Mittel)', end($t['hist']['out']) == 6 && $t['hist']['out'][138] == 4 && count($t['hist']['out']) === 144, json_encode(array_slice($t['hist']['out'], -7)));
check('Kachel: nicht archivierte Kurve fehlt', !isset($t['hist']['p']));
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
// In the modules: Stefan's heat pump with own meter and price
$meter = Stub::NewID();
Stub::$objects[$meter] = ['type' => 'variable', 'parent' => 0, 'name' => 'Shelly WP Energie', 'ident' => '', 'vtype' => 2, 'value' => 500.0, 'pos' => 0, 'profile' => []];
$power = Stub::NewID();
Stub::$objects[$power] = ['type' => 'variable', 'parent' => 0, 'name' => 'Shelly WP Leistung', 'ident' => '', 'vtype' => 2, 'value' => 1912.0, 'pos' => 0, 'profile' => []];
$f = form($eval);
check('Auswertung: Zähler-Felder bei der Wärmepumpe', findItem($f['elements'], 'ExtMeter') !== null && row($f, 'Values', 'calc.fuel_day') === null);
check('Auswertung: Hinweis und Knopf zum Gateway', findItem($f['elements'], 'WarningsOpen')['objectID'] === $gw && findItem($f['elements'], 'CyclesMinutes') === null);
check('Gateway: Warnungen mit Vorschlag 10 min', str_contains(findItem(form($gw)['elements'], 'CyclesMinutesInfo')['caption'], '10 min'));
IPS_SetProperty($eval, 'ExtMeter', $meter);
IPS_SetProperty($eval, 'ExtPower', $power);
IPS_SetProperty($eval, 'Price', 30.0);
IPS_SetProperty($eval, 'CyclesMinutes', 10);
IPS_ApplyChanges($eval);
check('Einstellungen im Gateway', (json_decode(Stub::$instances[$gw]->__getAttr('HeatSettings'), true)['ExtMeter'] ?? 0) === $meter);
check('Zähler als Referenz angemeldet', in_array($meter, Stub::$instances[$eval]->__references(), true) && in_array($power, Stub::$instances[$eval]->__references(), true));
feed($gw, ['nrgtotal' => 520.0]);
check('Eigener Zähler nicht archiviert: keine Arbeitszahl, keine Kosten', row(form($eval), 'Values', 'calc.cost_day')['Value'] === '–' && tileData($gw)['today'] === null, json_encode(tileData($gw)['today']));
check('Formular nennt den Zähler', str_contains(json_encode(item(form($eval), 'ArchivePanel'), JSON_UNESCAPED_UNICODE), '✗ Shelly WP Energie – nicht archiviert'));
archive($meter, [strtotime('today') - 7200 => 500.0]);
archive($power, [strtotime('today') - 7200 => 1912.0], false);
Stub::$objects[$meter]['value'] = 502.0;
feed($gw, ['nrgtotal' => 528.0]);
$f = form($eval);
check('Kosten heute 2 kWh × 30 ct', row($f, 'Values', 'calc.cost_day')['Value'] === '0,60 €', json_encode(row($f, 'Values', 'calc.cost_day')));
check('Vergleich: Strom laut Wärmepumpe', row($f, 'Values', 'calc.powerwp_day') !== null);
$t = tileData($gw);
check('Kachel: 24-h-Kurve vom archivierten Leistungszähler', count($t['hist']['p'] ?? []) === 144);
check('Kachel: Leistung vom Zähler, „gemessen“', $t['p'] == 1912 && str_contains($t['sub'], 'gemessen'), $t['sub']);
check('Kachel: Seite Energie mit eigenem Zähler und Preis', ($t['energy']['kind'] ?? '') === 'hp' && $t['energy']['ext'] === true && $t['energy']['periods']['day']['cost'] === 0.6 && isset($t['energy']['periods']['total']['heat']));
check('Kachel: Heute mit Laufzeit, Takten (unter 10 min)', isset($t['today']['runtime']) && $t['today']['kind'] === 'hp');
// Gateway: messages in one place
// Two warnings of their own (Build 24)
IPS_SetProperty($eval, 'CyclesMinutes', 20);
IPS_SetProperty($eval, 'StartsWarning', 15);
IPS_SetProperty($eval, 'StartsPushTitle', 'Wärmepumpe taktet'); // default title of build 10
IPS_SetProperty($eval, 'StartsPushText', 'Mein Text {Laufzeit}');
IPS_ApplyChanges($eval);
Stub::$instances[$gw]->__setAttr('StartsWarned', '{}');
Stub::$pushes = [];
$visuPushes = static fn(): array => array_values(array_filter(Stub::$pushes, static fn(array $push): bool => $push[0] === 'visu')); // there is a second target
$stats(15, 72.0);
check('Viele Starts mit 72 min: nichts von Takten', $visuPushes() === [['visu', $visu, 'Viele Starts', 'Heute 15 Starts (Warnung ab 15), im Schnitt 72 min je Start.']], json_encode($visuPushes(), JSON_UNESCAPED_UNICODE));
$stats(16, 0.0);
check('Laufzeit noch nicht gezählt: keine Takt-Warnung', count($visuPushes()) === 1);
$stats(40, 12.0);
check('Danach am selben Tag: Heizung taktet kommt trotzdem', count($visuPushes()) === 2 && $visuPushes()[1] === ['visu', $visu, 'Heizung taktet', 'Mein Text 12 min'], json_encode($visuPushes(), JSON_UNESCAPED_UNICODE));
$stats(41, 11.0);
check('Jede nur einmal am Tag', count($visuPushes()) === 2);
$cleared = logs('neuer Tag');
$stats(0, 0.0, '2099-01-01');
$stats(1, 30.0, '2099-01-01');
check('Neuer Tag: eine Erledigt-Meldung, Merker leer', logs('neuer Tag') === $cleared + 1 && Stub::$instances[$gw]->__getAttr('StartsWarned') === '{}', Stub::$instances[$gw]->__getAttr('StartsWarned'));
$stats(5, 12.0, '2099-01-01');
check('Neuer Tag: warnt wieder', count($visuPushes()) === 3);
// Taking over the settings of the area (Build 25): the module must not write properties itself
check('Alte Einstellungen: Zeile mit Knopf', findItem(form($gw)['elements'], 'OldWarningsInfo')['caption'] === 'Im Bereich „' . IPS_GetName($eval) . '“ eingestellt: unter 20 min je Start, ab 15 Starts am Tag. Gilt weiter, bis du hier übernimmst.', json_encode(findItem(form($gw)['elements'], 'OldWarningsInfo'), JSON_UNESCAPED_UNICODE));
Stub::$instances[$gw]->RequestAction('TakeOverWarnings', '');
$fields = Stub::$instances[$gw]->__formFields();
$taken = [];
foreach (['CyclesMinutes', 'StartsWarning', 'StartsPush', 'StartsPushTitle', 'StartsPushText', 'ManyPush', 'ManyPushTitle', 'ManyPushText'] as $name) {
    $taken[$name] = $fields[$name]['value'] ?? null;
}
check('Knopf füllt die Felder, eigener Text kommt mit', $taken === ['CyclesMinutes' => 20, 'StartsWarning' => 15, 'StartsPush' => true, 'StartsPushTitle' => 'Heizung taktet', 'StartsPushText' => 'Mein Text {Laufzeit}',
    'ManyPush' => true, 'ManyPushTitle' => 'Viele Starts', 'ManyPushText' => 'Heute {Starts} Starts (Warnung ab {Schwelle}), im Schnitt {Laufzeit} je Start.'], json_encode($taken, JSON_UNESCAPED_UNICODE));
check('Knopf speichert nichts selbst', IPS_GetProperty($gw, 'CyclesMinutes') === 0 && findItem(form($gw)['elements'], 'OldWarnings') !== null);
foreach ($taken as $name => $value) {
    IPS_SetProperty($gw, $name, $value);
}
IPS_ApplyChanges($gw);
check('Nach dem Übernehmen: Zeile weg', findItem(form($gw)['elements'], 'OldWarnings') === null);
IPS_SetProperty($eval, 'StartsWarning', 1);
Stub::$pushes = [];
$stats(5, 30.0, '2099-01-03');
check('Alte Einstellungen gelten nicht mehr', $visuPushes() === [], json_encode($visuPushes(), JSON_UNESCAPED_UNICODE));
$stats(15, 12.0, '2099-01-03');
check('Eigene Einstellungen gelten', array_column($visuPushes(), 3) === ['Mein Text 12 min', 'Heute 15 Starts (Warnung ab 15), im Schnitt 12 min je Start.'], json_encode($visuPushes(), JSON_UNESCAPED_UNICODE));
IPS_SetProperty($gw, 'CyclesMinutes', 0);
IPS_SetProperty($gw, 'StartsWarning', 0);
IPS_ApplyChanges($gw);
check('Alles aus bleibt aus, die alten kommen nicht wieder', findItem(form($gw)['elements'], 'OldWarnings') === null && str_contains(json_encode(item(form($gw), 'MessagesPanel'), JSON_UNESCAPED_UNICODE), 'Viele Starts  ·  Meldungen  ·  aus'));
IPS_SetProperty($gw, 'CyclesMinutes', 10);
IPS_SetProperty($gw, 'StartsWarning', 5);
IPS_ApplyChanges($gw);
Stub::$instances[$gw]->__setAttr('StartsWarned', json_encode(['day' => date('Y-m-d'), 'starts' => 8, 'given' => ['Starts', 'Many']]));

$f = form($gw);
check('Gateway: Benachrichtigungen nur Ziele', !str_contains(json_encode(item($f, 'NotifyPanel')), 'OfflinePush') && str_contains(json_encode(item($f, 'MessagesPanel')), 'OfflinePush'));
check('Übersicht nennt Takten im Bereich', str_contains(json_encode(item($f, 'MessagesPanel'), JSON_UNESCAPED_UNICODE), 'Heizung taktet  ·  Meldungen  ·  unter 10 min je Start') && str_contains(json_encode(item($f, 'MessagesPanel'), JSON_UNESCAPED_UNICODE), 'Viele Starts  ·  Meldungen  ·  ab 5 Starts am Tag  ·  Push an') && str_contains(json_encode(item($f, 'MessagesPanel'), JSON_UNESCAPED_UNICODE), 'Neue Störung  ·  Störungen und Wartung') && str_contains(json_encode(item($f, 'MessagesPanel'), JSON_UNESCAPED_UNICODE), 'unter 10 min je Start'), json_encode(item($f, 'MessagesPanel'), JSON_UNESCAPED_UNICODE));

// A gas boiler (ralf): own gateway, no heat pump keys
$gw2 = Stub::CreateInstance('EMSESPTest');
$all = json_decode(Stub::$instances[$gw]->__getAttr('Meta'), true);
$counterMeta = $all['boiler.nrgtotal'];
Stub::$instances[$gw2]->__setAttr('Meta', json_encode(array_combine($k = ['boiler.meterheat', 'boiler.dhw.meter', 'boiler.burnstarts', 'boiler.burnworkmin'], array_map(fn($key) => ['name' => $key] + $counterMeta, $k))));
receive($gw2, 'ems-esp/status', 'online');
receive($gw2, 'ems-esp/boiler_data', ['curflowtemp' => 30.2, 'rettemp' => 29.6, 'syspress' => 1.5, 'curburnpow' => 0, 'outdoortemp' => 6.1,
    'burnstarts' => 31234, 'burnworkmin' => 812345, 'meterheat' => 20873.0, 'servicecode' => '-H', 'servicecodenumber' => 200,
    'dhw' => ['curtemp' => 53.4, 'meter' => 8749.0]]);
$heat2 = area($gw2, 'Heat');
$eval2 = area($gw2, 'Eval');
$f = form($eval2);
check('Kessel: Energieeinsatz statt Arbeitszahl, keine Zähler-Felder', row($f, 'Values', 'calc.fuel_day') !== null && row($f, 'Values', 'calc.cop_day') === null && vid($eval2, 'calc_fuel_day') !== 0 && findItem($f['elements'], 'ExtMeter') === null);
check('Kessel: Preis heißt Energiepreis, Takten 5 min', str_contains(json_encode($f, JSON_UNESCAPED_UNICODE), 'Energiepreis (Gas oder Öl je kWh)') && str_contains(findItem(form($gw2)['elements'], 'CyclesMinutesInfo')['caption'], '5 min'));
check('Kessel ohne Archiv: keine Werte in Liste und Kachel', row($f, 'Values', 'calc.fuel_day')['Value'] === '–' && tileData($gw2)['today'] === null && tileData($gw2)['energy']['history']['days'] === [] && tileData($gw2)['energy']['periods']['total']['fuelH'] == 20873);
file_put_contents(sys_get_temp_dir() . '/emsesp_tile_leer.html', Stub::$instances[$gw2]->GetVisualizationTile());
$dhw2 = area($gw2, 'Dhw');
select($heat2, ['boiler.meterheat' => true, 'boiler.burnstarts' => true, 'boiler.burnworkmin' => true]);
select($dhw2, ['boiler.dhw.meter' => true]);
Stub::$raw = [];
foreach ([[$heat2, 'boiler_meterheat'], [$heat2, 'boiler_burnstarts'], [$heat2, 'boiler_burnworkmin'], [$dhw2, 'boiler_dhw_meter']] as [$inst, $ident]) {
    archive(vid($inst, $ident), [strtotime('today') - 7200 => val($inst, $ident)]);
}
feed($gw2, ['meterheat' => 20875.5, 'burnstarts' => 31237, 'burnworkmin' => 812354, 'dhw' => ['meter' => 8750.0]]);
check('Kessel: Liste mit Energieeinsatz und Brennerstarts', row(form($eval2), 'Values', 'calc.fuel_day')['Value'] === '3,50 kWh' && row(form($eval2), 'Values', 'calc.starts_day')['Name'] === 'Brennerstarts heute', json_encode(row(form($eval2), 'Values', 'calc.starts_day'), JSON_UNESCAPED_UNICODE));
$t = tileData($gw2);
check('Kessel-Kachel: Heute Energieeinsatz, Seite Energie', ($t['today']['kind'] ?? '') === 'boiler' && $t['today']['fuel'] === 3.5 && $t['energy']['kind'] === 'boiler', json_encode($t['today']));
setProp($gw2, 'CyclesMinutes', 5);
feed($gw2, ['burnstarts' => 31238, 'burnworkmin' => 812356]);
check('Kessel taktet: Warnung (4 Starts, Ø 2,8 min)', logs('[WARNING] Brenner: heute im Schnitt nur 3 min je Start (4 Starts, Warnung unter 5 min)') === 1, implode(' | ', array_slice(Stub::$log, -3)));
file_put_contents(sys_get_temp_dir() . '/emsesp_tile_boiler.html', Stub::$instances[$gw2]->GetVisualizationTile());
file_put_contents(sys_get_temp_dir() . '/emsesp_tile.html', Stub::$instances[$gw]->GetVisualizationTile());


// ------------------------------------------------------------------ 21b. switches in the house linked to on/off values (Build 18)
$knx = Stub::CreateInstance('EMSESPArea'); // any instance that owns the switch
class LinkedSwitch extends IPSModule { public function RequestAction($Ident, $Value) { SetValue(Stub::$linked, $Value); } }
$owner = Stub::NewID();
Stub::$objects[$owner] = ['type' => 'instance', 'parent' => 0, 'name' => 'KNX', 'class' => 'LinkedSwitch', 'module' => '{0}', 'status' => 102];
Stub::$instances[$owner] = new LinkedSwitch($owner);
$switch = Stub_CreateVariable(0, false, 'Taster Bad', $owner);
Stub::$linked = $switch;
$input = Stub_CreateVariable(0, false, 'Nur Eingang');
$writes = fn() => array_values(array_filter(Stub::$log, fn($l) => str_contains($l, 'ems-esp/boiler/dhw/circ')));
$circ = fn(string $v) => receive($gw, 'ems-esp/boiler_data', ['dhw' => ['circ' => $v]]);
receive($gw, 'ems-esp/status', 'online');
$circ('aus');
setProp($gw, 'PushVisu2', 0);
IPS_SetProperty($dhw, 'Links', json_encode([['Switch' => $switch, 'Key' => 'boiler.dhw.circ', 'State' => ''], ['Switch' => $input, 'Key' => 'boiler.dhw.circ', 'State' => '']]));
IPS_SetProperty($dhw, 'AllowControl', false);
IPS_ApplyChanges($dhw);
$sentTo = fn() => count(array_filter(sent($dhw), fn($d) => ($d['Function'] ?? '') === 'Write' && $d['Key'] === 'boiler.dhw.circ'));
$n = $sentTo();
SetValue($switch, true);
check('Verknüpfung ohne Freigabe: nichts', $sentTo() === $n);
SetValue($switch, false);
setProp($dhw, 'AllowControl', true);
$f = form($dhw);
$list = item($f, 'Links');
$column = array_values(array_filter($list['columns'], fn($c) => $c['name'] === 'Key'))[0];
check('Formular: Zirkulation und Einmalladung zur Auswahl', count(array_intersect(['boiler.dhw.circ', 'boiler.dhw.onetime'], array_column($column['edit']['options'], 'value'))) === 2, json_encode($column));
check('Formular: Richtung je Schalter', $list['values'][0]['State'] === 'beide Richtungen' && str_starts_with($list['values'][1]['State'], 'nur Schalter'), json_encode($list['values'], JSON_UNESCAPED_UNICODE));
check('Schalter als Referenz angemeldet', in_array($switch, Stub::$instances[$dhw]->__references(), true));
SetValue($switch, true);
check('Schalter an → ein Befehl', $sentTo() === $n + 1, (string) ($sentTo() - $n));
$circ('aus');
check('Befehl unterwegs: Schalter bleibt an', GetValue($switch) === true && $sentTo() === $n + 1);
$circ('an');
check('Anlage meldet an: kein zweiter Befehl', GetValue($switch) === true && $sentTo() === $n + 1);
$circ('aus');
check('Anlage geht von selbst aus: Schalter zieht nach, kein Befehl', GetValue($switch) === false && $sentTo() === $n + 1);
SetValue($input, true);
check('Schalter ohne Aktion schaltet die Anlage', $sentTo() === $n + 2);
$circ('an');
check('… und der andere Schalter folgt', GetValue($switch) === true && $sentTo() === $n + 2);
$circ('aus');
check('Schalter ohne Aktion wird nicht geschrieben', GetValue($input) === true && $sentTo() === $n + 2);
SetValue($switch, true);
SetValue($switch, false);
check('Schnell an und wieder aus: beide Befehle', $sentTo() === $n + 4, (string) ($sentTo() - $n));
$circ('aus');
SetValue($switch, true);
$buffer = new ReflectionMethod('IPSModule', 'SetBuffer');
$buffer->setAccessible(true);
$buffer->invoke(Stub::$instances[$dhw], 'LinkPending', json_encode(['boiler.dhw.circ' => ['value' => true, 'time' => time() - 100]]));
$circ('aus');
check('Befehl nie übernommen: Schalter zeigt wieder den echten Stand', GetValue($switch) === false);
IPS_SetProperty($dhw, 'Links', '[]');
IPS_ApplyChanges($dhw);
check('Verknüpfung gelöscht: Schalter abgemeldet', !isset(Stub::$instances[$dhw]->GetMessageList()[$switch]) && !in_array($switch, Stub::$instances[$dhw]->__references(), true));
unset(Stub::$objects[$knx], Stub::$instances[$knx]);

// ------------------------------------------------------------------ 21c. button with text and running time, mode of the controller (Build 21)
$mode = fn(string $v) => receive($gw, 'ems-esp/thermostat_data', ['dhw' => ['circmode' => $v]]);
$modes = function () use ($dhw): array {
    return array_values(array_map(fn($d) => $d['Value'], array_filter(sent($dhw), fn($d) => ($d['Function'] ?? '') === 'Write' && $d['Key'] === 'thermostat.dhw.circmode')));
};
$quota = function () use ($gw, $buffer): void { $buffer->invoke(Stub::$instances[$gw], 'WriteTimes', '[]'); };
$runs = fn() => json_decode(Stub::$instances[$dhw]->__getAttr('LinkRuns'), true);
$age = function (int $until, int $pending = 200) use ($dhw, $buffer, $runs): void { // time passes
    $r = $runs();
    foreach ($r as &$run) {
        $run['until'] = time() + $until;
    }
    Stub::$instances[$dhw]->__setAttr('LinkRuns', json_encode($r));
    $buffer->invoke(Stub::$instances[$dhw], 'LinkPending', '[]');
};
$timer = fn() => Stub::$instances[$dhw]->__timers()['LinkTimer']['interval'];
$button = Stub_CreateVariable(3, '', 'Taster Bad Aktion');
$push = Stub_CreateVariable(0, false, 'Schalter mit Zeit', $owner);
$mode('auto');
$quota();
$k = 'thermostat.dhw.circmode';
IPS_SetProperty($dhw, 'Links', json_encode([
    ['Switch' => $button, 'Key' => $k, 'Text' => 'Einmal', 'Action' => 1, 'Minutes' => 10, 'State' => ''],
    ['Switch' => $button, 'Key' => $k, 'Text' => 'Zweimal', 'Action' => 2, 'Minutes' => 0, 'State' => '']
]));
IPS_ApplyChanges($dhw);
$f = form($dhw);
$column = array_values(array_filter(item($f, 'Links')['columns'], fn($c) => $c['name'] === 'Key'))[0]['edit']['options'];
$byKey = array_column($column, 'caption', 'value');
check('Taster: Modus am Regler wählbar, der an der Wärmepumpe nicht (kennt kein „an“)', ($byKey[$k] ?? '') === 'Zirkulationspumpenmodus (Regler)' && !isset($byKey['boiler.dhw.circmode']), json_encode($byKey, JSON_UNESCAPED_UNICODE));
check('Gleiche Namen: Gerät dahinter, andere Namen unverändert', in_array('Zirkulationspumpenmodus (Wärmepumpe)', array_column(rows($f, 'Values'), 'Name'), true) && in_array('Zirkulation aktiv', $byKey, true));
check('Taster: Stand wartet auf den Text', item($f, 'Links')['values'][0]['State'] === 'wartet auf „Einmal“', json_encode(item($f, 'Links')['values'], JSON_UNESCAPED_UNICODE));
$c = count($modes());
SetValue($button, 'Dreimal');
check('Taster: anderer Text macht nichts', count($modes()) === $c);
SetValue($button, 'einmal');
check('Taster einmal: Regler auf „an“, Laufzeit läuft', array_slice($modes(), $c) === [1] && $runs()[$k]['before'] === 3 && $timer() > 590000 && $timer() <= 600000, json_encode([$modes(), $runs(), $timer()]));
$mode('auto');
check('Befehl unterwegs: Laufzeit bleibt', isset($runs()[$k]));
$mode('an');
check('Formular: an bis …, dann „auto“', preg_match('/^an bis \d\d:\d\d Uhr, dann „auto“$/u', item(form($dhw), 'Links')['values'][0]['State']) === 1, item(form($dhw), 'Links')['values'][0]['State']);
$age(60);
SetValue($button, 'einmal');
check('Nochmal gedrückt (gleicher Text): Zeit neu, kein Befehl', count($modes()) === $c + 1 && $timer() > 590000, json_encode([$modes(), $timer()]));
$age(-1);
IPS_RequestAction($dhw, 'LinkTimer', 0);
check('Zeit um: zurück auf „auto“', array_slice($modes(), $c) === [1, 3], json_encode($modes()));
$mode('auto');
check('Zurück bestätigt: erledigt, Timer aus', $runs() === [] && $timer() === 0);
SetValue($button, 'Einmal');
$mode('an');
SetValue($button, 'Zweimal');
check('Zweimal gedrückt: sofort zurück', array_slice($modes(), $c) === [1, 3, 1, 3], json_encode($modes()));
$mode('auto');
SetValue($button, 'Zweimal');
check('Zweimal ohne laufende Zeit: nichts', count($modes()) === $c + 4);
$mode('an');
SetValue($button, 'Einmal');
SetValue($button, 'Zweimal');
check('War schon an: Modul lässt es in Ruhe', count($modes()) === $c + 4 && $runs() === []);
$mode('auto');
$quota();
SetValue($button, 'Einmal');
$mode('an');
$mode('aus');
check('Von Hand umgestellt: Modul lässt es so', $runs() === [] && $timer() === 0 && count($modes()) === $c + 5);
// Displayed text instead of the sent one ("single" shown as "Einmal"), and "time goes on" (Build 23)
$shown = Stub_CreateVariable(3, '', 'Taster Zigbee');
Stub::$objects[$shown]['profile'] = ['PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION, 'OPTIONS' => json_encode([['Value' => 'single', 'Caption' => 'Einmal'], ['Value' => 'double', 'Caption' => 'Zweimal']])];
$links = Stub::$instances[$dhw]->__props()['Links'];
setProp($dhw, 'Links', json_encode([
    ['Switch' => $shown, 'Key' => $k, 'Text' => 'Einmal', 'Action' => 1, 'Minutes' => 10, 'Again' => 1],
    ['Switch' => $shown, 'Key' => $k, 'Text' => 'double', 'Action' => 2, 'Minutes' => 0]
]));
$quota();
$mode('auto');
$c2 = count($modes());
SetValue($shown, 'single');
$mode('an');
check('Angezeigter Text „Einmal“ passt auf „single“', count($modes()) === $c2 + 1 && isset($runs()[$k]), json_encode($modes()));
$age(60);
SetValue($shown, 'single');
check('„Zeit läuft weiter“: Nachdrücken ändert nichts', $runs()[$k]['until'] <= time() + 60 && count($modes()) === $c2 + 1, json_encode($runs()));
SetValue($shown, 'double');
$mode('auto');
check('Gesendeter Text „double“ passt auch', array_slice($modes(), $c2) === [1, 3] && $runs() === [], json_encode($modes()));
check('Formular: Spalte Nochmal drücken, auch für alte Zeilen', array_column(item(form($dhw), 'Links')['values'], 'Again') === [1, 0]);
setProp($dhw, 'Links', $links);
$quota();
$mode('aus');
// A switchable variable moved here from a deleted instance works again
$modeVar = vid($dhw, 'thermostat_dhw_mode');
if ($modeVar === 0) {
    select($dhw, ['thermostat.dhw.mode' => true]);
    $modeVar = vid($dhw, 'thermostat_dhw_mode');
}
Stub::$objects[$modeVar]['action'] = 99999;
IPS_ApplyChanges($dhw);
check('Verschobene schaltbare Variable gehört wieder zum Bereich', Stub::$objects[$modeVar]['action'] === $dhw, (string) Stub::$objects[$modeVar]['action']);
// Restart of Symcon while the time runs
SetValue($button, 'Einmal');
$mode('an');
$age(-300);
IPS_ApplyChanges($dhw);
check('Neustart nach Ablauf: Timer sofort', $timer() === 1000 && $runs()[$k]['before'] === 0, json_encode([$timer(), $runs()]));
// The system does not take over switching back: three tries, then a warning
$quota();
$c = count($modes());
for ($i = 0; $i < 4; $i++) {
    IPS_RequestAction($dhw, 'LinkTimer', 0);
    $mode('an');
    if ($runs() !== []) {
        $age(-1);
    }
}
check('Zurückschalten nicht übernommen: drei Versuche, dann Warnung', count($modes()) === $c + 3 && $runs() === [] && logs('ließ sich nicht zurückschalten') === 1, json_encode([$modes(), $runs()]));
// Too many commands: goes on trying, warns once
$mode('aus');
SetValue($button, 'Einmal');
$mode('an');
$buffer->invoke(Stub::$instances[$gw], 'WriteTimes', json_encode(array_fill(0, 10, time())));
foreach ([1, 2] as $i) {
    $age(-1);
    IPS_RequestAction($dhw, 'LinkTimer', 0);
}
check('Schreibschutz: weiter versuchen, eine Warnung', isset($runs()[$k]) && $timer() > 0 && logs('noch nicht zurückgeschaltet') === 1);
$quota();
$age(-1);
IPS_RequestAction($dhw, 'LinkTimer', 0);
$mode('aus');
check('… dann zurück', $runs() === []);
// Normal switches (Boolean): like the switch, and switch on with a running time
Stub::$linked = $push;
$mode('auto');
IPS_SetProperty($dhw, 'Links', json_encode([['Switch' => $push, 'Key' => $k]]));
IPS_ApplyChanges($dhw);
$quota();
$c = count($modes());
SetValue($push, true);
$mode('an');
SetValue($push, false);
$mode('auto');
check('Bool wie der Schalter: an, aus = vorheriger Modus', array_slice($modes(), $c) === [1, 3] && GetValue($push) === false, json_encode($modes()));
$mode('an');
check('Bool folgt der Anlage, ohne neuen Befehl', GetValue($push) === true && count($modes()) === $c + 2 && $runs() === []);
SetValue($push, false);
check('Von Hand an, Schalter aus: „aus“', array_slice($modes(), $c + 2) === [0]);
$mode('aus');
$mode('auto');
$quota();
IPS_SetProperty($dhw, 'Links', json_encode([['Switch' => $push, 'Key' => $k, 'Action' => 1, 'Minutes' => 10]]));
IPS_ApplyChanges($dhw);
$c = count($modes());
SetValue($push, true);
$mode('an');
$age(-1);
IPS_RequestAction($dhw, 'LinkTimer', 0);
$mode('auto');
check('Bool mit Laufzeit: nach der Zeit zurück, Schalter wieder aus', array_slice($modes(), $c) === [1, 3] && GetValue($push) === false && $runs() === [], json_encode([$modes(), GetValue($push)]));
setProp($dhw, 'Links', '[]');
// Default text of build 10 still saved: the new default text is sent
$pushMessage = new ReflectionMethod('EMSESPGateway', 'PushMessage');
$pushMessage->setAccessible(true);
$old = 'Heute schon {Starts} Kompressorstarts (Warnung ab {Schwelle}), im Schnitt {Laufzeit} je Start.';
check('Alter Standardtext → neuer, eigener Text bleibt',
    $pushMessage->invoke(Stub::$instances[$gw], 'Starts', 'Wärmepumpe taktet', $old, ['{Starts}' => '10', '{Laufzeit}' => '9 min', '{Minuten}' => '10']) === ['Heizung taktet', 'Im Schnitt nur 9 min je Start (Warnung unter 10 min), heute 10 Starts.']
    && $pushMessage->invoke(Stub::$instances[$gw], 'Starts', 'Heizung taktet', 'Heute {Starts} Starts, im Schnitt {Laufzeit} je Start – die Heizung taktet.', ['{Starts}' => '10', '{Laufzeit}' => '9 min', '{Minuten}' => '10'])[1] === 'Im Schnitt nur 9 min je Start (Warnung unter 10 min), heute 10 Starts.'
    && $pushMessage->invoke(Stub::$instances[$gw], 'Starts', 'Meine WP', 'Oje {Starts}', ['{Starts}' => '10']) === ['Meine WP', 'Oje 10']);

// ------------------------------------------------------------------ 21b. description for connect2KNX (Build 26, 27)
$knx = static function (int $inst): array {
    $description = json_decode(Stub::$instances[$inst]->GetKNXDescription(), true, 512, JSON_THROW_ON_ERROR);
    return ['roles' => array_column($description['variables'], 'role', 'ident'), 'all' => array_column($description['variables'], null, 'ident')] + $description;
};
// Every value of Stefan's system in areas of their own; control not allowed: the roles must not depend on it
receive($gw, 'ems-esp/boiler_data', ['servicecodenumber' => 200, 'dhw' => ['maxpower' => 100]]); // not in Stefan's recording
$knxAreas = [];
foreach (['Heat', 'Dhw', 'Hc1', 'Hc2', 'Controller', 'Sensors'] as $name) {
    $knxAreas[$name] = area($gw, $name);
}
$keysOf = new ReflectionMethod('EMSESPArea', 'AreaKeys');
$keysOf->setAccessible(true);
$empty = area($gw, 'Hc1');
select($empty, array_fill_keys($keysOf->invoke(Stub::$instances[$empty], 'Hc1'), false));
check('connect2KNX: ohne Variablen leer', Stub::$instances[$empty]->GetKNXDescription() === '');
check('connect2KNX: ohne Bereich leer', Stub::$instances[Stub::CreateInstance('EMSESPArea', [], 0, $gw)]->GetKNXDescription() === '');
$allowed = explode(' ', 'switch trigger brightness volume position level setpoint playback mode scene color white color_temperature white_cold white_warm temperature humidity illuminance power energy current voltage battery counter duration number state status title artist album station text');
$roles = [];
foreach ($knxAreas as $name => $inst) {
    select($inst, array_fill_keys($keysOf->invoke(Stub::$instances[$inst], $name), true));
    $before = [vars($inst), count(Stub::$objects), json_encode(Stub::$instances[$inst]->__props())];
    $description = $knx($inst);
    check("connect2KNX $name: genau die vorhandenen Variablen", array_diff(array_keys($description['roles']), vars($inst)) === [] && array_diff(vars($inst), array_keys($description['roles'])) === [], implode(' ', array_diff(vars($inst), array_keys($description['roles']))));
    check("connect2KNX $name: Version 1, nur bekannte Rollen", $description['version'] === 1 && array_diff($description['roles'], $allowed) === []);
    check("connect2KNX $name: ändert nichts", $before === [vars($inst), count(Stub::$objects), json_encode(Stub::$instances[$inst]->__props())]);
    $roles += $description['all'];
    setProp($inst, 'AllowControl', true);
    check("connect2KNX $name: Rollen unabhängig von der Freigabe", $knx($inst)['roles'] === $description['roles']);
    setProp($inst, 'AllowControl', false);
}
foreach ([
    'boiler_heatingpump' => 'state', 'boiler_heatingactivated' => 'switch', 'boiler_hpactivity' => 'status', 'thermostat_hc1_mode' => 'mode',
    'boiler_outdoortemp' => 'temperature', 'boiler_selflowtemp' => 'setpoint', 'boiler_hpcurrpower' => 'power', 'boiler_hppower' => 'power',
    'boiler_nrgtotal' => 'energy', 'boiler_hpcompspd' => 'level', 'boiler_pumpmodmax' => 'level', 'boiler_syspress' => 'number', 'boiler_tempdiffheat' => 'number',
    'boiler_uptimetotal' => 'counter', 'boiler_ubauptime' => 'counter', 'boiler_pumpdelay' => 'duration', 'thermostat_hc1_boosttime' => 'duration',
    'boiler_silentfrom' => 'number', 'boiler_silentto' => 'number', 'thermostat_dhw_circmode' => 'mode', 'boiler_totalcompstarts' => 'counter', 'boiler_dhw_startshp' => 'counter', 'boiler_dhw_starts' => 'counter',
    'thermostat_hc1_remotehum' => 'humidity', 'boiler_lastcode' => 'text', 'thermostat_hc1_switchtime' => 'text', 'boiler_servicecodenumber' => 'number'
] as $ident => $role) {
    check("connect2KNX: $ident ist $role", ($roles[$ident]['role'] ?? '') === $role, json_encode($roles[$ident] ?? null));
}
check('connect2KNX: Leistungsgrenzen bis 254 %', $roles['boiler_selburnpow'] === ['ident' => 'boiler_selburnpow', 'role' => 'level', 'max' => 254] && ($roles['boiler_dhw_maxpower']['max'] ?? 0) === 254);
check('connect2KNX: nirgends ein KNX-Datentyp', array_filter($roles, static fn(array $v): bool => isset($v['dpt'])) === []);
check('connect2KNX: unit nur bei Dauer und Betriebszeit, richtig geschrieben', array_filter($roles, static fn(array $v): bool => isset($v['unit']) && (!in_array($v['role'], ['duration', 'counter'], true) || !in_array($v['unit'], ['s', 'min', 'h'], true))) === []
    && array_filter($roles, static fn(array $v): bool => $v['role'] === 'duration' && !isset($v['unit'])) === [] && $roles['boiler_uptimetotal']['unit'] === 'min' && $roles['thermostat_hc1_boosttime']['unit'] === 'h' && !isset($roles['boiler_totalcompstarts']['unit']));
check('connect2KNX: mode und status mit values von 0 bis 255', array_filter($roles, static fn(array $v): bool => in_array($v['role'], ['mode', 'status'], true) && (empty($v['values']) || count($v['values']) > 256)) === []);
check('connect2KNX: Zeit-Einheiten in anderen Sprachen', array_map('EMSESPKNXFormat::TimeUnit', ['Minuten', 'Stunden', 'Sekunden', 'hours', 'Timmar', 'Timer', '分钟', 'óra', 'K*min', 'l/min', 'kWh', '']) === ['min', 'h', 's', 'h', 'h', 'h', 'min', 'h', '', '', '', '']);
$roleOf = new ReflectionMethod('EMSESPArea', 'KNXRole');
$roleOf->setAccessible(true);
$number = static fn(string $key, string $unit, ?float $min = null): array => $roleOf->invoke(Stub::$instances[$knxAreas['Heat']], $key, ['type' => 'number', 'unit' => $unit, 'writable' => false, 'options' => [], 'min' => $min, 'max' => null]);
check('connect2KNX: mV, Restzeit, Uhrversatz, Pumpenlaufzeit', [$number('analogsensor.x', 'mV'), $number('ventilation.filterremainingtime', 'Minuten'), $number('thermostat.ibaclockoffset', 'Sekunden', -100), $number('solar.pumpworktime', 'Minuten'), $number('boiler.x', '°F')]
    === [['role' => 'voltage'], ['role' => 'duration', 'unit' => 'min'], ['role' => 'number'], ['role' => 'counter', 'unit' => 'min'], ['role' => 'number']]);
check('connect2KNX: Volt am Gateway', in_array('voltage', $knx($knxAreas['Sensors'])['roles'], true));
$options = json_decode(Stub::$instances[$gw]->__getAttr('Meta'), true)['thermostat.hc1.mode']['enum'];
$json = Stub::$instances[$knxAreas['Hc1']]->GetKNXDescription();
check('connect2KNX: Werteliste mit Nummern, auch ab 0', $roles['thermostat_hc1_mode']['values'] === $options && str_contains($json, '"values":{"0":') && !str_contains($json, '"values":['), json_encode($roles['thermostat_hc1_mode'], JSON_UNESCAPED_UNICODE));
check('connect2KNX: Geräteart', [$knx($knxAreas['Heat'])['device'], $knx($knxAreas['Dhw'])['device'], $knx($knxAreas['Hc2'])['device'], $knx($heat2)['device']] === ['Wärmepumpe', 'Warmwasser', 'Heizkreis', 'Heizkessel']);
select($eval, array_fill_keys(array_map(static fn(string $r): string => 'calc.' . $r, array_keys(EMSESPStats::RESULTS)), true));
$description = $knx($eval);
check('connect2KNX: Auswertung nach Einheit', $description['device'] === 'Auswertung' && array_diff(vars($eval), array_keys($description['roles'])) === [] && $description['roles']['calc_starts_day'] === 'counter' && $description['roles']['calc_heat_day'] === 'energy' && $description['roles']['calc_cop_day'] === 'number' && $description['all']['calc_runtime_day'] === ['ident' => 'calc_runtime_day', 'role' => 'duration', 'unit' => 'min'] && $description['roles']['calc_cost_day'] === 'number', json_encode($description['roles']));
setProp($gw, 'TimeText', true);
check('connect2KNX: Betriebszeit als Text', ($knx($knxAreas['Heat'])['roles']['boiler_uptimetotal_text'] ?? '') === 'text');
setProp($gw, 'TimeText', false);
// Evaluation of build 17 still in the area of the heat pump
$oldResult = Stub_CreateVariable(2, 3.4, 'Arbeitszahl heute');
Stub::$objects[$oldResult]['ident'] = 'calc_cop_day';
IPS_SetParent($oldResult, $knxAreas['Heat']);
check('connect2KNX: alte Auswertungs-Werte im Bereich Wärmepumpe', ($knx($knxAreas['Heat'])['roles']['calc_cop_day'] ?? '') === 'number');
// Right after the start of Symcon: nothing rather than an incomplete list
$areaData = new ReflectionProperty('EMSESPArea', 'data');
$areaData->setAccessible(true);
$complete = $areaData->getValue(Stub::$instances[$knxAreas['Sensors']]);
$partly = $complete;
$partly['Values'] = [];
foreach (['ohne Angaben' => [], 'ohne erste Werte' => $partly] as $text => $data) {
    $areaData->setValue(Stub::$instances[$knxAreas['Sensors']], $data);
    check("connect2KNX: $text leer", Stub::$instances[$knxAreas['Sensors']]->GetKNXDescription() === '', Stub::$instances[$knxAreas['Sensors']]->GetKNXDescription());
}
$areaData->setValue(Stub::$instances[$knxAreas['Sensors']], $complete);
// One of two variables is never reported again (sensor removed, renamed by a firmware update)
$all = $knx($knxAreas['Sensors'])['roles'];
$untyped = array_values(array_filter($keysOf->invoke(Stub::$instances[$knxAreas['Sensors']], 'Sensors'), static fn(string $key): bool => !str_starts_with($key, 'temperaturesensor') && isset($all[EMSESPCatalog::Ident($key)])));
[$gone, $reported] = $untyped;
$areaData->setValue(Stub::$instances[$knxAreas['Sensors']], $partly);
check('connect2KNX: weggefallener Wert, nach dem Neustart erst leer', Stub::$instances[$knxAreas['Sensors']]->GetKNXDescription() === '');
$areaData->setValue(Stub::$instances[$knxAreas['Sensors']], ['Values' => array_diff_key($complete['Values'], [$gone => 0])] + $complete);
check('connect2KNX: nach den ersten Werten fehlt nur dieser', $knx($knxAreas['Sensors'])['roles'] === array_diff_key($all, [EMSESPCatalog::Ident($gone) => 0]) && isset($knx($knxAreas['Sensors'])['roles'][EMSESPCatalog::Ident($reported)]), json_encode([$gone, $all]));
$areaData->setValue(Stub::$instances[$knxAreas['Sensors']], ['Values' => [$reported => $complete['Values'][$reported]]] + $complete);
check('connect2KNX: ein Wert genügt', isset($knx($knxAreas['Sensors'])['roles'][EMSESPCatalog::Ident($reported)]));
$areaData->setValue(Stub::$instances[$knxAreas['Sensors']], $complete);
check('connect2KNX: danach wieder vollständig', $knx($knxAreas['Sensors'])['roles'] !== []);
$central = array_keys((new ReflectionClassConstant('EMSESPGateway', 'CENTRAL'))->getValue());
setProp($gw, 'CentralValues', json_encode(array_map(static fn(string $key): array => ['Show' => true, 'Key' => $key], $central)));
$description = $knx($gw);
check('connect2KNX: Gateway', $description['device'] === 'Heizungs-Gateway' && $description['roles'] === array_intersect_key(['Connection' => 'state', 'Status' => 'text', 'Firmware' => 'text', 'FaultNow' => 'text', 'LastFault' => 'text', 'FaultCount' => 'counter', 'Maintenance' => 'text'], array_flip(vars($gw))) && count($description['roles']) >= 5, json_encode($description));
check('connect2KNX: nicht im Konfigurator', !method_exists('EMSESPConfigurator', 'GetKNXDescription'));

// ------------------------------------------------------------------ 22. translations
check('Keine fehlenden Übersetzungen', Stub::$missingTranslations === [], implode(' | ', array_keys(Stub::$missingTranslations)));

echo "$passed Prüfungen bestanden, $failed fehlgeschlagen" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
