# Changelog

## 0.31

- **Verbessert (Lastprognose, Build 211, 29.12.2026, lokal): Tagesprofile werden je Neuberechnung nur einmal aus dem Archiv gelesen.** Die fünf Prognosetage lasen bisher jeweils die ganze Historientiefe neu. Seit Build 210 liest das 60-Minuten-Raster die 5-Minuten-Stufe; an einer Jahresreihe gemessen (Privat, Hausverbrauch, 365 Tage) braucht das je Durchgang 2,3 s statt 0,5 s (nach dem ersten, kalten Lesen), mal fünf Durchgänge und je abzuziehender Variable. Jetzt liest jeder Tag nur einmal (`dayProfileCache`, gilt nur für den laufenden Aufruf). Dazu zwei Formulartexte und die README berichtigt, die noch das Stundenaggregat nannten.
- **Verbessert (PVPrognose und Lastprognose, Build 210, 26.12.2026, lokal, Fund Archiv-Doktor über die EMS-Sitzung und Dietmars „Ja, baue Build 210“): Messwerte aus der 5-Minuten-Stufe des Archivs.** Bei Leistungsvariablen, die auf „einen Wert je Minute“ verdichtet sind, rechnet Symcon die Tagesstufe (Stufe 1) bis 30 % zu hoch (Privat, 12.–25.12.: MPPT1 39,1 statt 30,2 kWh) und einzelne Stunden der Stundenstufe (Stufe 0) über 10 % daneben (Hausverbrauch 76 von 336 Stunden); die 5-Minuten-Stufe (Stufe 5) stimmt. **PVPrognose:** `measuredKwh()` und `measuredProfile()` (Prognosegüte, Selbstkalibrierung, Tagesgang-Residuen) bilden die Stundenwerte aus Stufe 5 (neu `hourlyRowsQuiet()`, zeitgewichtetes Mittel je Stunde); die Einheiten-Erkennung W/kW nutzt Stufe 1 nur noch, um die fünf Tage mit dem größten Betrag zu wählen, das Maximum selbst kommt aus Stufe 5. **Lastprognose:** `dayProfile()` (60-Minuten-Raster, k-NN-Trainingsprofile) und die Vorzeichenprüfung des Hausverbrauchs nutzen Stufe 5; `dailyMean()` (Temperatur, Anwesenheit, Gerätetage) bildet das Mittel der Stundenwerte statt der Tagesstufe; Einheiten-Erkennung und `maxDayKwh()` wählen Kandidatentage aus Stufe 1 und rechnen sie aus Stufe 5. **Rückfall:** liefert Stufe 5 nichts (zu alte Daten, nicht verfügbar), gilt wie bisher Stufe 0 bzw. 1. Unverändert: Raster 15/30 min (Rohwerte), Zählerpfad (Stufe 0/5). Wirkung: Güte, Kalibrierfaktor und Residuen werden genauer (Tagessumme der Stufe 0 war schon bis auf wenige Prozent richtig, Stunden streuen); die Einheiten-Erkennung kippt nicht mehr durch falsche Tagesmaxima. Mehr Archivlast: 288 statt 24 Zeilen je Tag und Variable beim Lernen. Prüfstände neu `archivstufen.php` (Lastprognose) und `archivstufen_pv.php` (PVPrognose); die Archiv-Attrappen der übrigen Prüfstände melden Stufe 5 als nicht verfügbar (Rückfall-Pfad).
- **Neu (PVPrognose und Lastprognose, Build 209, 08.12.2026, lokal, über die EMS-Sitzung, Dietmars Wunsch: Testlizenz für einen Tester): Testschlüssel mit Ablaufdatum.** `libs/NRGLicense.php` 1.3.0 (1:1 aus der Verbund-Vorlage): Feld `exp` (gültig bis einschließlich, UTC), Rückgabe `expires`. Die Statuszeile zeigt „Testlizenz für … bis …“, nach Ablauf „Die Testlizenz ist am … abgelaufen.“, danach gilt die normale Probezeit-/Pause-Regel. Kopien vor 1.3.0 lehnen Testschlüssel ab; weil die zuerst geladene Kopie gewinnt, sollten alle NRG-Stack-Module des Systems aktuell sein. Prüfstand `lizenz.php`.
- **Geändert (PVPrognose, Build 208, 08.12.2026, Dietmars „Ja, baue Build 208“): Eine ungeeichte Kamerameldung verändert die Schneeschätzung aus der Wettervorhersage nicht mehr.** Anlass: FrigateHub 0.37.0 liefert `snow_pv` mit `calibrated` = false (Schwellen nur an künstlichen Bildern). Bisher setzte jede gültige Meldung den Startzustand (`snowDays()`): „frei“ bei jeder Sicherheit, „bedeckt“ ab 0,7, auch bei ausgeschaltetem Schalter — ein falsches „frei“ hätte die Warnung für heute und die Folgetage aufgehoben. Jetzt nur noch mit `calibrated` = true. Unverändert: Feld `moduleCover` und der Schalter „Schnee berücksichtigen“ (heute ab jetzt 0 bei „bedeckt“ ab 70 %). Statuszeile FrigateHub, Formulartext und README sagen das. Kein Vertragsfeld geändert.
- **Korrigiert (PVPrognose und Lastprognose, Build 207, 06.12.2026, lokal, Fund aus dem Forum (Stefan, Dashboard-Thread 144394, Beitrag 263) und Dietmars „Ja, baue die Einheiten-Erkennung als Build 207“): Die automatische Einheiten-Erkennung W/kW kippt nicht mehr auf kW, wenn eine W-Variable eine Woche unter 100 bleibt.** Die Erkennung nahm ohne Profil-Suffix nur die Tagesmaxima der letzten 7 Tage und deutete „unter 100“ als kW (Faktor 1000). Unter Schnee blieb die PV-Leistung eine Woche bei 17–19 W: Die Kachel zeigte 168,67 statt 0,168 kWh, und die Selbstkalibrierung/Prognosegüte der PVPrognose rechnete mit dem 1000-fachen Ist. Jetzt: (1) Zeitraum **365 Tage** statt 7 (PVPrognose: Betrag von Maximum und Minimum je Tag, Lastprognose: Maximum; bei Zählern der größte Tagesverbrauch), (2) zusätzlich das **Suffix der Darstellung** (Symcon 9.1: Feld `SUFFIX` in `VariableCustomPresentation`/`VariablePresentation`, fehlende Schlüssel sind kein Fehler), nach dem Profil-Suffix und vor der Größenordnung. Grenzen unverändert (100 W bzw. 1000 Wh). Bekannte Grenze: Ein ganz neues Archiv, das nur schwache Werte kennt, wird weiter als kW gedeutet; dort hilft die feste Einheit im Formular. Statuszeilen: „Tagesmaximum der letzten 365 Tage“. Prüfstände `einheit.php` (Lastprognose) und `einheit_pv.php` (PVPrognose) neu. Das NRG-Dashboard hat eine eigene Kopie der Erkennung (`NRGDashboardForecast`), die seine Sitzung selbst anpasst.
- **Neu (PVPrognose, Build 206, 02.12.2026, lokal, Dietmars „Ja, baue die Schneewarnung als Build 206“ nach dem Konzept `Prognose-Schneewarnung-Konzept.md`, Anlass: bluecontrol entscheidet am Vortag über einen 48-kW-Miner): Schneewarnung aus der Wettervorhersage für heute und die Folgetage.** Neue Einstellung `PVF_SnowForecast` (Aus / **Nur Warnung**, Standard / Warnung und Ertrag abziehen). Rechnung in `libs/SnowModel.php` (NREL-Modell wie pvlib `coverage_nrel`, eigene Ergänzung: ab 1 cm Neuschnee in 24 h „möglich“), Daten von Open-Meteo je Ausrichtung. Variablen `PVF_SnowToday`/`PVF_SnowTomorrow` (Profil `PVF.SnowRisk`), Feld `snow` in `PVF_GetForecast`, Vertrag **1.7** (additiv). Schneetage bleiben aus Selbstkalibrierung, Prognosegüte und Tagesgang; der gemerkte Kalibrierfaktor gilt dann bis 60 Tage. FrigateHub-Beobachtung setzt den Startzustand. **Das Modell ist an keiner eigenen Anlage verifiziert.** Rückrechnung 02.12. (eigene 9,18-kWp-Anlage, 01.11.2025–31.03.2026, Open-Meteo Historical Forecast, nur 7,4 cm Neuschnee): 2 Warntage („möglich“, keiner „wahrscheinlich“), Ist/Soll 0,34 und 0,55 gegen Median 0,87 an 141 Tagen ohne Warnung; 4 Tage mit Ist/Soll unter 0,36 ohne Warnung und ohne Schnee am Boden. **Nicht aussagekräftig**, zu wenig Schnee. README: falschen Satz zum EMS-Ausschluss von Schneetagen entfernt (Prüfung der EMS-Sitzung: es gibt kein Schnee-Ereignis). Prüfstand `schnee.php`, Sammellauf `alle.sh`.
- **Änderung (PVPrognose und Lastprognose, Build 206, verbundweite Regel SUITE.md „Symcon-Forum-Hinweis“ vom 02.12.2026, über die EMS-Sitzung): Forum-Hinweis als eigenes Panel `ForumHintPanel`** (aufgeklappt, einmalig wegklickbar, ein Satz, Knöpfe „Zum Forums-Thread“ und „Verstanden – nicht mehr anzeigen“). Wortlaut der Stable-Fassung (ohne „ist Beta“), weil die Library im Stable-Kanal ist. Wer den alten Hinweis schon weggeklickt hat, sieht auch das neue Panel nicht.
- **Neu (Lastprognose, Build 205, 02.12.2026, lokal, Forum boni127 („kWh-Zähler als Quelle“) und Dietmars „Ja, baue den Zähler als Build 205“): Energiezähler (Wh/kWh) als Quelle für Hausverbrauch, Abzugsliste und Geräte.** Eine Variable, die das Archiv mit dem Aggregationstyp „Zähler“ führt (`AC_GetAggregationType` = 1, hinter `function_exists`), liefert in `Avg` den Verbrauch je Zeitraum (Symcon-Verhalten, am 23.07. an Dietmars Archiv belegt, Überläufe und Zählerwechsel inklusive); `dayProfile()` rechnet daraus die Ø-Leistung je Slot (Stundenaggregat; Viertel-/Halbstunde aus der 5-Minuten-Stufe, ohne sie das Stundenaggregat gleichmäßig verteilt; doppelte Stunde im Oktober gemittelt, fehlende im März vorwärts gefüllt wie bisher). Einheit: Profil-Suffix Wh/kWh/MWh, sonst Größenordnung des größten Tagesverbrauchs der letzten 7 Tage (unter 1000 = kWh), sonst kWh; die Auswahl „Einheit“ gilt auch für Zähler (W = Wh, kW = kWh). `maxDayKwh()` kennt Zähler. **Falle abgefangen:** Ein Energiezähler (Profil-Suffix Wh/kWh/MWh), den das Archiv nicht als Zähler führt, würde als Leistung gelesen; die Statuszeile warnt mit der Anleitung („Aggregationstyp auf Zähler stellen“) und ist durch `try/catch` gegen Fehler der Zusatzprüfung geschützt. Statuszeile „Einheit“ nennt Zähler, Einheit und Quelle. Leistungsvariablen unverändert, MeterHub-Automatik liefert weiter nur Leistung. Formular: Feldbeschriftungen und Hilfetexte nennen den Zähler (Hausverbrauch „Leistung/Zähler“, „Einheit: W/kW (Zähler: Wh/kWh)“, Hinweis bei den Geräten, Doku-Zeile), README (de/en) mit eigenem Abschnitt, Banner „Neu in Version“ 0.31 (Build 205). Prüfstand `zaehler.php` (neu, 26 Prüfungen, rot ohne die Zählererkennung) mit gestelltem Zählerarchiv; alle übrigen grün. **Nicht am echten Archiv geprüft:** das Verhalten der 5-Minuten-Stufe über die ganze Lookback-Tiefe (365 Tage) und `Duration` in den Zeilen; die Annahme steht auf dem Befund vom 23.07. Gerätetest an einem Zählerarchiv vor dem Push empfohlen.
- **Änderung (Lastprognose, Build 204, 02.12.2026, lokal, Forum boni127 Beitrag 157 und Dietmars „Ja, baue den eigenen Abschnitt als Build 204“): „Abzuziehende Verbraucher“ haben einen eigenen Abschnitt im Formular.** Die Liste der abzuziehenden Verbraucher, ihr Hinweis, der Schalter „Wallboxen automatisch abziehen“ samt Hinweis und die Statuszeile der Wallboxen standen im Abschnitt „Datenquellen (Archiv)“ direkt über der Außentemperatur; Detlev hatte die Temperatur deshalb für einen Wert der abzuziehenden Verbraucher (der Wärmepumpe) gehalten. Sie stehen jetzt im neuen Fachpanel „🔌 Abzuziehende Verbraucher (optional)“ (`PanelAbzug`, Schlüssel `abzug`, standardmäßig aufgeklappt wie vorher) direkt hinter den Datenquellen und sind im Aufbau-Panel wie die übrigen Abschnitte wählbar. Eine kurze Einleitung sagt dort, dass die Liste nichts mit der Außentemperatur und nichts mit Wärmepumpe/Klimaanlage zu tun hat. Die Trennzeile „── Loads to subtract (optional) ──“ entfällt; der Tipp bei den Datenquellen und der Hinweis unter der Liste verweisen auf den neuen Ort. Nichts an der Funktion ändert sich: gleiche Feldnamen (gespeicherte Werte bleiben), gleiche Statuszeilen, gleiche Prognose. Ein bereits gespeicherter Aufbau aus einer älteren Version zeigt den neuen Abschnitt trotzdem hinter den Datenquellen. README (englische Fassung: Wärmepumpe nicht mehr in der Abzugsliste), Banner „Neu in Version“ 0.31 (Build 204), älterer Bannertext mit dem Ort des Wallbox-Schalters angepasst. Prüfstand `formularaufbau.php` um den neuen Abschnitt erweitert (Felder im richtigen Panel, Statuszeile wird weiter gefüllt, altes gespeichertes Layout, Rot-Nachweis ohne den Eintrag in den Fachpanels), alle übrigen grün.
- **Neu (PVPrognose, Build 203, 01.12.2026, lokal, Dietmars „Ja, baue den Knopf als Build 203“, Anlass: bluecontrol, Freifläche 2118 kWp, Neigung und Azimut unbekannt, Azimut war schon einmal der 4×-Fehler): Knopf „Ausrichtung aus Messung schätzen“ unter der Generatorliste (`PVF_EstimateOrientation`).** Je Leistungsvariable wird die Neigung (0 bis 60° in 2,5°) und der Azimut (−120° bis +120° in 5°) gesucht, mit denen die Strahlung der letzten 90 Tage (ein Open-Meteo-Abruf: Global-, Direktnormal- und Diffusstrahlung je Stunde, Sonnenstand im Modul gerechnet) die gemessene Stundenleistung am besten erklärt: Direktanteil + isotrop diffus + Boden 0,2, je Kandidat freier positiver Maßstab (kWp, Performance-Ratio und Korrektur spielen keine Rolle). Ausgabe: beste Ausrichtung, Spanne, die höchstens 2 % über dem besten quadratischen Fehler bleibt, Fehler gegen die eingetragene Ausrichtung. Passt die eingetragene nicht (mehr als 2 % über dem Besten), folgt eine **Gegenprobe** mit der Open-Meteo-Einstrahlung auf die geneigte Fläche (`fetchOpenMeteoPast`, die Quelle der Prognose, zwei Abrufe): „✅ Bestätigt“ nur, wenn die beste Ausrichtung dort den kleineren Stunden- und Tagesfehler hat. Nicht gewertet: Tage mit Sondereffekt (`pv`), Stunden an der AC-Grenze (oder ein Plateau bei unbekannter Grenze), Nächte. Mehrere Zeilen mit einer Messung: nur bei gleicher Ausrichtung (als eine Zeile), sonst Hinweis. Mindestens 5 Tage und 40 Stunden, höchstens vier Messungen je Aufruf. Nur auf Knopfdruck, nichts wird geändert oder gelernt (Prüfstand erzwingt: kein `IPS_SetProperty`/`WriteAttribute`/`SetValue`). Neue Naht `fetchIrradianceComponents()`, Banner „Neu in Version“ 0.31 (Build 203). Prüfstand `ausrichtung.php` (neu, 30 Prüfungen): die wahre Ausrichtung wird gefunden (auch mit 8 % Rauschen, mit 30-fach falscher kWp, mit Abschneiden an der Grenze, Azimut 180 aus einem anderen Programm), Sonnenstand gegen bekannte Werte, Sonderfälle; alle übrigen Prüfstände grün. **Grenze der Prüfung:** Welt und Schätzer teilen dieselbe Sonnenstandsrechnung (ein Vorzeichenfehler dort würde die Wiederfindung nicht stören); deshalb prüfen eigene Tests den Sonnenstand gegen bekannte Werte (Mittag, Ost/West, Sonnenwenden).
- **Neu (Lastprognose, Build 202, 01.12.2026, lokal, Dietmars „Ja, baue Stufe 1 und 2 als Build 202“ nach dem Konzept `Prognose-Journal-Konzept.md`, Anlass: EMS-Lastfaktor 1,578 gegen Bias −3,8 % der Lastprognose): Prognose-Journal und Güte-Panel.** **Stufe 1:** Neues Attribut `LFC_Journal`, ein kompakter Eintrag je Tag bis 365 Tage (rund 250 Byte): Soll (erster Day-Ahead-Stand, Ziel `total`/`base`, Grundlast und Geräteanteil), die Eingaben dieser Berechnung (Vorhersagetemperatur samt Quelle `owm`/`pvf`/`daily`/`ident`/`clim`/`last`/`base`, Tagtyp, Anwesenheit, Zahl der Nachbartage, Pegelfaktor je Gerät) und das Ist (gemessen gesamt, Grundlast, Geräte, Tagesmitteltemperatur) mit Marken `sp` Sondereffekt, `gap` keine Messwerte, `low` unter 0,5 kWh. Der erste Stand eines Tages bleibt; Tage der bestehenden 14 Snapshots werden beim ersten Lauf ohne Eingaben übernommen (Marke `bf`). Das Ist wird bis 30 Tage zurück nachgetragen, die jüngsten 2 Tage bei jedem Lauf neu gemessen (spätes Stundenaggregat). Ein Fehler im Journal verhindert nie die Prognose. **Stufe 2:** Auswertung über 7/30/365 Tage (Bias mit dem Vorzeichen von `evaluateAccuracy()`, positiv = zu hoch; Ist/Soll gegenläufig, über 1 = zu niedrig), nach tatsächlicher Außentemperatur (unter 2 °C, 2 bis 8 °C, ab 8 °C) und die Zerlegung der Abweichung in Wetter (Geräteregression mit tatsächlicher statt vorhergesagter Temperatur), übrige Geräte, Grundlast und Rest. Neues Panel „📈 Prognosegüte (Journal)“ im Formular (Fachpanel `guete`, im Aufbau-Panel wählbar), 14 Tageszeilen mit Hinweisen (Sondereffekt, Messlücke, nur Normalwert statt Wettervorhersage), Journal-Werte in der Statuszeile *Prognosegüte*. **Vertrag `LFC_CONTRACT_ACCURACY` 1.0 (additiv, rein lesend):** `LFC_GetAccuracy($id)` und `LFC_GetJournal($id, $days)`; mit abgelaufener Probezeit `licensed = false`. Intern: `forecastTempInfo()` liefert die Quelle der Vorhersagetemperatur (`forecastTemp()` unverändert), `wpRegression()` aus `wpDeviceForecast()` herausgelöst (Verhalten unverändert). Die Prognose selbst ändert sich nicht. Prüfstand `prognosejournal.php` (neu), `formularaufbau.php` um das Panel ergänzt, alle übrigen grün. Banner „Neu in Version“ auf 0.31 (Build 202).
- **Änderung (Lastprognose, Build 201, 01.12.2026, lokal, nach Detlevs (boni127) Rückmeldungen im Forum, Dietmars „Ja, baue die Textkorrekturen“): Formulartexte der Lastprognose.** (1) „Hauptverbrauch“ heißt jetzt überall „Hausverbrauch“ (Überschrift „House consumption (required)“ und Hinweis; das Feld hieß schon so). (2) Die Wärmepumpe steht nicht mehr als Beispiel für die Abzugsliste (drei Stellen: Erklärung, Tipp, Hinweis zur Liste): Sie gehört unter „Temperaturabhängige Geräte“ und wird dort automatisch von der Grundlast abgezogen; in beiden Listen würde sie doppelt abgezogen. Im READMEs ebenso. (3) Im Bereich „Temperaturabhängige Geräte“ steht, dass die Außentemperatur aus dem einen Feld „Außentemperatur (°C, archiviert)“ bei den Datenquellen kommt und für alle Geräte gilt (kein Sensor je Gerät): geprüft am Code (`VAR_TempHistory`). (4) Neuer Hinweis unter „Historientiefe“: Standard 365 Tage; bei einem sehr großen Archiv ist die Zeitauflösung 60 Minuten deutlich schneller, weil dann die Stundenaggregate gelesen werden (30/15 Minuten lesen die Rohwerte jedes Tages). Nur Texte, keine Logik. Wunsch von Detlev (kWh-Zähler statt Leistung als Quelle) ist nicht umgesetzt, bleibt als Idee.
- **Korrigiert (Lastprognose, Build 200, 01.12.2026, lokal, Fund der Dashboard-Sitzung nach einem Forumsbeitrag von somm): Warnung „Aggregation von Datensatz aus der Zukunft fehlgeschlagen“ im Meldungslog.** Ein defekter Datensatz im Archiv der Hausverbrauchsvariable lässt `AC_GetLoggedValues`/`AC_GetAggregatedValues` `false` liefern und schreibt zusätzlich eine PHP-Warnung ins Meldungslog; sie kam bei jedem Neuaufbau (TimerPool, `LFC_RebuildTimer`, Zeile 2379 der Store-Fassung = `AC_GetLoggedValues($aid, $varID, 0, $start - 1, 1)`). Das Modul rechnete schon ohne den betroffenen Tag weiter, nur die Warnung blieb. Sie ist an allen sieben Archivaufrufen abgefangen: zwei Hilfsfunktionen `aggregatedQuiet`/`loggedQuiet` ersetzen den Handler für die Dauer genau dieses Aufrufs durch einen No-Op und stellen ihn danach wieder her (dasselbe Muster wie in PVPrognose; ein bloßes `@` reicht nicht, weil IP-Symcon einen eigenen Error-Handler hat, der trotz `@` aufgerufen wird; drei Aufrufe hatten nur `@`). Das Ergebnis bleibt unverändert (Array oder `false`). Der Defekt im Archiv selbst bleibt bestehen und gehört dort behoben. Neuer Prüfstand `lastprognose_archivstoerung.php` (Stunden- und Rohwertpfad, beide Warnungsarten, nachweislich rot gegen Build 199: 4 Fehler, grün mit der Korrektur).
- **Korrigiert (PVPrognose, Build 199, 01.12.2026, lokal, Fund Dietmar am Gerät: „4 hat nicht funktioniert“ – Leistung 9 kWp und Jahr 2012, eigene Anlage 9,18 kWp): Die Leistung blendet keine Treffer mehr aus.** Der Zustand der Instanz zeigte die Ursache: Die „genaue Leistung zuerst“-Regel aus Build 194 (nur Treffer mit ±0,5 % um die eingegebene Leistung zeigen, die übrigen ausblenden) fand eine fremde Anlage mit genau 9,0 kWp (Inbetriebnahme 30.03.2012) und blendete dadurch Dietmars eigene Anlage mit 9,18 kWp aus. Wer die Leistung nur ungefähr kennt, wurde damit schlechter bedient. Jetzt: Treffer werden nur noch nach Nähe zur Leistung sortiert (genaueste oben), nichts wird wegen der Leistung ausgeblendet; die Auswahl steht auf „keine davon“, die Trefferzeile nennt das volle Datum, Modulzahl und Wechselrichter. Ausgeblendet wird nur noch bei Koordinaten (Treffer bis 300 m vom Standort), mit Zahl und Hinweis. Außerdem: Ist die Inbetriebnahme (Tag, Monat oder Jahr) angegeben, sucht der Assistent gleich mit ±25 % um die Leistung (der Zeitraum grenzt schon ein), ohne Zeitraum mit ±3 %, ±10 %, ±25 % stufenweise; die Leistungsgrenzen schließen die Grenzwerte ein (das Register vergleicht ausschließlich, 9,18 lag bei ±2 % um 9 genau auf der Grenze). Prüfstand `register.php` 247 Prüfungen, darunter Dietmars Fall als Regressionstest.
- **Neu (PVPrognose, Build 198, 30.11.2026, lokal, Dietmars Frage „Hast Du Dir das mal gelesen?“ (amtliche Webdienst-Beschreibung des Marktstammdatenregisters) und „vielleicht geht hier mehr und Du findest die Anlagen zielgenau?“): Genaues Inbetriebnahmedatum als Suchmerkmal.** Die amtliche Webdienst-Beschreibung (SOAP, WSDL 26.2.189) war bis dahin nicht gelesen. Sie zeigt: Der Webdienst filtert Stromerzeuger nach Postleitzahl, Ort, Brutto- und Nettoleistung (genau und als Bereich), **genauem Inbetriebnahmedatum**, EEG-Datum, Netzbetreiber und Speicherkapazität, braucht aber einen registrierten Webdienst-Benutzer mit eigenem Schlüssel, der einem Marktakteur zugeordnet ist (Tageskontingent 100000 Aufrufe je Benutzer, nur TLS 1.2), und ist eine reine Maschinenschnittstelle. Die Tabelle der Portal-Oberfläche, die der Assistent bisher nutzt, filtert nach denselben Merkmalen: am Register geprüft, dass `Inbetriebnahmedatum der Einheit` mit JJJJ-MM-TT genau trifft (Postleitzahl + Datum = eine Anlage). Neues Feld „Inbetriebnahme, Datum (optional)“ (TT.MM.JJJJ oder JJJJ-MM-TT) auf der Registerseite: Postleitzahl (leer = aus dem Standort) und Datum genügen, auch ohne Leistung; mit Leistung gilt beides; das Datum hat Vorrang vor dem Jahr. In der Schweiz prüft das Datum den genauen Tag. Prüfstand `register.php` 213 Prüfungen; am echten Register geprüft (Postleitzahl + Datum = 1 Zeile, mit Leistung ebenso). **Koordinaten (Dietmars Hinweis „man muss beim Ausfüllen die Koordinaten eingeben“):** Das Register nennt Koordinaten nur bei nicht anonymisierten Einheiten, also bei Unternehmen; in einer Stichprobe von 200 Einheiten einer Postleitzahl hatten alle 183 Anlagen natürlicher Personen weder Koordinaten noch Straße (nur Ortsteil), die 17 Unternehmensanlagen schon. Hat ein Treffer Koordinaten und liegt er höchstens 300 m vom Standort von Seite 1, werden nur solche gezeigt (die übrigen gezählt und genannt), und die Trefferzeile nennt die Entfernung („100 m vom Standort“). Bei privaten Anlagen ändert sich nichts. Gedacht für Anlagen wie die zwei von bluecontrol (Freifläche und Halle): jede Instanz findet über ihren Standort die eigene. Prüfstand `register.php` 220 Prüfungen. **Inbetriebnahme als Tag, Monat oder Jahr, Leistung nur ungefähr (Dietmars Hinweise „welcher Betreiber kennt das genaue IBN-Datum“, „manche kennen nicht mal die Anlagengröße“, „das Jahr werden sie noch kennen“):** Das Feld „Inbetriebnahme (Tag, Monat, Jahr)“ nimmt TT.MM.JJJJ, MM.JJJJ oder JJJJ; Monat und Jahr werden als Bereich gesucht (`Inbetriebnahmedatum der Einheit` mit `gt`/`lt`, am Register geprüft: in einer Postleitzahl ergibt ein Monat etwa 6, ein Jahr etwa 21 Treffer). Das Feld „Jahr“ wirkt jetzt ebenfalls als Suchmerkmal (vorher nur als Filter). Die Leistung darf ungefähr sein: ohne Treffer bei ±2 % wird mit ±10 % und dann ±25 % wiederholt, die Trefferseite sagt, auf wie viel erweitert wurde. Die Behauptung „ein Jahr genügt nicht, es gäbe hunderte Treffer“ in Build 198 war falsch und ist entfernt. Prüfstand `register.php` 240 Prüfungen.
- **Neu (PVPrognose, Build 197, 30.11.2026, lokal, Dietmars „Ja, baue den Abgleich, sicher ist sicher“, „aber nur als Hinweis, es soll auch Leute geben, die bewusst solche Daten verfälschen“): Abgleich der Generatoren mit den Registerdaten im Formular.** Unter der Wechselrichterleistung steht eine Statuszeile `ConnStatusRegister`, sobald im Einrichtungsassistenten eine Registeranlage übernommen wurde (`PVF_GetRegisterInfo`) und ein Generator mit kWp eingetragen ist; sonst ist sie ausgeblendet. Verglichen werden die Summe der kWp (Spielraum 1 %, mindestens 0,05 kWp), die Modulzahl (nur wenn bei allen Generatoren eingetragen) und, wo das Register Klassen kennt (Deutschland), die kWp-gewichtete Ausrichtung (Abweichung über 60° von der Klassenmitte) und Neigung (außerhalb der Klasse ±5°). Passt alles: ✅ mit Datum der Übernahme und Leistung; sonst ℹ️ mit den Abweichungen im Klartext und dem Satz, dass es nur ein Hinweis ist (das Register kann veraltet oder falsch sein, eine veränderte Anlage ist ein guter Grund). **Bewusst nur Hinweis:** kein Abhaken, kein Knopf, keine Sperre, keine Warnfarbe; die Zeile ändert nichts (Prüfstand: Eigenschaften und Attribute unverändert). Auslöser: Dietmars neue Instanz hatte 8,92 statt 9,18 kWp (3,31 statt 3,57 kWp bei Generator 2), ohne dass es jemand merkte. Prüfstand `register.php` 198 Prüfungen.
- **Korrigiert (PVPrognose, Build 196, 30.11.2026, lokal, Fund Dietmar am Gerät: „PVGIS hat nicht geantwortet“ beim Knopf „Anlage mit PVGIS prüfen“): Die PVGIS-Abfrage wiederholt bei Verbindungsabbruch.** PVGIS setzt Verbindungen unter Last gelegentlich zurück; auf Dietmars Server scheiterten bei einem Dreierversuch die ersten zwei Abrufe mit „Recv failure: Verbindung zurückgesetzt“ (curl-Fehler 56), der dritte lieferte die Antwort (200, 5 kB), vom Entwicklungsrechner aus ebenso unregelmäßig. Das Modul versuchte nur einmal. Jetzt bis zu drei Versuche je Abruf mit 0,7 s Pause, erst danach die Meldung „PVGIS hat nicht geantwortet“. Prüfstand `anlagenpruefung.php`: drei Versuche bei Ausfall, Erfolg nach zwei Abbrüchen.
- **Korrigiert (PVPrognose, Build 195, 30.11.2026, lokal, Fund Dietmar am Gerät, Build 194: „Too few arguments to function PVF_WizardSummaryItems()/PVF_WizardApply(), 1 passed … exactly 2 expected“): Die von Symcon erzeugten `PVF_`-Funktionen haben keine optionalen Parameter.** Build 194 rief `PVF_WizardSummaryItems($id)` und `PVF_WizardApply($id)` ohne Wert auf, weil die Modulfunktionen den Wert als optionalen Parameter (Standard −1) hatten. Am Gerät geprüft (Reflexion auf `PVF_WizardSummaryItems`, `PVF_WizardApply`, `PVF_WizardRegisterCheck`): Die erzeugten Funktionen kennen weder Standardwerte noch Typen, alle Parameter sind Pflicht. Die Zusammenfassung zeigte dadurch gar nichts (Formular-JSON ungültig), das „OK“ brach ab; es wurde nichts gespeichert. Jetzt übergeben die Skripte den Wert ausdrücklich (`PVF_WizardSummaryItems($id, -1)`, `PVF_WizardApply($id, -1)`, −1 = aus dem Zwischenspeicher), die Modulfunktionen haben keine Standardwerte mehr. Der Prüfstand `assistent.php` verlangt jetzt GENAU die Parameterzahl in jedem Skriptaufruf (vorher „höchstens“). **Regel für Assistenten und alle öffentlichen Funktionen, die aus Skripten aufgerufen werden:** keine optionalen Parameter, im Aufruf alles ausschreiben. Die Prüfung der Parameterzahl hatte in Build 194 selbst gelockert werden müssen und hätte es sonst gefangen.
- **Änderung (PVPrognose, Build 194, 30.11.2026, lokal, Dietmars Frage „gestern hast Du sofort meine Anlage gefunden, heute legst Du mir 10 Anlagen zur Auswahl vor“): Genaue Leistung zuerst, volles Inbetriebnahmedatum.** Die Suche nimmt die Leistung mit ±2 % Spielraum (so findet sie auch eine leicht abweichende Angabe) und zeigte bisher alle Treffer im Fenster, die ersten zehn nach Nähe; bei 9,18 kWp liegen in einer Postleitzahl rund 60 Anlagen im Fenster. Gestern hatte ich beim Abgleich zusätzliche Angaben (Inbetriebnahme, Netzbetreiber), der Assistent hat sie nicht. Jetzt gilt: trifft ein Teil der Treffer die angegebene Leistung (fast) genau (±0,5 %, mindestens 0,01 kWp), werden nur diese gezeigt; die übrigen im Fenster werden gezählt und genannt („N weitere Anlagen mit ähnlicher Leistung sind ausgeblendet, ist deine nicht dabei, ändere die Leistung etwas“). Ohne genauen Treffer gilt das ganze Fenster wie bisher. Gilt für Deutschland und die Schweiz (dort Fenster ±10 %), nicht bei Suche mit MaStR-Nummer. Die Trefferzeile nennt das volle Inbetriebnahmedatum (TT.MM.JJJJ) statt nur das Jahr. Mit Modulzahl und Jahr bleibt meist genau eine Anlage übrig. Prüfstand `register.php` 180 Prüfungen.
- **Korrigiert (PVPrognose, Build 194, 30.11.2026, lokal, Fund Dietmar am Gerät: „Undefined variable $WizardAC“ / „Argument #1 ($ac) must be of type float, null given“ beim „OK“ der Zusammenfassung seit Build 190): Die Wechselrichterleistung läuft über den Zwischenspeicher.** Seit Build 190 baut die Seite „Wechselrichterleistung“ ihre Felder per Skript; das Skript einer späteren Seite (hier „OK“ der Zusammenfassung) kennt Felder solcher Seiten nicht, `$WizardAC` war dort nicht gesetzt und `PVF_WizardApply` bekam `null`. Nichts wurde gespeichert (der Fehler kam vor dem Schreiben), die Generatorliste blieb unberührt. Jetzt legt `validate` der Seite die Eingabe im Zwischenspeicher ab (`PVF_WizardAcCheck`, prüft 0 bis 1000000 kW), die Zusammenfassung und `PVF_WizardApply` lesen sie von dort (Parameter optional, ohne Wert = Zwischenspeicher), das Feld zeigt bei Zurück/Weiter den schon eingegebenen Wert. Allgemeine Regel, jetzt im Prüfstand `assistent.php` erzwungen: Ein Skript einer Seite verwendet nur Variablen der Felder derselben Seite.
- **Korrigiert (PVPrognose, Build 193, 30.11.2026, lokal, Fund Dietmar am Gerät: „Da kommt immer noch nichts“, Build 192): Die Trefferseite kommt jetzt immer, die Seitenfolge ist fest.** Auf der Testinstanz stand das Suchergebnis fest (10 Treffer, Postleitzahl aus dem Standort ermittelt, `PVF_WizardRegisterNext` lieferte „pick“), aber die Console zeigte die Seite nicht: Was der Assistent beim Weiterklicken in `nextPage` auswertet, ist nicht gesichert, auch nicht, wenn die Suche schon in `validate` läuft. Jetzt gibt es auf der Registerseite kein `nextPage` mehr; die Folge Register → Treffer → Generator ist fest. Die Trefferseite zeigt, was die Suche ergeben hat: die Treffer zur Auswahl, oder „kein Treffer“, „das Register hat nicht geantwortet“ oder „es wurde nicht gesucht“ (mit „Weiter“ zum Generator); das Feld `WizardRegChoice` gibt es immer. Die Hinweise zu Fehler und kein Treffer stehen deshalb dort und nicht mehr doppelt auf der Generatorseite. `PVF_WizardRegisterNext` entfällt. Prüfstand `register.php` 169 Prüfungen. **Offen:** Die Schleife „Danach noch ein Generator“ auf der Generatorseite entscheidet die nächste Seite weiter über `nextPage` mit einem Formularwert und ist am Gerät nicht belegt; bitte mit zwei Generatoren prüfen.
- **Änderung (Build 193, 30.11.2026, lokal, Dietmars Bitte „Reduziere mal die vielen Bezeichnungen“, Screenshot der Modulauswahl beim Anlegen einer Instanz): Weniger Namen in der Modulauswahl.** Die Auswahl zeigte für die Suche „Prognose“ sechs Zeilen; zwei davon gehören zu diesem Repo doppelt: `Lastprognose` stand als übersetzter Name „NRG-Stack Lastprognose“ UND als gleichlautender Alias, `PVPrognose` als „NRG-Stack PV-Prognose“ (übersetzter Name) UND „NRG-Stack PVPrognose“ (Alias). Die Aliase `NRG-Stack Lastprognose` und `NRG-Stack PVPrognose` sind aus den `module.json` entfernt (es bleibt je ein Alias gleich dem ursprünglichen Namen, der nicht zusätzlich erscheint); der deutsche Name kommt aus `locale.json`. GUID, Präfix, Klasse, Idents unverändert. Die zwei weiteren Zeilen „NRG-Stack Energieprognose“ und „PV-/Lastprognose“ sind Aliase des NRG-Dashboard-Moduls `NRGDashboardForecast` (anderes Repo, nicht hier geändert).
- **Änderung (PVPrognose, Build 192, 30.11.2026, lokal, Dietmars Fragen „Aus den Koordinaten solltest Du die PLZ rausbekommen“ und „Warum muss ich die Leistung eingeben?“): Registersuche ohne Postleitzahl und ohne Leistung.** **Postleitzahl optional (Deutschland):** Bleibt das Feld leer, ermittelt der Assistent sie beim „Weiter“ aus dem Standort von Seite 1 (Umkehrsuche des Geocoding-Dienstes Photon von komoot, OpenStreetMap-Daten, `photon.komoot.io`, nur Koordinaten, nur Punkte in Deutschland, ein Abruf je Standort zwischengespeichert, ein Misserfolg wird nicht gemerkt). Die Seite nennt den Dienst vor „Weiter“; die Trefferseite nennt die verwendete Postleitzahl. Ist sie nicht ermittelbar, bleibt der Nutzer auf der Seite mit dem Hinweis, sie einzugeben. **MaStR-Nummer der Einheit (Deutschland, neu):** Mit der Nummer (SEE und 12 Ziffern, aus der Registrierung im Marktstammdatenregister) wird genau diese Anlage gefunden; dann braucht es weder Postleitzahl noch Leistung noch Geocoding (Filter „MaStR-Nr. der Einheit“, am echten Register geprüft). Nur Photovoltaikeinheiten; die Nummer wird nicht protokolliert und nicht im Zwischenspeicher gehalten, nur der Treffer. **Schweiz:** Die Leistung ist freiwillig; ohne sie werden alle Photovoltaikanlagen im Umkreis von etwa 150 m um den Standort aufgelistet (neuere zuerst), mit Leistung wie bisher ±10 %. **Auswahl „Land“:** Die dritte Option heißt „Keine Suche (von Hand eintragen)“ und überspringt die Seite auch bei ausgefüllten Feldern. In Deutschland ohne MaStR-Nummer braucht die Suche weiterhin eine Leistung (das Register hat bei privaten Anlagen weder Anschrift noch Koordinaten, die Postleitzahl allein grenzt nur auf rund 1900 Anlagen ein). Prüfstand `register.php` auf 165 Prüfungen (Geocoding-Antworten, MaStR-Nummer, Schweiz ohne Leistung; Abrufe am echten Dienst geprüft: Einheit nach Nummer, Postleitzahl für Berlin und ein Dorf in Oberschwaben, Zürich = keine deutsche Postleitzahl). **Der Assistent öffnet sich bei einer neuen Instanz von selbst (Dietmars Frage „warum startet die Instanz nicht gleich mit dem Assistenten? Bei der Verschattung war das besser“):** Das Fenster ist jetzt ein `PopupAlert` (wie in der Verschattung) und beim Öffnen des Formulars sichtbar, solange noch kein Generator gespeichert ist; dabei beginnt der Zwischenspeicher leer. Bei einer eingerichteten Instanz bleibt es zu und öffnet sich mit dem Knopf „Einrichtungsassistent: Generatoren hinzufügen“ (neue Funktion `PVF_WizardOpen`: Zwischenspeicher leeren, erste Seite setzen, Fenster sichtbar machen). „Abbrechen“ schließt es; bei der nächsten Öffnung einer noch leeren Instanz erscheint es wieder. Ab Symcon 9.1 wie bisher. Am Gerät noch nicht gezeigt. **Korrigiert (Fund Dietmar am Gerät: „Es kam keine Trefferseite“): Suche und Auswahl laufen jetzt in `validate`.** Die Registerseite suchte in `onConfirm` und entschied die nächste Seite in `nextPage` aus dem Ergebnis; die Reihenfolge der beiden Skripte ist nicht gesichert, so ging es ohne Trefferseite und ohne Vorbelegung zum Generator, obwohl das Register Treffer hatte. Jetzt prüft und sucht die neue Funktion `PVF_WizardRegisterCheck` in `validate` (läuft sicher vor dem Seitenwechsel), ebenso merkt sich `validate` der Trefferseite die Auswahl (`PVF_WizardRegisterChoose` liefert '' und kein `onConfirm` mehr); `nextPage` und die per Skript gebauten Folgeseiten lesen nur noch das fertige Ergebnis. Prüfstand spielt den Ablauf „nur validate gelaufen“ nach.
- **Korrigiert (PVPrognose, Build 191, 30.11.2026, lokal, Fund Dietmar am Gerät: „Das Register hat nicht geantwortet“ bei 9,18 kWp): Die Firewall des Marktstammdatenregisters weist manche Zahlenwerte im Filter ab.** Das Register antwortete mit HTTP 200 und einer HTML-Seite „Request Rejected“ statt JSON, wenn eine Grenze der Leistungssuche bestimmte Werte hatte (nachgewiesen: Grenzen 8.996 und 9.364, das Fenster für 9,18 kWp; 8.99/9.37 oder 8.9964/9.3636 gingen durch). Die Abfrage erkennt das jetzt und wiederholt mit anders gerundeten Grenzen (drei, zwei, eine, vier, keine Nachkommastelle, immer nach außen, höchstens 5 verschiedene Versuche) und schneidet das Ergebnis auf das gewünschte Fenster zurück. Verbindungsfehler wiederholen nicht. Abfrage und Wiederholen protokollieren nichts. Geprüft am echten Register (neutrale Postleitzahl): 9,18 kWp liefert nach 2 Abrufen Treffer. Neue Testnaht `mastrHttp`, Prüfstand `register.php` auf 111 Prüfungen (simulierte Firewall).
- **Neu (PVPrognose, Build 190, 30.11.2026, lokal, Dietmars „Ja, fang mit Etappe B an“, „Ja, bau die Schweiz ein“, „Speicherdaten und Inbetriebnahme-Daten auch für die anderen Module“): Registersuche im Einrichtungsassistenten (Deutschland und Schweiz) und die Registerdaten als Vertrag.** Neue optionale Seite „Register“ nach dem Standort mit Auswahl **Land** (aus dem Standort vorgeschlagen: Deutschland / Schweiz / anderes Land = Seite übersprungen). **Deutschland:** Marktstammdatenregister (inoffizielle JSON-Schnittstelle der Weboberfläche, ohne Schlüssel): Postleitzahl und Leistung (kWp, ±2 %), auf Wunsch Modulzahl und Jahr; gesendet werden nur Postleitzahl und Leistung. Liefert Leistung, Modulzahl, Nettonennleistung, Inbetriebnahme und die **Klasse** von Ausrichtung und Neigung; dazu Speicher desselben Anlagenbetreibers (Energieträger 2496, über die Betreibernummer, die am selben Standort zuerst). **Schweiz:** Register der Elektrizitätsproduktionsanlagen des Bundesamts für Energie über die offene Schnittstelle von geo.admin.ch (nur Photovoltaik): gesucht wird im Umkreis von etwa 150 m um den Standort der ersten Seite (Umrechnung nach LV95, kein Postleitzahlfeld), Leistung ±10 %, optional Jahr; liefert Leistung, Inbetriebnahmedatum und je Teilfläche Neigung und Ausrichtung als genaue Werte (keine Modulzahl, keine Speicher); die Adresse im Register wird nicht übernommen. Gesendet werden dort die Koordinaten des Standorts und die Leistung (steht vor „Weiter“ auf der Seite). Die Trefferseite (höchstens 10, nach Nähe zur Leistung) bietet „Keine davon“ an; die gewählte Anlage belegt die Seiten „Generator“ (Modulzahl, Leistung je Modul, Neigung, Ausrichtung; in Deutschland als Mitte der Klasse mit Hinweis, in der Schweiz erste Teilfläche mit Hinweis auf weitere Flächen) und „Wechselrichterleistung“ (Nettonennleistung, nur Deutschland, nur wenn kleiner als die Leistung) vor, nur für den ersten Generator. Fällt das Register aus oder findet nichts, steht eine Hinweiszeile auf der Generatorseite und der Assistent läuft wie bisher. **Für andere Module: neue öffentliche Funktion `PVF_GetRegisterInfo($id)`, Vertrag `PVF_CONTRACT_REGISTER` 1.0 (rein lesend):** Nach dem „OK“ des Nutzers speichert das Modul die Registerangaben der gewählten Anlage im Attribut `PVF_RegisterInfo` (ohne Register-Nummern, ohne Adresse, ohne Postleitzahl): `{contractVersion, available, source 'mastr'|'bfe', country, fetched, kwp, commissioning 'Y-m-d', feedIn 'full'|'surplus'|'' (Wunsch EMS: Voll-/Teileinspeisung, nur Deutschland und nur ab Inbetriebnahme 2012, davor Altbestands-Voreinstellung), year, modules, netKw, azimuthClass, azimuth, tiltClass, tilt, areas, storage [{kwh, kw, year, sameLocation}]}`. Ohne Übernahme `available` = false. Die Angaben stammen aus dem Register, nicht von der Anlage (können fehlen, veraltet oder gerundet sein; in Deutschland nur Klassen). **Technik:** Die Seiten „Register“, „Anlage im Register“, „Generator“ und „Wechselrichterleistung“ bauen ihre Felder beim Öffnen per Skript (`items` als Skript wie die Zusammenfassung). Jede Instanz hat ihren eigenen Zwischenspeicher: zwei Standorte (zwei Instanzen) stören sich nicht. Nur ein Anfangsstand: am Gerät noch nicht gezeigt (Seiten mit Skript-Feldern, echte Register). Österreich: kein öffentliches Einzelanlagenregister gefunden, der Assistent läuft dort von Hand. Prüfstand `register.php` (neu, 100 Prüfungen, ohne Netz mit Zeilen in der Form der echten Antworten), `assistent.php` auf 6 Seiten angepasst.
- **Änderung (PVPrognose und Lastprognose, Build 190, 30.11.2026, lokal): „Formular: Aufbau“ – Knopf „Auf Standard zurücksetzen“ setzt ein einfaches Feld statt die Tabelle zu füllen.** Der Knopf schrieb die Tabelle per `UpdateFormField(…, 'values', …)` ins offene Formular; ob die Konsole das bei dieser Liste annimmt, war nicht belegt (bei der Generatorliste nimmt sie es nicht an). Jetzt gibt es das Kontrollkästchen „Standardaufbau (Tabelle ignorieren)“ (neue Eigenschaft `FormLayoutDefault`, Standard aus); der Knopf setzt nur dieses Feld (einfaches Feld, bewährter Weg), nach „Übernehmen“ zeigt die Tabelle beim nächsten Öffnen den Standard. Solange das Häkchen gesetzt ist, wird die Tabelle ignoriert; Häkchen entfernen, um wieder eigenen Aufbau zu wählen. Keine Selbstpersistenz, keine Liste von außen. Prüfstand `formularaufbau.php` angepasst.
- **Neu (PVPrognose, Build 190, 30.11.2026, lokal, Testversion für bluecontrol, Dietmars „Ja, fang mit 1 und 2 an“): Rückblick-Test „Modell gegen Messung“ und höhere Eingabegrenzen.** Neuer Knopf unter der Generatorliste (öffentliche Funktion `PVF_Backtest`, nur auf Knopfdruck): rechnet die letzten 30 Tage aus dem historischen Open-Meteo-Wetter mit den gespeicherten Generatoren nach (dieselbe Rechnung wie die Selbstkalibrierung: Performance-Ratio, Temperatur, Wechselrichtergrenze) und vergleicht sie mit der archivierten Leistung. Gruppiert wird nach Leistungsvariable (eine Variable bei mehreren Zeilen = deren Summe). Bericht je Gruppe: Tage, Modell/Messung in kWh, Messung/Modell, Median der Tage, Abweichung in % mit ✅/ℹ️/⚠️ (10 % / 30 %), bei 10 bis 30 % ein Wert für die Spalte „Korrektur“, bei über 30 % der Hinweis auf Azimut, kWp, Einheit und fremde Generatoren; dazu Summe, Anteil der kWp mit Messung und die Zahl der nicht gezählten Tage (Sondereffekt, Wechselrichtergrenze). Höchstens 12 Zeilen (je Zeile eine Wetterabfrage), mindestens 5 Tage je Gruppe. Ändert nichts, lernt nichts, kein Schreibzugriff. **Eingabegrenzen je Generatorzeile:** kWp 1000 → 20000, Module 10000 → 100000 (im Formular und im Assistenten; die Grenze war nur ein Tippfehlerschutz). Prüfstände `rueckblick.php` (neu, 21 Prüfungen) und `assistent.php` angepasst.
- **Änderung (PVPrognose, Build 189, 30.11.2026, lokal, Dietmars Wunsch „Eingabe der Koordinaten visuell, am besten vorbelegt mit den Koordinaten aus Symcon“): Standort auf der Karte.** Die Seite „Standort“ im Assistenten zeigt die Karte (`SelectLocation`) **immer** und mit dem Standort der Symcon-Installation (Standortinstanz, Eigenschaft `Location`) vorbelegt; erst danach zählt ein schon im Formular eingetragener Standort (nicht der Platzhalter 49,0 / 9,0), sonst wählt man auf der Karte. Weicht ein eingetragener Standort vom Symcon-Standort ab, nennt der Hinweis ihn zusätzlich. Neu im Formular unter „Vorhersagequelle“: Knopf „Standort auf der Karte wählen“ mit derselben Karte und „Diesen Standort übernehmen“ (öffentliche Funktion `PVF_UseLocation`), das nur die Felder Breite und Länge per `UpdateFormField(…, 'value', …)` setzt (gespeichert wird mit „Änderungen übernehmen“). Die Eigenschaften `PVF_Latitude`/`PVF_Longitude` bleiben unverändert. Prüfstand `assistent.php` (94 Prüfungen) um Reihenfolge, Hinweise und das Karten-Fenster erweitert.
- **Änderung (PVPrognose, Build 188, 30.11.2026, lokal, Dietmars „Warum hat es vorhin funktioniert und nun nicht mehr?“): Der Schreibweg aus Build 181/182 kommt zurück.** Mit `IPS_SetProperty` + `IPS_ApplyChanges` (der Weg aus dem Wizard-Beispiel der Symcon-Doku) stand die Generatorliste am Gerät wirklich in der Konfiguration; die Umbauten auf reines `UpdateFormField` (Build 183 bis 187, wegen der Review-Regel „Properties gehören dem Nutzer“) füllten sie nicht (`values` nahm die Console nicht an, `value` blieb ohne Bestätigung). Wieder wie in Build 182: „OK“ hängt die Generatoren an die **gespeicherte** Liste an (nie an die Anzeige im Formular), sichert vorher die bisherige Liste im Attribut `PVF_GeneratorsBackup` (eine leere ersetzt nie eine gute Sicherung), ändert nichts, wenn die Liste nicht länger würde, setzt Standort und Wechselrichterleistung mit und speichert mit einem `ApplyChanges`. Der Knopf „Letzte Generatorliste wiederherstellen“ (`PVF_RestoreGenerators`, nur mit Sicherung sichtbar) holt die Sicherung zurück. Neu gegenüber 182: Modulanzahl und -leistung (→ kWp) sowie Maße, Standortbestimmung wie in der Verschattung, „Wechselrichterleistung (AC)“. Per `UpdateFormField` setzt der Assistent nur noch Name und Modulanzahl für den nächsten Generator. Prüfstand `assistent.php` (89 Prüfungen). **OFFEN: Ob die Store-Review dieses Schreiben für eine Stable zulässt (Frage an Symcon, zusammen mit der Schlüsselsuche). Bis dahin nur Beta, keine Stable mit dem Assistenten.**
- **Versuch (PVPrognose, Build 187, 30.11.2026, lokal, nach Dietmars „Ich meine 1“: die Liste wird nicht gefüllt): Generatorliste mit dem Parameter `value` statt `values`.** Die Symcon-Doku sagt, dass bei einem Formularfeld mit gleichnamiger Eigenschaft die Änderung von `value` den Wert setzt und als ungespeichert markiert; bei der Liste hatte ich bisher nur `values` benutzt, und das nahm die Console nicht an. Jetzt schreibt „OK“ die Generatoren per `UpdateFormField('PVGenerators','value', json)` in die Liste, **nur wenn die gespeicherte Liste UND die Anzeige im Formular leer sind** (eine gefüllte Liste wird nie angefasst). Der Text zum Eintragen mit „+“ steht immer in der Meldung (Rückfall, falls die Liste leer bleibt). Kein `IPS_SetProperty`, kein `ApplyChanges`. **Ob die Console es annimmt, ist ein Versuch, noch ohne Bestätigung am Gerät.** Prüfstand `assistent.php` (83 Prüfungen): Liste nur mit `value`, nur hinter der Prüfung „leer“, vier Fälle (beide leer, gespeichert gefüllt, Anzeige gefüllt, Anzeige unlesbar).
- **Änderung (PVPrognose, Build 186, 30.11.2026, lokal, nach Dietmars Test an einer leeren Testinstanz): Der Assistent schreibt die Generatorliste nie.** Befund am Gerät: Nach „OK“ blieb die Liste einer leeren Testinstanz von Anfang an leer, auch bei Weg B (`UpdateFormField('PVGenerators','values', …)`); Standort und Wechselrichterleistung kamen dagegen an und blieben nach „Änderungen übernehmen“ erhalten. Damit gilt: Die Console nimmt das Befüllen dieser Liste von außen nicht an (anders als der Gegenbefund der Verschattung für ihre Listen). Jetzt schreibt „OK“ nur `PVF_Latitude`, `PVF_Longitude` und `PVF_ACLimit` per `UpdateFormField`; die Generatoren stehen mit allen Werten in der Reihenfolge der Listenspalten (Name, Neigung, Azimut, kWp, Module, Modul-Länge/-Breite, Leistung/Messvariable, Kalibrieren) als Text in der Meldung, mit „Zusammen: … kWp“ bei mehreren, zum Eintragen mit „+“. Der Wert des Assistenten liegt in der Rechnung (Modulanzahl × Wp → kWp, Richtung umrechnen, Prüfungen, Warnungen), nicht im Schreiben. Prüfstand `assistent.php` (83 Prüfungen) prüft, dass die Liste in keinem Fall geschrieben wird und per `UpdateFormField` nur die fünf erlaubten Felder gesetzt werden.
- **Änderung (PVPrognose, Build 185, 30.11.2026, lokal, Dietmars Rückmeldung zur Seite im Assistenten): „Wechselrichterleistung“ als führender Begriff, Beispiel 11,8 kWp an 10 kW.** Das Feld heißt jetzt „Wechselrichterleistung (AC) der Anlage“ (englisch „Inverter power (AC) of the plant“; vorher „AC-/Wechselrichterleistung“), ebenso Statuszeilen, Seite und Zusammenfassung im Assistenten, Hinweise und READMEs. Der Erklärtext nennt statt der AC-Leistung die Wechselrichterleistung und statt „2,1 MWp an 1,8 MW“ das Beispiel einer Hausanlage: „11,8 kWp an einem 10-kW-Wechselrichter“ (am Feld unter der Generatorliste und im Assistenten). Die Eigenschaft `PVF_ACLimit` bleibt unverändert.
- **Änderung (PVPrognose, Build 184, 30.11.2026, lokal, Dietmars Rückfrage zum Assistenten): Generator über Modulanzahl und Modulleistung statt kWp.** Die Seite „Generator“ fragt **Anzahl der Module** und **Leistung eines Moduls in Wp** (Datenblatt/Typenschild; eine Moduldatenbank gibt es nicht) und rechnet die kWp selbst (14 × 255 Wp = 3,57 kWp). Länge und Breite der Module in mm sind **optional** (0 = unbekannt; nur beide zusammen werden übernommen) und füllen die Spalten für die Modulfläche, sodass man sie nicht mehr in der Liste nachtragen muss. Geprüft: Modulleistung 10 … 1000 Wp (fängt kWp statt Wp ab), Anzahl 1 … 10000, Generator höchstens 1000 kWp. Die Zusammenfassung nennt „14 Module à 255 Wp (3.57 kWp)“ und das Maß. Außerdem: „Abbrechen“ im Assistenten ist übersetzt (stand auf Englisch). Prüfstand `assistent.php` (85 Prüfungen) um Berechnung, Maße und Fläche erweitert.
- **Änderung (PVPrognose, Build 183, 30.11.2026, lokal, Dietmars „Weg B bauen“): Assistent Store-konform, Generatorliste nur bei leerer Liste.** Der Assistent schreibt wieder **nur Formularfelder** (`UpdateFormField`), nie Eigenschaften: kein `IPS_SetProperty`, kein `IPS_ApplyChanges` (Review-Regel „Properties gehören dem Nutzer“; der Weg aus Build 181/182 entfällt samt Sicherung und Wiederherstellen-Knopf). Die Generatoren gehen per `UpdateFormField('PVGenerators','values', …)` in die Liste, **aber nur wenn die gespeicherte Liste UND die Anzeige im Formular leer sind** (Ersteinrichtung; die Verschattung hat das an einer leeren Liste am 24.11. erfolgreich getestet). Hat die Liste schon Einträge, bleibt sie unangetastet (so ging die Liste am 30.11. verloren), und die neuen Generatoren stehen als Text in der Meldung zum Eintragen mit „+“; Standort und AC-/Wechselrichterleistung gehen immer in ihre Felder. Die Zusammenfassung sagt vorher, welcher Fall gilt. Prüfstand `assistent.php` (73 Prüfungen) prüft die Fälle (beide leer, gespeichert gefüllt, Anzeige gefüllt, nicht lesbare Anzeige), dass es genau eine Schreibstelle der Liste hinter der Prüfung „leer“ gibt und dass weder `IPS_SetProperty` noch `IPS_ApplyChanges` im Assistenten vorkommen. **Offen am Gerät:** Liste einer leeren Testinstanz per Assistent füllen, „Änderungen übernehmen“, Formular neu öffnen, Liste prüfen.
- **Änderung (PVPrognose, Build 182, 30.11.2026, lokal, Dietmars Wunsch): Standortbestimmung im Assistenten wie in der Verschattung.** Ein schon im Formular eingetragener Standort (nicht der Platzhalter 49,0 / 9,0) hat Vorrang, sonst gilt der Standort der Symcon-Installation (Standortinstanz, Eigenschaft `Location` als JSON), sonst wählt man ihn auf der Karte (`SelectLocation`, nur dann sichtbar). Die Seite zeigt die Quelle (✏️ eigener, 🔗 Symcon-Standort). Vorher las der Assistent die Standortinstanz mit falschen Eigenschaftsnamen (`Latitude`/`Longitude`) und fand deshalb nie einen Standort. **Änderung (PVPrognose): Das Feld heißt jetzt „AC-/Wechselrichterleistung der Anlage“** (englisch „AC (inverter) power of the plant“), ebenso die Statuszeile, die Seite im Assistenten und die Hinweise; die Eigenschaft `PVF_ACLimit` bleibt unverändert. Prüfstände `assistent.php` (77 Prüfungen) und `acbegrenzung.php` angepasst.
- **Neu (PVPrognose, Build 181, 30.11.2026, lokal, noch nicht ausgeliefert): Der Einrichtungsassistent kommt zurück, mit sicherem Schreibweg.** „OK“ schreibt die Generatoren nicht mehr per `UpdateFormField` ins Formular, sondern setzt die Eigenschaften direkt (`IPS_SetProperty` + `IPS_ApplyChanges`, der Weg aus dem Wizard-Beispiel der Symcon-Doku), und zwar nur nach ausdrücklichem „OK“ auf der Zusammenfassung. Sicherheitsnetze: Angehängt wird immer an die **gespeicherte** Liste (nie an die Anzeige im Formular); vorher wird die bisherige Liste im Attribut `PVF_GeneratorsBackup` gesichert (eine leere Liste ersetzt eine gute Sicherung nie); wird die Liste dadurch nicht länger, ändert der Assistent nichts. Neuer Knopf „Letzte Generatorliste wiederherstellen“ (öffentliche Funktion `PVF_RestoreGenerators`, nur sichtbar mit Sicherung, auch ohne Symcon 9.1): holt die Sicherung zurück, die jetzige Liste wird zur neuen Sicherung. Nach dem Speichern muss das Formular ohne Speichern geschlossen und neu geöffnet werden (die Meldung sagt es). Per `UpdateFormField` setzt der Assistent nur noch Name und kWp für den nächsten Generator. Prüfstand `assistent.php` (73 Prüfungen) deckt Anhängen, Sicherung, Sicherheitsnetze, Wiederherstellen und die erlaubten Schreibwege ab. **Erst nach einer Testinstanz am Gerät ausliefern.**
- **WICHTIG (PVPrognose, Build 180, 30.11.2026): Der Einrichtungsassistent ist wieder abgeschaltet.** Auf Dietmars System war nach dem Durchklicken die Generatorliste leer gespeichert (die drei Generatoren waren weg; ich habe sie aus dem Protokoll wiederhergestellt). Der Assistent schrieb die Liste mit `UpdateFormField('PVGenerators', 'values', …)` ins Formular; die Console übernahm sie so nicht, sondern speicherte beim „Änderungen übernehmen“ eine leere Liste. Das darf nie passieren. Der Knopf erscheint nicht mehr (auch nicht unter Symcon 9.1), der Code bleibt hinter `wizardEnabled()` (= `false`) stehen. Wieder einschalten erst, wenn der Weg zur Liste am Gerät mit einer Testinstanz bestätigt ist. Wer Build 177 bis 179 hat und den Assistenten benutzt hat: Generatorliste prüfen.
- **Korrigiert (PVPrognose, Build 179, 30.11.2026, Fund Dietmar am Gerät): „Cannot create property 'index_' on string“ im Assistenten.** Beim „Weiter“ auf der Generatorseite setzte der Assistent die Auswahl der Messvariable und die Auswahl „noch ein Generator?“ per `UpdateFormField` zurück; die Console wirft dabei einen nicht abgefangenen Fehler (TypeError). Jetzt werden per `UpdateFormField` nur noch einfache Felder gesetzt (Name und kWp für den nächsten Generator sowie am Ende Liste, Standort und AC-Leistung). Die Seite „Noch ein Generator?“ entfällt: ein Kontrollkästchen „Danach noch ein Generator“ auf der Generatorseite entscheidet über die Schleife (`nextPage`). Bleibt bei einem weiteren Durchlauf die Messvariable des vorigen Generators gewählt, lehnt die Prüfung sie als doppelt ab, bis sie gewechselt oder geleert wird. Prüfstand `assistent.php` prüft jetzt, dass nur diese Felder per `UpdateFormField` gesetzt werden (58 Prüfungen, inzwischen 73).
- **Korrigiert (PVPrognose, Build 178, 30.11.2026, Fund Dietmar am Gerät): Das optionale Feld „Gemessene Leistung“ im Assistenten sperrte den Weg.** Ohne Auswahl meldete die Console einen Wert, den der Assistent als nicht vorhandene Variable ablehnte („Die gewählte Leistungsvariable gibt es nicht“), und „Weiter“ war blockiert. Jetzt gilt: leer, 0 oder eine Auswahl, die es nicht gibt, zählt als „keine Messung“ und versperrt nie den Weg; auch eine nicht archivierte Variable wird angenommen und nur in der Zusammenfassung angemerkt. Abgelehnt wird allein der Widerspruch, dieselbe Variable bei zwei Generatoren einzutragen. Prüfstand `assistent.php` um die Fälle erweitert (58 Prüfungen, inzwischen 73).
- **Neu (PVPrognose, Build 177, 30.11.2026, Dietmars „Ja, fang mit Etappe A an“): Einrichtungsassistent.** Unter „PV-Generatoren“ öffnet der Knopf „Einrichtungsassistent: Generatoren“ einen Assistenten (PopupButton mit `pages`, **nur ab Symcon 9.1**; mit älterem Symcon bleibt das Formular unverändert, die Mindestversion der Bibliothek bleibt 9.0). Seiten: Standort (Vorgabe aus der Symcon-Standortinstanz, nur lesend, wenn im Formular noch 49,0 / 9,0 steht), Generator (Name, kWp, Neigung, Richtung mit Umrechnung aus Kompass/Solcast, optionale archivierte Leistungsvariable), weiterer Generator (Schleife, „Zurück“ nimmt den letzten wieder heraus), AC-Leistung, Zusammenfassung. Geprüft wird je Seite (Koordinaten, kWp 0…1000, Neigung 0…90°, Winkel, Variable vorhanden/archiviert/noch nicht bei einem anderen Generator eingetragen). „OK“ schreibt **nur in Formularfelder** (`UpdateFormField`): die Generatoren werden an die aktuelle Liste (auch mit ungespeicherten Änderungen, über `$PVGenerators`) angehängt, nichts wird entfernt, Standort und AC-Leistung gehen in ihre Felder; kein `IPS_SetProperty`, kein `ApplyChanges`. Neue öffentliche Funktionen `PVF_Wizard…` (intern für den Assistenten), neues Attribut `PVF_WizardBuffer` (Zwischenspeicher bis „OK“). Offen: Ob die Console die per `UpdateFormField` gesetzte Liste beim „Änderungen übernehmen“ speichert, muss Dietmar am Gerät bestätigen (vom Prüfstand nicht abgedeckt).
- Prüfstand `assistent.php` (lokal, 58 Prüfungen): nur ab 9.1, Verdrahtung aller Seiten und Skripte (Seitenverweise, Funktionen, Parameterzahl, Variablen), Standort-Vorgabe, Seitenprüfungen, Zwischenspeicher mit Zurück, Zusammenfassung, „OK“ schreibt nur Formularfelder und hängt an.
- Etappe B (Marktstammdatenregister) und C (Dachrichtung aus der Verschattung) sind bewusst nicht enthalten.

## 0.30

- **Korrigiert (PVPrognose, Build 176, 30.11.2026, Forum Slummi 29.11.): teilweise gemessene Anlage.** Hat nur ein Teil der Generatoren eine Leistungsvariable, verglich die Prognosegüte die Prognose der ganzen Anlage mit der Messung dieses Teils: Bias und Fehlerquote waren dadurch zu hoch, und die Pegelkorrektur (Residuen-Modus „Band + Pegel“) lernte einen zu kleinen Faktor für die ganze Anlage (im Prüfstand 0,50 bei halb gemessener Anlage, Bias +100 %). Jetzt wird das Soll je Tag mit dem kWp-Anteil der tatsächlich gemessenen Generatoren multipliziert (Näherung: gleiche Ausbeute je kWp; eine geteilte Variable misst alle Zeilen, die sie nennt). Die Zeile „Prognosegüte“ nennt den Anteil („nur 50 % der Anlage (nach kWp) haben eine gemessene Leistung“). Vertrag `PVF_CONTRACT_ACCURACY` 1.3 (additiv): Feld `measuredShare` (0..1, Mittel über die ausgewerteten Tage, 1 = ganze Anlage, `null` = noch keine Auswertung); `bias`/`mape`/`factor` beziehen sich darauf. Die Selbstkalibrierung war nie betroffen (sie rechnet je Generator).
- **Korrigiert (Lastprognose, Build 176): Abzugsliste mit negativen Werten.** Von der Hausverbrauchsvariable wurde `max(0, Haus − Abzug)` gerechnet, ein negativer Abzugswert (umgekehrtes Vorzeichen, Einspeisung, Rauschen um 0) addierte also Last und ließ die gelernte Grundlast zu hoch werden. Jetzt zählen negative Werte als 0, nur positive werden abgezogen; die Beschriftung der Liste sagt es, im ausführlichen Protokoll steht, wie viele Slots betroffen waren. Wer eine Variable mit gewollt negativem Vorzeichen eingetragen hatte (zum Beispiel eine Batterie, die beim Entladen negativ ist und deren Entladung die Hauslast mit decken sollte), sieht ab jetzt keine Wirkung des Negativteils mehr.
- **Änderung (PVPrognose): Warntext im Azimut-Umrechner genauer.** „Das ist Norden“ nur bei der Richtung „Norden“ (ab ±157,5°); zwischen ±135° und ±157,5° (Nordwest/Nordost, zum Beispiel 138° bei Solcast 42°) heißt es „Das ist nahe Norden“ (Hinweis Dietmar 29.11.).
- Prüfstände (lokal): neu `teilmessung.php` (Bias 0 und Faktor 1,00 bei halb gemessener Anlage, volle Messung und geteilte Variable unverändert, zwei von drei Generatoren, ohne Messung; nachweislich rot gegen 0.29: Bias +100 %, Faktor 0,50) und `abzugsliste.php` (negative Werte, nachweislich rot gegen 0.29: 1300 statt 1000 W); `formularzeichen.php` um drei Fälle der Nord-Warnung erweitert.

## 0.29

- **Neu (beide Module, Build 175): optionale Bindung des Schlüssels an die Symcon-Lizenz** (Prüfbaustein `libs/NRGLicense.php` 1.2.0, Dietmars „Ja, prüf beides und bau die Bindung ein“ über die EMS-Sitzung). Ein Schlüssel mit dem Feld `sym` (gekürzter sha256 von `IPS_GetLicensee`, klein geschrieben) gilt nur auf dieser Symcon-Lizenz; auf einer anderen meldet das Formular „Der Lizenzschlüssel gehört zu einer anderen Symcon-Lizenz.“ (Wortlaut von mir, nicht abgenommen). Schlüssel ohne `sym` gelten weiter überall. Prüfstand `lizenz.php` um drei Fälle erweitert (68 Prüfungen).
- **Korrigiert (beide Module, Build 174, 30.11.2026, Fund Dietmar beim Test mit einer Testinstanz über 30 kWp): Das Konfigurationsformular ließ sich bei Anlagen über der Gewerbegrenze nicht laden** („Konnte Konfigurationsform nicht laden“). Der Prüfbaustein durchsucht die Instanzen nach einem Schlüssel und einem früheren Probezeit-Datum. Bei einer Instanz, deren Modul nicht geladen ist, gibt Symcon dabei eine Warnung aus („Modul mit der GUID … nicht gefunden“). Die Warnung stand vor dem Formular-JSON und machte es unlesbar. Betroffen waren nur Anlagen über 30 kWp / 30 kW, bei Anlagen darunter läuft die Suche nicht. Jetzt fängt `licenseInfo()` solche Warnungen für die Dauer der Prüfung ab und stellt den Fehlerbehandler danach wieder her. Prüfstand `lizenz.php` um den Fall erweitert (Instanzen mit nicht geladenem Modul, Formular muss gültiges JSON sein), nachweislich rot ohne den Schutz. Zusätzlich ist `libs/NRGLicense.php` auf Version 1.1.1 (Vorlage des EMS): `IPS_GetInstance`, `IPS_GetModule`, `IPS_GetLibrary` und `IPS_GetConfiguration` laufen dort mit `@` und überspringen unlesbare Instanzen. Der Schutz im Modul bleibt als zweite Absicherung.
- **Neu (beide Module, Build 173, 29.11.2026, Dietmars „Ja, bau 0.29 lokal“): Gewerbegrenze 30 kWp / 30 kW und Lizenzschlüssel** (SUITE.md „Gewerbegrenze 30 kWp / 30 kW und Lizenzschlüssel“, Pilot mit dem EMS). Als gewerblich gilt eine Anlage mit **mehr als 30 kWp PV-Summe oder mehr als 30 kW Wechselrichterleistung** (genau 30,0 ist privat). PVPrognose prüft die Summe der Generator-kWp und `PVF_ACLimit`, die Lastprognose liest die Größe (nur lesend, hinter `function_exists`) aus `PVF_GetGenerators` (neu `acLimitKw`), ersatzweise aus `EMS_GetPlantInfo`; ohne beides keine Prüfung. Ablauf: sofort ein Hinweis oben im Formular, **30 Tage Probezeit**, danach pausiert die Prognose (leere Abrufe mit `licensed = false`, keine Wetter-Abrufe, Variablen 0; die Instanz bleibt bedienbar). Das Datum des ersten Überschreitens (Attribut `LicenseSince`) wird nie zurückgesetzt und über die öffentliche Funktion `PVF_GetLicenseSince`/`LFC_GetLicenseSince` mit den anderen DG65-Modulen abgeglichen, damit auch eine Neuinstallation eines einzelnen Moduls die Probezeit nicht neu startet. Der Schlüssel (Eigenschaft `LicenseKey`, eine Zeile im Panel „Über dieses Modul“) gilt für den ganzen NRG-Stack; ohne eigenen Eintrag wird er (nur lesend) aus einer anderen DG65-Instanz übernommen. Prüfung offline (Ed25519), gemeinsamer Prüfbaustein `libs/NRGLicense.php` (Vorlage vom EMS, unverändert). Ein Fehler in der Prüfung stoppt nie die Prognose.
- **Verträge (additiv):** `PVF_CONTRACT_FORECAST` 1.6 und `LFC_CONTRACT_FORECAST` 1.5 (Feld `licensed`, `false` = pausiert), `PVF_CONTRACT_ENERGYWINDOW` 1.3 und `LFC_CONTRACT_ENERGYWINDOW` 1.4 (`licensed`), `PVF_CONTRACT_GENERATORS` 1.1 (`acLimitKw`, kW, 0 = keine Angabe). Neue öffentliche Funktionen `PVF_GetLicenseSince` und `LFC_GetLicenseSince`. Konsumenten, die `licensed` nicht kennen, sehen eine leere Prognose wie bisher bei fehlenden Daten.
- Prüfstand `lizenz.php` (lokal, 61 Prüfungen mit echter Ed25519-Signatur aus einer Wegwerf-Kopie): Grenze, Probezeit Tag 29/30, Pause in allen Abrufen und im Rebuild ohne Wetterabruf, Datum nie zurückgesetzt und frühestes Datum übernommen, Schlüssel (gültig, verfälscht, falsches Format, falsche Hauptversion, Abo), Schlüssel aus einer anderen Instanz, Fehler in der Prüfung, Formular, Lastprognose mit PVPrognose/EMS/ohne beides, Englisch.
- **Bewusst offen:** die Hinweistexte folgen dem Entwurf der EMS-Sitzung (`NRG-Stack-Lizenz/Hinweistexte-Entwurf.md`, Punkte 1, 2, 4–7; Kontakt dietmar@gureth.eu), der deutsche LICENSE-Vorspann (Punkt 8) ist noch nicht übernommen, `libs/NRGLicense.php` ist Version 1.1.0 mit Dietmars echtem öffentlichen Schlüssel (der Prüfstand tauscht ihn nur in einer Wegwerf-Kopie gegen ein Testpaar), und die Store-Prüfung der Schlüsselsuche in anderen Instanzen (`IPS_GetConfiguration`) ist bei Symcon angefragt. Bis dahin nur lokal, kein Release.

## 0.28

- **Neu (PVPrognose, Build 172, 29.11.2026, Dietmars „Ja, mach erst den Umrechner“): Azimut-Umrechner.** Unter der Generatorliste öffnet der Knopf „Azimut aus anderem Programm umrechnen“ ein Fenster: Zählweise des anderen Programms wählen (Kompass Nord 0°/Ost 90°/Süd 180° wie Home Assistant „Open-Meteo Solar Forecast“; Solcast: Nord 0°, gegen den Uhrzeigersinn, West +90°, Ost −90°, Süd 180°; Süd 0° wie hier), Wert eintragen, „Umrechnen“ nennt den Wert für dieses Modul und die Himmelsrichtung, bei Norden mit Rückfrage. Die öffentliche Funktion `PVF_ConvertAzimuth($id, $quelle, $wert): string` rechnet nur, sie schreibt weder Eigenschaften noch Formularfelder, der Nutzer trägt das Ergebnis selbst ein. Hintergrund: zweimal 180° aus einem Programm mit anderer Zählweise übernommen (Forum 20.11. und 28.11.). Die Zählweise von Solcast stammt aus der Solcast-Wissensdatenbank (Azimut steigt gegen den Uhrzeigersinn, 90° = West), Home Assistant aus der Oberfläche des Programms.
- **Korrigiert (PVPrognose, Build 172, 29.11.2026, Forum Slummi): dieselbe Leistungsvariable in mehreren Generatorzeilen.** Typisch: ein Wechselrichter mit mehreren Ausrichtungen und nur einer Gesamtleistung. Bisher zählte die Variable in `measuredProfile()` und in `evaluateAccuracy()` für jede Zeile (im Test 2000 statt 1000 W), und `calibrate()` verglich die Gesamtmessung mit der Modellleistung nur einer Zeile (zu hoher Faktor). Jetzt zählt sie einmal (`array_unique` bzw. `$seen`), `calibrate()` überspringt Zeilen mit gemeinsamer Variable ohne Wetterabruf (`sharedPowerVars()`), und die Archiv-Statuszeile warnt mit den Zeilennamen und dem Rat, die Variable nur in einer Zeile einzutragen und dort „Kalibrieren“ auszuschalten. Prüfstand `messvariablen.php` (lokal, 13 Prüfungen). **Bekannt, nicht geändert:** Sind nicht alle Wechselrichter gemessen, vergleicht die Prognosegüte die Gesamtprognose mit der Summe der gemessenen Variablen; der Bias fällt dann zu hoch aus und die Pegelkorrektur würde das lernen.
- **Neu (PVPrognose, Build 172, 29.11.2026, Dietmars „Mach weiter“): AC-Leistung der Anlage (Eigenschaft `PVF_ACLimit`, kW, Standard 0 = aus).** Anlass: bluecontrol (Forum 28.11.), 2,1 MWp DC an 1,8 MW AC; Home Assistant hat dafür „Inverter capacity“, wir hatten nur den Deckel 1,1 × kWp. Ist die Grenze gesetzt, wird die **Summe aller Generatoren** je Stunde und je Vorhersagetag (p10/p50/p90) in `buildModel()` auf die Grenze gekappt (Reihenfolge p10 ≤ p50 ≤ p90 bleibt), und `applyPeakCap()` nimmt nach der Pegel-/Bandkorrektur den kleineren aus 1,1 × kWp und AC-Grenze. **Selbstkalibrierung:** Tage, an denen die modellierte Leistung eines Generators 97 % seines Anteils an der Grenze (Grenze × kWp/Σ kWp) erreicht, zählen in `calibrate()` nicht, denn die Messung ist dort vom Wechselrichter begrenzt und würde als „Modell zu hoch“ gelernt (im Prüfstand: ohne die Regel Faktor 0,5 statt 0,8). Statuszeile `ConnStatusACLimit` (✅ wirkt mit Verhältnis DC/AC, ℹ️ wirkt nie, ⚠️ unter einem Fünftel der DC-Leistung = vermutlich W statt kW; ohne Grenze ausgeblendet), Erklärung als `PVF_ACLimitHint`. Verträge unverändert, Standard 0: an bestehenden Installationen ändert sich nichts. Bewusste Näherung: Das Klippen innerhalb einer Stunde bleibt unberücksichtigt (Stundenmittel). Prüfstand `acbegrenzung.php` (lokal, 30 Prüfungen).
- **Neu (PVPrognose, Build 172, 29.11.2026): Anlagen-Prüfung mit PVGIS.** Der Knopf „Anlage mit PVGIS prüfen“ unter der Generatorliste (öffentliche Funktion `PVF_CheckPlant($id): string`) fragt für jeden gespeicherten Generator mit kWp (höchstens sechs) den PVGIS-Dienst der EU-Kommission (`re.jrc.ec.europa.eu/api/v5_3/PVcalc`, feste Aufständerung, 14 % Verluste, mit PVGIS-Horizont) zweimal ab: mit der eigenen Neigung/dem eigenen Azimut und mit der besten Ausrichtung am Standort (`optimalangles=1`). Das Ergebnis nennt je Generator den Jahresertrag eines typischen Jahres, die beste Ausrichtung und den Anteil der eigenen daran, warnt unter 80 % (typisch: Azimut 180° aus einem anderen Programm) und die Summe. Ist für alle Generatoren eine archivierte Leistungsvariable da, wird zusätzlich der gemessene Ertrag der letzten 365 Tage (Tagesmittel × 24 h, mindestens 300 Tage mit Werten) mit dem PVGIS-Wert verglichen. **Nur auf Knopfdruck**, kein Timer, kein Hintergrundabruf; gesendet werden Standort, Leistung, Neigung und Azimut, das steht im Formular und im Ergebnis. Reine Auskunft: schreibt weder Eigenschaften noch Variablen, die Prognose bleibt unberührt. Prüfstand `anlagenpruefung.php` (lokal, gestelltes HTTP, 34 Prüfungen); das Antwortformat von PVGIS (eigene Ausrichtung und `optimalangles`) wurde zusätzlich gegen den echten Dienst mit einer neutralen Koordinate geprüft.
- Die Himmelsrichtung für Statuszeile und Umrechner kommt aus einer gemeinsamen Funktion `azimuthDirection()`. Verträge, Eigenschaften und Idents unverändert.
- Prüfstand `formularzeichen.php` (lokal) um 27 Prüfungen zum Umrechner erweitert: Kompass, Solcast, wie hier, Bereichsumbruch (360° = 0°, −90° = 270°), Nachkommastellen, Norden mit und ohne Rückfrage (auch Südhalbkugel), unsinnige Winkel, „schreibt nichts“, Knopf und Feldnamen.

## 0.27

- **Neu (PVPrognose, Build 171, 28.11.2026, Dietmars „Ja, push Prognose 0.27“): Azimut-Zeile unter der Generatorliste.** Die Zeile `ConnStatusAzimuth` nennt die kWp-gewichtete Ausrichtung („zeigen nach Südwesten, etwa 30°“) samt Zählweise und warnt, wenn die Generatoren überwiegend nach Norden zeigen (gewichteter Kosinus unter −0,707, also etwa über ±135°, nur auf der Nordhalbkugel): „Meinst du Süden?“. Anlass: zweimal 180° aus einem Programm übernommen, in dem 180° Süd heißt (Forum Roberto 20.11., bluecontrol 28.11.), die Anlage zeigt dann für das Modul nach Norden und die Prognose fällt auf einen Bruchteil. Gemittelt wird über Einheitsvektoren, damit −170° und +170° nicht zu 0° werden. Rein anzeigend, die Rechnung bleibt unberührt.
- **Änderung (PVPrognose): Auswahl „Unsicherheitsband bilden aus“ breiter und kürzer** (`width` 460px; Einträge „Prognosefehler: nur Band“ und „Prognosefehler: Band + Pegel“ statt der langen Fassung, Forum Roberto 25.11.). Die Wirkung ist unverändert; Lernhinweis und Erklärungstext nennen die neuen Namen.
- **Änderung (PVPrognose): Breiten- und Längengrad nehmen 6 Nachkommastellen** (vorher 4, Forum bluecontrol 28.11.). Für die Wetterdaten reichen 4, die Position wird aber nicht mehr abgeschnitten.
- **Änderung (beide Module): Eingabefelder höchstens 40 Zeichen** (SUITE.md „Einheitliche Formular-Optik“, 17.11.2026). 7 Felder in PVPrognose und 16 in Lastprognose bekamen eine kurze Beschriftung (Englisch und Deutsch); der bisherige lange Text steht als `<Feld>Hint`-Zeile direkt unter dem Feld. Dazu eine kürzere deutsche Beschriftung für den Hauptschalter der Selbstkalibrierung. Keine Eigenschaft wurde umbenannt, kein Wert geht verloren.
- **Änderung (beide Module): lesbarer Typ im Objektbaum** (SUITE.md „Typ-Spalte“, 24.11.2026): `locale.json` übersetzt `PVPrognose` als „NRG-Stack PV-Prognose“ und `Lastprognose` als „NRG-Stack Lastprognose“. `module.json name` bleibt unverändert.
- Prüfstand `formularzeichen.php` (lokal): Beschriftungen ≤ 40 Zeichen im fertigen Formular in beiden Sprachen, `…Hint`-Zeilen direkt hinter ihrem Feld, Auswahl und Koordinaten, Typ-Spalte, Azimut-Zeile in 12 Fällen. `zweisprachig.php` kennt die Modulnamen aus `module.json`; `lernhinweis.php` erwartet die neuen Namen.
- **Bewusst nicht enthalten:** die Eingabegrenze 1000 kWp je Generatorzeile bleibt, ein Lizenzhinweis oder eine AC-Begrenzung (Wechselrichter-/Netzleistung) sind nicht Teil dieses Releases.

## 0.26

- **Änderung (Build 170, 20.11.2026): Die Anleitung liegt in der Repo-Wurzel statt in `docs/`** (SUITE.md 5g: die Store-Prüfung behandelt jeden Ordner in der Wurzel ohne `module.json` als Modul-Kandidaten). Nur verschoben, kein Code geändert.
- **Neu (Lastprognose + PVPrognose, Build 169, 20.11.2026, Auftrag Dietmar über die EMS-Sitzung, SUITE.md Fremdanbindung Regel 5b): Prognoseverträge beschreiben sich selbst.** `PVF_GetForecast`, `PVF_GetSnapshot`, `PVF_GetIntradaySnapshot`, `PVF_GetEnergyWindow` und `LFC_GetForecast`, `LFC_GetSnapshot`, `LFC_GetEnergyWindow` tragen additiv `contractType` = `forecast` und `kind` = `pv` (PVF) bzw. `load` (LFC), damit das EMS Prognosen auch fremder Module allgemein finden kann. Versionen (Minor, kein Bruch): `PVF_CONTRACT_FORECAST` 1.4 → 1.5, `PVF_CONTRACT_ENERGYWINDOW` 1.1 → 1.2, `LFC_CONTRACT_FORECAST` 1.3 → 1.4, `LFC_CONTRACT_ENERGYWINDOW` 1.2 → 1.3. Die Felder werden beim LESEN aufgelegt (`stampContract()`), nicht im Zwischenspeicher: auch vor dem Update berechnete Prognosen und Snapshots tragen sie sofort, `contractVersion` nennt immer den aktuellen Stand. Alle bisherigen Felder bleiben unverändert, leere Antworten (`[]` ohne Snapshot) bleiben leer. `GetGenerators`, `GetTemperatureForecast` und `GetAccuracy` tragen keinen Typ. `failsafeSec` entfällt: Prognosen werden nur gelesen. Neu: `EIGENES_PROGNOSE_MODUL.md` (+ `.en.md`), eine kurze Anleitung, was ein fremdes Prognosemodul liefern muss (`<PRÄFIX>_GetForecast($id, $offset)`, Pflichtfelder, Einheit W, Zeitraster nach Wanduhr, `resolution` maßgeblich, `generated` älter als 6 h gilt als veraltet). Neuer Prüfstand `fremdanbindung.php`. Migrationsvergleich ohne Bruch, keine neue Property. `date` in `library.json` steht jetzt auf der Unixzeit des Releases.

## 0.25

- **Neu (Lastprognose, Build 168, 15.11.2026, Auftrag Dietmar nach Befund der EMS-Sitzung auf Dietmars Privat-Instanz): Pegel-Nachführung der Wärmepumpe/Klima.** Anlass: Die Nachtlast lag in der Prognose weit unter der Messung (morgen Ø ~750 W gegen gemessen 0,9–2,5 kW in den fünf Nächten davor, Tagesbilanz heute 41,8 gegen 49,8 kWh). Rückblick-Test auf dem Archiv der Privat-Instanz (nur gelesen, 21 Tage, kausal, Heizung #24818): Das Temperaturmodell (kWh = a + b·Heizgrad, Mittel) lag über die letzten 7 Tage im Mittel 32 % zu niedrig, unabhängig davon, ob nur die Heizsaison, nur die letzten 30/60 Tage oder zusätzlich die Tagestiefsttemperatur einging (Verhältnis Ist/Modell 1,33–2,0); die ursprüngliche Vermutung, die Tagesform nach Mittel/Min/Max zu wählen, brachte nur wenig (Fehler im Nachtanteil 0,066 → ~0,05, realer Nachtanteil ~0,24). Neu: Die Tages-kWh jedes Geräts wird mit einem Pegelfaktor multipliziert = Median von Ist/Regression der jüngsten Tage (höchstens 3, nicht älter als 7 Tage, nur Tage mit mindestens 2 kWh erwartetem Verbrauch, mindestens 2 nötig), begrenzt auf ×0,7 … ×1,6; derselbe Faktor für alle Vorhersagetage (kein Abklingen). Im selben Test sank der Fehler der Tagesmenge von 22 % auf 15 %, der Bias der letzten 7 Tage von −32 % auf −9 %. Neuer Schalter `LFC_WPLevel` („Pegel der Geräte an die letzten Tage anpassen“, **Standard an**, auch für bestehende Instanzen); Statuszeile „📈 Pegel der Geräte an die letzten Tage angepasst (×1,49)“, nur bei Abweichung ab 2 %. Vertrag unverändert: `kwhWp`, `wp` und die Profile enthalten den Faktor einfach, keine neuen Felder (`LFC_CONTRACT_FORECAST` bleibt 1.3). Grenzen: Der Faktor hängt der Wetterlage ein paar Tage hinterher und kann nach dem Ende einer Kälteperiode kurz überschießen; belegt ist er bisher nur an einer Anlage. Die Tagesform (wpShape) bleibt nach dem Tagesmittel der Temperatur; eine Auswahl nach Tagesgang ist nicht gebaut. Neuer Block im Prüfstand `waermepumpe.php` (Faktor 1, ×1,5, Obergrenze, Untergrenze, einzelner Ausreißer, zwei von drei Tagen, Schalter aus, Statuszeile, Übermorgen). Migrationsvergleich ohne Bruch, neue Property mit Standard.

## 0.24

- **Neu (PVPrognose, Build 167, 10.11.2026, Auftrag Dietmar, Abstimmung mit der FrigateHub-Sitzung): Schnee auf den Modulen, Vertrag `PVF_CONTRACT_FORECAST` 1.3 → 1.4.** `PVF_GetForecast($id, 0)` (nur heute) trägt jetzt additiv `moduleCover` `{level 0|1|2, since, confidence, source, calibrated, applied, clearedAt?, kwhWithoutCover?}`, wenn FrigateHub (`FRIGS_GetObservations`, Beobachtung `snow_pv`) eine gültige Bedeckung der Module meldet; Folgetage und `GetSnapshot` unverändert. Gültig heißt: Vertrag `observation` Major 1, `validUntil` nicht abgelaufen, letzte Prüfung höchstens 2 Stunden her, Wert 0..2; sonst gilt die Beobachtung als unbekannt und es ändert sich nichts. Neuer Schalter `PVF_SnowAdjust` („Schnee auf den Modulen berücksichtigen“, **Standard aus**): bei „bedeckt“ (2) und Sicherheit ≥ 0,7 werden die Slots ab jetzt (inkl. des laufenden) in p10/p50/p90/mean auf 0 gesetzt und `kwh` neu berechnet (`applied` = true, `kwhWithoutCover` = Wert ohne Korrektur); „teilweise“ hat keinen festen Faktor. Die Korrektur wird beim Lesen aufgelegt (`GetForecast` ruft intern `forecastBase()`), nicht im Zwischenspeicher `PVF_Today` und nicht im Snapshot — Prognosegüte, Residuen und Selbstkalibrierung lernen so nie aus einer Schneekorrektur, und „wieder frei“ wirkt sofort. `GetEnergyWindow` enthält sie, weil es `GetForecast` nutzt. Mehrere FrigateHub-Server: die höhere Bedeckung zählt. Neue Statuszeile `ConnStatusSnow` im Formular, Aufruf hinter `function_exists('FRIGS_GetObservations')`. Schneetage im Training schließt das EMS über seine Sondereffekte aus (`affects` ∋ `pv`), dafür baut die PVPrognose nichts. FrigateHub liefert `FRIGS_GetObservations` erst mit seinem Beobachtungs-Vertrag; bis dahin ist die Kopplung ohne Wirkung. Neuer Prüfstand `modulabdeckung.php`, `formularstatus.php` um die Zeile erweitert. Idents, bestehende Felder und Funktionen unverändert (Migrationsvergleich ohne Bruch).

## 0.23

- **Änderung (PVPrognose + Lastprognose, Build 166, 08.11.2026): Berichtigung zu Build 165, nur Text.** CHANGELOG-Eintrag und Code-Kommentar zu Build 165 behaupteten, ein Sprachwechsel wirke sofort; das ist nicht belegt (siehe dort). Der Satz ist auch aus den Store-Texten entfernt. Keine Funktionsänderung.
- **Fix (PVPrognose + Lastprognose, Build 165, 08.11.2026, Live-Ansicht auf Dietmars Privat-Instanz): Übersetzungs-Merkliste je Sprache.** Die Merkliste der Übersetzungen (Stolperstein 24) hielt jeden Text einmal je Prozess und damit in der Sprache des ersten Aufrufs. Jetzt gilt sie je Sprache (`IPS_GetOption('Locale')` als Schlüssel, hinter `function_exists`), damit kein Text in der Sprache eines früheren Aufrufs hängen bleibt. **Berichtigung (Build 166):** Der Eintrag behauptete zuerst, ein Sprachwechsel wirke dadurch sofort. Der Live-Test auf Privat hat das nicht bestätigt: `IPS_SetOption('Locale', 'en')` ändert `IPS_GetOption`, `Translate()` im Modul lieferte aber weiter Deutsch (vermutlich hält Symcon die Sprache seit dem Start fest). Ein Sprachwechsel wirkt vermutlich erst nach einem Neustart; die Prüfung in der Konsole steht aus. Sonst unverändert.
- **Neu (PVPrognose Build 163, Lastprognose Build 164, 08.11.2026, Auftrag Dietmar, SUITE.md Punkt 9): beide Module zweisprachig Deutsch/Englisch.** Formular, Statuszeilen, Meldungen, Hinweise, Log-Texte, die Namen neu angelegter Variablen und die „Neu“-Liste folgen der Symcon-Sprache. Die Quelltexte sind jetzt Englisch (`form.json` und Code), die deutsche Fassung steht in der neuen `PVPrognose/locale.json` (266 Texte); das Formular übersetzt die Konsole selbst, nur Texte mit eingesetzten Werten, Meldungen und Variablennamen laufen über `$this->t()` (Merkliste: jeder Text fragt `Translate()` höchstens einmal je Prozess, Stolperstein 24). Aus Aufzählungen und Satzteilen wurden ganze Sätze mit Platzhaltern (Einzahl/Mehrzahl als eigene Texte). Das Dokumentations-Panel wird über den Namen `PanelDokumentation` gefunden statt über seine Überschrift (Logik nie an Anzeigetexten). Bestehende Variablen behalten ihre Namen (Symcon vergibt Namen nur bei der Anlage); Idents, Properties, Funktionen und Vertrags-JSON bleiben unverändert (Migrationsvergleich ohne Bruch). Neu: `PVPrognose/README.en.md`. Der „Neu“-Banner erscheint einmal erneut. Die Lastprognose ist genauso umgestellt (`Lastprognose/locale.json`, 294 Texte; Zahlen in Statuszeilen mit dem Dezimalzeichen der Sprache). Neu: `README.en.md` je Modul und im Hauptordner, die deutschen READMEs verweisen darauf. Prüfstand `zweisprachig.php` (jeder Text im Code steht in `locale.json`, Quelle ist Englisch, Platzhalter gleich, kein „IP-Symcon“), die übrigen Prüfstände nutzen eine Übersetzer-Attrappe (`_de.php`).
- **Änderung (PVPrognose, Build 163): Benutzerkennung der Wetter-Abrufe** heißt jetzt „Symcon PVForecast“ statt „IP-Symcon PVForecast“.

## 0.22

- **Entfernt (Energiebilanz, Build 162, Entscheidung Dietmar): Die Kachel „Energiebilanz“ (Modul `Energiebilanz`, Präfix `EFTILE`, GUID `{481CBE19-C8D9-4B72-B13F-0D249006B709}`) ist aus der Bibliothek entfernt.** Nachfolger ist die Prognose-Kachel im NRG-Dashboard (`NRGDashboardForecast`, Bibliothek „NRG-Stack Dashboard“ im Symcon-Store), die dieselbe Darstellung bietet (zuletzt Tagesbalken, Build 155). Wer die Energiebilanz nutzt: Instanz löschen, die Dashboard-Kachel neu anlegen und die Einstellungen dort einmal neu setzen (sie werden nicht übernommen). `PVPrognose` und `Lastprognose` bleiben unverändert; der Datenzugriff `EFTILE_GetDaysData` entfällt mit dem Modul (kein Aufrufer in NRGDashboard oder EMS). README, Modultexte und Hinweise angepasst. Keine Änderung an PVPrognose/Lastprognose außer den Verweistexten.
- **Neu (PVPrognose, Build 161, 08.11.2026, Forum lungo #137): Hinweis, wenn die Prognose deutlich daneben liegt und nichts lernt.** Bei lungo lag die PV-Prognose im Schnitt 73 % über der Messung (Prognosegüte „12 Tage: Bias +73,1 %“), weil Selbstkalibrierung und Pegelkorrektur standardmäßig aus sind und die Einstrahlung des Wetterdienstes keine Verschattung (Wald, flache Wintersonne) kennt. Neu: Ab 7 ausgewerteten Tagen und einer mittleren Abweichung ab 30 % steht in der Statuszeile und in der Prognosegüte ein 💡-Hinweis, was einzuschalten ist („Selbstkalibrierung einschalten“ nur bei Open-Meteo, „Unsicherheitsband auf Band + Pegelkorrektur stellen“). Kein Hinweis, wenn beides schon läuft; Standardwerte und Berechnung unverändert. Neuer Prüfstand `lernhinweis.php`.
- **Neu (Lastprognose + PVPrognose, Build 160, 29.10.2026, Auftrag Dietmar über EMS-Sitzung, SUITE.md 3a): „Formular: Aufbau“ selbst wählen.** Neues, eingeklapptes Panel „🪟 Formular: Aufbau“ nach den Fachpanels und vor dem Forum-Hinweis. Je Fachpanel wählt man „Aufgeklappt“, „Zugeklappt“ oder „🙈 Ausgeblendet“ und eine Position von 1 bis 99; kein Haken heißt Standard (wie bisher), bei Widerspruch gilt ausgeblendet vor zugeklappt vor aufgeklappt, bei gleicher Position die Standardreihenfolge. Hintergrund: Symcon merkt sich das Auf- und Zuklappen nicht selbst. Ausgeblendet ist `visible: false`, das Panel bleibt im Formular, seine Einstellungen bleiben erhalten und wirken weiter; die Caption nennt die Zahl ausgeblendeter Bereiche. Wozu, Neu und Dokumentation stehen fest oben, Forum-Hinweis und „Über dieses Modul“ fest unten. Knopf „↩️ Auf Standard zurücksetzen“ (`LFC_ResetFormLayout()`, `PVF_ResetFormLayout()`, nur im offenen Formular, gespeichert wird erst mit „Übernehmen“). Neue Property `FormLayout` (String, Standard `[]`, Liste `{Key, Panel, Opened, Closed, Hidden, Pos}`, unbekannte oder fehlende Schlüssel fallen auf Standard zurück, neue Panels erscheinen also automatisch); die Fachpanels tragen dafür stabile Namen in `form.json`. Keine Änderung an Verträgen, Idents oder bestehenden Einstellungen. Neu-Eintrag im „Neu“-Panel beider Module. Prüfstand `formularaufbau.php`.

## 0.21.1

- **Fix (Lastprognose, Build 159, 08.11.2026, Forum baraka #135): Formular ließ sich nicht laden, wenn Instanzen ohne geladenes Modul vorhanden sind.** Die Suche nach MeterHub-Hausverbrauch und Wallbox-Hubs geht über alle Instanzen und fragt je Instanz das Modul ab (`IPS_GetModule`). Gehört eine Instanz zu einem Modul, das nicht (mehr) geladen ist, meldet Symcon dabei eine Warnung („Modul mit der GUID … nicht gefunden“), und die Konsole schreibt sie in die Ausgabe von `GetConfigurationForm()`: „Konnte Konfigurationsform nicht laden“ (bei baraka 37 Warnungen, Zeile 1816). Betroffen waren Anlagen mit MeterHub, ChargerHub oder OCPPHub und gleichzeitig verwaisten Instanzen, das Formular der Lastprognose ließ sich dann nicht öffnen. Neu: die Abfrage ist mit `@` abgesichert (wie in MeterHub und InverterHub); Instanzen ohne Modul werden übersprungen. Prüfstand `modulfehlt.php` (Attrappe wirft bei unbekannter GUID eine Warnung, ohne Fix rot).

## 0.21 (Stable)

Erste Freigabe der Bibliothek im **Stable-Kanal**. Sie enthält alles, was unten seit 0.20-beta verzeichnet ist, die Zählung der Builds läuft weiter. Die Energiebilanz-Kachel ist ab Build 161 entfernt, ihr Nachfolger ist die Prognose-Kachel im NRG-Dashboard.

- **Änderung (alle drei Module, Build 158, 27.10.2026, Auftrag Dietmar): Version 0.21 ohne Beta-Kürzel für den Stable-Kanal.** Nur `library.json` (Version, Build, Datum), README-Abzeichen und diese Überschrift; keine Code-Änderung.
- **Änderung (Energiebilanz, Build 157, 25.10.2026, Forum Ghostraider #125): Hinweis nennt den Namen, unter dem man die Dashboard-Kachel findet.** Der Abkündigungshinweis sprach vom Modul „NRGDashboardForecast“; im Dialog „Instanz hinzufügen" heißt sie aber „NRG-Stack Energieprognose“ (Zweitname „PV-/Lastprognose“), eine Suche nach dem Modulnamen findet nichts. Einblender, Formularhinweis, Neu-Banner und README nennen jetzt den sichtbaren Namen und den Suchbegriff „Energieprognose“. Hinweisversion unverändert.
- **Fix (Lastprognose, Build 156, 24.10.2026, Forum somm #119): unplausibles Gerät (Zählerstand statt Leistung) gefährdet nicht mehr die ganze Prognose.** Seit Build 152 fließt der Wärmepumpen-/Klima-Anteil in die Prognose ein. Bei somm lieferte die Geräte-Variable einen Dauerwert um 31 200 (offenbar ein Zählerstand in kWh, vom Modul als Watt gelesen, 31,2 kW x 24 h = 749 kWh/Tag): Erwartung heute 776 kWh statt rund 27 kWh, Anzeige „Verbrauch“ bis 91 kW. Ursache liegt in der Konfiguration, die Wirkung aber in unserem Modul. Neu: Das Gerät wird verworfen, wenn sein typischer Tagesverbrauch (Median über die Lookback-Tiefe) das Dreifache des größten Tagesverbrauchs der Hauptverbrauchsvariable übersteigt (ein tägliches Archiv-Aggregat, `maxDayKwh()`). Ein verworfenes Gerät wird weder prognostiziert (`LFC_WPkWh*` bleiben leer) noch von der Grundlast abgezogen, die Prognose bleibt wie ohne Gerät; ein zweites, gutes Gerät bleibt drin. Der Rebuild-Status nennt Variable, typischen Tageswert und Ursache („Zählerstand (kWh) statt Leistung (W) oder falsche Einheit?“). Formularhinweis: die Variable muss die Leistung liefern, keinen Zählerstand. Prüfstand `waermepumpe.php` um den Zählerstand-Fall erweitert (reproduziert die 749 kWh); Test des Energiefensters nutzt einen Tag mit genau 24 Stunden (am 25.10. hat der Tag 25).
- **Änderung (Energiebilanz, Build 155, 23.10.2026, Auftrag Dietmar): Abkündigungshinweis deutlicher, Kachel wird in der kommenden Woche entfernt.** Der Einblender in der Kachel (Build 149) sagt jetzt „Achtung: Diese Kachel wird in der kommenden Woche (ab 26.10.2026) abgekündigt und dann entfernt. Bitte wechsle auf die Prognose-Kachel im NRG-Dashboard …“; ebenso Formularhinweis, Doku-Panel, Neu-Banner und README. Ausblendbar wie bisher mit „Verstanden“ (je Instanz und Hinweisversion im Browser); Hinweisversion 2 → 3, damit auch wer den früheren Hinweis weggeklickt hat, den neuen sieht. Keine Funktionsänderung.
- **Neu (Energiebilanz, Build 155, 23.10.2026, Forum hfichtinger #94, Auftrag Dietmar): Darstellung „Tagesbalken“.** Dritte Auswahl der Einstellung „Darstellung“ (Variable `ChartView`, Wert 2, im WebFront umschaltbar): ein Balken je Tag mit der Tagesenergie in kWh, PV und Verbrauch nebeneinander, Wert über dem Balken, Y-Achse in kWh. Hell = Soll, voller Balken darin = Ist (heute bis jetzt, gestern ganzer Tag), Ist-Zeile unter dem Tag; die Legende blendet PV/Verbrauch per Klick aus. Reines HTML/CSS ohne Diagramm-Bibliothek (beide Engines unberührt, kein Laden aus dem Netz), Tagesstreifen und Anlagenlinie entfallen in dieser Ansicht, die Y-Achse folgt „Y-Achse manuell“, Gitter dem Schalter „Gitter“. Payload `view` = `days`. Bestehende Instanzen bleiben auf „Kurve“. Das Profil `EFTILE.View` bekommt die Zuordnung 2. Die Dashboard-Kachel spiegelt die Ansicht.
- **Änderung (alle drei Module, Build 154, 23.10.2026, Auftrag Dietmar nach Hinweis der EMS-Sitzung): `library.json` angeglichen.** `compatibility.version` von 7.0 auf 9.0 (wie die übrigen Verbundmodule; die READMEs nennen jetzt IP-Symcon ab 9.0) und `date` auf den Zeitpunkt des Builds (stand seit 21.09. auf demselben Wert, nur der Build wurde erhöht). Keine Code-Änderung. Die Store-Meldung „nicht auf aktuellem Stand“ kommt vom Standardzweig `main` (steht auf v0.19.1), nicht von diesen Feldern.
- **Änderung (PVPrognose + Lastprognose, Build 153, 20.10.2026, Forum cbeham): Prognosegüte nennt im Leer-Fall den Grund.** Nach Wochen stand weiter „Noch keine auswertbaren Tage (Snapshots sammeln sich seit v0.14)“, obwohl die Snapshots längst vorlagen (sie entstehen bei jeder Neuberechnung für heute und morgen) und nur die Messwerte fehlten. Jetzt: ohne Snapshots „es liegen noch keine Snapshots vor …“; mit Snapshots „N Snapshot-Tag(e) vorhanden, davon X ohne Messwerte im Archiv (Leistungsvariable/Hausverbrauch archiviert und mit Werten?), Y mit gemessener Erzeugung/gemessenem Verbrauch unter 0,5 kWh“; die bisherigen Zusätze (Sondereffekt, Archivstörung) bleiben. Nur Text, Auswertung und Verträge unverändert. Prüfstand `prognosegute.php`, `waermepumpe.php` erweitert.
- **Neu (Lastprognose + PVPrognose, Build 152, 20.10.2026, Auftrag Dietmar über EMS-Sitzung): Wärmepumpe/Klima in der Prognose und Temperaturvorhersage aus der PVPrognose.** Messung auf Dietmars Haus (19.10., 11,3 °C): Hausverbrauch 22,6 kWh, Prognose 9,8 kWh. Ursache: `LFC_GetForecast` enthielt nur die Grundlast (Gesamt minus Abzugsliste); das vorhandene Geräte-Modell (Regression kWh = a + b·Heizgrad, `LFC_WPkWh*`) lief getrennt daneben und floss nicht in p10/p50/p90/mean/kwh ein. Neu: (1) **Geräteanteil eingerechnet** (Schalter `LFC_WPInForecast`, Standard an, nur mit konfigurierten Geräten; ohne Geräte oder bei ausgeschaltetem Schalter wie bisher): Gesamt = Grundlast + Geräte; Tages-kWh aus der Regression, Tagesprofil aus den 7 Tagen mit der ähnlichsten Tagesmitteltemperatur (auf Summe 1 normiert), Band aus der Streuung der Regression (Verhältnis Ist/Regression an Tagen ab 2 kWh, Quantile 10/50/90, begrenzt auf 0,3…3; Summe der Teilbänder, konservativ). Die Geräte werden beim Lernen der Grundlast immer abgezogen, auch wenn sie nicht in der Abzugsliste stehen (sonst steckten sie doppelt in der Prognose). (2) **Vertrag LFC 1.3, nur additiv:** `wpIncluded` (immer), und bei wpIncluded=true `kwhBase`, `kwhWp`, `base` (Grundlast, Ø-W je Slot), `wp` (Geräteanteil, Ø-W je Slot); p10/p50/p90/mean/kwh sind dann das Gesamt. `GetEnergyWindow` (1.2, additiv) rechnet den Geräteanteil im Fenster mit, zusätzlich `wpIncluded` und `kwhWp`. (3) **Prognosegüte** vergleicht passend zum Snapshot: `target=total` gegen den Gesamtverbrauch (Abzugsliste ohne die Geräte), `base` gegen die Grundlast, Snapshots ohne Angabe (vor Build 152) wie früher; die Residuen-Korrektur (Band/Pegel) gilt weiter nur der Grundlast (Basis `baseP50` im Snapshot). (4) **Temperaturvorhersage:** neu `PVF_GetTemperatureForecast($id, $offset)` (Vertrag `PVF_CONTRACT_TEMPERATURE` 1.0: Tagesmittel/Min/Max, Open-Meteo `temperature_2m` an den Koordinaten der Instanz, unabhängig von der PV-Quelle, 3 h zwischengespeichert, bei Ausfall bis 12 h alter Stand); die Lastprognose nimmt sie im Modus „Auto“ als zweite Quelle nach OpenWeatherData und vor dem saisonalen Normal (hinter `function_exists`, Vertrags-Major wird geprüft), Statuszeile nennt die Quelle. (5) Das Geräte-Archiv wird je Rebuild nur noch einmal gelesen (vorher je Gerät und Tag fünfmal). Rückrechnungstest auf Dietmars Winterdaten (364 Tage, ohne den geprüften Tag gerechnet, mit gemessener Temperatur): mittlerer Betragsfehler der Tages-kWh 2,85 kWh (Heizperiode 3,35), Temperaturklassen 2,60, Heizen+Kühlen-V-Kurve 2,63 — die Regression reicht, der Rest ist Tagesstreuung. Neuer Hinweis im Rebuild-Status (🌡️ inkl. Wärmepumpe/Klima bzw. ⚠️ zu wenig Daten). Prüfstände `waermepumpe.php`, `temperaturvorhersage.php`; `istlinie.php` nachts vor 05:00 nicht mehr rot (Testfehler, Prüfstunde in der Zukunft).
- **Neu (PVPrognose, Build 151, 19.10.2026, Forum power1625): „Vorzeichen umkehren“ je Generator.** Manche Wechselrichter und Zähler melden die Erzeugung negativ und nachts einen kleinen positiven Standby-Bezug. Bisher las die Selbstkalibrierung dann einen negativen Ertrag und drückte den Korrekturfaktor auf die untere Grenze 0,4 (im Prüfstand `vorzeichen.php` nachvollzogen), die Prognosegüte rechnete mit falschem Ist, und die automatische Einheiten-Erkennung sah nur den kleinen Standby-Wert als Tagesmaximum. Neu: Spalte „Vorzeichen umkehren“ in der Generatorliste (Standard aus, bestehende Konfigurationen unverändert); eingeschaltet wird die Leistung als `max(0, −Wert)` gelesen (negative Erzeugung = Ertrag, positiver Standby-Bezug = 0), in `measuredKwh` (Kalibrierung, Prognosegüte) und `measuredProfile` (Residuen/Tagesgang). Die Einheiten-Erkennung nimmt jetzt den Betrag des Extremwerts (Tagesmaximum oder -minimum), unabhängig vom Schalter. Neue Statuszeile „Vorzeichen“ unter „Selbstkalibrierung“: ⚠️, wenn eine nicht umgekehrte Variable überwiegend negativ ist (mit Hinweis „einschalten“) oder eine umgekehrte überwiegend positiv (sonst zählt die Erzeugung als 0), ✏️ bei eigener Umkehr, ✅ sonst; kein automatisches Umstellen. Hilfe-Popup „Wann „Vorzeichen umkehren“ einschalten?“. Neu-Banner (PVPrognose). Nicht enthalten: die Ist-Linie der Energiebilanz-/Dashboard-Kachel (ein Feld, bei negativer Zählweise weiter eine positive Summenvariable verwenden). Neuer Prüfstand `vorzeichen.php`, `formularstatus.php` erweitert.
- **Änderung (Energiebilanz, Build 150, 18.10.2026, Hinweis Dashboard-Sitzung nach Forum Roberto): Bezugsquelle im Abkündigungshinweis.** Die Dashboard-Bibliothek ist im Symcon-Store nur im Beta-Kanal veröffentlicht, deshalb fand Roberto sie nicht. Der Hinweis in der Kachel, im Formular (Hinweiszeile und Doku-Panel), im „Neu“-Banner und im README nennt jetzt „im Symcon-Store, Beta-Kanal“. Hinweisversion 1 → 2, damit auch wer den ersten Hinweis schon weggeklickt hat, den ergänzten Text noch einmal sieht.
- **Neu (Energiebilanz, Build 149, 18.10.2026, Wunsch Dietmar): Abkündigungshinweis in der Kachel selbst.** Wer die Energiebilanz nur im WebFront ansieht, bekam vom Formularhinweis (Build 148) nichts mit. Jetzt zeigt die Kachel eine schmale Zeile über der Legende (eigene Zeile, kein Overlay über dem Diagramm, keine Animation) mit dem Hinweis auf die Dashboard-Kachel und einem Knopf „Verstanden“. Das Schließen merkt sich der Browser je Instanz und Hinweisversion (`localStorage`, in try/catch; ohne Speicher erscheint der Hinweis bei jedem Laden). Text und Version kommen aus `module.php` im Payload (`retireNotice`), das Diagramm passt seine Höhe an. Hell/Dunkel/Beschriftung geprüft (Browser, beide Schemata, Schließen und Neuladen). Payload-Feld additiv, `EFTILE_GetDaysData` unverändert. Die Dashboard-Kachel braucht den Hinweis nicht.
- **Hinweis (Energiebilanz, Build 148, 18.10.2026, Entscheidung Dietmar): Abkündigung der Prognose-Kachel.** Die Energiebilanz-Kachel wird mittelfristig durch die Prognose-Kachel im NRG-Dashboard (`NRGDashboardForecast`, Bibliothek „NRG-Stack Dashboard“) abgelöst; NRGDashboard ist laut Architekturentscheidung vom 25.07.2026 die einzige Darstellungsfläche im Verbund. Die Dashboard-Kachel ist ein 1:1-Abbild (Stand Build 147 gespiegelt, Dashboard 0.9.170-beta.33). Jetzt nur Ankündigung: Hinweis im Formular (immer sichtbar) und im „Neu“-Banner, README, die frühere Aussage „kein Ersatz, bleibt installiert“ im Doku-Panel ersetzt. Nichts entfernt, kein Verhalten geändert. Einstellungen werden nicht übernommen (eigene Instanz in anderer Bibliothek). `PVPrognose`/`Lastprognose` und der Datenvertrag `EFTILE_GetDaysData` bleiben bis zur Entfernung bestehen.
- **Neu (Energiebilanz, Build 132, 10.10.2026, Forum Ghostraider): gemessene Linien mit eigenem Legendeneintrag und eigener Farbe.** „PV (Ist)“ und „Verbrauch (Ist)“ erscheinen als eigene Legendeneinträge, die sich einzeln aus- und einblenden lassen (beide Engines). Neue Einstellungen „Eigene Farbe für die gemessene PV-/Verbrauchs-Linie“ (Schalter, Standard aus = Farbe der Prognosekurve) und „Farbe gemessene PV-/Verbrauchs-Linie“. Bestehende Instanzen sehen unverändert dasselbe, bis der Schalter eingeschaltet wird. Gespiegelt in NRGDashboardForecast.
- **Neu (Lastprognose): MeterHub-Vorzeichen- und Messart-Regeln übernommen (21.09.2026, Antwort MeterHub-Sitzung als
  Vertragsbesitzer, SUITE.md „Vorzeichen-Konvention MHUB/MHUBV“, Build 129).** Für `function='house'` gilt verbindlich
  + = Verbrauch. Ein dauerhaft negativer Hausverbrauch (Median der letzten 7 Tage < 0) ist eine falsch gestellte Richtung am
  Zähler, kein Messwert: er wird nicht still umgedreht, sondern als Konfigurationsfehler gemeldet („⚠️ Hausverbrauch dauerhaft
  negativ, Richtung am Zähler prüfen“). Die Plausibilitätsprüfung aus Build 128 bleibt (Median 0, mehr als 20 % negative Werte,
  zu wenig Archivdaten → „Vorzeichen unklar“ bzw. „nicht prüfbar“). Zusätzlich: `energyMeasured === false` (nur echter MeterHub;
  Zählerstand aus der Leistung hochgerechnet) → Zähler wird nicht als Hausverbrauch-Lernmaterial genommen; fehlt das Feld, gilt
  „gemessen“. `measured` (nur MeterHubVirtual) wird nur geprüft, wenn vorhanden. Prüfstände `hausverbrauch.php` und
  `formularstatus.php` angepasst/erweitert. Kein Banner.
- **Neu (Lastprognose): Vorzeichen-Sicherheitsnetz für den automatischen Hausverbrauch (21.09.2026, Vorschlag EMS-Sitzung,
  Build 128).** Der MeterHub-Vertrag legt für `function='house'` nicht fest, ob Verbrauch positiv oder negativ geführt wird;
  ein verkehrtes Vorzeichen hätte das 365-Tage-Lernmaterial still verkehrt. Ein Zähler wird jetzt nur automatisch genommen,
  wenn seine Stundenwerte der letzten 7 Tage wie eine Hauslast aussehen: Median über 0 und höchstens 20 % negative Werte.
  Sonst ⚠️ „Vorzeichen unklar“ (mit Median bzw. Anteil) und die Variable muss selbst gewählt werden; bei weniger als 12
  Stundenwerten im Archiv „Vorzeichen nicht prüfbar“ (nicht raten). Eine eigene Angabe bleibt unberührt. Ist der Vertrag
  später verbindlich geklärt, kann die Prüfung bleiben (schadet nicht) oder entfallen. Prüfstand `hausverbrauch.php` um
  8 Fälle erweitert, `formularstatus.php` um 3. Kein Banner (Schutz, im Normalfall unsichtbar).
- **Fix (Energiebilanz): veraltete Instanz-Auswahl zeigt 🔗 statt ⚠️ (18.10.2026, Forum somm #69, Build 147).** Stefan fragte
  „Soll das so sein mit den Hinweisen?" - der Screenshot zeigt die Energiebilanz-Konfiguration mit zwei ⚠️-Zeilen: „PV-Prognose:
  automatisch übernommen von NRG-Stack PVPrognose (#43016, Vertrag PVF 1.3) ... (die gewählte Instanz #1 existiert nicht mehr, es
  gilt die automatische Erkennung)", ebenso Lastprognose (#33277, LFC 1.2). Die Zeilen sind die gewollten Verbindungs-Statuszeilen
  (Build 123/125), die ✅-Zeilen darunter die Ist-Linien-Zeilen (Build 141). Der Fall: In den Einstellungen steht eine
  nicht mehr vorhandene Instanz (#1; wie sie dort hineinkam, ist unbekannt, Standard ist 0), die Automatik findet die Quelle
  aber trotzdem - die Verbindung steht, das ⚠️ wirkte wie ein Fehler. Jetzt 🔗 (grün) mit Hinweis „in den Einstellungen ist die
  nicht mehr vorhandene Instanz #N hinterlegt, sie wird ignoriert - unschädlich". ⚠️ bleibt für echte Probleme (mehrere Instanzen
  ohne Auswahl, Quelle ohne brauchbare Prognose). Das Auswahlfeld bleibt sichtbar. Prüfstand `formularstatus.php` +1 Fall.
  „Neu in Version"-Banner (Build 147).
- **Neu (Energiebilanz): hellere Nebentexte im dunklen Modus (18.10.2026, Forum lungo #64 über die Dashboard-Sitzung,
  Build 146).** Roberto hatte mit „Hintergrund automatisch aus" + #2D3238 einen Workaround und fand Achsenzahlen und den
  Balken-Hinweis weiter klein und blass. Gemessen (WCAG-Verhältnis zu #2D3238, Messung Dashboard-Sitzung): dark-MUTED
  #9fb0c0 = 5,8:1, #c4cfda = 8,2:1, dark-TEXT #e8edf2 = 11,0:1. dark-MUTED von #9fb0c0 auf **#c4cfda** angehoben (Achsen,
  Soll/Ist-Zeilen, Nebentexte), der Balken-Hinweis (`#viewHint`) nutzt jetzt die Haupt-Schriftfarbe statt MUTED. Bewusst
  keine getrennten Farbfelder je Textart (bläht das Formular auf; LabelTone + Hintergrundfarbe decken den Fall ab);
  falls das nicht reicht, wäre ein einziges Feld „Schrift: Kontrast normal/hoch" der nächste Schritt. Hellmodus
  unverändert (#5c6b7a auf Weiß 5,4:1). Schriftgröße (Faktor) bleibt die Antwort auf „zu klein". „Neu in
  Version"-Banner (Build 146).
- **Neu (Energiebilanz, PVPrognose): Beschriftungsfarbe wählbar; Solcast-Zeile nennt letzten/nächsten Abruf (18.10.2026,
  Forum lungo #61/#62 über die Dashboard-Sitzung, Build 145).** (1) Energiebilanz: „Die Farben der Beschriftungen sind extrem
  schlecht lesbar." Ursache (im Code bestätigt): Bei „Hintergrund automatisch" (Standard) entschied nur
  `prefers-color-scheme` des Betriebssystems/Browsers über helle/dunkle Textfarben - ein dunkles WebFront-Theme bei hellem
  System ergab dunkle Schrift auf dunklem Grund. Neue WebFront-Einstellung `LabelTone` („Beschriftung", Profil
  `EFTILE.LabelTone`): 0 automatisch (wie bisher), 1 hell (für dunkle Kacheln), 2 dunkel (für helle Kacheln), überstimmt die
  Erkennung in beiden Darstellungen und beiden Engines. (2) PVPrognose: Die Formular-Zeile der Solcast-Abrufe nennt jetzt
  „Letzter Abruf: HH:MM; nächster frühestens: HH:MM" (aus Zwischenspeicher-Alter, Intervall bzw. Budget-Abstand und
  Tageslicht-Fenster; nach Sonnenuntergang auf den nächsten Sonnenaufgang minus Versatz verschoben). „Frühestens", weil der
  Abruf erst beim nächsten Berechnungslauf läuft. Eine Liste einzelner geplanter Abrufzeiten gibt es bewusst nicht: die
  tatsächlichen Zeitpunkte hängen vom Berechnungslauf ab. Prüfstand `solcast.php` +6 Fälle. „Neu in Version"-Banner beider
  Module (Build 145).
- **Neu (Energiebilanz): eigener Wert für die Anlagenleistungs-Linie (14.10.2026, Forum Ghostraider #54, Build 144).**
  Torsten: Seine Ost-/Süd-/West-Anlage hat 7,38 kWp, erreicht mittags real aber nur ~5 kW - die Linie soll dort stehen.
  Neue Konfigurationseigenschaft `MaxLineKw` (Formular, kW, Standard 0 = Summe der Modul-kWp aus der PV-Prognose wie
  bisher). Mit Wert > 0 steht die gestrichelte Linie auf diesem Wert und heißt „Max. 5,00 kW" statt „Anlage 7,38 kWp".
  Der Schalter „Anlagenleistung als gestrichelte Linie zeigen" (WebFront) bleibt der Ein/Aus. „Neu in Version"-Banner
  (Build 144).
- **Neu (Energiebilanz): Auflösungshinweis ausblendbar, Anlagenleistung als Linie (14.10.2026, Forum Ghostraider #52,
  Build 143).** Torsten: „Hinweis zur 15-Minuten-Auflösung oben ausblenden - für mich ist eine 60-Minuten-Ansicht
  sinnvoller" und „maximale Anlagenleistung als gestrichelte horizontale Linie". (1) Neue WebFront-Variable
  `ShowViewHint` (Standard an): schaltet die Hinweiszeile der Balkenansicht ab; die Balken bleiben in der Auflösung der
  Quelle (60 min = Stundenbalken, kein Zwang zu 15 min). (2) Neue Variable `ShowMaxLine` (Standard aus): gestrichelte
  Linie auf Höhe der installierten Modulleistung, Summe der kWp aus `PVF_GetGenerators().totalKwp` der aufgelösten
  PV-Prognose-Instanz, beschriftet „Anlage 9,18 kWp"; die Y-Achse reicht dann mindestens bis dorthin. Gilt in Kurven-
  und Balkenansicht, beide Engines. Bewusst Modulleistung (DC), nicht die Wechselrichter-AC-Leistung - die kennt die
  Prognose nicht. Ohne PV-Prognose-Instanz bleibt die Linie weg. Lokal an gestellten Daten in beiden Engines geprüft.
  „Neu in Version"-Banner (Build 143).
- **Neu (Energiebilanz): Darstellung „Balken je Zeitscheibe" (14.10.2026, Idee Ghostraider #48, Auslegung Dietmar,
  Build 142).** Neue WebFront-Einstellung „Darstellung" (Variable `ChartView`, Profil `EFTILE.View`; im Doppelpfeil
  neben der Diagramm-Engine; Standard Kurve, Bestandsinstanzen unverändert): je Zeitscheibe ein Balken für das Soll
  (hell, volle Slot-Breite), der sich mit dem Ist füllt (deckend, schmaler davor), der Verbrauch als Linie, Ist-Verbrauch
  gestrichelt. Gilt für ALLE ausgewählten Tage zusammen. **15 Minuten**, weil Zählung/Messung/Abrechnung dorthin gehen:
  die Balken folgen der Auflösung der Quelle (96 Slots = Viertelstunde); liegt sie gröber vor (30/60 min), zeigt die
  Kachel eine Hinweiszeile „Prognose liegt in N min Auflösung vor - für 15-Minuten-Balken die zeitliche Auflösung in
  PV- und Lastprognose auf 15 min stellen" (die Auflösung wird nicht erfunden). Tooltip: kW (Ø-Leistung der Zeitscheibe)
  plus kWh der Zeitscheibe, Soll/Ist getrennt. Das Unsicherheitsband entfällt in der Balkenansicht (Band zu Balken
  würde unleserlich), die Kurvenansicht behält es. Beide Engines (ECharts: Rechtecke als custom-Serie, Highcharts:
  Säulen mit `pointRange`). Lokal an gestellten Daten in beiden Engines und bei 60-min-Quelle geprüft (Screenshot),
  nicht an Dietmars Installation. „Neu in Version"-Banner (Build 142).
- **Fix (Energiebilanz): gemessene Linie bei defektem Stunden-Aggregat + Statuszeile (14.10.2026, Forum hbraun #47,
  Build 141).** „PV Ist" war gestern noch da, heute weg. Wahrscheinlichste Ursache (aus dem PVPrognose-Fund von Build 130):
  Ein defektes Stunden-Aggregat im Archiv lässt `AC_GetAggregatedValues` für den GANZEN Tag `false` liefern und eine
  Warnung ausgeben; `readMeasured()` gab dann `null` zurück, die Linie fehlte komplett (und die Warnung stand im Log).
  Jetzt: `aggregatedHourly()` fängt die Warnung ab, bei `false` wird die Linie ersatzweise aus den Rohwerten gebildet
  (`measuredFine()`, vom Aggregat unabhängig). Neue Zeilen `ConnStatusActualPV`/`ConnStatusActualLoad` über den Ist-Feldern:
  Variable gewählt/vorhanden/archiviert, ob die Linie eingeschaltet ist (Schalter im WebFront-Doppelpfeil bzw.
  Instanzvariable - auch „Stil zurücksetzen" schaltet sie aus), wie viele Stunden heute Messwerte haben, bei defektem
  Aggregat der Hinweis „im Archiv Control Neu aggregieren". Bewusst nicht belegt: ob das bei Horst die Ursache war; die
  Zeile zeigt es ihm nach dem Update. Prüfstand `tools/pruefstand/istlinie.php` (lokal, 9 Prüfungen). „Neu in
  Version"-Banner (Build 141).
- **Klarstellung (PVPrognose): Abrufplan je Instanz sichtbar als Runden × IDs (13.10.2026, Dietmar, Build 140).**
  „Ein Nutzer mit einem Dach kann öfter abrufen als einer mit fünf Dächern - jede Instanz müsste die möglichen Abrufe
  ausrechnen." Das tut `solcastBudgetPlan()` seit Build 139 je Instanz aus den EIGENEN Generatoren (Runden = Budget /
  verschiedene IDs: 1 Dach = 10 Runden, 5 Dächer = 2 Runden; Generatoren mit derselben ID teilen sich einen Abruf).
  Neu nur die Anzeige: die Formular-Zeile nennt „Runden × IDs = Abrufe" (z. B. „2 × 5 = 10 Abrufe"). Prüfstand
  `solcast.php` +3 Fälle (1 vs. 5 Dächer, gemeinsame ID). Grenze: Mehrere Instanzen oder Skripte mit demselben
  Schlüssel teilen sich das Konto, jede Instanz zählt nur ihre eigenen Abrufe. Kein Banner-Eintrag (nur Anzeige).
- **Neu (PVPrognose): Solcast rechnet aus dem Budget, wie oft abgerufen werden darf (13.10.2026, Anregung Dietmar,
  Build 139).** „Wenn jedes Dach eine ID ergibt und einen Abruf darstellt, müsste errechnet werden, wie oft man abrufen
  kann." Das Tagesbudget (Build 138) war nur eine harte Obergrenze: zwei Dächer mit 1-h-Intervall hätten das Budget
  schon vormittags verbraucht. Jetzt `solcastBudgetPlan()`: Abrufrunden = floor(Budget / verschiedene Resource-IDs),
  gleichmäßig über das Tageslicht-Fenster (bzw. 24 h) verteilt, Mindestabstand = Fenster / (Runden - 1) (Abrufe am
  Anfang und Ende des Fensters mitgezählt, damit die Runden nie über dem Budget landen; bei einer Runde: ein Abruf je
  Fenster). Der Zwischenspeicher gilt als frisch, solange er jünger ist als das GRÖSSERE aus eingestelltem Intervall
  und Mindestabstand - ein zu kurzes Intervall wird also automatisch gestreckt. Das Budget bleibt als harte Grenze
  zusätzlich. Formular-Zeile nennt Runden, Mindestabstand und Abrufe pro Tag („automatisch gestreckt" bzw. „dein
  Intervall passt"); ⚠️ nur noch bei mehr verschiedenen IDs als Budget oder erreichtem Tagesbudget. Prüfstand
  `solcast.php` um die Planrechnung (Runden, Abstand, Streckung) erweitert; `solcastNow()` auch für den Zeitstempel
  des Zwischenspeichers. „Neu in Version"-Banner (Build 139).
- **Neu (PVPrognose): Solcast nur bei Tageslicht und mit Tagesbudget (13.10.2026, Forum lungo #45, Build 138).**
  Frage: „alle 4 Stunden" - auch nachts, auch Solcast? Ja: Der Rebuild-Timer läuft rund um die Uhr, und jeder Lauf mit
  veraltetem Zwischenspeicher kostete einen Abruf JE verschiedener Resource-ID (Gratiskonto: ~10/Tag). Zwei Dächer mit
  zwei IDs und 4-h-Intervall = 12 Abrufe/Tag, daher dauerhaft HTTP 429. Neu: (1) Schalter „Solcast nur bei Tageslicht
  abrufen" (Standard an): Fenster = Sonnenaufgang minus Versatz bis Sonnenuntergang plus Versatz (`date_sun_info` aus
  Breiten-/Längengrad, Versatz Standard 30 min); außerhalb gilt die letzte gültige Antwort aus dem Zwischenspeicher
  (mehrere Tage), ohne Zwischenspeicher wird beim ersten Mal trotzdem abgerufen. (2) Tagesbudget „Höchstens N Abrufe pro
  Tag" (Standard 10, 0 = unbegrenzt, eigener Tageszähler `PVF_SolcastCalls`): danach kein Abruf bis morgen, Status
  nennt das. (3) Formular-Zeile `ConnStatusSolcastBudget`: heutige Abrufe, Tageslicht-Fenster und eine Abschätzung
  „Intervall x Resource-IDs" gegen das Budget (⚠️ wenn es voraussichtlich nicht reicht). Open-Meteo und Forecast.Solar
  unverändert. Testnaht `solcastNow()`. Prüfstand `solcast.php` um 15 Fälle erweitert. „Neu in Version"-Banner
  (Build 138).
- **Intern (Lastprognose, PVPrognose): `$this->LogMessage()` statt `IPS_LogMessage()` (12.10.2026, Store-Review-
  Checkliste Punkt 15 via EMS-Sitzung, Build 137).** Reviewwortlaut: „Verwende stattdessen bitte das bessere
  $this->LogMessage." Je eine Stelle (zentrale `log()`-Methode) umgestellt: `$this->LogMessage($text, KL_MESSAGE)`
  ordnet den Eintrag der Instanz zu. Verhalten und Log-Stufen unverändert (`SendDebug` bleibt für VERBOSE/INFO).
  Energiebilanz hatte keine Stelle. Neuer Prüfstand `tools/pruefstand/logging.php` (kein `IPS_LogMessage(` in den
  drei `module.php`); alle Prüfstand-Attrappen kennen jetzt `LogMessage()` und `KL_MESSAGE`. Kein Banner.
- **Neu (PVPrognose): Hilfe „Wo finde ich die Solcast-ID?" (12.10.2026, Forum hbraun Dashboard-Thread #176, Build 136).**
  Nach dem neuen Hinweis „keine Resource-ID eingetragen" fragte der Tester, welche ID gemeint ist und wo er sie findet -
  die Spalte hieß nur „Solcast-ID". Neuer Hilfe-Button (Frage als Beschriftung, SUITE.md-Konvention) im Panel
  „Vorhersagequelle": Gemeint ist die Resource-ID der Rooftop-Site (nicht der API-Schlüssel), Format vier Gruppen mit
  Bindestrichen, zu finden bei toolkit.solcast.com.au bzw. in der API-Adresse der Site, Eintrag je Generator in die Spalte
  „Solcast-ID". Die Hinweise in Status- und Formularzeile verweisen auf den Button. Der genaue Klickweg in der
  Solcast-Oberfläche ist nicht verifiziert (Web-Recherche stützt nur toolkit.solcast.com.au und die API-Adresse
  rooftop_sites/<ID>/forecasts); der Hilfetext sagt das ehrlich. „Neu in Version"-Banner (Build 136).
- **Neu (PVPrognose): Solcast-Fehlerursachen statt „API/Netzwerk?" (12.10.2026, Hinweis Dashboard-Sitzung zu
  Forum hbraun #172, Build 135).** `Rebuild()` meldete für ALLE Solcast-Fehlerfälle dieselbe Zeile („Vorhersage konnte
  nicht geladen werden (API/Netzwerk?)"), der Tester konnte „Resource-ID fehlt" nicht von „Schlüssel abgelehnt"
  unterscheiden. `fetchSolcast()` merkt sich jetzt die Ursache je Generator (`solcastIssues`): Schlüssel fehlt,
  Resource-ID fehlt (Generator + Spalte „Solcast-ID" genannt), HTTP 401/403 Schlüssel abgelehnt, 404 Resource-ID
  nicht gefunden, 429 Tageskontingent erschöpft (2 h Abkühlphase), sonstiger HTTP-Code, keine Verbindung (HTTP 0).
  Die Meldung steht in der Status-Zeile, auch wenn eine gecachte Antwort weiterverwendet wird („letzte gültige
  Antwort wird weiterverwendet"). Zusätzlich zeigt die Formular-Zeile über dem Schlüsselfeld (Build 134) bereits vor
  dem ersten Abruf ⛔, wenn bei Quelle Solcast für einen oder alle Generatoren die Resource-ID fehlt. Offener
  Punkt, bewusst nicht geändert: Ein Generator OHNE Resource-ID zählt weiter als „nicht konfiguriert" (nicht als
  Ausfall), weil mehrere Dächer unter einer Solcast-Site laufen können - die Summe ist dann ggf. zu niedrig; das
  Formular warnt jetzt davor. `httpGetJson()` ist Testnaht (protected). Prüfstand `tools/pruefstand/solcast.php`
  (lokal, 15 Prüfungen). „Neu in Version"-Banner (Build 135).
- **Neu (PVPrognose): Solcast-Schlüssel sichtbar hinterlegt (12.10.2026, Forum hbraun im Dashboard-Thread #170,
  Build 134).** Nach dem Speichern ist das Eingabefeld für den Solcast-API-Schlüssel bewusst leer (der Schlüssel
  liegt im Attribut, nicht in der Property, und wird nicht im Formular gezeigt) - der Tester dachte deshalb, er sei
  nicht übernommen worden. Der statische Hinweis in der Feldbeschriftung reichte offensichtlich nicht (SUITE.md:
  ein statischer Satz sagt nie, ob es geklappt hat). Neue live berechnete Zeile `ConnStatusSolcast` über dem Feld:
  ✏️ „gespeichert (N Zeichen …)" mit Hinweis, ob er mit der gewählten Quelle verwendet wird, ⛔ bei Quelle Solcast
  ohne Schlüssel, ℹ️ „nicht hinterlegt" bei den anderen Quellen. Der Schlüssel selbst wird nie angezeigt, nur die
  Länge. Feldbeschriftung verkürzt/geschärft („hier neu eintragen"). Prüfstand `formularstatus.php` (5 Fälle).
  „Neu in Version"-Banner (Build 134).
- **Neu (Energiebilanz): Legende mit „Soll"/„Ist" statt gleichklingender Begriffe (11.10.2026, Forum hbraun #42,
  Build 133).** „PV · jetzt 4,2 kW" (Prognosekurve, aber mit gemessenem Momentanwert) und „PV (Ist)" (gemessene
  Linie) wirkten wie dasselbe. Jetzt dieselbe Sprache wie der Tagesstreifen: Die Prognosekurven heißen „PV (Soll)" /
  „Verbrauch (Soll)", sobald es ein Ist-Gegenstück gibt (gemessene Linie oder Momentanwert); der Momentanwert heißt
  „Ist jetzt". Ohne Ist-Werte bleiben die nackten Namen („PV", „Verbrauch") — ein „Soll" ohne Gegenstück wäre
  inkonsistent (derselbe Gedanke wie beim Tagesstreifen). Nur Beschriftung in `module.html`. „Neu in Version"-Banner
  (Build 133). (Build 132 war bereits durch 0.21-beta „gemessene Linien mit eigenem Legendeneintrag" vergeben.)
- **Fix (Energiebilanz): Referenzverwaltung über die Modulmethode (02.10.2026, Forum-Hinweis doctee #35, Build 131).**
  `ApplyChanges()` räumte die Referenzen bisher über `IPS_GetReferenceList($this->InstanceID)` auf. Beim
  Initialisieren zweier Instanzen traten damit Fehler auf; mit der dokumentierten Modulmethode
  `$this->GetReferenceList()` (Symcon >= 5.1, liefert ein Array, gegen die Symcon-Doku geprüft) starten beide
  fehlerfrei, auch nach vollständigem Neustart (vom Tester lokal bestätigt, Konfiguration und Referenzen
  bleiben erhalten). Der `is_array()`-Schutz aus dem Ghostraider-Fix (16.09.) bleibt. „Neu in Version"-Banner der
  Energiebilanz (Build 131).
- **Fix (PVPrognose): defektes Stunden-Aggregat im Archiv erzeugte sichtbare Warnung, obwohl das Modul
  längst richtig reagierte (24.09.2026, Fund EMS-Tagesauswertung, live bei Dietmar — drei GoodWe-MPPT-
  Variablen #26434/#49092/#56208, Zeitstempel einer Stunde lag nicht auf der vollen Stunde, Build 130).**
  `AC_GetAggregatedValues` liefert in diesem Fall für den GANZEN Tag `false` statt eines Arrays und
  feuert eine native PHP-Warnung ("Ungültige Aggregation hour"); der `is_array()`-Schutz danach fing das
  bereits korrekt ab (der Tag fehlte nur im Kalibrier-Mittel, kein Absturz, kein falscher Wert) — die
  Warnung selbst landete aber sichtbar im TimerPool als Fehler, weil der Aufruf in `measuredKwh()` als
  einziger der drei `AC_GetAggregatedValues`-Stellen der Datei kein `@` hatte. Ein einfaches `@`
  reicht dafür allerdings NICHT zuverlässig: Ist wie bei IP-Symcon selbst ein eigener Error-Handler
  registriert, wird der seit PHP 8 trotz `@` aufgerufen (im Prüfstand nachgestellt — `@` allein ließ die
  Warnung durchrutschen). Neue gemeinsame Hilfsfunktion `aggregatedValuesQuiet()` ersetzt an allen drei
  Aufrufstellen (`measuredKwh()`, `measuredProfile()`, `autoPowerUnit()`) den bisherigen `@`-Aufruf: Für
  die Dauer des nativen Aufrufs wird der Error-Handler explizit durch einen No-Op ersetzt und danach
  wiederhergestellt — unabhängig davon, ob die native Warnung als `E_WARNING` oder `E_USER_WARNING`
  ankommt. Prüfstand `tools/pruefstand/archivstoerung.php` (lokal, deckt beide Fehlertypen sowie mehrere
  gleichzeitig defekte Tage und "zu wenige saubere Tage übrig" ab). Kein Verhalten geändert, nur die
  Sichtbarkeit im Log. „Neu in Version"-Banner (Build 130).
- **Neu (alle drei Module): Statuszeilen farbig (21.09.2026, SUITE.md „Wert kommt automatisch", Farbregel, Build 127).**
  🔗-Zeilen (automatisch übernommen) werden grün dargestellt (Label-Eigenschaft `color` = `0x2E8B3D`), ⛔ rot (`0xFF0000`), alle
  anderen in der Standardfarbe (`-1`). Beim Aufbau über `lineColor()` gesetzt, bei `onChange` per
  `UpdateFormField('<Label>', 'color', …)` mitgeführt (springt eine Zeile von 🔗 auf ✏️/⚠️, geht die Farbe zurück auf -1).
  Kein neuer „Neu in Version"-Banner (rein optisch). Prüfstand `formularstatus.php` prüft Farbe je Zustand und beim onChange.
- **Neu (Lastprognose): Hausverbrauch automatisch aus dem MeterHub (21.09.2026, Vorschlag EMS-Sitzung, Freigabe Dietmar,
  Build 126).** Bleibt `VAR_Consumption` leer und meldet genau ein MeterHub-Zähler (`MHUB_GetFunctions` bzw.
  `MHUBV_GetFunctions`, Vertrag Major 1, JSON-String) eine Zuordnung mit Funktion `house`, wird dessen Leistungsvariable
  (W) als Hausverbrauch verwendet — im ganzen Modul über `consumptionVar()` (Lastprofil, Plausibilität, Formular).
  **Nur diese Quelle, bewusst:** das abgeleitete `EMS_HousePower` (PV + Batterie − Netz − Wallbox) ist keine Messung
  und erst seit 10.09. archiviert, „Last gesamt“ des InverterHub ist je Hersteller nicht die Hauslast. **Brauchbar** heißt:
  Slot `total`/`main` (nicht eine einzelne Phase L1–L3), Leistungsvariable vorhanden, `measured` nicht false, archiviert,
  innerhalb von 48 h aktualisiert; zwei Wege auf dieselbe Variable zählen einmal. **Nichts wird geraten:** mehrere
  brauchbare Zähler → ⚠️ und Feld selbst wählen; unbrauchbare (nicht archiviert, veraltet, Teilwert, fremde Major) → ⚠️ mit
  Grund. Eine eigene Angabe hat immer Vorrang (✏️, die Zeile nennt den Zähler nur „zum Vergleich"). **Formular:** neue
  Zeile `ConnStatusConsumption` (🔗/✏️/⚠️/⛔ mit Zähler, Instanz, Vertrag, Variable); das Auswahlfeld liegt in einem
  eingeklappten Panel „Eigene Hausverbrauch-Variable verwenden" und ist nur bei 🔗 eingeklappt — überschreiben bleibt
  bewusst möglich (der Zähler kann eine andere Größe erfassen als gemeint, z. B. mit/ohne Wärmepumpe); onChange zieht
  Verbrauchs-, Archiv- und Einheitenzeile nach. Archiv-Zeile: ohne festgelegten Hausverbrauch nur noch ℹ️ (das ⛔ trägt
  jetzt die Verbrauchs-Zeile). `Rebuild()` ohne Variable und ohne eindeutigen Zähler meldet ⛔ und rechnet nicht; mit
  Automatik nennt die Status-Zeile den Zähler. Bestehende Einstellungen bleiben unverändert (Property gewinnt).
  Testnaht `hubHouseMeters()` (protected). Vorzeichen: es wird angenommen, dass `powerID` des Hauslast-Zählers positiv
  = Verbrauch liefert (Vertrag legt es nicht fest). Prüfstand `tools/pruefstand/hausverbrauch.php` (lokal, Vertrag lesen,
  Wahl, Vorrang, Wirkung auf die Prognose) und neue Fälle in `formularstatus.php`. „Neu in Version"-Banner der
  Lastprognose (Build 126).
- **Neu (alle drei Module): automatisch ermittelte Werte ersetzen das Eingabefeld (21.09.2026, Auftrag Dietmar über
  EMS-Sitzung, SUITE.md „Wert kommt automatisch: Eingabefeld ersetzen", Build 125).** Die Statuszeile allein reichte
  nicht, solange darunter das Feld leer stehen blieb. Jetzt: Liefert die Verbindung den Wert und ist das Feld leer,
  beginnt die Zeile mit 🔗 („automatisch übernommen von …“) und das Eingabefeld hat `visible: false`; eine eigene
  Angabe bleibt sichtbar und hat Vorrang (✏️); nichts Automatisches → Feld sichtbar (ℹ️/⚠️). Der automatische Wert
  wird nie ins Feld geschrieben. **Energiebilanz:** `PVSource`/`LoadSource` (bei genau einer Instanz und leerem Feld
  ausgeblendet). **Lastprognose:** `LFC_OwmInstance` (dito); `LFC_PowerUnit`. **PVPrognose:** `PVF_PowerUnit`.
  **Einheit bewusst mit Überschreib-Panel statt hartem Ausblenden:** die Erkennung über Größenordnung kann bei großen
  kW-Anlagen (Tagesmaximum ≥ 100 kW) irren; das Feld liegt deshalb in einem eingeklappten Panel „Einheit selbst
  festlegen" (`UnitOverridePanel`) und klappt nur bei ⚠️ (Automatik unsicher) oder ✏️ (eigene Angabe) auf.
  Der Hausverbrauch der Lastprognose hat keinen automatischen Weg und bleibt immer Eingabefeld (die Pflicht-Zeile sagt
  das ehrlich). **Zeile folgt der Auswahl** (SUITE.md, MeterHub-Fund): `onChange` an allen fünf Auswahlfeldern ruft
  `EFTILE_PreviewSource()` bzw. `LFC_/PVF_PreviewSelection()` und zieht die Statuszeile per `UpdateFormField` nach —
  auch vor dem Speichern. Weitere Zustände: gewählte, nicht mehr vorhandene Instanz → ⚠️; Auswahl verweist auf eine
  Nicht-OpenWeatherData-Instanz → ⚠️ „wird ignoriert". Hilfsfunktion je Modul jetzt `patchElementByName()`
  (rekursiv, setzt beliebige Eigenschaften wie `visible`/`expanded`). Prüfstand `formularstatus.php` prüft je Zustand
  Statuszeile **und** Sichtbarkeit/Aufgeklapptsein des Felds sowie die onChange-Nachführung (59 Prüfungen).
  „Neu in Version"-Banner aller drei Module (Build 125).
- **Neu (Lastprognose, PVPrognose): Sondereffekte auch aus dem Lernmaterial (21.09.2026, Rückfrage EMS-Sitzung
  zur Absprache „lernende Module schließen externe Regeleingriffe vom Training aus", Freigabe Dietmar, Build 124).**
  Bisher wirkte `EMS_GetSpecialEvents` nur in `evaluateAccuracy()` (Bias/MAPE und Fehler-Residuen für Band und
  Pegel); das eigentliche Lernmaterial war nicht gefiltert. **Lastprognose:** Ereignistage kommen nicht mehr in den
  k-NN-Kandidatenpool (`poolSpecialEvents()` über die Lookback-Tiefe, request-lokal); sie werden zurückgestellt und
  nur bei weniger als k sauberen Tagen (junge Installation) nächstliegend aufgefüllt, die Prognose wird nie leer.
  Status-Zeile: `ℹ️ Lernmaterial ohne N Tag(e) mit Sondereffekt (EMS)`. **PVPrognose:** `calibrate()` überspringt
  Kalibriertage mit abgeregelter Erzeugung (`calibrationEvents()`); bleiben weniger als 5 Tage, gibt es keine
  Kalibrierung (Cache bis 3 Tage, sonst Rohmodell) statt eines verfälschten Faktors. **Wirkung statt Pauschale
  (EMS-Vertrag 1.1, additiv, Major unverändert):** neues Feld `affects` je Ereignis — `['pv']` (Erzeugung
  abgeregelt: einspeisung_netzbetreiber, negativpreis) oder `['load']` (Last verfälscht: grid_rewards, boost,
  lastbegrenzung_14a); ohne Feld (Vertrag 1.0, ältere Einträge) gilt beides. LFC schließt nur `load` aus, PVF nur
  `pv` — in Lernmaterial **und** Prognosegüte/Residuen (Verhaltensänderung: ein Negativpreis-Tag bleibt jetzt in
  der Lastprognose-Güte, ein Grid-Rewards-Tag in der PV-Güte). `dayHasSpecialEvent()` bekam den Filter-Parameter,
  `eventAffects()` liest das Feld robust. Ohne EMS unverändert. Grenze des Bestands: das EMS hält höchstens 500
  Ereignisse (Instanz-Attribut, geht bei Modul-Neuladen verloren) und markiert erst ab dem Zeitpunkt, an dem es sie
  führt — ältere Tage sind nicht markiert. EMS-Statuszeile im Formular nennt jetzt den tatsächlichen Umfang
  (Vertragsversion, Ereignisse, betroffene Tage, Lernmaterial/Prognosegüte/Kalibrierung, Hinweis bei Vertrag 1.0).
  Interne Testnaht: `fetchOpenMeteoPast()` ist jetzt `protected`. Prüfstand `tools/pruefstand/sondereffekte.php`
  (lokal, 19 Prüfungen). „Neu in Version"-Banner von Lastprognose und PVPrognose (Build 124).
- **Neu (alle drei Module): live berechnete Verbindungs-Statuszeilen im Konfigurationsformular
  (21.09.2026, Auftrag Dietmar über EMS-Sitzung, SUITE.md „Verbund-Verbindungen im Formular sichtbar
  machen", Build 123).** Jede automatische Erkennung hat jetzt eine in `GetConfigurationForm()` berechnete
  Zeile statt eines statischen „wird automatisch erkannt"-Satzes: ✅ verbunden (Instanz-ID, Name,
  Vertragsversion und welche Werte mit Quelle übernommen werden), ⚠️ verbunden, aber nichts Brauchbares
  (mit Ursache), ℹ️ nicht gefunden (und was dann gilt), ⛔ Pflicht fehlt. **Energiebilanz:** PV- und
  Lastprognose-Quelle (auch „mehrere Instanzen ohne Auswahl", „gewählte Instanz existiert nicht mehr",
  „Prognose heute leer"; ohne beide Quellen ⛔). **Lastprognose:** Archiv (und ob der Hausverbrauch
  archiviert ist), Einheit je Leistungsvariable (Hausverbrauch, Abzugsliste, Geräte) samt Quelle
  (Profil-Suffix / Größenordnung mit Tagesmaximum / „W angenommen"), OpenWeatherData-Instanz und die
  tatsächlich erhaltenen Tagesmittel (bei mehreren Instanzen ohne Auswahl ⚠️ „die erste wird genommen"),
  Wallboxen der Hubs, EMS-Kopplung mit Vertragsversion und Ereigniszahl. **PVPrognose:** Archiv und
  Archivierung der PowerVars, Einheit je PowerVar, EMS-Kopplung. Die Labels werden rekursiv über ihren
  `name` gefunden (ExpansionPanel-Verschachtelung; genau der Fehler im Szenariorechner), jede Zeile ist
  einzeln abgesichert — ein Fehler dort zeigt ⚠️ in der Zeile, das Formular öffnet trotzdem. Die
  Einheiten-Erkennung liefert dafür intern zusätzlich die Quelle (`autoPowerUnit()`), das Ergebnis der
  Prognose ändert sich nicht. Kein Vertrag geändert. Prüfstand `tools/pruefstand/formularstatus.php`
  (lokal, ruft die echte `GetConfigurationForm()` auf und prüft die Zeilen im ausgelieferten JSON je
  Zustand). „Neu in Version"-Banner aller drei Module (Build 123).
- **Neu (Lastprognose): Wallboxen der NRG-Stack-Hubs automatisch abziehen, Opt-in (20.09.2026,
  Anregung EMS-Sitzung zur toten Wallbox-Variable in der Abzugsliste, Freigabe Dietmar).** Neuer Schalter
  `LFC_AutoWallboxes` (Standard **AUS**) unter „Datenquellen (Archiv)": Erkennt die Wallboxen über
  `CHUB_GetFunctions`/`OHUB_GetFunctions` (hinter `function_exists`, ohne die Hubs unverändert) und
  zieht ihre archivierte Ladeleistung zusätzlich zur manuellen Liste ab. Nur `measured` und
  archivierte Variablen. **Dedupe über `deviceSerial`:** dieselbe physische Wallbox erscheint bei Nutzung
  beider Hubs zweimal (`duplicateOf` ist verbundweit bewusst null), je Seriennummer wird genau EINE
  Variable gewählt (aktiver Weg vor inaktivem, dann die zuletzt aktualisierte; nicht archivierte fallen
  weg); ohne Seriennummer gilt jede Hub-Instanz/Bezeichnung als eigene Box. Variablen, die schon in der
  manuellen Liste stehen, werden nicht doppelt abgezogen; andere Variablen derselben Box (z. B. ein
  dritter Weg über die go-e-API) kann LFC nicht erkennen — deshalb Opt-in und Hinweis in Formular und
  Status-Zeile. Status-Zeile: `🔌 Wallboxen automatisch abgezogen: WB 1 (ChargerHub), WB2 (OCPPHub)`,
  ignorierte Boxen mit Grund, Wallboxen ohne Aktualisierung seit über 7 Tagen (bleiben aber abgezogen,
  sonst flackerte die Historie), Hinweis bei zusätzlich aktiver manueller Liste. Kein Vertrag geändert.
  Prüfstand `tools/pruefstand/wallboxen.php` (lokal, 20 Prüfungen, inkl. Wirkung auf das Lastprofil).
  „Neu in Version"-Banner der Lastprognose (0.20, Build 122).
- **Fix (Lastprognose, PVPrognose): Warnung „ohne neuen Messwert" nach letzter Aktualisierung
  (20.09.2026, Befund EMS-Sitzung zur Abzugsliste).** Die Plausibilitätsprüfung maß das Alter an
  `VariableChanged` (letzte Wert-ÄNDERUNG). Zwei Folgen: (1) Eine regulär gemeldete Leistung, die
  wochenlang konstant 0 W ist (ungenutzte Wallbox, Schnee auf den Modulen), galt als „seit Monaten ohne
  Messwert" — z. B. die frische Hub-Ladeleistung von WB 1 (Updated jetzt, Changed 01.01.) hätte „seit
  262 Tagen" gemeldet. (2) Bei einer wirklich toten Variable stand die letzte Änderung (64,2 Tage,
  18.07.) statt der letzten Aktualisierung (50 Tage, 01.08.) in der Meldung. Jetzt zählt
  `max(VariableUpdated, VariableChanged)`. Prüfstand `tools/pruefstand/veraltet.php` (lokal).
  **Zum Befund selbst:** Die Abzugsliste der Lastprognose enthält bei Dietmar die tote Variable #36468
  (WB 1, alter go-e-API-Zweig, letztes Update 01.08.2026 22:39). Das ist ein Konfigurationsmangel;
  Prognosedaten hat er bisher nicht verfälscht, weil WB 1 laut Hub-Energiezähler (#16417, unverändert
  27 437,7 kWh seit mindestens 28.07.) nicht geladen hat. Sobald WB 1 wieder lädt, würde die Ladeleistung
  nicht abgezogen. Behebung: Variable durch die frische Hub-Ladeleistung ersetzen.
- **Fix (Lastprognose): Umstellungstage in der Historie zeitlich korrekt (20.09.2026, Punkt (c) der
  Zeitumstellungs-Prüfung, durch den Ende-zu-Ende-Test für die EMS-Anfrage vom 25.10.2026 messbar
  geworden).** Bei 15/30 min wurden historische Umstellungstage in `integratedProfile()` im Raster
  „reale Taglänge / Slots“ statt nach Wanduhr abgebildet (Slot 38 = 09:25 statt 09:30, abends bis
  35 min verschoben). Der Standard-Lookback von 365 Tagen enthält aktuell beide Umstellungstage
  (26.10.2025, 25 h, und 29.03.2026, 23 h, beides Sonntage und saisonal nahe am Prognosetag), sie
  landen als Nachbarn in der Sonntagsprognose. Gemessen mit gestelltem Archiv (Last nur von
  Wanduhrzeit und Tagtyp abhängig): Prognose für den 25.10.2026 wich bis 43,9 W (ca. 4 % des Slots)
  vom normalen Sonntag ab, für den 28.03.2027 bis 45,9 W und die Abendspitze lag einen Slot zu früh
  (18:45 statt 19:00). Jetzt wird jeder Zeitpunkt über seine Wanduhrzeit dem Slot zugeordnet: die
  doppelte Stunde im Oktober fließt gewichtet in dieselben Slots (Mittel), die fehlende im März bleibt
  leer und wird wie im 60-min-Pfad vorwärts gefüllt. Abweichung danach 0,0 W (25-h-Tag) bzw. 0,9 W
  (23-h-Tag), Spitze bei 19:00. Die 60-min-Auflösung war schon exakt. Kein Feld/Raster/Vertrag
  geändert. Neuer Prüfstand `tools/pruefstand/lastprognose_sommerzeit.php` (lokal, Ende-zu-Ende über
  `computeForecast`, Archiv gestellt) und ein PV-Ende-zu-Ende-Lauf in `sommerzeit.php`.
- **Fix (PVPrognose): Plausibilitätsdeckel für die Prognose (20.09.2026, Fund EMS-Sitzung/Prognose
  beim Kontrollieren des Übergangsbands, Freigabe EMS/Dietmar).** Das relative Band (P90 = ca. 3 × p50)
  ergab mittags 16 602 W bei 9,18 kWp — physikalisch unmöglich. Jetzt wird jeder Slot von p10/p50/p90
  (alle Quellen, auch Solcast mit eigenem Band) auf installierte Modulleistung × 1000 W × 1,1 begrenzt
  (Reserve für kurze Spitzen bei kaltem, klarem Himmel mit Reflexion; exakt 1,0 würde die reale Spitze
  abschneiden; bei 9,18 kWp 10 098 W). Cap je Wert erhält P10 ≤ p50 ≤ P90; `kwh` und `GetEnergyWindow`
  folgen dem gedeckelten p50; ohne konfigurierte kWp kein Deckel. Kein Feld/Raster/Vertrag geändert.
  Prüfstand `ausfall.php` um 7 Prüfungen erweitert (u. a. Fall 16 602 → 10 098 W und Ende-zu-Ende über
  `computeForecast`). Banner „Neu in Version 0.20 (Build 119)".
- **Fix (PVPrognose): Unsicherheitsband in der Lernphase erhalten + Kalibrierfaktor-Cache
  (20.09.2026, Befund EMS-Sitzung an Dietmars Anlage nach dem Update auf Build 116, Freigabe
  Dietmar).** (A) Während die Residuen nach der Umstellung (Build 115/116) neu lernen, lieferte
  PVF ca. 5-7 Tage `p10 = p50 = p90` (heute 5467/5467/5467 W): kein Band für die
  konservative Planung (EMS B1). Jetzt bleibt in dieser Phase das RELATIVE Band der Tage vor der
  Umstellung erhalten (`P10 = p50·lo`, `P90 = p50·hi`, `lo ≤ 1 ≤ hi`, je Bucket aus
  Ist / ausgelieferter Prognose, nur das Verhältnis der Quantile zum Median, der unbrauchbare
  alte Pegel fällt heraus), der Pegel bleibt 1,0. Berechnet in `evaluateAccuracy()` aus den
  Snapshots der alten Form (Attribut `PVF_TransitionBand`), weil die alten Residuen beim ersten
  Rebuild nach dem Update schon überschrieben sind; geleert, sobald brauchbare neue Residuen
  vorliegen, bleibt bei zu wenig Daten stehen. Aus Dietmars echten 10 Tagen: lo 0,30-0,66,
  hi 1,98-2,90, deckt sich mit dem Band vor dem Update. (B) Fällt die Kalibrier-Abfrage aus
  (Timeout gegen Open-Meteo, heute im Rebuild beobachtet), wurde still Faktor 1,0 genommen — das
  Rohmodell sprang je nach Netz zwischen kalibriert und unkalibriert. Jetzt letzter guter
  Faktor je Generator (Attribut `PVF_CalibCache`, PowerVar → {f, ts}) bis 3 Tage alt, sonst wie
  bisher keine Kalibrierung; jede erfolgreiche Kalibrierung frischt den Cache auf. Kein Feld,
  kein Vertrag geändert. Prüfstand `lernschleife.php` um 14 Prüfungen erweitert.
  **Nachbesserung Build 118 (Wunsch EMS-Sitzung):** (1) Ersatzwerte sind sichtbar: Log-Meldung
  „Kalibrierung für X nicht verfügbar — letzter Faktor … vom … wird weiterverwendet“ und in der
  Status-Zeile `⚠️ Kalibrierung nicht abrufbar — Ersatzwert (letzter Faktor vom …) für <Generatoren>`;
  in der Lernphase `ℹ️ Korrektur lernt neu — Unsicherheitsband aus den Tagen davor`. (2) **Ablauf im
  Rebuild:** `evaluateAccuracy()` läuft jetzt VOR den Prognosen (liest nur abgeschlossene Vortage),
  vorher danach — ein frisch berechnetes Übergangsband bzw. neu gelernte Residuen wirkten dadurch
  erst ab dem ZWEITEN Rebuild nach dem Update (ca. 6 h später), jetzt schon im ersten. (3)
  **Reihenfolge P10 ≤ p50 ≤ P90 garantiert:** Der Pegel q50 ist auf 0,5…2,0 begrenzt, die Band-Ränder
  q10/q90 auf 0,3…3,0 — dadurch konnte P10 über p50 (oder P90 darunter) landen; jetzt wird nachgezogen
  (Normalpfad Modus 1 und 2 und Übergangsband). Quellen mit eigenem Band (Solcast) behalten es, das
  Übergangsband überschreibt nur gleiche P10 = p50 = P90. (4) `fetchOpenMeteo()`/`calibrate()` sind
  `protected` statt `private` (Testnähte des Prüfstands, keine Verhaltensänderung). Neuer Prüfstand
  `tools/pruefstand/ausfall.php` (lokal): Timeout bei einem von drei Generatoren / bei allen (Prognose-
  und Kalibrier-Abruf), Cache 2,9 vs. 3,1 Tage, Status-Zeile, Log.
  **Wirkung nach dem Update:** Ein Modul-Update lädt die Instanz nur neu (die `ApplyChanges` startet den
  Timer, löst aber keinen Rebuild aus) — die gespeicherten Prognosen bleiben bis zum nächsten
  Rebuild (bis zu 6 h) unverändert. Danach einmal `PVF_Rebuild` (Formular-Button „Prognose jetzt neu
  berechnen“) → Band und Kalibrier-Cache wirken sofort.
  **Klarstellung zum Befund selbst:** Die zu niedrigen Werte (6,58 kWh statt ca. 34) stammten
  aus einem Rebuild des ALTEN Codes um 15:17 (Teilsumme, `generated` fehlte), nicht aus
  Build 116; ein Rebuild mit Build 116 lieferte heute 33,7 kWh.
- **Fix (PVPrognose): Lernfehler der Residuen-Korrektur, Modus „Pegel" (20.09.2026, Fund beim
  Nachrechnen der Kurvenform-Umstellung, Freigabe Dietmar über EMS).** Der Tages-Snapshot
  speicherte die bereits KORRIGIERTE Prognose, gelernt wurde Ist/Snapshot, dieses Verhältnis
  wurde danach aber wieder auf die ROHE Modellprognose multipliziert. Folge: Der Pegel glich
  einen konstanten Fehler nie voll aus. Die geschlossene Simulation mit den echten
  Modulfunktionen zeigt kein stabiles Halb-Ergebnis, sondern ein Kippen von Tag zu Tag
  zwischen „voll korrigiert" (1,00) und „unkorrigiert" (1/r); im Mittel Prognose/Ist =
  1/√r (Rohmodell 1,3 zu niedrig: Mittel 0,885, live bei Dietmar Bias −13 %). Jetzt: der
  Snapshot legt zusätzlich die rohe p50 ab (`p50raw`, intern, nicht im Vertrag von
  `GetSnapshot`), die Residuen werden gegen die rohe Prognose gelernt (Kennung `raw` an den
  Residuen) — Prognose/Ist bleibt danach ab Tag 10 stabil bei 1,000 (r = 0,5 / 0,7 / 1,3 /
  2,0). Der ausgelieferte Snapshot `p50` und `bias`/`mape` bleiben gegen die ausgelieferte
  Prognose. **Sicherheitsgeländer:** Pegel (q50) je Bucket auf 0,5…2,0 begrenzt (Band-Ränder
  q10/q90 weiter 0,3…3,0); Tage mit Wechselwetter (Interquartilsverhältnis p75/p25 der
  Slot-Verhältnisse > 3,0; an echten Daten: normale Tage 1,2-2,4, ein sehr dunkler Tag 4,2)
  zählen nur fürs Band, nicht für den Pegel (Median war schon robust, das Geländer schließt
  den Rest). **Übergang:** Residuen ohne `raw` (auch die aus Build ≤ 115) werden sofort
  ignoriert, Snapshots ohne `p50raw` zählen nur noch für Bias/MAPE (kein Rückgriff auf die
  korrigierte Kurve); die Korrektur lernt neu (erste Faktoren nach ca. 5-7 Tagen bei 15 min).
  Die PV-Prognose wird dadurch bei einem bisher zu niedrigen Rohmodell im Mittel höher (bei
  Dietmar ca. 13 %). `PVF_GetAccuracy()` additiv, Vertrag 1.1 → 1.2: `factorBasis` =
  `rawModel` (`factor` ist Ist / ROHE Modellprognose = die angewendete Korrektur, nicht
  Ist / ausgelieferte Prognose) und `levelCorrectionApplied` (true bei Modus 2: die
  ausgelieferte p50 enthält die Faktoren schon, nicht ein zweites Mal anwenden). Prüfstand
  `tools/pruefstand/lernschleife.php` (lokal). Banner „Neu in Version 0.20 (Build 116)".
- **Fix (PVPrognose): 15-/30-Minuten-PV-Kurve lag ca. 30 min zu früh (20.09.2026, Fund beim
  Prüfstand zur Zeitumstellung, Freigabe Dietmar über EMS).** `resample()` legte den
  Stunden-MITTELwert der Open-Meteo-Einstrahlung (Mittel über [h, h+1)) auf den Stunden-
  BEGINN h:00 und interpolierte dazwischen — die Kurve lief der Wahrheit dadurch ca. 30 min
  voraus (bis ca. 11 % Abweichung in Vormittagsfenstern) und erbte vor Sonnenaufgang Leistung
  aus der Nachbarstunde. Jetzt (nur Open-Meteo): Interpolation zwischen den Stundenmitten,
  danach je Stunde auf den Stundenmittelwert normiert — die Energie JEDER Stunde bleibt exakt
  erhalten (Abweichung 1e-13 W), eine Stunde mit Mittel 0 bleibt in allen Slots 0.
  Punktwert-Quellen bleiben unverändert (Forecast.Solar: Momentanleistung auf hh:00, 0 W zum
  Sonnenaufgangs-Zeitstempel; Solcast: zwei Halbstundenmittel um hh:00 gruppiert, also auf der
  Marke zentriert). 60 min unverändert. Prüfstand mit echten Kurven (beide Umstellungen,
  96 und 48 Slots): Schwerpunkt der Tageskurve gegen die Wahrheit 0,1 min statt 22,5 min
  (15 min) bzw. 15 min (30 min); Fenster 06-12 h Herbst 12,5 % → 0,0 %, Frühjahr 36,1 % →
  0,0 %; Tagesenergie unverändert. Die Tageskurve verschiebt sich sichtbar um ca. 30 min nach
  hinten (Morgen später, Abend später) — Hinweis im „Neu in Version"-Banner (0.20, Build 115).
  **Übergang der Prognosegüte:** Bias/Fehlerquote hängen an der Tagesenergie und laufen
  ohne Sprung durch. Die Tagesgang-Korrektur („Immer genauer werden") und
  `byDaylightFraction` werden aus Slot-Verhältnissen gelernt und waren auf die alte Kurvenform
  eingestellt: Snapshots und Residuen tragen jetzt eine Kurvenform-Kennung (`shape`); Residuen
  ohne/anderer Kennung werden sofort ignoriert (Prognose ohne Tagesgang-Korrektur statt
  doppelter Korrektur), Snapshots der alten Form zählen nur noch für Bias/MAPE. Neu lernen
  braucht mindestens 3 Tage mit neuer Form und je Bucket 20 Werte: bei 15 min ca. 5-7 Tage
  nach dem Update (der erste Snapshot in neuer Form ist der von Tag 2 nach dem Update), bei
  60 min entsprechend länger; vollständig nach 14 Tagen. `PVF_GetAccuracy()` additiv
  (Vertrag 1.0 → 1.1): `curveShape`, `slotLevelDays`, `slotLevelLegacyDays` als
  Übergangs-Marker (solange `slotLevelLegacyDays` > 0 oder `slotLevelDays` < 14, schwingt
  `byDaylightFraction` noch ein). Lastprognose ist nicht betroffen (keine Hochrechnung aus
  Stundenwerten).
- **Fix (PVPrognose, Lastprognose): Zeitumstellung — Wetterzeitstempel eindeutig, Energiefenster
  nach Wanduhr (20.09.2026, EMS-Anfrage zu 25.10.2026 = 100 und 28.03.2027 = 92
  Viertelstunden; kein Vertrags- und kein Rasterwechsel, `slots`/Array-Länge bleiben fest
  1440/Auflösung).** Code-Durchsicht ergab zwei echte Fehler, beide vor der ersten
  Umstellung (Abrufe ab ca. 22.10.2026) behoben:
  1. **Open-Meteo-Zeitstempel (PVPrognose).** Open-Meteo beschriftet ALLE Stunden einer Antwort
     mit einem festen UTC-Offset (dem zum Abrufzeitpunkt) — an der Archiv-API belegt: der
     Sonnenaufgang läuft über den Wechsel glatt weiter statt um 1 h zu springen. `omSlot()` las
     die Beschriftung als Wanduhr, ein 5-Tage-Fenster über die Umstellung hätte für die Tage
     danach eine um 1 h versetzte PV-Kurve geliefert (Oktober zu spät, März zu früh, ca. 4 Tage
     je Umstellung, auch im Day-Ahead-Snapshot der Prognosegüte). Jetzt `timeformat=unixtime`
     und Umrechnung in Ortszeit durch PHP (`omSlot(int $ts)`), für Prognose- und
     Kalibrier-Abruf. **Forecast.Solar:** Standard-Schlüssel sind lokale Zeitstrings ohne
     Offset (bei Umstellung mehrdeutig/lückenhaft, das Verhalten dort ist nicht prüfbar) —
     jetzt `time=utc` (ISO-Zeit mit Zone, `estimate/`-Pfad live geprüft, Zuordnung
     (Datum, Stunde) identisch zur bisherigen). Solcast lieferte schon Zeitzonen-Zeiten.
  2. **`GetEnergyWindow` (PVPrognose und Lastprognose).** Slotzeiten wurden als „Mitternacht +
     i · Slotsekunden“ in realen Sekunden gerechnet, die Slots sind aber Wanduhr-Slots: am
     Umstellungstag lag jeder Slot ab 02:00 um 1 h daneben (Fenster „Vorabend bis Morgen“ zählte
     die falschen Slots). Neu `integrateWindow()`: läuft über die reale Zeit und ordnet jeden
     Zeitpunkt seinem Wanduhr-Slot zu — die doppelte Stunde (25-h-Tag) zählt zweimal, die
     fehlende (23-h-Tag) gar nicht. Ein Nullprofil zählt weiter nicht als abgedeckt.
  **Prüfstand** neu, lokal (`tools/pruefstand/sommerzeit.php`, `tools/` ist bewusst nicht im
  Repo; ohne IP-Symcon lauffähig, echte Open-Meteo-Kurven beider Umstellungen als Fixtures):
  Sonnenaufgang-/untergangs-Slot an jedem Tag um den Wechsel gegen die echte Ortszeit; Fenster
  an 25.10.2026 (100 Viertelstunden) und 28.03.2027 (92) exakt gegen eine minutengenaue
  Wanduhr-Referenz, beide Module, 15 und 60 min, inkl. Fenster über die Umstellung; gegen die
  physikalische Wahrheit am Wechseltag (Vormittagsfenster Herbst 22,7 % → 4,7 % Fehler).
  **Bekannt, nicht behoben (unabhängig von der Umstellung):** `resample()` legt den
  Stundenmittelwert auf den Stundenbeginn statt die Stundenmitte, die 15-min-PV-Kurve läuft
  der Wahrheit dadurch ca. 30 min voraus (bis ca. 11 % Abweichung in Vormittagsfenstern) —
  Änderung würde jede Prognose verschieben, braucht eine eigene Entscheidung.
  **Offen (niedrige Priorität):** Lastprognose `integratedProfile()` bildet historische
  Umstellungstage bei 30/15 min im Raster „reale Taglänge / Slots“ statt nach Wanduhr ab
  (nur als einer von k Nachbarn wirksam).
- **Fix + Vertrag (PVPrognose, Lastprognose): Tageswechsel verschiebt jetzt die gespeicherten
  Tage selbst, Vertrag um `generated` ergänzt (19.09.2026, Nachtrag EMS-Sitzung).**
  Build 112 ließ `GetForecast()` nach Mitternacht das richtige Datum finden — wer die
  Variablen `PVF_Today`/`LFC_Today` aber DIREKT liest (Energiebilanz, andere Module), sah bei
  ausgefallenem Abruf bis zum nächsten erfolgreichen Rebuild weiter die Kurve von gestern als
  „heute". Neu: ein Timer verschiebt die fünf Tage 10 s nach jeder lokalen Mitternacht anhand
  ihres `date` (`RollDay()`, funktioniert ohne Wetter-API), `GetForecast()` holt es bei einem
  versetzten Treffer nach, und der Rebuild-Fehlerpfad tut es ebenfalls. Ein Offset ohne
  passende Quelle (der letzte Tag) bekommt eine ehrliche Leer-Prognose (`generated` = 0)
  statt einer falschen Kurve mit altem Datum.
  **Vertrag additiv:** Jede Tagesprognose trägt jetzt zusätzlich `generated` (Unix-Zeitstempel
  der Berechnung, `0` = Platzhalter ohne echte Daten) — daran erkennen Konsumenten das Alter.
  `date` (`Y-m-d`) gab es schon. `PVF_CONTRACT_FORECAST` 1.2 → 1.3, `LFC_CONTRACT_FORECAST`
  1.1 → 1.2 (Minor, rückwärtskompatibel; Konsumenten, die `generated` nicht kennen, ignorieren
  das Feld).
- **Fix (PVPrognose, Lastprognose): zu niedrige PV-Prognose bei wackligem Netz + Cache
  nach Mitternacht (19.09.2026, Fund EMS-Sitzung an Dietmars Heimanlage: Spitze 1,2 statt
  6,6 kW bei klarem Himmel).** Drei zusammenwirkende Ursachen, live an der Anlage
  nachvollzogen (Open-Meteo meldete für den Tag ~820 W/m², also klar — das Wetter war nicht
  schuld):
  1. `buildModel()` summierte still nur die Generatoren, deren Abruf gerade klappte. Bei
     Timeouts gegen Open-Meteo (jeder Generator ist ein eigener Abruf) blieb z. B. nur der
     kleine Generator (2,04 von 9,18 kWp = Faktor 0,22) übrig — gleiche Kurvenform, ein
     Fünftel der Leistung. Jetzt **alles oder nichts**: Schlägt ein Abruf fehl, wird das
     Modell verworfen und die zuletzt gültige, gespeicherte Prognose bleibt bestehen
     (Solcast-Generatoren ohne Resource-ID zählen weiter als „nicht konfiguriert", nicht
     als Ausfall).
  2. `GetForecast()` suchte den Cache nur im Ident des Offsets. Nach Mitternacht steht die
     „heute"-Prognose aber in `PVF_Tomorrow` (Datum passt nicht zu `PVF_Today`) — jeder
     Aufruf löste stattdessen einen Live-Abruf aus (bei Netzausfall im Sekundentakt
     10-s-Timeouts) und lieferte Null-/Teilwerte, obwohl die richtige Prognose gespeichert
     war. Jetzt wird nach **Datum** über alle fünf Speicher gesucht. Gleiche Änderung in
     Lastprognose (dort ohne Netzwerk, aber sonst teure Neuberechnung pro Aufruf).
  3. Nach fehlgeschlagenem Modellaufbau jetzt 2 Minuten Abruf-Pause (neues Attribut
     `PVF_ModelFailUntil`), damit externe Aufrufer (Dashboard, EMS) die Wetter-API nicht
     im Sekundentakt anrennen.
  Zusätzlich behoben: `Rebuild()` lud den Modellaufbau bisher **zweimal** (das erste Ergebnis
  wurde verworfen) — halbiert die Abrufe, relevant für das Tageslimit bei Forecast.Solar.
  Und `GetEnergyWindow()` meldete `coverage` 0, sobald die Prognose aus dem Cache kam
  (`modelCache` blieb dann leer); „echte Daten" wird jetzt an der Prognose selbst
  festgemacht (Tages-kWh > 0).
  Offen, nicht behoben: Warnungen „Ungültige Aggregation hour … Erwartet 11:00, Gefunden
  11:35:54" (18.09.) aus `measuredKwh()` — das ist eine beschädigte Stunden-Aggregation im
  Archiv der drei PowerVars (Kern-Meldung), nicht unser Code; bei Bedarf dort neu
  aggregieren.
- **Fix (Lastprognose, PVPrognose): seltene Warnung „Aggregation von Datensatz aus der
  Zukunft fehlgeschlagen" abgemildert (16.09.2026, Fund Beta-Tester somm, „kommt immer
  mal wieder").** Recherche im Symcon-Forum bestätigt: bekanntes, ungelöstes
  Symcon-Core-Verhalten — eine minimale Systemuhr-Korrektur (z. B. NTP-Sprung knapp
  nach einem Sekundenwechsel) kann einen archivierten Zeitstempel für einen winzigen
  Moment als „in der Zukunft" erscheinen lassen, auch wenn unsere eigene
  `clampEnd()`-Absicherung die Abfrage-Endzeit korrekt auf `time()` begrenzt hatte —
  keine offizielle Symcon-Lösung dokumentiert. `clampEnd()` in beiden Modulen jetzt mit
  2 Sekunden Sicherheitsabstand (`time() - 2` statt `time()`) statt exakt an der
  Sekundengrenze zu fahren — macht die Warnung seltener, kann sie aber (wie im
  Symcon-Forum bestätigt) nicht vollständig ausschließen, da die Ursache im
  Archiv-Kern liegt, nicht in unserem Code.
- **Aufräumen: veraltete Modul-Aliase entfernt (16.09.2026, Fund Beta-Tester Ghostraider).**
  Im Dialog „Instanz hinzufügen" tauchten pro Modul bis zu 4 Namen gleichzeitig auf
  (z. B. bei Lastprognose: „Last-Prognose", „Verbrauchsprognose", „Lastprognose",
  „NRG-Stack Lastprognose") — Reste aus früheren Namens-Iterationen (siehe
  Korrektur-Historie in CLAUDE.md), die die Auswahl unnötig unübersichtlich machten. Alle
  drei `module.json` jetzt auf je zwei Namen reduziert: den kanonischen Modulnamen
  (`Lastprognose`/`PVPrognose`/`Energiebilanz`, unverändert seit der Rename-Rückabwicklung)
  und den `NRG-Stack ...`-Alias für die Suche nach dem Verbundnamen. Rein kosmetisch — GUID,
  Prefix, Idents, Verträge und bestehende Instanzen unberührt.
- **Fix (Energiebilanz): Neuanlage der Instanz konnte mit „Konnte Instanz nicht erstellen"
  fehlschlagen (16.09.2026, Fund Beta-Tester Ghostraider).** Regression aus dem
  Referenz-Cleanup vom Vortag (siehe Eintrag unten): Während `IPS_CreateInstance()` die neue
  Instanz noch anlegt, ist sie durch diese „selbst gestartete Operation" belegt — ein
  `IPS_GetReferenceList()`-Aufruf in genau diesem Moment liefert dann `false` statt eines
  Arrays, und `foreach(false)` brach die komplette Erstellung ab (PHP-Warnung, Code -32603).
  Jetzt mit `is_array()`-Schutz: Ist die Rückgabe kein Array (Instanz noch in Erstellung, keine
  Referenzen zum Aufräumen vorhanden), wird die Schleife einfach übersprungen statt zu crashen.
  Wer die Instanz wegen dieses Fehlers mehrfach neu anzulegen versucht hat, findet im
  Objektbaum vermutlich mehrere unvollständige Energiebilanz-Instanzen — die bis auf die
  zuletzt erfolgreich erstellte können gelöscht werden.
- **Formular (Energiebilanz): Verhältnis zu NRG-Stack Dashboard erklärt (15.09.2026, mit
  Dashboard abgestimmt — Beta-Tester somm war unsicher, ob die beiden Modulverwaltungs-Karten
  sich überschneiden und ob er eines löschen kann).** Neuer Hinweis im Doku-Panel: Energiebilanz
  funktioniert eigenständig, NRGDashboard/NRGDashboardForecast ist eine optionale, zusätzliche
  Visualisierungsschicht obendrauf (konsumiert die Prognose nur als Quelle) — kein Ersatz, kein
  Grund zum Deinstallieren. Dashboard ergänzt spiegelbildlich einen Hinweis im eigenen Formular.
- **Fix (Energiebilanz): tote Objekt-Referenzen sammelten sich bei jedem `ApplyChanges()` an
  (15.09.2026, Fund Beta-Tester somm im Forum, Ursache von Dashboard code-verifiziert statt
  vermutet).** `RegisterReference()` lief für PV-/Last-Quelle (je 5 Tages-Variablen) und die
  beiden Ist-Wert-Variablen (bis zu 12 Referenzen), ohne die vorherigen zuerst über
  `UnregisterReference()` zu leeren — änderte sich die aufgelöste Quelle oder eine
  Ist-Wert-Variable (Reload, „Übernehmen", geänderte Instanz, gelöschtes Testobjekt), blieben
  die alten Referenzen für immer bestehen. Sichtbar wurde das über Community-Module wie
  „IntegrityCheck" (demel42), die `IPS_GetReferenceList()` auswerten — keine Fehlfunktion der
  Kachel selbst, aber ein echtes, wachsendes Datenleck. Jetzt: Referenzen werden vor dem
  Neuaufbau vollständig geleert, analog zum bereits korrekten Message-Cleanup direkt darüber.
  Live gegengeprüft (Dietmars Instanz: 12 Referenzen, alle gültig, keine Bereinigung nötig).
- **Formular: „🧡 Über dieses Modul"-Panel ergänzt (alle drei Module, 14.09.2026, Dietmars
  Auftrag via EMS — Formular-Konvention Punkt 5, verbundweit identischer Wortlaut).** Ganz
  unten, nach dem Forum-Hinweis, bewusst NICHT dismissible (Lizenz ist kein einmaliger
  Hinweis). Lizenztext-Link zeigt auf `beta` (nicht `main` — `main` trägt bei uns wie zuvor
  bei MeterHub noch die alte, dort nie aktualisierte MIT-Lizenz; die aktuelle PolyForm
  Noncommercial 1.0.0 steht nur auf `ems-integration`/`beta`, vorab geprüft statt blind
  verlinkt).
- **Formular: Doku-Panel/Feldhilfe bei PVPrognose nachgezogen (14.09.2026, Dietmars Bitte via
  EMS vor dem Store-Launch — zweiter Durchgang nach dem „Wozu dieses Modul?"-Panel).** Die
  Prognosegüte- und Unsicherheitsband-Erklärungen im Doku-Panel beschrieben noch den Stand vor
  der Tagesgang-Korrektur/Archivstörungs-Erkennung. Jetzt ergänzt: Sondereffekt- UND
  Archivstörungs-Ausschluss erwähnt, Hinweis dass die Residuen-Korrektur je Tagesabschnitt
  (8 Abschnitte Sonnenaufgang–untergang) statt für den ganzen Tag rechnet, Verweis auf
  `PVF_GetAccuracy($id)` für externe Auswertungen. Lastprognose/Energiebilanz geprüft, dort
  kein Nachholbedarf (keine der drei Funktionen existiert dort).
- **Formular: Neuinstallations-Simulation durchgeführt (14.09.2026, vor dem Store-Launch —
  letzter voller Durchgang war 28.07./Build 59, seitdem sehr viel passiert).** Ein echter Fund
  bei PVPrognose: Breitengrad/Längengrad hatten keinen Hinweis, dass sie auf die eigene Anlage
  gesetzt werden müssen — der generische Vorbelegungswert (49,0/9,0, irgendwo in Deutschland)
  hätte bei unverändert übernommen ein plausibel aussehendes, aber falsches Wetter für den
  falschen Ort geliefert, ohne dass ein Fehler sichtbar wird (genau das Muster, vor dem die
  Neuinstallations-Simulation warnt). Jetzt ein deutlicher ⚠️-Hinweis direkt über den Feldern.
  Bei Lastprognose zusätzlich die Breitengrad-Beschriftung präzisiert (niedrigeres Risiko —
  wirkt nur als Tageslänge-Proxy, kein direkter Wetterabruf). Restliche Formularfelder,
  Fabrikat-Nennungen (immer nur „z. B." bzw. echte Alternativen wie DWD/Meteoblue), Defaults
  (Selbstkalibrierung/Residuen-Korrektur aus, Quelle=kostenlos ohne Key) und eine Volltextsuche
  nach eigenen Objekt-/Variablen-IDs, PLZ/Adressen oder Vertragsnamen geprüft: keine weiteren
  Funde.

- **Formular: „👋 Wozu dieses Modul?"-Panel ergänzt (alle drei Module, 14.09.2026, Dietmars
  Auftrag via EMS — Formular-Konvention Punkt 0, Referenzimplementierung MeterHub).** Steht
  ganz oben, VOR dem „Was ist neu"-Banner, standardmäßig aufgeklappt, einmalig dismissible
  (eigenes `bool`-Attribut, nicht versionsgebunden wie das News-Panel — der Zweck eines
  Moduls ändert sich nicht mit jedem Release). Je Modul ein eigener, kurzer Text (2-3 Sätze):
  was das Modul tut, welchen Nutzen das stiftet, Verweis auf die beiden jeweils anderen
  Prognose-Suite-Module für benachbarte Bedürfnisse. Panel-Reihenfolge isoliert
  gegengeprüft (PurposeIntro immer vor News, unabhängig ob eins/beide/keins bereits
  bestätigt wurde).
- **Fix: Store-Checkliste Punkt 13 (Energiebilanz) — „Doppelpfeil-Einstellungen auf Standard
  zurücksetzen"-Button gab keine sichtbare Rückmeldung (14.09.2026, Store-Reife-Durchgang
  Punkte 1-13, Rest sauber).** `ResetStyle()` war `void` und der Formular-Button rief die
  Methode ohne `echo` auf — ein Klick sah aus, als wäre nichts passiert, obwohl alle
  Einstellungen zurückgesetzt wurden. Jetzt `string`-Rückgabe mit Bestätigungstext, Button
  ruft über `echo EFTILE_ResetStyle($id);` auf (Muster 1, wie die übrigen Rebuild-/
  Status-Buttons in allen drei Modulen bereits). Restliche Checkliste (1-2, 4-12) durchgegangen,
  keine weiteren Funde — insbesondere Punkt 5 (Variablenprofile) gegen die volle
  Erkenntnis-Quelle geprüft: betrifft nur den `profile`-Parameter von `RegisterVariableXXX()`
  (von IPS selbst schon nur bei Erstanlage angewendet), nicht das Aktualisieren einer
  privaten Profil-Definition wie bei Energiebilanz' `EFTILE.*`-Profilen — kein Fund, keine
  Änderung dort.
- **Fix: Store-Checkliste 9c — `ReadAttributeString()`/`ReadPropertyString()` nie ungecastet
  an `json_decode()`/`trim()` weiterreichen (13.09.2026, Store-Reife-Durchgang auf
  InverterHub-Hinweis, verbundweites Muster — dreimal unabhängig bei Tibber/OCPPHub/Dashboard
  aufgetreten).** Während die Instanz neu lädt (Kernel-Runlevel nicht `KR_READY`) liefern
  diese SDK-Aufrufe `false` statt eines Strings. In Energiebilanz (`declare(strict_types=1)`)
  hätte das einen `TypeError` ausgelöst und die Kachel-Aktualisierung abgerissen; in
  PVPrognose/Lastprognose (kein `strict_types`) wäre daraus statt eines Fehlers still eine
  leere/falsche Auswertung geworden. 16 Fundstellen (`json_decode()` in allen drei Modulen,
  `trim()` in PVPrognose/Lastprognose) mit `(string)`-Cast abgesichert. Isoliert unter
  `strict_types=1` gegengeprüft: ungecastet wirft `json_decode(false, ...)`/`trim(false)`
  nachweislich den beschriebenen `TypeError`, gecastet liefert beides den erwarteten sicheren
  Rückfall (`null`/`''`), von den bestehenden `is_array()`-Prüfungen ohnehin schon abgefangen.
  **Store-Checkliste 9d** (keine geparkten Instanzen mit Fehlerstatus > 200) geprüft:
  betrifft uns nicht — alle drei Module nutzen ausschließlich 102/104, keine
  Instanz-Verwaltungslogik.
- **Formular: „Was ist neu"-Panel bei Lastprognose und Energiebilanz ebenfalls nachgezogen
  (PFLICHT-CHECK, 13.09.2026 — auf Nachfrage geprüft, nachdem der Rückstand bei PVPrognose
  aufgefallen war).**
  - **Lastprognose:** Wortlaut zum Sondereffekt-Ausschluss geschärft — der Punkt versprach
    diese Funktion schon länger, sie war aber seit Einführung durch den EMS-Events-Wrapper-Bug
    (s. o.) unbemerkt fehlerhaft (schloss ALLE Tage aus statt nur die betroffenen). Jetzt
    korrekt als "deutlich robuster" beschrieben statt unverändert weiter das Ursprüngliche zu
    behaupten.
  - **Energiebilanz:** zwei fehlende Punkte ergänzt (Legende und „Ist"-Zeile im Tagesstreifen
    je einzeln ausblendbar, beide vom 26.08.2026, nie ins Panel aufgenommen).
  - Beide Panels erscheinen dadurch beim nächsten Formularaufruf erneut, auch wenn zuvor schon
    bestätigt.
- **Formular: „Was ist neu"-Panel (PVPrognose) nachgezogen (PFLICHT-CHECK-Rückstand behoben,
  13.09.2026).** Der Banner blieb seit mehreren Runden unverändert (Solcast-Fix, EMS-Wrapper-Fix,
  DST-Fix, Tagesgang-Korrektur, Archivstörungs-Fix, `PVF_GetAccuracy()` — keins davon stand drin).
  Jetzt aktuell: Solcast-Tageskontingent-Schutz, robustere Prognosegüte-Auswertung (Sondereffekte
  + Archivstörungen), Tagesgang-Korrektur, `PVF_GetAccuracy()`/`PVF_GetIntradaySnapshot()`. Ältere
  Punkte (Prognosehorizont, Plausibilitätskontrolle, `GetEnergyWindow()`) raus — die galten für die
  vorherige Runde und wurden bereits bestätigt.
- **Neu: Strukturierte Prognosegüte `PVF_GetAccuracy()` für EMS' netzdienlichen Baustein B1
  (Mittagsspitze, mit Dietmar abgestimmt, 13.09.2026).** Bislang gab es die Prognosegüte nur als
  Fließtext in `PVF_Accuracy`. Neuer Vertrag `PVF_CONTRACT_ACCURACY` (1.0): `days`,
  `excludedSpecialEvent`, `excludedArchiveFault`, `bias`, `mape`, `updated` sowie
  `byDaylightFraction` — dieselben 8 Tagesanteil-Buckets wie die Tagesgang-Residuen-Korrektur,
  je mit `factor` (Ist/Soll-Median) und Stichprobengröße `n`. Rein lesend, kein Wetter-Abruf.
  **Vorzeichen-Falle bewusst dokumentiert** (EMS' ausdrücklicher Wunsch): `bias` ist POSITIV bei
  zu hoher Prognose, `factor` ist GRÖSSER ALS 1 bei zu niedriger Prognose — entgegengesetzte
  Zählrichtung. `days`/`bias`/`mape` sind `null`/`0` ohne auswertbare Tage, ein einzelnes
  `factor` unabhängig davon `null` bei zu wenig Daten in genau diesem Bucket (< 20 Werte).
  `PVF_GetForecast($id, 0)['p10'\|'p90']` (bereits residuen-korrigiert) deckt zusätzlich EMS'
  Bedarf nach einer Unsicherheit für HEUTE ab — kein neuer Code dafür nötig, nur ein Hinweis.
  Sechs Fälle isoliert gegengeprüft (fehlende Daten, zu wenig Tage, gemischte Buckets mit
  `null`, gute und schlechte Güte, Vorzeichen-Gegenrichtung).
- **Fix (kritisch): Archivstörungs-Erkennung aus Build 93 war zu scharf und schloss auf Dietmars
  Instanz #22026 8 von 14 Tagen unnötig aus (live gefunden, 13.09.2026, direkt nach Aktivierung
  der Tagesgang-Korrektur).** Live nachvollzogen: um 20:00 zeigte JEDER der 14 Tage 36-131 W
  echte Resterzeugung (Zwielicht), obwohl das Modell dort schon Soll=0 ansetzt — `hasNightArtifact()`
  wertete das fälschlich als Archivstörung, weil es direkt an der Modell-Tageslichtgrenze prüfte,
  ohne Zwielicht-Toleranz. Zwei Korrekturen: (1) ein Slot gilt erst 90 Minuten nach
  Sonnenuntergang/vor Sonnenaufgang als "tiefe Nacht" (Zwielicht-Puffer); (2) erst zwei
  aufeinanderfolgende Slots über der Schwelle gelten als Störung, eine einzelne Zwielicht-/
  Rausch-Spitze nicht mehr. Die ursprüngliche 745-W-Störung vom 01.09. (lief bis 22:00, weit in
  die so definierte tiefe Nacht hinein) wird davon unberührt weiterhin erkannt. Sechs Fälle
  isoliert gegengeprüft, darunter exakt der live gefundene Fehlalarm und der ursprüngliche
  echte Fund. **Wirkung erst nach manuellem Modul-Update** (Symcon-Modulverwaltung, kein
  Selbst-Update) — bis dahin zeigt die Instanz weiterhin die zu vielen Ausschlüsse.
- **Formular: Hilfe-Knöpfe auf die überholte Verbund-Konvention umgestellt (Fund EMS-Sitzung,
  13.09.2026).** Die beiden `PopupButton`s bei der PV-Generatorliste (Spalten „Kalibrieren" und
  „Korrektur") zeigten noch „?" statt der Frage selbst — die Konvention wurde am 01.09.2026 nach
  Praxiseinsatz in MeterHub überarbeitet (Dietmars finale Entscheidung). Jetzt: Caption = volle
  Frage („Wann „Kalibrieren" ausschalten?"/„Was bedeutet „Korrektur"?"), `width` 460px/480px
  statt 70px, Popup-Titel identisch zur Frage, die vormals separate Kontext-Label neben dem
  Button entfernt (duplizierte sonst denselben Text). Rein optisch, keine Verhaltensänderung.
- **Neu: Untertägige Zusatz-Snapshots für eine spätere Day-Ahead-vs-Intraday-Auswertung
  (mit Dietmar priorisiert, nach der Tagesgang-Korrektur oben).** Bislang hielt
  `PVF_Snapshots` nur den frühesten (Day-Ahead-)Stand je Tag fest — EMS wollte für die
  Wetter-Bias-Frage wissen, ob sich der Prognosefehler mit kürzerem Vorlauf verringert,
  das ließ sich rückwirkend aber nicht mehr auswerten. Neues Attribut
  `PVF_IntradaySnapshots`: bei jedem Rebuild wird für jeden noch nicht erfassten,
  bereits erreichten Tageszeit-Checkpoint (06:00, 10:00) der dann aktuelle
  "heute"-Prognosestand zusätzlich gesichert, ohne den Day-Ahead-Snapshot zu berühren.
  Neue öffentliche Funktion `PVF_GetIntradaySnapshot($id,'Y-m-d','06:00'|'10:00')`
  (Vertrag `PVF_CONTRACT_FORECAST` additiv 1.1→1.2). Bei einem gröberen
  Rebuild-Intervall als dem Checkpoint-Abstand können mehrere Checkpoints in einem
  Durchlauf denselben (dann bereits etwas späteren) Stand erhalten — informativer
  Bestwert statt gar keiner Erfassung, kein Fehler. Sechs Fälle isoliert
  gegengeprüft (vor dem ersten Checkpoint, einzelner Checkpoint, beide Checkpoints
  nacheinander, bereits vollständig, grober Intervall, leerer Forecast). Wirkt nur
  vorausschauend — bestehende Tage ohne Zusatz-Snapshots bleiben leer, die
  Auswertung braucht ein paar Tage Vorlauf.
- **Verbessert: „Immer genauer werden"-Korrektur berücksichtigt jetzt den Tagesverlauf statt
  eines einzigen Faktors für den ganzen Tag (Fund EMS-Sitzung anhand #22026, 12.09.2026, mit
  Dietmar priorisiert).** Live nachvollzogen: an klaren Tagen wird morgens systematisch zu
  hoch, abends systematisch zu niedrig prognostiziert (04.09.: 07:15 Soll 818 W/Ist 159 W,
  19:15 Soll 145 W/Ist 236 W), während die Mittagsspitze exakt passt — vermutlich
  Horizont-/Bebauungsverschattung Richtung Osten und eine etwas bessere Abendlage als
  modelliert. Ein einziger globaler Korrekturfaktor mittelt Morgen- und Abendfehler
  gegenseitig weg und trifft dadurch keinen der beiden richtig. Die Residuen-Quantile
  (q10/q50/q90) werden jetzt für 8 Abschnitte der TAGESLICHT-SPANNE getrennt ermittelt
  (0 = Sonnenaufgang … 1 = Sonnenuntergang je Tag/Jahreszeit) statt für den ganzen Tag
  gemeinsam — bewusst auf dieser Achse statt der Uhrzeit, weil eine fixe Verschattung am
  Sonnenstand hängt, der sich mit der Jahreszeit auf der Uhrzeit-Achse verschiebt, auf der
  Tagesanteil-Achse aber stabil bleibt. Ein Abschnitt ohne ausreichende Datenbasis
  (< 20 Werte) bleibt unkorrigiert statt aus zu wenig Daten zu raten. Mit synthetischen
  14-Tage-Serien (Morgen-/Mittags-/Abendfaktor deutlich unterschiedlich) isoliert
  gegengeprüft: das Tagesgang-Profil erkennt und korrigiert alle drei Abschnitte richtig,
  während Nacht-Slots und datenarme Abschnitte unverändert bleiben. Die Anzeige in
  `PVF_Accuracy` zeigt jetzt die Bandbreite über den Tag („Tagesgang-Residuen ×a…×b")
  statt eines einzelnen Faktors.
- **Fix: Archivstörungen (gehaltene Messwerte) verfälschten die Prognosegüte unbemerkt
  (Fund: EMS-Sitzung bei der Verifikation einer Bias-Analyse für #22026, 12.09.2026,
  live nachvollzogen).** Am 01.09. hielt das Archiv drei Perioden auf einem konstanten
  Wert fest (u.a. 745 W von 18:45 bis 22:00 — nachts, obwohl das Modell dort Soll=0
  ansetzt), statt einer echten Messlücke. `measuredKwh()` summierte das ungeprüft in
  die Tages-kWh, die Prognosegüte für diesen Tag war dadurch um mehrere Prozentpunkte
  verzerrt. Neue Prüfung `hasNightArtifact()` in `evaluateAccuracy()` (PVPrognose):
  ist an einem Slot, an dem das Modell Soll=0 ansetzt (Sonne unten), trotzdem eine
  Leistung über 20 W gemessen, ist das physikalisch nur als Archivstörung erklärbar —
  der ganze Tag wird dann aus Bias/MAPE und aus der Residuen-Korrektur ausgeschlossen
  (neuer Zähler „X Tag(e) mit Archivstörung ausgeschlossen", analog zum
  Sondereffekt-Ausschluss). Die beiden Tages-Plateaus (2209 W, 4820 W) blieben davon
  bewusst unberührt, da echte, gleichförmige Bewölkung ähnlich aussehen kann und eine
  automatische Erkennung dort zu Fehlalarmen führen könnte. Logik mit fünf Fällen
  isoliert gegengeprüft (echte Störung, normaler Tag, Nachtrauschen, Dämmerungs-Slot,
  Grenzfall knapp über der Schwelle).
- **Doku: veralteter Kommentar „bis 7 zurück" korrigiert (Fund: EMS-Sitzung bei der
  Verifikation ihrer Prognosegüte-Analyse, 12.09.2026).** Die Auswertungsschleife in
  `evaluateAccuracy()` (Lastprognose + PVPrognose) läuft schon länger über 14 Tage statt 7;
  der Docstring war stehen geblieben. Rein kosmetisch, keine Verhaltensänderung.
- **Neu: „Ist"-Zeile im Tagesstreifen ausblendbar (Dietmar, 26.08.2026 — derselbe Gedanke
  wie eben bei der Legende, noch mehr Platz fürs Diagramm).** Neuer Schalter „‚Ist'-Zeile im
  Tagesstreifen anzeigen" (Doppelpfeil, Default an), direkt unter „Legende anzeigen". Wirkt nur
  auf die Anzeige unter Gestern/Heute — `ShowActualPV`/`ShowActualLoad` (gestrichelte Ist-Linie
  im Diagramm selbst) sind davon unberührt. Ausgeblendet fällt auch das „Soll"-Präfix weg (wie
  im Fall ganz ohne konfigurierte Ist-Werte), der freiwerdende Platz geht automatisch ans
  Diagramm (`computeCanvasHeight()` misst die tatsächliche Tagesstreifen-Höhe). Live verifiziert
  (Tagesstreifen-Höhe 39px→27px, Diagrammhöhe entsprechend gewachsen).
- **Fix: Solcast-Tageskontingent wurde beim Einrichten/Testen binnen Minuten aufgebraucht,
  danach dauerhaft HTTP 429 und Null-Prognose (Forum-Meldung cbeham, 30.08.2026).** Das
  Solcast-Gratiskonto erlaubt nur ~10 API-Abrufe pro Tag, und jede Neuberechnung kostete
  bisher einen Live-Abruf JE Generator — mehrfaches „Prognose jetzt neu berechnen" beim
  Einrichten (plus ggf. andere Skripte mit demselben Schlüssel) erschöpfte das Kontingent
  sofort; bei 429 lieferten wir zudem eine Null-Prognose statt der letzten gültigen.
  Dreifacher Fix in `fetchSolcast()`: (1) Antwort-Cache je Resource-ID für die Dauer des
  Berechnungsintervalls — wiederholte Neuberechnungen kosten keine Abrufe mehr; (2) bei
  HTTP 429 zwei Stunden Abkühlphase (kein sinnloses Anrennen gegen das Tageslimit) mit
  klarer Log-Meldung; (3) in beiden Fällen wird die letzte gültige Antwort weiterverwendet
  (stale-if-error) statt einer Null-Prognose. Neuer Formular-Hinweis erklärt das Kontingent
  und die Intervall-Empfehlung (bei 2 Generatoren und 6h-Intervall sind 8 von 10
  Abrufen/Tag weg — besser 8–12h). Ablaufsteuerung mit sechs Fällen isoliert gegengeprüft
  (frischer Cache, Abkühlphase mit/ohne Cache, 429→Abkühlphase, Erfolg→Abkühlphase-Ende).
- **Fix (kritisch): Prognosegüte blieb dauerhaft leer — `EMS_GetSpecialEvents`-Wrapper
  falsch gedeutet, ALLE Auswertungstage wurden still als Sondereffekt ausgeschlossen
  (Dietmars Frage „warum sehe ich keine Prognosegüte?", 27.08.2026, live diagnostiziert).**
  Das EMS liefert `{contractVersion, events: [...]}`, keine flache Event-Liste — der
  bisherige Code in `fetchSpecialEvents()` (LFC + PVF) iterierte aber über den Wrapper
  selbst. Der String `"1.0"` (contractVersion) wurde dabei in `dayHasSpecialEvent()` zu
  einem Pseudo-Event mit `from=0`/`to=0`, und `to=0` bedeutet „noch andauernd" → das
  Pseudo-Event überlappte JEDEN Tag seit Anbeginn der Zeit. Folge: Alle 14 Auswertungstage
  ausgeschlossen, `LFC_Accuracy`/`PVF_Accuracy` dauerhaft „Noch keine auswertbaren Tage" —
  obwohl die Snapshots (live geprüft: 10 Tage mit plausiblen kWh-Werten) längst vorlagen.
  Der Ausschluss war unsichtbar, weil die Leer-Meldung den Ausschluss-Zähler verschluckte.
  Dreifacher Fix: (1) Version wird auf Wrapper-Ebene geprüft, zurückgegeben wird
  `events['events']` (flache Alt-Liste bleibt als Rückfall lesbar); (2) `dayHasSpecialEvent()`
  wertet nur noch echte Event-Objekte mit realem Startzeitpunkt (`from > 0`); (3) die
  Leer-Meldung nennt jetzt die Anzahl ausgeschlossener Tage mit, damit dieser Fehlermodus
  nie wieder unsichtbar ist. Fix-Logik mit fünf Fällen isoliert gegengeprüft (Live-Wrapper
  leer, echtes Event, andauerndes Event, fremde Major, flache Alt-Liste). Betrifft auch die
  Residuen-Korrektur („immer genauer werden"): deren Datenbasis wurde durch denselben
  Ausschluss mit leergeräumt — nach dem Update füllt sie sich ab dem nächsten Rebuild.
- **Fix: Zeitumstellung (23h-Tag im März, 25h-Tag im Oktober) verzerrte Archivauswertungen
  in allen drei Modulen (Fund: verbundweite DST-Prüfung, Dashboard, 26.08.2026).** Mehrere
  Funktionen bildeten Stundenzeilen des Archivs per `date('G', $timestamp)` auf einen
  24er-Slot-Index ab und begrenzten den Tag mit `$start + 86400 - 1` — an den zwei
  Umstellungstagen im Jahr real falsch: im Oktober kommt Wanduhr-Stunde 2 zweimal vor
  (Sommerzeit, dann nochmal danach), `date('G')` liefert für beide „2", die zweite Archivzeile
  überschrieb die erste bisher stillschweigend (eine reale Stunde Messdaten ging verloren);
  zusätzlich schnitt die feste Tagesgrenze am 25h-Tag die letzte reale Stunde ab bzw. ragte am
  23h-Tag (März) 1h in den Folgetag hinein. Betraf `Energiebilanz::readMeasured()`
  (Ist-Anzeige/-kWh), `Lastprognose::dayProfile()`/`integratedProfile()` (**die historischen
  k-NN-Trainingsprofile** — ein Umstellungstag unter den nächsten Nachbarn hätte die
  Prognose leicht verfälscht), `PVPrognose::measuredProfile()` (Selbstkalibrierung) und
  `measuredKwh()` (Prognosegüte-Auswertung, ~14 Tage Nachlaufeffekt). Fix: Tagesgrenzen jetzt
  über `strtotime('tomorrow', $start)` (DST-sicher, PHP rechnet in Kalendertagen statt
  Sekunden) statt fester `86400`-Arithmetik; kollidierende Stundenzeilen werden gemittelt
  statt überschrieben/verdoppelt; Tagesoffset-Berechnungen normieren zuerst auf lokale
  Mitternacht, bevor durch 86400 geteilt wird. Live isoliert gegengeprüft (simulierter
  25h-Archivtag: Kollisions-Slot enthielt vorher nur eine von zwei realen Stunden, jetzt
  korrekt gemittelt; Tagesgrenzen-Berechnung lieferte exakt 82800s/86400s/90000s für
  März-Tag/Normaltag/Oktober-Tag).
- **Fix: „Jetzt"-Linie in der Energiebilanz-Kachel sprang an der Zeitumstellung im Oktober
  kurz zurück (weiterer Fund derselben DST-Prüfung).** Die Position nutzte die rohe
  Wanduhr-Stunde (`getHours()+getMinutes()/60`) — in der wiederholten Stunde nach der
  Umstellung wäre die Linie kurzzeitig rückwärtsgesprungen statt weiterzuwandern. Jetzt aus
  dem tatsächlich vergangenen Anteil des lokalen Kalendertags berechnet (monoton, an einem
  normalen 24h-Tag rechnerisch identisch zur alten Formel — isoliert verifiziert). Rein
  kosmetisch (die Kurven selbst waren nie betroffen), aber jetzt sauber statt „fast richtig".
- **Neu: Legende der Energiebilanz-Kachel ausblendbar (Forum-Wunsch hfichtinger, 26.08.2026:
  wollte mehr Diagrammfläche).** Dietmar wollte das nicht als neuen Standard, deshalb ein
  Schalter „Legende anzeigen" (Doppelpfeil, Default an) statt einer festen Verhaltensänderung —
  jeder entscheidet selbst. Ausgeblendet gibt die Legende ihren Platz vollständig ans Diagramm
  ab (`computeCanvasHeight()` berücksichtigt das explizit, nicht nur über die vom Browser bei
  `display:none` ohnehin gemeldete Höhe 0 — deren CSS-Margins liefert `getComputedStyle()`
  weiterhin, deshalb die explizite Prüfung). Live mit beiden Engines verifiziert (Diagrammhöhe
  wuchs im Test von 243px auf 284px beim Ausblenden).
- **Neu: Lastprognose- und PVPrognose-Formulare folgen jetzt ebenfalls der verbundweiten
  Formular-Konvention** (gleiches Muster wie eben bei Energiebilanz eingeführt). Dismissibler
  „🆕 Neu in Version 0.20"-Banner (Prognosehorizont 5 Tage, laufende Plausibilitätskontrolle,
  je Modul ein weiterer Punkt: Sondereffekt-Ausschluss bei der Last, `GetEnergyWindow()` bei
  PV), dauerhafte Versionszeile im Doku-Panel, Symcon-Forum-Hinweis (derselbe Thread wie bei
  Energiebilanz) — alle drei Module der Suite sind damit einheitlich.
- **Symcon-Forum-Link im Energiebilanz-Formular eingetragen** (von Dietmar genannt):
  https://community.symcon.de/t/beta-tester-gesucht-energieprognose-last-pv-prognose-fuers-ems/144125
  — der vorbereitete, dismissible Forum-Hinweis-Baustein aus der letzten Änderung ist damit sichtbar.
- **Neu: Energiebilanz-Konsolenformular folgt jetzt der verbundweiten Formular-Konvention
  (SUITE.md „Einheitliche Formular-Optik") — Dietmar, 26.08.2026.** Dismissibler „🆕 Neu in
  Version 0.20"-Banner ganz oben (fasst die letzten Änderungen zusammen: 5-Tage-Horizont +
  Scroll, Doppelpfeil-Einstellungen, P10/P90 im Tooltip, automatische Diagrammhöhe), dauerhaft
  sichtbare Versionszeile im „📖 Dokumentation & Hilfe"-Panel, Symcon-Forum-Hinweis-Baustein
  vorbereitet (erscheint erst, sobald der Thread-Link eingetragen ist — kein geratener Link).
  Bislang war dieser Umbau verbundweit erst angekündigt, nicht umgesetzt; Lastprognose/
  PVPrognose folgen bei Gelegenheit nach demselben Muster.
- **Vereinfacht: „Diagrammhöhe"-Einstellung entfernt — die Kachel füllt jetzt
  automatisch die tatsächlich verfügbare Höhe (Dietmar, 26.08.2026: "bräuchte
  es diese Einstellung überhaupt nicht, wenn man die Diagrammhöhe als den Rest
  zwischen oben und unten definieren würde").** Statt einer manuell zu
  pflegenden Pixelzahl misst `module.html` jetzt clientseitig die tatsächlich
  verfügbare Kachelhöhe (WebFront: vom Nutzer per Ziehen bestimmt) und zieht
  den fest reservierten oberen Rand (IPS-Instanzname) sowie Legende und
  Tagesstreifen (deren tatsächlich gerenderte, nicht geschätzte Höhe) ab — die
  bestehenden Abstände zwischen den Elementen bleiben dabei unverändert.
  Variable+Profil einer laufenden Installation werden beim nächsten Neustart
  automatisch aufgeräumt. Zwei kleine Tooltip-/Anzeige-Korrekturen dabei
  mitgenommen: kein P10–P90 mehr bei PV im Tooltip (die PV-Prognose ist
  physikbasiert, keine k-NN-Quantile wie bei der Last — dort bleibt es), und
  der linke Scroll-Pfeil sitzt jetzt hinter der Y-Achsen-Beschriftung statt
  sie zu überdecken. Live bei mehreren Kachel-Höhen (420px/700px Viewport)
  verifiziert — Diagramm füllt exakt den verfügbaren Platz.
- **Verbessert: Scroll-Hinweis deutlich sichtbarer, jetzt auch links; „jetzt"-Linie
  rot (Dietmars Feedback zum eben gebauten Pfeil).** Der reine Text+Schatten-Pfeil
  war auf dunklem Kachel-Hintergrund kaum zu erkennen — jetzt eine kleine runde
  Chip-Fläche (Hintergrund/Textfarbe dynamisch aus den Theme-Farben der Kachel),
  deutlich höhere Deckkraft. Zusätzlich ein zweiter Pfeil links, der erscheint,
  sobald man nach rechts gescrollt hat (vorher gab es nur rechts einen Hinweis
  auf weiteren Inhalt, keinen zurück). Die gestrichelte „jetzt"-Linie (heutiger
  Zeitpunkt) ist jetzt fest rot statt neutralem Grau, für beide Engines. Live mit
  beiden Engines verifiziert (Chip erscheint/verschwindet korrekt an beiden
  Rändern, rote Linie sichtbar in ECharts und Highcharts).
- **Neu: „(heute +N)" hinter dem Datum im Tagesstreifen (Dietmar, 26.08.2026).**
  Ergänzt die Datumsanzeige der letzten Änderung, z. B. „Do 27.08. (heute +1)" —
  macht den Abstand zu heute auf einen Blick klar, ohne Wochentage im Kopf zählen
  zu müssen.
- **Neu: Datum statt „Morgen"/„Übermorgen"/„Tag 4"/„Tag 5" im Tagesstreifen der
  Energiebilanz-Kachel, dezenter Scroll-Hinweis (Forum-Feedback hfichtinger,
  26.08.2026).** „Heute" bleibt als Ankerpunkt ein Wort, ab „Morgen" steht jetzt
  Wochentag+Datum (z. B. „Do 27.08."), damit der Bruch zu den bisher generischen
  „Tag 4"/„Tag 5" wegfällt. Zusätzlich: ein dezenter „›"-Pfeil rechts im Diagramm
  zeigt jetzt an, wenn noch mehr Tage außerhalb des sichtbaren Bereichs folgen
  (hfichtinger: „war etwas tricky das scrollen herauszufinden") — blendet sich
  aus, sobald man ganz durchgescrollt hat, kein dauerhaftes Element und keine
  erneute sichtbare Bildlaufleiste. Technische Notiz: `position:sticky` für den
  Pfeil (analog zur Y-Achsen-Überlagerung) funktioniert hier NICHT symmetrisch
  (die statische Ausgangsposition eines `width:0`-Blocks liegt immer links) —
  stattdessen sitzt der Hinweis außerhalb des Scroll-Rahmens direkt in der
  Kachel, vertikale Position wird aus der tatsächlichen Chart-Höhe berechnet.
  Live mit beiden Engines verifiziert (erscheint bei mehr Inhalt, verschwindet
  am Scroll-Ende, bleibt aus bei genau 3 Tagen ohne Scroll-Notwendigkeit).
- **Fix: X-Achsen-Zeitbeschriftung in Highcharts weiterhin abgeschnitten
  (Dietmars Feedback — der vorige Fix hatte nur die ECharts-Seite bzw. den
  Abstand zum Tagesstreifen behoben, nicht die eigentliche Ursache in
  Highcharts).** Live vermessen (`labelGroup.getBBox()`): Highcharts platziert
  die Zeitbeschriftung trotz `tickLength:0` mit einem eigenen, nicht direkt
  einstellbaren Innenabstand — der ragte bei uns ca. 5px über die per
  `marginBottom` reservierte Höhe hinaus und wurde vom Kachel-Rand
  abgeschnitten. Jetzt `xAxis.labels.y` explizit gesetzt (statt Highcharts'
  Auto-Platzierung zu vertrauen) plus etwas mehr Rand allgemein (unterer
  Plotbereich-Rand 22→28px, wirkt auf beide Engines). Live mit Highcharts bei
  scale 1 und 1.4 verifiziert (Zeiten „00 03 06 …" vollständig lesbar).
- **Fix: Tagesstreifen (Gestern/Heute/…) rückte 5px näher an die X-Achsen-
  Zeitbeschriftung, weil die zu eng beieinander lagen und dadurch schlecht
  auseinanderzuhalten waren (Dietmars Feedback).** `#days`-Abstand zum Chart
  von 6px auf 11px erhöht.
- **Neu: alle Einstellungen der Energiebilanz-Kachel jetzt hinter dem Doppelpfeil
  (WebFront), nicht mehr nur in der Konsole (Dietmar, 26.08.2026: "Bau alles um").**
  22 bisherige Konsolen-Properties (Tage, Ist-Anzeige, Farben, Schriftart/-größe,
  Diagramm-Engine, Glättung, Band, Gitter, Y-Achse fest, Archiv-Cache …) sind jetzt
  echte Instanz-Variablen mit `EnableAction()` — Fund aus Dashboards Hydraulikschema-
  Muster (SUITE.md Punkt 10): eine aufgezogene Kachel zeigt nie das eigene Kachel-HTML,
  aber automatisch die Standardansicht der Instanz-Variablen als Schalter/Dropdown/
  Zahlenfeld. Neue `EFTILE.*`-Variablenprofile für die Auswahlfelder, `~HexColor` für
  die drei Farben. Nur die vier Quell-/Variablenauswahl-Properties (PV-/Lastprognose-
  Instanz, Ist-Leistungsvariablen) bleiben Konsolen-Properties — SelectInstance/
  SelectVariable gibt es nicht als Doppelpfeil-Variable. Bestehende Einstellungen
  (z. B. Days=5) werden beim ersten Start nach dem Update automatisch aus der alten
  Konfiguration übernommen (`legacyValue()`/`legacyIntValue()`, liest die rohe
  Instanz-Konfiguration statt der nicht mehr registrierten Property), nicht auf den
  Modul-Default zurückgesetzt. `ResetStyle()` (Konsolen-Button) setzt jetzt per
  `SetValue()` auf die Variablen zurück statt per `UpdateFormField()` auf Formularfelder.
  form.json entsprechend gekürzt (nur noch Quellen/Ist-Variablen + Dokumentation).
- **Fix: Y-Achse/X-Achse bei skalierter Kachel nicht mehr abgeschnitten + P10/P90 im
  Tooltip (Dietmars Folge-Feedback zur eben gefixten Y-Achsen-Überlagerung).** Die neue
  `#yAxisOverlay` und die vereinheitlichten Plotbereich-Ränder waren als feste, unskalierte
  Pixelwerte hinterlegt (`PLOT_TOP=8`/`PLOT_BOTTOM=22` usw.) — bei einer über `scale` größer
  eingestellten Kachel wuchs die Schrift mit, der reservierte Rand aber nicht: Die
  „kW"-Beschriftung wurde von `#scrollWrap`s `overflow-y:hidden` abgeschnitten (negativer
  Top-Offset), die X-Achsen-Zeitbeschriftung unten zu eng zum sauberen Rendern. Jetzt
  skalieren alle vier Ränder mit `D.scale` (`plotMetrics()`), die „kW"-Beschriftung sitzt
  mittig im oberen Rand statt an einem festen Negativ-Offset. Zusätzlich zeigt der Tooltip
  jetzt neben PV/Verbrauch (P50) auch die Unsicherheitsspanne P10–P90 in kW an (auf Wunsch,
  unabhängig vom sichtbaren Unsicherheitsband). Live mit beiden Engines bei `scale:1.4`
  verifiziert (keine Abschneidung mehr, Tooltip zeigt „PV: 4.50 kW (P10–P90 3.15–5.85 kW)").
- **Fix: Y-Achse (kW) bleibt beim Horizontalscrollen der Energiebilanz-Kachel sichtbar
  (Dietmars Folge-Feedback zur Legende/zum Scrollbalken).** Bisher zeichneten beide Engines
  ihre Achsenbeschriftung als Teil des breiten, scrollenden Chart-Canvas — sie lief beim
  Scrollen mit weg, genau wie zuvor die Legende. Fix: eigene, schmale `#yAxisOverlay` mit
  `position:sticky` links im Scroll-Rahmen (analog zur externen `#legend`), berechnet 5
  gleich verteilte Marken (0..`yMax`) + „kW"-Beschriftung rein aus den Daten. Damit das
  pixelgenau auf den echten Gitterlinien sitzt, erzwingen jetzt beide Engines identische
  Plotbereich-Ränder (`PLOT_LEFT/RIGHT/TOP/BOTTOM`, vorher hatte Highcharts eigene
  `spacingTop/Bottom` statt ECharts' `grid`-Maße) und teilen sich `yMax`/Sichtbarkeit
  (`D.pvVis`/`D.loVis`) aus derselben `prepData()` statt sie je Engine separat zu berechnen —
  eigene Achsenbeschriftung/-titel beider Engines dafür ausgeblendet (Gitterlinien bleiben).
  Live im Browser mit beiden Engines verifiziert (Mock-Daten, 6 Tage, Y-Achse bleibt links
  stehen und fluchtet mit den Gitterlinien über die gesamte Scroll-Breite).
- **Fix: Legende überdeckte sich nicht mehr selbst beim Scrollen, Scrollbalken versteckt
  (Dietmars Feedback zum Scroll-Feature von eben).** Highcharts zeichnete seine Legende bisher
  INNERHALB des Chart-Canvas (`legend.align:'right'`) — der wurde beim Horizontalscrollen jetzt
  breiter als der Rahmen und die Legende scrollte mit weg. Beide Engines nutzen jetzt dieselbe
  externe `#legend` (außerhalb von `#scrollWrap`, bleibt beim Scrollen sichtbar/klickbar) —
  ECharts nutzte die ohnehin schon, Highcharts' eingebaute Legende ist jetzt `enabled:false`.
  Zusätzlich der horizontale Scrollbalken per CSS versteckt (`scrollbar-width:none` /
  `::-webkit-scrollbar{display:none}`) — überdeckte sonst die Ist-Werte-Zeile am unteren Rand;
  Scrollen per Touch/Trackpad/Klick-Ziehen bleibt uneingeschränkt möglich. Live im Browser mit
  beiden Engines verifiziert (Mock-Daten, 6 Tage, Legende bleibt beim Scrollen stehen,
  Aus-/Einblenden per Legenden-Klick funktioniert weiterhin).
- **Neu: horizontales Scrollen in der Energiebilanz-Kachel bei mehr als 3 Tagen.** Bis 3 Tage
  passen wie bisher unverändert in den Kachel-Rahmen; darüber werden Diagramm und Tagesstreifen
  proportional breiter (`renderW`, an `#scrollWrap` mit `overflow-x:auto`) statt sich
  zusammenzuquetschen — beide bekommen exakt dieselbe berechnete Breite, damit Tagesgrenzen
  pixelgenau fluchten. Funktioniert für beide Diagramm-Engines (ECharts `resize()`, Highcharts
  `chart.width` in `update()`). Auslöser: mit 5 Tagen Horizont (Prognose-Erweiterung von eben)
  quetschten sich zuvor alle 6 Tage (inkl. Gestern) unlesbar in dieselbe feste Breite.
- **Neu: `EFTILE_GetDaysData($id)` — style-freier Datenzugriff für NRGDashboard.** Dietmar hat
  entschieden, dass die Visualisierung der Energiebilanz-Kachel künftig als eigenständiges
  Dashboard-Modul entsteht, statt mit dem Tagesplan zu verschmelzen — Prognoseberechnung bleibt
  bei uns, Darstellung wandert (Verbund-Muster wie HeishaMon/EMS). `GetFullUpdateMessage()` in
  `buildDaysData()` (reine Daten) + Style-Merge (nur für die eigene Kachel) aufgeteilt. Der neue
  öffentliche Aufruf liefert dasselbe `days[]`-Format wie die eigene Kachel intern nutzt, aber
  IMMER vollständig — vollen 5-Tage-Horizont, „Gestern", Ist-Überlagerung — unabhängig von den
  Anzeige-Einstellungen dieser Instanz; der Konsument entscheidet selbst, was er zeigt.
  `contractVersion` 1.0, eigenständig versioniert.
- **Prognose-Horizont von 3 auf 5 Tage erweitert (Forum-Wunsch, mit EMS und Dashboard
  abgestimmt).** `LFC_/PVF_GetForecast($id, $offset)` akzeptieren jetzt Offset 0..4 statt 0..2,
  `LFC_/PVF_GetEnergyWindow()` deckt entsprechend bis zu 5 Tage ab. Technisch geprüft statt
  angenommen: Open-Meteo (bis 16 Tage), Forecast.Solar (bis 8 Tage über den bisher ungenutzten
  `limit`-Parameter), Solcast (bis 14 Tage) tragen das alle. Bei Last-Prognose ist 5 Tage exakt
  die Grenze der kostenlosen OpenWeatherMap-Anbindung im Auto-Modus (3h-Raster, hart limitiert) —
  kein Wunschwert, sondern die von der kostenlosen Quelle vorgegebene Decke; darüber hinaus greift
  ohnehin die schon vorhandene Klimatologie-Rückfallebene. Neue Statusvariablen `LFC_/PVF_Day3`,
  `LFC_/PVF_Day4` (+ kWh-Varianten, + `LFC_WPkWhDay3/4`) — bestehende Today/Tomorrow/DayAfter-Idents
  bewusst unverändert (Archivhistorie bleibt erhalten). Manueller Tagesmittel-Modus (Last-Prognose)
  bekam zwei weitere Temperatur-Eingabefelder. Energiebilanz-Kachel kann jetzt bis zu 5 Tage
  anzeigen (Default bleibt 3 — mehr Tage in fester Breite überladen sonst die Darstellung; die
  Dashboard-Sitzung übernimmt die Visualisierung mittelfristig mit scrollbarer Zeitachse).
  `contractVersion` beider Module 1.0→1.1 (additiv, mit EMS abgestimmt, kein Major-Bruch —
  bestehende Aufrufe mit Offset 0-2 liefern unverändert dieselben Werte).
- **Doku-Klarstellung (PV-Prognose, Forum-Feedback von hfichtinger/Bricoleur): Selbstkalibrierung
  wirkt nur bei Open-Meteo.** Beobachtung eines Beta-Testers: Forecast.Solar schätzt spürbar
  konservativer (niedriger) als Open-Meteo. Das ist kein Bug — verschiedene Quellen haben
  unterschiedliche systematische Tendenzen —, aber die Selbstkalibrierung (`PVF_Calibrate`)
  greift technisch nur bei Open-Meteo (ihre Vergangenheits-Basis nutzt dessen Reanalyse-API;
  Forecast.Solar bietet keine vergleichbare Historie). Der bereits vorhandene, quellen-
  unabhängige Ausweg — Residuen-Modus „Band + Pegelkorrektur" (vergleicht Snapshot gegen Ist,
  unabhängig von der Quelle) — war dafür nicht klar genug dokumentiert. Hinweistext ergänzt.
- **Fix (Performance): `LFC_GetForecast()`/`PVF_GetForecast()` rechneten bei JEDEM externen
  Aufruf komplett neu, statt den von `Rebuild()` bereits berechneten Stand zu nutzen.**
  Fund aus der PVMonitor/Dashboard-Sitzung (langsamer Tagesplan-Reiter): Last-Prognose
  durchsuchte dabei bis zu `LFC_LookbackDays` (Default 365) Kandidatentage mit je einem
  Archivzugriff, PV-Prognose löste bei jedem Aufruf frische Live-API-Calls aus (Open-Meteo/
  Forecast.Solar/Solcast — Letzteres ratenbegrenzt) — `$modelCache` half nur innerhalb EINER
  Skriptausführung, nicht über separate externe Aufrufe hinweg. Beide `GetForecast()` lesen
  jetzt zuerst den bereits in `LFC_/PVF_Today/Tomorrow/DayAfter` zwischengespeicherten Stand
  (gültig solange dessen `date`-Feld zum angefragten Offset passt), die teure Berechnung
  (`computeForecast()`) läuft nur noch in `Rebuild()` selbst und beim allerersten,
  noch ungecachten Aufruf.
- **Neu: Button "🔄 Übernehmen erzwingen (ohne Formularänderung)" in allen drei Modulen**
  (EMS-Angebot, optional). Ruft direkt `IPS_ApplyChanges($id)` auf — praktisch nach jedem
  Modul-Update, ohne dass erst ein Formularfeld angefasst werden muss. Kein `SetProperty` im
  `onClick`, daher kein Verstoß gegen die Store-Review-Regel „keine Selbstpersistenz in
  Formular-Buttons" — persistiert nichts Ungespeichertes.
- **Sichtbare Rückmeldung bei jeder Aktion (verbindliche Verbund-Konvention, 20.08.2026).**
  Der "Prognose jetzt neu berechnen"-Button gab in beiden Modulen (LFC/PVF) bislang keine
  sichtbare Rückmeldung — `Rebuild()` lief serverseitig korrekt, aber ohne `echo` im `onClick`
  sah man ohne Formular-Neuöffnen nicht, dass etwas passiert war. `Rebuild()` gibt jetzt einen
  Ergebnistext mit ✅/⚠️/⛔-Präfix zurück (identisch zu dem, was `LFC_/PVF_Status` speichert),
  `onClick` ruft `echo LFC_Rebuild($id)`/`echo PVF_Rebuild($id)`. Der Intervall-Timer ruft
  dieselbe Methode weiterhin auf und ignoriert den Rückgabewert, keine Verhaltensänderung dort.
  Die anderen Buttons ("Status anzeigen", "…morgen (JSON) ausgeben") hatten bereits `echo` —
  „Status anzeigen" war laut EMS sogar das Vorbild für die neue Konvention. Energiebilanz'
  „Darstellung auf Standard zurücksetzen" bleibt unverändert: `ResetStyle()` schreibt per
  `UpdateFormField()` direkt in die betroffenen Formularfelder zurück, die sichtbare Änderung
  aller 14 Felder ist die Rückmeldung selbst.
- **README-Badges (Verbund-Konvention, 18.08.2026).** Badge-Zeile direkt unter der
  H1-Überschrift in allen vier READMEs (Suite + 3 Module): Symcon, Modul-Version,
  Symcon-Mindestversion, Lizenz, PayPal — nach EMS' Referenzvorlage. Check-Style-CI-Badge
  bewusst noch NICHT dabei: das GitHub-Token hat den `workflow`-Scope nicht, ein
  `.github/workflows/`-Push wird von GitHub abgelehnt. SUITE.md-Regel befolgt (kein
  vorgetäuschtes CI-Badge ohne echte CI) — Workflow + Badge folgen, sobald der Scope da ist.
- **Fix: Plausibilitätskontrolle (Lastprognose) meldete optionale Lasten fälschlich als
  "kaputt".** Die 48h-Schwelle passt für den Hausverbrauch (schwankt immer), aber nicht für
  Abzugsliste/WP-Geräte (Wallbox, Wärmepumpe/Klima) — die dürfen legitim wochenlang inaktiv
  sein (kein Ladevorgang, Saison ohne Heizen/Kühlen). Live gefunden: eine kaum genutzte
  Wallbox stand seit 3 Wochen konstant bei 0 kW, wurde fälschlich als Ausfall gemeldet.
  Hausverbrauch bleibt bei 48h, Abzugsliste/WP-Geräte jetzt 30 Tage.
- **Neu: laufende Plausibilitätskontrolle in beiden Modulen (Dietmars Vorschlag, 09.08.2026).**
  `checkDataPlausibility()` läuft bei jedem `Rebuild()` automatisch mit — kein separater
  Zeitplan/Cron nötig, nutzt den ohnehin vorhandenen Intervall-Timer. Prüft, ob die für
  Prognose/Kalibrierung genutzten Messwerte (PV: PowerVar je Generator; Last: Hausverbrauch,
  Abzugsliste, WP-Geräte) innerhalb der letzten 48 Stunden mindestens einmal einen echten
  Wertewechsel hatten. Anders als `unloggedVars()` (prüft nur die Konfiguration) erkennt das
  auch eine zur Laufzeit ausgefallene Quelle, die weiter als archiviert gilt, aber keine
  frischen Werte mehr liefert (z. B. eine abgebrochene Modbus-Verbindung) — genau die
  Fehlerklasse, die am 09.08.2026 zwei Wochen unbemerkt blieb, bis der Vergleich Soll/Ist von
  Hand angestoßen wurde. Auffälligkeiten erscheinen als ⚠️ direkt im Status, sichtbar ohne
  eigene Statistik-Auswertung.
- **Fix: PV-Prognose hatte kein try/catch um `Rebuild()`.** Lastprognose fängt Exceptions in
  `Rebuild()` schon lange ab und schreibt sie lesbar in den Status; PV-Prognose nicht — jeder
  unerwartete Fehler (Netzwerk, API-Format, o. ä.) riss den kompletten Lauf ohne Meldung ab,
  genau wie beim `EMS_GetSpecialEvents`-Absturz. Jetzt symmetrisch zu Lastprognose.
- **Fix: PV-Prognose unterschätzte die Erzeugung systematisch, wenn Selbstkalibrierung aktiv
  war.** `fetchOpenMeteoPast()` (die Vergangenheits-Modellierung für die
  Selbstkalibrierungs-Basis) rechnete OHNE die Temperatur-Abminderung, die der eigentliche
  Forecast (`fetchOpenMeteo()`) aber anwendet. Dadurch fing der gelernte Kalibrierungsfaktor
  (gemessen ÷ modelliert) den Temperatureffekt zusätzlich ein — der im fertigen Forecast
  bereits separat abgezogene Temperaturverlust wurde effektiv doppelt gerechnet, die
  Prognose fiel dadurch strukturell zu niedrig aus. `fetchOpenMeteoPast()` wendet jetzt
  dieselbe NOCT-Näherung wie `fetchOpenMeteo()` an, sodass die Kalibrierung nur noch die
  temperaturunabhängigen Restverluste (Verschmutzung, Verkabelung, reale PR-Abweichung)
  lernt.
- **Fix (kritisch): `EMS_GetSpecialEvents`-Aufruf stürzte `Rebuild()` fatal ab, sobald ein
  EMS installiert war.** In beiden Modulen (Last- und PV-Prognose) wurde die EMS-Instanz-ID
  hartkodiert als `0` übergeben statt die tatsächliche Instanz zu suchen — IP-Symcon wirft
  dann "Instance does not implement this function", ein Fatal Error, den `@` nicht abfängt.
  Betraf `evaluateAccuracy()` und damit den gesamten `Rebuild()`-Aufruf inkl. Prognoseberechnung.
  Behoben durch `emsInstance()` (analog zum bestehenden `owmInstance()`-Muster,
  `IPS_GetInstanceListByModuleID` auf die stabile EMS-GUID). PV-Prognose bekam dabei
  zusätzlich die in Lastprognose bereits vorhandene `contractVersion`-Major-Prüfung
  (Update-Meldepflicht) nachgezogen, die dort noch fehlte.
- **NRG-Stack-Markenkonvention.** Bibliotheksname `NRGPrognose` → **„NRG-Stack Prognose"**,
  Modul-Aliase `NRGLastprognose`/`NRGPVPrognose`/`NRGEnergiebilanz` → **„NRG-Stack
  Lastprognose"/„NRG-Stack PVPrognose"/„NRG-Stack Energiebilanz"** (analog zu NRGDashboard,
  Commit `3d1706f`). Nur Anzeigenamen (`library.json` „name", `module.json` „aliases")
  geändert — GUIDs und `module.json` „name" (= PHP-Klasse) unverändert, bestehende Instanzen
  und künftige Updates nicht betroffen. Dabei nebenbei behoben: `vendor` in allen drei
  `module.json` stand fälschlich auf `"DG65"` (= Modulentwickler) statt leer — die
  Store-Review-Checkliste verlangt hier den Hersteller des angebundenen Geräts, und diese
  drei Module binden kein Fremdgerät an (reine Software/Wetter-API).
- **PV-Prognose: Feld-Erklärung für „Korrektur" (Verbund-weite Usability-Prüfung).** Die Spalte
  „Korrektur" in der Generatorliste zeigte nur eine nackte Zahl (Standard 1,00) ohne Erklärung, was
  der Wert bedeutet oder wie er mit der Selbstkalibrierung zusammenwirkt — für Laien ohne
  Hintergrundwissen unklar. Jetzt ein PopupButton direkt darunter: 1,00 = keine Korrektur,
  kleinere/größere Werte skalieren die Prognose prozentual, wirkt multiplikativ zusätzlich zur
  automatischen Kalibrierung (nicht anstelle davon).
- **PV-Prognose: Feld-Erklärung für „Kalibrieren" (Verbund-Konvention Feld-Tooltips).** IP-Symcon
  kennt kein natives Mouseover-Tooltip; die Spalte „Kalibrieren" in der Generatorliste war bisher
  nur in benachbarten Absätzen erklärt, nicht direkt am Feld. Jetzt ein PopupButton direkt unter der
  Liste mit der fokussierten Erklärung (wann für abgeregelte Generatoren ausschalten). Andere Felder
  geprüft: bereits ausreichend durch vorhandene Label-Elemente abgedeckt.
  Styling nach InverterHub-Live-Test präzisiert: `caption="?"` (reiner Buchstabe statt Emoji) mit
  `width="70px"`, da eine geringere Breite im WebFront-Skin ohne sichtbaren Effekt bleibt.
- **PV-Prognose: neue Funktion `PVF_GetEnergyWindow($id,$fromTs,$toTs)`.** Symmetrisches Gegenstück
  zu `LFC_GetEnergyWindow` auf der Erzeugungsseite — erwartete PV-Erzeugung (kWh) in einem
  beliebigen Zeitfenster, für die Netto-Energiebilanz (Bedarf minus Erzeugung) eines EMS. Bewusst
  eigenständig: keine neue Kopplung zu LFC, der Aufrufer kombiniert beide Fenster selbst. Da
  `neighbors` bei PVF (physikbasiert) auch im Erfolgsfall immer 0 ist und daher kein brauchbares
  Realdaten-Signal wie bei LFC liefert, prüft die Funktion stattdessen den internen Modellstatus:
  schlägt die Quelle (API/Netzwerk) fehl oder fehlen Generatoren, zählt `coverage` konsequent 0,
  statt „kwh=0, coverage=1.0" vorzutäuschen. Eigene, additive Vertragsfamilie (`contractVersion` 1.0).
- **Update-Meldepflicht für `EMS_GetSpecialEvents` erfüllt (Verbund-Konvention).** Bisher wurde die
  Rückgabe blind konsumiert; jetzt wird `contractVersion` je Ereignis geprüft. Liefert das EMS eine
  uns unbekannte Major, wird die Kopplung deaktiviert (kein Sondereffekt-Ausschluss mehr, statt
  Felder falsch zu deuten) und **sichtbar** in der Variable *Prognosegüte* gemeldet
  („⚠️ EMS-Vertrag X nicht unterstützt … Modul-Update prüfen"), zusätzlich geloggt. Proaktiv aus dem
  Verbund-Zielbild „Zuverlässigkeit ohne KI-Krücke" abgeleitet, nicht explizit angefragt.
- **Fix: `GetEnergyWindow`-`coverage` täuschte bei unkonfigurierter Instanz Sicherheit vor.** Tage
  ohne echte Prognose (kein Nachbar gefunden, z. B. fehlende Konfiguration) lieferten intern ein
  strukturell gültiges Nullprofil — `coverage` zeigte fälschlich „vollständig abgedeckt" statt
  „keine Daten". Jetzt zählen solche Tage nicht mehr als abgedeckt. Noch am selben Tag proaktiv
  gefunden und behoben, bevor ein Konsument sich auf die vorherige Semantik verlassen konnte.
- **Lastprognose: neue Funktion `LFC_GetEnergyWindow($id,$fromTs,$toTs)`.** Erwarteter Verbrauch
  (kWh) in einem beliebigen Zeitfenster, z. B. „von jetzt bis morgen früh, wenn die PV wieder
  produziert" — Grundlage für ein dynamisches Batterie-Ziel-SoC (EMS) statt eines festen
  Prozentwerts. Summiert slotgenau über bis zu 3 Tage (unser Horizont), mit anteiliger
  Berücksichtigung an den Fensterrändern; `coverage` (0..1) zeigt, welcher Anteil des Fensters
  tatsächlich mit einer ECHTEN Prognose abgedeckt ist — Tage ohne Nachbarn (z. B. unkonfigurierte
  Instanz) zählen NICHT als abgedeckt, auch wenn ihr Nullprofil strukturell gültig ist. Sonst hätte
  eine kaputte Konfiguration einem unbeaufsichtigten Aufrufer „kwh=0, coverage=1.0" statt ehrlich
  „keine Daten" vorgetäuscht. Bewusst ohne PV-Bezug: das Zeitfenster bestimmt der Aufrufer, keine
  neue Abhängigkeit zu PVF. Eigene, additive Vertragsfamilie (`contractVersion` 1.0).
- **Sondereffekt-Ausschluss aus der Lernbasis (`EMS_GetSpecialEvents`, Verbund-Vertrag 1.0).**
  Beide Prognose-Module fragen jetzt — sofern ein NRG-Stack-EMS installiert ist — externe
  Regeleingriffe der letzten 14 Tage ab (§14a-Dimmung, Tibber-Regelenergie, Direktvermarktung,
  EMS-Schutzabschaltung) und schließen betroffene Tage von Prognosegüte (Bias/MAPE) **und** den
  Residuen-Quantilen aus. Ohne diese Effekte hätte ein externer Eingriff fälschlich als
  Prognosefehler gezählt. Standalone-fähig: ohne EMS bleibt das Verhalten unverändert
  (`function_exists`-Guard). Ausgeschlossene Tage werden in der Statuszeile *Prognosegüte* ausgewiesen.
- **Geteiltes Variablenprofil `NRG.Percent` (Verbund-Konvention).** `LFC_ErrorMAPE` und
  `PVF_ErrorMAPE` (Prognosefehler in %) nutzen jetzt das verbund-weite Profil `NRG.Percent`
  (0–100, 1 Nachkommastelle, „ %") statt gar keins. Idempotente Anlage ohne Eigentümer-Modul —
  betrifft nur neu angelegte Instanzen, bestehende Installationen bleiben unverändert.
- **PV-Prognose: Solcast-API-Schlüssel sicher gespeichert (Verbund-Konvention).** Das Formularfeld
  ist jetzt eine `PasswordTextBox` und dient nur der Eingabe; der wirksame Schlüssel liegt in einem
  Attribut (nicht im Formular sichtbar, nicht in Exporten/`IPS_GetConfiguration`). Nach dem
  Speichern wird das Formularfeld automatisch geleert. Bestehende Installationen migrieren beim
  nächsten Speichern automatisch — keine manuelle Aktion nötig, der Schlüssel bleibt erhalten.
- **Sprachregel, zweiter Durchgang (Doku).** Auch in den READMEs ersetzt (API-Schlüssel,
  Temperatur-Abminderung, quelloffen) und die englischen Modulnamen in der Doku auf die tatsächlichen
  deutschen gezogen: *LoadForecast* → **Lastprognose**, *PVForecast* → **PV-Prognose**. Das war nach
  dem Entfernen der englischen Aliase auch sachlich nötig — die Anleitung „Modul-Instanz
  ‚LoadForecast' anlegen" hätte ins Leere geführt. Interne Verweise (Anker) nachgezogen.
- **Vertragsversionierung (Verbund-Konvention).** Die vertragsliefernden Funktionen geben jetzt
  additiv ein Feld `contractVersion` (`Major.Minor`, Start `1.0`) zurück: `PVF_GetForecast`,
  `PVF_GetGenerators`, `PVF_GetSnapshot`, `LFC_GetForecast`, `LFC_GetSnapshot`. Getrennt je
  Vertrags-Familie (Prognose vs. Generatoren), damit ein Bruch der einen die Konsumenten der anderen
  nicht betrifft. Rein additiv — bestehende Felder unverändert. README verweist aufs Suite-Manifest.
- **Sprachregel: nutzersichtbare Texte durchgängig deutsch.** Vermeidbare Anglizismen in
  Beschriftungen, Hinweisen und Log-Meldungen ersetzt (API-Key → API-Schlüssel, Temperatur-Derating →
  Temperatur-Abminderung, Open Source → quelloffen); die englischen Instanz-Aliase (`LoadForecast`,
  `PVForecast`, `EnergyForecastTile`) entfallen zugunsten der deutschen. **Unverändert bleiben**
  Idents, Vertragsfelder (`slots`, `resolution`, `p10`/`p50`/`p90`, `mean`, `kwh` …), Code-Bezeichner
  sowie feststehende Fach- und Produktnamen — Umbenennen dort würde Schnittstellen brechen.
- **PV-Prognose: Unsicherheitsband aus echten Prognosefehlern (optional).** Open-Meteo und
  Forecast.Solar liefern nur eine Linie (`p10 = p50 = p90`) — bisher gab es dort also **gar kein**
  Unsicherheitsband. Aus den gemessenen Abweichungen der letzten Tage entsteht jetzt erstmals ein
  echtes Band (Modi wie bei der Lastprognose: *nur Band* oder *Band + Pegelkorrektur*). Nacht- und
  Dämmerungsslots werden ausgeblendet, da dort die Prognose ≈ 0 ist und das Verhältnis Ist/Soll
  bedeutungslos wäre. Benötigt die `PowerVar` je Generator und mindestens 3 auswertbare Tage.
  Standard unverändert.
- **PV-Prognose: Archivzugriffe abgesichert.** Wie in der Lastprognose wird vor jedem Zugriff der
  Logging-Status geprüft und die Endzeit nie in die Zukunft gesetzt — nicht archivierte
  `PowerVar`-Variablen erzeugen damit keine Warnungen mehr im Meldungsprotokoll.
- **Lastprognose: Unsicherheitsband aus echten Prognosefehlern (optional).** Bisher kam P10/P90 aus
  der Streuung der ähnlichen Tage und war dadurch oft deutlich breiter als der reale Fehler. Neu
  wählbar: Band aus den **gemessenen Abweichungen** der letzten Tage (Snapshot gegen Ist) — dann
  bedeutet P90 tatsächlich „in 90 % der Fälle darunter". Zwei Modi: **nur Band** (Prognosewert und
  kWh bleiben unverändert) oder **Band + Pegelkorrektur** (zieht zusätzlich einen systematischen
  Bias nach). Greift erst ab 3 auswertbaren Tagen und genügend Messpunkten, sonst bleibt der
  Standard aktiv; Korrekturfaktoren sind auf 0,3–3,0 begrenzt. Die wirksamen Faktoren stehen in der
  Variable „Prognosegüte". Standard bleibt unverändert (Modus „Streuung der ähnlichen Tage").
- **Lastprognose: OpenWeatherData-Instanz wählbar (Auto-Modus).** Bei mehreren
  OpenWeatherData-Instanzen lässt sich im Panel „Temperaturvorhersage" die relevante explizit
  auswählen. Leer/nicht gesetzt → wie bisher automatisch die erste; eine gewählte Instanz, die keine
  OpenWeatherData-Instanz ist, wird ignoriert (Fallback auf die erste).
- **Lastprognose: Archiv-Warnungen behoben & nicht archivierte Variablen werden gemeldet.** Nicht
  im Archiv geloggte Variablen (Hauptverbrauch, Abzugsliste, Temperatur, Anwesenheit, WP) lösten pro
  Kandidatentag Warnungen aus („Logging ist für diese Variable nicht verfügbar", „Aggregation aus der
  Zukunft"). Jetzt wird vor jedem Archivzugriff der Logging-Status geprüft (kein Zugriff/keine Warnung
  ohne Logging) und die Endzeit nie in die Zukunft gesetzt. **Wichtig:** Eine nicht archivierte
  **Abzugs-Variable (z. B. Wallbox) kann nicht abgezogen werden** – der Status listet solche Variablen
  jetzt ausdrücklich auf („⚠ nicht archiviert (ignoriert): …"), damit man das Logging gezielt
  aktivieren kann.
- **PV-Prognose: neuer Getter `PVF_GetGenerators($id)`** – stabile Schnittstelle für andere Module
  (v. a. den InverterHub-Monitor): liefert Performance-Ratio, Gesamt-kWp und je Generator
  `name`, `kwp`, `tilt`, `azimuth`, `factor`, `area`. Damit lässt sich aus einer gemessenen
  Einstrahlung (W/m²) die erwartete Leistung berechnen (P = kWp × E/1000 × PR × Faktor), ohne auf
  interne Property-Namen zuzugreifen.
- **README je Modul** (Lastprognose, PV-Prognose, Energiebilanz): Funktionsweise, Voraussetzungen,
  Einrichtung, Statusvariablen, Prognosegüte und öffentliche Funktionen – für die Darstellung im
  Module Store und auf GitHub.
- `library.json`: Feld `compatibility` (mind. IP-Symcon 7.0) ergänzt.
- **PV-Prognose: Modul-Metadaten je Generator** – neue Spalten **Modulanzahl**, **Modullänge** und
  **Modulbreite (mm)**. Die Fläche je Modul wird daraus berechnet (Länge × Breite). Sie fließen nicht
  in die Ertragsprognose ein, sondern ergeben die **Gesamtfläche** (Statusvariable `PVF_ModuleArea`)
  zur Übernahme durch das Modul **InverterHub**. Abruf per `PVF_GetModuleArea($id)` (Gesamt) bzw.
  `PVF_GetModuleAreas($id)` (je Generator: `name`, `modules`, `lengthMM`, `widthMM`, `areaPerModule`,
  `area`).
- **PV-Prognose: Selbstkalibrierung je Generator schaltbar** (neue Spalte „Kalibrieren" in der
  Generatorliste). Für **abgeregelte** Generatoren – z. B. DC-MPPT-Laderegler mit Strom- oder
  Spannungslimit bzw. Batterie-voll-Abregelung – die Kalibrierung ausschalten: Sie liefern dann das
  reine Wetter-**Potenzial** statt der künstlich gedrosselten Messung (sonst lernt die Prognose
  einen dauerhaft zu kleinen Ertrag). Der Hauptschalter bleibt als Master; fehlt die Spalte in einer
  Alt-Konfiguration, ist Kalibrieren wie bisher aktiv.

## 0.19.1

- **Fix: Hintergrundfarbe deckte nicht die ganze Kachel ab.** Die konfigurierte Farbe wurde nur ans
  Diagramm übergeben — Legende, Tagesstreifen und Ränder blieben transparent (im WebView/Popup also
  weiß). Jetzt gilt die Farbe für die gesamte Fläche. Zusätzlich richten sich die **Textfarben nach
  der Helligkeit der gewählten Hintergrundfarbe** (dunkler Hintergrund → helle Schrift und umgekehrt)
  statt nach dem Hell-/Dunkelmodus des Geräts — vorher konnte helle Schrift auf weißem Grund landen.
  Ohne konfigurierte Farbe (transparent) bleibt alles wie gehabt (IPS-Theme/Gerätemodus).

## 0.19.0

- **Energiebilanz als eigenständige Webseite (WebHook)** — für IPSView-Popups und jeden Browser:
  Die Kachel ist jetzt zusätzlich unter `http://<IPS-IP>:3777/hook/energiebilanz<InstanzID>`
  erreichbar (Auto-Aktualisierung alle 30 s per Polling; `?json=1` liefert nur die Daten).
  Einbindung in IPSView: WebView-Element auf einer Popup-Seite mit dieser URL. Der Hook wird
  automatisch registriert; die konkrete URL steht in der Instanz-Doku. Hinweis: WebHooks sind im
  lokalen Netz ohne Anmeldung erreichbar.

## 0.18.2

- **Grafische Hinweise in der Modul-Doku**: Die „📖 Dokumentation & Hilfe"-Panels enthalten jetzt
  erklärende Grafiken (eingebettet, kein Internet nötig):
  - Lastprognose: **P10/P50/P90-Band** erklärt (Obergrenze/Median/Untergrenze, EMS-Nutzung).
  - PV-Prognose: **Azimut-Kompass** (0=Süd, −90=Ost, +90=West) mit Neigungs-Hinweis.
  - Energiebilanz: **Soll/Ist-Legende** (durchgezogen = Prognose, gestrichelt = gemessen,
    Punkt = Momentanwert, Band = Unsicherheit).

## 0.18.1

- **Dokumentation & Hilfe direkt im Modul**: Alle drei Instanz-Formulare haben jetzt ganz oben ein
  eingeklapptes Panel „📖 Dokumentation & Hilfe" (Muster wie im Modul Mittelwertberechnungen) —
  Funktionsweise, Datenquellen, Abzugsliste-Empfehlung, Azimut-Konvention, Quellen-/Lizenzhinweise,
  Erklärung der Prognosegüte (Bias/|Ø-Fehler|) und Praxis-Tipps.

## 0.18.0

- **Prognosegüte-Messung (Soll vs. Ist)** in Lastprognose und PV-Prognose: Bei jeder Neuberechnung
  wird je vergangenem Tag (bis 7 zurück) der Day-Ahead-Snapshot (Soll-kWh) mit dem gemessenen Ist
  aus dem Archiv verglichen — bei der Last identisch zum Prognoseziel (Hauptverbrauch minus
  Abzugsliste), bei PV die Summe der Generator-Leistungen. Neue Variablen je Modul:
  **„Prognosefehler |Ø| (%)"** (mittlerer Betragsfehler) und **„Prognosegüte"** (Text mit Bias =
  systematischer Abweichung und Tagesanzahl). Grundlage für die kommende Bias-Korrektur und das
  Residuen-Band; die Werte füllen sich, sobald Snapshots (ab v0.14) für vergangene Tage vorliegen.

## 0.17.0

- **Automatische W/kW-Erkennung (neuer Standard)**: Die Einheit der Leistungsvariablen wird jetzt
  **je Variable automatisch** erkannt — zuerst über das Variablenprofil (Suffix „W"/„kW"/„MW"),
  sonst über die Größenordnung der Tagesmaxima der letzten 7 Tage (Maximum < 100 ist nur als kW
  plausibel), im Zweifel W. Damit funktionieren auch **gemischte** Installationen (z.B. Hausverbrauch
  in W, Wärmepumpe in kW) ohne Konfiguration. Die manuelle Auswahl W/kW bleibt als Übersteuerung für
  Grenzfälle (Variablen ohne Profil mit ungewöhnlicher Größenordnung) erhalten. Gilt in allen drei
  Modulen (Lastprognose, PV-Prognose, Energiebilanz).

## 0.16.0

- **Einheit der Leistungsvariablen wählbar (W/kW)** — Community-Wunsch: wer seine Leistung seit
  Jahren in kW loggt, muss nichts umkopieren.
  - Lastprognose: ein Schalter für Hausverbrauch, Abzugsliste und Geräte (zentrale Umrechnung).
  - PV-Prognose: Einheit der gemessenen Generator-Leistung (Selbstkalibrierung).
  - Energiebilanz: Einheit der Ist-Leistungsvariablen (Legende, „jetzt"-Punkt, Ist-Verlauf, Ist-kWh).
- **Anwesenheits-Logik invertierbar** — Community-Wunsch: wer eine ABwesenheits-Variable hat
  (true = niemand zu Hause), aktiviert „Logik invertieren"; gilt für Historie und Vorhersage,
  fehlende Tage werden im invertierten Modus korrekt als „anwesend" gewertet.

## 0.15.0

- **„Gestern" im Diagramm** (Energiebilanz-Kachel, Schalter „Gestern mit anzeigen"): links vom
  Heute-Segment wird der Vortag ergänzt — **Soll** aus dem gespeicherten Prognose-Snapshot
  (`LFC_/PVF_GetSnapshot`) und **Ist** als gemessene Kurve (ganzer Tag) aus dem Archiv. So sieht man,
  wie gut die Prognose den Vortag getroffen hat. Der Tagesstreifen zeigt für jeden Tag Soll und (wo
  vorhanden) Ist. Intern auf ein Pro-Tag-Ist-Modell umgebaut; „jetzt"-Marker sitzt weiterhin korrekt
  am Heute-Segment. Beide Engines.
  - Hinweis: Das „Soll" für Gestern erscheint erst, sobald ein Snapshot vom Vortag existiert (baut
    sich ab v0.14 auf); bis dahin zeigt Gestern nur den gemessenen Ist-Verlauf.

## 0.14.0

- **Prognose-Snapshots (Vorbereitung für „Gestern"-Kontrolle):** Lastprognose und PV-Prognose
  speichern bei jeder Neuberechnung die Prognose (Soll) je Tag als Snapshot (Day-Ahead: heute +
  morgen, jeweils nur der früheste Stand pro Datum), begrenzt auf 14 Tage. Damit kann später ein
  vergangener Tag echtes **Soll vs. Ist** zeigen. Abruf über `LFC_GetSnapshot($id, 'Y-m-d')` bzw.
  `PVF_GetSnapshot($id, 'Y-m-d')`. Noch keine Darstellung im Diagramm — die Daten bauen sich erst
  über die nächsten Tage auf.

## 0.13.0

- **Ist-Tageswerte unter den Soll-Werten** (Energiebilanz-Kachel): Unter der Prognose („Soll") für
  **heute** wird jetzt der bisher gemessene Tagesertrag/-verbrauch als „Ist" in kWh angezeigt
  (PV · Verbrauch). Berechnet aus dem gemessenen Tagesverlauf (Integration bis „jetzt"), sobald die
  Ist-Leistungsvariablen konfiguriert sind. Nur „heute" hat Ist-Werte; morgen/übermorgen zeigen nur
  Soll. Der Tagesstreifen reserviert dafür automatisch etwas mehr Höhe. Beide Engines.

## 0.12.2

- **Fix: Tagesprognose unter dem Diagramm war unsichtbar.** Der Streifen mit Tagesname + kWh wurde
  per `style.display = ''` nicht eingeblendet (fiel auf das CSS `display:none` zurück) und rutschte
  zudem unter den Kachelrand. Jetzt explizit sichtbar (`display:block`), und im Höhenbudget der
  eingestellten Diagrammhöhe wird Platz dafür reserviert (Diagramm etwas niedriger, Tagesprognose
  bleibt sichtbar). Beide Engines.

## 0.12.1

- **Zeitachse mit 3-Stunden-Raster** in der Energiebilanz-Kachel: Stunden-Beschriftung (00, 03, …, 21
  je Tag) und vertikales Gitter alle 3 h — der Tagesverlauf ist jetzt ablesbar. Die Tagesnamen + kWh
  sind in den Streifen unter dem Diagramm gewandert (beide Engines), Tagesgrenzen als kräftigere
  Trennlinie. Greift in ECharts wie in Highcharts.

## 0.12.0

- **Wählbare Diagramm-Engine** in der Energiebilanz-Kachel:
  - **ECharts** (Apache-2.0, Default) — kostenlos auch für **kommerzielle** Nutzung.
  - **Highcharts** — nur für **private/nicht-kommerzielle** Nutzung kostenlos.
  Es wird nur die gewählte Library per CDN geladen; beim Umschalten wird das alte Diagramm sauber
  entsorgt. Beide Engines bieten denselben Funktionsumfang (Bänder, Ist-Verlauf, „jetzt"-Marker,
  kWh je Tag, Hover mit Saldo, Live-Werte, Aus-/Einblenden) und ein nahezu identisches Aussehen.
  - Hinweis: Default ist ECharts. Für private Nutzung in der Instanz „Highcharts" wählen.

## 0.11.2

- **Kachel-Layout:** mehr Abstand oben zum (IPS-)Titel, Legende sitzt in einem eigenen Streifen mit
  Abstand zum Diagramm (nicht mehr überlappend), und die **Diagrammhöhe ist einstellbar**
  (`ChartHeight`, Standard 360 px, 180–800).

## 0.11.1

- **Fix Highcharts-Kachel verschwand nach ~10–20 s**: Bei jeder Live-Aktualisierung wurde der
  Diagramm-Container geleert (`innerHTML = ''`), wodurch das anschließende `chart.update()` ins Leere
  lief. Der Container wird jetzt nur noch beim **Neuanlegen** geleert; Aktualisierungen laufen
  in-place (mit Recreate-Fallback bei Fehler). Mehrfach-Updates im Preview verifiziert.

## 0.11.0

- **Energiebilanz-Kachel auf Highcharts umgebaut.** Professionelleres Diagramm mit kontrollierten
  Pixel-Schriftgrößen (behebt das Schriftgrößen-Problem der SVG-Variante), Splines, nativen
  P10/P90-Bändern (`arearange`), schönen Tooltips und nativer Legende. Klick auf einen
  Legendeneintrag blendet die Reihe weiterhin aus/ein (jetzt Highcharts-nativ). Alle bisherigen
  Funktionen erhalten: Ist-Verlauf-Overlay, „jetzt"-Marker + Ist-Punkte, kWh je Tag, Hover mit Saldo,
  Linienstärke/Glättung/Band/Gitter/Y-Achse/Schriftart konfigurierbar.
- **Hinweis Lizenz:** Highcharts wird per CDN (`code.highcharts.com`) geladen, **nicht** im Repo
  mitgeliefert. Highcharts ist für private, nicht-kommerzielle Nutzung kostenlos; kommerzielle
  Nutzung erfordert eine Highcharts-Lizenz (siehe https://www.highcharts.com/license).

## 0.10.0

- **Kachel-Feinschliff (Energiebilanz):**
  - Eigener „Energiebilanz"-Titel **entfernt** — IP-Symcon zeigt den Instanznamen ohnehin; damit gibt
    es nur noch eine Überschrift (kein doppelter, unterschiedlich eingerückter Titel mehr).
  - **kW-Achsenbeschriftung** als senkrechtes Label links — keine Überlappung mit dem obersten
    Achsenwert mehr.
  - **Schriftart wählbar** (System/Arial/Verdana/Tahoma/Trebuchet/Georgia/Courier) und die
    **Schriftgröße** wirkt jetzt auf alle Beschriftungen inkl. heute/morgen/übermorgen; Tagesnamen
    etwas kräftiger.

## 0.9.3

- **Cache für den Ist-Verlauf**: Die (potenziell teure) Integration des gemessenen Tagesverlaufs aus
  dem Archiv läuft nur noch alle `MeasuredCacheSec` Sekunden (Standard 120, einstellbar) statt bei
  jedem Tile-Render. Zwischenzeitliche Renders nutzen das gecachte Profil (Attribut). Der momentane
  Ist-Wert (Legende + „jetzt"-Punkt) bleibt davon unberührt und aktualisiert weiterhin live. Cache
  wird bei Konfig-Änderung, Variablen-/Auflösungswechsel und Tageswechsel automatisch verworfen.

## 0.9.2

- **Ist-Verlauf-Overlay ohne Treppenstufen**: Bei 30/15-min-Auflösung wird der gemessene
  Tagesverlauf jetzt zeitgewichtet aus den Rohwerten integriert (`AC_GetLoggedValues`) statt aus dem
  stündlichen Aggregat hochgerechnet — echte Viertelstunden-Auflösung (Wolkendips u. Ä. sichtbar),
  glatte Linie. 60 min nutzt weiterhin das leichtgewichtige Stundenaggregat.

## 0.9.1

- **Fix Zeitversatz PV-Prognose (Open-Meteo)**: Open-Meteo liefert Strahlung als Mittel der
  *vorangehenden* Stunde (Wert um 13:00 = 12:00–13:00), das IPS-Stundenarchiv ordnet dem
  *Stundenbeginn* zu. Dadurch lag die PV-Prognose ~1 h zu spät. Die Open-Meteo-Werte werden jetzt dem
  Stundenbeginn zugeordnet (`omSlot()`), sodass Prognose und gemessener Tagesverlauf deckungsgleich
  sind. Gegen die Live-API verifiziert (Peak nun am Sonnenmittag).

## 0.9.0

- **Gemessener Tagesverlauf als Overlay** in der Energiebilanz-Kachel: der heutige Ist-Verlauf von
  PV und Verbrauch wird als gestrichelte Linie über die Prognose gelegt (aus dem Archiv, stündlich
  aufs Prognoseraster gebracht) — Prognose gegen Realität über den ganzen Tag. Je Reihe per Schalter
  ein-/ausschaltbar (`ShowActualPV` / `ShowActualLoad`).
- **Ein-/Ausblenden direkt im WebFront**: Klick auf einen Legendeneintrag blendet die jeweilige Reihe
  (inkl. Band, Ist-Linie und kWh) live aus bzw. ein; ausgeblendete Reihe wird gedimmt. Die Achse
  skaliert auf die sichtbaren Reihen.

## 0.8.0

- **Ist-Werte in der Energiebilanz-Kachel**: optionale Variablen „Ist-PV-Leistung (W)" und
  „Ist-Hausverbrauch (W)". Die momentane Leistung erscheint live in der Legende und als Punkt auf der
  „jetzt"-Linie — Prognose gegen Realität auf einen Blick. Live-Update per `VM_UPDATE`; respektiert
  die Anzeige-Schalter.
- **PVPrognose: wählbare Auflösung 60/30/15 min** (`PVF_Resolution`), deckungsgleich zur Lastprognose.
  Die Wetterquellen liefern stündlich; feinere Stufen werden interpoliert (glatterer Verlauf, gleiche
  Tagessumme — verifiziert).
- **2 Nachkommastellen** für die kWh-Werte je Tag und die Ist-Werte in der Kachel.

## 0.7.0

- **Modul `LastprognoseKachel` entfernt** — die Energiebilanz-Kachel deckt den Last-only-Fall ab und
  ist die fähigere Kachel. Bestehende LastprognoseKachel-Instanzen bitte durch eine Energiebilanz-
  Instanz mit „PV-Erzeugung anzeigen" = aus ersetzen.
- **Energiebilanz: Anzeige-Schalter** „PV-Erzeugung anzeigen" und „Verbrauch anzeigen". Damit lässt
  sich dieselbe Kachel als reine PV-, reine Verbrauchs- oder kombinierte Ansicht nutzen — auch wenn
  beide Quell-Instanzen vorhanden sind.

## 0.6.0

- **Konsistente Namensgebung** (nur Anzeigenamen; Prefixe `LFC_`/`PVF_`/`EFTILE_` und GUIDs bleiben,
  damit bestehende Instanzen und EMS-Aufrufe weiterlaufen):
  - Bibliothek → **Prognose**
  - LoadForecast → **Lastprognose** (Alias „Last-Prognose")
  - PVForecast → **PVPrognose** (Alias „PV-Prognose")
  - LoadForecastTile → **LastprognoseKachel** (Alias „Last-Prognose (Kachel)")
  - EnergyForecastTile → **Energiebilanz** (Alias „Energieprognose")
  - (Modulname = PHP-Klassenname; Bindestriche daher nur als Alias möglich.)
- **Energiebilanz-Kachel konfigurierbar**: Linienstärke, Kurvenglättung (Catmull-Rom — gegen die
  kantigen Linien), Unsicherheitsband ein/aus + Transparenz, Gitter/Achsen ein/aus, Y-Achse manuell
  begrenzbar.
- **kWh je Tag** statt Gesamtsumme: jeder Tag zeigt seine eigene erwartete PV- und Verbrauchs-kWh
  unter dem Tagesnamen; die Legende ist auf den Farbschlüssel reduziert.

## 0.5.0

- **Bibliothek zur Energieprognose-Suite erweitert** (Last + PV in einem Repo). Zwei neue Module:
- **PVForecast** (Typ 3, Prefix `PVF`) — **physikbasierte** PV-Erzeugungsprognose statt Mustersuche:
  - Pro PV-Generator Anlagengeometrie (Neigung, Azimut, kWp); Generatoren werden zur Gesamt-PV summiert.
  - **Wählbare Vorhersagequelle**: Open-Meteo (kostenlos, kein Key, geneigte Einstrahlung →
    `kWp × GTI/1000 × PR` mit Temperatur-Derating), Forecast.Solar (liefert Leistung direkt) oder
    Solcast (API-Key, inkl. P10/P90).
  - **Selbstkalibrierung** (Open-Meteo): vergleicht gemessene mit aus vergangener Einstrahlung
    modellierter Erzeugung und lernt je Generator einen Korrekturfaktor (Verschattung, Verschmutzung,
    reale Leistung). Plus manueller Korrekturfaktor je Generator.
  - Stündliche Ausgabe P10/P50/P90 + kWh für heute/morgen/übermorgen, per `PVF_GetForecast($id, $offset)`.
  - Leistungsrechnung gegen die echte Open-Meteo-API plausibilisiert.
- **EnergyForecastTile** (Typ 3, Prefix `EFTILE`) — kombinierte Kachel: PV-Erzeugung und Verbrauch
  als zwei Bänder in einem Diagramm, Auto-Erkennung beider Quellen, Hover/Touch mit **Saldo**,
  funktioniert auch PV-only.

## 0.4.0

- **Wählbare zeitliche Auflösung** (60 / 30 / 15 Minuten, Modellparameter). 60 min nutzt weiterhin
  das robuste Stundenaggregat; 30/15 min werden zeitgewichtet aus den Rohwerten integriert
  (`AC_GetLoggedValues`). Slots, Profile, Perzentile und kWh rechnen jetzt durchgängig mit der
  Slot-Dauer. Hinweis: feinere Auflösung braucht entsprechend feine Archivierung über den
  Historie-Zeitraum; Tage ohne Rohdaten werden übersprungen.
- **Regionale Feiertage**: Auswahl des Bundeslands (Modellparameter). Zusätzlich zu den bundesweiten
  Feiertagen werden die landesspezifischen berücksichtigt (Heilige Drei Könige, Fronleichnam,
  Mariä Himmelfahrt, Reformationstag, Allerheiligen, Buß- und Bettag, Frauentag, Weltkindertag).
  Verbessert die Tagtyp-Zuordnung und damit die Ähnliche-Tage-Suche.
- **Separate Geräteprognose jetzt für heute/morgen/übermorgen** (`LFC_WPkWhToday/Tomorrow/DayAfter`)
  statt nur morgen. Variablen umbenannt auf „WP/Klima".
- Die Kachel ist resolutionsunabhängig: Tooltip-Uhrzeit und „jetzt"-Marker rechnen minutengenau aus
  der Slot-Anzahl (z.B. „Morgen 18:15" bei 15-min-Auflösung).

## 0.3.2

- **Kachel: Hover-/Touch-Tooltip** im Diagramm. Beim Überfahren (Maus oder Touch — wichtig für
  Wandtablets) erscheint ein Fadenkreuz mit Punkten auf P10/P50/P90 und ein Wertefeld mit Tag,
  Uhrzeit, erwartetem Wert (P50) und Bandbereich (P10–P90).

## 0.3.1

- **Fix Kachel blieb leer:** `GetVisualizationTile()` übergibt die Daten als JSON-**String**;
  `handleMessage()` interpretierte ihn aber als bereits geparstes Objekt → kein Inhalt. `handleMessage`
  parst den String jetzt (wie das Tibber-Kachelmodul): `typeof payload === 'string' ? JSON.parse(...)`.

## 0.3.0

- **Separate Geräteprognose auf Heizen/Kühlen erweitert** (für Luft-Luft-WP/Klimaanlagen):
  - Das frühere Einzelfeld „Wärmepumpe" ist jetzt eine **Geräteliste** mit je eigener Betriebsart
    (Heizen / Kühlen / beides). Pro Gerät wird eine eigene Regression gefittet, die Summe ergibt die
    Gesamtprognose (`LFC_WPkWhTomorrow`).
  - Betriebsart „Heizen + Kühlen" nutzt eine **V-Kurve**: `kWh = a + b·Heizgrad + c·Kühlgrad`
    mit getrennten Knickpunkten (Heiz- und Kühlgrenztemperatur). Damit wird ein Gerät, das im
    Winter heizt und im Sommer kühlt, in beide Richtungen korrekt prognostiziert.
  - Neue Kühlgrenztemperatur (`LFC_CDD_Base`, Standard 22 °C); Heizgrenze wie bisher (15 °C).
  - Gelöst über die Normalgleichungen mit Gauß-Elimination; bei singulärer Datenlage (z.B. kein
    Kühlbedarf in der Historie) wird das Gerät sauber übersprungen.
  - **Abwärtskompatibel**: eine bestehende Einzelfeld-Konfiguration wirkt übergangsweise als
    Heiz-Gerät weiter, bis sie in der Liste eingetragen wird.

## 0.2.0

- Neues, eigenständiges Kachel-Modul **LoadForecastTile** (Typ 3, Prefix `LFCTILE`) in derselben
  Bibliothek (Aufbau wie das Tibber-Kachelmodul):
  - Randlose HTML-SDK-Kachel (`SetVisualizationType(1)` + `GetVisualizationTile()` + `module.html`).
  - Zeichnet das **P10/P50/P90-Band** der nächsten 1–3 Tage als selbst gerendertes SVG-Diagramm
    (Median-Linie + Unsicherheitsfläche), ohne externe Chart-Library — läuft offline in der Kachel.
  - Tagestrenner, kWh je Tag als Chips, „jetzt"-Marker auf der aktuellen Stunde.
  - Findet die `LoadForecast`-Quelle automatisch (`IPS_GetInstanceListByModuleID`), aktualisiert
    sich per `VM_UPDATE` der Prognose-Variablen.
  - Theme-konform (transparent/automatische Textfarbe), Akzentfarbe/Hintergrund/Schriftgröße
    einstellbar, Button „auf Standard zurücksetzen".

## 0.1.0

- Erstes öffentliches Gerüst des Moduls **LoadForecast** (Typ 3, Prefix `LFC`):
  - 1–3-Tage-Verbrauchsprognose aus dem IPS-Archiv über ein **Ähnliche-Tage-Verfahren (k-NN)**
    mit Feature-Vektor: Tagtyp (Werktag/Sa/So·Feiertag), Tageslänge (Saison-Proxy aus Standort),
    Heizgrad aus Außentemperatur und Anwesenheit.
  - Ausgabe als stündliches Profil mit **Unsicherheitsband P10/P50/P90** und Tagessumme (kWh),
    als JSON-Variablen sowie per `LFC_GetForecast($id, $offset)` für das EMS abrufbar.
  - Optional abziehbare Verbraucher (Wärmepumpe, Wallbox) → reine planbare Grundlast.
  - Optionale separate **Wärmepumpen-Prognose** über lineare Temperaturregression (Heizgrad).
- **Temperaturvorhersage modul-agnostisch** (läuft auf jedem System, keine Instanz-ID hartcodiert):
  - Auto-Modus: findet eine `OpenWeatherData`-Instanz (demel42) automatisch per Modul-GUID und
    aggregiert die 3h-Slots zu Tagesmitteln.
  - Tagesmittel-Variablen oder freie Ident-Muster als Alternativen für andere Wettermodule.
  - **Klimatologie-Fallback**: saisonales Normal (gleicher Kalendertag ±7 Tage über Vorjahre)
    aus dem Temperatur-Archiv, wenn keine Vorhersage verfügbar ist.
