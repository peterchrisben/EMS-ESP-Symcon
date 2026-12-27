# EMS-ESP

Symcon-Modul für Heizungen und Wärmepumpen mit EMS-Bus (u. a. Buderus, Bosch, Junkers, Nefit, Worcester, Sieger) über ein **EMS-ESP**-Gateway. Das Gateway (z. B. von BBQKees) hängt am Heizungsbus und stellt die Anlage lokal per MQTT bereit – ohne Cloud.

**Aktuelle Version:** 1.1 (Build 27)

EMS-ESP ist ein Open-Source-Projekt (https://emsesp.org). Dieses Modul ist kein offizielles EMS-ESP-Projekt.

## Inhalt

1. [Funktionsumfang](#1-funktionsumfang)
2. [Voraussetzungen](#2-voraussetzungen)
3. [Einrichtung](#3-einrichtung)
4. [Werte](#4-werte)
5. [Steuern](#5-steuern)
6. [PHP-Befehle](#6-php-befehle)
7. [Fehlersuche](#7-fehlersuche)
8. [Lizenz und Markenhinweis](#8-lizenz-und-markenhinweis)

## 1. Funktionsumfang

Das Modul besteht aus drei Instanzen:

| Instanz | Hängt an | Aufgabe |
|---|---|---|
| **EMS-ESP Gateway** | MQTT-Server | Verbindung zum EMS-ESP, API-Schlüssel, Status-Zeile. Verteilt die Werte an die Bereiche und schickt deren Befehle ans EMS-ESP. |
| **EMS-ESP Konfigurator** | Gateway | Zeigt die Bereiche, zu denen die Anlage Werte meldet, und legt sie an. |
| **EMS-ESP Bereich** | Gateway | Ein Teil der Anlage (Wärmepumpe bzw. Kessel, Warmwasser, Heizkreis 1–8, Solar, Regler, Sensoren) oder die Auswertung mit den berechneten Werten. Eigene Werteliste, die Variablen liegen direkt darunter – auch die schaltbaren. Die Instanz lässt sich im Objektbaum frei verschieben. |

- Alle Werte, die das EMS-ESP meldet: Wärmepumpe bzw. Kessel, Warmwasser, Heizkreise 1–8 (Regler und Mischer zusammen), Solar, Regler, Temperatur- und Analogsensoren des Gateways (die eingebauten Sensoren der BBQKees-Gateways mit deutschem Namen, Einheiten aus der API).
- **Kein Abfragen:** Das EMS-ESP schickt seine Werte per MQTT von selbst an den MQTT-Server von Symcon.
- Ab Werk legen die Bereiche nur wenige Variablen an (Wärmepumpe: Außentemperatur, Vorlauftemperatur, Leistungsaufnahme bzw. Brennerleistung; Warmwasser: Warmwassertemperatur) – genug, um zu sehen, dass alles ankommt. Alles Weitere lässt sich im Bereich anhaken.
- Namen, Einheiten und Auswahllisten (z. B. die Betriebsarten) holt das Modul einmal über die API des EMS-ESP – in der Sprache, die im EMS-ESP eingestellt ist.
- Steuern aus Symcon nach Freigabe: Betriebsarten, Solltemperaturen, Ein/Aus-Werte. Angezeigt wird immer, was das EMS-ESP zurückmeldet.
- Status-Zeile oben im Formular: Verbindung, Gerät, was gerade läuft, Leistung, Außentemperatur, Störung, letzte Meldung.
- Bei Wärmepumpen: Arbeitszahl (heute, Monat, Jahr, 7 Tage, gesamt, auf Wunsch Heizen und Warmwasser getrennt), Wärme und Strom je Zeitraum, Abtauen, Heizkosten, auf Wunsch mit eigenem Stromzähler; Kompressorstarts und Laufzeit je Start mit Warnung bei Takten.
- Bei Kesseln (Gas/Öl): Energieeinsatz Heizen und Warmwasser je Zeitraum, Heizkosten, Brennerstarts und Laufzeit je Start mit Warnung bei Takten.

## 2. Voraussetzungen

- Symcon ab 9.1
- EMS-ESP-Gateway mit Firmware 3.x (getestet mit 3.10.0-dev.32)
- MQTT-Server-Instanz in Symcon

## 3. Einrichtung

**Im EMS-ESP** unter *Einstellungen → MQTT*:

- MQTT aktivieren, als Broker die IP-Adresse von Symcon eintragen, Port 1883 (falls im MQTT-Server nicht geändert), Benutzer und Passwort der MQTT-Server-Instanz.
- „Grundlagen“ (Basis-Topic) merken – Standard ist `ems-esp`.
- Format „In einem einzigen Thema verschachtelt“ (Standard). „Über MQTT empfangene Befehle“ auf „Werte ändern und Befehle ausführen“, wenn aus Symcon gesteuert werden soll.
- Veröffentlichungsintervalle: 0 = bei jeder Änderung (empfohlen) oder ein paar Sekunden.

**API-Schlüssel** (für Namen und Auswahllisten): im EMS-ESP unter *Einstellungen → Sicherheit → API-Schlüssel* einen Schlüssel erstellen. „Lesen“ genügt. Der Schlüssel wird nur einmal angezeigt.

**In Symcon:**

1. Instanz „EMS-ESP Gateway“ anlegen (Suche nach „EMS-ESP“), als Gateway den MQTT-Server wählen, Formular ausfüllen (siehe Tabelle).
2. Im Gateway „Konfigurator anlegen“ drücken (oder *Instanz hinzufügen* → „EMS-ESP Konfigurator“, als Gateway das EMS-ESP Gateway wählen). Symcon legt ihn unter „Konfigurator Instanzen“ ab, „Konfigurator öffnen“ im Gateway führt hin.
3. Im Konfigurator die gewünschten Bereiche markieren und „Anlegen“ – den Ort im Objektbaum wählt man oben unter „Erstelle neue Instanzen in“ (ohne Auswahl: Hauptkategorie).

Formular des Gateways:

| Einstellung | Bedeutung |
|---|---|
| Basis-Topic im EMS-ESP | wie im EMS-ESP eingestellt, Standard `ems-esp` |
| Adresse des EMS-ESP | leer lassen – das EMS-ESP meldet seine Adresse selbst. Nur bei Bedarf eintragen (IP oder Hostname). |
| API-Schlüssel des EMS-ESP | siehe oben. Ohne Schlüssel gibt es nur die Grundauswahl und die Sensoren. |

Nach dem Eintragen des Schlüssels lädt das Modul die Namen nach wenigen Sekunden selbst („Namen jetzt laden“ geht auch von Hand). Kommt später ein neues Gerät dazu, lädt es erneut.

**Update von Version 1.0:** Bis 1.0 lagen alle Variablen direkt unter der Instanz „EMS-ESP“ (jetzt das Gateway). Ein neu angelegter Bereich übernimmt die Variablen seines Bereichs samt Auswahl – gleiche ID, Archiv, Name und Position bleiben. Das Gateway zeigt an, wie viele Variablen noch auf ihren Bereich warten. Ggf. ist nach dem Update ein Neustart von Symcon nötig, weil aus der Instanz ein Gateway (Splitter) wird.

## 4. Werte

Jeder Bereich hat im Formular eine Liste: Haken = Variable anlegen. Die Knöpfe „Grundauswahl“, „Alle“ und „Keine“ ändern die Haken, die Auswahl wirkt nach „Änderungen übernehmen“. Ein Klick auf eine Zeile zeigt darunter, was das EMS-ESP zu dem Wert meldet (Pfad, Typ, Auswahl, Grenzen).

Grundauswahl (ab Werk angehakt, sobald die Anlage den Wert meldet): Wärmepumpe bzw. Kessel – Außentemperatur, Vorlauf, Rücklauf, Systemdruck, Kompressor an/aus, Leistungsaufnahme bzw. Brennerleistung; Warmwasser – Warmwassertemperatur, Solltemperatur, Betriebsart, Einmalladung; Heizkreise – gewählte Raumtemperatur, Betriebsart, berechnete Vorlauftemperatur, bei Mischerkreisen zusätzlich Vorlauftemperatur und Mischerposition; Regler – gedämpfte Außentemperatur; Sensoren – nichts. Eine einmal gespeicherte Auswahl bleibt, wie sie ist.

- In Heizkreisen und Warmwasser fehlt der Kreis vor dem Namen („Betriebsart“ statt „HK1 Betriebsart“) – die Instanz sagt schon, welcher Kreis es ist.
- Schaltzeiten zeigt das Modul auf Deutsch („Mo 05:00 Uhr an, 23:00 Uhr aus“), das EMS-ESP sendet sie immer englisch.
- **Betriebszeiten als Text:** Im Gateway unter „Anzeige“ lässt sich einschalten, dass zu jeder angelegten Betriebszeit (in Minuten) eine zweite Variable mit gleichem Namen dazukommt, z. B. „51 Tage 9 Std 36 Min“. Sie steht direkt unter der Minuten-Variable, die unverändert bleibt (Archiv, Diagramme). In der Liste des Bereichs heißt die Zeile „… · als Text“ und lässt sich einzeln abwählen. Einstellungen in Minuten (Verzögerungen, Startzeiten) bekommen keinen Text.

- Es erscheinen nur Werte, die die Anlage wirklich meldet. Das EMS-ESP kennt für viele Geräte mehr Werte, als die einzelne Anlage liefert.
- Werte vom Mischer stehen im passenden Heizkreis, Warmwasser-Werte von Wärmepumpe und Regler zusammen unter „Warmwasser“.
- Auswahlwerte (z. B. Betriebsart) werden als Zahl mit Text gespeichert, unabhängig von der Sprache des EMS-ESP.
- Namen und Position angelegter Variablen lassen sich frei ändern, das Modul überschreibt sie nicht.
- Archivierte Variablen bleiben beim Abwählen erhalten. Erst die Archivierung abschalten, dann lassen sie sich entfernen.

### Auswertung

Arbeitszahl, Energieeinsatz, Heizkosten, Starts und Laufzeit haben eine eigene Instanz: den Bereich **„Auswertung“**. Man legt ihn wie jeden anderen Bereich im Konfigurator an. **Alle Werte kommen aus dem Symcon-Archiv, das Modul zählt und speichert selbst nichts.** Ohne archivierte Zähler gibt es keine Werte und keine Grafiken. Nur „gesamt“ kommt direkt vom EMS-ESP.

**So richtet man es ein:**

1. Bereich „Auswertung“ im Konfigurator anlegen (vorher Wärmepumpe bzw. Kessel und Warmwasser). Voraussetzung sind die Namen über den API-Schlüssel.
2. Unter „Archiv“ steht, was gebraucht wird: ✓ archiviert oder ✗ mit dem, was fehlt. **„Fehlende jetzt archivieren“** legt nach einer Rückfrage die fehlenden Variablen in ihren Bereichen an und schaltet die Archivierung ein – Zähler als „Zähler“, die Werte für die Kurven der Kachel als „Standard“. Auch ein gewählter Stromzähler und eine Preis-Variable werden so archiviert. Von selbst schaltet das Modul nichts ein.
3. Unter „Werte“ anhaken, was angelegt werden soll. Gebraucht werden nur die Zähler, die zu den angehakten Werten gehören. Gerechnet wird ab Archivbeginn.

Falsche Werte korrigiert man im Archiv von Symcon (löschen oder ergänzen, danach neu aggregieren) – die Auswertung rechnet dann mit den korrigierten Werten.

**Update von Build 9–17:** Dort lag die Auswertung im Bereich Wärmepumpe bzw. Kessel. Angelegte Werte laufen dort weiter, bis es den Bereich „Auswertung“ gibt. Beim Anlegen über den Konfigurator ziehen sie um (gleiche ID, Name, Archiv und Verknüpfungen bleiben) und die Einstellungen kommen mit.

| Gruppe | Werte | Anlage | ab Werk angehakt |
|---|---|---|---|
| Arbeitszahl (Wärme ÷ Strom) | heute, Monat, Jahr, 7 Tage, gesamt | Wärmepumpe | heute, Monat, gesamt |
| Arbeitszahl Heizen und Warmwasser getrennt | je heute, Monat, Jahr, gesamt | Wärmepumpe | – |
| Wärme und Strom | je heute, Monat, Jahr (kWh) | Wärmepumpe | – |
| Abtauen | Abtauenergie und Anteil an der Wärme, heute, Monat, Jahr | Wärmepumpe | – |
| Energieeinsatz | Heizen, Warmwasser und zusammen, heute, Monat, Jahr (kWh) | Kessel | zusammen: heute, Monat |
| Heizkosten | heute, Monat, Jahr (€) – braucht einen Preis | beide | – |
| Werte „laut Wärmepumpe“ | Strom und Arbeitszahl nach den Zählern der Wärmepumpe – zum Vergleich, nur mit eigenem Stromzähler | Wärmepumpe | – |
| Takt | Starts heute, Laufzeit je Start heute (Kompressor bzw. Brenner) | beide | beide Werte |

- **Rechnung Wärmepumpe:** Arbeitszahl = abgegebene Wärme ÷ aufgenommener Strom im Zeitraum. Das Modul nimmt die Zähler mit zwei Nachkommastellen („Gesamtenergie“, „Gesamtmessung“, „Energie Heizen“, „Messung Heizen“, Warmwasser „Energie“/„Messung“, jeweils mit Messung E-Heizer), sonst die ganzen kWh („gesamte Energieabgabe“, „Gesamtenergieverbrauch“ …). „heute“ ab Mitternacht, „Monat“ ab dem 1., „Jahr“ ab 1. Januar, „7 Tage“ heute und die sechs Tage davor, „gesamt“ seit Inbetriebnahme. Unter 0,2 kWh Strom im Zeitraum zeigt die Arbeitszahl „–“. Das EMS-ESP nennt die Arbeitszahl seit Inbetriebnahme „COP“ – gemeint ist dasselbe wie hier „Arbeitszahl gesamt“.
- **Eigener Stromzähler (nur Wärmepumpe, optional):** Die Wärmepumpe zählt ihren Strom selbst; Umwälzpumpen, Steuerung und Standby fehlen dabei oft. Mit einem eigenen Zähler (Zählerstand in kWh, z. B. Shelly 3EM Pro) rechnen Arbeitszahl und Heizkosten mit dem gemessenen Strom; „gesamt“ sowie Heizen und Warmwasser getrennt bleiben laut Wärmepumpe (der Zähler trennt das nicht). Der Zähler muss als Zähler archiviert sein. Beginnt sein Archiv später als das der Wärmepumpe, rechnet das Modul Wärme und Strom erst ab dann, damit die Arbeitszahl stimmt. Eine Leistungs-Variable (W) zeigt die Kachel als „gemessen“.
- **Rechnung Kessel:** Energieeinsatz = Zuwachs der Zähler des Kessels für Heizen und Warmwasser („Messung“, sonst Gaszähler bzw. „Energie“). Brennerstarts und Laufzeit je Start aus Brennerstarts und Brennerlaufzeit.
- **Heizkosten:** Fester Preis in ct/kWh – er gilt für den ganzen Zeitraum, eine Änderung wirkt also auch rückwirkend. Oder eine Preis-Variable (ct oder €/kWh, z. B. dynamischer Tarif) – sie hat Vorrang und muss archiviert sein; jede Stunde wird mit ihrem Durchschnittspreis gerechnet.
- Weitere Zähler (Messung E-Heizer, Kompressorzeit für Kühlen oder Pool) werden erst verlangt, wenn sie etwas gezählt haben.
- Ohne Archiv zeigen angelegte Auswertungs-Variablen „–“ (Wert 0).

### Warnungen – Takt & Starts

Eingestellt im Gateway unter „Meldungen“. Braucht den Bereich „Auswertung“ mit Starts und Laufzeit als Zähler im Archiv, sonst gibt es keine Warnung. Zwei getrennte Warnungen, jede mit eigener Grenze, eigenem Push-Schalter und eigenem Text:

- **Heizung taktet** („Warnung unter Minuten je Start“): ab 4 Starts am Tag gilt eine mittlere Laufzeit darunter als Takten. Das EMS-ESP selbst markiert einen Tag unter 10 min je Start (Wärmepumpe) bzw. 5 min (Brenner) – das ist ein guter Wert. 0 = aus.
- **Viele Starts** („Warnung ab Starts pro Tag“): sagt nur, dass die Zahl der Starts erreicht ist, nicht dass die Heizung taktet. 0 = aus.
- Jede Warnung kommt höchstens einmal am Tag ins Meldungsfenster, am nächsten Tag die Erledigt-Meldung. Mit „Warnung auch als Push-Nachricht senden“ kommt sie zusätzlich aufs Handy. „Text bearbeiten …“: Platzhalter {Starts}, {Laufzeit}, {Schwelle}, {Minuten}, {Arbeitszahl}. Ist noch keine Laufzeit gezählt (kurz nach Mitternacht), lässt der Standardtext von „Viele Starts“ sie weg.
- Update von Build 24 oder älter: Bisher standen die Warnungen im Bereich „Auswertung“. Im Gateway unter „Meldungen“ auf „Bisherige Einstellungen übernehmen“ klicken, danach „Änderungen übernehmen“. Bis dahin gelten die alten Einstellungen weiter.

### Gateway als Zentrale

Das Gateway hat eigene Variablen zum Zustand der ganzen Anlage, auswählbar unter „Variablen der Zentrale“: Verbindung, Status, Letzte Meldung vom EMS-ESP, Firmware, Störung jetzt (nur wenn die Anlage einen Fehlercode meldet), Letzte Störung, Störungen seit Einrichten, Störungsprotokoll (Tabelle als Webinhalt, die letzten 10) und Wartung (nur wenn die Anlage einen Wartungsplan meldet: „am 18.12.2027“, „in 1200 h“, „fällig (H03)“, „kein Wartungsplan“). Grundauswahl: Verbindung, Status, Störung jetzt, Letzte Störung, Wartung.

### Störungen

Die Geräte melden ihren „Letzten Fehler“. Das Modul schreibt jeden neuen Eintrag ins Störungsprotokoll (unten im Gateway, die letzten 50, Klick zeigt Ursache und Maßnahme), mit Warnung im Meldungsfenster und auf Wunsch als Push-Nachricht. Was ein Gerät beim Einrichten schon meldet, kommt einmal ins Protokoll (mit *), aber ohne Warnung und Push.

Jede Störung steht mit einem Eintrag im Protokoll:

- **Stand:** „besteht seit …“ (rot hinterlegt), „erledigt …“ oder „Ende unbekannt“. Das EMS-ESP meldet je Gerät nur die letzte Störung – kommt die nächste, bevor das Ende gemeldet wurde, bleibt es unbekannt.
- **Art:** Störung oder Wartung, wie es im Fehlercode-Paket steht (z. B. H03 = Wartung). Ohne Paket oder bei unbekanntem Code zählt der Eintrag als Störung.
- Ist eine Störung vorbei, kommt eine Erledigt-Meldung ins Meldungsfenster, auf Wunsch auch als Push-Nachricht. Wartungscodes laufen über „Wartung fällig“, nicht über „Neue Störung“.
- „Letzte Störung“ und „Störungen seit Einrichten“ zählen nur Störungen, keine Wartungen.

**Erklärungen:** Ist im EMS-ESP ein Fehlercode-Paket installiert (EMS-ESP → Einstellungen → Herunterladen/Hochladen, Pakete von github.com/emsesp/faultcodes), liest das Modul die Erklärung von dort und zeigt sie im Protokoll, in „Letzte Störung“ und in der Push-Nachricht. Es gelten dieselben Regeln wie in der EMS-ESP-Oberfläche (Marke, Gerät, Zusatzcode) – Symcon zeigt also dieselbe Erklärung bzw. ebenfalls keine. Das Modul liefert selbst keine Texte mit, die Erklärungen sind ohne Gewähr. Ein später installiertes Paket findet das Modul innerhalb einer Stunde.

**Anmeldung für die Erklärungen:** Das EMS-ESP gibt seine Fehlercode-Pakete nur nach einer Anmeldung heraus – der API-Schlüssel reicht dafür nicht (HTTP 401). Im Gateway unter „Störungen und Wartung“ → „Erklärungen einrichten …“ trägt man deshalb einen Benutzer des EMS-ESP mit Passwort ein. Ein Benutzer ohne Admin-Rechte genügt; am besten im EMS-ESP unter Einstellungen → Sicherheit → Benutzer einen eigenen anlegen (z. B. „symcon“) statt das Admin-Passwort zu nehmen. „Anmeldung prüfen“ zeigt sofort, ob es klappt und welches Paket gefunden wurde. Das Modul meldet sich wie die Weboberfläche an (/rest/signIn), behält die Anmeldung im Arbeitsspeicher und meldet sich bei Bedarf neu an; das Passwort geht nur an das EMS-ESP und steht nie im Debug. Felder leer = keine Erklärungen, sonst ändert sich nichts.

### Kachel

Das Gateway hat eine eigene Kachel für die Kachel-Visualisierung (nur Anzeige): Kopf mit dem, was die Wärmepumpe bzw. der Kessel gerade tut (Heizen, Warmwasser, Abtauen, Kühlen, Standby), Leistung und Kompressor-Drehzahl; darunter die Leistung der letzten 24 Stunden, Außen-, Vorlauf/Rücklauf- und Warmwassertemperatur mit kleinem Tagesverlauf, eine Zeile je Heizkreis, „Heute“ (Wärmepumpe: Arbeitszahl, Strom + Umwelt = Wärme; Kessel: Energieeinsatz Heizen/Warmwasser; dazu Starts, Laufzeit je Start – orange bei Takten – und Heizkosten) und unten „Keine Störung“ mit Wartung und Druck bzw. die Störung der letzten 24 Stunden in Rot. Als kleine Kachel: Zustand, Leistung, Außen und Warmwasser.

Oben wählt man zwischen „Übersicht“ und „Energie“ (die Kachel merkt sich die Wahl je Gerät). „Energie“: Zeitraum heute/Monat/Jahr/gesamt, Alles/Heizen/Warmwasser, Ring mit Arbeitszahl bzw. Energieeinsatz, Strom (Zähler) + Umwelt = Wärme, Abtauen, Werte laut Wärmepumpe, Heizkosten; darunter der Verlauf je Tag (7), Monat (12) oder Jahr mit Arbeitszahl bzw. kWh und Außentemperatur, 7-Tage-Arbeitszahl und Ø außen.

Die Kachel zeigt alles, was die Anlage meldet – auch Werte, für die keine Variable angelegt ist.

Verlauf: Kurven gibt es nur für archivierte Variablen (Leistungsaufnahme bzw. gewählte Leistungs-Variable, Außen-, Vorlauf-, Rücklauf-, Warmwassertemperatur; 5-Minuten-Werte, je zwei gemittelt). Auch „Heute“ und der Reiter „Energie“ brauchen die archivierten Zähler (siehe „Auswertung“). Das Modul liest das Archiv nur und stellt dort nichts ein.

### Push-Nachrichten

Die Ziele stellt man einmal im Gateway unter „Benachrichtigungen“ ein: bis zu zwei Ziele – Kachel-Visualisierung, WebFront oder eine Instanz des Moduls „Pushover“ (Module Store), auch gemischt. Neben jedem Feld steht, was das Modul erkannt hat. „Test-Push senden“ prüft die Ziele.

Welche Meldungen als Push kommen, schaltet man im Gateway ein, unter „Störungen und Wartung“ und „Meldungen“ – je Meldung ein Schalter (ab Werk aus) und „Text bearbeiten …“ mit Titel, Text, Platzhaltern, Vorschau, „Standardtext“ und „Test senden“. Unter „Meldungen“ steht auch „Alle Meldungen im Überblick“ – jede Meldung mit Abschnitt, Bedingung und Push an/aus:

| Meldung | wo | Platzhalter |
|---|---|---|
| Neue Störung | Gateway → Störungen und Wartung | {Quelle}, {Code}, {Zusatzcode}, {Zeitraum}, {Bedeutung} |
| Störung erledigt | Gateway → Störungen und Wartung | {Quelle}, {Code}, {Zusatzcode}, {Zeitraum}, {Bedeutung} |
| Wartung fällig | Gateway → Störungen und Wartung | {Code} |
| EMS-ESP offline | Gateway → Meldungen | {Name}, {Seit} |
| Keine Meldungen seit 10 Minuten | Gateway → Meldungen | {Name}, {Seit} |
| Befehl nicht übernommen | Gateway → Meldungen | {Wert}, {Gesendet}, {Gemeldet} |
| Heizung taktet | Gateway → Meldungen | {Starts}, {Laufzeit}, {Schwelle}, {Minuten}, {Arbeitszahl} |
| Viele Starts | Gateway → Meldungen | {Starts}, {Laufzeit}, {Schwelle}, {Minuten}, {Arbeitszahl} |

Push gibt es nur beim Problem; die Erledigt-Meldungen stehen im Meldungsfenster. Bei einer Visualisierung geht die Nachricht an alle Geräte mit „Empfange Nachrichten“ (ein einzelnes Gerät lässt sich in Symcon nicht wählen), bei Pushover an die Geräte des Pushover-Kontos. Titel werden nach 32, Texte nach 256 Zeichen abgeschnitten.

## 5. Steuern

„Steuerung freigeben“ (je Bereich, ab Werk aus) macht alle Werte, die das EMS-ESP als änderbar meldet, in Symcon bedienbar: Auswahlwerte als Auswahl, Ein/Aus als Schalter, Zahlen als Schieberegler im erlaubten Bereich. Welche Werte änderbar sind, zeigt die Spalte „Änderbar“.

- Befehle gehen per MQTT an das EMS-ESP (Auswahlwerte als Nummer, Ein/Aus als 1/0 – unabhängig von der Sprache).
- Die Variable ändert sich erst, wenn das EMS-ESP den neuen Wert meldet. Kommt er nicht innerhalb von 90 Sekunden, steht eine Warnung in den Meldungen.
- Das EMS-ESP schützt den Heizungsregler vor zu häufigem Schreiben (ab Werk 10 Befehle pro Minute). Alle Befehle laufen über das Gateway, es hält mehr als 10 Befehle pro Minute zurück – für alle Bereiche zusammen.
- Viele Werte sind Einstellungen der Anlage, die im Regler dauerhaft gespeichert werden. Solche Werte nicht im Minutentakt per Skript ändern.

### Mit Schaltern und Tastern im Haus verknüpfen

Im Bereich unter „Steuerung“ lässt sich ein Wert der Anlage mit einem Schalter oder Taster in Symcon verknüpfen, ohne Skript. Zur Auswahl stehen änderbare Ein/Aus-Werte und Betriebsarten, die „aus“ und „an“ kennen (z. B. der Zirkulationspumpenmodus des Reglers).

| Spalte | Bedeutung |
|---|---|
| Schalter oder Taster | Variable vom Typ Boolean (KNX-Schalter, Aktor …) oder String (Taster, die einen Text schicken, z. B. über Zigbee2MQTT) |
| schaltet | Wert der Anlage |
| Bei Text | nur bei String: auf welchen Text reagiert wird. Es passt der Text, den Symcon anzeigt (z. B. „Einmal“), und der, den der Taster schickt (z. B. „single“), Groß- und Kleinschreibung egal. Je Text eine Zeile |
| Was passiert | **wie der Schalter:** beide folgen einander, an = an, aus = vorheriger Stand · **einschalten** · **zurückschalten** |
| Laufzeit (min) | danach schaltet das Modul von selbst zurück, 0 = ohne Zeit |
| Nochmal drücken | während der Laufzeit: **Zeit neu starten** (ab dem letzten Drücken) oder **Zeit läuft weiter** (Drücken wird ignoriert) |
| Stand | was die Zeile gerade macht, z. B. „an bis 18:42 Uhr, dann „auto““ |

- **Zurückschalten** stellt wieder ein, was vor dem Einschalten eingestellt war. Ein Zeitprogramm der Heizung läuft dann normal weiter.
- Noch einmal drücken schickt keinen neuen Befehl an die Anlage, die Zeit wird nicht dazugerechnet.
- Fehlersuche: Im Debug der Bereichs-Instanz steht unter „Link“ jedes Drücken und was daraus wurde.
- War der Wert schon an oder stellt ihn jemand während der Laufzeit um, lässt das Modul ihn in Ruhe.
- Die Laufzeit übersteht einen Neustart von Symcon. Übernimmt die Anlage das Zurückschalten nicht, versucht es das Modul dreimal und meldet dann eine Warnung.
- **Beide Richtungen** („wie der Schalter“): Geht die Anlage von selbst an oder aus, zieht der Schalter nach. Dafür muss seine Variable schaltbar sein (eine Aktion haben), sonst gilt nur Schalter → Anlage. Bei „einschalten“ stellt das Modul einen Boolean-Schalter nur wieder auf aus.
- Geht nur mit „Steuerung freigeben“. Mehrere Zeilen für denselben Wert sind möglich.

**Beispiel Zirkulationspumpe** (Umschalten von Hand getestet an einer Buderus WLW186i mit BC400): Den Zirkulationspumpenmodus der Wärmepumpe dauerhaft auf „kontinuierlich“ stellen, den des Reglers auf „aus“ oder „auto“. Dann zwei Zeilen für den Zirkulationspumpenmodus (Regler): „Einmal“ → einschalten, 10 Minuten, und „Zweimal“ → zurückschalten. Den Regler dabei nicht dauerhaft auf „an“ lassen, sonst läuft die Pumpe durch.

### Verbindung mit KNX über connect2KNX

Wählt man im **connect2KNX Device** einen EMS-ESP Bereich oder das EMS-ESP Gateway, ist je Variable gleich der passende KNX-Datentyp vorgeschlagen, und bei Betriebsarten und Zuständen steht dabei, was die Zahlen bedeuten. Nur die Gruppenadressen trägt man noch selbst ein. Im EMS-ESP Modul ist dafür nichts einzustellen.

- Beschrieben werden alle angelegten Variablen, außer „Letzte Meldung“ (Zeitpunkt) und Störungsprotokoll (HTML) im Gateway. Was davon auf den Bus geht, entscheidet man in connect2KNX.
- Vom Bus aus bedienen lassen sich Werte nur, wenn im Bereich „Steuerung freigeben“ an ist. Ohne Freigabe werden sie nur gemeldet.
- Energie geht als ganze kWh auf den Bus, das ist bei KNX so üblich.
- Betriebszeiten gehen als Zähler auf den Bus, Dauern in s, min oder h, Uhrzeiten (z. B. „Silentmodus Start“) als Zahl, wie sie im Modul steht.
- Schaltzeiten sind meist länger als ein KNX-Telegramm (14 Zeichen).

## 6. PHP-Befehle

| Befehl | Wirkung |
|---|---|
| `EMSESP_LoadNames(int $GatewayID): bool` | Lädt Namen, Einheiten und Auswahllisten neu über die API. |
| `RequestAction(int $VariablenID, $Wert)` | Ändert einen Wert (mit Freigabe), wie in der Visualisierung. |
| `EMSESPA_GetKNXDescription(int $BereichID): string`<br>`EMSESP_GetKNXDescription(int $GatewayID): string` | Beschreibt die vorhandenen Variablen für connect2KNX (JSON), leer ohne Variablen. Ändert nichts. |

## 7. Fehlersuche

- **„Noch keine Daten“:** Basis-Topic im Modul und im EMS-ESP vergleichen; in der Weboberfläche des EMS-ESP prüfen, ob MQTT verbunden ist; Benutzer/Passwort der MQTT-Server-Instanz.
- **Adresse wird nicht automatisch erkannt:** Das EMS-ESP meldet seine Adresse nur beim Verbinden mit dem Broker. Dann die IP-Adresse im Formular eintragen.
- **„Das EMS-ESP hat den API-Schlüssel abgelehnt“:** Schlüssel neu erstellen und vollständig einfügen (beginnt mit `emsesp_`). Ab Firmware 3.10 funktionieren alte Zugriffstoken nicht mehr.
- **„Das EMS-ESP unter … antwortet nicht“:** Adresse von Symcon aus erreichbar? Ggf. im Formular eintragen.
- **Status „EMS-ESP ist offline“:** Das EMS-ESP hat sich vom Broker abgemeldet (Neustart, WLAN, Strom).
- **Variablen nicht in Ordner verschieben:** Variablen gehören direkt unter ihre Bereichs-Instanz – in einem Ordner darunter findet das Modul sie nicht und legt sie neu an, schaltbare Werte funktionieren dort nicht. Verschieben lässt sich die ganze Bereichs-Instanz.
- **Bereich ohne Verbindung (Status 201):** Ist der Bereich mit dem richtigen Gateway verbunden („Gateway ändern“) und das Gateway aktiv?
- **Befehl nicht übernommen:** Debug des Gateways öffnen – „Send …“ zeigt Topic und Wert. Im EMS-ESP unter *Einstellungen → MQTT* müssen Befehle erlaubt sein; der Schreibschutz unter *Einstellungen → Anwendung → EMS-Bus* kann Befehle zurückhalten (steht dann im Abschnitt „EMS-ESP“ des Formulars).
- Ganz unten im Formular steht die installierte Version des Moduls – so sieht man, ob ein Update angekommen ist.

## 8. Lizenz und Markenhinweis

Copyright (c) 2026 Peter Chrisben – [CC BY-NC-SA 4.0](LICENSE).

Buderus, Bosch, Junkers, Nefit, Worcester und Sieger sind Marken ihres jeweiligen Inhabers. EMS-ESP ist ein privates Open-Source-Projekt. Dieses Modul ist ein privates Projekt und steht in keiner Verbindung zu den Herstellern oder zum EMS-ESP-Projekt.
