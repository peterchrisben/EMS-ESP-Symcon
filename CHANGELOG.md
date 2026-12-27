# Changelog

## Version 1.1

### Build 27 (27.12.2026)

#### Neu
- Schnittstelle für connect2KNX auch im Gateway (`EMSESP_GetKNXDescription`): Verbindung, Status, Störungen, Wartung, Firmware.

#### Geändert
- connect2KNX: Betriebszeiten sind Zähler, Dauern haben eine eigene Rolle mit Einheit (braucht connect2KNX ab Build 217), Leistungsgrenzen über 100 % gehen als Prozentwert mit Obergrenze. Ein KNX-Datentyp wird nicht mehr genannt.
- connect2KNX: Solange nach dem Start noch kein Wert da ist, bleibt die Beschreibung leer statt unvollständig. Meldet die Anlage einen Wert gar nicht mehr, fehlt danach nur diese Variable.

#### Behoben
- connect2KNX: mV wird als Spannung erkannt. Ältere Auswertungs-Werte im Bereich Wärmepumpe/Kessel fehlten in der Beschreibung.

### Build 26 (27.12.2026)

#### Neu
- Schnittstelle für connect2KNX: Wählt man einen EMS-ESP Bereich im connect2KNX Device, ist je Variable der passende KNX-Datentyp vorgeschlagen, bei Betriebsarten und Zuständen mit der Bedeutung der Zahlen (`EMSESPA_GetKNXDescription`).

### Build 25 (25.12.2026)

#### Geändert
- Die Warnungen „Heizung taktet“ und „Viele Starts“ stehen jetzt im Gateway unter „Meldungen“, bei allen anderen Meldungen. Im Bereich „Auswertung“ steht ein Hinweis mit Knopf zum Gateway.
- Vorhandene Einstellungen gelten weiter, bis man sie im Gateway mit „Bisherige Einstellungen übernehmen“ und „Änderungen übernehmen“ übernommen hat.
- „Alle Meldungen im Überblick“ nennt den Abschnitt, in dem man die Meldung einstellt.

#### Behoben
- Konfigurator zeigte direkt nach der Installation „Keine Verbindung zum EMS-ESP Gateway“, bis man ihn schloss und wieder öffnete. Er wartet jetzt auf das Gateway und lädt von selbst nach.

### Build 24 (25.12.2026)

#### Neu
- „Heizung taktet“ und „Viele Starts“ sind zwei eigene Warnungen, jede mit eigenem Text und eigenem Schalter für Push. Der Schalter für „Viele Starts“ ist neu und ab Werk aus, der bisherige gilt für „Heizung taktet“.

#### Geändert
- Abschnitt „Takt-Warnung“ heißt „Warnungen – Takt & Starts“. Die Übersicht im Gateway zeigt beide Warnungen einzeln.

#### Behoben
- Bei vielen Starts mit langer Laufzeit hieß es, die Heizung taktet.
- Nach der Warnung zur Zahl der Starts kam am selben Tag keine Warnung mehr wegen zu kurzer Laufzeit.

### Build 23 (24.12.2026)

#### Neu
- Verknüpfung mit Tastern: Spalte „Nochmal drücken“ – Zeit neu starten (wie bisher) oder Zeit läuft weiter.
- „Bei Text“ erkennt auch den Text, den Symcon für den Taster anzeigt (z. B. „Einmal“ statt „single“).
- Im Debug des Bereichs steht jedes Drücken und was daraus wurde.

#### Behoben
- Schaltbare Variablen, die aus einer anderen Instanz in den Bereich verschoben werden, lassen sich nach „Änderungen übernehmen“ wieder bedienen.

### Build 22 (24.12.2026)

#### Neu
- Störungsprotokoll mit Spalte „Stand“: besteht seit …, erledigt … oder Ende unbekannt. Offene Störungen sind rot hinterlegt.
- Spalte „Art“: Störung oder Wartung, wie es im Fehlercode-Paket steht. Ohne Paket oder bei unbekanntem Code: Störung.
- Erledigt-Meldung, wenn eine Störung vorbei ist, auf Wunsch auch als Push-Nachricht (Schalter „Störung erledigt“, ab Werk aus).

