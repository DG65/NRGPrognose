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
| `PVF_SnowToday` / `PVF_SnowTomorrow` | Schneewarnung (−1 unbekannt, 0 keine, 1 möglich, 2 wahrscheinlich) |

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

## Schnee aus der Wettervorhersage (seit Build 206)

Die Einstellung „Schnee aus der Wettervorhersage“ (allgemeine Einstellungen) schätzt für heute und die Folgetage, ob
Schnee auf den Modulen liegt. Grundlage sind Neuschnee, Schneehöhe am Boden, Temperatur und Einstrahlung je
Ausrichtung von Open-Meteo (deine Koordinaten, ein zusätzlicher Abruf je Ausrichtung und Neuberechnung), auch wenn
die Prognose selbst aus Forecast.Solar oder Solcast kommt.

| Wahl | Wirkung |
|---|---|
| Aus | kein Abruf, kein Feld, Warnvariablen „unbekannt“ |
| **Nur Warnung** (Standard) | kein Prognosewert ändert sich |
| Warnung und Ertrag abziehen | `PVF_GetForecast`, `PVF_GetEnergyWindow` und die kWh-Variablen sind gekürzt |

**Modell** (NREL, Marion u. a. 2013; Vorgaben wie in pvlib `snow.coverage_nrel`): mehr als 1 cm Neuschnee in einer
Stunde bedeckt die Modulreihe. Abrutschen nur, wenn Lufttemperatur > Einstrahlung / (−80), dann je Stunde
0,197 × sin(Neigung) der Reihenhöhe. Weniger als 1 cm Schnee am Boden: frei. Eigene Ergänzung: ab 1 cm Neuschnee in
24 Stunden mindestens „möglich“. „Wahrscheinlich“ heißt: mindestens die Hälfte des Tagesertrags betroffen;
„möglich“ ab 5 %.

**Ergebnis:** Variablen `PVF_SnowToday` / `PVF_SnowTomorrow` (−1 unbekannt, 0 keine, 1 möglich, 2 wahrscheinlich)
und in `PVF_GetForecast` das Feld `snow` (`risk`, `lossFraction` 0…1, `snowfallCm` von Vortag 12 Uhr bis Tagesende,
`applied`, bei Abzug `kwhWithoutSnow`, `basis` `model`/`observation`, letzteres nur bei geeichter Kamerameldung). Das Feld fehlt, wenn keine Daten vorliegen,
die älter als 24 Stunden sind oder zu einem anderen Standort bzw. anderen Generatoren gehören.

**Lernen:** Tage mit mindestens halbem gerechnetem Verlust bleiben aus Selbstkalibrierung, Prognosegüte und
Tagesgang heraus. Fehlen deshalb zu viele Tage, gilt der letzte Kalibrierfaktor bis zu 60 Tage weiter.
Gespeicherte Day-Ahead-Prognosen bleiben die reine Modellprognose.

**Grenzen:** Das Modell stammt aus Messungen in Colorado und Wisconsin und ist an unseren Anlagen noch ungeprüft.
Die Schneevorhersage selbst ist unsicher, vor allem nahe 0 °C. Reif, Verwehungen und am unteren Rand gestauter
Schnee kommen nicht vor. Teilbedeckung wird linear abgezogen; wegen der Strangverschaltung ist der Verlust in
Wirklichkeit oft höher. Für Entscheidungen mit Kosten die gemessene Leistung am Tag selbst mitprüfen.

## Schnee auf den Modulen (FrigateHub)

> ⚠️ **Noch nicht an echtem Schnee geprüft.** FrigateHub liefert die Meldung ab 0.37.0 (derzeit Beta). Die Erkennung
> misst den Weißanteil in der Zone; ihre Schwellen wurden nur an künstlichen Bildern eingestellt. Sie meldet sich
> deshalb als nicht geeicht (`calibrated` = false) und verändert die Schneewarnung aus der Wettervorhersage **nicht**.
>
> Einrichtung: in Frigate eine Zone um die Module zeichnen und in der FrigateHub-Kamera-Instanz unter
> „❄️ Schnee auf PV-Modulen“ auswählen. Nachts und in der Dämmerung gibt es keine Meldung.

