# Changelog

## Version 1.0

### Build 1 (20.12.2026)

#### Neu
- Erste Version: Werte eines EMS-ESP-Gateways per MQTT (Format „verschachtelt“ und „je Kreis“), kein Abfragen.
- Grundauswahl: Verbindung, Außentemperatur, Vorlauftemperatur, Warmwassertemperatur, Leistungsaufnahme (Wärmepumpe) bzw. Brennerleistung (Kessel).
- Werte je Bereich an- und abwählbar (Wärmepumpe/Kessel, Warmwasser, Heizkreis 1–8, Solar, Regler, Sensoren, Weitere), mit Archiv-Schutz.
- Namen, Einheiten und Auswahllisten über die API des EMS-ESP (API-Schlüssel), automatisch nach Eintragen des Schlüssels und bei neuen Geräten.
- Steuern nach Freigabe: Auswahl, Schalter, Schieberegler; Bestätigung über den gemeldeten Wert, Warnung nach 90 s; höchstens 10 Befehle pro Minute.
- Status-Zeile, Status 201/202/203, Meldungen bei offline/wieder online und bei Funkstille.
- Symcon 9.1: Details zum angeklickten Wert (Listen-Auswahl), Hinweis zur Steuerung erscheint mit dem Haken, Schnellfilter in den Listen.