#### Geändert
- Wartungscodes (z. B. H03) laufen über „Wartung fällig“ statt über „Neue Störung“, auch bei der Push-Nachricht.
- „Letzte Störung“ zeigt den Stand mit an. „Letzte Störung“ und „Störungen seit Einrichten“ zählen keine Wartungen mehr.
- Kachel: Eine Störung, die noch besteht, bleibt auch nach 24 Stunden stehen, eine beendete zeigt „erledigt“.

#### Behoben
- Das Ende einer Störung konnte als neue Störung ins Protokoll kommen, mit zweiter Warnung und Push-Nachricht. Doppelte Einträge im vorhandenen Protokoll werden zusammengefasst.

### Build 21 (24.12.2026)

#### Neu
- Verknüpfung mit Schaltern im Haus kann jetzt auch Taster, die einen Text schicken (String-Variable, z. B. Zigbee2MQTT) – je Text eine Zeile.
- Laufzeit in Minuten: Danach schaltet das Modul von selbst zurück auf das, was vorher eingestellt war. Übersteht einen Neustart von Symcon.
- Auch Betriebsarten, die „aus“ und „an“ kennen, lassen sich verknüpfen, z. B. der Zirkulationspumpenmodus des Reglers.

#### Geändert
- Heißen zwei Werte eines Bereichs gleich, steht bei Regler und Wärmepumpe bzw. Kessel das Gerät dahinter, z. B. „Zirkulationspumpenmodus (Regler)“. Schon angelegte Variablen behalten ihren Namen.
- Push-Nachricht der Takt-Warnung: Der frühere Standardtext wird erkannt und durch den neuen ersetzt. Eigene Texte bleiben.

### Build 20 (23.12.2026)

#### Behoben
- Bereich „Auswertung“ blieb nach einem Modul-Update auf „Keine Verbindung zum EMS-ESP Gateway“ stehen, und seine Werte liefen nicht weiter. Er meldet sich jetzt mit der nächsten Meldung der Anlage von selbst wieder an.
- Arbeitszahl Heizen und Warmwasser: Monat und Jahr zeigten „–“, obwohl „heute“ einen Wert hatte. Der laufende Monat und das laufende Jahr werden jetzt aus den Tageswerten des Archivs zusammengezählt.

### Build 19 (23.12.2026)

#### Behoben
- Takt-Warnung konnte am Tag des Umzugs in den Bereich „Auswertung“ ein zweites Mal kommen. „Heute schon gewarnt“ zieht jetzt mit um.
- Warnung ohne gezählte Laufzeit (z. B. erster Start kurz nach Mitternacht): Meldung und Standardtext der Push-Nachricht lassen „im Schnitt …“ weg, statt „–“ zu zeigen. Eigene Texte bleiben, wie sie sind.

### Build 18 (22.12.2026)

#### Neu
- Bereich „Auswertung“: eigene Instanz für Arbeitszahl, Energieeinsatz, Heizkosten und Takt samt Einstellungen (Stromzähler, Preis, Takt-Warnung). Angelegt wird sie im Konfigurator. Vorhandene Werte ziehen mit gleicher ID um, die Einstellungen kommen mit; bis dahin laufen sie im Bereich Wärmepumpe bzw. Kessel weiter.
- Knopf „Fehlende jetzt archivieren“: legt nach Rückfrage fehlende Variablen in ihren Bereichen an und schaltet die Archivierung richtig ein (Zähler als Zähler, Werte für die Kurven der Kachel als Standard).
- Schalter im Haus verknüpfen (Bereich → Steuerung): Ein/Aus-Werte der Anlage, z. B. „Zirkulation aktiv“, folgen einer Variable in Symcon und umgekehrt, ohne Skript.

#### Geändert
- Auswahl nur noch über die Häkchen in der Liste (mit Spalte „Gruppe“), die Schalter je Gruppe entfallen. Verlangt werden nur die Zähler für angehakte Werte.
- Das Formular zeigt den Stand des Archivs beim Öffnen sofort, nicht erst nach einer Minute.
- Archivierte Werte sind in den Listen der Bereiche immer angehakt, weil sie ohnehin bleiben.

#### Behoben
- Berechnete Variablen konnten nach einem Neustart von Symcon gelöscht und neu angelegt werden, wenn das EMS-ESP seine Werte noch nicht gemeldet hatte.

### Build 17 (22.12.2026)