Meldet das Modul **FrigateHub** (Beobachtungsfläche der Art „PV-Module“, Beobachtung `snow_pv`) die Module als
bedeckt, kann die Prognose von **heute** das berücksichtigen. Der Schalter „Schnee auf den Modulen
berücksichtigen“ (allgemeine Einstellungen) ist **standardmäßig aus**: Ohne deine Zustimmung ändert sich nie ein
Prognosewert. Eingeschaltet, werden bei „bedeckt“ und einer Sicherheit ab 70 % alle Slots **ab jetzt** auf 0
gesetzt, bis FrigateHub die Module wieder als frei meldet; vergangene Slots bleiben. „Teilweise bedeckt“ hat
keinen festen Faktor und ändert nichts. Dieser Schalter ändert **spätere Tage nicht**. Nur eine **geeichte**
Beobachtung „frei“ oder „bedeckt“ setzt den Startzustand der Schätzung aus der Wettervorhersage (oben). Beobachtungen, deren letzte Prüfung länger als 2 Stunden zurückliegt (oder deren `validUntil` abgelaufen
ist), gelten als unbekannt. Ohne FrigateHub bleibt alles wie bisher.

Die Korrektur wird beim **Lesen** aufgelegt: Der gespeicherte Stand (`PVF_Today`, Snapshots) bleibt die reine
Modellprognose, damit Prognosegüte, Residuen und Selbstkalibrierung nie aus einer Schneekorrektur lernen. Wer
`PVF_Today` direkt liest, sieht die Korrektur deshalb nicht; `PVF_GetForecast($id, 0)` und
`PVF_GetEnergyWindow()` enthalten sie.

**Beim Lernen** erkennt nur die Schätzung aus der Wettervorhersage Schneetage (das EMS meldet dafür keinen
Sondereffekt). Ist sie ausgeschaltet, gehen Schneetage in die Selbstkalibrierung ein: Liegt an mehr als der Hälfte
der Kalibriertage Schnee, kann der Faktor bis auf 0,4 sinken.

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

## Registersuche im Einrichtungsassistenten

Im Einrichtungsassistenten (ab Symcon 9.1) gibt es nach dem Standort die optionale Seite **„Register“**. Sie sucht deine Anlage in einem **öffentlichen Register** und belegt die Seiten danach vor. Du wählst das **Land** (vorgeschlagen wird es aus dem Standort). In **Deutschland** genügt die **MaStR-Nummer der Einheit** (SEE und 12 Ziffern, aus deiner Registrierung im Marktstammdatenregister): Damit wird genau deine Anlage gefunden, ohne dass du Postleitzahl oder Leistung kennen musst. Ohne die Nummer genügt auch die **Inbetriebnahme** mit der Postleitzahl, auch ohne Leistung: der genaue Tag (TT.MM.JJJJ), nur der Monat (MM.JJJJ) oder nur das Jahr (JJJJ), aus deinen Unterlagen oder dem Schreiben des Netzbetreibers. Der Tag macht die Anlage meist eindeutig, bei Monat oder Jahr bleiben wenige Anlagen zur Auswahl. Die Leistung darf ungefähr sein: ohne Treffer sucht der Assistent stufenweise weiter (±2 %, ±10 %, ±25 %). Sonst gibst du die Leistung der Anlage in kWp an (die Postleitzahl ist freiwillig und wird sonst aus dem Standort ermittelt), auf Wunsch Modulzahl und Jahr der Inbetriebnahme. In der **Schweiz** brauchst du nichts einzugeben: Es werden die Anlagen in der Nähe des Standorts aufgelistet (mit Leistung und Jahr wird die Liste kürzer). Lässt du in Deutschland alle Felder leer oder wählst „Keine Suche“, wird die Seite übersprungen.

