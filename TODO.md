# Tests am echten Gerät

| Was | Wie prüfen | Wann | Status |
|---|---|---|---|
| Nachrichten kommen an | Instanz anlegen (Basis-Topic `ems-esp`) → Status-Zeile „Verbunden · …“, 5 Variablen mit Werten | Build 1 | offen |
| Adresse automatisch | Feld „Adresse“ leer → Hinweis „das EMS-ESP meldet …“ mit der IP | Build 1 | offen |
| API-Schlüssel | Schlüssel (Lesen) eintragen → nach ~5 s „Namen und Listen von … Werten geladen“, Bereiche Heizkreis 1/2, Regler erscheinen | Build 1 | offen |
| Falscher Schlüssel | Schlüssel verändern → „Das EMS-ESP hat den API-Schlüssel abgelehnt“ | Build 1 | offen |
| Werte anhaken | z. B. HK1 Betriebsart, Kompressoraktivität → Text statt Zahl, Werte wie in der Weboberfläche | Build 1 | offen |
| Details (9.1) | Zeile in einer Liste anklicken → Zeile darunter zeigt Pfad, Typ, Auswahl | Build 1 | offen |
| Grundauswahl/Alle/Keine | Knöpfe je Bereich und für alle → Haken ändern sich, wirkt nach „Übernehmen“ | Build 1 | offen |
| Archiv-Schutz | archivierte Variable abwählen → bleibt, Spalte „archiviert – bleibt erhalten“ | Build 1 | offen |
| Steuern | Freigabe an → HK1 Betriebsart umschalten; Variable folgt nach Meldung des EMS-ESP | Build 1 | offen |
| Solltemperatur | Schieberegler 0–30 °C, 0,5er-Schritte | Build 1 | offen |
| Nicht übernommen | Wert ändern, den das EMS-ESP ablehnt → nach 90 s Warnung | Build 1 | offen |
| Offline | EMS-ESP neu starten → Status 202 und Meldung, danach „wieder online“ | Build 1 | offen |
| Darstellung in der App | Variablen in der Symcon-App ansehen (iOS/Android), nicht nur im Browser | Build 1 | offen |
| Kessel statt Wärmepumpe | Rückmeldung eines Nutzers mit Gas-Kessel: Brennerleistung, Status-Zeile „heizt“ | später | offen |
| Update 1.0 → 1.1 | Modul aktualisieren; Instanz „EMS-ESP“ wird Gateway (ggf. Symcon neu starten), Status weiter grün, Variable „Verbindung“ bleibt | Build 5 | offen |
| Konfigurator | „EMS-ESP Konfigurator“ unter dem Gateway anlegen → Bereiche erscheinen; „Anlegen“ legt Instanz mit Namen an, Ort wählbar, verbunden mit dem richtigen Gateway | Build 5 | offen |
| Umzug der Variablen | Bereich Wärmepumpe anlegen → bisherige Variablen wandern mit gleicher ID in den Bereich, Meldung „… verschoben“, Archiv bleibt | Build 5 | offen |
| Schalten im Bereich | Bereich Heizkreis 1, Steuerung freigeben, Betriebsart umschalten → Befehl geht raus, Variable folgt | Build 5 | offen |
| Bereich verschieben | Bereichs-Instanz in eine Kategorie ziehen → Werte laufen weiter, Schalten geht | Build 5 | offen |
| Auswertung sichtbar | Bereich Wärmepumpe öffnen → Abschnitt „Auswertung“, oben in der Liste 6 Zeilen „… · berechnet“ (nicht angehakt), „Arbeitszahl gesamt“ hat sofort einen Wert | Build 9 | offen |
| Arbeitszahl heute | Arbeitszahl heute, Starts heute anhaken → nach einigen Stunden plausibel (Vergleich mit der Weboberfläche: Energie ÷ Messung) | Build 9 | offen |
| Tageswechsel | Am nächsten Morgen: „heute“-Werte neu ab Mitternacht, „Monat“/„Jahr“ laufen weiter | Build 9 | offen |
| Warnung Takt | Schwelle unter die heutigen Starts setzen → eine Warnung; am nächsten Tag Erledigt-Meldung | Build 9 | offen |
| Monats-/Jahreswechsel | 1.1.2027: „Monat“ und „Jahr“ beginnen neu | 01.01.2027 | offen |
| Test-Push | Gateway → Benachrichtigungen: Kachel-Visu wählen, „Test-Push senden“ → Nachricht auf dem Handy, Ergebniszeile | Build 10 | offen |
| WebFront als Ziel | WebFront wählen, Test-Push → kommt an | Build 10 | offen |
| Dialog speichert | Bereich Wärmepumpe → „Text bearbeiten …“, Titel ändern, Dialog schließen, „Änderungen übernehmen“, Formular neu öffnen → geänderter Titel steht noch drin | Build 10 | offen |
| Vorschau | Im Dialog tippen → Vorschau folgt | Build 10 | offen |
| Takt-Push | Schwelle unter die heutigen Starts, Push an → genau eine Nachricht mit ersetzten Platzhaltern | Build 10 | offen |
| Zentrale | Gateway öffnen → „Variablen der Zentrale“: Verbindung, Status, Letzte Störung, Wartung angelegt; Status-Text plausibel | Build 11 | offen |
| Fehlercode-Paket lesen | Gateway → Störungen und Wartung: Zeile „Fehlercode-Paket des EMS-ESP: buderus (de, …)“ – oder Fehler mit HTTP-Code (dann reicht der API-Schlüssel für /rest nicht) | Build 11 | offen |
| Störungsprotokoll | Unten im Gateway: 2 Einträge mit * (Regler A11 (1183), Wärmepumpe -- (5192)), keine Warnung beim Update | Build 11 | offen |
| Neue Störung | Bei der nächsten echten Störung: Eintrag, Warnung, Push (Schalter an) | später | offen |
| Wartung | Variable „Wartung“ zeigt „am 18.12.2027“ | Build 11 | offen |
| Pushover | Pushover-Instanz als zweites Ziel, „Pushover“ steht daneben, Test-Push kommt an | Build 11 | ok (Stefan 23.12., Takt-Warnung kam an) |
| Offline-Push | EMS-ESP kurz vom Strom → Push „EMS-ESP offline“ (Schalter an) | Build 11 | offen |
| Kachel | Kachel-Visu: Gateway-Instanz als Kachel einfügen – Kopf, Werte, Heizkreise, Heute, Fuß richtig; hell und dunkel; auch in der App | Build 13 | offen |
| Kachel klein | Kachel auf klein stellen: Zustand, Leistung, Außen, WW lesbar | Build 13 | offen |
| Kachel Verlauf | Nach einigen Stunden: Leistungskurve füllt sich (orange Heizen, rosa Warmwasser); mit archivierter Außentemperatur sofort volle Kurve | Build 13 | offen |
| Erklärungen einrichten | Im EMS-ESP Benutzer ohne Admin anlegen, im Gateway „Erklärungen einrichten …“ → eintragen → „Anmeldung prüfen“: „Angemeldet · 1 Paket(e) gefunden: buderus …“; nach Übernehmen Zeile „Angemeldet als …“, im Protokoll Spalte „Erklärung“ gefüllt bzw. „nicht im Fehlercode-Paket“ | Build 14 | offen |
| Formular Wärmepumpe | Bereich Wärmepumpe → „Auswertung“: neue Schalter Abtauen, Heizkosten (gesperrt „Preis unten eintragen“), eigener Stromzähler, Preis; eigener Abschnitt „Takt-Warnung“ | Build 15 | offen |
| Eigener Stromzähler | Zählerstand-Variable (kWh) des Shelly wählen, Leistung (W) wählen → nach einigen Stunden Arbeitszahl heute bleibt in der üblichen Größenordnung (kein Sprung nach oben), „gesamt“ unverändert, Kachel „gemessen“ | Build 16 | offen |
| Heizkosten | Preis eintragen (z. B. 30 ct), Heizkosten anhaken → Kosten heute steigen mit dem Strom; mit Preis-Variable (€/kWh) Einheit umstellen | Build 15 | offen |
| Abtauen | Abtauen anhaken → Abtauenergie heute/Anteil plausibel zur Weboberfläche (Abtauenergie %) | Build 15 | offen |
| Kachel Energie | Reiter „Energie“: Heute/Monat/Jahr/Gesamt, Heizen/Warmwasser umschalten; Verlauf füllt sich ab dem nächsten Tag | Build 15 | offen |
| Takt-Warnung Minuten | 10 min eintragen → bei Ø unter 10 min je Start (ab 4 Starts) eine Warnung, Kachel „Starts“ orange | Build 15 | offen |
| Meldungen im Gateway | Gateway → „Meldungen“: drei Schalter, Überblick mit Takten des Bereichs, Knopf öffnet den Bereich; „Benachrichtigungen“ nur Ziele | Build 15 | offen |
| Kessel (ralf) | Bereich Kessel → „Auswertung“: Energieeinsatz, Brennerstarts; Preis Gas → Heizkosten; Kachel „Heute“ und „Energie“ mit kWh | Build 15 | offen |
| Verlauf Tageswechsel | Am nächsten Morgen: Reiter Energie → Verlauf Tag zeigt gestern mit Arbeitszahl/kWh und Ø außen | Build 15 | offen |
| Archiv-Umbau | Nach dem Update ohne Archiv: Auswertung „–“, Kachel ohne Grafiken; unter „Benötigte Zähler im Archiv“ steht, was fehlt | Build 17 | offen |
| Zähler archivieren | Zähler anhaken, als Zähler archivieren → ✓, nach einigen Stunden heute-Werte plausibel zur EMS-ESP-Oberfläche (laufender Tag kommt aus der Tagesaggregation) | Build 17 | offen |
| Korrektur im Archiv | Wert löschen, neu aggregieren → Auswertung ändert sich innerhalb einer Minute | Build 17 | offen |
| Umzug Auswertung | Konfigurator → „Auswertung“ anlegen: berechnete Werte ziehen mit gleicher ID um, Preis/Warnung übernommen | Build 18 | offen |
| Archiv-Knopf | „Fehlende jetzt archivieren“ → alles ✓, Zähler als Zähler | Build 18 | offen |
| Schalter verknüpfen | Warmwasser → Steuerung: Taster ↔ Zirkulation aktiv, beide Richtungen; führt die Anlage den Befehl aus? | Build 18 | offen |
| Umzug mit Warnung | Takt-Warnung kam heute schon, dann „Auswertung“ anlegen → keine zweite am selben Tag | Build 19 | offen |
| Auswertung nach Update | Modul aktualisieren → Bereich „Auswertung“ ist spätestens nach einer Minute wieder verbunden, Werte laufen weiter | Build 20 | ok (Stefan 23.12.) |
| Monat/Jahr getrennt | Arbeitszahl Heizen und Warmwasser: Monat und Jahr zeigen Werte statt „–“ | Build 20 | ok (Stefan 23.12.) |
| Taster mit Text | Warmwasser → Steuerung: „Einmal“ einschalten 10 min, „Zweimal“ zurückschalten → Zirkulationspumpenmodus (Regler) | Build 21 | offen |
| Laufzeit | Nach 10 Minuten geht der Regler auf den vorherigen Modus; nochmal drücken verlängert | Build 21 | offen |
| Laufzeit und Neustart | Symcon während der Laufzeit neu starten → schaltet danach trotzdem zurück | Build 21 | ok (Stefan 25.12.) |
| Schalter mit Laufzeit | Boolean-Schalter mit Laufzeit → geht nach der Zeit selbst wieder auf aus | Build 21 | offen |
| Störung Beginn/Ende | Nächste echte Störung: ein Eintrag „besteht seit“, danach „erledigt“, eine Warnung, eine Erledigt-Meldung | Build 22 | offen |
| Wartungscode | Kessel mit Fehlercode-Paket: H03 steht als „Wartung“ im Protokoll | Build 22 | offen |
| Nachdrücken | „Zeit neu starten“: Bei Stefan lief die Zeit ab dem ersten Drücken (24.12.). Debug des Bereichs Warmwasser beim Nachdrücken ansehen | Build 23 | ok (Stefan 25.12.) |
| Angezeigter Text | „Einmal“/„Zweimal“ statt „single“/„double“ eintragen → schaltet | Build 23 | offen |
| Zwei Warnungen | „Viele Starts“ und „Heizung taktet“ kommen getrennt, je einmal am Tag, mit passendem Text; Push „Viele Starts“ vorher einschalten | Build 24 | offen |
| Warnungen übernehmen | Gateway → „Meldungen“ → „Bisherige Einstellungen übernehmen“ → Grenzen, Schalter und eigener Push-Text eingetragen, nach „Änderungen übernehmen“ noch da, Zeile weg | Build 25 | offen |
| Konfigurator nach Installation | Neu über den Store: „Warte auf das EMS-ESP Gateway …“, Bereiche erscheinen ohne Schließen | Build 25 | offen |
| connect2KNX | EMS-ESP Bereich und Gateway im connect2KNX Device wählen → Datentypen vorgeschlagen, Werteliste im Zahnrad | Build 27 | offen |