#### Geändert
- Auswertung und Kachel lesen alles aus dem Symcon-Archiv. Das Modul zählt und speichert dafür selbst nichts mehr; bisher gesammelte Stände und Summen werden mit dem Update gelöscht. Ohne archivierte Zähler gibt es keine Werte und keine Grafiken (Variablen zeigen „–“), nur „gesamt“ kommt direkt vom EMS-ESP.
- 24-Stunden-Kurven der Kachel nur noch für archivierte Variablen; einfarbig, weil die Betriebsart nicht mehr mitgeschrieben wird. Mit gewählter Leistungs-Variable kommt die Leistungskurve von ihr.
- Heizkosten: Eine Preis-Variable muss archiviert sein (jede Stunde mit ihrem Preis); ein fester Preis gilt für den ganzen Zeitraum.
- Takt-Warnung braucht Starts und Laufzeit im Archiv.

#### Neu
- „Benötigte Zähler im Archiv“ im Abschnitt „Auswertung“: je Zähler ✓ oder was noch fehlt (nicht angelegt, nicht archiviert, als Standard statt Zähler archiviert).
- Korrekturen im Archiv wirken auf Auswertung und Kachel; Zeiträume vor dem Einrichten des Moduls sind möglich, wenn die Zähler schon archiviert waren.

### Build 16 (22.12.2026)

#### Behoben
- Eigener Stromzähler: Arbeitszahl heute, 7 Tage, Monat und Jahr war viel zu hoch, wenn der Zähler mitten im Zeitraum ausgewählt wurde (Wärme ab Periodenbeginn, Strom erst ab der Auswahl). Jetzt zählt bis zur Auswahl der Strom laut Wärmepumpe, danach der eigene Zähler – auch beim Wechseln oder Entfernen des Zählers. Bereits falsche Arbeitszahlen des laufenden Zeitraums korrigieren sich mit dem Update.
- „Arbeitszahl gesamt“ blieb mit eigenem Zähler nicht laut Wärmepumpe, sondern rechnete mit dessen Zählerstand.
- Heizkosten konnten beim Umstellen des Zählers einmalig springen.

### Build 15 (22.12.2026)

#### Neu
- Kessel (Gas/Öl): Auswertung mit Energieeinsatz Heizen, Warmwasser und zusammen (heute, Monat, Jahr), Brennerstarts und Laufzeit je Start, Heizkosten.
- Eigener Stromzähler für die Wärmepumpe (optional, z. B. Shelly 3EM Pro): Arbeitszahl und Heizkosten mit dem gemessenen Strom; Leistungs-Variable für die Kachel („gemessen“); auf Wunsch die Werte „laut Wärmepumpe“ zum Vergleich.
- Heizkosten: fester Preis (ct/kWh) oder Preis-Variable (ct oder €/kWh, z. B. dynamischer Tarif); jede kWh mit dem Preis ihres Zeitpunkts.
- Abtauen: Abtauenergie und Anteil an der Wärme (heute, Monat, Jahr).
- Arbeitszahl 7 Tage.
- Verlauf je Tag, Monat und Jahr mit Außentemperatur (62 Tage, 24 Monate, 10 Jahre) für die Kachel.
- Kachel: Reiter „Übersicht“ und „Energie“. „Energie“ mit Zeitraum, Heizen/Warmwasser, Ring (Arbeitszahl bzw. Energieeinsatz), Strom + Umwelt = Wärme, Abtauen, Heizkosten und Balken-Verlauf; „Heute“ auch für Kessel, mit Laufzeit je Start (orange bei Takten) und Heizkosten. Hinweis „(im EMS-ESP: COP)“ bei der Arbeitszahl.
- Takt-Warnung als eigener Abschnitt im Bereich: neu „Warnung unter Minuten je Start“ (ab 4 Starts; Vorschlag wie das EMS-ESP: 10 min Wärmepumpe, 5 min Brenner), Platzhalter {Minuten}.
- Gateway: neuer Abschnitt „Meldungen“ mit den Meldungen des Gateways und „Alle Meldungen im Überblick“ (Ort, Bedingung, Push an/aus) samt Knopf zum Bereich.

#### Geändert
- „Benachrichtigungen“ im Gateway enthält nur noch die Ziele.
- Takt-Warnung nicht mehr unter „Auswertung“; Standardtext der Push-Nachricht für beide Anlagen („Heizung taktet“).
- Gesperrte Schalter der Auswertung sagen, warum.