| | Deutschland | Schweiz |
|---|---|---|
| Register | Marktstammdatenregister der Bundesnetzagentur | Elektrizitätsproduktionsanlagen des Bundesamts für Energie (BFE) |
| Eingabe | MaStR-Nummer der Einheit, oder Leistung (Postleitzahl freiwillig, sonst aus dem Standort); auf Wunsch Modulzahl und Jahr | nichts nötig (der Standort kommt von der ersten Seite); auf Wunsch Leistung und Jahr |
| Gesendet wird | MaStR-Nummer, oder Postleitzahl und Leistung, an `marktstammdatenregister.de`; ohne eingegebene Postleitzahl zusätzlich die Koordinaten des Standorts an den Geocoding-Dienst `photon.komoot.io` (OpenStreetMap-Daten) | Koordinaten des Standorts (und Leistung, wenn angegeben) an `api3.geo.admin.ch` |
| Liefert | Leistung, Modulzahl, Nettonennleistung (Wechselrichter), Inbetriebnahme, **Klasse** von Ausrichtung und Neigung; Speicher desselben Betreibers | Leistung, Inbetriebnahme, **je Teilfläche** Neigung und Ausrichtung als genaue Werte; keine Modulzahl, keine Speicher |
| Datenschutz | private Anlagen anonymisiert (keine Anschrift, kein Name) | die Adresse steht im Register, wird aber nicht übernommen |

- **Gesendet** wird nur beim Klick auf „Weiter“ mit ausgefüllten Feldern; die Seite sagt vorher, was gesendet wird. Es wird nichts protokolliert.
- **Vorbelegung:** Der Assistent schlägt Modulzahl, Leistung je Modul (kWp geteilt durch Modulzahl), Neigung und Ausrichtung vor (Deutschland: Mitte der Klasse; Schweiz: erste Teilfläche) und die Wechselrichterleistung (Nettonennleistung). **Bitte alles an deinem Dach und am Datenblatt prüfen.** Hat die Anlage in der Schweiz mehrere Dachflächen, legst du für jede einen eigenen Generator an.
- **Koordinaten:** Das Register nennt Koordinaten nur bei nicht anonymisierten Einheiten, das sind Unternehmen und größere Anlagen. Liegt ein Treffer mit Koordinaten höchstens 300 m vom Standort, zeigt der Assistent nur diesen und nennt die Entfernung. Private Anlagen haben im Register keine öffentlichen Koordinaten.
- **Warum in Deutschland die Leistung oder die Nummer nötig ist:** Private Anlagen sind im Register anonymisiert (keine Anschrift, keine Koordinaten); die Postleitzahl allein grenzt nur auf rund 1900 Anlagen ein. Eine bekannte Eigenschaft (ungefähre Leistung) oder die Nummer der Einheit macht die Anlage eindeutig.
- **Anderes Land (zum Beispiel Österreich):** Es gibt dort kein vergleichbares öffentliches Einzelanlagenregister; der Assistent läuft von Hand. PVGIS und Open-Meteo decken diese Länder trotzdem ab.
- **Ausfall:** Die Register haben für diesen Zweck keine offiziellen Schnittstellen; der Assistent nutzt die Schnittstellen ihrer Weboberflächen. Sie können sich ändern oder ausfallen. Dann steht eine Hinweiszeile auf der Generatorseite, und du trägst die Werte wie bisher selbst ein.
- **Mehrere Standorte:** Jede Instanz hat ihren eigenen Assistenten und ihre eigene Suche. Zwei Anlagen an zwei Standorten legst du als zwei Instanzen an.

### Abgleich im Formular

