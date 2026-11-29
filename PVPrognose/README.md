🇬🇧 [English version](README.en.md)

# PV-Prognose

![Symcon](https://img.shields.io/badge/Symcon-PHPModul-blue)
![Modul Version](https://img.shields.io/badge/Modul_Version-0.31-blue)
![Symcon Version](https://img.shields.io/badge/Symcon_Version-9.0%2B-blue)
![License](https://img.shields.io/badge/License-PolyForm_Noncommercial_1.0.0-lightgrey)
[![Check Style](https://github.com/DG65/NRGPrognose/actions/workflows/check-style.yml/badge.svg)](https://github.com/DG65/NRGPrognose/actions/workflows/check-style.yml)
[![PayPal](https://img.shields.io/badge/PayPal-Me-blue?logo=paypal)](https://paypal.me/DietmarGureth)

**Physikbasierte PV-Erzeugungsprognose** für 1–5 Tage, je Generator (Dachfläche/MPP-Tracker), über
eine Wetter-/Solar-API. Liefert JSON-Profile zur direkten Nutzung durch ein EMS. Prefix: `PVF`.

## Funktionsweise

Für jeden Generator wird aus **Neigung**, **Azimut** und **kWp** mit den Einstrahlungsdaten einer
API die erwartete Leistung berechnet; alle Generatoren werden zur Gesamt-PV summiert.

**Azimut-Konvention:** 0° = Süd, −90° = Ost, +90° = West, ±180° = Nord. Andere Programme zählen anders (Home Assistant „Open-Meteo Solar Forecast“ wie der Kompass mit 180° = Süd, Solcast gegen den Uhrzeigersinn von Norden aus mit West = +90°). Unter der Generatorliste rechnet der Knopf „Azimut aus anderem Programm umrechnen“ solche Werte um; eine Statuszeile zeigt die Ausrichtung und warnt, wenn die Generatoren nach Norden zeigen. Der Knopf „Anlage mit PVGIS prüfen“ vergleicht die gespeicherten Generatoren mit PVGIS (Europäische Kommission): erwarteter Jahresertrag, beste Ausrichtung am Standort und, wenn die Leistung archiviert ist, der gemessene Ertrag der letzten 365 Tage. **Datenschutz:** Standort, Leistung, Neigung und Azimut gehen nur dann an `re.jrc.ec.europa.eu`, wenn du den Knopf drückst; es gibt keinen Hintergrundabruf, und es wird nichts verändert. Liegt die DC-Leistung der Generatoren deutlich über der Wechselrichterleistung (AC) der Wechselrichter (z. B. 2,1 MWp an 1,8 MW), trägst du unter der Generatorliste die **Wechselrichterleistung (AC) der Anlage** ein: Die Prognose bleibt dann bei höchstens diesem Wert, Tage an der Grenze zählen nicht für die Selbstkalibrierung. Standard 0 = keine Begrenzung.
**Neigung:** 0° = flach, 90° = senkrecht (typisches Satteldach 30–45°).

## Datenquellen

| Quelle | Eigenschaften |
|---|---|
| **Open-Meteo** (Standard) | Kostenlos, kein API-Schlüssel. Leistung = kWp × Einstrahlung/1000 × Performance-Ratio mit Temperatur-Abminderung. |
| **Forecast.Solar** | Liefert Leistung direkt; Gratis-Tarif ratenbegrenzt (nicht zu häufig abrufen). |
| **Solcast** | API-Schlüssel + Resource-ID je Generator; liefert als einzige Quelle ein echtes **P10/P90-Band**. Der Schlüssel wird nach dem Speichern sicher abgelegt (nicht im Formular sichtbar, nicht in Exporten). |

Bei Open-Meteo/Forecast.Solar ist P10 = P50 = P90 (eine Linie ohne Band).

## Voraussetzungen

- IP-Symcon ab **9.0**
- Pro Generator: Neigung, Azimut, kWp
- Für die Selbstkalibrierung und die Prognosegüte: eine **archivierte Leistungsvariable** je
  Generator (`PowerVar`, Einheit W/kW automatisch erkannt)

## Einrichtung

| Bereich | Bedeutung |
|---|---|
| **Generatoren** | Je Dachfläche/MPP-Tracker eine Zeile (Name, Neigung, Azimut, kWp, optional PowerVar/Faktor/SolcastID). Meldet der Wechselrichter die Erzeugung **negativ** (nachts oft ein kleiner positiver Standby-Bezug), schaltest du in der Spalte „Vorzeichen umkehren“ ein: Die Leistung wird dann als Ertrag gelesen, ein positiver Wert zählt als 0. Die Statuszeile „Vorzeichen“ unter „Selbstkalibrierung“ prüft die Werte der letzten 7 Tage. |
| **Quelle** | Open-Meteo / Forecast.Solar / Solcast. |
| **Selbstkalibrierung** (Open-Meteo) | Vergleicht gemessene mit modellierter Erzeugung und lernt einen Korrekturfaktor – fängt Verschattung, Verschmutzung und reale Modulleistung. **Je Generator ab-/anschaltbar** (Spalte „Kalibrieren"): Für abgeregelte Generatoren (DC-MPPT mit Strom-/Spannungslimit, Batterie-voll-Abregelung) ausschalten, damit die Prognose das **Potenzial** statt der künstlich gedrosselten Messung zeigt. |
| **Auflösung** | 60 / 30 / 15 Minuten – idealerweise deckungsgleich zur Lastprognose. |

## Statusvariablen

| Ident | Beschreibung |
|---|---|
| `PVF_Today` / `PVF_Tomorrow` / `PVF_DayAfter` | Prognoseprofil als JSON (`p10/p50/p90/mean` in W je Slot, `kwh`, `slots`, `resolution`) |
| `PVF_kWhToday` / `…Tomorrow` / `…DayAfter` | Tageserzeugung der Prognose (kWh) |
| `PVF_ErrorMAPE` | Mittlerer Betragsfehler der letzten Tage (%) |
| `PVF_Accuracy` | Prognosegüte als Text: Tagesanzahl, Bias, \|Ø-Fehler\| |
| `PVF_Status` / `PVF_LastUpdate` | Status und Zeitpunkt der letzten Berechnung |

## Unsicherheitsband aus echten Prognosefehlern (optional)

**Open-Meteo und Forecast.Solar liefern nur eine Linie** (`p10 = p50 = p90`) — also gar kein
Unsicherheitsband. Aus den **gemessenen Abweichungen** der letzten Tage (gespeicherter Snapshot gegen
Ist) lässt sich erstmals ein echtes Band bilden; P90 bedeutet dann „in 90 % der Fälle lag der reale
Wert darunter".

| Modus | Wirkung |
|---|---|
| **Band der Datenquelle** (Standard) | wie bisher (bei Open-Meteo/Forecast.Solar: kein Band) |
| **Nur Band** | P10/P90 aus realen Fehlern; Prognosewert (P50) und kWh bleiben unverändert |
| **Band + Pegelkorrektur** | zusätzlich wird ein systematischer Fehler (Bias) nachgezogen |

Nacht- und Dämmerungsslots werden dabei ausgeblendet (dort ist die Prognose ≈ 0 und das Verhältnis
Ist/Soll bedeutungslos). Greift erst ab **3 auswertbaren Tagen** und benötigt die `PowerVar` je
Generator; vorher bleibt automatisch der Standard aktiv. Bei **Solcast** gibt es bereits ein natives
Band. Die wirksamen Faktoren stehen in der Variable *Prognosegüte*.

## Prognosegüte (Soll vs. Ist)

Vergleicht die frühere Day-Ahead-Prognose vergangener Tage (Snapshots) mit der gemessenen Erzeugung
(Summe der `PowerVar`). **Bias** + bedeutet überschätzt (z. B. Verschattung → Kalibrierung
aktivieren), **\|Ø-Fehler\|** ist der mittlere Betrag.

**Sondereffekte werden ausgeschlossen** (NRG-Stack, sobald ein EMS mit `EMS_GetSpecialEvents`
installiert ist): Tage mit externem Regeleingriff (§14a-Dimmung, Tibber-Regelenergie,
Direktvermarktung, EMS-Schutzabschaltung, negativer Börsenpreis) fließen weder in Bias/\|Ø-Fehler\| noch in
die Residuen-Quantile noch in die Selbstkalibrierung ein — eine abgeregelte Messung würde sonst als „Modell zu
hoch" gelernt. Maßgeblich ist, was ein Ereignis verfälscht (Feld `affects` im EMS-Vertrag 1.1): Es zählt, wenn
es die PV-Erzeugung betrifft; Ereignisse, die nur die Last betreffen (Grid Rewards, Boost), bleiben außen vor.
Ohne EMS (oder ohne diese Funktion) bleibt das Verhalten unverändert.

## Schnee auf den Modulen (FrigateHub)

Meldet das Modul **FrigateHub** (Beobachtungsfläche der Art „PV-Module“, Beobachtung `snow_pv`) die Module als
bedeckt, kann die Prognose von **heute** das berücksichtigen. Der Schalter „Schnee auf den Modulen
berücksichtigen“ (allgemeine Einstellungen) ist **standardmäßig aus**: Ohne deine Zustimmung ändert sich nie ein
Prognosewert. Eingeschaltet, werden bei „bedeckt“ und einer Sicherheit ab 70 % alle Slots **ab jetzt** auf 0
gesetzt, bis FrigateHub die Module wieder als frei meldet; vergangene Slots bleiben. „Teilweise bedeckt“ hat
keinen festen Faktor und ändert nichts. **Spätere Tage bleiben unverändert** — wann Schnee abrutscht, weiß keine
Quelle. Beobachtungen, deren letzte Prüfung länger als 2 Stunden zurückliegt (oder deren `validUntil` abgelaufen
ist), gelten als unbekannt. Ohne FrigateHub bleibt alles wie bisher.

Die Korrektur wird beim **Lesen** aufgelegt: Der gespeicherte Stand (`PVF_Today`, Snapshots) bleibt die reine
Modellprognose, damit Prognosegüte, Residuen und Selbstkalibrierung nie aus einer Schneekorrektur lernen. Wer
`PVF_Today` direkt liest, sieht die Korrektur deshalb nicht; `PVF_GetForecast($id, 0)` und
`PVF_GetEnergyWindow()` enthalten sie. Schneetage im **Training** schließt das EMS über seine Sondereffekte
(`EMS_GetSpecialEvents`, `affects` ∋ `pv`) aus, dafür baut die PVPrognose nichts.

## Öffentliche Funktionen

```php
// Prognose eines Tages holen: $offset 0=heute, 1=morgen, 2=übermorgen, 3/4=Tag 4/5
$fc = PVF_GetForecast(int $InstanzID, int $offset);

// Gespeicherte Prognose (Soll) eines vergangenen Tages ('Y-m-d')
$snap = PVF_GetSnapshot(int $InstanzID, string $date); // [] wenn kein Snapshot

// Sofortige Neuberechnung / Neuladen der Vorhersage
PVF_Rebuild(int $InstanzID);

// Gesamte Modulfläche (m²) über alle Generatoren = Σ Anzahl × Fläche je Modul
// (z.B. für das Modul InverterHub). Auch als Statusvariable PVF_ModuleArea.
$m2 = PVF_GetModuleArea(int $InstanzID);

// Modulfläche je Generator: Liste [{name, modules, areaPerModule, area}]
$perGen = PVF_GetModuleAreas(int $InstanzID);

// Erwartete PV-Erzeugung (kWh) in einem beliebigen Zeitfenster — symmetrisch zu
// LFC_GetEnergyWindow, eigenständig (keine Kopplung zu LFC). Deckt bis zu 5 Tage ab;
// 'coverage' (0..1) zeigt an, welcher Anteil tatsächlich mit einem echten Modell
// abgedeckt ist (0 bei API-/Netzwerkfehler oder fehlenden Generatoren).
$w = PVF_GetEnergyWindow(int $InstanzID, int $fromTs, int $toTs);
// => ['contractVersion'=>'1.0', 'from'=>.., 'to'=>.., 'kwh'=>.., 'coverage'=>..]
```

## Modul-Metadaten (für InverterHub)

Je Generator lassen sich **Modulanzahl** sowie **Modullänge** und **Modulbreite (mm)** hinterlegen.
Die Fläche je Modul wird daraus berechnet (Länge × Breite). Diese Angaben fließen **nicht** in die
Ertragsprognose ein, sondern werden zur **Gesamtfläche** aufsummiert (Anzahl × Länge × Breite) und als
Statusvariable `PVF_ModuleArea` sowie über `PVF_GetModuleArea()` bereitgestellt. Die Fläche **je
Generator** liefert `PVF_GetModuleAreas()` als Liste (`name`, `modules`, `lengthMM`, `widthMM`,
`areaPerModule`, `area`) – gedacht zur Übernahme durch das Modul **InverterHub**.

## Lizenz und Gewerbegrenze

Für die private und nicht-kommerzielle Nutzung ist das Modul frei (PolyForm Noncommercial 1.0.0). Als **gewerblich** gilt eine Anlage mit **mehr als 30 kWp PV-Leistung** (Summe der Generatorzeilen) **oder mehr als 30 kW Wechselrichterleistung** (Feld „Wechselrichterleistung (AC) der Anlage“). Genau 30 gilt als privat; Batterie, Wallboxen und Verbrauch zählen nicht.

- **Ab dem Überschreiten** erscheint oben im Formular ein Lizenzhinweis, alles läuft weiter.
- **Nach 30 Tagen Probezeit** pausiert die Prognose: Alle Abrufe (`PVF_GetForecast`, `PVF_GetSnapshot`, `PVF_GetIntradaySnapshot`, `PVF_GetEnergyWindow`) liefern leere Daten mit `licensed = false`, die Variablen stehen auf 0. Die Instanz bleibt bedienbar und lässt sich jederzeit neu konfigurieren; ein gültiger Schlüssel hebt die Pause sofort auf.
- **Das Datum des ersten Überschreitens** wird einmal gemerkt und nie zurückgesetzt. Auch eine Neuinstallation eines einzelnen Moduls startet die Probezeit nicht neu, weil die Module des NRG-Stack das Datum untereinander abgleichen (`PVF_GetLicenseSince`).
- **Der Lizenzschlüssel** gilt für den ganzen NRG-Stack. Du trägst ihn einmal in einem beliebigen Modul unter „Über dieses Modul“ ein; die anderen Module lesen ihn dort nur. Die Prüfung läuft offline (Signatur), es werden keine Daten gesendet.
- Lizenz erwerben oder Fragen: siehe „Über dieses Modul“ im Formular.

## Einrichtungsassistent (ab Symcon 9.1)

Unter „PV-Generatoren“ im Formular öffnet der Knopf „Einrichtungsassistent: Generatoren“ einen Assistenten mit mehreren Seiten:

1. **Standort:** auf einer **Karte** (der Marker ist mit dem Standort deiner Symcon-Installation vorbelegt; verschiebe ihn auf das Dach der Anlage). Dieselbe Karte gibt es im Formular unter „Vorhersagequelle“ als Knopf „Standort auf der Karte wählen“.
2. **Generator:** Name, **Anzahl der Module und Leistung eines Moduls in Wp** (aus Datenblatt oder Typenschild; die kWp des Generators rechnet der Assistent selbst, eine Moduldatenbank gibt es nicht), Neigung und Richtung. Länge und Breite der Module sind optional (Datenblatt, nur für die Modulfläche). Die Richtung gibst du so ein, wie dein Programm sie zählt (wie in diesem Modul, Kompass wie in Home Assistant oder Solcast); der Assistent rechnet sie um. Optional wählst du die archivierte Leistungsvariable des Wechselrichters. Eine Variable, die schon bei einem anderen Generator eingetragen ist oder nicht archiviert wird, lehnt der Assistent ab.
3. **Weiterer Generator?** Dann beginnt Seite 2 von vorn. „Zurück“ nimmt den zuletzt eingegebenen Generator wieder heraus.
4. **Wechselrichterleistung (AC)** (optional).
5. **Zusammenfassung** mit der umgerechneten Richtung und einer Warnung bei Nordausrichtung.

Mit „OK“ werden die Generatoren **an die gespeicherte Liste angehängt und sofort gespeichert** (nichts wird entfernt), Standort und Wechselrichterleistung werden mitgespeichert. Vorher sichert das Modul die bisherige Liste; der Knopf „Letzte Generatorliste wiederherstellen“ (er erscheint, sobald es eine Sicherung gibt) holt sie zurück. Wird die Liste dadurch nicht länger, ändert der Assistent nichts. Danach das Konfigurationsformular **ohne Speichern schließen und neu öffnen**, sonst zeigt es den alten Stand; dann prüft „Anlage mit PVGIS prüfen“ das Ergebnis. Bricht man ab, bleibt alles unverändert.

## Sprachen

Das Modul ist zweisprachig (Deutsch/Englisch): Formular, Statusmeldungen, Hinweise und die Namen neu angelegter Variablen folgen der Symcon-Sprache. Die Quelltexte sind englisch, die deutsche Fassung steht in `locale.json`. Bereits vorhandene Variablen behalten ihren Namen.

Teil der **[EnergiePrognose-Suite](https://github.com/DG65/NRGPrognose)** – zusammen mit *Lastprognose*
und der Prognose-Kachel im NRG-Dashboard.

> **Teil des NRG-Stack** — dem Energie-Modulverbund von DG65 (Messen · Wissen · Entscheiden · Steuern · Zeigen). Welche Modulstände zusammen getestet sind, listet das [Manifest](https://github.com/DG65/NRGEMS/blob/main/SUITE.md).