### Build 14 (22.12.2026)

#### Neu
- Anmeldung für die Erklärungen zu den Fehlercodes: Das EMS-ESP gibt seine Fehlercode-Pakete nur nach einer Anmeldung heraus (mit dem API-Schlüssel HTTP 401). Im Gateway unter „Störungen und Wartung“ neuer Abschnitt „Erklärungen zu den Fehlercodes“ mit Knopf „Erklärungen einrichten …“: Popup mit kurzer Erklärung, Benutzer und Passwort des EMS-ESP (ein Benutzer ohne Admin-Rechte genügt) und „Anmeldung prüfen“ mit Ergebnis im Klartext.
- Das Modul meldet sich wie die Weboberfläche an, behält die Anmeldung im Arbeitsspeicher, meldet sich bei abgelaufener Anmeldung selbst neu an und schreibt das Passwort nie ins Debug. Ohne Benutzer bleibt alles wie bisher (API-Schlüssel).

#### Geändert
- Zeile zum Fehlercode-Paket mit Klartext: „Noch nicht eingerichtet …“, „Angemeldet als … · Paket …“, „Anmeldung … hat nicht geklappt: …“.

### Build 13 (22.12.2026)

#### Neu
- Kachel des Gateways für die Kachel-Visualisierung: was die Wärmepumpe bzw. der Kessel gerade tut, Leistung mit Kompressor-Drehzahl, Leistung der letzten 24 Stunden (Heizen/Warmwasser farbig), Außen, Vorlauf/Rücklauf, Warmwasser mit Soll, Heizkreise (Heizkörper/Fußboden, Mischer), Arbeitszahl und Wärme aus Strom und Umwelt von heute, Störung bzw. „Keine Störung“ mit Wartung und Druck. Kleine Kachel mit Zustand, Leistung, Außen und Warmwasser. Hell und dunkel.
- Verlauf der Kachel: aus dem Archiv, wenn die Variable in einem Bereich archiviert ist, sonst aus dem eigenen Speicher des Moduls (alle 10 Minuten, im Arbeitsspeicher; nach einem Neustart füllt er sich neu).

### Build 12 (22.12.2026)

#### Geändert
- Größere Grundauswahl je Bereich (Rücklauf, Systemdruck, Kompressor, Warmwasser-Soll/-Betriebsart/-Einmalladung, Heizkreise mit Raumtemperatur/Betriebsart/berechnetem Vorlauf und Mischer, gedämpfte Außentemperatur) – gilt nur für neue Bereiche bzw. noch nicht gespeicherte Werte.

### Build 11 (22.12.2026)

#### Neu
- Gateway als Zentrale: eigene Variablen per Liste (Verbindung, Status, Letzte Meldung, Firmware, Störung jetzt, Letzte Störung, Störungen seit Einrichten, Störungsprotokoll als Webinhalt, Wartung); „Störung jetzt“ und „Wartung“ nur, wenn die Anlage die Werte meldet.
- Störungsprotokoll im Gateway: jeder neue „Letzte Fehler“ eines Geräts mit Zeit, Gerät, Code, Zeitraum; Warnung im Meldungsfenster; was beim Einrichten schon da ist, ohne Warnung.
- Erklärungen aus dem Fehlercode-Paket des EMS-ESP (vom Gateway gelesen, nichts mitgeliefert), gleiche Regeln wie die EMS-ESP-Oberfläche; Ursache und Maßnahme per Klick.
- Wartung: Text aus Wartungsplan/-datum/-meldung, Warnung bei fälliger Wartung, Erledigt-Meldung beim Zurücksetzen.
- Push-Nachrichten auch für neue Störung, Wartung fällig, EMS-ESP offline, keine Meldungen seit 10 Minuten und Befehl nicht übernommen – je Schalter und eigener Text.
- Pushover als Ziel für Push-Nachrichten (Modul „Pushover“ aus dem Store); neben den Zielfeldern steht, was erkannt wurde.

#### Geändert
- Push-Dialog als gemeinsamer Baustein (`libs/EMSESPPush.php`) für Gateway und Bereiche.
- Namen werden nach dem Update einmal neu geladen (Gerätemarke und Produkt-ID für die Fehlercode-Pakete).

### Build 10 (21.12.2026)