Hast du im Assistenten eine Registeranlage übernommen, vergleicht eine Zeile unter der Wechselrichterleistung deine Generatoren mit dem Registereintrag: die Summe der kWp, die Modulzahl (wenn überall eingetragen) und, in Deutschland, Ausrichtung und Neigung (das Register kennt dort nur Klassen, deshalb großzügige Grenzen). ✅ heißt „passt“, ℹ️ nennt die Unterschiede. Es ist **nur ein Hinweis**: Das Register kann veraltet oder falsch sein, und eine erweiterte oder veränderte Anlage ist ein guter Grund für eine Abweichung. Nichts wird gesperrt, nichts muss abgehakt werden. Ohne übernommene Registerdaten ist die Zeile ausgeblendet.

### Registerdaten für andere Module: `PVF_GetRegisterInfo($id)`

Nach dem „OK“ des Assistenten merkt sich das Modul die Registerangaben der gewählten Anlage (nicht die Nummern des Registers, nicht die Adresse, nicht die Postleitzahl). Andere Module lesen sie mit `PVF_GetRegisterInfo($id)` (rein lesend, Vertrag `PVF_CONTRACT_REGISTER` 1.0):

`{contractVersion, available, source ('mastr'|'bfe'), country ('DE'|'CH'), fetched, kwp, commissioning ('Y-m-d' oder ''), feedIn ('full'|'surplus'|''), year, modules, netKw, azimuthClass, azimuth, tiltClass, tilt, areas, storage [{kwh, kw, year, sameLocation}]}`

Ohne Übernahme ist `available` = false und die Felder sind leer. `0`/`null` heißt „unbekannt“. **`feedIn`** (nur Deutschland) ist `full` bei Volleinspeisung, `surplus` bei Teileinspeisung mit Eigenverbrauch, sonst leer; es wird **nur für Anlagen ab Inbetriebnahme 2012** geliefert, weil im Register bei älteren Anlagen meist die Altbestands-Voreinstellung „Volleinspeisung“ steht (Stichprobe: vor 2009 bei 64 von 66 Anlagen, ab 2012 bei 9 von 67). Die Angaben stammen aus dem Register, nicht von der Anlage: Sie können fehlen, veraltet oder gerundet sein; in Deutschland sind Ausrichtung und Neigung nur Klassen. Der Speicher gilt als „am selben Standort“ (`sameLocation`), wenn das Register ihn demselben Standort zuordnet; sonst gehört er nur demselben Anlagenbetreiber.

## Rückblick-Test („Modell gegen Messung“)

Der Knopf „Rückblick-Test: Modell gegen Messung“ unter der Generatorliste rechnet die **letzten 30 Tage** mit dem historischen Wetter von Open-Meteo mit deinen gespeicherten Generatoren nach und vergleicht das Ergebnis mit der **archivierten Leistung**. Verglichen wird je Leistungsvariable: eine Variable, die bei mehreren Zeilen eingetragen ist, misst deren Summe und wird mit der Summe der Zeilen verglichen. Der Bericht nennt je Gruppe die Tage, Modell und Messung in kWh, das Verhältnis Messung/Modell, den Median der Tage und die Abweichung in Prozent (✅ bis 10 %, ℹ️ bis 30 %, ⚠️ darüber), bei 10 bis 30 % einen Wert für die Spalte „Korrektur“, und die Summe samt Anteil der Anlage (kWp) mit Messung. Tage mit abgeregelter Erzeugung (Sondereffekt) und Tage an der Wechselrichtergrenze zählen nicht. Es werden höchstens 12 Generatorzeilen verglichen, weil jede Zeile eine Wetterabfrage braucht.

Er läuft **nur auf Knopfdruck**; dabei gehen Standort, Neigung und Azimut an Open-Meteo (open-meteo.com). Er ändert nichts und lernt nichts. Das Modell nutzt die von Open-Meteo berechnete Einstrahlung, nicht deine Sensoren; einzelne Tage können abweichen, entscheidend ist die Summe. Große Abweichungen (⚠️) kommen meist von der Ausrichtung (Azimut: 0° = Süd), der kWp-Angabe, der Einheit der Messvariable (W oder kW) oder einer Messung, die andere Generatoren mit erfasst.

