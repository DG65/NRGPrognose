🇬🇧 [English version](README.en.md)

# Lastprognose

![Symcon](https://img.shields.io/badge/Symcon-PHPModul-blue)
![Modul Version](https://img.shields.io/badge/Modul_Version-0.31-blue)
![Symcon Version](https://img.shields.io/badge/Symcon_Version-9.0%2B-blue)
![License](https://img.shields.io/badge/License-PolyForm_Noncommercial_1.0.0-lightgrey)
[![Check Style](https://github.com/DG65/NRGPrognose/actions/workflows/check-style.yml/badge.svg)](https://github.com/DG65/NRGPrognose/actions/workflows/check-style.yml)
[![PayPal](https://img.shields.io/badge/PayPal-Me-blue?logo=paypal)](https://paypal.me/DietmarGureth)

Erstellt aus deinen IP-Symcon-Archivdaten eine **1–5-Tage-Verbrauchsprognose** und liefert sie als
JSON-Profil (P10/P50/P90 je Zeitslot) zur direkten Nutzung durch ein EMS. Prefix der Funktionen: `LFC`.

## Funktionsweise

Statt den Verbrauch in starre Gruppen (Tageszeit × Jahreszeit × Wochentag …) zu zwängen, sucht das
Modul über ein **Ähnliche-Tage-Verfahren (k-NN)** die *k* ähnlichsten Vergangenheitstage und
verdichtet deren gemessene Tagesprofile zu einer Prognose mit Unsicherheitsband:

- **P50** – wahrscheinlichster Verlauf (Median)
- **P10 / P90** – Unter-/Obergrenze (10 % bzw. 90 % der ähnlichen Tage lagen darunter)

Die Ähnlichkeit eines Tages wird aus **Tagtyp** (Werktag/Sa/So+Feiertag), **Tageslänge**,
**Heizgrad** (aus der Außentemperatur) und **Anwesenheit** bestimmt.

## Voraussetzungen

- IP-Symcon ab **9.0**
- Eine **archivierte Leistungsvariable** des Hausverbrauchs (Watt oder Kilowatt – wird automatisch
  erkannt) **oder ein Energiezähler** (Wh oder kWh), den das Archiv mit dem Aggregationstyp **„Zähler“** führt (seit Build 205).
- Optional, aber empfohlen: Außentemperatur (archiviert) und ein Anwesenheitssignal.

## Einrichtung

| Bereich | Bedeutung |
|---|---|
| **Hausverbrauch** | Pflicht: archivierte Leistungsvariable oder Energiezähler. Einheit W/kW (Zähler: Wh/kWh) automatisch oder manuell. Bleibt das Feld leer und gibt es genau **einen MeterHub-Zähler mit der Funktion „Hausverbrauch“** (Leistung in W, archiviert, aktuell), wird dessen Leistung automatisch übernommen — das Formular zeigt Zähler, Variable und Vertrag („🔗 automatisch übernommen“). Mehrere solche Zähler werden nicht geraten (⚠️, Variable selbst wählen); ein Zähler, dessen Werte nicht wie eine positive Hauslast aussehen (Vorzeichen unklar), wird nicht automatisch genommen; eine eigene Variable hat immer Vorrang. Andere Quellen (abgeleiteter EMS-Wert, „Last gesamt“ des Wechselrichters) werden bewusst nicht automatisch genommen. |
| **Abzugsliste** (eigener Abschnitt „Abzuziehende Verbraucher“) | Steuerbare Lasten (Wallbox, Batterie-Ladung), die **vom Hausverbrauch abgezogen** werden – so lernt das Modul die planbare **Grundlast**. Preisgesteuertes Laden plant das EMS selbst. **Diese Variablen müssen archiviert sein**, sonst können sie nicht abgezogen werden (der Status meldet nicht archivierte Variablen). **Wärmepumpe und Klimaanlage gehören nicht hierher**, sondern unter „Temperaturabhängige Geräte“; sie werden dort automatisch von der Grundlast abgezogen, ein Eintrag in beiden Listen würde sie doppelt abziehen. |
| **Wallboxen automatisch abziehen** *(optional, Standard aus)* | Erkennt Wallboxen der NRG-Stack-Hubs (ChargerHub/OCPPHub) über deren Schnittstelle und zieht ihre **archivierte** Ladeleistung zusätzlich zur Abzugsliste ab. Jede Wallbox nur einmal (Abgleich über die Seriennummer, auch wenn sie über beide Hubs erreichbar ist). Nur einschalten, wenn die Hausverbrauch-Variable die Ladeleistung **enthält**; von Hand eingetragene Wallboxen dann aus der Liste entfernen, sonst wird doppelt abgezogen. Die Status-Zeile nennt erkannte und ignorierte Wallboxen. |
| **Wärmepumpe / Klima** | Optional, je Gerät über Temperaturregression: Heizen, Kühlen oder beides (V-Kurve, z. B. Luft-Luft-WP). Ab Build 152 fließt der Geräteanteil in die Prognose ein (Gesamt = Grundlast + Geräte; Schalter „in die Prognose einrechnen“, Standard an): Tages-kWh aus der Regression, Tagesprofil aus den 7 Tagen mit der ähnlichsten Temperatur, Unsicherheitsband aus der Streuung der Regression. Die Geräte werden beim Lernen der Grundlast automatisch abgezogen. Die Temperaturvorhersage kommt von OpenWeatherData oder, wenn es die nicht gibt, von der PVPrognose (Open-Meteo). Ab Build 168 folgt die Tages-kWh der Geräte zusätzlich den letzten Tagen (Pegel-Nachführung, Schalter „Pegel der Geräte an die letzten Tage anpassen“, Standard an): Median von Ist/Regression der letzten 3 Tage, begrenzt auf ×0,7 … ×1,6, derselbe Faktor für alle Vorhersagetage; die Statuszeile nennt ihn. |
| **Anwesenheit** | Bool/0..1 (z. B. Geofencing). Bei einer *Abwesenheits*-Variable die Logik invertieren. |
| **Temperaturvorhersage** | Auto (OpenWeatherData-Instanz), eigene Tagesmittel-Variablen, Ident-Muster oder – ohne Quelle – saisonales Normal aus dem Archiv. Bei **mehreren** OpenWeatherData-Instanzen lässt sich die relevante explizit wählen (leer = erste automatisch). |
| **Auflösung** | 60 / 30 / 15 Minuten. 60 min ist robust; feinere Raster brauchen entsprechend feine Archivierung. |
| **Bundesland** | Für regionale Feiertage. |

## Energiezähler als Quelle (seit Build 205)

Hausverbrauch, Abzugsliste und temperaturabhängige Geräte dürfen statt einer **Leistung** (W/kW) auch ein **Energiezähler** (Wh/kWh) sein. Voraussetzung: Die Variable ist im Archiv mit dem **Aggregationstyp „Zähler“** eingestellt. Dann liefert das Archiv je Zeitraum den **Verbrauch** (Überläufe und Zählerwechsel behandelt Symcon selbst); das Modul rechnet daraus die Ø-Leistung je Slot.

- **Stundenraster (60 min):** beim Zähler aus dem Stundenaggregat. **Viertel-/Halbstunde:** aus der 5-Minuten-Stufe des Archivs (eine 15-Minuten-Stufe gibt es nicht); fehlt sie, wird das Stundenaggregat gleichmäßig auf die Slots der Stunde verteilt.
- **Einheit:** aus dem Profil-Suffix (Wh/kWh/MWh), sonst aus der Größenordnung des größten Tagesverbrauchs der letzten 7 Tage, sonst kWh; fest wählbar über „Einheit“ (W bedeutet bei einem Zähler Wh, kW bedeutet kWh). Die Statuszeile „Einheit“ nennt Einheit und Quelle.
- **Falle:** Ist ein Zählerstand im Archiv als normaler Wert (Aggregationstyp „Standard“) archiviert, würde der Stand als Leistung gelesen. Das Modul erkennt einen Energiezähler am Profil-Suffix (Wh/kWh/MWh) und **warnt in der Statuszeile**, mit dem Hinweis, den Aggregationstyp im Archiv auf „Zähler“ zu stellen. Danach wirkt es für neue Werte; für schon archivierte Zeiträume hilft eine Neuaggregation in der Archivsteuerung.
- Leistungsvariablen verhalten sich unverändert. Die automatische Erkennung des Hausverbrauchs über MeterHub liefert weiter nur Leistung.

## Statusvariablen

| Ident | Beschreibung |
|---|---|
| `LFC_Today` / `LFC_Tomorrow` / `LFC_DayAfter` | Prognoseprofil als JSON (`p10/p50/p90/mean` in W je Slot, `kwh`, `slots`, `resolution`) |
| `LFC_kWhToday` / `…Tomorrow` / `…DayAfter` | Tagesenergie der Prognose (kWh) |
| `LFC_WPkWhToday` / `…Tomorrow` / `…DayAfter` | Separater WP-/Klima-Anteil (kWh), falls konfiguriert |
| `LFC_ErrorMAPE` | Mittlerer Betragsfehler der letzten Tage (%) |
| `LFC_Accuracy` | Prognosegüte als Text: Tagesanzahl, Bias, \|Ø-Fehler\|, Journal-Werte der letzten 30 Tage |
| `LFC_Status` / `LFC_LastUpdate` | Status und Zeitpunkt der letzten Berechnung |

## Unsicherheitsband aus echten Prognosefehlern (optional)

Standardmäßig kommt das P10/P90-Band aus der **Streuung der ähnlichen Tage** — dadurch ist es oft
deutlich breiter als der tatsächliche Prognosefehler. Alternativ lässt sich das Band aus den
**gemessenen Abweichungen** der letzten Tage bilden (gespeicherter Snapshot gegen Ist); dann bedeutet
P90 wirklich „in 90 % der Fälle lag der reale Wert darunter".

| Modus | Wirkung |
|---|---|
| **Streuung ähnlicher Tage** (Standard) | wie bisher |
| **Nur Band** | P10/P90 aus den realen Fehlern; Prognosewert (P50) und kWh bleiben unverändert |
| **Band + Pegelkorrektur** | zusätzlich wird ein systematischer Fehler (Bias) nachgezogen |

Greift erst ab **3 auswertbaren Tagen** (und genügend Messpunkten) — vorher bleibt automatisch der
Standard aktiv. Die wirksamen Faktoren stehen in der Variable *Prognosegüte*.

## Prognosegüte (Soll vs. Ist)

Bei jeder Neuberechnung wird die frühere Day-Ahead-Prognose vergangener Tage (gespeicherte
Snapshots) mit dem gemessenen Ist verglichen. **Bias** zeigt systematische Über-/Unterschätzung
(+ = überschätzt), **\|Ø-Fehler\|** den mittleren Betrag. Die Werte füllen sich nach einigen Tagen
Laufzeit.

**Sondereffekte werden ausgeschlossen** (NRG-Stack, sobald ein EMS mit `EMS_GetSpecialEvents`
installiert ist): Tage mit externem Regeleingriff (§14a-Dimmung, Tibber-Regelenergie,
Direktvermarktung, EMS-Schutzabschaltung, Grid-Rewards- oder Boost-Ladung) fließen weder in
Bias/\|Ø-Fehler\| noch in die Residuen-Quantile noch in die Ähnliche-Tage-Suche (Lernmaterial) ein — sie
würden sonst eine gute Prognose fälschlich als Fehler werten bzw. die Ladeleistung als normalen Verbrauch
lernen. Maßgeblich ist, was ein Ereignis verfälscht (Feld `affects` im EMS-Vertrag 1.1): Es zählt, wenn es
die Last betrifft; Ereignisse, die nur die PV-Erzeugung betreffen (z. B. Negativpreis), bleiben außen vor.
Ohne EMS (oder ohne diese Funktion) bleibt das Verhalten unverändert. Reicht die saubere Historie nicht für
k Nachbarn, werden die nächsten Sondertage aufgefüllt.

## Prognose-Journal und Güte-Auswertung (seit Build 202)

Das Modul führt bis zu **ein Jahr lang einen Eintrag je Tag**: die Prognose (der erste, Day-Ahead-Stand), was das
Modell in diesem Moment wusste (Vorhersagetemperatur und ihre Quelle, Tagtyp, Anwesenheit, Zahl der ähnlichen Tage, Pegel der
Geräte) und ab dem Folgetag das gemessene Ist (Verbrauch, Grundlast, Geräte, Außentemperatur). Die ältesten Tage fallen nach
365 Tagen heraus; das Journal liegt in einem Attribut (kein Archiv, keine zusätzlichen Variablen) und ist rund 250 Byte je Tag
groß. Bestehende Snapshots der letzten 14 Tage werden beim ersten Lauf nach dem Update ohne Eingaben übernommen.

Ausgewertet werden nur vollständige Tage **ohne Sondereffekt, ohne Messlücke und mit mindestens 0,5 kWh**. Im Formular zeigt das
Panel **„Prognosegüte (Journal)“**: Bias, \|Ø-Fehler\| und Ist/Soll über 7, 30 und 365 Tage, die Auswertung nach tatsächlicher
Außentemperatur (unter 2 °C, 2 bis 8 °C, ab 8 °C), die Zerlegung der Abweichung in Wetter, Geräte, Grundlast und Rest sowie die
letzten 14 Tage einzeln (Prognose, gemessen, Abweichung, Temperatur Vorhersage/gemessen, Hinweise). Die Statuszeile *Prognosegüte*
nennt zusätzlich die 30-Tage-Werte des Journals.

**Vorzeichen:** *Bias* = (Soll − Ist) / Ist in %, **positiv = Prognose zu hoch**. *Ist/Soll* = Summe Ist / Summe Soll, **größer als 1 =
Prognose zu niedrig** (derselbe Sinn wie der Lastfaktor im EMS). Beide zählen bewusst in entgegengesetzte Richtung.

**Zerlegung** (kWh je Tag, Vorzeichen wie *Bias*): *Wetter* = was der Geräteanteil bei der tatsächlichen statt der vorhergesagten
Tagestemperatur anders ausgefallen wäre, *Geräte* = übriger Fehler des Geräteanteils (Pegel, Modell), *Grundlast* = Fehler der
Grundlast, *Rest* = Rundung und Abzugsliste. Zusammen ergibt es Soll − Ist. Sie gilt für Tage, deren Prognose den Geräteanteil
enthielt und deren Eingaben bekannt waren.

Dieselben Daten liefern zwei lesende Funktionen (ohne Archiv- oder Wetterabruf), Vertrag `LFC_CONTRACT_ACCURACY` 1.0:

```php
// Kennzahlen: windows.d7/d30/d365 {days,bias,mape,ratio,sollKwh,istKwh}, byTemperature[{from,to,…}], decomposition, journalDays, updated
$acc = LFC_GetAccuracy(int $InstanzID);

// Tageseinträge der vergangenen $days Tage (1 … 365) plus heute/morgen, neueste zuerst:
// date, sollKwh, istKwh, errorPct, sollBaseKwh/sollDevicesKwh/istBaseKwh/istDevicesKwh, tempForecast, tempForecastSource
// (owm|pvf|daily|ident; clim|last|base = nur ein Normalwert), tempActual, dayType, presence, neighbors, deviceLevel, weatherKwh,
// flags (special|gap|low), hasInputs, evaluated
$j = LFC_GetJournal(int $InstanzID, int $days);
```

Mit abgelaufener Probezeit liefern beide `licensed = false` und leere Werte; das Journal selbst bleibt erhalten.

## Öffentliche Funktionen

```php
// Prognose eines Tages holen: $offset 0=heute, 1=morgen, 2=übermorgen, 3/4=Tag 4/5
$fc = LFC_GetForecast(int $InstanzID, int $offset); // array mit p10/p50/p90/mean/kwh …

// Gespeicherte Prognose (Soll) eines vergangenen Tages ('Y-m-d')
$snap = LFC_GetSnapshot(int $InstanzID, string $date); // [] wenn kein Snapshot

// Sofortige Neuberechnung auslösen
LFC_Rebuild(int $InstanzID);

// Erwarteter Verbrauch (kWh) in einem beliebigen Zeitfenster, z.B. "von jetzt
// bis morgen früh, wenn die PV wieder produziert" — für ein dynamisches
// Batterie-Ziel-SoC statt eines festen Prozentwerts. Deckt bis zu 5 Tage ab
// (unser Horizont); 'coverage' (0..1) zeigt an, welcher Anteil des Fensters
// tatsächlich mit Prognosedaten abgedeckt ist (Fenster ohne Bezug zur PV —
// den PV-Startzeitpunkt bestimmt der Aufrufer selbst, z.B. aus PVF).
$w = LFC_GetEnergyWindow(int $InstanzID, int $fromTs, int $toTs);
// => ['contractVersion'=>'1.0', 'from'=>.., 'to'=>.., 'kwh'=>.., 'coverage'=>..]
```

## Lizenz und Gewerbegrenze

Für die private und nicht-kommerzielle Nutzung ist das Modul frei (PolyForm Noncommercial 1.0.0). Als **gewerblich** gilt eine Anlage mit **mehr als 30 kWp PV-Leistung oder mehr als 30 kW Wechselrichterleistung**. Die Lastprognose kennt die Anlage nicht selbst: Sie liest die Größe (nur lesend) aus dem PV-Prognose-Modul, ersatzweise aus dem EMS. Ohne beides findet keine Prüfung statt, das Modul bleibt unverändert. Genau 30 gilt als privat.

- **Ab dem Überschreiten** erscheint oben im Formular ein Lizenzhinweis, alles läuft weiter.
- **Nach 30 Tagen Probezeit** pausiert die Prognose: `LFC_GetForecast`, `LFC_GetSnapshot` und `LFC_GetEnergyWindow` liefern leere Daten mit `licensed = false`, die Variablen stehen auf 0. Ein gültiger Schlüssel hebt die Pause sofort auf.
- **Das Datum des ersten Überschreitens** wird einmal gemerkt und nie zurückgesetzt, und die Module des NRG-Stack gleichen es untereinander ab (`LFC_GetLicenseSince`).
- **Der Lizenzschlüssel** gilt für den ganzen NRG-Stack: einmal in einem beliebigen Modul unter „Über dieses Modul“ eintragen. Die Prüfung läuft offline, es werden keine Daten gesendet.

## Sprachen

Das Modul ist zweisprachig (Deutsch/Englisch): Formular, Statusmeldungen, Hinweise und die Namen neu angelegter Variablen folgen der Symcon-Sprache. Die Quelltexte sind englisch, die deutsche Fassung steht in `locale.json`. Bereits vorhandene Variablen behalten ihren Namen.

Teil der **[EnergiePrognose-Suite](https://github.com/DG65/NRGPrognose)** – zusammen mit *PV-Prognose*
und der Prognose-Kachel im NRG-Dashboard.

> **Teil des NRG-Stack** — dem Energie-Modulverbund von DG65 (Messen · Wissen · Entscheiden · Steuern · Zeigen). Welche Modulstände zusammen getestet sind, listet das [Manifest](https://github.com/DG65/NRGEMS/blob/main/SUITE.md).