#### Neu
- Push-Nachrichten: Im Gateway unter „Benachrichtigungen“ bis zu zwei Visualisierungen (Kachel-Visualisierung oder WebFront) als Ziel, mit „Test-Push senden“. Die Ziele werden als Referenz angemeldet.
- Takt-Warnung auch als Push-Nachricht (Schalter im Bereich Wärmepumpe, ab Werk aus). „Text bearbeiten …“ öffnet einen Dialog mit Titel und Text (vorbelegt), Platzhaltern {Starts}, {Schwelle}, {Laufzeit}, {Arbeitszahl}, Vorschau, „Standardtext“ und „Test senden“. Die Erledigt-Meldung am nächsten Tag bleibt im Meldungsfenster.

### Build 9 (21.12.2026)

#### Neu
- Auswertung für Wärmepumpen im Bereich „Wärmepumpe“: Arbeitszahl heute, Monat, Jahr und gesamt, auf Wunsch Heizen und Warmwasser getrennt, Wärme und Strom je Zeitraum, Kompressorstarts und Laufzeit je Start heute. Vier Schalter legen fest, welche Gruppen in der Liste erscheinen (ab Werk Arbeitszahl und Takt); angelegt wird nur, was man dort anhakt („… · berechnet“). Gerechnet wird im Gateway aus den Zählern der Wärmepumpe, gezählt ab dem Einrichten.
- Warnung bei Takten: „Warnung ab Starts pro Tag“ (ab Werk aus), Warnung einmal am Tag, am nächsten Tag die Erledigt-Meldung.
- Überblickszeile des Bereichs Wärmepumpe: Starts und Arbeitszahl von heute.
- Im Formular: Rechenweg, Zählbeginn und Hinweise zum Archivieren.

### Build 8 (21.12.2026)

#### Neu
- Betriebszeiten zusätzlich als Text: Schalter im Gateway (Abschnitt „Anzeige“, ab Werk aus). Zu jeder angelegten Betriebszeit in Minuten kommt eine zweite Variable mit gleichem Namen dazu, z. B. „51 Tage 9 Std 36 Min“, direkt darunter. Die Minuten-Variable bleibt unverändert (Archiv, Diagramme). In der Liste des Bereichs steht die Text-Zeile als „… · als Text“ und lässt sich einzeln abwählen. Einstellungen in Minuten (Verzögerungen, Startzeiten) bekommen keinen Text.
- Das Gateway zeigt, wie viele Werte der Schalter betrifft.

#### Geändert
- Der Konfigurator schlägt keine Kategorie „Heizung“ mehr vor: Die Bereiche landen dort, wo man oben „Erstelle neue Instanzen in“ wählt, ohne Auswahl in der Hauptkategorie.
- Neue Variablen eines Bereichs bekommen Positionen in Zehnerschritten (Platz für die Text-Variablen).

### Build 7 (21.12.2026)

#### Neu
- Knopf „Konfigurator anlegen“ im Gateway (mit Sicherheitsabfrage): legt den EMS-ESP Konfigurator an und verbindet ihn mit diesem Gateway. Gibt es ihn schon, steht dort „Konfigurator öffnen“.

#### Geändert
- Die Liste im Gateway heißt „Übersicht der Bereiche“, der Hinweis darüber sagt, dass die Bereiche im Konfigurator angelegt werden.

#### Behoben
- Ein über den Konfigurator angelegter Bereich blieb auf „Keine Verbindung zum EMS-ESP Gateway“, bis man einmal „Änderungen übernehmen“ drückte. Der Bereich wird jetzt aktiv, sobald er mit dem Gateway verbunden ist, das Gateway aktiv wird oder Werte ankommen.

### Build 6 (21.12.2026)

#### Geändert
- Lesbare Modulnamen in der Spalte „Typ“ des Objektbaums: „EMSESP Gateway“, „EMSESP Area“, „EMSESP Configurator“ (vorher „EMSESP“, „EMSESPArea“, „EMSESPConfigurator“). Der Modulordner des Gateways heißt jetzt `EMSESPGateway`; GUIDs und Befehle (`EMSESP_…`) bleiben, bestehende Instanzen laufen weiter.

### Build 5 (21.12.2026)