**Eingabegrenzen:** Eine Generatorzeile nimmt bis zu 20000 kWp und 100000 Module an.

## Ausrichtung aus der Messung schätzen

Stimmen Neigung und Azimut nicht (ein Programm zählt den Azimut anders, das Register nennt nur „Süd, 5 bis 20 Grad“, man kennt die Ausrichtung schlicht nicht), ist die Prognose falsch, im Winter bei flacher Sonne besonders. Der Knopf **„Ausrichtung aus Messung schätzen“** unter der Generatorliste sucht je **Leistungsvariable** die Neigung (0 bis 60°) und den Azimut (−120° bis +120°), mit denen das Wetter der **letzten 90 Tage** (Global-, Direkt- und Diffusstrahlung je Stunde von Open-Meteo) die gemessene **Stundenleistung** am besten erklärt.

- **Unabhängig von kWp, Performance-Ratio und Korrektur:** Je Kandidat wird ein freier Maßstab angepasst, eine falsch eingetragene Leistung verfälscht die Ausrichtung also nicht.
- **Ehrlich über die Unsicherheit:** Die Ausgabe nennt neben der besten Ausrichtung die Spanne, die praktisch gleich gut passt (höchstens 2 % über dem besten Fehler). Ist die Neigungsspanne weit (wenige oder dunkle Tage, Winter), ist eher der Azimut zu übernehmen als die Neigung.
- **Gegenprobe:** Passt die eingetragene Ausrichtung nicht, rechnet der Knopf beide, die eingetragene und die beste, mit der Einstrahlung auf die geneigte Fläche, die die Prognose wirklich benutzt, und meldet nur dann „✅ Bestätigt“, wenn die beste die gemessenen Tage besser trifft.
- **Nicht gewertet** werden Tage mit abgeregelter Erzeugung (Sondereffekt, EMS), Stunden an der Wechselrichtergrenze (mit eingetragener AC-Leistung der Anlage; ohne sie erkennt der Knopf ein Plateau der Messung) und Nächte.
- **Gemeinsame Messung:** Teilen sich mehrere Zeilen eine Leistungsvariable, wertet der Knopf sie nur aus, wenn alle dieselbe Ausrichtung haben (dann als eine Zeile); bei verschiedener Ausrichtung lässt sich die Ausrichtung nicht je Zeile bestimmen.
- Nötig sind mindestens 5 Tage mit zusammen mindestens 40 brauchbaren Stunden; höchstens vier Messungen je Aufruf.

Der Knopf läuft **nur auf Knopfdruck**; an Open-Meteo gehen der Standort und, für die Gegenprobe, Neigung und Azimut. Er **ändert nichts und lernt nichts**: Das Ergebnis trägst du selbst in die Generatorliste ein. Die Einstrahlung wird mit einem einfachen Modell auf die Fläche gerechnet (Direktanteil, gleichmäßig verteilte Diffusstrahlung, Bodenreflexion 0,2); Verschattung, Verschmutzung und Schnee können das Ergebnis verschieben.

## Sprachen

Das Modul ist zweisprachig (Deutsch/Englisch): Formular, Statusmeldungen, Hinweise und die Namen neu angelegter Variablen folgen der Symcon-Sprache. Die Quelltexte sind englisch, die deutsche Fassung steht in `locale.json`. Bereits vorhandene Variablen behalten ihren Namen.

Teil der **[EnergiePrognose-Suite](https://github.com/DG65/NRGPrognose)** – zusammen mit *Lastprognose*
und der Prognose-Kachel im NRG-Dashboard.

> **Teil des NRG-Stack** — dem Energie-Modulverbund von DG65 (Messen · Wissen · Entscheiden · Steuern · Zeigen). Welche Modulstände zusammen getestet sind, listet das [Manifest](https://github.com/DG65/NRGEMS/blob/main/SUITE.md).
