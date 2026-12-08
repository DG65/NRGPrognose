# Hinweise für Claude — Repo DG65/NRGPrognose (vorher DG65/Prognose)

## Was hier liegt

Die **EnergiePrognose-Suite** für IP-Symcon mit zwei Modulen (die Kachel Energiebilanz ist seit Build 162 entfallen, Nachfolger: Prognose-Kachel `NRGDashboardForecast` im NRG-Dashboard). Dachmarke des Gesamtverbunds (10 Module)
ist **NRG-Stack** (Dietmar, 23.07.2026); „DG65" bleibt Hersteller/Org. Unsere zwei Module sind die
Prognose-Schicht („Wissen") innerhalb des NRG-Stack. Nur Doku/Anzeige — Idents/Verträge/Klassennamen
unberührt.

| Ordner | `module.json name` / PHP-Klasse | Präfix | GUID |
|---|---|---|---|
| `Lastprognose/` | `Lastprognose` (unverändert; `NRGLastprognose` nur als Alias) | `LFC` | `{DC5AD508-507F-40EA-8630-0959AED83050}` |
| `PVPrognose/` | `PVPrognose` (unverändert; `NRGPVPrognose` nur als Alias) | `PVF` | `{257DD4E8-9705-462E-89FC-56D0A1038353}` |

**Modul-Umbenennung auf NRG-Präfix (Verbund-Konvention, Dietmar 25.07.2026) — `library.json`
umgesetzt, `module.json`/Klasse NICHT.** `library.json name` → `NRGPrognose` (sicher, reines
Anzeigefeld ohne Klassenbezug). `module.json name` je Submodul dagegen **unverändert** gelassen
(`Lastprognose`/`PVPrognose`), der neue NRG-Name nur zusätzlich in `aliases`.

**Korrektur-Historie (25.07.2026, wichtig):** Ursprünglich hatten wir `module.json name` UND die
PHP-Klasse konsistent auf `NRGLastprognose` usw. umgestellt (in der Annahme, das sei der sichere Weg,
da ChargerHub `name` geändert hatte, ohne die Klasse anzupassen). Kurz danach live verifiziert: Beim
tatsächlichen Neuverknüpfen (`MC_DeleteModule`+`MC_CreateModule`) brach die Instanz bei **mehreren**
Verbund-Modulen (ChargerHub, MigrationsHub, InverterHub, InverterHubTile) mit „Class ... does not
exist" — **unabhängig davon, ob Name und Klasse zueinander passten.** Für bereits registrierte
Module gilt Regel 4 (`ips-module-pitfalls`) also uneingeschränkt bei JEDEM Neuladen, nicht nur bei
der Allererstregistrierung. Deshalb umgehend zurückgerudert: `module.json name` und die PHP-Klasse
wieder auf den Original-Zustand, NRG-Name bleibt nur als Alias. GUID, Präfix (`LFC`/`PVF`/`EFTILE`),
Idents waren durchgehend unangetastet.

## Release-Workflow

- **Seit 27.10.2026 Stable-Kanal (Dietmar):** Der Symcon-Store liefert `main` aus (Version ohne
  `-beta`, 0.21 ab Build 158). Entwicklung läuft auf **`beta`**, nach Prüfstand und Migrationsvergleich
  geht `beta` per Fast-Forward nach `main`, danach ist `main` == `beta`. Den Branch `ems-integration`
  gibt es nicht mehr (am 27.10.2026 gelöscht, alle Modulverwaltungen zeigen auf `beta`/`main`).
- **Stable gibt der Nutzer frei** — nicht ungefragt nach `main` mergen/pushen (Auslieferung nur auf Dietmars Wort, der Store liefert `main` an alle Nutzer).
- **Vor jedem beta→main-Wechsel: Neuinstallations-Simulation** (SUITE.md/EMS-Repo, Commits `875fe1d`+
  `630e15a`, Grundregel "keine eigene Anlage als Norm annehmen"). Formular komplett durchgehen wie ein
  Nutzer OHNE Dietmars Hardware/Region/Sonderkonfiguration: Fabrikat-Nennungen nur als „z. B.", klar
  ob ein Feld automatisch (Discovery/Vertrag) oder manuell kommt, kein Default, der eine eigene
  Sonderkonfiguration widerspiegelt, Volltextsuche nach eigenen Objekt-/Variablen-IDs/PLZ/Kampagnen-
  namen. **Erstmals durchgeführt 28.07.2026** (build 59): keine Fabrikat-/Auto-Discovery-Verstöße
  gefunden (unsere „(Pflicht)"-Panels sind herstellerneutral und ohne Discovery-Alternative; Lat/Long-
  Default 49.0/9.0 ist generisch, keine eigene Adresse; keine eigenen IDs im Code). Einzige Baustelle
  war Feld-Klarheit für Laien, siehe „Korrektur"-Spalte in PVPrognose weiter unten in der Historie.
  **Zweiter Durchgang 14.09.2026** (build 104, vor dem Store-Launch, Dietmars Bitte): der Default
  49.0/9.0 selbst war zwar generisch, aber der 28.07.-Durchgang hatte übersehen, dass um die
  Lat/Long-Felder herum kein Hinweis stand, sie auf die eigene Anlage zu setzen — unverändert
  übernommen liefert das plausibel aussehendes, aber falsches Wetter, ohne dass ein Fehler
  sichtbar wird (genau das Muster, vor dem diese Prüfung warnt, wurde beim ersten Durchgang also
  nicht vollständig erkannt). Jetzt ein ⚠️-Hinweis direkt über den Feldern (PVPrognose), analoge
  Klarstellung in der Beschriftung bei Lastprognose (dort geringeres Risiko, nur Tageslänge-Proxy).
  Lehre für künftige Durchgänge: "generischer Default" allein reicht als Prüfkriterium nicht —
  zusätzlich prüfen, ob überhaupt sichtbar ist, DASS der Wert personenbezogen angepasst werden muss.
- **Prüfstände (lokal, `tools/pruefstand/`):** Vor Änderungen an Zeitraster, Tagesgrenzen,
  Wetter-Zeitstempeln oder `GetEnergyWindow` `sommerzeit.php` (PV, echte Kurven beider Umstellungen)
  und `lastprognose_sommerzeit.php` (Lastprognose Ende-zu-Ende mit gestelltem Archiv) laufen lassen;
  vor Änderungen an Residuen/Kalibrierung/Abruf-Ausfall `lernschleife.php` und `ausfall.php`; vor Änderungen an
  Abzugsliste/Wallbox-Erkennung `wallboxen.php`, an der Veraltet-Warnung `veraltet.php`, an Sondereffekt-Ausschluss (Lernmaterial/Kalibrierung, `affects`) `sondereffekte.php`, am automatischen Hausverbrauch (MeterHub `house`) `hausverbrauch.php`, an der Fehlerbehandlung um `AC_GetAggregatedValues` (defektes Archiv-Aggregat) `archivstoerung.php`, an den Archivaufrufen der Lastprognose (defekter Datensatz, Warnung nicht ins Log) `lastprognose_archivstoerung.php`, an der Solcast-Anbindung (Fehlerursachen) `solcast.php`, an Store-Review-Konventionen (`$this->LogMessage`, keine Presentation-Farbschlüssel, keine Variablenlöschung aus Fremdabfragen in `ApplyChanges`) `logging.php`, am Vorzeichen der gemessenen Erzeugung (Spalte „Vorzeichen umkehren“, negative Zählweise) `vorzeichen.php`, am Geräteanteil der Lastprognose (Wärmepumpe/Klima, Temperaturquelle PVPrognose, `LFC_WPInForecast`, Pegel-Nachführung `LFC_WPLevel`) `waermepumpe.php`, an `PVF_GetTemperatureForecast` `temperaturvorhersage.php`, am Lernhinweis bei großer Abweichung (PVPrognose) `lernhinweis.php`, an der Schneebedeckung der Module (`moduleCover`, FrigateHub `snow_pv`) `modulabdeckung.php`, an Texten/Übersetzung (Quelltexte Englisch, Deutsch in `locale.json`, Zweisprachigkeit SUITE.md Punkt 9) `zweisprachig.php`, am Wechsel der Symcon-Sprache (Merkliste je Sprache) `sprachwechsel.php`, an der Meldung der Prognosegüte im Leer-Fall (PVPrognose) `prognosegute.php`, am wählbaren Formularaufbau (Panel „Formular: Aufbau“, SUITE.md 3a) `formularaufbau.php`, an der Suche nach Hub-Instanzen (Instanzen ohne geladenes Modul dürfen keine Warnung ins Formular schreiben) `modulfehlt.php`, an Formular/Automatik-Erkennung (Statuszeilen, SUITE.md
  „Verbund-Verbindungen im Formular sichtbar machen“) `formularstatus.php`, an der Lizenzprüfung (Gewerbegrenze 30 kWp / 30 kW, `libs/NRGLicense.php`) `lizenz.php`, am Einrichtungsassistenten (PopupButton mit `pages`, nur ab Symcon 9.1) `assistent.php`, an der Registersuche im Assistenten (Marktstammdatenregister, BFE-Register Schweiz, Speicher, `PVF_GetRegisterInfo`, zwei Standorte) `register.php`, an der Prognosegüte bei teilweise gemessener Anlage `teilmessung.php`, an der Abzugsliste der Lastprognose `abzugsliste.php`, am Prognose-Journal und der Güte-Auswertung der Lastprognose (`LFC_GetAccuracy`/`LFC_GetJournal`, Panel „Prognosegüte (Journal)“) `prognosejournal.php`, am Knopf „Ausrichtung aus Messung schätzen“ (`PVF_EstimateOrientation`, Sonnenstand, Gegenprobe, Sonderfälle) `ausrichtung.php`, an Energiezählern als Quelle der Lastprognose (Aggregationstyp „Zähler“, Einheit, 5-Minuten-Stufe, Warnung bei falsch archiviertem Zähler) `zaehler.php`, an der Schneewarnung aus der Wettervorhersage (`libs/SnowModel.php`, Feld `snow`, Lernausschluss) `schnee.php`, an der automatischen Einheiten-Erkennung W/kW und Wh/kWh (Zeitraum 365 Tage, Suffix der Darstellung) `einheit.php` (Lastprognose) und `einheit_pv.php` (PVPrognose); alles zusammen: `sh tools/pruefstand/alle.sh`. Neue automatische Verbindung =
  neue benannte Label-Zeile in `form.json` + Builder in `connectionStatusLines()` + Prüfpunkt dort. Ersetzt die Zeile ein Eingabefeld (Wert kommt automatisch): 🔗 + `visible:false` bei leerem Feld, ✏️ bei eigener Angabe (sichtbar, Vorrang), nie den Auto-Wert ins Feld schreiben; `onChange` → `Preview…()` → `UpdateFormField`. Alle
  ohne IP-Symcon, müssen „ALLES GRÜN“ melden. Liegt lokal in `tools/` (per
  `.gitignore` bewusst nicht im Repo); Fixtures trotzdem nur mit generischen Koordinaten.
- `library.json` darf **nur diese 8 Felder** enthalten (sonst lehnt der Module Store ab:
  „Zu viele Eigenschaften"): `id`, `author`, `name`, `url`, `compatibility`, `version`, `build`, `date`.
  `compatibility` im Format `{"version": "9.0"}` (seit Build 154 wie die übrigen Verbundmodule; `date` bei jedem Build auf den aktuellen Unix-Zeitstempel setzen).
- **Build bei jeder Änderung hochzählen**, nie überschreiben.

## Zusammenarbeit mit anderen Repos

Dieses Repo wird von **[DG65/NRGInverterHub](https://github.com/DG65/NRGInverterHub)** konsumiert
(`InverterHubMonitor` berechnet aus Einstrahlung × Generatorparametern Erwartungswerte und
vergleicht sie mit dem gemessenen Ertrag → Verschmutzungs-/Defekterkennung).

### Vertrag: die `PVF_Get*`-Funktionen sind öffentliche API

| Funktion / Objekt | Rückgabe | Von InverterHub genutzt |
|---|---|---|
| `PVF_GetGenerators($id)` | `{pr, totalKwp, generators:[{name,kwp,tilt,azimuth,factor,area}]}` | ✅ primär |
| `PVF_GetModuleArea($id)` | Gesamt-Modulfläche in m² (float) | ✅ |
| `PVF_GetRegisterInfo($id)` | Registerdaten der im Assistenten übernommenen Anlage (Vertrag `PVF_CONTRACT_REGISTER` 1.0, Build 190): `{available, source mastr/bfe, country, kwp, commissioning, feedIn, year, modules, netKw, azimuth/tilt (+Klasse), areas, storage[]}`, rein lesend | – (gedacht für EMS/Szenariorechner: Inbetriebnahme, Speicher) |
| `PVF_GetModuleAreas($id)` | Fläche je Generator `[{name,modules,lengthMM,widthMM,areaPerModule,area}]` | – |
| `PVF_GetForecast($id,$offset)` | Prognoseprofil (0=heute,1=morgen,2=übermorgen) | – |
| `PVF_GetSnapshot($id,'Y-m-d')` | Gespeicherte Day-Ahead-Prognose eines Tages | – |
| `PVF_GetIntradaySnapshot($id,'Y-m-d','06:00'\|'10:00')` | Untertägiger Prognosestand desselben Tages (seit Build 94) | – |
| `PVF_GetAccuracy($id)` | Strukturierte Prognosegüte (Bias/MAPE/Tagesanzahl/Tagesgang-Buckets), seit Build 98, für EMS' B1 | – |
| `LFC_GetAccuracy($id)` / `LFC_GetJournal($id,$days)` | Güte aus dem Prognose-Journal der Lastprognose (Vertrag `LFC_CONTRACT_ACCURACY` 1.0, Build 202): Kennzahlen 7/30/365 Tage, nach Temperatur, Zerlegung; Tageseinträge Soll/Ist/Eingaben, rein lesend | – (gedacht für EMS: eigenes Ist gegen das der LFC legen) |
| Statusvariable `PVF_ModuleArea` | Gesamtfläche (m²) | ✅ Fallback |
| Property `PVF_PR` (via `IPS_GetConfiguration`) | Performance-Ratio | ⚠️ Alt-Fallback, siehe unten |

**Vertragsversionierung** (Verbund-Konvention, additiv): Jede vertragsliefernde Funktion gibt ein Feld
`contractVersion` (String `Major.Minor`, Start `1.0`) zurück — **Major nur bei Bruch**, Kompatibilität
nur innerhalb derselben Major (blue'Log-Prinzip); fehlt das Feld, gilt `1.0`. Getrennt je Familie:

- `PVF_CONTRACT_FORECAST` (`GetForecast`, `GetSnapshot`) und `LFC_CONTRACT_FORECAST` (`GetForecast`,
  `GetSnapshot`) — Prognoseprofil.
  Jede Tagesprognose trägt `date` (`Y-m-d`, der Kalendertag, für den sie gilt) und seit
  PVF 1.3 / LFC 1.2 `generated` (Unix-Zeit der Berechnung, `0` = Platzhalter ohne echte Daten).
  Konsumenten sollten `date` gegen heute prüfen; `GetForecast($offset)` liefert nach Mitternacht
  den Stand des richtigen Kalendertags (Cache wird nach Datum durchsucht und um Mitternacht
  verschoben, auch ohne Wetter-API).
- `PVF_CONTRACT_FORECAST` 1.4 (Build 167, additiv): `PVF_GetForecast($id, 0)` trägt `moduleCover` (`level` 0|1|2 = frei/teilweise/bedeckt, `since`, `confidence`, `source`, `calibrated`, `applied`, optional `clearedAt`, `kwhWithoutCover`), wenn FrigateHub (`FRIGS_GetObservations`, `snow_pv`) eine gültige Beobachtung liefert. Nur Offset 0. Bei `applied` = true sind die Slots ab jetzt 0 und `kwh` neu gerechnet (Schalter `PVF_SnowAdjust`, Standard aus). Wird beim Lesen aufgelegt: `PVF_Today`, Snapshots und Lernen bleiben die reine Modellprognose. Konsumenten, die `PVF_Today` direkt lesen, sehen die Korrektur nicht.
- `PVF_CONTRACT_TEMPERATURE` (`GetTemperatureForecast`, seit Build 152) — Außentemperatur-Vorhersage je Tag (`mean`/`min`/`max` °C) für Verbraucher ohne eigene Wetterquelle (Lastprognose, Wärmepumpe). Open-Meteo, immer, unabhängig von der PV-Quelle; `mean = null` heißt „keine Vorhersage“ (Aufrufer fällt zurück).
- `PVF_CONTRACT_FORECAST` 1.7 (Build 206, additiv): `PVF_GetForecast` trägt für alle Tage `snow` (`risk` 0|1|2, `lossFraction`, `snowfallCm`, `applied`, bei `applied` `kwhWithoutSnow`, `basis` `model`/`observation` — seit Build 208 `observation` nur bei Kamerameldung mit `calibrated` = true), wenn aktuelle Schneedaten vorliegen und `PVF_SnowForecast` ≠ 0. Bei `applied` sind p10/p50/p90/mean und `kwh` gekürzt (Wahl „Warnung und Ertrag abziehen“, nicht Standard); die JSON-Variablen und Snapshots bleiben rein, die kWh-Variablen sind gekürzt. Variablen `PVF_SnowToday`/`PVF_SnowTomorrow` (−1 unbekannt). Rechnung `libs/SnowModel.php`.
- `PVF_CONTRACT_FORECAST` 1.5 / `LFC_CONTRACT_FORECAST` 1.4 (Build 169, additiv, Fremdanbindung SUITE.md Regel 5b): `GetForecast`, `GetSnapshot` (PVF auch `GetIntradaySnapshot`) und `GetEnergyWindow` (PVF 1.2, LFC 1.3) tragen `contractType` = `forecast` und `kind` = `pv`/`load`. Aufgelegt wird beim LESEN über `stampContract()` (nicht im Cache, damit auch alte gespeicherte Stände die Felder bekommen); `GetGenerators`, `GetTemperatureForecast`, `GetAccuracy` bleiben ohne Typ. `failsafeSec` entfällt (nur lesend). Anleitung für fremde Prognosemodule: `EIGENES_PROGNOSE_MODUL.md` (+ `.en.md`); `resolution` ist für das Raster maßgeblich, Slots nach Wanduhr (`1440 / Raster`, auch an Zeitumstellungstagen), `generated` älter als 6 h = veraltet. Prüfstand `fremdanbindung.php`.
- Pegel-Nachführung der Geräte (Build 168, kein Vertragsfeld): `kwhWp`/`wp`/Profile enthalten den Faktor aus `wpLevel()` (Median Ist/Regression der jüngsten ≤3 Tage, ≤7 Tage alt, ×0,7…×1,6, Schalter `LFC_WPLevel`, Standard an). Wer `LFC_WPkWh*` oder `kwhWp` mit der reinen Regression vergleicht, sieht den Unterschied.
- `LFC_CONTRACT_FORECAST` 1.3 (Build 152, additiv): `wpIncluded` (immer); bei `true` enthalten `p10/p50/p90/mean/kwh` den Geräteanteil (Wärmepumpe/Klima, aus `WPDevices`), dazu `kwhBase`, `kwhWp`, `base`, `wp` (Ø-W je Slot). `LFC_CONTRACT_ENERGYWINDOW` 1.2: `kwh` enthält den Geräteanteil, zusätzlich `wpIncluded`, `kwhWp`. Wer `LFC_WPkWh*` selbst addiert, würde doppelt zählen.
- `PVF_CONTRACT_GENERATORS` (`GetGenerators`) — Generatorparameter.
- `GetModuleArea` liefert ein Skalar (float) und kann kein Feld tragen — Version dort über
  `GetGenerators`. `GetModuleAreas` liefert eine flache Liste (unverändert, additive Feld-Ergänzung
  bräche die Struktur) — Version ebenfalls über `GetGenerators`.
- `LFC_CONTRACT_ENERGYWINDOW` (`GetEnergyWindow`) — Verbrauchsprognose in einem beliebigen
  Zeitfenster (z. B. für EMS: dynamisches Batterie-Ziel-SoC statt fixem Prozentwert, „wie viel
  Energie wird bis zum PV-Start morgen früh gebraucht"). Bewusst **ohne PV-Bezug**: Das Fenster
  (`$fromTs`/`$toTs`) bestimmt der Aufrufer, keine Abhängigkeit von PVF in LFC. `coverage` (0..1)
  zeigt an, welcher Anteil des Fensters innerhalb unseres 3-Tage-Horizonts liegt — UND nur, wenn
  in dem Zeitraum echte Prognosedaten vorlagen (kein Nachbar gefunden ⇒ nicht als abgedeckt
  gezählt, auch wenn das Nullprofil strukturell gültig ist).
- `PVF_CONTRACT_ENERGYWINDOW` (`GetEnergyWindow`) — symmetrisches Gegenstück auf der
  Erzeugungsseite, eigenständig (keine Kopplung zu LFC; Netto-Bilanz bildet der Aufrufer aus
  beiden Fenstern selbst). `neighbors` ist bei PVF **kein** brauchbares Realdaten-Signal (auch
  im Erfolgsfall immer 0, physikbasiert statt k-NN) — stattdessen prüft `GetEnergyWindow` den
  internen `modelCache`-Zustand: schlägt `buildModel()` fehl (API/Netzwerk) oder fehlen
  Generatoren, zählt nichts als `coverage`, statt `kwh=0, coverage=1.0` vorzutäuschen.
- `PVF_CONTRACT_ACCURACY` (`GetAccuracy`) — strukturierte Prognosegüte, ab 13.09.2026 für EMS'
  netzdienlichen Baustein B1 gebaut. **Vorzeichen-Falle, bewusst dokumentiert (EMS' Wunsch):**
  `bias` (aus (Soll-Ist)/Ist) ist POSITIV bei zu HOHER Prognose; `byDaylightFraction[].factor`
  (Ist/Soll-Median je Tagesanteil-Bucket, dieselben Buckets wie die Residuen-Korrektur; seit 1.2
  „Soll“ = ROHE Modellprognose, siehe unten) ist
  GRÖSSER ALS 1 bei zu NIEDRIGER Prognose — entgegengesetzte Zählrichtung, nicht verwechseln.
  `days`/`bias`/`mape` sind `null`/`0`, solange keine auswertbaren Tage vorliegen; ein einzelnes
  `factor` ist unabhängig davon `null`, wenn genau dieser Bucket zu wenig Daten hat (< 20 Werte).
  Rein lesend, kein Wetter-Abruf — Rückgabe ist der Stand der letzten `evaluateAccuracy()`
  (läuft bei jedem Rebuild).
  Ab Vertrag 1.1 (Build 115) additiv: `curveShape` (2 = Stundenmittel auf Stundenmitte, nur
  Open-Meteo; 1 = sonst), `slotLevelDays` (Tage, aus denen `byDaylightFraction` gelernt wurde),
  `slotLevelLegacyDays` (Tage älterer Kurvenform, nur für bias/mape, nicht für die Faktoren).
  Solange `slotLevelLegacyDays` > 0 oder `slotLevelDays` < 14, schwingt `byDaylightFraction` ein.
  Ab Vertrag 1.2 (Build 116): `factor` ist Ist / ROHE Modellprognose (= die vom Modul angewendete
  Korrektur, NICHT Ist / ausgelieferte Prognose; `factorBasis` = `rawModel`), `levelCorrectionApplied`
  = true bei Residuen-Modus 2 (ausgelieferte p50 enthält die Faktoren schon). Die Restabweichung
  der ausgelieferten Prognose steht in `bias`/`mape`. Pegel je Bucket auf 0,5…2,0 begrenzt.
  Ab Vertrag 1.3 (Build 176, additiv): `measuredShare` (0..1) = Anteil der Anlage (kWp), dessen Leistung gemessen wird, gemittelt über die
  ausgewerteten Tage; `null` = noch keine Auswertung. Unter 1 (nur ein Teil der Generatoren hat eine Leistungsvariable) wird das Soll
  anteilig (kWp der gemessenen Generatoren) verglichen, `bias`/`mape`/`factor` beziehen sich darauf (Näherung: gleiche Ausbeute je kWp).

- `LFC_CONTRACT_ACCURACY` (`GetAccuracy`, `GetJournal`, seit Build 202, 1.0) — Güte der Lastprognose aus dem Journal (`LFC_Journal`, 365 Tage). **Vorzeichen-Falle wie bei `PVF_CONTRACT_ACCURACY`:** `bias` = (Soll−Ist)/Ist in %, POSITIV = Prognose zu HOCH; `ratio` = Σ Ist / Σ Soll, GRÖSSER ALS 1 = zu NIEDRIG (Sinn des EMS-Lastfaktors). `windows.d7/d30/d365 {days,bias,mape,ratio,sollKwh,istKwh}`, `byTemperature[{from,to,…}]` nach tatsächlicher Tagesmitteltemperatur, `decomposition {days,weather,devices,base,rest,total}` in kWh je Tag mit dem Vorzeichen von `bias`; ohne auswertbare Tage `days` 0 und Kennzahlen null. `GetJournal` (`$days` 1…365, alle Parameter Pflicht: die erzeugten `LFC_`-Funktionen haben keine optionalen) liefert je Tag `date, sollKwh, istKwh, errorPct, …, tempForecastSource` (`clim`/`last`/`base` = nur Normalwert), `flags` (`special`/`gap`/`low`), `hasInputs`, `evaluated`. Mit abgelaufener Probezeit `licensed = false`, leer. Auswertbar sind nur Tage ohne Sondereffekt/Lücke und ab 0,5 kWh. Prüfstand `prognosejournal.php`.

Getrennte Familien sind Absicht: Ein Bruch von `GetForecast` darf InverterHub (nutzt `GetGenerators`)
nicht fälschlich zur Deaktivierung zwingen.

**Regeln:**

1. Ändern sich **Signatur oder Rückgabestruktur** dieser Funktionen, muss die InverterHub-Seite
   vorher informiert werden (sie zieht `InverterHubMonitor/module.php` nach). Umgekehrt meldet sich
   InverterHub, bevor neue Bedarfe entstehen.
2. **Interne Umbauten sind frei**, solange die obige Rückgabestruktur stabil bleibt. Beispiel: Die
   Modulfläche wird seit Build 40 aus **Länge × Breite (mm)** statt aus einem Flächenfeld berechnet —
   für `PVF_GetGenerators`/`PVF_GetModuleArea` war das transparent.
3. `PVF_PR` wird von InverterHub nur als **Fallback für ältere Versionen** über
   `IPS_GetConfiguration` gelesen. Aktuell liefert `PVF_GetGenerators()` das Performance-Ratio bereits
   als Feld `pr` — der Zugriff auf die Property ist also nicht mehr nötig.
4. **Zuständigkeit:** Dieses Repo gehört uns, InverterHub der dortigen Sitzung. Änderungen, die beide
   betreffen, vorher ankündigen. Keine eigenmächtigen Commits im jeweils anderen Repo.

## Commit-Hygiene (wichtig — geteiltes Repo!)

Es committen **mehrere Sitzungen** in dieses Repo (der Getter `PVF_GetGenerators`, Build 41, kam aus
der InverterHub-Sitzung). Deshalb:

- **Kein `git add -A`** — nur die eigenen, bewusst geänderten Dateien stagen. Sonst landen fremde,
  in Arbeit befindliche Änderungen im eigenen Commit.
- **Vor dem Commit** `git fetch` / `git pull --rebase` und `git log` prüfen; Build-Nummer auf dem
  tatsächlich aktuellen Stand hochzählen.

## Sprachregel: Nutzersichtbares ist Deutsch

Verbund-Regel (von Dietmar angeordnet, 22.07.2026). **Deutsch** ist alles, was der Nutzer sieht:
Formularbeschriftungen, Hinweis- und Warntexte, Fehler- und **Statusmeldungen**, **Log-Meldungen**,
Rückgabe-Texte, Variablen- und Profilnamen, Dokumentation/README. Vermeidbare Anglizismen ersetzen
(Dry-Run → Probelauf, Event → Ereignis, Scan → Suche, API-Key → API-Schlüssel, Open Source →
quelloffen, Derating → Abminderung).

**Ausgenommen — nicht umbenennen, das bricht Verträge:**

- **Idents sind API**: `LFC_Today`, `PVF_ModuleArea`, `PVF_LastUpdate` usw. bleiben.
- **Vertragsfelder** der `PVF_Get*`/`LFC_Get*`-Rückgaben: `slots`, `resolution`, `p10`, `p50`, `p90`,
  `mean`, `kwh`, `area`, `lengthMM` …
- **Code-Bezeichner**: Klassen-, Methoden-, Variablen- und Property-Namen.
- **Feststehende Fachbegriffe und Produktnamen**: IP-Symcon-Elementtypen (`SelectVariable`, `Button`,
  `CheckBox`), WebFront, Modbus TCP, JSON, Open-Meteo, Forecast.Solar, Solcast, ECharts, Highcharts,
  Performance-Ratio.

## Emojis (Verbund-Regel, Dietmar 23.07.2026)

Emojis sind **erwünscht, wo sie Nutzen stiften** — eine frühere „keine Emojis"-Vorsichtsregel ist
aufgehoben:

- **Panel-Icon**: EIN Zeichen am Anfang einer ExpansionPanel-Überschrift (📖 🔮 ⚙️ 🎯 📊), als Ersatz
  fürs fehlende `icon`-Feld.
- **Status-/Aufmerksamkeitssymbol** (✅ ❌ ⚠️ 💡 ℹ️) dort, wo etwas beim Lesen Fokus braucht —
  Statusmeldungen, Warnungen, wichtige Hinweise (z. B. „⚠ nicht archiviert (ignoriert): …").

Faktenlage: Kein Symcon-Store-Review hat Emojis je beanstandet. **Beobachtungsklausel:** Sollte ein
Stable-Review sie doch bemängeln, entscheidet der Verbund neu (Rückfall: gemeinsam emoji-frei).

## Zugangsdaten (Verbund-Konvention, Dietmar 23.07.2026)

Für jedes Modul mit Cloud-/API-Zugang:

1. **Handshake-/Token-Verfahren bevorzugen**, wenn die API es anbietet — Passwort dient nur dem
   einmaligen Handshake und wird danach nicht gespeichert, nur das Token/Secret bleibt liegen.
2. Passwörter/Schlüssel werden nur dauerhaft gespeichert, wenn sie **wirklich wiederholt** gebraucht
   werden (z. B. ein statischer API-Schlüssel ohne Token-Austausch — kein Handshake-Weg verfügbar,
   also Rückfall auf dauerhafte Speicherung erlaubt).
3. **Speicherort: `RegisterAttributeString` (nicht Property)** — nicht im Formular sichtbar, nicht in
   Exporten/`IPS_GetConfiguration`.
4. Technischer Vorbehalt: IP-Symcon verschlüsselt **nicht** at rest. „Sicher" heißt „nicht im
   Formular/Log/Anzeigetext sichtbar", nicht „verschlüsselt".
5. **Formulareingabe:** `PasswordTextBox`, Wert nach dem Speichern **sofort geleert**.

**Umsetzung bei uns (PVF_SolcastKey, Beispiel für statische API-Schlüssel ohne Handshake):** Die
Property bleibt als reines Eingabefeld (`PasswordTextBox`). In `ApplyChanges()` wird ein neu
eingegebener Wert sofort in ein Attribut (`PVF_SolcastSecret`) übernommen; das Leeren der Property
passiert **nicht rekursiv innerhalb von `ApplyChanges()`**, sondern über einen Einmal-Timer
(`SetTimerInterval(…, 1)`), der `ClearSolcastKey()` als eigenständigen Top-Level-Aufruf auslöst —
dort ist `IPS_SetProperty()` + `IPS_ApplyChanges()` auf die eigene Instanz unproblematisch, weil er
nicht im selben Call-Stack wie der ursprüngliche `ApplyChanges()`-Aufruf steckt. Lesende Zugriffe
gehen über `solcastKey()`: Attribut zuerst, Property nur als Fallback für den kurzen Moment vor dem
Timer-Tick. Bestehende Installationen migrieren beim nächsten `ApplyChanges()` automatisch.

## Gemeinsame Variablenprofile `NRG.*` (Verbund-Konvention, Dietmar 23./24.07.2026)

Physikalische Grundgrößen bekommen EIN geteiltes Profil (`NRG.Watt`, `NRG.kWh`, `NRG.Ampere`,
`NRG.Volt`, `NRG.Percent`, `NRG.Celsius`) statt je Modul ein eigenes — bewusst klein gehalten, siehe
lokale SUITE.md (siehe oben). **Kein Eigentümer-Modul:** jedes prüft
`IPS_VariableProfileExists(...)` und legt nur an, falls es fehlt (Muster aus GleitenderMittelwert).

**Bei uns umgesetzt:** `ensureNrgPercentProfile()` (in LFC und PVF je einmal, idempotent) legt
`NRG.Percent` an (Bereich 0–100, 1 Nachkommastelle, Suffix „ %") und wird für `LFC_ErrorMAPE` /
`PVF_ErrorMAPE` verwendet — die hatten vorher gar kein Profil. Wirkt nur bei **neu angelegten**
Variablen (IPS setzt das Profil-Argument von `RegisterVariableFloat` nur bei der Erstanlage);
bestehende Installationen erhalten es nicht automatisch rückwirkend — bewusst so belassen (keine
funktionale Auswirkung, nur Formatierung; kein Grund, in bestehende Nutzerkonfiguration einzugreifen).

**Bewusst NICHT umgestellt:** Die `kWh`-Variablen (`LFC_kWhToday` etc.) bleiben beim IPS-Systemprofil
`~Electricity` statt auf ein neues `NRG.kWh` zu wechseln. Begründung: `~Electricity` ist bereits
verbund-*und*-IPS-weit geteilt (kein Modul-eigenes Duplikat, das Problem, das `NRG.*` lösen soll),
gut etabliert, und ein Wechsel würde die Anzeige bei bereits laufenden Beta-Installationen ohne
funktionalen Gewinn verändern. `Watt`/`Ampere`/`Volt`/`Celsius` kommen bei uns aktuell nirgends als
eigenständige IPS-Variable vor (nur als `unit`-Feld in JSON-Nutzlasten) — kein Handlungsbedarf.

## Fachliche Leitplanken

- **Trennung Prognose ↔ EMS:** Die Prognose sagt die *unbeeinflussbare* Nachfrage/Erzeugung vorher.
  Preis (Tibber), SoC und Ladeentscheidungen gehören in den **EMS-Optimierer**, nicht in die Prognose.
- **Abzugsliste (LFC):** Steuerbare Lasten (Wallbox, Batterie) werden abgezogen, damit die planbare
  **Grundlast** gelernt wird. Diese Variablen müssen **archiviert** sein.
- **Abgeregelte PV-Generatoren** (DC-MPPT mit Strom-/Spannungslimit): Selbstkalibrierung je Generator
  abschalten → das Modell liefert das **Potenzial** statt der gedrosselten Messung.
- **Sondereffekt-Ausschluss (`EMS_GetSpecialEvents`, Vertrag 1.0 final seit 24.07.2026, 1.1 additiv seit
  Build 124):** In `evaluateAccuracy()` (LFC + PVF) holt `fetchSpecialEvents(14)` einmal die Ereignisse der letzten
  14 Tage (`EMS_GetSpecialEvents(0, $from, $to)`, `deviceId=0` = ganze Anlage), `dayHasSpecialEvent()`
  schließt überlappende Tage komplett von Bias/MAPE **und** den Residuen-Quantilen aus — sonst würde
  ein externer Eingriff (§14a, Regelenergie, Direktvermarktung) fälschlich als Prognosefehler gelernt.
  **Wirkung (`affects`, Vertrag 1.1):** jedes Ereignis nennt, was es verfälscht: `['pv']` (Erzeugung abgeregelt:
  einspeisung_netzbetreiber, negativpreis) oder `['load']` (Last verfälscht: grid_rewards, boost,
  lastbegrenzung_14a); fehlt das Feld (Vertrag 1.0, ältere Einträge) → beides. LFC schließt nur `load`
  aus, PVF nur `pv`. **Lernmaterial (seit Build 124):** LFC nimmt Ereignistage aus dem k-NN-Kandidatenpool
  (`poolSpecialEvents(LFC_LookbackDays)`, zurückgestellt und bei < k sauberen Tagen aufgefüllt, nie leer), PVF
  überspringt sie in `calibrate()` (`calibrationEvents()`; bleiben < 5 Tage, keine Kalibrierung → Cache/Rohmodell).
  Der EMS-Bestand ist begrenzt (max. 500 Einträge, Instanz-Attribut, geht bei Modul-Neuladen verloren) — ältere
  Tage sind schlicht nicht markiert. Prüfstand `sondereffekte.php`.
  Aufruf steht hinter `function_exists('EMS_GetSpecialEvents')` (Eigenständigkeitsregel!) — ohne EMS
  ist die Ereignisliste leer, Verhalten unverändert. `to=0` bedeutet „noch andauernd" → Überlappung
  bis `time()`. Kein Echtzeit-Anspruch nötig, da unsere Auswertung ohnehin rückblickend läuft.

## Formular-Optik (Verbund-Standard, Dietmar 24.07.2026)

Betrifft beide Formulare (Lastprognose/PVPrognose). Referenzimplementierung:
InverterHub. Details/Wortlaut: lokale SUITE.md (siehe oben), Abschnitt
„Einheitliche Formular-Optik".

**PFLICHT-CHECK bei JEDEM Fix/Update** (nicht nur bei großen Releases, Ergänzung 24.07.2026): Bei
jeder Änderung an einem der drei Module kurz prüfen — „gehört das ins Neu-Panel? Ändert sich die
Versionsnummer im Doku-Panel? Braucht ein neues/geändertes Feld ein `🆕`-Präfix?" Ergebnis darf
„nein" sein, aber die Prüfung selbst darf nicht ausfallen. Ein **vollständiger Umbau aller Formulare auf die Zielstruktur unten** bleibt trotzdem eine bewusste, angekündigte Aktion (nicht
nebenbei in einem Bugfix-Commit) — bislang noch nicht durchgeführt.

**Zielstruktur, Reihenfolge von oben:**

1. **„🆕 Neu in Version X.Y"** — aufgeklappt, pro Version dismissible (Attribut speichert die zuletzt
   bestätigte Version, erscheint bei neuer Version wieder). Keine Versionsnummer in der Caption hier.
2. **„📖 Dokumentation & Hilfe"** — eingeklappt (bestehendes Muster bleibt); die Versionsnummer gehört
   hierher (nicht ins Neu-Panel).
3. Fachpanels; neue/wichtige Felder mit `🆕`-Präfix im Label markieren.
4. Symcon-Forum-Hinweis nach den Haupteinstellungen, einmalig dismissible.

**Allgemeine Layout-Qualität** (Ergänzung 24.07.2026, gilt immer, nicht nur beim Zielumbau): logische
Gruppierung zusammengehöriger Felder, Step-by-Step-Lesefluss ohne Scroll-Zickzack (kein Springen
zwischen entfernten Panels für zusammengehörige Einstellungen), Feldkanten/-breiten einer Spalte auf
einer Linie statt kreuz und quer — bei jeder Formular-Änderung mitdenken, auch außerhalb des
Zielumbaus oben.

**Feld-Hilfestellung (Ergänzung 27.07.2026, präzisiert 28.07.2026, Caption/Breite überholt
01.09.2026 — Dietmars finale Entscheidung nach Praxiseinsatz in MeterHub, s. SUITE.md
„Feld-Hilfestellung"):** IP-Symcon kennt kein natives Mouseover-Tooltip-Attribut (gegen offizielle
Doku geprüft, weder `form.json` allgemein noch List-Spalten). Für erklärungsbedürftige Einzelfelder:
`PopupButton` (Klick statt Hover) für die fokussierte Erklärung EINES Felds. **Caption = die volle
Frage, nicht ein bloßes „?"** (z. B. „Wann sollte ich X ausschalten?") — liest sich im Formular
selbst schon wie ein Hilfe-Angebot, kein rätselhaftes Symbol mehr nötig; endet die Frage schon mit
„?", KEIN zweites Fragezeichen anhängen. `popup.caption` (Popup-Titel) = dieselbe Frage.
`width` an der tatsächlichen Textlänge ausrichten, nicht mehr an der alten 70px-Quadrat-Empfehlung
— in MeterHub haben sich 460–480px für einzeilige Fragen bewährt (`width` unter ~70px hat ohnehin
keinen sichtbaren Effekt, WebFront-Skin erzwingt eine Mindestbreite; Icon-Größe/Hintergrund
grundsätzlich nicht änderbar, globaler Skin). Die frühere Vorschrift, den Button in einer
`RowLayout` neben einem separaten Kontext-`Label` zu platzieren, entfällt damit — die Frage-Caption
trägt den Kontext jetzt selbst, ein zusätzliches Label würde denselben Text nur duplizieren.
`Label` bleibt für kurze, immer sichtbare Erklärungen ohne Popup; das „Dokumentation &
Hilfe"-Panel bleibt für den Gesamtzusammenhang.
**Bei uns umgesetzt:** PV-Generatorliste, Spalten „Kalibrieren" und „Korrektur" — je ein
`PopupButton` direkt unter der Liste, Caption jetzt die volle Frage („Wann „Kalibrieren"
ausschalten?"/„Was bedeutet „Korrektur"?"), `width` 460px/480px, `popup.caption` identisch zur
Frage, die vormals separate Kontext-Label entfernt (Fund EMS-Sitzung, 13.09.2026, Build 96).
Andere Felder in allen drei Formularen geprüft: bereits ausreichend durch vorhandene
`Label`-Elemente abgedeckt, kein weiterer Bedarf gefunden.


## Verbund-Manifest SUITE.md — Bezugsquelle (geändert 31.08.2026)

SUITE.md liegt seit 31.08.2026 NICHT mehr in einem GitHub-Repo (die
Modul-Repos sind öffentlich, SUITE.md enthält das komplette Architektur-/
Debugging-Know-how des Verbunds — Dietmars Entscheidung). Primärquelle ist
ausschließlich die lokale Datei `/Users/dietmar/Nextcloud/Claude/SUITE.md`
auf Dietmars Maschine, versioniert in einem eigenen lokalen Git-Repo ohne
Remote. Frühere Kopien dieses Dokuments wurden zusätzlich aus der Historie
aller Modul-Repos entfernt (`git filter-repo` + Force-Push). Kein
Fallback-Link mehr — ohne lokalen Zugriff auf Dietmars Maschine ist SUITE.md
nicht einsehbar.