#### Neu
- Aufbau aus drei Instanzen: **EMS-ESP Gateway** (die bisherige Instanz, am MQTT-Server), **EMS-ESP Konfigurator** und **EMS-ESP Bereich** (Wärmepumpe/Kessel, Warmwasser, Heizkreis 1–8, Solar, Regler, Sensoren).
- Jeder Bereich hat seine eigene Werteliste und legt die Variablen direkt unter sich an – auch schaltbare Werte funktionieren, die Instanz lässt sich im Objektbaum frei verschieben.
- Steuerung je Bereich freigeben. Befehle aller Bereiche laufen über das Gateway (Bestätigung, höchstens 10 pro Minute).
- Konfigurator mit den Bereichen, zu denen die Anlage Werte meldet; erkennt schon angelegte Bereiche.
- In Heizkreisen und Warmwasser Namen ohne Kreis davor („Betriebsart“ statt „HK1 Betriebsart“).

#### Geändert
- Das Gateway zeigt statt der Wertelisten eine Übersicht der Bereiche; eigene Variable nur noch „Verbindung“.
- Update von 1.0: Ein neuer Bereich übernimmt die Variablen seines Bereichs aus der bisherigen Instanz samt Auswahl (gleiche ID, Archiv, Name, Position).

## Version 1.0

### Build 4 (21.12.2026)

#### Geändert
- Schaltzeiten mit „Uhr“: „Mo 05:00 Uhr an, 23:00 Uhr aus“ (nur bei deutscher Sprache).

#### Behoben
- Kern- und Versorgungsspannung des Gateways ohne Einheit und ohne Nachkommastellen: Die Einheit V ist für diese Sensoren jetzt fest hinterlegt und kommt nicht mehr nur aus der API.
- Nach einem Modul-Update, das mehr aus der API holt, lädt das Modul die Namen selbst neu – „Namen jetzt laden“ ist dafür nicht mehr nötig.

### Build 3 (20.12.2026)

#### Geändert
- Schaltzeiten auf Deutsch: Das EMS-ESP liefert sie immer englisch („su 07:00 eco, 23:00 off“), jetzt „So 07:00 Eco, 23:00 aus“. Die Kurzform langer Programme („su 07:00e 23:00o“) wird ausgeschrieben. Unbekannte Wörter bleiben unverändert.

### Build 2 (20.12.2026)

#### Geändert
- Eingebaute Sensoren der BBQKees-Gateways mit lesbarem Namen (Temperatur, Kern- und Versorgungsspannung, LED); eigene Sensornamen bleiben, wie sie im EMS-ESP heißen.
- Einheiten der Analogsensoren (z. B. V) aus der API; die LED als Ein/Aus.
- Zustand des EMS-Busses auf Deutsch (verbunden, getrennt …).

#### Behoben
- Hinweis „weitere Werte … API-Schlüssel eintragen“ erschien auch, wenn die Namen schon geladen waren (gezählt wurden Befehle und nicht lesbare Werte).
- Version und Hostname des EMS-ESP fehlten, wenn die Instanz die gespeicherte „info“-Meldung nicht bekommen hat – kommen jetzt auch aus der API.
- Werte, die per MQTT kommen, aber in der API fehlen, werden im Debug unter „Without names“ aufgelistet.

### Build 1 (20.12.2026)

#### Neu
- Erste Version: Werte eines EMS-ESP-Gateways per MQTT (Format „verschachtelt“ und „je Kreis“), kein Abfragen.
- Grundauswahl: Verbindung, Außentemperatur, Vorlauftemperatur, Warmwassertemperatur, Leistungsaufnahme (Wärmepumpe) bzw. Brennerleistung (Kessel).
- Werte je Bereich an- und abwählbar (Wärmepumpe/Kessel, Warmwasser, Heizkreis 1–8, Solar, Regler, Sensoren, Weitere), mit Archiv-Schutz.
- Namen, Einheiten und Auswahllisten über die API des EMS-ESP (API-Schlüssel), automatisch nach Eintragen des Schlüssels und bei neuen Geräten.
- Steuern nach Freigabe: Auswahl, Schalter, Schieberegler; Bestätigung über den gemeldeten Wert, Warnung nach 90 s; höchstens 10 Befehle pro Minute.
- Status-Zeile, Status 201/202/203, Meldungen bei offline/wieder online und bei Funkstille.
- Symcon 9.1: Details zum angeklickten Wert (Listen-Auswahl), Hinweis zur Steuerung erscheint mit dem Haken, Schnellfilter in den Listen.
