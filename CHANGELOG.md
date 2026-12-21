# Changelog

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
