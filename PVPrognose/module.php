<?php

// ============================================================
//  PVForecast — PV-Erzeugungsprognose für IP-Symcon
//  Autor   : DG65
//  Version : 0.5 (Teil der LastPrognose-Bibliothek)
//  GUID    : {257DD4E8-9705-462E-89FC-56D0A1038353}
//
//  Ansatz: deterministische Physik statt Mustersuche.
//  Pro PV-Generator (Neigung, Azimut, kWp) wird die erwartete
//  Leistung aus einer externen Einstrahlungs-/PV-Vorhersage
//  berechnet. Wählbare Quelle:
//    - Open-Meteo  : geneigte Einstrahlung (GTI) → kWp·GTI/1000·PR
//    - Forecast.Solar: liefert PV-Leistung direkt
//    - Solcast     : liefert PV-Leistung inkl. P10/P90
//  Die Archivdaten dienen der Selbstkalibrierung (gemessen vs.
//  vorhergesagt → Korrekturfaktor je Generator).
// ============================================================

define('PVF_LOG_OFF',     0);
define('PVF_LOG_BASIC',   1);
define('PVF_LOG_VERBOSE', 2);

define('PVF_ARCHIVE_GUID', '{43192F0B-135B-4CE7-A0A7-1475603F3060}');

// Vorhersagequellen
define('PVF_SRC_OPENMETEO',     0);
define('PVF_SRC_FORECASTSOLAR', 1);
define('PVF_SRC_SOLCAST',       2);

// Vertragsversionen (Verbund-Konvention, additiv). Major.Minor; Major nur bei
// Bruch. Getrennt je Vertrags-Familie, damit ein Bruch der einen die Konsumenten
// der anderen nicht fälschlich zur Deaktivierung zwingt.
// Minor-Bump 1.0→1.1 (20.08.2026, additiv, mit EMS abgestimmt): gültiger
// Offset-Bereich für GetForecast()/GetEnergyWindow() erweitert 0..2 → 0..4
// (Horizont 3→5 Tage). Rückgaben für Offset 0-2 unverändert, kein Major-Bruch.
// Minor-Bump 1.1→1.2 (12.09.2026, additiv): neue Funktion GetIntradaySnapshot()
// ergänzt GetSnapshot() um untertägige Prognosestände. GetForecast()/
// GetSnapshot() selbst unverändert, kein Major-Bruch.
define('PVF_CONTRACT_FORECAST',   '1.7'); // GetForecast / GetSnapshot / GetIntradaySnapshot (1.3: +generated; 1.4: +moduleCover, nur GetForecast Offset 0; 1.5: +contractType 'forecast', +kind 'pv'; 1.6: +licensed, false = Kernfunktion pausiert, Prognose leer; 1.7: +snow, nur GetForecast, alle Tage)
define('PVF_CONTRACT_GENERATORS', '1.1'); // GetGenerators / GetModuleAreas (1.1: +acLimitKw, AC-Leistung der Anlage in kW, 0 = keine Angabe)
define('PVF_CONTRACT_ENERGYWINDOW', '1.3'); // GetEnergyWindow (1.2: +contractType 'forecast', +kind 'pv'; 1.3: +licensed)
define('PVF_CONTRACT_TEMPERATURE', '1.0'); // GetTemperatureForecast (Außentemperatur-Tagesmittel, z. B. für die Lastprognose)
// Neu 13.09.2026 (EMS' netzdienlicher Baustein B1, Mittagsspitze): strukturierte
// Prognosegüte-Kennzahlen statt der bisherigen reinen Textausgabe in PVF_Accuracy.
define('PVF_CONTRACT_REGISTER', '1.0'); // GetRegisterInfo (Registerdaten der Anlage: Inbetriebnahme, Leistung, Module, Ausrichtung/Neigung, Speicher; Dietmar 30.11.2026)
define('PVF_CONTRACT_ACCURACY', '1.3'); // GetAccuracy (1.1: +curveShape/slotLevelDays/slotLevelLegacyDays; 1.2: +factorBasis/levelCorrectionApplied; 1.3: +measuredShare)

// Horizont: gültige Offsets für GetForecast() sind 0..PVF_MAX_OFFSET (0=heute).
// Von der kostenlosen Open-Meteo-/Forecast.Solar-/Solcast-Anbindung her wären
// deutlich mehr Tage möglich; 4 (= 5 Tage) ist mit EMS/Dashboard abgestimmt.
define('PVF_MAX_OFFSET', 4);

// EMS — für EMS_GetSpecialEvents (Sondereffekt-Ausschluss). GUID stabil über
// alle Installationen; Instanz wird zur Laufzeit gesucht (optional, kein Fehler
// wenn kein EMS installiert ist).
define('PVF_EMS_GUID', '{31C61A7B-28C4-4F97-9651-1A64B3469E3C}');

// FrigateHub-Server — für FRIGS_GetObservations (Beobachtung `snow_pv`: Schnee auf den Modulen).
// Optional wie das EMS: ohne FrigateHub bleibt alles unverändert. Vertrag `observation` 1.x.
define('PVF_FRIGS_GUID', '{114A19E4-4933-4DA4-97DE-AFD2D4AE8D53}');
define('PVF_COVER_MAX_AGE', 7200);        // Beobachtungen, deren letzte Prüfung länger zurückliegt, gelten als unbekannt
define('PVF_COVER_MIN_CONFIDENCE', 0.7);  // darunter wird die Bedeckung gemeldet, aber nicht eingerechnet

// Schnee aus den Wetterdaten (Property PVF_SnowForecast).
define('PVF_SNOW_OFF', 0);
define('PVF_SNOW_WARN', 1);
define('PVF_SNOW_REDUCE', 2);
define('PVF_SNOW_MAX_AGE', 86400);        // ältere Schneedaten gelten als unbekannt

// Gemeinsamer Lizenz-Prüfbaustein des NRG-Stack (identische Datei in jedem Modul, Vorlage pflegt das EMS).
require_once __DIR__ . '/../libs/NRGLicense.php';
require_once __DIR__ . '/../libs/SnowModel.php';

class PVPrognose extends IPSModule
{
    // Request-lokales Modell: [offset => 24×{p10,p50,p90} in W]
    private $modelCache = null;
    /** Zwischenspeicher der Lizenzprüfung: [Zeitpunkt, Ergebnis] (60 s, wird in ApplyChanges verworfen). */
    private $licCache = null;
    /** Rohe (unkorrigierte) p50 je Offset aus computeForecast() — nur für saveSnapshot() im selben Rebuild. */
    private $lastRawP50 = [];
    /** Ersatzwerte, die im aktuellen Rebuild benutzt wurden (Kalibrierfaktor aus dem Cache) — für die Status-Zeile. */
    private $calibNotes = [];
    /** Letzte Kalibrierung scheiterte, weil Schneetage fehlen (dann gilt der gemerkte Faktor länger). */
    private $snowStarved = false;
    // Request-lokaler Cache der automatisch erkannten Einheiten je Variable
    private $unitCache = [];
    // Request-lokaler Cache des Archiv-Logging-Status je Variable
    private $loggedCache = [];
    // Major der EMS_GetSpecialEvents-Vertragsversion, gegen die wir die Felder
    // from/to/deviceId/source/reason deuten; bei Abweichung Kopplung deaktivieren.
    private const EMS_EVENTS_MAJOR = 1;
    // Wird gesetzt, wenn ein Aufruf einen unbekannten Vertrags-Major lieferte
    // (Update-Meldepflicht) — für die Statuszeile in evaluateAccuracy().
    private $specialEventsVersionMismatch = null;
    // Vertragsversion, mit der EMS_GetSpecialEvents zuletzt geantwortet hat (null = keine Antwort) — für die Formular-Statuszeile.
    private $specialEventsContract = null;
    // Ereignisse für die Selbstkalibrierung (Kalibrier-Zeitraum), request-lokal — calibrate() läuft je Generator.
    // Im Formular gewählte, noch nicht gespeicherte Werte (Name => Wert), nur während PreviewSelection().
    private $formOverride = [];
    private $calibEvents = null;
    // Ursachen fehlgeschlagener/unvollständiger Solcast-Abrufe im laufenden Rebuild (kind, gen, rid, http) — damit
    // die Status-Zeile statt "API/Netzwerk?" die tatsächliche Ursache nennt (Forum hbraun, 12.10.2026).
    private $solcastIssues = [];

    // Residuen-Korrektur ("Immer genauer werden"): Tagesgang-Profil statt
    // einem einzigen globalen Faktor (Fund EMS-Sitzung 12.09.2026: Morgens
    // wird überschätzt, abends unterschätzt, bei stimmender Mittagsspitze —
    // ein globaler Faktor mittelt das gegenseitig weg). Buckets liegen auf
    // der TAGESANTEIL-Achse (0=Sonnenaufgang, 1=Sonnenuntergang je Tag),
    // nicht auf der Uhrzeit — eine fixe Horizont-/Bebauungsverschattung
    // hängt am Sonnenstand, der sich mit der Jahreszeit auf der Uhrzeit-
    // Achse verschiebt, auf der Tagesanteil-Achse aber stabil bleibt.
    private const PVF_RESIDUAL_BUCKETS = 8;
    private const PVF_RESIDUAL_MIN_PER_BUCKET = 20;
    // Kurvenform der stündlich→feiner hochgerechneten Prognose: 1 = Stundenwert auf den
    // Stundenbeginn gelegt (bis Build 114), 2 = Intervallmittel auf die Stundenmitte (ab Build 115,
    // nur Open-Meteo). Snapshots und Residuen tragen die Kennung, damit Lernwerte aus einer
    // anderen Kurvenform nicht auf die heutige angewendet werden.
    private const PVF_CURVE_SHAPE_MEANS = 2;
    // Pegel-Korrektur (q50) je Bucket begrenzen; Band-Ränder (q10/q90) dürfen weiter (clampFactor).
    // Plausibilitätsdeckel je Slot: installierte Modulleistung x 1000 W x 1,1 (kalter, klarer Himmel mit Reflexion
    // kann die DC-Leistung kurz über die STC-Nennleistung heben, mit exakt 1,0 würde die reale Spitze abgeschnitten).
    private const PVF_PEAK_CAP_FACTOR = 1.1;
    private const PVF_LEVEL_MIN = 0.5;
    private const PVF_LEVEL_MAX = 2.0;
    // Wechselwetter: Interquartilsverhältnis (p75/p25) der Slot-Verhältnisse EINES Tages darüber →
    // Tag zählt nicht für den Pegel (q50), nur fürs Band. Live-Daten Dietmar 20.09.2026: normale
    // Tage 1,2-2,4, der eine extreme (3,9 kWh, sehr dunkel) 4,2.
    private const PVF_RESIDUAL_MAX_DAY_SPREAD = 3.0;

    // Untertägige Zusatz-Snapshots (Day-Ahead-Snapshot in PVF_Snapshots
    // bleibt unberührt) — feste Tageszeiten, zu denen je Tag EINMAL der
    // dann aktuelle Prognosestand für "heute" gesichert wird, sobald ein
    // Rebuild nach diesem Zeitpunkt läuft. Grundlage für eine spätere
    // Day-Ahead-vs-Intraday-Auswertung, s. saveIntradaySnapshot().
    private const PVF_INTRADAY_CHECKPOINTS = ['06:00', '10:00'];

    // Bibliotheks-GUID (aus library.json "id", NICHT die Modul-GUID) — für
    // VersionLabel() im Doku-Panel (SUITE.md „Einheitliche Formular-Optik").
    private const LIBRARY_GUID = '{2D15AFF6-7CD5-4147-B438-B4288BD598AE}';
    private const FORUM_THREAD_URL = 'https://community.symcon.de/t/beta-tester-gesucht-energieprognose-last-pv-prognose-fuers-ems/144125';
    private const ATTR_REVIEW_HINT_GONE = 'ReviewHintDismissed';
    private const LICENSE_URL = 'https://github.com/DG65/NRGPrognose/blob/beta/LICENSE';
    private const PAYPAL_URL = 'https://paypal.me/DietmarGureth';

    // „Was ist neu"-Banner — Vergleich läuft gegen den STRING NEWS_VERSION,
    // jede Erhöhung zeigt den Banner erneut, bis bestätigt. Nur bei
    // nutzerrelevanten Änderungsrunden hochziehen, nicht bei jedem Patch.
    private const NEWS_VERSION = '0.31 (Build 210)';
    private const NEWS_ITEMS = [
        '📊 Improved: measured values from the archive. Symcon\'s hourly and daily archive values are unreliable for power variables that are compacted to one value per minute (the daily value up to 30 % too high, single hours more than 10 % off). The module now reads the 5-minute values for the measured yield (forecast accuracy, self-calibration, time-of-day corrections) and for the unit detection W/kW. Nothing to do; if the 5-minute values are missing, it falls back to the old values.',
        '🔑 New: test licenses with an expiry date. Only relevant for plants above 30 kWp / 30 kW: such a key is valid until the date it names, and the form shows that date. All NRG-Stack modules on this Symcon should be up to date, otherwise a test key may be reported as invalid.',
        '📷 Changed: snow on the modules from FrigateHub. A camera observation that is not calibrated (the detection of FrigateHub is not yet) no longer changes the snow warning from the weather forecast, so a wrong “free” cannot cancel a warning. The switch “Take snow into account” works for today as before.',
        '📏 Fixed: the automatic unit detection (W/kW) of the measured power. It looked only at the last 7 days; a W variable that stayed under 100 W for a week (snow on the modules, dark weeks) was read as kW and the values came out 1000 times too large. Now the whole last year counts, and the suffix of the presentation (Symcon 9.1) is read as well. Nothing to do; if you choose the unit by hand, nothing changes for you.',
        '❄️ New: snow warning from the weather forecast, today and the following days (suggestion from practice, thanks!). New snow, temperature and sunshine give an estimate of whether snow lies on the modules: variables “Snow warning today/tomorrow”, field “snow” in PVF_GetForecast. The default only warns and changes no forecast value; “Warning and reduce the yield” also reduces forecast and kWh values. Days with mostly covered modules are left out of self-calibration and forecast accuracy. The model comes from measurements in the USA and is not yet verified on our plants.',
        '🧭 New: orientation estimate. Under the generator list the button “Estimate orientation from measurement” finds the tilt and azimuth with which the weather of the last 90 days best explains your measured power, per power variable. The kWp and the correction do not matter for it, and the result is checked against the irradiance that the forecast really uses before it is called confirmed. Only on a button press, the location (and for the check tilt and azimuth) are sent to Open-Meteo; nothing is changed, you enter the result yourself.',
        '📈 New: back-test. Under the generator list the button “Back-test: model against measurement” recalculates the last 30 days with the historical weather of Open-Meteo and compares the result per power variable with your archived measurement: model and measured kWh, ratio, deviation in percent and, for deviations of 10 to 30 %, a value for the column “Correction”. Days with curtailed generation and days at the inverter limit are left out. Only on a button press (location, tilt and azimuth go to Open-Meteo); nothing is changed or learned.',
        '🔎 New: register lookup in the setup assistant. A new optional page “Register” looks up your plant in a public register and prefills number and power of the modules, direction, tilt and inverter power. Germany: Marktstammdatenregister of the Bundesnetzagentur (postcode and power; direction and tilt are classes, please check them); Switzerland: register of the Federal Office of Energy (the location of the first page and the power; tilt and direction per roof area). It also finds storages of the same operator in Germany. The data you take over are kept for other modules: the new function PVF_GetRegisterInfo gives them commissioning date, power, number of modules, direction, tilt and storages (kWh, kW). Only on “Next” with filled fields; leave the fields empty to skip. The registers are not official interfaces for this purpose and may be unavailable; the assistant works without them.',
        '📏 Large plants: a generator row now accepts up to 20000 kWp and 100000 modules (before 1000 kWp and 10000 modules). The limit was only an input check against typing errors.',
        '🧙 New: setup assistant (Symcon 9.1 or newer). Under “PV generators” a new button leads step by step through the location, the generators (name, number and power of the modules, tilt and direction, also from a program that counts differently, with an optional measured power and module size), further generators and the inverter power. With “OK” the generators are appended to the saved generator list and everything is saved at once; nothing is removed. The previous list is kept as a backup, and the button “Restore last generator list” brings it back. Afterwards close the form without saving and open it again. With an older Symcon version the form stays as it is.',
        '📊 Fixed: a plant where only some generators have a measured power. The forecast accuracy compared the forecast of the WHOLE plant with the power of only the measured generators, so the forecast looked too high (bias) and the level correction (residuals) could turn the whole forecast down. Now the forecast is compared proportionally (by the kWp of the measured generators) and the line “Accuracy” says so. It is an approximation: it assumes the same yield per kWp for all generators.',
        '🧭 The warning in the azimuth converter is more precise: “That is north” stays for real north, an orientation in between (for example north-west, 138°) now says “close to north”.',
        '🔑 New: license for commercial use. A plant above 30 kWp PV power or 30 kW inverter power (field “Inverter power (AC) of the plant”) counts as commercial: a notice appears at the top of this form, and after a 30-day trial the forecast pauses (it returns empty data with licensed = false) until a license key is entered. Up to 30 kWp / 30 kW nothing changes, the module stays free for private use. One key is valid for the whole NRG-Stack; enter it in any module under “About this module”.',
        '🧩 Fixed: several orientations on one inverter (question from the forum, thanks!). If one power variable was entered in several generator rows, it was counted several times in the forecast accuracy and the self-calibration compared it with only one row. Now it counts once, the self-calibration skips such rows, and the line “Archive” warns. For an inverter with several orientations, enter its power in only one row and switch “Calibrate” off there.',
        '⚡ New: Inverter power (AC) of the plant (suggestion from the forum, thanks!). If the DC power of the generators is higher than the inverter power (for example 11.8 kWp on a 10 kW inverter), enter the inverter power under the generator list: the forecast then stays at or below it, which lowers the midday peaks on sunny days. Days on which the plant reaches the limit are left out of the self-calibration. Default 0 = no limit, nothing changes for existing installations.',
        '🔍 New: plant check with PVGIS (suggestion from the forum, thanks!). The button “Check plant with PVGIS” under the generator list compares your saved generators with PVGIS of the European Commission: the expected yield of a typical year, the best orientation at your location and how close yours is to it. With a wrong azimuth (for example 180° copied from another program) it warns. If the measured power is archived, the measured yield of the last 365 days is compared as well. Only on a button press, location, power, tilt and azimuth are sent to PVGIS; nothing is changed and the forecast stays untouched.',
        '🔄 New: azimuth converter under the generator list (note from the forum, thanks!). Other programs count the direction of a roof differently, for example Home Assistant “Open-Meteo Solar Forecast” (compass, 180° = south) or Solcast (counter-clockwise from north, west = +90°). Pick how the other program counts, enter its value and press “Convert”; you get the value for this module (0° = south) and the compass direction. The result is not written for you, you enter it in the “Azimuth” column.',
        '🧭 New in the form: a line under the generator list shows which direction your generators face and warns if they point north (question from the forum, thanks!). In this module 0° = south, −90° = east, +90° = west, ±180° = north; some programs count 180° = south. Taken over unchanged, the system would face north for the module and the forecast would come out at a fraction of the real value.',
        '↔️ The selection “Form the uncertainty band from” is wider and its options are shorter (note from the forum, thanks!): “Forecast errors: band only” and “Forecast errors: band + level”. How they work is unchanged.',
        '📍 Latitude and longitude now take 6 decimal places (suggestion from the forum, thanks!). For the weather data 4 places are enough, but a more exact position is no longer cut off.',
        '🔤 Form: shorter field labels – the explanation now sits in its own line below the field instead of being cut off in the label (time resolution, snow, Solcast fields, unit …). Nothing changes in how the fields work.',
        '🏷️ Readable type in the object tree (German console): the module shows its full NRG-Stack name instead of the bare identifier.',
        '❄️ New: snow on the modules (needs the module FrigateHub). If FrigateHub reports the modules as covered, today’s forecast can now take it into account: switch “Take snow on the modules into account” in the general settings, off by default. The rest of today is then set to 0 until the modules are reported free again; later days stay unchanged. The state is always passed on as the new field “moduleCover” of PVF_GetForecast (contract 1.4); the stored forecast and the learning stay untouched.',
        '🌍 New: the module is now bilingual (German/English): form, status lines, messages and notices follow the Symcon language. Variables that already exist keep their names; newly created variables are named in the current language.',
        '🪟 New: choose the form layout yourself: in the new “Form: layout” panel (at the bottom, above the forum notice) you set for each section whether it is expanded, collapsed or hidden when the form opens, and at which position it appears. Symcon does not remember expanding and collapsing by itself, so your choice applies every time the form opens. Hidden sections keep working, only their display is missing; “Reset to default” puts everything back.',
        '➖ Generation reported as negative? (question from the forum, thanks!): some inverters and meters count the generation as negative (e.g. −3000 W at 3 kW) and report a small positive standby draw at night. For this, the generator list has the new column “Invert sign”: when switched on, the power is read as yield and a positive value counts as 0. The line “Sign” under “Self-calibration” tells you whether your values of the last 7 days match. Without inverting, the self-calibration would learn a negative generation as a negative yield.',
        '🕒 Solcast line shows when it continues: in addition to today’s calls, the form line now shows the time of the last call and the earliest possible next call (question from the forum, thanks!).',
        '🧮 Solcast works out by itself how often it may be called: the daily budget and the number of different resource IDs give the number of possible call rounds per day, which the module spreads evenly over the daylight. If your set interval is shorter than the account allows, it is stretched automatically - the budget is then no longer used up by the morning. The form line shows the rounds and the actual spacing.',
        '☀️ Solcast spares the daily quota (suggestion from the forum, thanks!): calls now only run in daylight (sunrise to sunset from your coordinates, adjustable offset) and at most as often per day as the daily budget allows (default 10, free account). At night and once the budget is reached, the last valid response applies. A line in the form shows today’s calls and whether the interval and the number of resource IDs fit the budget. Open-Meteo and Forecast.Solar are not affected.',
        '❓ Solcast ID explained: next to the key field there is the button “Where do I find the Solcast ID?” (question from the forum, thanks!) - it explains that the resource ID of the rooftop site is meant (not the API key) and where to find it at Solcast.',
        '🔎 Solcast: clear cause of error instead of “API/network?” - the status line now says whether the key is missing or was rejected, whether the resource ID (column “Solcast ID”) is missing or unknown for a generator, whether the daily quota is used up or there is no connection. If the resource ID is missing, this also shows in the form above the key field.',
        '🔑 Solcast key visible: after saving, the input field stays empty for security reasons, which looked as if nothing had been saved (note from the forum, thanks!). A line above now shows whether a key is stored (with the number of characters, without the key itself).',
        '🩹 More robust against faulty archive data: a single broken hourly aggregate in the archive (seen live on three variables) made the self-calibration show a PHP warning in the system log for the affected day, although the day was skipped cleanly anyway. The warning is now suppressed, the result is unchanged.',
        '🔗 Form: what is detected automatically is no longer shown as an empty input field. The unit (W/kW) of the measured power shows for each generator where it comes from (“🔗 taken over automatically”); the field for overriding it sits collapsed under “Set unit yourself” and only opens where the automatic detection is unsure. Your own entry (✏️) takes precedence, and the line follows the selection immediately.',
        '🧹 Curtailed days stay out of the self-calibration: with an NRG-Stack EMS, days on which the generation was curtailed (grid operator dimming, negative exchange price) are no longer used for the calibration factor — otherwise the throttled measurement would be learned as “model too high” and the forecast would come out too low. Events that only affect the load (Grid Rewards, boost) do not count here. Without an EMS nothing changes.',
        '🔎 New in the form: status lines show live what was detected automatically — the archive and archiving of the measured power, the unit per power variable (with source: profile suffix or order of magnitude) and the EMS link. If it says ⚠️ or ⛔ there, the line tells you what to do.',
        '📈 Forecast correction fixed: the “getting more accurate” correction (level) used to compensate a constant error only by about half — it learned against the already corrected forecast instead of the raw one. Now the error is compensated in full. Depending on your previous error, the PV forecast may therefore come out noticeably higher or lower (with a previously too low forecast, on average around a tenth higher or more). The correction learns anew for a few days.',
        '🛟 More robust during the transition and with network problems: while the correction learns anew, the uncertainty band (P10/P90) is kept, and if the calibration query fails, the last good calibration factor applies (up to 3 days) instead of silently 1.0.',
        'Plausibility limit: no forecast value (P10/P50/P90) lies above the installed module power any more (with a 10 % reserve for short peaks) — otherwise the uncertainty band could lie far above it at noon.',
        'Also new: the correction factor per part of the day is limited to 0.5 to 2.0, and distinctly changeable-weather days (strongly fluctuating ratio of actual to forecast) do not count for the level.',
        '☀️ PV curve corrected in time (source Open-Meteo): the 15/30-minute curve used to be about 30 minutes too early because the hourly mean was placed at the start of the hour instead of the middle of the hour. The values therefore shift by about 30 minutes later (morning later, evening later), the daily energy stays the same.',
        'Bias and error rate of the forecast accuracy carry on unchanged; the time-of-day correction switches back on step by step with the new days.',
        'Daylight saving time change (25 Oct / 28 Mar): weather times are now read unambiguously, energy windows for the EMS count by wall clock. More robust during network outages and at the change of day: if a weather call partly fails, the last valid forecast is kept, and the stored days are shifted on at midnight.',
    ];

    // ----------------------------------------------------------------
    //  Lebenszyklus
    // ----------------------------------------------------------------

    /** Gemerkte Übersetzungen: Symcons Translate() liest bei jedem Aufruf die locale.json (SUITE.md Stolperstein 24). */
    private static $textMerkliste = [];

    /**
     * Text in der Sprache der Konsole. Die Quelltexte im Code sind Englisch, die deutsche Fassung steht in
     * locale.json. Jeder Text fragt Symcon höchstens einmal je Prozess; mit Argumenten wie sprintf (%s, %d, %%).
     * Formulartexte (caption/label) übersetzt die Konsole selbst (Store-Review, SUITE.md Punkt 25) — t() ist für
     * Texte mit eingesetzten Werten, Meldungen, Variablennamen und Statuszeilen.
     */
    private function t(string $text, ...$args): string
    {
        // Merkliste je Sprache (Schlüssel: Option Locale), damit nie ein Text in der Sprache eines früheren Aufrufs hängen bleibt.
        // Hinweis: Translate() folgt einem Sprachwechsel im laufenden Betrieb vermutlich nicht (Live-Test 08.11.2026), er wirkt erst nach Neustart.
        $lang = function_exists('IPS_GetOption') ? (string)@IPS_GetOption('Locale') : '';
        $key = $lang . "\0" . $text;
        if (!isset(self::$textMerkliste[$key])) {
            try {
                self::$textMerkliste[$key] = (string)$this->Translate($text);
            } catch (\Throwable $e) {
                return $args === [] ? $text : (string)@vsprintf($text, $args);
            }
        }
        $out = self::$textMerkliste[$key];
        if ($args === []) { return $out; }
        $args = array_map(function ($a) { return (is_scalar($a) || $a === null) ? $a : (string)json_encode($a); }, $args);
        $r = @vsprintf($out, $args);
        return $r === false ? $out : $r;
    }

    public function Create()
    {
        parent::Create();
        $this->RegisterAttributeString('SeenNews', '');
        $this->RegisterAttributeBoolean(self::ATTR_REVIEW_HINT_GONE, false);
        $this->RegisterAttributeBoolean('PurposeIntroGone', false);
        // Lizenz (ab 0.29): Schlüssel (NRG-Stack-weit, andere Module lesen ihn hier nur) und Zeitpunkt des ersten
        // Überschreitens der Gewerbegrenze (Probezeit; wird nie zurückgesetzt, GetLicenseSince() gibt ihn weiter).
        $this->RegisterPropertyString('LicenseKey', '');
        $this->RegisterAttributeInteger('LicenseSince', 0);
        // Einrichtungsassistent (ab 0.31): Zwischenspeicher der Eingaben, bis „OK“ sie ins Formular schreibt
        $this->RegisterAttributeString('PVF_WizardBuffer', '');
        $this->RegisterAttributeString('PVF_RegisterInfo', '');
        // Sicherung der Generatorliste vor jedem Schreiben durch den Assistenten (und vor „Wiederherstellen“): {ts, list}
        $this->RegisterAttributeString('PVF_GeneratorsBackup', '');

        $this->RegisterPropertyBoolean('PVF_Active',        false);
        $this->RegisterPropertyInteger('PVF_IntervalHours', 6);
        $this->RegisterPropertyInteger('PVF_Log_Level',     PVF_LOG_BASIC);

        // Vorhersagequelle
        $this->RegisterPropertyInteger('PVF_Source',        PVF_SRC_OPENMETEO);
        $this->RegisterPropertyFloat(  'PVF_Latitude',      49.0);
        $this->RegisterPropertyFloat(  'PVF_Longitude',     9.0);
        $this->RegisterPropertyFloat(  'PVF_PR',            0.85);   // Performance-Ratio (Open-Meteo)
        $this->RegisterPropertyFloat(  'PVF_TempCoeff',     -0.40);  // %/K (Open-Meteo, 0 = aus)
        // AC-Begrenzung der Anlage (Wechselrichter- bzw. Netzanschlussleistung, kW, 0 = aus): Die Gesamtprognose
        // überschreitet sie nicht (bluecontrol, Forum 28.11.2026: 2,1 MWp DC an 1,8 MW AC).
        $this->RegisterPropertyFloat(  'PVF_ACLimit',       0.0);
        $this->RegisterPropertyString( 'PVF_SolcastKey',    '');
        // Solcast-Kontingent (Forum lungo, 13.10.2026): Abrufe nur bei Tageslicht (Sonnenaufgang/-untergang aus
        // Breiten-/Längengrad, mit Versatz) und höchstens N echte Abrufe pro Tag. Nachts und bei erreichtem
        // Tagesbudget gilt die letzte gültige Antwort aus dem Zwischenspeicher.
        $this->RegisterPropertyBoolean('PVF_SolcastDaylightOnly', true);
        $this->RegisterPropertyInteger('PVF_SolcastOffsetMin',    30);
        $this->RegisterPropertyInteger('PVF_SolcastDailyBudget',  10);

        // PV-Generatoren: je Dachfläche/MPP-Tracker.
        // { Name, Tilt, Azimuth(-180..180,0=Süd), kWp, PowerVar, SolcastId, Factor }
        $this->RegisterPropertyString('PVGenerators',       '[]');

        // Selbstkalibrierung (Open-Meteo): gemessen vs. vorhergesagt.
        $this->RegisterPropertyBoolean('PVF_Calibrate',     false);
        // Schneebedeckung (FrigateHub `snow_pv`) in die heutige Prognose einrechnen. Standard AUS: ohne
        // Zustimmung ändert sich nie ein Prognosewert; das Feld `moduleCover` wird trotzdem gemeldet.
        $this->RegisterPropertyBoolean('PVF_SnowAdjust',    false);
        // Schnee aus den Wetterdaten (heute und Folgetage): 0 = aus, 1 = nur Warnung (Standard, ändert keinen
        // Prognosewert), 2 = Warnung und Ertrag abziehen. Zwischenspeicher der stündlichen Wetterwerte.
        $this->RegisterPropertyInteger('PVF_SnowForecast',  PVF_SNOW_WARN);
        $this->RegisterAttributeString('PVF_SnowWeather', '');
        $this->RegisterPropertyInteger('PVF_CalibDays',     21);
        // Einheit der gemessenen Generator-Leistung: 0=W, 1=kW, 2=automatisch.
        $this->RegisterPropertyInteger('PVF_PowerUnit',     2);

        // Zeitliche Auflösung (60/30/15 min). Quellen liefern stündlich;
        // feinere Stufen werden interpoliert (zur Deckung mit der Lastprognose).
        $this->RegisterPropertyInteger('PVF_Resolution',    60);

        // Ausgabe
        $this->ensureNrgPercentProfile();
        $this->RegisterVariableString('PVF_Today',     $this->t('PV forecast today (JSON)'),      '', 10);
        $this->RegisterVariableString('PVF_Tomorrow',  $this->t('PV forecast tomorrow (JSON)'),     '', 20);
        $this->RegisterVariableString('PVF_DayAfter',  $this->t('PV forecast day after tomorrow (JSON)'), '', 30);
        $this->RegisterVariableFloat( 'PVF_kWhToday',    $this->t('Expected PV today (kWh)'),     '~Electricity', 40);
        $this->RegisterVariableFloat( 'PVF_kWhTomorrow', $this->t('Expected PV tomorrow (kWh)'),    '~Electricity', 50);
        $this->RegisterVariableFloat( 'PVF_kWhDayAfter', $this->t('Expected PV day after tomorrow (kWh)'),'~Electricity', 60);
        // Horizont-Erweiterung 3→5 Tage (20.08.2026): neue Idents für Tag 3/4,
        // bestehende Today/Tomorrow/DayAfter bewusst unverändert (Archivhistorie).
        $this->RegisterVariableString('PVF_Day3',      $this->t('PV forecast in 3 days (JSON)'), '', 65);
        $this->RegisterVariableString('PVF_Day4',      $this->t('PV forecast in 4 days (JSON)'), '', 68);
        $this->RegisterVariableFloat( 'PVF_kWhDay3',     $this->t('Expected PV in 3 days (kWh)'), '~Electricity', 70);
        $this->RegisterVariableFloat( 'PVF_kWhDay4',     $this->t('Expected PV in 4 days (kWh)'), '~Electricity', 75);
        $this->RegisterVariableString('PVF_Status',    'Status',                    '', 70);
        $this->RegisterVariableInteger('PVF_LastUpdate',$this->t('Last calculation'),        '~UnixTimestamp', 80);
        $this->RegisterVariableFloat( 'PVF_ErrorMAPE', $this->t('Forecast error |Ø| (%)'),    'NRG.Percent', 82);
        $this->RegisterVariableString('PVF_Accuracy',  $this->t('Forecast accuracy (planned vs. actual)'),'', 84);
        // Gesamte Modulfläche (m²) aus der Generatorliste — z.B. für das Modul InverterHub.
        $this->RegisterVariableFloat( 'PVF_ModuleArea', $this->t('Total module area (m²)'),   '', 86);
        // Schneewarnung für eigene Automationen: -1 unbekannt (ausgeschaltet/keine Daten), 0 keine, 1 möglich,
        // 2 wahrscheinlich.
        $this->ensureSnowProfile();
        $this->RegisterVariableInteger('PVF_SnowToday',    $this->t('Snow warning today'),    'PVF.SnowRisk', 90);
        $this->RegisterVariableInteger('PVF_SnowTomorrow', $this->t('Snow warning tomorrow'), 'PVF.SnowRisk', 91);

        // Tages-Snapshots der Prognose (für spätere Soll-vs-Ist-Kontrolle je Tag)
        $this->RegisterAttributeString('PVF_Snapshots', '');
        // Zusätzliche untertägige Prognose-Stände (Day-Ahead-Snapshot bleibt
        // in PVF_Snapshots unberührt) — Grundlage für eine spätere
        // Day-Ahead-vs-Intraday-Auswertung (Fund EMS-Sitzung, 12.09.2026,
        // mit Dietmar priorisiert), s. saveIntradaySnapshot().
        $this->RegisterAttributeString('PVF_IntradaySnapshots', '');
        // Empirische Quantile der Prognosefehler (Ist/Soll) für Band/Korrektur.
        $this->RegisterAttributeString('PVF_Residuals', '');
        // Strukturierte Prognosegüte-Kennzahlen für externe Abfrage (EMS'
        // netzdienlicher Baustein B1, 13.09.2026) — GetAccuracy() liefert
        // daraus zusammen mit PVF_Residuals den Vertrag PVF_CONTRACT_ACCURACY.
        $this->RegisterAttributeString('PVF_AccuracyDetail', '');
        // 0 = aus (Band der Quelle), 1 = Band aus Residuen,
        // 2 = Band + Pegelkorrektur aus Residuen.
        $this->RegisterPropertyInteger('PVF_ResidualMode', 0);

        $this->RegisterTimer('PVF_RebuildTimer', 0, 'PVF_Rebuild($_IPS[\'TARGET\']);');
        // Tageswechsel: gespeicherte Tage um Mitternacht verschieben (siehe RollDay()).
        $this->RegisterTimer('PVF_DayRollTimer', 0, 'PVF_RollDay($_IPS[\'TARGET\']);');

        // Solcast-API-Schlüssel: das Formularfeld (Property, PasswordTextBox)
        // dient nur der Eingabe. Der wirksame Wert liegt in einem Attribut
        // (nicht im Formular sichtbar, nicht in Exporten). Ein kurzer
        // Einmal-Timer räumt das Formularfeld unmittelbar nach dem Speichern
        // leer — asynchron, damit kein rekursiver ApplyChanges()-Aufruf
        // innerhalb des laufenden ApplyChanges() nötig ist.
        $this->RegisterPropertyString('FormLayout', '[]');
        $this->RegisterPropertyBoolean('FormLayoutDefault', false);
        $this->RegisterAttributeString('PVF_SolcastSecret', '');
        $this->RegisterTimer('PVF_ClearSolcastKeyTimer', 0, 'PVF_ClearSolcastKey($_IPS[\'TARGET\']);');

        // Solcast-Antwort-Cache je Resource-ID + Abkühlphase nach HTTP 429
        // (Forum-Meldung cbeham, 30.08.2026): Das Solcast-Gratiskonto erlaubt
        // nur ~10 API-Abrufe pro TAG, und jede Neuberechnung kostete bisher
        // einen Live-Abruf JE GENERATOR — beim Einrichten/Testen (mehrfach
        // „Prognose jetzt neu berechnen") war das Kontingent binnen Minuten
        // erschöpft, danach kam dauerhaft 429 und wir lieferten eine
        // Null-Prognose statt der letzten gültigen. Cache-Format:
        // { rid: {ts, byDate} }, Abkühlphase als Unix-Zeitstempel.
        $this->RegisterAttributeString('PVF_SolcastCache', '');
        $this->RegisterAttributeInteger('PVF_SolcastCooldownUntil', 0);
        // Eigene Abrufe des laufenden Tages: {date: 'Y-m-d', n: Anzahl} (Tagesbudget)
        $this->RegisterAttributeString('PVF_SolcastCalls', '');

        // Abruf-Pause nach fehlgeschlagenem Modellaufbau (alle Quellen): Bis dahin
        // löst GetForecast() keinen weiteren Live-Abruf aus (siehe computeForecast()).
        $this->RegisterAttributeInteger('PVF_ModelFailUntil', 0);

        // Übergangsband: relatives Unsicherheitsband (P10/P90 zu P50, ohne Pegel) aus den Tagen
        // VOR der Kurvenform-/Lernumstellung (Build 115/116), solange die Residuen neu lernen.
        $this->RegisterAttributeString('PVF_TransitionBand', '');
        // Letzter guter Kalibrierfaktor je Generator (PowerVar-ID → {f, ts}), Rückfall bei Abruf-Ausfall.
        $this->RegisterAttributeString('PVF_CalibCache', '');
        // Außentemperatur-Vorhersage (Open-Meteo) für GetTemperatureForecast: {ts, lat, lon, days:{Y-m-d:[mean,min,max]}}.
        $this->RegisterAttributeString('PVF_TempFc', '');
    }

    public function Destroy()
    {
        parent::Destroy();
    }

    /**
     * Baut das Formular aus form.json und ergänzt die drei dynamischen,
     * verbundweit einheitlichen Elemente (SUITE.md „Einheitliche Formular-
     * Optik"): Versionszeile im Doku-Panel, dismissibler Forum-Hinweis,
     * versionsscharf dismissibler „Was ist neu"-Banner ganz oben.
     */
    public function GetConfigurationForm()
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);

        foreach ($form['elements'] as &$el) {
            if (($el['type'] ?? '') === 'ExpansionPanel' && ($el['name'] ?? '') === 'PanelDokumentation') {
                array_unshift($el['items'], $this->VersionLabel());
                break;
            }
        }
        unset($el);

        // Standort auf der Karte wählen: der Marker steht auf dem eingetragenen Standort, sonst auf dem der Symcon-Installation.
        $locSrc = $this->wizardLocationSource();
        $this->patchElementByName($form['elements'], 'MapLocation', ['value' => json_encode(['latitude' => $locSrc[0], 'longitude' => $locSrc[1]])]);

        // Einrichtungsassistent (nur ab Symcon 9.1): als erstes Element im Panel „PV-Generatoren“.
        if ($this->wizardAvailable() || $this->hasGeneratorBackup()) {
            foreach ($form['elements'] as &$pel) {
                if (($pel['type'] ?? '') === 'ExpansionPanel' && ($pel['name'] ?? '') === 'PanelGeneratoren') {
                    if ($this->hasGeneratorBackup()) { array_unshift($pel['items'], $this->restoreButton()); }
                    if ($this->wizardAvailable()) {
                        array_unshift($pel['items'], ['type' => 'Button', 'name' => 'SetupWizardButton', 'caption' => 'Setup assistant: add generators', 'onClick' => 'PVF_WizardOpen($id);']);
                    }
                    break;
                }
            }
            unset($pel);
            // Das Fenster des Assistenten: öffnet sich beim Öffnen des Formulars von selbst, solange noch kein Generator gespeichert ist
            // (neue Instanz); sonst mit dem Knopf. Wie in der Verschattung ein PopupAlert (Dietmar 30.11.2026).
            if ($this->wizardAvailable()) { $form['elements'][] = $this->setupWizard(); }
        }

        // Verbund-Verbindungen live sichtbar machen (SUITE.md „Formular-Konvention",
        // Statuszeilen): je automatischer Erkennung eine live berechnete Zeile.
        $lines = $this->connectionStatusLines();
        foreach ($lines as $name => $caption) {
            $this->patchElementByName($form['elements'], $name, ['caption' => $caption, 'color' => $this->lineColor($caption)]);
        }
        // Ohne AC-Grenze gibt es nichts zu melden: die Zeile bleibt dann ausgeblendet statt leer zu stehen.
        if (($lines['ConnStatusACLimit'] ?? '') === '') {
            $this->patchElementByName($form['elements'], 'ConnStatusACLimit', ['visible' => false]);
        }
        // Ohne übernommene Registerdaten gibt es nichts zu vergleichen: die Zeile bleibt ausgeblendet.
        if (($lines['ConnStatusRegister'] ?? '') === '') {
            $this->patchElementByName($form['elements'], 'ConnStatusRegister', ['visible' => false]);
        }
        // Einheit kommt automatisch (🔗): Eingabefeld nicht leer stehen lassen (SUITE.md „Eingabefeld
        // ersetzen"). Die Erkennung über Größenordnung kann bei großen kW-Anlagen irren, deshalb bleibt
        // ein bewusstes Überschreiben möglich — das Feld liegt in einem eingeklappten Panel „Einheit selbst
        // festlegen"; nur wo die Automatik nichts Sicheres liefert (⚠️) oder eine eigene Angabe gilt (✏️),
        // ist es aufgeklappt. Der automatische Wert wird nie ins Feld geschrieben.
        $unitOpen = (strpos($lines['ConnStatusUnit'], '⚠️') === 0 || strpos($lines['ConnStatusUnit'], '✏️') === 0);
        $this->patchElementByName($form['elements'], 'UnitOverridePanel', ['expanded' => $unitOpen]);

        // Fachpanels nach der Einstellung „Formular: Aufbau“ ordnen, auf-/zuklappen oder ausblenden
        // (SUITE.md 3a). Oben stehen Wozu, Neu und Dokumentation fest, unten Aufbau, Forum und Lizenz.
        $free   = $this->takeFachPanels($form['elements']);
        $layout = $this->formLayout(array_keys($free));
        foreach ($layout as $key => $l) {
            $panel = $free[$key];
            if ($l['open'] === 'open') {
                $panel['expanded'] = true;
            } elseif ($l['open'] === 'closed') {
                $panel['expanded'] = false;
            } elseif ($l['open'] === 'hidden') {
                // Nicht weglassen: die Felder bleiben im Formular, gespeicherte Werte bleiben beim „Übernehmen“ erhalten
                $panel['visible'] = false;
            }
            $form['elements'][] = $panel;
        }
        $form['elements'][] = $this->LayoutPanel($layout, $free);

        if (self::FORUM_THREAD_URL !== '' && !$this->ReadAttributeBoolean(self::ATTR_REVIEW_HINT_GONE)) {
            $form['elements'][] = [
                'type' => 'ExpansionPanel',
                'name' => 'ForumHintPanel',
                'expanded' => true,
                'caption' => '💬  Feedback in the Symcon forum',
                'items' => [
                    ['type' => 'Label', 'caption' => 'Feedback, bugs and wishes are explicitly welcome in the forum thread.'],
                    ['type' => 'Button', 'caption' => 'To the forum thread', 'onClick' => "echo '" . self::FORUM_THREAD_URL . "';", 'link' => true],
                    ['type' => 'Button', 'caption' => 'Got it – don’t show again', 'onClick' => 'PVF_DismissForumHint($id);'],
                ],
            ];
        }

        $form['elements'][] = $this->LicenseHint();

        $banner = $this->newsBanner();
        if ($banner !== null) {
            array_unshift($form['elements'], $banner);
        }

        $purpose = $this->PurposeIntro();
        if ($purpose !== null) {
            array_unshift($form['elements'], $purpose);
        }

        // Lizenzhinweis ganz oben, solange die Gewerbegrenze überschritten ist und noch kein gültiger Schlüssel gilt.
        $lic = $this->licenseInfo();
        if (in_array($lic['state'], ['trial', 'paused'], true)) {
            array_unshift($form['elements'], [
                'type' => 'ExpansionPanel', 'name' => 'LicenseNotice', 'expanded' => true,
                'caption' => $lic['state'] === 'paused' ? $this->t('⛔ License required') : $this->t('⚠️ License required for this installation'),
                'items' => [
                    ['type' => 'Label', 'name' => 'LicenseNoticeText', 'caption' => $this->licenseNotice($lic)],
                    ['type' => 'Label', 'caption' => 'Enter the license key at the bottom of this form under “About this module”. The license applies to the whole NRG-Stack: one key is enough for all modules.'],
                ],
            ]);
        }

        return json_encode($form);
    }

    /** Fachpanels des Formulars: Schlüssel => Name des ExpansionPanels in form.json, in Standardreihenfolge. */
    private const FACH_PANELS = ['allgemein' => 'PanelAllgemein', 'quelle' => 'PanelQuelle', 'generatoren' => 'PanelGeneratoren', 'kalibrierung' => 'PanelKalibrierung'];

    /**
     * Reihenfolge und Aufklapp-Zustand der Fachpanels aus der Einstellung „FormLayout“ (SUITE.md
     * „Formular: Aufbau“). Unbekannte oder fehlende Einträge fallen auf die Standardreihenfolge
     * und „Standard“ zurück.
     *
     * @param string[] $keys Schlüssel der Fachpanels in Standardreihenfolge
     * @return array key => ['open' => 'std'|'open'|'closed'|'hidden', 'pos' => int, 'idx' => int], in anzuwendender Reihenfolge
     */
    private function formLayout(array $keys): array
    {
        // „Standardaufbau verwenden“ (Knopf „Auf Standard zurücksetzen“) hat Vorrang vor der Tabelle
        $saved = $this->ReadPropertyBoolean('FormLayoutDefault') ? [] : json_decode((string)$this->ReadPropertyString('FormLayout'), true);
        $by = [];
        foreach (is_array($saved) ? $saved : [] as $row) {
            if (is_array($row) && isset($row['Key'])) {
                $by[(string)$row['Key']] = $row;
            }
        }
        $out = [];
        foreach ($keys as $i => $k) {
            $r = $by[$k] ?? [];
            // Kontrollkästchen; Vorrang bei Widerspruch: ausgeblendet vor zugeklappt vor aufgeklappt, keines = Standard
            $open = !empty($r['Hidden']) ? 'hidden' : (!empty($r['Closed']) ? 'closed' : (!empty($r['Opened']) ? 'open' : 'std'));
            $out[$k] = [
                'open' => $open,
                'pos'  => isset($r['Pos']) ? max(1, min(99, (int)$r['Pos'])) : $i + 1,
                'idx'  => $i,
            ];
        }
        uasort($out, function ($a, $b) { return [$a['pos'], $a['idx']] <=> [$b['pos'], $b['idx']]; });
        return $out;
    }

    /** Nimmt die Fachpanels aus den Formularelementen heraus: key => Panel; übrige Elemente bleiben stehen. */
    private function takeFachPanels(array &$elements): array
    {
        $free = [];
        $rest = [];
        $byName = array_flip(self::FACH_PANELS);
        foreach ($elements as $el) {
            $n = (string)($el['name'] ?? '');
            if (($el['type'] ?? '') === 'ExpansionPanel' && isset($byName[$n])) {
                $free[$byName[$n]] = $el;
            } else {
                $rest[] = $el;
            }
        }
        $elements = $rest;
        // Standardreihenfolge der Schlüssel herstellen
        $sorted = [];
        foreach (array_keys(self::FACH_PANELS) as $k) {
            if (isset($free[$k])) { $sorted[$k] = $free[$k]; }
        }
        return $sorted;
    }

    /** Wählbarer Aufbau des Formulars: je Fachpanel Aufklapp-Zustand beim Öffnen und Position. */
    private function LayoutPanel(array $layout, array $free): array
    {
        $rows   = [];
        $hidden = [];
        foreach ($layout as $key => $l) {
            $name = trim((string)preg_replace('/\s*\(.*$/u', '', $this->t((string)($free[$key]['caption'] ?? $key))));
            $rows[] = ['Key' => $key, 'Panel' => $name, 'Opened' => $l['open'] === 'open', 'Closed' => $l['open'] === 'closed',
                'Hidden' => $l['open'] === 'hidden', 'Pos' => $l['pos']];
            if ($l['open'] === 'hidden') {
                $hidden[] = trim((string)preg_replace('/^[^\p{L}\p{N}]+/u', '', $name));
            }
        }
        $hiddenLine = $hidden
            ? [['type' => 'Label', 'caption' => $this->t('🙈 Hidden: %s — to show again, remove the tick under “Hidden”. Hidden sections keep working, only the display is missing.', implode(', ', $hidden))]]
            : [];
        return [
            'type' => 'ExpansionPanel', 'name' => 'LayoutPanel', 'expanded' => false,
            'caption' => $this->t('🪟 Form: layout%s', $hidden ? $this->t(' (%d hidden)', count($hidden)) : ''),
            'items' => array_merge($hiddenLine, [
                ['type' => 'Label', 'caption' => 'Here you set which sections are expanded when the form opens and in which order they appear. Symcon does not remember expanding and collapsing by itself, so the setting here applies every time the form opens. It takes effect after “Apply” the next time the form is opened.'],
                ['type' => 'Label', 'caption' => 'No tick means “Default”: as the module intends it (e.g. “General” expanded). If you choose “Collapsed”, you will not see anything new there right away either. The position is a number; with equal numbers the default order is kept. “Hidden” removes a section from the display without losing anything: its settings are kept and keep working (meant for sections you rarely need). To show it again, remove the tick under “Hidden” or click “Reset to default”. If several ticks are set, “Hidden” beats “Collapsed” beats “Expanded”. The sections at the top (purpose, news, documentation) and at the bottom (feedback, about this module) stay where they are and cannot be hidden.'],
                ['type' => 'CheckBox', 'name' => 'FormLayoutDefault', 'caption' => 'Use default layout (ignore table)'],
                [
                    'type' => 'List', 'name' => 'FormLayout', 'caption' => 'Sections', 'rowCount' => count($rows), 'add' => false, 'delete' => false,
                    'loadValuesFromConfiguration' => false,
                    'values' => $rows,
                    'columns' => [
                        ['caption' => 'Section', 'name' => 'Panel', 'width' => 'auto', 'add' => ''],
                        ['caption' => 'Key', 'name' => 'Key', 'width' => '0px', 'visible' => false, 'add' => '', 'save' => true],
                        ['caption' => 'Expanded', 'name' => 'Opened', 'width' => '110px', 'add' => false, 'edit' => ['type' => 'CheckBox']],
                        ['caption' => 'Collapsed', 'name' => 'Closed', 'width' => '110px', 'add' => false, 'edit' => ['type' => 'CheckBox']],
                        ['caption' => '🙈 Hidden', 'name' => 'Hidden', 'width' => '130px', 'add' => false, 'edit' => ['type' => 'CheckBox']],
                        ['caption' => 'Position', 'name' => 'Pos', 'width' => '100px', 'add' => 1, 'edit' => ['type' => 'NumberSpinner', 'minimum' => 1, 'maximum' => 99]],
                    ],
                ],
                ['type' => 'Button', 'caption' => '↩️ Reset to default', 'onClick' => 'echo PVF_ResetFormLayout($id);'],
            ]),
        ];
    }

    /**
     * „Auf Standard zurücksetzen“: setzt nur das einfache Feld „Standardaufbau verwenden“ im offenen Formular
     * (UpdateFormField auf ein CheckBox-Feld, der bewährte Weg). Die Tabelle wird bewusst NICHT von außen gefüllt;
     * gilt nach „Übernehmen“, die Tabelle zeigt dann beim nächsten Öffnen den Standard.
     */
    public function ResetFormLayout(): string
    {
        $this->UpdateFormField('FormLayoutDefault', 'value', true);
        return $this->t('ℹ️ Default layout selected. Click “Apply” below to save, then reopen the form.');
    }

    /**
     * Setzt Eigenschaften (caption, visible, expanded …) eines benannten Elements an beliebiger
     * Tiefe im Formular (ExpansionPanel/RowLayout/… verschachteln). Nur die oberste Ebene
     * abzusuchen war der Fehler im Szenariorechner — deshalb rekursiv.
     * Liefert false, wenn das Element nicht gefunden wurde.
     */
    private function patchElementByName(array &$elements, string $name, array $patch): bool
    {
        foreach ($elements as &$el) {
            if (!is_array($el)) { continue; }
            if (($el['name'] ?? '') === $name) {
                $el = array_merge($el, $patch);
                return true;
            }
            foreach (['items', 'elements'] as $child) {
                if (isset($el[$child]) && is_array($el[$child]) && $this->patchElementByName($el[$child], $name, $patch)) {
                    return true;
                }
            }
            if (isset($el['popup']['items']) && is_array($el['popup']['items']) && $this->patchElementByName($el['popup']['items'], $name, $patch)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Wert eines Auswahlfelds: der gerade im Formular gewählte (onChange, noch nicht gespeichert)
     * oder — beim Öffnen — der gespeicherte. So folgt die Statuszeile der Auswahl, nicht dem Speicherstand.
     */
    private function selectedInt(string $prop): int
    {
        return array_key_exists($prop, $this->formOverride) ? (int)$this->formOverride[$prop] : $this->ReadPropertyInteger($prop);
    }

    /**
     * Farbe einer Statuszeile nach ihrem Symbol (SUITE.md „Wert kommt automatisch“): 🔗 automatisch übernommen
     * grün, ⛔ Pflichtangabe fehlt rot, alles andere Standardfarbe (-1).
     */
    private function lineColor(string $line): int
    {
        if (strpos($line, '🔗') === 0) { return 0x2E8B3D; }
        if (strpos($line, '⛔') === 0) { return 0xFF0000; }
        return -1;
    }

    /** onChange der Einheit: Statuszeile live nachziehen (SUITE.md „Zeile folgt der Auswahl"). */
    public function PreviewSelection(string $prop, int $value): void
    {
        if ($prop !== 'PVF_PowerUnit') { return; }
        $this->formOverride[$prop] = $value;
        $lines = $this->connectionStatusLines();
        $this->UpdateFormField('ConnStatusUnit', 'caption', $lines['ConnStatusUnit']);
        $this->UpdateFormField('ConnStatusUnit', 'color', $this->lineColor($lines['ConnStatusUnit']));
    }

    /**
     * Live berechnete Verbindungs-Statuszeilen (name des Labels => Text).
     * Jede Zeile zeigt, was das Modul tatsächlich erkannt hat und welche Werte
     * es daraus übernimmt — oder warum nichts Brauchbares dabei herauskam.
     * Keine Zeile darf das Formular verhindern: jede Ermittlung ist einzeln
     * abgesichert und meldet im Fehlerfall ⚠️ statt zu werfen.
     */
    private function connectionStatusLines(): array
    {
        $builders = [
            'ConnStatusArchive' => 'archiveStatusLine',
            'ConnStatusUnit'    => 'unitStatusLine',
            'ConnStatusSign'    => 'signStatusLine',
            'ConnStatusAzimuth' => 'azimuthStatusLine',
            'ConnStatusACLimit' => 'acLimitStatusLine',
            'ConnStatusRegister' => 'registerStatusLine',
            'ConnStatusSolcast' => 'solcastStatusLine',
            'ConnStatusSolcastBudget' => 'solcastBudgetStatusLine',
            'ConnStatusEms'     => 'emsStatusLine',
            'ConnStatusSnow'    => 'snowStatusLine',
            'ConnStatusSnowForecast' => 'snowForecastStatusLine',
        ];
        $out = [];
        foreach ($builders as $name => $method) {
            try {
                $out[$name] = $this->$method();
            } catch (\Throwable $e) {
                $out[$name] = $this->t('⚠️ Could not determine status: %s', $e->getMessage());
            }
        }
        return $out;
    }

    /** Gemessene Leistungsvariablen (PowerVar) der Generatoren: [ID => Generatorname]. */
    private function powerVarsByGenerator(): array
    {
        $out = [];
        foreach ($this->pvGenerators() as $g) {
            if ($g['powervar'] > 0 && !isset($out[$g['powervar']])) {
                $out[$g['powervar']] = ($g['name'] !== '') ? $g['name'] : $this->t('Generator');
            }
        }
        return $out;
    }

    /** Archiv-Control und Archivierung der gemessenen Leistung (für Kalibrierung und Prognosegüte). */
    private function archiveStatusLine(): string
    {
        $vars = $this->powerVarsByGenerator();
        $aid = $this->archiveID();
        if (count($vars) === 0) {
            return $this->t('ℹ️ Archive: no measured power (PowerVar) entered for the generators – self-calibration and forecast accuracy are off, the forecast itself runs without them.');
        }
        if ($aid <= 0) {
            return $this->t('⚠️ Archive: no Archive Control instance found – self-calibration and forecast accuracy cannot read the measured power.');
        }
        $head = $this->t('Archive: connected to “%s” (#%d, detected automatically)', IPS_GetName($aid), $aid);
        $missing = [];
        foreach ($vars as $vid => $name) {
            if (!IPS_VariableExists($vid)) { $missing[] = $this->t('%s (#%d does not exist)', $name, $vid); }
            elseif (!$this->isLogged($aid, $vid)) { $missing[] = $this->t('%s (#%d not archived)', $name, $vid); }
        }
        if (count($missing) > 0) {
            return '⚠️ ' . $this->t('%s, but without usable measured values for: %s – enable archiving there, otherwise this generator is not calibrated.', $head, implode(', ', $missing));
        }
        $shared = $this->sharedPowerVars();
        if (count($shared) > 0) {
            $names = [];
            foreach ($shared as $vid => $list) { $names[] = implode(' + ', $list) . ' (#' . $vid . ')'; }
            return '⚠️ ' . $this->t('%s. The same power variable is entered for several generators: %s. For the forecast accuracy it counts once; the self-calibration skips these generators (switch “Calibrate” off there). With several orientations on one inverter, enter the variable in only one row.', $head, implode('; ', $names));
        }
        return '✅ ' . $this->t('%s. Taken over: measured power of %d generator(s) for self-calibration and forecast accuracy.', $head, count($vars));
    }

    /**
     * Leistungsvariablen, die in mehr als einer Generatorzeile stehen: [Variablen-ID => [Zeilennamen]]. Typisch: ein
     * Wechselrichter mit mehreren Ausrichtungen und nur einer Gesamtleistung (Forum Slummi, 29.11.2026). Die Messung
     * gehört dann keiner einzelnen Zeile; sie darf für die Prognosegüte nur einmal zählen und taugt nicht zur
     * zeilenweisen Selbstkalibrierung.
     */
    private function sharedPowerVars(): array
    {
        $by = [];
        foreach ($this->pvGenerators() as $g) {
            if ($g['powervar'] > 0) { $by[$g['powervar']][] = ($g['name'] !== '') ? $g['name'] : $this->t('Generator'); }
        }
        return array_filter($by, function ($l) { return count($l) > 1; });
    }

    /** Einheit (W/kW) je gemessener Leistungsvariable, mit Quelle der Erkennung. */
    private function unitStatusLine(): string
    {
        $mode = $this->selectedInt('PVF_PowerUnit');
        if ($mode === 0 || $mode === 1) {
            return $this->t('✏️ Unit: fixed to %s (own setting, overrides the automatic detection) – applies to all measured power variables.', $mode === 1 ? 'kW' : 'W');
        }
        $vars = $this->powerVarsByGenerator();
        if (count($vars) === 0) {
            return $this->t('ℹ️ Unit: no measured power (PowerVar) selected yet – the unit (W/kW) is detected automatically per variable as soon as one is selected.');
        }
        $lines = [];
        $unsure = false;
        foreach ($vars as $vid => $gen) {
            $name = $this->t('%s – “%s” (#%d)', $gen, IPS_VariableExists($vid) ? IPS_GetName($vid) : '?', $vid);
            if (!IPS_VariableExists($vid)) {
                $lines[] = $this->t('• %s: variable does not exist', $name);
                $unsure = true;
                continue;
            }
            $u = $this->autoPowerUnit($vid);
            $unit = ($u['factor'] == 1000.0) ? 'kW' : (($u['factor'] == 1000000.0) ? 'MW' : 'W');
            if ($u['source'] === 'profile') {
                $lines[] = $this->t('• %s: %s – from the profile suffix “%s”', $name, $unit, $u['detail']);
            } elseif ($u['source'] === 'magnitude') {
                $lines[] = $this->t('• %s: %s – from the order of magnitude (daily maximum of the last 365 days %s)', $name, $unit, $u['detail']);
            } else {
                $lines[] = $this->t('• %s: W assumed – neither a profile suffix nor evaluable archive data; for a kW variable please set it manually above', $name);
                $unsure = true;
            }
        }
        return ($unsure ? '⚠️' : '🔗') . ' ' . $this->t('Unit (taken over automatically):') . "\n" . implode("\n", $lines);
    }

    /**
     * Vorzeichen der gemessenen Leistung je Generator (Spalte „Vorzeichen umkehren"). Prüft an den Tageswerten der
     * letzten 7 Tage, ob eine nicht umgekehrte Variable die Erzeugung negativ liefert (dann ⚠️ mit Hinweis) oder
     * eine umgekehrte positiv (Umkehr würde alles auf 0 setzen). Nur Hinweis, es wird nichts selbst umgestellt.
     */
    /**
     * Azimut-Plausibilität (Forum 20.11. und 28.11.2026: zweimal 180 aus einem anderen Programm übernommen, in dem 180°
     * Süd heißt — bei uns ist 0° Süd und ±180° Nord, die Anlage zeigt dann für das Modul nach Norden und die Prognose
     * fällt auf einen Bruchteil). Die kWp-gewichtete Ausrichtung wird über Einheitsvektoren gemittelt, damit −170° und
     * +170° (beide nach Norden) nicht zu 0° verrechnet werden. Auf der Südhalbkugel ist Norden die Sonnenseite, dort
     * keine Warnung. Rein anzeigend, ändert nichts an der Rechnung.
     */
    private function azimuthStatusLine(): string
    {
        $sx = 0.0; $sy = 0.0; $sum = 0.0;
        foreach ($this->pvGenerators() as $g) {
            $w = max(0.0, (float)$g['kwp']);
            if ($w <= 0.0) { continue; }
            $a = deg2rad((float)$g['az']);
            $sx += $w * sin($a);
            $sy += $w * cos($a);
            $sum += $w;
        }
        $legend = $this->t('0° = south, −90° = east, +90° = west, ±180° = north');
        if ($sum <= 0.0) {
            return $this->t('ℹ️ Azimuth: no generator with kWp entered yet (%s).', $legend);
        }
        $mean = rad2deg(atan2($sx, $sy));
        $strength = sqrt($sx * $sx + $sy * $sy) / $sum;
        $deg = (int)round($mean);
        $north = ($sy / $sum) < -0.7071;
        if ($north && $this->ReadPropertyFloat('PVF_Latitude') >= 0.0) {
            return $this->t('⚠️ Azimuth: the generators face mostly north (about %d°). Did you mean south? In this module %s – some programs count differently, for example 180° = south.', $deg, $legend);
        }
        if ($strength < 0.35) {
            return $this->t('ℹ️ Azimuth: the generators face in different directions (%s).', $legend);
        }
        return $this->t('ℹ️ Azimuth: the generators face %s (about %d°; %s).', $this->azimuthDirection($mean), $deg, $legend);
    }

    /**
     * Abgleich der eingetragenen Generatoren mit den Registerdaten, die der Einrichtungsassistent übernommen hat (Dietmar 30.11.2026:
     * „nur als Hinweis, es soll auch Leute geben, die bewusst solche Daten verfälschen“; kein Abhaken, nichts wird gesperrt). Leer, wenn
     * keine Registerdaten übernommen wurden oder kein Generator mit kWp eingetragen ist. Verglichen werden Leistung (Summe der kWp),
     * Modulzahl (nur wenn bei allen Generatoren eingetragen) und, wo das Register Klassen kennt (Deutschland), Ausrichtung und Neigung.
     */
    private function registerStatusLine(): string
    {
        $ri = $this->GetRegisterInfo();
        if (empty($ri['available'])) { return ''; }
        $kwp = 0.0; $mod = 0; $allMod = true; $azW = 0.0; $tiltW = 0.0; $n = 0;
        foreach ($this->pvGenerators() as $g) {
            if ($g['kwp'] <= 0.0) { continue; }
            $n++;
            $kwp += $g['kwp'];
            if ($g['modules'] > 0) { $mod += $g['modules']; } else { $allMod = false; }
            $azW += $g['az'] * $g['kwp'];
            $tiltW += $g['tilt'] * $g['kwp'];
        }
        if ($n === 0 || $kwp <= 0.0) { return ''; }
        $diff = [];
        $regKwp = (float)$ri['kwp'];
        if ($regKwp > 0.0 && abs($kwp - $regKwp) > max(0.01 * $regKwp, 0.05)) {
            $diff[] = $this->t('power: your generators add up to %s kWp, the register entry has %s kWp', $this->shortNumber($kwp), $this->shortNumber($regKwp));
        }
        if ((int)$ri['modules'] > 0 && $allMod && $mod !== (int)$ri['modules']) {
            $diff[] = $this->t('modules: %d entered, %d in the register', $mod, (int)$ri['modules']);
        }
        // Ausrichtung und Neigung: das deutsche Register nennt nur Klassen, die Mitte der Klasse ist grob; deshalb großzügige Grenzen
        if (($ri['source'] ?? '') === 'mastr') {
            $azAvg = $azW / $kwp;
            if ($ri['azimuth'] !== null && abs($azAvg - (float)$ri['azimuth']) > 60.0) {
                $diff[] = $this->t('direction: the register says %s, your generators point about %s° (0° = south)', (string)$ri['azimuthClass'], (string)round($azAvg));
            }
            $tiltAvg = $tiltW / $kwp;
            if (preg_match('/(\d+)\s*-\s*(\d+)/u', (string)$ri['tiltClass'], $m) && ($tiltAvg < (float)$m[1] - 5.0 || $tiltAvg > (float)$m[2] + 5.0)) {
                $diff[] = $this->t('tilt: the register says %s, your generators have about %s°', (string)$ri['tiltClass'], (string)round($tiltAvg));
            }
        }
        $date = ((int)$ri['fetched'] > 0) ? date('d.m.Y', (int)$ri['fetched']) : '';
        if (count($diff) === 0) {
            return $this->t('✅ Register: your generators match the register entry taken over on %s (%s kWp).', $date, $this->shortNumber($regKwp));
        }
        return $this->t('ℹ️ Register: your entries differ from the register entry taken over on %s – %s. This is only a hint: the register can be outdated or wrong, and a changed plant is a good reason for a difference.', $date, implode('; ', $diff));
    }

    /**
     * Statuszeile zur AC-Grenze (leer ohne Grenze). Warnt bei unplausiblen Werten (z. B. W statt kW eingetragen) und sagt,
     * ob die Grenze überhaupt wirken kann (nur wenn die DC-Leistung höher ist).
     */
    private function acLimitStatusLine(): string
    {
        $lim = $this->ReadPropertyFloat('PVF_ACLimit');
        if (!is_finite($lim) || $lim <= 0.0) { return ''; }
        $kwp = 0.0;
        foreach ($this->pvGenerators() as $g) { $kwp += max(0.0, (float)$g['kwp']); }
        if ($kwp <= 0.0) {
            return $this->t('ℹ️ Inverter power (AC): %s kW is set, but no generator with kWp is entered yet.', $this->shortNumber($lim));
        }
        if ($lim < 0.2 * $kwp) {
            return $this->t('⚠️ Inverter power (AC): %s kW is far below the DC power of %s kWp (a fifth or less). Is the value entered in kW?', $this->shortNumber($lim), $this->shortNumber($kwp));
        }
        if ($lim >= $kwp) {
            return $this->t('ℹ️ Inverter power (AC): %s kW is not below the DC power of %s kWp, so it never limits the forecast.', $this->shortNumber($lim), $this->shortNumber($kwp));
        }
        return $this->t('✅ Inverter power (AC): the forecast stays at or below %s kW (DC power %s kWp, ratio %s). Days at the limit are left out of the self-calibration.', $this->shortNumber($lim), $this->shortNumber($kwp), $this->shortNumber($kwp / $lim));
    }

    /** Himmelsrichtung zu einem Azimut dieses Moduls (0° = Süd, Ost negativ, West positiv, ±180° = Nord). */
    private function azimuthDirection(float $az): string
    {
        // Sektoren zu 45° um 0° (Süd), 45° (Südwest/-ost), 90° (West/Ost), 135° (Nordwest/-ost), 180° (Nord)
        $sectors = ($az < 0)
            ? [$this->t('south'), $this->t('south-east'), $this->t('east'), $this->t('north-east'), $this->t('north')]
            : [$this->t('south'), $this->t('south-west'), $this->t('west'), $this->t('north-west'), $this->t('north')];
        return $sectors[min(4, (int)floor((abs($az) + 22.5) / 45.0))];
    }

    /**
     * Azimut-Umrechner (Forum 20.11. und 28.11.2026: 180° aus einem Programm mit anderer Zählweise übernommen).
     * Rechnet einen Wert aus einer anderen Zählweise in die dieses Moduls um (0° = Süd, Ost negativ, West positiv,
     * ±180° = Nord). Quelle 0: schon diese Zählweise; 1: Kompass (Nord = 0°, Ost = 90°, Süd = 180°, West = 270°, z. B.
     * Home Assistant „Open-Meteo Solar Forecast“); 2: Solcast (Nord = 0°, gegen den Uhrzeigersinn, West = +90°,
     * Ost = −90°, Süd = ±180°, laut Solcast-Wissensdatenbank). Nur eine Rechenhilfe: Das Ergebnis wird nicht selbst
     * in die Generatorliste geschrieben, der Nutzer trägt es ein. Aufruf aus dem Formular: PVF_ConvertAzimuth($id, …).
     */
    private function azimuthFromSource(int $source, float $value): float
    {
        switch ($source) {
            case 1:  $ours = $value - 180.0; break;
            case 2:  $ours = 180.0 - $value; break;
            default: $ours = $value;
        }
        // in den Bereich (−180°, 180°] bringen
        $ours = fmod(fmod($ours + 180.0, 360.0) + 360.0, 360.0) - 180.0;
        if ($ours <= -180.0) { $ours = 180.0; }
        return round($ours, 1);
    }

    public function ConvertAzimuth(int $source, float $value): string
    {
        if (!is_finite($value) || abs($value) > 720.0) {
            return $this->t('⚠️ Please enter an angle between −360° and 360°.');
        }
        $ours = $this->azimuthFromSource($source, $value);
        $shown = (abs($ours - round($ours)) < 0.05) ? (string)(int)round($ours) : (string)$ours;
        $line = $this->t('In this module the value is %s° (%s). Enter this value in the “Azimuth” column of the generator list.', $shown, $this->azimuthDirection($ours));
        if (abs($ours) > 135.0 && $this->ReadPropertyFloat('PVF_Latitude') >= 0.0) {
            // Wie azimuthDirection(): ab 157,5° heißt die Richtung „Norden“, davor „Nordwest/Nordost“ („nahe Norden“).
            $line .= ' ' . ((abs($ours) > 157.5)
                ? $this->t('⚠️ That is north. Check whether the system really faces north.')
                : $this->t('⚠️ That is close to north. Check whether the system really faces this way.'));
        }
        return $line;
    }

    // ----------------------------------------------------------------
    //  Einrichtungsassistent (ab 0.31): PopupButton mit mehreren Seiten, nur ab Symcon 9.1
    //  Er füllt nur das Formular (UpdateFormField); gespeichert wird erst mit „Änderungen übernehmen“.
    // ----------------------------------------------------------------

    private const LOCATION_GUID = '{45E97A63-F870-408A-B259-2933F7EABF74}';

    /**
     * Schalter des Assistenten (protected = Testnaht des Prüfstands). Geschichte: Build 177 bis 179 schrieben die Generatorliste
     * per UpdateFormField(values) ins Formular, danach war eine gefüllte Liste leer gespeichert (30.11.2026). Build 181/182
     * setzten die Eigenschaften direkt (IPS_SetProperty + IPS_ApplyChanges, der Weg aus dem Wizard-Beispiel der Symcon-Doku) und
     * es funktionierte. Build 183 bis 187 versuchten es nur mit UpdateFormField (Review-Regel „Properties gehören dem Nutzer“):
     * die Console füllte die Liste dann nicht (values) bzw. blieb unbestätigt (value). Build 188 geht zurück auf den Doku-Weg,
     * mit Sicherung, Anhängen nur an die GESPEICHERTE Liste und Wiederherstellen. OFFEN: Ob die Store-Review das für eine
     * Stable zulässt (Frage an Symcon). Bis dahin nur Beta.
     */
    protected function wizardEnabled(): bool
    {
        return true;
    }

    /** Mehrseitige Popups gibt es ab Symcon 9.1; vorher bleibt das gewohnte Formular. */
    private function wizardAvailable(): bool
    {
        return $this->wizardEnabled() && function_exists('IPS_GetKernelVersion') && version_compare((string)@IPS_GetKernelVersion(), '9.1', '>=');
    }

    /** Breite/Länge der Symcon-Standortinstanz (Kerninstanz „Location“, Eigenschaft „Location“ als JSON; nur lesend) oder null. */
    private function symconLocation(): ?array
    {
        $ids = function_exists('IPS_GetInstanceListByModuleID') ? @IPS_GetInstanceListByModuleID(self::LOCATION_GUID) : [];
        foreach ((is_array($ids) ? $ids : []) as $id) {
            $l = json_decode((string)@IPS_GetProperty((int)$id, 'Location'), true);
            if (is_array($l) && ((float)($l['latitude'] ?? 0) != 0.0 || (float)($l['longitude'] ?? 0) != 0.0)) {
                return [(float)$l['latitude'], (float)$l['longitude']];
            }
        }
        return null;
    }

    /**
     * Vorbelegung der Karte (Dietmar 30.11.2026: „am besten mit den Koordinaten aus Symcon“): zuerst der Standort der
     * Symcon-Installation (Standortinstanz), sonst ein schon in diesem Formular eingetragener Standort (nicht der Platzhalter
     * 49,0 / 9,0), sonst muss der Nutzer ihn auf der Karte wählen. Rückgabe [Breite, Länge, Quelle symcon|own|none,
     * eingetragene Breite, eingetragene Länge (oder null)].
     */
    private function wizardLocationSource(): array
    {
        $lat = (float)$this->ReadPropertyFloat('PVF_Latitude');
        $lon = (float)$this->ReadPropertyFloat('PVF_Longitude');
        $own = (!(abs($lat - 49.0) < 0.0005 && abs($lon - 9.0) < 0.0005) && ($lat != 0.0 || $lon != 0.0)) ? [$lat, $lon] : null;
        $sym = $this->symconLocation();
        if ($sym !== null) { return [$sym[0], $sym[1], 'symcon', $own[0] ?? null, $own[1] ?? null]; }
        if ($own !== null) { return [$own[0], $own[1], 'own', $own[0], $own[1]]; }
        return [0.0, 0.0, 'none', null, null];
    }

    /** Breite/Länge aus dem Wert eines SelectLocation-Felds (JSON {"latitude":…,"longitude":…}) oder null. */
    private function parseLocation(string $location): ?array
    {
        $l = json_decode($location, true);
        if (!is_array($l) || !isset($l['latitude'], $l['longitude']) || !is_numeric($l['latitude']) || !is_numeric($l['longitude'])) { return null; }
        return [(float)$l['latitude'], (float)$l['longitude']];
    }

    private function wizardBuffer(): array
    {
        $b = json_decode((string)$this->ReadAttributeString('PVF_WizardBuffer'), true);
        $b = is_array($b) ? $b : [];
        return ['lat' => $b['lat'] ?? null, 'lon' => $b['lon'] ?? null, 'rows' => (isset($b['rows']) && is_array($b['rows'])) ? $b['rows'] : [],
            'reg' => (isset($b['reg']) && is_array($b['reg'])) ? $b['reg'] : ['status' => 'none', 'cands' => [], 'chosen' => null],
            'plzAuto' => (isset($b['plzAuto']) && is_array($b['plzAuto'])) ? $b['plzAuto'] : null,
            'ac' => (isset($b['ac']) && is_numeric($b['ac'])) ? (float)$b['ac'] : null];
    }

    private function wizardSave(array $b): void
    {
        $this->WriteAttributeString('PVF_WizardBuffer', json_encode($b));
    }

    /** Der Knopf im Formular: beim Öffnen beginnt der Assistent leer. */
    public function WizardStart(): void
    {
        $this->wizardSave(['lat' => null, 'lon' => null, 'rows' => [], 'reg' => ['status' => 'none', 'cands' => [], 'chosen' => null]]);
    }

    /** Seite „Standort“ (Wert des Kartenfelds als JSON): '' = in Ordnung, sonst die Fehlermeldung. */
    public function WizardValidateLocation(string $location): string
    {
        $pos = $this->parseLocation($location);
        if ($pos === null || ($pos[0] == 0.0 && $pos[1] == 0.0)) {
            return $this->t('⚠️ Please choose the location of the system on the map.');
        }
        list($lat, $lon) = $pos;
        if (!is_finite($lat) || !is_finite($lon) || abs($lat) > 90.0 || abs($lon) > 180.0) {
            return $this->t('⚠️ Please enter valid coordinates (latitude −90 … 90, longitude −180 … 180).');
        }
        if (abs($lat - 49.0) < 0.0005 && abs($lon - 9.0) < 0.0005) {
            return $this->t('⚠️ 49.0 / 9.0 is only the placeholder of the form. Please enter the real coordinates of your system.');
        }
        return '';
    }

    /** Knopf „Diesen Standort übernehmen“ im Karten-Fenster des Formulars: schreibt Breite und Länge in ihre Felder (gespeichert wird mit „Änderungen übernehmen“). */
    public function UseLocation(string $location): string
    {
        $err = $this->WizardValidateLocation($location);
        if ($err !== '') { return $err; }
        $pos = $this->parseLocation($location);
        $this->UpdateFormField('PVF_Latitude', 'value', round($pos[0], 6));
        $this->UpdateFormField('PVF_Longitude', 'value', round($pos[1], 6));
        return $this->t('✅ The location was entered into the fields latitude and longitude. Please press “Apply changes”.');
    }

    public function WizardSetLocation(string $location): void
    {
        $pos = $this->parseLocation($location);
        if ($pos === null) { return; }
        $b = $this->wizardBuffer();
        $b['lat'] = round($pos[0], 6);
        $b['lon'] = round($pos[1], 6);
        $this->wizardSave($b);
    }

    /** Seite „Generator“: prüft die Eingaben, bevor sie übernommen werden. */
    public function WizardValidateGenerator(string $name, float $modules, float $wp, float $length, float $width, float $tilt, int $source, float $azimuth, int $powerVar): string
    {
        if (trim($name) === '') { return $this->t('⚠️ Please enter a name for the generator.'); }
        if (!is_finite($modules) || $modules < 1.0 || $modules > 100000.0) { return $this->t('⚠️ Please enter the number of modules (at least 1).'); }
        if (!is_finite($wp) || $wp < 10.0 || $wp > 1000.0) { return $this->t('⚠️ Please enter the power of ONE module in Wp (from the data sheet or the label, for example 400).'); }
        if ($modules * $wp / 1000.0 > 20000.0) { return $this->t('⚠️ The power of the generator would be more than 20000 kWp. Please check the number and the power of the modules.'); }
        // Länge und Breite sind optional: 0 = nicht angegeben, sonst in mm (Datenblatt)
        if (!is_finite($length) || !is_finite($width) || $length < 0.0 || $width < 0.0 || $length > 3000.0 || $width > 3000.0) {
            return $this->t('⚠️ The module length and width are optional (leave 0 if unknown), otherwise in mm between 300 and 3000.');
        }
        if (($length > 0.0 && $length < 300.0) || ($width > 0.0 && $width < 300.0)) { return $this->t('⚠️ The module length and width are optional (leave 0 if unknown), otherwise in mm between 300 and 3000.'); }
        if (!is_finite($tilt) || $tilt < 0.0 || $tilt > 90.0) { return $this->t('⚠️ The tilt must be between 0° and 90° (0° = flat, 90° = vertical).'); }
        if (!is_finite($azimuth) || abs($azimuth) > 360.0) { return $this->t('⚠️ Please enter an angle between −360° and 360°.'); }
        // „Gemessene Leistung“ ist optional: leer, 0 oder eine Auswahl, die es nicht gibt, zählt als „keine Messung“ und
        // versperrt den Weg nie. Nur ein Widerspruch (dieselbe Variable bei zwei Generatoren) wird abgelehnt.
        if ($powerVar > 0 && IPS_VariableExists($powerVar)) {
            $used = [];
            foreach ($this->pvGenerators() as $g) { if ($g['powervar'] > 0) { $used[(int)$g['powervar']] = true; } }
            foreach ($this->wizardBuffer()['rows'] as $r) { if ((int)($r['PowerVar'] ?? 0) > 0) { $used[(int)$r['PowerVar']] = true; } }
            if (isset($used[$powerVar])) {
                return $this->t('⚠️ This power variable is already entered for another generator. For an inverter with several orientations enter it for only one generator and leave the field empty for the others.');
            }
        }
        return '';
    }

    /** Seite „Generator“, „Weiter“: legt den Generator im Zwischenspeicher ab und macht die Felder für den nächsten bereit. */
    public function WizardAddGenerator(string $name, float $modules, float $wp, float $length, float $width, float $tilt, int $source, float $azimuth, int $powerVar): void
    {
        $b = $this->wizardBuffer();
        $b['rows'][] = [
            'Name'         => trim($name),
            'Tilt'         => round($tilt, 1),
            'Azimuth'      => $this->azimuthFromSource($source, $azimuth),
            'Modules'      => (int)round($modules),
            'ModuleWp'     => round($wp, 1),
            // Die Leistung des Generators ergibt sich aus Anzahl und Leistung der Module
            'kWp'          => round(round($modules) * $wp / 1000.0, 3),
            // Beide Maße oder keines (die Fläche rechnet Länge × Breite)
            'ModuleLength' => ($length > 0.0 && $width > 0.0) ? (int)round($length) : 0,
            'ModuleWidth'  => ($length > 0.0 && $width > 0.0) ? (int)round($width) : 0,
            'PowerVar'     => ($powerVar > 0 && IPS_VariableExists($powerVar)) ? $powerVar : 0,
        ];
        $this->wizardSave($b);
        // Felder für einen weiteren Generator vorbereiten. Nur einfache Felder (Text, Zahl) werden gesetzt: die Auswahl der
        // Messvariable per UpdateFormField zu setzen warf in der Console „Cannot create property 'index_' on string“
        // (Dietmar, 30.11.2026), und die Seitenauswahl hängt bewusst nicht von diesen Feldern ab.
        $this->UpdateFormField('WizardName', 'value', $this->t('Generator %d', count($this->pvGenerators()) + count($b['rows']) + 1));
        $this->UpdateFormField('WizardModules', 'value', 0);
    }

    /** Seite „Generator“, „Zurück“: nimmt den zuletzt abgelegten Generator wieder heraus. */
    public function WizardUndoGenerator(): void
    {
        $b = $this->wizardBuffer();
        array_pop($b['rows']);
        $this->wizardSave($b);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Etappe B: Anlage im Marktstammdatenregister suchen (Dietmar 30.11.2026, „Ja, fang mit Etappe B an“).
    // Inoffizielle JSON-Schnittstelle der Weboberfläche des Registers (Bundesnetzagentur), ohne Schlüssel. Private Anlagen
    // sind anonymisiert: es gibt Leistung, Modulzahl, Nettonennleistung und die KLASSE von Ausrichtung und Neigung, aber keine
    // Anschrift. Nur auf ausdrücklichen Wunsch (Seite „Register“ im Assistenten, „Weiter“ mit ausgefüllten Feldern):
    // gesendet werden nur Postleitzahl und Leistung. Nichts davon wird protokolliert oder gespeichert (nur im Zwischenspeicher
    // des Assistenten, der beim Öffnen und mit „OK“ geleert wird).
    // ---------------------------------------------------------------------------------------------------------------

    private const MASTR_URL = 'https://www.marktstammdatenregister.de/MaStR/Einheit/EinheitJson/GetErweiterteOeffentlicheEinheitStromerzeugung';

    /** Zahl für den Filter des Registers: Punkt als Dezimaltrenner, keine unnötigen Nullen. */
    private function mastrNum(float $x): string
    {
        $t = rtrim(rtrim(number_format($x, 3, '.', ''), '0'), '.');
        return $t === '' ? '0' : $t;
    }

    /**
     * Testnaht des Prüfstands (Netzwerk): ein Abruf beim Register. Liefert den Antworttext oder null bei Verbindungsfehler/HTTP-Fehler.
     * Die Adresse enthält die Postleitzahl und wird nicht protokolliert.
     */
    protected function mastrHttp(string $url): ?string
    {
        return $this->plainGet($url);
    }

    private function plainGet(string $url): ?string
    {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 25);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Symcon PVForecast');
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ($body === false || $code >= 400) ? null : (string)$body;
    }

    /** Testnaht des Prüfstands (Netzwerk): ein Abruf beim Geocoding-Dienst. Die Adresse enthält die Koordinaten und wird nicht protokolliert. */
    protected function geoHttp(string $url): ?string
    {
        return $this->plainGet($url);
    }

    /**
     * Postleitzahl zu Koordinaten (Umkehrsuche des Geocoding-Dienstes Photon von komoot, OpenStreetMap-Daten, ohne Schlüssel),
     * nur Deutschland. Null, wenn der Dienst nicht antwortet, nichts findet oder der Punkt nicht in Deutschland liegt.
     * Gesendet werden nur die Koordinaten; nichts wird protokolliert.
     */
    protected function geocodePostcode(float $lat, float $lon): ?string
    {
        $body = $this->geoHttp('https://photon.komoot.io/reverse?' . http_build_query(['lat' => sprintf('%.6F', $lat), 'lon' => sprintf('%.6F', $lon), 'limit' => 1]));
        $j = ($body === null) ? null : json_decode($body, true);
        $pr = (is_array($j) && isset($j['features'][0]['properties']) && is_array($j['features'][0]['properties'])) ? $j['features'][0]['properties'] : null;
        if ($pr === null) { return null; }
        $cc = strtoupper((string)($pr['countrycode'] ?? ''));
        if ($cc !== '' && $cc !== 'DE') { return null; }
        return preg_match('/\b(\d{5})\b/', (string)($pr['postcode'] ?? ''), $m) ? $m[1] : null;
    }

    /**
     * Postleitzahl für die Suche im deutschen Register: die eingegebene, sonst die aus dem Standort von Seite 1 ermittelte (einmal je
     * Standort zwischengespeichert, ein Misserfolg wird nicht gemerkt, damit ein erneutes „Weiter“ es noch einmal versucht).
     */
    private function registerPostcode(string $plz): ?string
    {
        $plz = trim($plz);
        if ($plz !== '') { return $plz; }
        $b = $this->wizardBuffer();
        if ($b['lat'] === null || $b['lon'] === null) { return null; }
        $key = sprintf('%.5F,%.5F', (float)$b['lat'], (float)$b['lon']);
        if (is_array($b['plzAuto']) && ($b['plzAuto']['key'] ?? '') === $key && preg_match('/^\d{5}$/', (string)($b['plzAuto']['plz'] ?? ''))) { return (string)$b['plzAuto']['plz']; }
        $res = $this->geocodePostcode((float)$b['lat'], (float)$b['lon']);
        if ($res === null) { return null; }
        $b['plzAuto'] = ['key' => $key, 'plz' => $res];
        $this->wizardSave($b);
        return $res;
    }

    /**
     * Testnaht des Prüfstands (Netzwerk): genau eine Einheit nach ihrer MaStR-Nummer (SEE…), ohne Postleitzahl und Leistung. Null, wenn das
     * Register nicht antwortet oder die Anfrage abweist. Die Nummer wird nicht protokolliert.
     */
    protected function mastrQueryUnit(string $see): ?array
    {
        $url = self::MASTR_URL . '?' . http_build_query(['sort' => '', 'page' => 1, 'pageSize' => 10, 'group' => '', 'filter' => "MaStR-Nr. der Einheit~eq~'" . $see . "'"]);
        $body = $this->mastrHttp($url);
        $j = ($body === null) ? null : json_decode($body, true);
        if (!is_array($j) || !isset($j['Data']) || !is_array($j['Data']) || !empty($j['Error'])) { return null; }
        return $j['Data'];
    }

    /**
     * Liefert die Zeilen („Data“) der Photovoltaikeinheiten der Postleitzahl mit Bruttoleistung zwischen $lo und $hi (kWp,
     * ausschließlich), oder null, wenn das Register nicht antwortet. Die Firewall des Registers weist manche Zahlenwerte im Filter
     * ab (30.11.2026: „8.996“ und „9.364“ wurden mit „Request Rejected“ und HTTP 200 abgelehnt, „8.99“ und „9.37“ nicht) – dann
     * wird mit anders gerundeten Grenzen (zwei, eine, vier, keine Nachkommastelle, immer nach außen) wiederholt und das Ergebnis
     * auf das gewünschte Fenster zurückgeschnitten. Die Postleitzahl wird nicht protokolliert.
     */
    protected function mastrQuery(string $plz, ?float $lo, ?float $hi, array $range = []): ?array
    {
        $hasPower = ($lo !== null && $hi !== null);
        $bounds = $hasPower ? [
            [round($lo, 3), round($hi, 3)],
            [floor($lo * 100) / 100, ceil($hi * 100) / 100],
            [floor($lo * 10) / 10, ceil($hi * 10) / 10],
            [round($lo, 4), round($hi, 4)],
            [floor($lo), ceil($hi)],
        ] : [[null, null]];
        $tried = [];
        foreach ($bounds as $bd) {
            $key = $hasPower ? $this->mastrNum((float)$bd[0]) . '|' . $this->mastrNum((float)$bd[1]) : 'ohne';
            if (isset($tried[$key])) { continue; }
            $tried[$key] = true;
            $filter = "Postleitzahl~eq~'" . $plz . "'~and~Energieträger~eq~'2495'";
            if ($hasPower) {
                $filter .= '~and~Bruttoleistung der Einheit~gt~' . $this->mastrNum((float)$bd[0]) . '~and~Bruttoleistung der Einheit~lt~' . $this->mastrNum((float)$bd[1]);
            }
            // Genaues Inbetriebnahmedatum (JJJJ-MM-TT, am Register geprüft): macht die Anlage innerhalb einer Postleitzahl meist eindeutig
            if (isset($range['eq'])) { $filter .= "~and~Inbetriebnahmedatum der Einheit~eq~'" . $range['eq'] . "'"; }
            elseif (isset($range['gt'], $range['lt'])) { $filter .= "~and~Inbetriebnahmedatum der Einheit~gt~'" . $range['gt'] . "'~and~Inbetriebnahmedatum der Einheit~lt~'" . $range['lt'] . "'"; }
            $url = self::MASTR_URL . '?' . http_build_query(['sort' => '', 'page' => 1, 'pageSize' => 200, 'group' => '', 'filter' => $filter]);
            $body = $this->mastrHttp($url);
            if ($body === null) { return null; }   // Netz/HTTP-Fehler: weitere Versuche helfen nicht
            $j = json_decode($body, true);
            if (!is_array($j) || !isset($j['Data']) || !is_array($j['Data']) || !empty($j['Error'])) { continue; }   // abgewiesen: andere Rundung
            if (!$hasPower) { return array_values($j['Data']); }
            $out = [];
            foreach ($j['Data'] as $r) {
                $k = is_array($r) ? (float)($r['Bruttoleistung'] ?? 0) : 0.0;
                if ($k > $lo && $k < $hi) { $out[] = $r; }
            }
            return $out;
        }
        return null;
    }

    /**
     * Testnaht des Prüfstands (Netzwerk): Stromspeicher (Energieträger 2496) desselben Anlagenbetreibers (Nummer ABR…,
     * keine Namen). Null, wenn das Register nicht antwortet.
     */
    protected function mastrQueryStorage(string $operator): ?array
    {
        $filter = "MaStR-Nr. des Anlagenbetreibers~eq~'" . $operator . "'~and~Energieträger~eq~'2496'";
        $url = self::MASTR_URL . '?' . http_build_query(['sort' => '', 'page' => 1, 'pageSize' => 50, 'group' => '', 'filter' => $filter]);
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 25);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Symcon PVForecast');
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body === false || $code >= 400) { return null; }
        $j = json_decode((string)$body, true);
        if (!is_array($j) || !empty($j['Error']) || !isset($j['Data']) || !is_array($j['Data'])) { return null; }
        return $j['Data'];
    }

    /** Speicher des Anlagenbetreibers der gewählten Anlage, die am selben Standort zuerst: [{kwh, kw, year, sameLocation}], höchstens 3. */
    private function registerStorage(array $entry): array
    {
        if (($entry['operator'] ?? '') === '') { return []; }
        $rows = $this->mastrQueryStorage($entry['operator']);
        $out = [];
        foreach ($rows ?? [] as $r) {
            if (!is_array($r) || stripos((string)($r['BetriebsStatusName'] ?? 'In Betrieb'), 'In Betrieb') === false) { continue; }
            $e = $this->registerEntry($r);
            $kwh = (float)($r['NutzbareSpeicherkapazitaet'] ?? 0);
            if ($kwh <= 0.0 && $e['kwp'] <= 0.0) { continue; }
            $out[] = ['kwh' => $kwh, 'kw' => $e['net'] > 0.0 ? $e['net'] : $e['kwp'], 'year' => $e['year'],
                'sameLocation' => ($entry['location'] ?? '') !== '' && $e['location'] === $entry['location']];
        }
        usort($out, function ($a, $b) { return [$b['sameLocation'], -$b['year']] <=> [$a['sameLocation'], -$a['year']]; });
        return array_slice($out, 0, 3);
    }

    /** WGS84 → Landeskoordinaten LV95 (Näherungsformel von swisstopo, etwa 1 m genau): [Ost, Nord]. */
    private function toLv95(float $lat, float $lon): array
    {
        $p = ($lat * 3600.0 - 169028.66) / 10000.0;
        $l = ($lon * 3600.0 - 26782.5) / 10000.0;
        $e = 2600072.37 + 211455.93 * $l - 10938.51 * $l * $p - 0.36 * $l * $p * $p - 44.54 * $l ** 3;
        $n = 1200147.07 + 308807.95 * $p + 3745.25 * $l * $l + 76.63 * $p * $p - 194.56 * $l * $l * $p + 119.79 * $p ** 3;
        return [$e, $n];
    }

    /**
     * Testnaht des Prüfstands (Netzwerk): Photovoltaikanlagen im Umkreis von etwa 150 m um den Standort aus dem Register der
     * Elektrizitätsproduktionsanlagen des Bundesamts für Energie (offene Daten, Schnittstelle von geo.admin.ch, ohne Schlüssel).
     * Liefert die Attribute je Anlage oder null, wenn die Schnittstelle nicht antwortet. Koordinaten werden nicht protokolliert.
     */
    protected function swissQuery(float $lat, float $lon): ?array
    {
        list($e, $n) = $this->toLv95($lat, $lon);
        $url = 'https://api3.geo.admin.ch/rest/services/api/MapServer/identify?' . http_build_query([
            'geometryType' => 'esriGeometryPoint', 'geometry' => sprintf('%.0f,%.0f', $e, $n), 'imageDisplay' => '1000,1000,96',
            'mapExtent' => sprintf('%.0f,%.0f,%.0f,%.0f', $e - 1000, $n - 1000, $e + 1000, $n + 1000), 'tolerance' => 75,
            'layers' => 'all:ch.bfe.elektrizitaetsproduktionsanlagen', 'sr' => 2056, 'returnGeometry' => 'false',
        ]);
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 25);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Symcon PVForecast');
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body === false || $code >= 400) { return null; }
        $j = json_decode((string)$body, true);
        if (!is_array($j) || !isset($j['results']) || !is_array($j['results'])) { return null; }
        $out = [];
        foreach ($j['results'] as $r) {
            $a = is_array($r) ? ($r['attributes'] ?? null) : null;
            if (is_array($a) && (($a['sub_category_en'] ?? '') === 'Photovoltaic')) { $out[] = $a; }
        }
        return $out;
    }

    /** Ausrichtung nach dem englischen Namen im Schweizer Register (South, Southwest, …) in der Zählweise dieses Moduls; null = unbekannt. */
    private function swissAzimuth(string $en): ?float
    {
        $map = ['south' => 0.0, 'southwest' => 45.0, 'southeast' => -45.0, 'west' => 90.0, 'east' => -90.0, 'northwest' => 135.0, 'northeast' => -135.0, 'north' => 180.0];
        return $map[mb_strtolower(str_replace([' ', '-'], '', trim($en)), 'UTF-8')] ?? null;
    }

    /** Eine Anlage des Schweizer Registers in die Felder des Assistenten (je Teilfläche Neigung und Ausrichtung); null ohne Leistung. Die Adresse wird bewusst nicht übernommen. */
    private function registerEntrySwiss(array $a): ?array
    {
        $kwp = preg_match('/[\d.]+/', (string)($a['total_power'] ?? ''), $m) ? (float)$m[0] : 0.0;
        if ($kwp <= 0.0) { return null; }
        $year = preg_match('/(\d{4})\s*$/', (string)($a['beginning_of_operation'] ?? ''), $my) ? (int)$my[1] : 0;
        $date = preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})/', (string)($a['beginning_of_operation'] ?? ''), $md) ? sprintf('%04d-%02d-%02d', (int)$md[3], (int)$md[2], (int)$md[1]) : '';
        $tilts = is_array($a['detail_inclination'] ?? null) ? array_values($a['detail_inclination']) : [];
        $azDe  = is_array($a['detail_orientation_de'] ?? null) ? array_values($a['detail_orientation_de']) : [];
        $azEn  = is_array($a['detail_orientation_en'] ?? null) ? array_values($a['detail_orientation_en']) : [];
        $parts = [];
        $n = max(count($tilts), count($azDe));
        for ($i = 0; $i < $n; $i++) {
            $tl = isset($tilts[$i]) ? (string)$tilts[$i] : '';
            $parts[] = [
                'tilt' => preg_match('/\d+/', $tl, $mt) ? min(90.0, (float)$mt[0]) : null, 'tiltLabel' => trim($tl),
                'az' => isset($azEn[$i]) ? $this->swissAzimuth((string)$azEn[$i]) : null, 'azLabel' => isset($azDe[$i]) ? trim((string)$azDe[$i]) : '',
            ];
        }
        $first = $parts[0] ?? ['tilt' => null, 'tiltLabel' => '', 'az' => null, 'azLabel' => ''];
        return [
            'source' => 'ch', 'kwp' => $kwp, 'net' => 0.0, 'modules' => 0, 'year' => $year, 'date' => $date, 'art' => trim((string)($a['plant_type_de'] ?? '')),
            'azLabel' => implode(' / ', array_filter(array_column($parts, 'azLabel'), 'strlen')), 'tiltLabel' => implode(' / ', array_filter(array_column($parts, 'tiltLabel'), 'strlen')),
            'az' => $first['az'], 'tilt' => $first['tilt'], 'parts' => $parts, 'operator' => '', 'location' => '',
        ];
    }

    /** Entfernung in Metern zwischen zwei Koordinaten (Haversine). */
    private function distanceM(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $r = 6371000.0;
        $p1 = deg2rad($lat1); $p2 = deg2rad($lat2);
        $a = sin(($p2 - $p1) / 2) ** 2 + cos($p1) * cos($p2) * sin(deg2rad($lon2 - $lon1) / 2) ** 2;
        return 2 * $r * asin(min(1.0, sqrt($a)));
    }

    /** Datum aus dem Feld der Registerseite (TT.MM.JJJJ oder JJJJ-MM-TT) als JJJJ-MM-TT; '' = leer, null = ungültig. */
    private function registerDate(string $text): ?string
    {
        $r = $this->registerDateRange($text, 0.0);
        if ($r === null) { return null; }
        return $r['eq'] ?? '';
    }

    /**
     * Zeitraum der Inbetriebnahme aus dem Feld „Datum“ (TT.MM.JJJJ = der Tag, MM.JJJJ = der Monat, JJJJ = das Jahr; auch JJJJ-MM-TT) oder, wenn das
     * Feld leer ist, aus dem Feld „Jahr“. Rückgabe: [] = keine Angabe, ['eq' => 'JJJJ-MM-TT'] = genauer Tag, ['gt' => …, 'lt' => …] = Bereich
     * (beide Grenzen ausschließlich, JJJJ-MM-TT), null = ungültige Eingabe. Wer das genaue Datum nicht kennt, kennt oft Monat oder Jahr.
     */
    private function registerDateRange(string $text, float $year): ?array
    {
        $text = trim($text);
        if ($text === '') {
            if ($year <= 0.0) { return []; }
            $text = (string)(int)round($year);
        }
        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $text, $m)) { $y = (int)$m[3]; $mo = (int)$m[2]; $d = (int)$m[1]; }
        elseif (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $text, $m)) { $y = (int)$m[1]; $mo = (int)$m[2]; $d = (int)$m[3]; }
        elseif (preg_match('/^(\d{1,2})[.\/](\d{4})$/', $text, $m)) {   // Monat
            $y = (int)$m[2]; $mo = (int)$m[1];
            if ($mo < 1 || $mo > 12 || $y < 1990 || $y > 2100) { return null; }
            return ['gt' => gmdate('Y-m-d', gmmktime(0, 0, 0, $mo, 0, $y)), 'lt' => gmdate('Y-m-d', gmmktime(0, 0, 0, $mo + 1, 1, $y))];
        } elseif (preg_match('/^(\d{4})$/', $text, $m)) {   // Jahr
            $y = (int)$m[1];
            if ($y < 1990 || $y > 2100) { return null; }
            return ['gt' => sprintf('%04d-12-31', $y - 1), 'lt' => sprintf('%04d-01-01', $y + 1)];
        } else { return null; }
        return (checkdate($mo, $d, $y) && $y >= 1990 && $y <= 2100) ? ['eq' => sprintf('%04d-%02d-%02d', $y, $mo, $d)] : null;
    }

    /** Liegt das Datum (JJJJ-MM-TT) im Zeitraum von registerDateRange? Ohne Zeitraum immer ja; ohne Datum der Einheit nein. */
    private function registerDateIn(string $date, array $range): bool
    {
        if ($range === []) { return true; }
        if ($date === '') { return false; }
        if (isset($range['eq'])) { return $date === $range['eq']; }
        return $date > $range['gt'] && $date < $range['lt'];
    }

    /** Ausrichtung der Registerklasse (Süd, Süd-West, …) in der Zählweise dieses Moduls (Süd 0°, Ost −90°, West +90°); null = unbekannt/nachgeführt. */
    private function registerAzimuth(string $label): ?float
    {
        $k = mb_strtolower(str_replace([' ', '-', '–'], '', trim($label)), 'UTF-8');
        $map = ['süd' => 0.0, 'südwest' => 45.0, 'südost' => -45.0, 'west' => 90.0, 'ost' => -90.0, 'nordwest' => 135.0, 'nordost' => -135.0, 'nord' => 180.0];
        return $map[$k] ?? null;
    }

    /** Neigung der Registerklasse („21 - 40 Grad“, „90 Grad (vertikal)“): untere Hälfte der Klasse, null = unbekannt. */
    private function registerTilt(string $label): ?float
    {
        if (preg_match('/(\d+)\s*-\s*(\d+)/u', $label, $m)) { return (float)floor(((int)$m[1] + (int)$m[2]) / 2); }
        if (preg_match('/(\d+)\s*Grad/u', $label, $m)) { return (float)min(90, (int)$m[1]); }
        return null;
    }

    /** Eine Zeile des Registers in die Felder, die der Assistent braucht. */
    private function registerEntry(array $r): array
    {
        $ms = null;
        if (isset($r['InbetriebnahmeDatum']) && preg_match('/-?\d+/', (string)$r['InbetriebnahmeDatum'], $m)) { $ms = (int)$m[0]; }
        $az = (string)($r['HauptausrichtungSolarModuleBezeichnung'] ?? '');
        $ti = (string)($r['HauptneigungswinkelSolarmoduleBezeichnung'] ?? '');
        return [
            'kwp'     => (float)($r['Bruttoleistung'] ?? 0),
            'net'     => (float)($r['Nettonennleistung'] ?? 0),
            'modules' => (int)($r['AnzahlSolarModule'] ?? 0),
            'azLabel' => trim($az),
            'tiltLabel' => trim($ti),
            'az'      => $this->registerAzimuth($az),
            'tilt'    => $this->registerTilt($ti),
            'year'    => $ms === null ? 0 : (int)gmdate('Y', (int)floor($ms / 1000)),
            'date'    => $ms === null ? '' : gmdate('Y-m-d', (int)floor($ms / 1000)),
            // Koordinaten nennt das Register nur bei nicht anonymisierten Einheiten (Unternehmen); private Anlagen haben keine
            'lat'     => (isset($r['Breitengrad']) && is_numeric($r['Breitengrad'])) ? (float)$r['Breitengrad'] : null,
            'lon'     => (isset($r['Laengengrad']) && is_numeric($r['Laengengrad'])) ? (float)$r['Laengengrad'] : null,
            // Voll- oder Teileinspeisung laut Register (full|surplus|''); Beleg 30.11.2026: vor 2009 steht fast überall „Volleinspeisung“ (Altbestand)
            'feedIn'  => (stripos((string)($r['VollTeilEinspeisungBezeichnung'] ?? ''), 'Voll') === 0) ? 'full' : ((stripos((string)($r['VollTeilEinspeisungBezeichnung'] ?? ''), 'Teil') === 0) ? 'surplus' : ''),
            'art'     => trim((string)($r['ArtDerSolaranlageBezeichnung'] ?? '')),
            // Nummern des Registers (keine Namen): verbinden die Photovoltaikeinheit mit Speichern desselben Betreibers/Standorts
            'operator' => preg_match('/ABR\d+/', (string)($r['AnlagenbetreiberMaStRNummer'] ?? ''), $mo) ? $mo[0] : '',
            'location' => preg_match('/SEL\d+/', (string)($r['LokationMastrNr'] ?? ''), $ml) ? $ml[0] : '',
        ];
    }

    /** Land vorschlagen: 0 Deutschland, 1 Schweiz, 2 anderes Land (grobe Umrandung der Schweiz, der Nutzer kann ändern). */
    private function registerCountryDefault(?float $lat, ?float $lon): int
    {
        if ($lat === null || $lon === null) { return 0; }
        if ($lat >= 45.8 && $lat <= 47.81 && $lon >= 5.95 && $lon <= 10.5) { return 1; }
        if ($lat >= 47.2 && $lat <= 55.1 && $lon >= 5.8 && $lon <= 15.1) { return 0; }
        return 2;
    }

    /** Seite „Register“: Felder beim Öffnen der Seite gebaut (Land aus dem Standort der ersten Seite vorgeschlagen). */
    public function WizardRegisterFormItems(): array
    {
        $b = $this->wizardBuffer();
        $country = $this->registerCountryDefault($b['lat'], $b['lon']);
        return [
        ['type' => 'Label', 'caption' => 'Optional: the module can look up your plant in a public register and propose the number of modules, the direction and the tilt. Germany: Marktstammdatenregister of the Bundesnetzagentur; with “Next” the postcode and the approximate power are sent to marktstammdatenregister.de. Switzerland: register of the Federal Office of Energy (BFE); with “Next” the coordinates of the location from the first page and the approximate power are sent to api3.geo.admin.ch. Other countries have no such register. In Germany you can leave the postcode empty: then it is determined from the location, and the coordinates of the location go to the geocoding service photon.komoot.io (OpenStreetMap data). In Germany the plant is found exactly with its MaStR number of the unit (SEE followed by 12 digits, from your registration in the Marktstammdatenregister): then postcode and power are not needed, and the number goes to marktstammdatenregister.de. With the commissioning (exact day DD.MM.YYYY, or only the month MM.YYYY, or only the year YYYY; from your documents or the letter of the grid operator) and the postcode only a few plants remain, even without the power. In Switzerland the power is optional: without it all plants near the location are listed. In Germany leave the fields empty, or choose “No lookup”, to skip this step.'],
        ['type' => 'Select', 'name' => 'WizardRegCountry', 'caption' => 'Country', 'width' => '460px', 'value' => $country, 'options' => [
            ['caption' => 'Germany (Marktstammdatenregister)', 'value' => 0],
            ['caption' => 'Switzerland (register of the BFE)', 'value' => 1],
            ['caption' => 'No lookup (enter by hand)', 'value' => 2],
        ]],
        ['type' => 'ValidationTextBox', 'name' => 'WizardRegMastr', 'caption' => 'MaStR number of the unit (optional)', 'value' => ''],
            ['type' => 'ValidationTextBox', 'name' => 'WizardRegPlz', 'caption' => 'Postcode (Germany, optional)', 'value' => ''],
        ['type' => 'NumberSpinner', 'name' => 'WizardRegKwp', 'caption' => 'Power of the plant (kWp)', 'digits' => 2, 'minimum' => 0, 'maximum' => 20000, 'suffix' => ' kWp', 'value' => 0],
        ['type' => 'NumberSpinner', 'name' => 'WizardRegModules', 'caption' => 'Number of modules (optional)', 'digits' => 0, 'minimum' => 0, 'maximum' => 100000, 'value' => 0],
        ['type' => 'ValidationTextBox', 'name' => 'WizardRegDate', 'caption' => 'Commissioning (day, month, year)', 'value' => ''],
            ['type' => 'NumberSpinner', 'name' => 'WizardRegYear', 'caption' => 'Year of commissioning (optional)', 'digits' => 0, 'minimum' => 0, 'maximum' => 2100, 'value' => 0],
        ['type' => 'Label', 'caption' => 'Germany: private plants are anonymized in the register; it shows power, number of modules and the class of direction and tilt, but no address or name. Switzerland: the register lists the plants near the location with power, tilt and direction per roof area (no number of modules). The power must match the register entry (see your commissioning documents); the number of modules (Germany only) or the year narrows the search.'],
        ];
    }

    /**
     * Seite „Register“: '' = in Ordnung, sonst die Fehlermeldung. Deutschland: leere Felder = Seite überspringen; mit MaStR-Nummer
     * der Einheit (SEE + 12 Ziffern) genügt diese allein; sonst Postleitzahl (leer = aus dem Standort) und Leistung. Schweiz: die
     * Leistung ist freiwillig. „Keine Suche“ (2) überspringt die Seite.
     */
    public function WizardRegisterValidate(int $country, string $plz, float $kwp, float $modules, float $year, string $mastr = '', string $date = ''): string
    {
        if ($country !== 0 && $country !== 1) { return ''; }
        $plz = trim($plz);
        $mastr = strtoupper(trim($mastr));
        $rng = $this->registerDateRange($date, $year);
        if ($rng === null && !($country === 0 && $mastr !== '')) { return $this->t('⚠️ Please enter the commissioning as DD.MM.YYYY (the day), MM.YYYY (the month) or YYYY (the year), for example 24.10.2012, or leave the field empty.'); }
        if ($country === 1) {
            if (!is_finite($kwp) || $kwp < 0.0 || $kwp > 20000.0) { return $this->t('⚠️ The power must be between 0 and 20000 kWp (0 = unknown: all plants near the location are listed).'); }
            if (!is_finite($year) || ($year != 0.0 && ($year < 1990.0 || $year > 2100.0))) { return $this->t('⚠️ The year of commissioning is optional (0 = unknown), otherwise for example 2014.'); }
            return '';
        }
        if ($mastr !== '') {
            return preg_match('/^SEE\d{12}$/', $mastr) ? '' : $this->t('⚠️ Please enter the MaStR number of the unit as SEE followed by 12 digits (for example SEE912345678901), or leave the field empty.');
        }
        if ($plz === '' && $kwp <= 0.0 && $rng === []) { return ''; }
        if ($plz !== '' && !preg_match('/^\d{5}$/', $plz)) { return $this->t('⚠️ Please enter the 5-digit postcode (or leave the postcode and the power empty to skip this step).'); }
        // Mit Inbetriebnahme (Tag, Monat oder Jahr) genügt es ohne Leistung (zusammen mit der Postleitzahl bleiben meist nur wenige Anlagen übrig)
        if (!is_finite($kwp) || $kwp > 20000.0 || ($kwp <= 0.0 && $rng === [])) { return $this->t('⚠️ Please enter the power of the plant in kWp (or leave the postcode and the power empty to skip this step).'); }
        if (!is_finite($modules) || $modules < 0.0 || $modules > 100000.0) { return $this->t('⚠️ The number of modules is optional (0 = unknown).'); }
        if (!is_finite($year) || ($year != 0.0 && ($year < 1990.0 || $year > 2100.0))) { return $this->t('⚠️ The year of commissioning is optional (0 = unknown), otherwise for example 2014.'); }
        // Deutschland ohne eingegebene Postleitzahl: sie wird aus dem Standort von Seite 1 ermittelt; geht das nicht, bleibt der Nutzer auf dieser Seite
        if ($plz === '' && $this->registerPostcode('') === null) {
            return $this->t('⚠️ The postcode could not be determined from the location (the service did not answer or the location is not in Germany). Please enter the postcode.');
        }
        return '';
    }

    /** Seite „Register“, „Weiter“: fragt das Register (nur bei ausgefüllten Feldern, in der Schweiz bei gewähltem Land) und legt die Treffer im Zwischenspeicher ab. */
    public function WizardRegisterLookup(int $country, string $plz, float $kwp, float $modules, float $year, string $mastr = '', string $date = ''): void
    {
        $b = $this->wizardBuffer();
        $plz = trim($plz);
        $mastr = strtoupper(trim($mastr));
        $rng = $this->registerDateRange($date, $year) ?? [];
        $b['reg'] = ['status' => 'none', 'cands' => [], 'chosen' => null, 'more' => false, 'country' => $country];
        $byNumber = ($country === 0 && $mastr !== '');
        $searching = $country === 1 || ($country === 0 && ($byNumber || $kwp > 0.0 || $rng !== []));
        if ($searching && $this->WizardRegisterValidate($country, $plz, $kwp, $modules, $year, $mastr, $date) === '') {
            $c = [];
            $failed = false;
            if ($country === 1) {
                // Schweiz: Anlagen in der Nähe des Standorts von Seite 1 (kein Postleitzahlfeld); Leistung und Jahr nur, wenn angegeben
                $rows = ($b['lat'] !== null && $b['lon'] !== null) ? $this->swissQuery((float)$b['lat'], (float)$b['lon']) : null;
                if ($rows === null) { $failed = true; }
                foreach ($rows ?? [] as $r) {
                    if (!is_array($r)) { continue; }
                    $e = $this->registerEntrySwiss($r);
                    if ($e === null || ($kwp > 0.0 && abs($e['kwp'] - $kwp) > max(0.10 * $kwp, 0.2))) { continue; }
                    if (!$this->registerDateIn((string)($e['date'] ?? ''), $rng)) { continue; }
                    $c[] = $e;
                }
            } elseif ($byNumber) {
                // Deutschland mit MaStR-Nummer der Einheit: genau diese Anlage, unabhängig von Postleitzahl und Leistung
                $rows = $this->mastrQueryUnit($mastr);
                if ($rows === null) { $failed = true; }
                foreach ($rows ?? [] as $r) {
                    if (!is_array($r) || stripos((string)($r['EnergietraegerName'] ?? 'Solare'), 'Solar') === false) { continue; }
                    $e = $this->registerEntry($r);
                    if ($e['kwp'] > 0.0) { $c[] = $e; }
                }
            } else {
                $derived = ($plz === '');
                $plz = (string)$this->registerPostcode($plz);
                if ($derived && $plz !== '') { $b['reg']['plzDerived'] = $plz; }
                $b = array_merge($this->wizardBuffer(), ['reg' => $b['reg']]);
                // Wer die Leistung nur ungefähr kennt: gefunden wird zuerst mit ±2 %, bei keinem Treffer mit ±10 %, dann ±25 % (die Trefferseite sagt es)
                // Ist die Inbetriebnahme bekannt, grenzt sie schon ein: gleich ±25 % (sortiert nach Nähe), sonst stufenweise
                $tolSteps = $kwp > 0.0 ? ($rng !== [] ? [0.25] : [0.03, 0.10, 0.25]) : [0.0];
                foreach ($tolSteps as $step => $tp) {
                    $c = [];
                    $tol = max($tp * $kwp, 0.05) + 0.0005;   // das Register vergleicht ausschließlich: die Grenze selbst (genau eine Anlage mit dieser Leistung) soll mit dazugehören
                    $rows = $this->mastrQuery($plz, $kwp > 0.0 ? $kwp - $tol : null, $kwp > 0.0 ? $kwp + $tol : null, $rng);
                    if ($rows === null) { $failed = true; break; }
                    foreach ($rows as $r) {
                        if (!is_array($r)) { continue; }
                        $st = (string)($r['BetriebsStatusName'] ?? 'In Betrieb');
                        if ($st !== '' && stripos($st, 'In Betrieb') === false) { continue; }
                        $e = $this->registerEntry($r);
                        if ($e['kwp'] <= 0.0) { continue; }
                        if ($modules > 0.0 && $e['modules'] !== (int)round($modules)) { continue; }
                        if (!$this->registerDateIn((string)($e['date'] ?? ''), $rng)) { continue; }
                        $c[] = $e;
                    }
                    if (count($c) > 0) {
                        if ($step > 0 && $rng === []) { $b['reg']['widened'] = (int)round($tp * 100); }
                        break;
                    }
                }
            }
            // Koordinaten: nicht anonymisierte Einheiten (Unternehmen) nennen sie im Register. Liegt eine davon nahe am Standort von Seite 1
            // (bis 300 m), sind nur diese gemeint; die Entfernung steht in der Trefferzeile. Private Anlagen haben keine Koordinaten.
            if (!$failed && $country === 0 && !$byNumber && $b['lat'] !== null && $b['lon'] !== null) {
                foreach ($c as $k => $e) {
                    $c[$k]['dist'] = ($e['lat'] !== null && $e['lon'] !== null) ? (int)round($this->distanceM((float)$b['lat'], (float)$b['lon'], (float)$e['lat'], (float)$e['lon'])) : null;
                }
                $near = array_values(array_filter($c, function ($e) { return $e['dist'] !== null && $e['dist'] <= 300; }));
                if (count($near) > 0 && count($near) < count($c)) {
                    $b['reg']['hidden'] = (int)($b['reg']['hidden'] ?? 0) + count($c) - count($near);
                    $c = $near;
                }
            }
            // Die Leistung blendet nichts aus: wer sie nur ungefähr kennt, würde die eigene Anlage sonst hinter einer fremden mit zufällig genau
            // dieser Leistung verlieren (Fund Dietmar 01.12.2026). Die Treffer sind nach Nähe zur Leistung sortiert, die genauesten stehen oben.
            if ($failed) {
                $b['reg']['status'] = 'error';
            } else {
                // Nähe zur angegebenen Leistung (ohne Angabe nur das Jahr: neuere zuerst)
                usort($c, function ($x, $y) use ($kwp) { return [$kwp > 0.0 ? abs($x['kwp'] - $kwp) : 0.0, -$x['year']] <=> [$kwp > 0.0 ? abs($y['kwp'] - $kwp) : 0.0, -$y['year']]; });
                $b['reg']['more'] = count($c) > 10;
                $b['reg']['cands'] = array_slice($c, 0, 10);
                $b['reg']['status'] = count($c) > 0 ? 'ok' : 'empty';
            }
        }
        $this->wizardSave($b);
    }

    /**
     * validate der Seite „Register“: prüft die Eingaben und sucht dann gleich (Ergebnis im Zwischenspeicher). Die Suche gehört in
     * validate, weil dieses sicher vor dem Seitenwechsel läuft: nextPage und die Felder der Folgeseiten lesen das Ergebnis (30.11.2026:
     * bei einer Suche in onConfirm kam keine Trefferseite, die Folgeseite sah das Ergebnis nicht rechtzeitig). '' = in Ordnung.
     */
    public function WizardRegisterCheck(int $country, string $plz, float $kwp, float $modules, float $year, string $mastr = '', string $date = ''): string
    {
        $err = $this->WizardRegisterValidate($country, $plz, $kwp, $modules, $year, $mastr, $date);
        if ($err !== '') { return $err; }
        $this->WizardRegisterLookup($country, $plz, $kwp, $modules, $year, $mastr, $date);
        return '';
    }

    /** Text einer Zeile in der Trefferauswahl (nur, was das Register kennt). */
    private function registerCandidateText(array $e): string
    {
        $p = [$this->t('%s kWp', $this->licenseNumber($e['kwp']))];
        if ($e['modules'] > 0) { $p[] = $this->t('%s modules', (string)$e['modules']); }
        if ($e['azLabel'] !== '') { $p[] = $this->t('direction %s', $e['azLabel']); }
        if ($e['tiltLabel'] !== '') { $p[] = $this->t('tilt %s', $e['tiltLabel']); }
        if (isset($e['dist']) && $e['dist'] !== null) { $p[] = $this->t('%s m from your location', (string)$e['dist']); }
        if (($e['date'] ?? '') !== '' && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $e['date'], $dm)) { $p[] = $this->t('commissioned %s', $dm[3] . '.' . $dm[2] . '.' . $dm[1]); }
        elseif ($e['year'] > 0) { $p[] = $this->t('commissioned %s', (string)$e['year']); }
        if ($e['net'] > 0.0) { $p[] = $this->t('inverter %s kW', $this->licenseNumber($e['net'])); }
        return implode(', ', $p);
    }

    /** Seite „Anlage im Register“: Auswahl unter den Treffern (die Auswahl wird beim Öffnen der Seite gebaut, nie per UpdateFormField). */
    public function WizardRegisterItems(): array
    {
        $reg = $this->wizardBuffer()['reg'];
        $c = $reg['cands'] ?? [];
        $status = (string)($reg['status'] ?? 'none');
        $opts = [['caption' => $this->t('None of these, I enter the values by hand'), 'value' => 0]];
        foreach ($c as $i => $e) { $opts[] = ['caption' => $this->registerCandidateText($e), 'value' => $i + 1]; }
        $derived = !empty($reg['plzDerived'])
            ? [['type' => 'Label', 'caption' => $this->t('The search used the postcode %s, determined from your location. If that is wrong, go back and enter the postcode.', $reg['plzDerived'])]] : [];
        // Die Seite kommt immer (feste Seitenfolge) und sagt, was die Suche ergeben hat
        if ($status === 'none') {
            $items = [['type' => 'Label', 'caption' => $this->t('ℹ️ No register lookup was made. Click “Next” to enter the values by hand.')]];
        } elseif ($status === 'error') {
            $items = [['type' => 'Label', 'caption' => $this->t('⚠️ The register did not answer (it is an unofficial interface and may be unavailable). Please enter the values by hand.')]];
        } elseif ($status === 'empty') {
            $items = array_merge([['type' => 'Label', 'caption' => $this->t('ℹ️ No matching plant found in the register. Please enter the values by hand.')]], $derived);
        } else {
            $items = array_merge([['type' => 'Label', 'caption' => $this->t('In the register %d plant(s) match. Choose yours; the following pages are prefilled with it.', count($c))]], $derived);
            if (!empty($reg['widened'])) {
                $items[] = ['type' => 'Label', 'caption' => $this->t('ℹ️ No plant matched your power closely, so the search was widened to ±%d %%. Please check the power of the plants below.', (int)$reg['widened'])];
            }
            if (!empty($reg['hidden'])) {
                $items[] = ['type' => 'Label', 'caption' => $this->t('ℹ️ Only plants within 300 m of your location are shown; %d more plant(s) of the search are hidden. If yours is not among them, go back and change the location on the first page.', (int)$reg['hidden'])];
            }
            if (!empty($reg['more'])) {
                $items[] = ['type' => 'Label', 'caption' => $this->t('There are more matches than shown. Go back and add the number of modules or the year of commissioning to narrow the search.')];
            }
        }
        $items[] = ['type' => 'Select', 'name' => 'WizardRegChoice', 'caption' => 'Plant', 'width' => '560px', 'value' => count($c) === 1 ? 1 : 0, 'options' => $opts];
        if ($status === 'ok' && ($reg['country'] ?? 0) !== 1) {
            $items[] = ['type' => 'Label', 'caption' => 'Direction and tilt are only classes in the register. The next page proposes a value inside the class; please check it against your roof.'];
        }
        return $items;
    }

    /** Seite „Anlage im Register“, validate („Weiter“): merkt sich die gewählte Anlage (0 = keine); '' = in Ordnung. */
    public function WizardRegisterChoose(int $choice): string
    {
        $b = $this->wizardBuffer();
        $c = $b['reg']['cands'] ?? [];
        $b['reg']['chosen'] = ($choice >= 1 && isset($c[$choice - 1])) ? $c[$choice - 1] : null;
        if (is_array($b['reg']['chosen'])) { $b['reg']['chosen']['storage'] = $this->registerStorage($b['reg']['chosen']); }
        $this->wizardSave($b);
        return '';
    }

    /** Seite „Generator“: Felder, beim Öffnen der Seite gebaut (Vorbelegung aus dem Register nur für den ersten Generator). */
    public function WizardGeneratorItems(): array
    {
        $b = $this->wizardBuffer();
        $d = ['name' => $this->t('Generator %d', count($this->pvGenerators()) + count($b['rows']) + 1), 'modules' => 0, 'wp' => 0, 'tilt' => 30, 'az' => 0];
        $notes = [];
        $reg = $b['reg'];
        if (count($b['rows']) === 0) {
            $ch = $reg['chosen'] ?? null;
            if (is_array($ch)) {
                if ($ch['modules'] > 0) {
                    $d['modules'] = (int)$ch['modules'];
                    $d['wp'] = (int)round($ch['kwp'] * 1000.0 / $ch['modules']);
                }
                if ($ch['tilt'] !== null) { $d['tilt'] = (int)$ch['tilt']; }
                if ($ch['az'] !== null) { $d['az'] = (float)$ch['az']; }
                if (($ch['source'] ?? '') === 'ch') {
                    $notes[] = ['type' => 'Label', 'caption' => $this->t('ℹ️ Prefilled from the register: %s. The register has no data on the modules: please enter their number and the power of one module from the data sheet, and check direction and tilt on your roof.', $this->registerCandidateText($ch))];
                    if (count($ch['parts'] ?? []) > 1) {
                        $notes[] = ['type' => 'Label', 'caption' => $this->t('ℹ️ The register lists %d roof areas for this plant. The first one is entered here; add one generator for each area (“Another generator after this one”) with the number of modules on it.', count($ch['parts']))];
                    }
                } else {
                    $notes[] = ['type' => 'Label', 'caption' => $this->t('ℹ️ Prefilled from the register: %s. The register knows only the classes of direction and tilt; please check both on your roof, and the power of one module from the data sheet.', $this->registerCandidateText($ch))];
                }
                foreach ($ch['storage'] ?? [] as $sto) {
                    $notes[] = ['type' => 'Label', 'caption' => $this->t('🔋 Storage in the register: %s kWh usable, %s kW, since %s (%s). It is only shown here for your information; the forecast does not need it.',
                        $sto['kwh'] > 0 ? $this->licenseNumber($sto['kwh']) : '–', $this->licenseNumber($sto['kw']), $sto['year'] > 0 ? (string)$sto['year'] : '–',
                        $sto['sameLocation'] ? $this->t('at the same location') : $this->t('of the same operator'))];
                }
            }
        }
        return array_merge($notes, [
                        ['type' => 'Label', 'caption' => 'One generator is one roof area (or MPP tracker) with the same tilt and direction.'],
                        ['type' => 'ValidationTextBox', 'name' => 'WizardName', 'caption' => 'Name', 'value' => $d['name']],
                        ['type' => 'NumberSpinner', 'name' => 'WizardModules', 'caption' => 'Number of modules', 'digits' => 0, 'minimum' => 0, 'maximum' => 100000, 'value' => $d['modules']],
                        ['type' => 'NumberSpinner', 'name' => 'WizardWp', 'caption' => 'Power of one module', 'digits' => 0, 'minimum' => 0, 'maximum' => 1000, 'suffix' => ' Wp', 'value' => $d['wp']],
                        ['type' => 'Label', 'name' => 'WizardWpHint', 'caption' => 'You find the power of one module on its data sheet or label (for example 400 Wp). The power of the generator is calculated from the number and the power of the modules.'],
                        ['type' => 'NumberSpinner', 'name' => 'WizardLength', 'caption' => 'Module length (optional)', 'digits' => 0, 'minimum' => 0, 'maximum' => 3000, 'suffix' => ' mm', 'value' => 0],
                        ['type' => 'NumberSpinner', 'name' => 'WizardWidth', 'caption' => 'Module width (optional)', 'digits' => 0, 'minimum' => 0, 'maximum' => 3000, 'suffix' => ' mm', 'value' => 0],
                        ['type' => 'Label', 'name' => 'WizardSizeHint', 'caption' => 'Length and width from the data sheet. Only used for the total module area (for example for the InverterHub), leave 0 if unknown. The forecast does not need them.'],
                        ['type' => 'NumberSpinner', 'name' => 'WizardTilt', 'caption' => 'Tilt', 'digits' => 0, 'minimum' => 0, 'maximum' => 90, 'suffix' => ' °', 'value' => $d['tilt']],
                        ['type' => 'Label', 'name' => 'WizardTiltHint', 'caption' => '0° = flat, 90° = vertical. A typical roof has 20° to 45°.'],
                        ['type' => 'Select', 'name' => 'WizardAzSource', 'caption' => 'How is the direction counted?', 'width' => '460px', 'value' => 0, 'options' => [
                            ['caption' => 'Like this module: south 0°, east −90°, west +90°', 'value' => 0],
                            ['caption' => 'Compass: north 0°, east 90°, south 180°', 'value' => 1],
                            ['caption' => 'Solcast: north 0°, west 90°, south 180°', 'value' => 2],
                        ]],
                        ['type' => 'NumberSpinner', 'name' => 'WizardAzValue', 'caption' => 'Direction', 'digits' => 1, 'minimum' => -360, 'maximum' => 360, 'suffix' => ' °', 'value' => $d['az']],
                        ['type' => 'Label', 'name' => 'WizardAzValueHint', 'caption' => 'It is converted into the convention of this module, the summary shows the result.'],
                        ['type' => 'SelectVariable', 'name' => 'WizardPowerVar', 'caption' => 'Measured power (optional)'],
                        ['type' => 'Label', 'name' => 'WizardPowerVarHint', 'caption' => 'Archived power of the inverter in W or kW. Only needed for the self-calibration and the forecast accuracy. For an inverter with several orientations select it for only one generator.'],
                        ['type' => 'CheckBox', 'name' => 'WizardMore', 'caption' => 'Another generator after this one', 'value' => false],
                    ]);
    }

    /** Seite „Wechselrichterleistung“: Felder, beim Öffnen der Seite gebaut (Vorschlag aus der Nettonennleistung der gewählten Registeranlage). */
    public function WizardAcItems(): array
    {
        $wb = $this->wizardBuffer();
        $ac = $wb['ac'] !== null ? (float)$wb['ac'] : (float)$this->ReadPropertyFloat('PVF_ACLimit');   // schon eingegebener Wert (Zurück/Weiter) vor der gespeicherten Einstellung
        $notes = [];
        $ch = $wb['reg']['chosen'] ?? null;
        if ($wb['ac'] === null && $ac <= 0.0 && is_array($ch) && $ch['net'] > 0.0 && $ch['net'] < $ch['kwp'] - 0.001) {
            $ac = (float)$ch['net'];
            $notes[] = ['type' => 'Label', 'caption' => $this->t('ℹ️ Prefilled with the net nominal power of the register (%s kW). Please check that it is the sum of your inverters.', $this->licenseNumber($ac))];
        }
        return array_merge($notes, [
                        ['type' => 'Label', 'caption' => 'Optional: if the DC power of the generators (kWp) is higher than the inverter power (for example 11.8 kWp on a 10 kW inverter), enter the inverter power. The forecast then stays at or below it. 0 = no limit.'],
                        ['type' => 'NumberSpinner', 'name' => 'WizardAC', 'caption' => 'Inverter power (AC) of the plant', 'digits' => 1, 'minimum' => 0, 'maximum' => 1000000, 'suffix' => ' kW', 'value' => $ac],
                    ]);
    }


    /** Seite „Wechselrichterleistung“, validate („Weiter“): prüft den Wert und legt ihn im Zwischenspeicher ab; '' = in Ordnung. */
    public function WizardAcCheck(float $ac): string
    {
        if (!is_finite($ac) || $ac < 0.0 || $ac > 1000000.0) { return $this->t('⚠️ Please enter the inverter power as a number between 0 and 1000000 kW (0 = no limit).'); }
        $b = $this->wizardBuffer();
        $b['ac'] = round($ac, 3);
        $this->wizardSave($b);
        return '';
    }

    /** Zusammenfassung (Formularfelder der letzten Seite). $ac < 0 (der Assistent übergibt -1): der Wert aus dem Zwischenspeicher. */
    public function WizardSummaryItems(float $ac): array
    {
        $b = $this->wizardBuffer();
        if ($ac < 0.0) { $ac = (float)($b['ac'] ?? 0.0); }
        $items = [['type' => 'Label', 'caption' => $this->t('This is what will be entered into the form:')]];
        if ($b['lat'] !== null) {
            $items[] = ['type' => 'Label', 'caption' => '• ' . $this->t('Location: %s° / %s°', (string)$b['lat'], (string)$b['lon'])];
        }
        foreach ($b['rows'] as $r) { $items[] = ['type' => 'Label', 'caption' => '• ' . $this->wizardRowText($r)]; }
        if (count($b['rows']) === 0) { $items[] = ['type' => 'Label', 'caption' => '• ' . $this->t('No generator entered.')]; }
        if ($ac > 0.0) { $items[] = ['type' => 'Label', 'caption' => '• ' . $this->t('Inverter power (AC) of the plant: %s kW', $this->licenseNumber($ac))]; }
        $items[] = ['type' => 'Label', 'caption' => $this->t('With “OK” the generators are appended to the saved list and everything is saved at once; nothing is removed. The previous list is kept as a backup (button “Restore last generator list”). Then close this form without saving, open it again and press “Check plant with PVGIS”.')];
        return $items;
    }

    /** Spalten einer Zeile der Generatorliste, in der Reihenfolge der Liste (Eigenschaft PVGenerators). */
    private function wizardRow(array $r): array
    {
        return [
            'Name' => (string)$r['Name'], 'Tilt' => (float)$r['Tilt'], 'Azimuth' => (float)$r['Azimuth'], 'kWp' => (float)$r['kWp'],
            'Modules' => (int)($r['Modules'] ?? 0), 'ModuleLength' => (int)($r['ModuleLength'] ?? 0), 'ModuleWidth' => (int)($r['ModuleWidth'] ?? 0), 'Factor' => 1.0,
            'Calibrate' => ((int)$r['PowerVar'] > 0), 'PowerVar' => (int)$r['PowerVar'], 'Invert' => false, 'SolcastId' => '',
        ];
    }

    /** Die gespeicherte Generatorliste (Eigenschaft), nie die Anzeige im Formular: nur sie ist die Wahrheit. */
    private function savedGeneratorRows(): array
    {
        $rows = json_decode((string)$this->ReadPropertyString('PVGenerators'), true);
        return is_array($rows) ? array_values($rows) : [];
    }

    /** Sichert die bisherige Liste, aber nur, wenn sie nicht leer ist: eine gute Sicherung wird nie durch eine leere ersetzt. */
    private function backupGeneratorRows(array $oldRows): void
    {
        if (count($oldRows) === 0) { return; }
        $this->WriteAttributeString('PVF_GeneratorsBackup', json_encode(['ts' => time(), 'list' => $oldRows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * „OK“ auf der Zusammenfassung: trägt die Generatoren AN DIE GESPEICHERTE Liste an (nichts wird entfernt), setzt Standort und
     * Wechselrichterleistung und speichert sofort (IPS_SetProperty + IPS_ApplyChanges, der Weg aus dem Wizard-Beispiel der
     * Symcon-Doku), und zwar nur nach ausdrücklichem „OK“. Davor wird die bisherige Liste gesichert (PVF_RestoreGenerators holt sie
     * zurück). Wird die Liste dadurch nicht länger, passiert nichts. Ein bereits offenes Konfigurationsformular zeigt danach noch
     * den alten Stand: es muss OHNE Speichern geschlossen und neu geöffnet werden.
     */
    public function WizardApply(float $ac): string
    {
        $b = $this->wizardBuffer();
        if ($ac < 0.0) { $ac = (float)($b['ac'] ?? 0.0); }   // der Assistent ruft ohne Wert auf: er steht im Zwischenspeicher
        $saved = $this->savedGeneratorRows();
        $rows = $saved;
        foreach ($b['rows'] as $r) { $rows[] = $this->wizardRow($r); }
        if (count($b['rows']) === 0 && $b['lat'] === null && $ac <= 0.0) { return $this->t('Nothing to enter.'); }
        if (count($b['rows']) > 0) {
            if (count($rows) <= count($saved)) { return $this->t('⚠️ Nothing was changed: the generator list would not have grown.'); }
            $this->backupGeneratorRows($saved);
            IPS_SetProperty($this->InstanceID, 'PVGenerators', json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        if ($b['lat'] !== null) {
            IPS_SetProperty($this->InstanceID, 'PVF_Latitude', (float)$b['lat']);
            IPS_SetProperty($this->InstanceID, 'PVF_Longitude', (float)$b['lon']);
        }
        if ($ac > 0.0) { IPS_SetProperty($this->InstanceID, 'PVF_ACLimit', $ac); }
        $this->storeRegisterInfo($b['reg']['chosen'] ?? null);
        $this->wizardSave(['lat' => null, 'lon' => null, 'rows' => [], 'reg' => ['status' => 'none', 'cands' => [], 'chosen' => null]]);
        IPS_ApplyChanges($this->InstanceID);
        $kwp = 0.0;
        foreach ($rows as $r) { $kwp += (float)($r['kWp'] ?? 0); }
        return $this->t('✅ Saved: %d generator(s) added, the list now has %d generator(s) with %s kWp. The previous list is kept as a backup. Please close this form WITHOUT saving and open it again, otherwise it shows the old state.', count($b['rows']), count($rows), $this->shortNumber($kwp));
    }

    /**
     * Merkt sich die Registerdaten der im Assistenten gewählten Anlage (nur nach dem „OK“ des Nutzers) im Attribut
     * PVF_RegisterInfo, damit andere Module sie über PVF_GetRegisterInfo lesen können (Dietmar 30.11.2026: Speicher und
     * Inbetriebnahme für die anderen Module bereitstellen). Gespeichert werden nur technische Angaben; Nummern des Registers
     * (Betreiber, Standort) bleiben draußen. Ohne gewählte Anlage bleibt ein früherer Stand unverändert.
     */
    private function storeRegisterInfo($chosen): void
    {
        if (!is_array($chosen)) { return; }
        $storage = [];
        foreach (($chosen['storage'] ?? []) as $st) {
            $storage[] = ['kwh' => round((float)$st['kwh'], 3), 'kw' => round((float)$st['kw'], 3), 'year' => (int)$st['year'], 'sameLocation' => (bool)$st['sameLocation']];
        }
        $this->WriteAttributeString('PVF_RegisterInfo', json_encode([
            'source'        => (($chosen['source'] ?? '') === 'ch') ? 'bfe' : 'mastr',
            'country'       => (($chosen['source'] ?? '') === 'ch') ? 'CH' : 'DE',
            'fetched'       => time(),
            'kwp'           => round((float)$chosen['kwp'], 3),
            'commissioning' => (string)($chosen['date'] ?? ''),
            // Nur ab Inbetriebnahme 2012 verlässlich (davor steht im Register meist die Altbestands-Voreinstellung „Volleinspeisung“): sonst leer
            'feedIn'        => ((int)($chosen['year'] ?? 0) >= 2012 && in_array(($chosen['feedIn'] ?? ''), ['full', 'surplus'], true)) ? $chosen['feedIn'] : '',
            'year'          => (int)($chosen['year'] ?? 0),
            'modules'       => (int)($chosen['modules'] ?? 0),
            'netKw'         => round((float)($chosen['net'] ?? 0), 3),
            'azimuthClass'  => (string)($chosen['azLabel'] ?? ''),
            'azimuth'       => $chosen['az'] ?? null,
            'tiltClass'     => (string)($chosen['tiltLabel'] ?? ''),
            'tilt'          => $chosen['tilt'] ?? null,
            'areas'         => count($chosen['parts'] ?? []),
            'storage'       => $storage,
        ], JSON_UNESCAPED_UNICODE));
    }

    /**
     * Vertrag PVF_CONTRACT_REGISTER 1.0 (rein lesend): Die Angaben aus dem öffentlichen Anlagenregister (Deutschland:
     * Marktstammdatenregister, Schweiz: Register des Bundesamts für Energie), die der Nutzer im Einrichtungsassistenten
     * für diese Anlage übernommen hat. {contractVersion, available, source 'mastr'|'bfe'|'', country, fetched (Unix-Zeit),
     * kwp, commissioning ('Y-m-d' oder ''), feedIn ('full' = Volleinspeisung, 'surplus' = Teileinspeisung mit Eigenverbrauch, '' = unbekannt; nur Deutschland und nur ab Inbetriebnahme 2012, davor steht im Register meist die Altbestands-Voreinstellung), year (0 = unbekannt), modules (0 = unbekannt), netKw (Nettonennleistung des
     * Wechselrichters, 0 = unbekannt), azimuthClass/tiltClass (Text der Registerklasse), azimuth/tilt (Zahl in der Zählweise
     * dieses Moduls bzw. Grad, null = unbekannt, Klassenmitte), areas (Zahl der Teilflächen), storage [{kwh, kw, year,
     * sameLocation}]}. Ohne Übernahme: available = false und leere Felder. Die Angaben stammen aus dem Register, nicht von der Anlage:
     * sie können fehlen, veraltet oder gerundet sein (Ausrichtung und Neigung sind in Deutschland nur Klassen).
     */
    public function GetRegisterInfo(): array
    {
        $j = json_decode((string)$this->ReadAttributeString('PVF_RegisterInfo'), true);
        $empty = ['contractVersion' => PVF_CONTRACT_REGISTER, 'available' => false, 'source' => '', 'country' => '', 'fetched' => 0, 'kwp' => 0.0, 'commissioning' => '', 'feedIn' => '',
            'year' => 0, 'modules' => 0, 'netKw' => 0.0, 'azimuthClass' => '', 'azimuth' => null, 'tiltClass' => '', 'tilt' => null, 'areas' => 0, 'storage' => []];
        if (!is_array($j) || !isset($j['source'])) { return $empty; }
        $out = array_merge($empty, $j, ['contractVersion' => PVF_CONTRACT_REGISTER, 'available' => true]);
        // Der Zwischenspeicher ist JSON: 45.0 kommt als 45 zurück. Der Vertrag liefert Zahlen immer als Fließkommazahl (oder null).
        foreach (['kwp', 'netKw'] as $k) { $out[$k] = (float)$out[$k]; }
        foreach (['azimuth', 'tilt'] as $k) { $out[$k] = $out[$k] === null ? null : (float)$out[$k]; }
        foreach (['fetched', 'year', 'modules', 'areas'] as $k) { $out[$k] = (int)$out[$k]; }
        return $out;
    }

    /** Holt die vom Assistenten gesicherte Generatorliste zurück; die jetzige wird dabei selbst zur Sicherung (rückgängig machbar). */
    public function RestoreGenerators(): string
    {
        $bk = json_decode((string)$this->ReadAttributeString('PVF_GeneratorsBackup'), true);
        if (!is_array($bk) || !isset($bk['list']) || !is_array($bk['list']) || count($bk['list']) === 0) {
            return $this->t('There is no backup of the generator list.');
        }
        $current = $this->savedGeneratorRows();
        $this->backupGeneratorRows($current);
        IPS_SetProperty($this->InstanceID, 'PVGenerators', json_encode(array_values($bk['list']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        IPS_ApplyChanges($this->InstanceID);
        return $this->t('✅ The generator list from %s was restored (%d generator(s)). Please close this form WITHOUT saving and open it again.', date('d.m.Y H:i', (int)($bk['ts'] ?? 0)), count($bk['list']));
    }

    private function hasGeneratorBackup(): bool
    {
        $bk = json_decode((string)$this->ReadAttributeString('PVF_GeneratorsBackup'), true);
        return is_array($bk) && isset($bk['list']) && is_array($bk['list']) && count($bk['list']) > 0;
    }

    /** Knopf „Letzte Generatorliste wiederherstellen“ (nur sichtbar, wenn es eine Sicherung gibt). */
    private function restoreButton(): array
    {
        return [
            'type' => 'PopupButton', 'name' => 'RestoreGeneratorsButton', 'caption' => 'Restore last generator list', 'width' => '460px',
            'popup' => ['caption' => 'Restore last generator list', 'items' => [
                ['type' => 'Label', 'caption' => 'The generator list saved before the last change by the assistant (or before the last restore) is put back. The current list becomes the new backup, so this can be undone.'],
                ['type' => 'Button', 'caption' => 'Restore', 'onClick' => 'echo PVF_RestoreGenerators($id);'],
            ]],
        ];
    }

    /** Eine Zeile als Text (Zusammenfassung und Meldung): „Süd: 6.5 kWp, Neigung 30°, Azimut 0° (Süden), Leistungsvariable #502“. */
    private function wizardRowText(array $r): string
    {
        $az = (float)$r['Azimuth'];
        $line = $this->t('%s: %d modules of %s Wp (%s kWp), tilt %s°, azimuth %s° (%s)', $r['Name'], (int)($r['Modules'] ?? 0), $this->licenseNumber((float)($r['ModuleWp'] ?? 0)), $this->shortNumber((float)$r['kWp']), $this->licenseNumber((float)$r['Tilt']), $this->licenseNumber($az), $this->azimuthDirection($az));
        if ((int)($r['ModuleLength'] ?? 0) > 0) { $line .= ', ' . $this->t('module %d × %d mm', (int)$r['ModuleLength'], (int)$r['ModuleWidth']); }
        if ((int)$r['PowerVar'] > 0) {
            $line .= ', ' . $this->t('power variable #%d', (int)$r['PowerVar']);
            if (!$this->isLogged($this->archiveID(), (int)$r['PowerVar'])) { $line .= ' ' . $this->t('(⚠️ not archived: the self-calibration and the forecast accuracy cannot use it until logging is switched on in the Archive)'); }
        }
        if (abs($az) > 135.0 && $this->ReadPropertyFloat('PVF_Latitude') >= 0.0) { $line .= ' ⚠️'; }
        return $line;
    }

    /** Der Assistent als PopupButton mit Seiten (nur ab Symcon 9.1 in das Formular eingesetzt). */
    private function setupWizard(): array
    {
        $src = $this->wizardLocationSource();
        $hints = [
            'own'    => $this->t('✏️ The marker is at the location already entered in this form. Move it if the system is somewhere else.'),
            'symcon' => $this->t('🔗 The marker is at the location of your Symcon installation (Location instance). Please check that it is the location of the system and move the marker if not.'),
            'symcon_diff' => $this->t('🔗 The marker is at the location of your Symcon installation (Location instance). In this form %s° / %s° is entered so far. Please check which one is the location of the system and move the marker if needed.', (string)round((float)$src[3], 6), (string)round((float)$src[4], 6)),
            'none'   => $this->t('No location known yet. Choose the location of the system on the map.'),
        ];
        $locArg = 'is_string($WizardLocation) ? $WizardLocation : json_encode($WizardLocation)';
        $nothing = '// nothing to undo';
        $pages = [
            [
                'name' => 'location',
                'caption' => 'Location',
                'items' => [
                    ['type' => 'Label', 'caption' => 'The weather data are looked up for this place. It must be the location of the PV system. Click on the map or move the marker to the roof of the system.'],
                    ['type' => 'SelectLocation', 'name' => 'WizardLocation', 'caption' => 'Location of the system',
                        'value' => json_encode(['latitude' => $src[0], 'longitude' => $src[1]])],
                    ['type' => 'Label', 'name' => 'WizardLocationHint', 'caption' => $hints[($src[2] === 'symcon' && $src[3] !== null && (abs($src[3] - $src[0]) > 0.001 || abs($src[4] - $src[1]) > 0.001)) ? 'symcon_diff' : $src[2]]],
                ],
                'validate' => 'return PVF_WizardValidateLocation($id, ' . $locArg . ');',
                'onConfirm' => 'PVF_WizardSetLocation($id, ' . $locArg . ');',
                'onUndo' => $nothing,
            ],
            [
                // Optional: Anlage im Register suchen (Etappe B: Deutschland Marktstammdatenregister, Schweiz BFE/Pronovo). Felder leer = Seite überspringen.
                'name' => 'register',
                'caption' => 'Register (optional)',
                'items' => 'return PVF_WizardRegisterFormItems($id);',
                // Prüfen UND suchen in einem Schritt in validate: das läuft sicher vor dem Seitenwechsel. Die Seitenfolge ist fest (Register → Treffer → Generator):
                // was onConfirm/nextPage wann sehen, ist nicht gesichert (30.11.2026: Treffer waren da, die per nextPage gewählte Trefferseite kam nie).
                'validate' => 'return PVF_WizardRegisterCheck($id, $WizardRegCountry, $WizardRegPlz, $WizardRegKwp, $WizardRegModules, $WizardRegYear, $WizardRegMastr, $WizardRegDate);',
                'onUndo' => $nothing,
            ],
            [
                'name' => 'pick',
                'caption' => 'Plant in the register',
                'items' => 'return PVF_WizardRegisterItems($id);',
                'validate' => 'return PVF_WizardRegisterChoose($id, $WizardRegChoice);',
                'onUndo' => $nothing,
                'nextPage' => 'generator',
            ],
            [
                'name' => 'generator',
                'caption' => 'Generator',
                'items' => 'return PVF_WizardGeneratorItems($id);',
                'validate' => 'return PVF_WizardValidateGenerator($id, $WizardName, $WizardModules, $WizardWp, $WizardLength, $WizardWidth, $WizardTilt, $WizardAzSource, $WizardAzValue, $WizardPowerVar);',
                'onConfirm' => 'PVF_WizardAddGenerator($id, $WizardName, $WizardModules, $WizardWp, $WizardLength, $WizardWidth, $WizardTilt, $WizardAzSource, $WizardAzValue, $WizardPowerVar);',
                'onUndo' => 'PVF_WizardUndoGenerator($id);',
                // Mit dem Kontrollkästchen beginnt die Seite für den nächsten Generator von vorn, sonst geht es zur AC-Leistung.
                'nextPage' => "return \$WizardMore ? 'generator' : 'ac';",
            ],
            [
                'name' => 'ac',
                'caption' => 'Inverter power',
                'items' => 'return PVF_WizardAcItems($id);',
                // Die Wechselrichterleistung wird auf dieser Seite im Zwischenspeicher abgelegt: Felder von Seiten, deren Felder per Skript gebaut werden,
                // kennt das Skript einer späteren Seite nicht (30.11.2026: „Undefined variable $WizardAC“ beim „OK“ der Zusammenfassung)
                'validate' => 'return PVF_WizardAcCheck($id, $WizardAC);',
                'nextPage' => 'summary',
            ],
            [
                'name' => 'summary',
                'caption' => 'Summary',
                // -1 = „Wert aus dem Zwischenspeicher“. Der Wert steht ausdrücklich im Aufruf: die von Symcon erzeugten PVF_-Funktionen kennen keine optionalen
                // Parameter (alle sind Pflicht; am Gerät: „Too few arguments to function PVF_WizardApply(), 1 passed … exactly 2 expected“).
                'items' => 'return PVF_WizardSummaryItems($id, -1);',
                'onConfirm' => 'echo PVF_WizardApply($id, -1);',
                'nextPage' => -1,
            ],
        ];
        // Neue Instanz (noch kein Generator gespeichert): das Fenster öffnet sich von selbst, der Zwischenspeicher beginnt leer
        $open = count($this->savedGeneratorRows()) === 0;
        if ($open) { $this->WizardStart(); }
        return [
            'type' => 'PopupAlert',
            'name' => 'SetupWizard',
            'visible' => $open,
            'popup' => ['caption' => 'Setup assistant', 'width' => '960px', 'closeCaption' => $this->t('Cancel'), 'initialPage' => 'location', 'pages' => $pages],
        ];
    }

    /** Der Knopf „Einrichtungsassistent“: Zwischenspeicher leeren und das Fenster öffnen. */
    public function WizardOpen(): void
    {
        $this->WizardStart();
        $this->UpdateFormField('SetupWizard', 'popup.initialPage', 'location');
        $this->UpdateFormField('SetupWizard', 'visible', true);
    }

    /**
     * Rückblick-Test („Anlagen-Abstimmung“), nur auf Knopfdruck: rechnet die letzten 30 Tage aus dem historischen Wetter von
     * Open-Meteo mit den gespeicherten Generatoren nach und vergleicht sie mit der archivierten Leistung. Gruppiert wird nach
     * Leistungsvariable: eine Variable, die bei mehreren Zeilen steht, misst deren Summe und wird mit der Summe der Zeilen
     * verglichen (so wie die Selbstkalibrierung sie nicht einer einzelnen Zeile zuordnen kann). Tage mit abgeregelter Erzeugung
     * (Sondereffekt) und Tage an der Wechselrichtergrenze zählen nicht. Reine Auskunft: ändert weder Eigenschaften noch Prognose,
     * lernt nichts. Aufruf aus dem Formular: echo PVF_Backtest($id);
     */
    public function Backtest(): string
    {
        $days = 30;
        $gens = array_values(array_filter($this->pvGenerators(), function ($g) { return $g['kwp'] > 0.0; }));
        if (count($gens) === 0) {
            return $this->t('ℹ️ No generator with kWp is entered (or not saved yet). Enter the generators, press “Apply” and try again.');
        }
        $groups = []; $totalKwp = 0.0; $measKwp = 0.0;
        foreach ($gens as $g) {
            $totalKwp += (float)$g['kwp'];
            $vid = (int)$g['powervar'];
            if ($vid > 0 && IPS_VariableExists($vid)) { $groups[$vid][] = $g; $measKwp += (float)$g['kwp']; }
        }
        if (count($groups) === 0) {
            return $this->t('ℹ️ No measured power (power variable per generator, archived) is entered, so there is nothing to compare with. Enter it in the column “Power (W, archived)”, press “Apply” and try again.');
        }
        $maxRows = 12;
        $rows = 0;
        foreach ($groups as $list) { $rows += count($list); }
        if ($rows > $maxRows) {
            return $this->t('ℹ️ The back-test compares at most %d generator rows (every row needs a weather request). Your plant has %d rows with a measurement.', $maxRows, $rows);
        }
        $events = $this->calibrationEvents($days);
        $kwh = function (float $v): string { return $v >= 100.0 ? (string)round($v) : $this->shortNumber(round($v, 1)); };
        $lines = [];
        $lat = $this->ReadPropertyFloat('PVF_Latitude');
        $lon = $this->ReadPropertyFloat('PVF_Longitude');
        if (abs($lat - 49.0) < 0.0005 && abs($lon - 9.0) < 0.0005) {
            $lines[] = $this->t('⚠️ Latitude and longitude are still the placeholder 49.0 / 9.0: the weather is looked up for the wrong place. Please enter the location of the plant first.');
        }
        $sumModel = 0.0; $sumMeas = 0.0; $groupNo = 0; $skippedTotal = 0; $clippedTotal = 0;
        foreach ($groups as $vid => $list) {
            $groupNo++;
            $hourly = [];
            $share = 0.0;
            foreach ($list as $g) {
                $past = $this->fetchOpenMeteoPast($g, $days);
                if ($past === null) {
                    return $this->t('⚠️ Open-Meteo did not answer (no connection or the service is busy). Try again later.');
                }
                foreach ($past as $date => $h) {
                    if (!isset($hourly[$date])) { $hourly[$date] = array_fill(0, count($h), 0.0); }
                    foreach ($h as $i => $w) { $hourly[$date][$i] += $w; }
                }
                $share += $this->generatorAcShareW($g);
            }
            $names = implode(' + ', array_map(function ($g) { return $g['name'] !== '' ? $g['name'] : ('#' . $g['powervar']); }, $list));
            $pairs = []; $skipped = 0; $clipped = 0;
            foreach ($hourly as $date => $h) {
                $pred = array_sum($h) / 1000.0;
                if ($pred < 0.2) { continue; }
                $dayStart = strtotime($date);
                if ($this->dayHasSpecialEvent($events, $dayStart, $this->dayEndExclusive($dayStart) - 1, 'pv')) { $skipped++; continue; }
                if ($share > 0.0 && max($h) >= 0.97 * $share) { $clipped++; continue; }
                $meas = $this->measuredKwh($vid, $dayStart);
                if ($meas === null) { continue; }
                $pairs[] = [$pred, $meas];
            }
            $skippedTotal += $skipped; $clippedTotal += $clipped;
            $n = count($pairs);
            if ($n < 5) {
                $lines[] = $this->t('• %s: only %d day(s) with measured values in the archive, too few to compare (at least 5 are needed). Is the power variable archived and does it have values?', $names, $n);
                continue;
            }
            $m = 0.0; $a = 0.0; $ratios = [];
            foreach ($pairs as $pr) { $m += $pr[0]; $a += $pr[1]; $ratios[] = $pr[1] / $pr[0]; }
            sort($ratios);
            $median = $ratios[(int)floor($n / 2)];
            $ratio = ($m > 0.0) ? $a / $m : 0.0;
            $bias = ($a > 0.0) ? ($m - $a) / $a * 100.0 : 0.0;
            $sumModel += $m; $sumMeas += $a;
            $icon = (abs($bias) <= 10.0) ? '✅' : ((abs($bias) <= 30.0) ? 'ℹ️' : '⚠️');
            $lines[] = $this->t('%s %s: %d days compared, model %s kWh, measured %s kWh, measurement/model %s (median of the days %s), model %+.1f %% against the measurement', $icon, $names, $n, $kwh($m), $kwh($a), $this->shortNumber($ratio), $this->shortNumber($median), $bias);
            if (abs($bias) > 30.0) {
                $lines[] = '   ' . $this->t('Differences of this size usually come from the orientation (azimuth: 0° = south), the power in kWp, the unit of the measured variable (W or kW) or a measurement that covers other generators too.');
            } elseif (abs($bias) > 10.0) {
                $lines[] = '   ' . $this->t('A value for the column “Correction”: %s (the self-calibration finds it by itself when it is switched on).', $this->shortNumber(max(0.4, min(1.6, $ratio))));
            }
        }
        if ($sumModel > 0.0) {
            $tb = ($sumMeas > 0.0) ? ($sumModel - $sumMeas) / $sumMeas * 100.0 : 0.0;
            $lines[] = $this->t('Total of the compared generators: model %s kWh, measured %s kWh, model %+.1f %% against the measurement. %s of %s kWp of the plant have a measurement.', $kwh($sumModel), $kwh($sumMeas), $tb, $this->shortNumber($measKwp), $this->shortNumber($totalKwp));
        }
        if ($skippedTotal > 0 || $clippedTotal > 0) {
            $lines[] = $this->t('Left out: %d day(s) with curtailed generation (special effect) and %d day(s) at the inverter limit.', $skippedTotal, $clippedTotal);
        }
        array_unshift($lines, $this->t('🔎 Back-test of the last %d days with the historical weather of Open-Meteo (nothing is changed or learned):', $days));
        $lines[] = $this->t('The model uses the irradiance calculated by Open-Meteo, not your own sensors; single days can deviate, look at the sum.');
        return implode("\n", $lines);
    }

    /**
     * Anlagen-Vergleich mit PVGIS (EU-Kommission, JRC), nur auf Knopfdruck. Sendet Standort, Leistung, Neigung und Azimut
     * der gespeicherten Generatoren an re.jrc.ec.europa.eu (kein Hintergrundabruf, keine Dauerverbindung) und vergleicht
     * den dortigen Jahresertrag eines typischen Jahres mit dem Optimum am Standort. Gemessene Leistungen werden, wenn
     * archiviert, mit dem Wert der letzten 365 Tage verglichen. Reine Auskunft: ändert weder Eigenschaften noch Prognose.
     * Aufruf aus dem Formular: echo PVF_CheckPlant($id);
     */
    public function CheckPlant(): string
    {
        $gens = array_values(array_filter($this->pvGenerators(), function ($g) { return $g['kwp'] > 0.0; }));
        if (count($gens) === 0) {
            return $this->t('ℹ️ No generator with kWp is entered (or not saved yet). Enter the generators, press “Apply” and try again.');
        }
        $lat = $this->ReadPropertyFloat('PVF_Latitude');
        $lon = $this->ReadPropertyFloat('PVF_Longitude');
        $lines = [];
        $totalKwh = 0.0; $totalKwp = 0.0; $db = '';
        $maxGens = 6;
        foreach (array_slice($gens, 0, $maxGens) as $g) {
            $tilt = max(0.0, min(90.0, (float)$g['tilt']));
            $az = (float)$g['az'];
            $own = $this->pvgisYear($lat, $lon, (float)$g['kwp'], 'angle=' . rawurlencode((string)$tilt) . '&aspect=' . rawurlencode((string)$az));
            if ($own === null) {
                return $this->t('⚠️ PVGIS did not answer (no connection or the service is busy). Try again later.');
            }
            $opt = $this->pvgisYear($lat, $lon, (float)$g['kwp'], 'optimalangles=1');
            $db = ($db !== '') ? $db : $own['db'];
            $name = ($g['name'] !== '') ? $g['name'] : $this->t('Generator');
            $perKwp = $own['kwh'] / (float)$g['kwp'];
            $line = $this->t('• %s (%s kWp, %d°/%d°): about %d kWh per year (%d kWh per kWp).', $name, $this->shortNumber((float)$g['kwp']), (int)round($tilt), (int)round($az), (int)round($own['kwh']), (int)round($perKwp));
            if ($opt !== null && $opt['kwh'] > 0.0) {
                $share = (int)round(100.0 * $own['kwh'] / $opt['kwh']);
                $line .= ' ' . $this->t('Best orientation here: %d°/%d° with %d kWh per kWp – yours reaches %d %% of it.', (int)round($opt['tilt']), (int)round($opt['az']), (int)round($opt['kwh'] / (float)$g['kwp']), $share);
                if ($share < 80) {
                    $line .= ' ' . $this->t('⚠️ Clearly below the best orientation. Check tilt and azimuth (0° = south, −90° = east, +90° = west); a value copied from another program often counts differently.');
                }
            }
            $lines[] = $line;
            $totalKwh += $own['kwh'];
            $totalKwp += (float)$g['kwp'];
        }
        $head = $this->t('PVGIS comparison (typical year from satellite data %s, the weather of a single year differs):', $db !== '' ? $db : 'PVGIS');
        array_unshift($lines, $head);
        if (count($gens) > $maxGens) {
            $lines[] = $this->t('ℹ️ Only the first %d generators were compared.', $maxGens);
        }
        if (count($gens) > 1 || $totalKwp > 0.0) {
            $lines[] = $this->t('Total: about %d kWh per year (%d kWh per kWp).', (int)round($totalKwh), (int)round($totalKwh / max(0.001, $totalKwp)));
        }
        $measured = $this->measuredLastYear();
        if ($measured !== null && $totalKwh > 0.0) {
            $lines[] = $this->t('Measured in the last 365 days: %d kWh (%d days with values), that is %d %% of the PVGIS value. One year can deviate by about 10 %% because of the weather; clearly less can point to shading, soiling, curtailment or wrong entries.', (int)round($measured['kwh']), $measured['days'], (int)round(100.0 * $measured['kwh'] / $totalKwh));
        }
        $lines[] = $this->t('Source: PVGIS, European Commission (JRC). Location, power, tilt and azimuth of the generators were sent for this comparison.');
        return implode("\n", $lines);
    }

    // ----------------------------------------------------------------
    //  Ausrichtung aus der Messung schätzen (Build 203)
    // ----------------------------------------------------------------

    /**
     * „Ausrichtung aus der Messung schätzen“, nur auf Knopfdruck: sucht je Leistungsvariable die Neigung und den Azimut, mit denen
     * das Wetter der letzten 90 Tage (Open-Meteo: Global-, Direktnormal- und Diffusstrahlung je Stunde) die gemessene Leistung am
     * besten erklärt. Der Vergleich ist unabhängig von kWp, Performance-Ratio und Kalibrierfaktor (je Kandidat wird ein freier Maßstab
     * angepasst), damit eine falsch eingetragene Leistung die Ausrichtung nicht verfälscht. Das Ergebnis wird mit der echten Open-
     * Meteo-Einstrahlung auf die geneigte Fläche (die der Prognose zugrunde liegt) gegengeprüft; nur dann gilt es als bestätigt.
     * Reine Auskunft: ändert weder Eigenschaften noch Prognose, lernt nichts. Aufruf aus dem Formular: echo PVF_EstimateOrientation($id);
     * Azimut wie im Modul: 0° = Süd, −90° = Ost, +90° = West.
     */
    public function EstimateOrientation(): string
    {
        $days = 90;
        $maxGroups = 4;
        $gens = array_values(array_filter($this->pvGenerators(), function ($g) { return $g['kwp'] > 0.0; }));
        if (count($gens) === 0) {
            return $this->t('ℹ️ No generator with kWp is entered (or not saved yet). Enter the generators, press “Apply” and try again.');
        }
        $groups = [];
        foreach ($gens as $g) {
            $vid = (int)$g['powervar'];
            if ($vid > 0 && IPS_VariableExists($vid)) { $groups[$vid][] = $g; }
        }
        if (count($groups) === 0) {
            return $this->t('ℹ️ No measured power (power variable per generator, archived) is entered, so there is nothing to compare with. Enter it in the column “Power (W, archived)”, press “Apply” and try again.');
        }
        $lat = $this->ReadPropertyFloat('PVF_Latitude');
        $lon = $this->ReadPropertyFloat('PVF_Longitude');
        $lines = [];
        if (abs($lat - 49.0) < 0.0005 && abs($lon - 9.0) < 0.0005) {
            $lines[] = $this->t('⚠️ Latitude and longitude are still the placeholder 49.0 / 9.0: the weather is looked up for the wrong place. Please enter the location of the plant first.');
        }
        $comp = $this->fetchIrradianceComponents($days);
        if ($comp === null) {
            return $this->t('⚠️ Open-Meteo did not answer (no connection or the service is busy). Try again later.');
        }
        // Sonnenstand je Stunde (Mitte des Mittelungsintervalls); Nacht und sehr tiefe Sonne bleiben draußen
        $sun = [];
        foreach ($comp as $c) {
            $p = $this->sunPosition($c['ts'] - 1800, $lat, $lon);
            if ($p['cz'] < 0.05 || $c['ghi'] < 20.0) { continue; }
            $sun[$c['date'] . '|' . $c['hour']] = $c + $p;
        }
        $events = $this->calibrationEvents($days);
        $done = 0;
        foreach ($groups as $vid => $list) {
            if ($done >= $maxGroups) {
                $lines[] = $this->t('ℹ️ Only the first %d measurements were examined.', $maxGroups);
                break;
            }
            $done++;
            $names = implode(' + ', array_map(function ($g) { return $g['name'] !== '' ? $g['name'] : ('#' . $g['powervar']); }, $list));
            $g = $list[0];
            if (count($list) > 1) {
                // Mehrere Zeilen teilen eine Messung: nur sinnvoll, wenn sie dieselbe Ausrichtung haben (dann eine Zeile mit der Summe)
                $same = true; $kwp = 0.0;
                foreach ($list as $x) {
                    if (abs((float)$x['tilt'] - (float)$g['tilt']) > 0.5 || abs((float)$x['az'] - (float)$g['az']) > 0.5) { $same = false; }
                    $kwp += (float)$x['kwp'];
                }
                if (!$same) {
                    $lines[] = $this->t('• %s: this measurement is shared by rows with different orientations, so the orientation cannot be determined per row. Enter the rows that share one measurement as ONE row to test it.', $names);
                    continue;
                }
                $g['kwp'] = $kwp;
            }
            foreach ($this->estimateGroup($names, $g, $list, $vid, $sun, $events, $days) as $l) { $lines[] = $l; }
        }
        array_unshift($lines, $this->t('🔎 Orientation estimate from the measurement (last %d days, historical weather of Open-Meteo; nothing is changed):', $days));
        $lines[] = $this->t('The estimate uses the same weather data as the forecast. Shading, soiling, snow and curtailed days can shift it; a short or dark period (winter) determines the tilt only roughly. Azimuth: 0° = south, −90° = east, +90° = west. Only the location (and, for the check, tilt and azimuth) were sent to Open-Meteo.');
        return implode("\n", $lines);
    }

    /** Eine Messung (Leistungsvariable) auswerten: Zeilen für die Ausgabe von EstimateOrientation(). */
    private function estimateGroup(string $names, array $g, array $rows, int $vid, array $sun, array $events, int $days): array
    {
        $from = strtotime('today -' . $days . ' days');
        $to   = strtotime('today') - 1;
        $meas = $this->measuredHourly($vid, $from, $to);
        if ($meas === null || count($meas) === 0) {
            return [$this->t('• %s: no measured values in the archive. Is the power variable archived and does it have values?', $names)];
        }
        $share = 0.0;
        foreach ($rows as $r) { $share += $this->generatorAcShareW($r); }
        $peak = max($meas);
        $plateau = 0;
        if ($share <= 0.0 && $peak > 0.0) {
            foreach ($meas as $m) { if ($m >= 0.98 * $peak) { $plateau++; } }
        }
        $dayEvent = [];
        $pts = []; $dayHours = [];
        foreach ($sun as $key => $s) {
            if (!isset($meas[$key])) { continue; }
            $m = (float)$meas[$key];
            $date = $s['date'];
            if (!isset($dayEvent[$date])) {
                $ds = strtotime($date);
                $dayEvent[$date] = $this->dayHasSpecialEvent($events, $ds, $this->dayEndExclusive($ds) - 1, 'pv');
            }
            if ($dayEvent[$date]) { continue; }                                 // abgeregelte Erzeugung
            if ($share > 0.0 && $m >= 0.97 * $share) { continue; }              // an der Wechselrichtergrenze
            if ($share <= 0.0 && $plateau >= 6 && $m >= 0.98 * $peak) { continue; } // Plateau ohne bekannte Grenze: wahrscheinlich begrenzt
            $pts[] = ['m' => $m, 'date' => $date, 'hour' => $s['hour'], 'cz' => $s['cz'], 'sz' => $s['sz'], 'az' => $s['az'], 'dni' => $s['dni'], 'dhi' => $s['dhi'], 'ghi' => $s['ghi']];
            $dayHours[$date] = ($dayHours[$date] ?? 0) + 1;
        }
        $nDays = count(array_filter($dayHours, function ($c) { return $c >= 3; }));
        if ($nDays < 5 || count($pts) < 40) {
            return [$this->t('• %s: only %d days with %d usable hours in the archive, too few (at least 5 days and 40 hours are needed). Is the power variable archived and does it have values?', $names, $nDays, count($pts))];
        }

        $m2 = 0.0; $sumM = 0.0;
        foreach ($pts as $p) { $m2 += $p['m'] * $p['m']; $sumM += $p['m']; }
        $n = count($pts);
        $meanM = $sumM / $n;
        // Gitter: Azimut −120° … +120° in 5°, Neigung 0° … 60° in 2,5° (Süden = 0°); Kandidat mit dem größten Treffer = kleinster Fehler
        $grid = [];
        $bestScore = -1.0; $bestT = 0.0; $bestA = 0.0;
        for ($ad = -120; $ad <= 120; $ad += 5) {
            for ($td = 0.0; $td <= 60.0; $td += 2.5) {
                $score = $this->orientationScore($pts, $td, (float)$ad);
                $grid[] = [$td, (float)$ad, $score];
                if ($score > $bestScore) { $bestScore = $score; $bestT = $td; $bestA = (float)$ad; }
            }
        }
        $enT = max(0.0, min(90.0, (float)$g['tilt']));
        $enA = (float)$g['az'];
        $enScore = $this->orientationScore($pts, $enT, $enA);
        $sseBest = max(1e-9, $m2 - $bestScore);
        $sseEn   = max(1e-9, $m2 - $enScore);
        $relBest = sqrt($sseBest / $n) / max(1e-9, $meanM) * 100.0;
        $relEn   = sqrt($sseEn / $n) / max(1e-9, $meanM) * 100.0;
        // Was passt praktisch gleich gut (höchstens 2 % mehr quadratischer Fehler als das Beste)?
        $tMin = 90.0; $tMax = 0.0; $aMin = 180.0; $aMax = -180.0;
        foreach ($grid as $c) {
            if ($m2 - $c[2] <= 1.02 * $sseBest) {
                $tMin = min($tMin, $c[0]); $tMax = max($tMax, $c[0]); $aMin = min($aMin, $c[1]); $aMax = max($aMax, $c[1]);
            }
        }
        $out = [];
        $out[] = $this->t('• %s: %d days with %d hours compared. Entered: tilt %d°, azimuth %+d°. Best fit to the measurement: tilt %d°, azimuth %+d°.',
            $names, $nDays, $n, (int)round($enT), (int)round($enA), (int)round($bestT), (int)round($bestA));
        $out[] = '   ' . $this->t('Fits practically equally well (within 2 %% of the best error): tilt %d° to %d°, azimuth %+d° to %+d°.', (int)round($tMin), (int)round($tMax), (int)round($aMin), (int)round($aMax));
        $enOk = ($sseEn <= 1.02 * $sseBest);
        if ($enOk) {
            $out[] = '   ' . $this->t('✅ The entered orientation fits the measurement (error %s %% of the mean hourly power, best possible %s %%). No change needed.', $this->shortNumber(round($relEn, 1)), $this->shortNumber(round($relBest, 1)));
        } else {
            $out[] = '   ' . $this->t('ℹ️ The best fit explains the measurement better: error %s %% instead of %s %% of the mean hourly power.', $this->shortNumber(round($relBest, 1)), $this->shortNumber(round($relEn, 1)));
            // Gegenprobe mit der Einstrahlung auf die geneigte Fläche, die die Prognose wirklich benutzt
            $pastEn   = $this->fetchOpenMeteoPast(['tilt' => $enT, 'az' => $enA, 'kwp' => 1.0], $days);
            $pastBest = $this->fetchOpenMeteoPast(['tilt' => $bestT, 'az' => $bestA, 'kwp' => 1.0], $days);
            $fEn = ($pastEn !== null) ? $this->gtiFit($pts, $pastEn) : null;
            $fBest = ($pastBest !== null) ? $this->gtiFit($pts, $pastBest) : null;
            if ($fEn === null || $fBest === null) {
                $out[] = '   ' . $this->t('ℹ️ The check with the irradiance of Open-Meteo was not possible (no answer or too few matching hours).');
            } else {
                $out[] = '   ' . $this->t('Check with the irradiance of Open-Meteo that the forecast uses: error of the daily amounts %s %% with the entered orientation, %s %% with the best fit.', $this->shortNumber(round($fEn['daily'], 1)), $this->shortNumber(round($fBest['daily'], 1)));
                if ($fBest['daily'] < $fEn['daily'] && $fBest['sse'] < $fEn['sse']) {
                    $out[] = '   ' . $this->t('✅ Confirmed: with the best fit the forecast would match the measured days better. If you agree, enter this tilt and azimuth in the generator list.');
                } else {
                    $out[] = '   ' . $this->t('⚠️ Not confirmed by the check; leave the entered values.');
                }
            }
        }
        if ($tMax - $tMin > 15.0) {
            $out[] = '   ' . $this->t('ℹ️ The tilt is determined only roughly (wide range, probably few or dark days): take over the azimuth rather than the tilt, or repeat the estimate later in the year.');
        }
        return $out;
    }

    /**
     * Güte einer Ausrichtung gegen gemessene Stundenwerte: Σ(Messung·Modell)² / Σ Modell² (= Σ Messung² − kleinster quadratischer Fehler bei
     * frei angepasstem positivem Maßstab). Modell: Direktstrahlung auf die Fläche + isotropes Diffus + Bodenreflexion 0,2. Größer = besser.
     * $tiltDeg ≥ 0, $azDeg: 0° = Süd, + = West.
     */
    private function orientationScore(array $pts, float $tiltDeg, float $azDeg): float
    {
        $b = deg2rad($tiltDeg); $g = deg2rad($azDeg);
        $cb = cos($b); $sb = sin($b);
        $diffF = (1.0 + $cb) / 2.0; $refF = 0.2 * (1.0 - $cb) / 2.0;
        $spm = 0.0; $spp = 0.0;
        foreach ($pts as $p) {
            $cosT = $p['cz'] * $cb + $p['sz'] * $sb * cos($p['az'] - $g);
            $poa = $p['dni'] * ($cosT > 0.0 ? $cosT : 0.0) + $p['dhi'] * $diffF + $p['ghi'] * $refF;
            $spm += $poa * $p['m'];
            $spp += $poa * $poa;
        }
        return ($spm > 0.0 && $spp > 0.0) ? $spm * $spm / $spp : 0.0;
    }

    /**
     * Gegenprobe mit der Open-Meteo-Einstrahlung auf die geneigte Fläche ($past: Datum => 24 Stundenwerte, wie fetchOpenMeteoPast):
     * freier Maßstab, danach quadratischer Stundenfehler und mittlerer Fehler der Tagesmengen in % (Tage mit mindestens 3 Stunden).
     * null, wenn weniger als 40 Stunden zusammenpassen.
     */
    private function gtiFit(array $pts, array $past): ?array
    {
        $rows = [];
        foreach ($pts as $p) {
            if (!isset($past[$p['date']][$p['hour']])) { continue; }
            $rows[] = [$p['date'], (float)$past[$p['date']][$p['hour']], $p['m']];
        }
        if (count($rows) < 40) { return null; }
        $spm = 0.0; $spp = 0.0; $m2 = 0.0;
        foreach ($rows as $r) { $spm += $r[1] * $r[2]; $spp += $r[1] * $r[1]; $m2 += $r[2] * $r[2]; }
        if ($spp <= 0.0 || $spm <= 0.0) { return null; }
        $k = $spm / $spp;
        $day = [];
        foreach ($rows as $r) {
            if (!isset($day[$r[0]])) { $day[$r[0]] = ['p' => 0.0, 'm' => 0.0, 'n' => 0]; }
            $day[$r[0]]['p'] += $k * $r[1]; $day[$r[0]]['m'] += $r[2]; $day[$r[0]]['n']++;
        }
        $errs = [];
        foreach ($day as $d) { if ($d['n'] >= 3 && $d['m'] > 0.0) { $errs[] = abs($d['p'] - $d['m']) / $d['m'] * 100.0; } }
        if (count($errs) === 0) { return null; }
        return ['sse' => $m2 - $spm * $spm / $spp, 'daily' => array_sum($errs) / count($errs)];
    }

    /**
     * Stündlich gemessene Leistung (W, im Erzeugungs-Vorzeichen) einer Variablen über [$from, $to] aus dem Archiv:
     * 'Y-m-d|Stunde' (Stundenbeginn, Wanduhr, wie omSlot()) => W. null ohne Archiv, nicht archivierte Variable oder ohne Werte.
     */
    private function measuredHourly(int $varID, int $from, int $to): ?array
    {
        if ($varID <= 0 || !IPS_VariableExists($varID)) { return null; }
        $aid = $this->archiveID();
        if (!$this->isLogged($aid, $varID)) { return null; }
        $rows = $this->aggregatedValuesQuiet($aid, $varID, 0, $from, $this->clampEnd($to));
        if (!is_array($rows) || count($rows) === 0) { return null; }
        $f = $this->varPowerFactor($varID);
        $inv = $this->powerVarInverted($varID);
        $out = [];
        foreach ($rows as $r) {
            $out[date('Y-m-d', (int)$r['TimeStamp']) . '|' . (int)date('G', (int)$r['TimeStamp'])] = $this->signedWatts((float)$r['Avg'] * $f, $inv);
        }
        return $out;
    }

    /**
     * Stündliche Strahlungsanteile für die Schätzung (Open-Meteo, nur abgeschlossene Tage): Liste aus
     * ['ts' => Ende des Mittelungsintervalls (Unix), 'date', 'hour' (Stundenbeginn, Wanduhr), 'ghi', 'dni', 'dhi'] in W/m².
     * protected = Testnaht des Prüfstands. null ohne Antwort.
     */
    protected function fetchIrradianceComponents(int $pastDays)
    {
        $lat = $this->ReadPropertyFloat('PVF_Latitude');
        $lon = $this->ReadPropertyFloat('PVF_Longitude');
        $url = sprintf(
            'https://api.open-meteo.com/v1/forecast?latitude=%s&longitude=%s'
            . '&hourly=shortwave_radiation,direct_normal_irradiance,diffuse_radiation'
            . '&forecast_days=0&past_days=%d&timezone=auto&timeformat=unixtime',
            rawurlencode((string)$lat), rawurlencode((string)$lon), $pastDays
        );
        $j = $this->httpGetJson($url);
        if ($j === null || !isset($j['hourly']['time'])) { return null; }
        $time = $j['hourly']['time'];
        $ghi = $j['hourly']['shortwave_radiation'] ?? [];
        $dni = $j['hourly']['direct_normal_irradiance'] ?? [];
        $dhi = $j['hourly']['diffuse_radiation'] ?? [];
        $today = date('Y-m-d');
        $out = [];
        foreach ($time as $i => $ts) {
            if (!isset($ghi[$i], $dni[$i], $dhi[$i])) { continue; }
            list($date, $hour) = $this->omSlot((int)$ts);
            if ($date >= $today) { continue; }
            $out[] = ['ts' => (int)$ts, 'date' => $date, 'hour' => $hour, 'ghi' => (float)$ghi[$i], 'dni' => (float)$dni[$i], 'dhi' => (float)$dhi[$i]];
        }
        return $out;
    }

    /**
     * Sonnenstand zu einer Unix-Zeit (Näherung der Zeitgleichung und Deklination, auf etwa 1° genau): cos/sin des Zenitwinkels und
     * der Azimut der Sonne in Bogenmaß, 0 = Süd, positiv nach West (wie der Flächenazimut im Modul).
     */
    private function sunPosition(int $ts, float $latDeg, float $lonDeg): array
    {
        $n = (int)gmdate('z', $ts) + 1;
        $bb = deg2rad(360.0 / 364.0 * ($n - 81));
        $eot = 9.87 * sin(2.0 * $bb) - 7.53 * cos($bb) - 1.5 * sin($bb);                    // Minuten
        $decl = deg2rad(23.45 * sin(deg2rad(360.0 / 365.0 * (284 + $n))));
        $utcH = (int)gmdate('G', $ts) + (int)gmdate('i', $ts) / 60.0 + (int)gmdate('s', $ts) / 3600.0;
        $w = deg2rad(15.0 * ($utcH + $lonDeg / 15.0 + $eot / 60.0 - 12.0));                  // Stundenwinkel
        $phi = deg2rad($latDeg);
        $cz = max(-1.0, min(1.0, sin($phi) * sin($decl) + cos($phi) * cos($decl) * cos($w)));
        return ['cz' => $cz, 'sz' => sqrt(1.0 - $cz * $cz), 'az' => atan2(sin($w), cos($w) * sin($phi) - tan($decl) * cos($phi))];
    }

    /** Zahl ohne überflüssige Nullen (z. B. 9.18, 3.5, 10). */
    private function shortNumber(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }

    /**
     * Ein PVGIS-Aufruf (PVcalc, fester Aufbau, Standardverluste 14 %, mit PVGIS-Horizont). $orientation: „angle=…&aspect=…“
     * oder „optimalangles=1“. Rückgabe: ['kwh' => Jahresertrag, 'db' => Strahlungsdatenbank, 'tilt' => …, 'az' => …] oder null.
     * protected über httpGetJson (Testnaht des Prüfstands).
     */
    private function pvgisYear(float $lat, float $lon, float $kwp, string $orientation): ?array
    {
        $url = sprintf(
            'https://re.jrc.ec.europa.eu/api/v5_3/PVcalc?lat=%s&lon=%s&peakpower=%s&loss=14&usehorizon=1&outputformat=json&%s',
            rawurlencode((string)round($lat, 6)), rawurlencode((string)round($lon, 6)), rawurlencode((string)round($kwp, 3)), $orientation
        );
        // PVGIS setzt die Verbindung bei Last gelegentlich zurück (30.11.2026 auf Dietmars Server: zwei Abrufe „Recv failure: Verbindung zurückgesetzt“,
        // der dritte ging): bis zu drei Versuche mit kurzer Pause, bevor „PVGIS hat nicht geantwortet“ gemeldet wird.
        $j = null;
        for ($try = 0; $try < 3 && !is_array($j); $try++) {
            if ($try > 0) { usleep(700000); }
            $code = 0;
            $j = $this->httpGetJson($url, [], $code);
        }
        if (!is_array($j)) { return null; }
        $e = $j['outputs']['totals']['fixed']['E_y'] ?? null;
        if (!is_numeric($e)) { return null; }
        $fixed = $j['inputs']['mounting_system']['fixed'] ?? [];
        return [
            'kwh'  => (float)$e,
            'db'   => (string)($j['inputs']['meteo_data']['radiation_db'] ?? ''),
            'tilt' => (float)($fixed['slope']['value'] ?? 0),
            'az'   => (float)($fixed['azimuth']['value'] ?? 0),
        ];
    }

    /**
     * Gemessener Ertrag der letzten 365 Tage aus dem Archiv (Tagesmittel der Leistung × 24 h), je Leistungsvariable
     * einmal. Null, wenn nicht für alle Generatoren eine archivierte Leistungsvariable vorliegt oder weniger als 300 Tage
     * mit Werten da sind (ein zu kurzer Zeitraum würde den Vergleich verzerren).
     */
    private function measuredLastYear(): ?array
    {
        $gens = array_values(array_filter($this->pvGenerators(), function ($g) { return $g['kwp'] > 0.0; }));
        if (count($gens) === 0) { return null; }
        $aid = $this->archiveID();
        if ($aid <= 0) { return null; }
        $vars = [];
        foreach ($gens as $g) {
            $vid = (int)$g['powervar'];
            if ($vid <= 0 || !IPS_VariableExists($vid) || !$this->isLogged($aid, $vid)) { return null; }
            $vars[$vid] = true;
        }
        $kwh = 0.0; $days = 0;
        foreach (array_keys($vars) as $vid) {
            $rows = $this->aggregatedValuesQuiet($aid, $vid, 1, strtotime('-365 days'), $this->clampEnd(time()));
            if (!is_array($rows)) { return null; }
            $f = $this->varPowerFactor($vid);
            $inv = $this->powerVarInverted($vid);
            $n = 0;
            foreach ($rows as $r) {
                $w = $this->signedWatts((float)$r['Avg'] * $f, $inv);
                $kwh += max(0.0, $w) * 24.0 / 1000.0;
                $n++;
            }
            $days = max($days, $n);
        }
        return ($days >= 300) ? ['kwh' => $kwh, 'days' => $days] : null;
    }

    private function signStatusLine(): string
    {
        $gens = array_values(array_filter($this->pvGenerators(), function ($g) { return $g['powervar'] > 0; }));
        if (count($gens) === 0) {
            return $this->t('ℹ️ Sign: no measured power (PowerVar) selected yet. If your inverter counts the generation as negative, switch on “Invert sign” in the generator list.');
        }
        $aid = $this->archiveID();
        $warn = [];
        $inverted = [];
        $checked = 0;
        foreach ($gens as $g) {
            $vid = $g['powervar'];
            $name = ($g['name'] !== '') ? $g['name'] : ('#' . $vid);
            if ($g['invert']) { $inverted[] = $name; }
            if ($aid <= 0 || !IPS_VariableExists($vid) || !$this->isLogged($aid, $vid)) { continue; }
            $rows = $this->aggregatedValuesQuiet($aid, $vid, 1, strtotime('-7 days'), $this->clampEnd(time()));
            if (!is_array($rows) || count($rows) === 0) { continue; }
            $maxPos = 0.0; $maxNeg = 0.0;
            foreach ($rows as $r) {
                $maxPos = max($maxPos, (float)$r['Max']);
                $maxNeg = max($maxNeg, -(float)($r['Min'] ?? 0));
            }
            $checked++;
            if (!$g['invert'] && $maxNeg > 0 && $maxNeg > 2 * $maxPos) {
                $warn[] = $this->t('%s: the values are predominantly negative (strongest value −%s, highest positive %s) – switch “Invert sign” on', $name, round($maxNeg, 1), round($maxPos, 1));
            } elseif ($g['invert'] && $maxPos > 0 && $maxPos >= 2 * $maxNeg) {
                $warn[] = $this->t('%s: the values are predominantly positive (highest %s, strongest negative −%s) – switch “Invert sign” off, otherwise the generation counts as 0', $name, round($maxPos, 1), round($maxNeg, 1));
            }
        }
        if (count($warn) > 0) {
            return '⚠️ ' . $this->t('Sign:') . "\n• " . implode("\n• ", $warn);
        }
        if (count($inverted) > 0) {
            return $this->t('✏️ Sign: inverted for %s (own setting) – negative generation is read as yield, a positive value (standby draw) as 0.', implode(', ', $inverted));
        }
        return $checked > 0
            ? $this->t('✅ Sign: generation is measured as positive, nothing to invert.')
            : $this->t('ℹ️ Sign: no evaluable archive data yet – generation is expected as a positive value; switch on “Invert sign” if it is counted negatively.');
    }

    /**
     * Solcast-API-Schlüssel: Das Eingabefeld ist nach dem Speichern bewusst leer (der Schlüssel liegt im
     * Attribut, nicht in der Property — siehe ApplyChanges()). Ein leeres Feld sah aber aus, als sei nichts
     * gespeichert (Forum hbraun, 12.10.2026) — deshalb sagt diese Zeile, ob ein Schlüssel hinterlegt ist.
     * Der Schlüssel selbst wird nie angezeigt, nur die Länge (reicht, um "gespeichert" von "abgeschnitten"
     * zu unterscheiden, verrät aber nichts).
     */
    private function solcastStatusLine(): string
    {
        $secret = trim((string)$this->ReadAttributeString('PVF_SolcastSecret'));
        $isSolcast = ($this->ReadPropertyInteger('PVF_Source') === PVF_SRC_SOLCAST);
        if ($secret !== '' && $isSolcast) {
            // Resource-ID je Generator (Spalte "Solcast-ID"): ohne sie gibt es für diesen Generator keinen Abruf.
            $noRid = [];
            $gens = $this->pvGenerators();
            foreach ($gens as $g) { if (trim($g['solcast']) === '') { $noRid[] = ($g['name'] !== '') ? $this->t('“%s”', $g['name']) : $this->t('a generator'); } }
            if (count($noRid) > 0) {
                return count($noRid) === count($gens)
                    ? $this->t('⛔ Solcast key stored, but no resource ID is entered for %s in the “Solcast ID” column of the generator list – there is no call for it (help: button “Where do I find the Solcast ID?”), the forecast cannot be loaded this way.', implode(', ', $noRid))
                    : $this->t('⛔ Solcast key stored, but no resource ID is entered for %s in the “Solcast ID” column of the generator list – there is no call for it (help: button “Where do I find the Solcast ID?”), it is missing from the total.', implode(', ', $noRid));
            }
        }
        if ($secret !== '') {
            return $this->t('✏️ Solcast key: stored (%d characters, not shown for security reasons; the field below therefore stays empty).', mb_strlen($secret))
                . ' ' . ($isSolcast ? $this->t('It is used for the call.') : $this->t('It is only used when the source is set to Solcast.'))
                . ' ' . $this->t('To change it, just enter a new key and apply.');
        }
        return $isSolcast
            ? $this->t('⛔ Solcast key: the Solcast source is selected, but no key is stored yet – without a key there is no call. Please enter it below and apply.')
            : $this->t('ℹ️ Solcast key: not stored (only needed when the source is set to Solcast).');
    }

    /**
     * Solcast-Kontingent: heutige Abrufe gegen das Tagesbudget, Tageslicht-Fenster und eine Abschätzung, ob
     * Intervall und Zahl der Resource-IDs ins Budget passen (Forum lungo, 13.10.2026: 2 Dächer, 4-h-Intervall).
     * Je Rebuild und verschiedener Resource-ID gibt es höchstens einen Abruf; Generatoren mit derselben ID teilen sich ihn.
     */
    private function solcastBudgetStatusLine(): string
    {
        if ($this->ReadPropertyInteger('PVF_Source') !== PVF_SRC_SOLCAST) {
            return $this->t('ℹ️ Solcast calls: not relevant, the source is not set to Solcast.');
        }
        $budget = max(0, $this->ReadPropertyInteger('PVF_SolcastDailyBudget'));
        $n = $this->solcastCallsToday();
        $daylight = $this->ReadPropertyBoolean('PVF_SolcastDaylightOnly');
        $win = $daylight ? $this->solcastDaylightWindow() : null;
        $plan = $this->solcastBudgetPlan();
        $interval = max(1, $this->ReadPropertyInteger('PVF_IntervalHours'));
        $gap = max($interval * 3600, $plan['gap']);
        $fmt = function (int $sec) { $h = intdiv($sec, 3600); $m = (int)round(($sec % 3600) / 60); if ($m === 60) { $h++; $m = 0; } return $h . ' h' . ($m > 0 ? ' ' . $m . ' min' : ''); };
        $perDay = ($plan['ids'] > 0) ? $plan['ids'] * ((int)floor($plan['window'] / $gap) + 1) : 0;

        $line = ($budget > 0 ? $this->t('Solcast calls today: %d of %d', $n, $budget) : $this->t('Solcast calls today: %d (no daily budget)', $n)) . ', '
            . (($win !== null)
                ? $this->t('calls only in daylight (%s–%s)', date('H:i', $win[0]), date('H:i', $win[1]))
                : ($daylight ? $this->t('daylight window cannot be determined (check coordinates), calls around the clock') : $this->t('calls around the clock')));
        if ($budget > 0 && $plan['ids'] > 0) {
            $ids = ($plan['ids'] === 1) ? $this->t('1 resource ID') : $this->t('%d different resource IDs', $plan['ids']);
            $line .= '. ' . (($plan['gap'] > $interval * 3600)
                ? $this->t('With %s and budget %d, %d call rounds per day are possible (%d × %d = %d calls) - therefore a call is made at most every %s (longer than your interval of %d h, stretched automatically).',
                    $ids, $budget, $plan['rounds'], $plan['rounds'], $plan['ids'], $plan['rounds'] * $plan['ids'], $fmt($gap), $interval)
                : $this->t('With %s and budget %d, %d call rounds per day are possible (%d × %d = %d calls); your interval of %d h fits, that is about %d calls per day.',
                    $ids, $budget, $plan['rounds'], $plan['rounds'], $plan['ids'], $plan['rounds'] * $plan['ids'], $interval, $perDay));
        } elseif ($budget <= 0) {
            $line .= '. ' . ($plan['ids'] > 0
                ? $this->t('Interval %d h, about %d calls per day.', $interval, $perDay)
                : $this->t('Interval %d h.', $interval));
        } else {
            $line .= '.';
        }
        // Wann war der letzte Abruf, wann ist der nächste frühestens möglich (Forum lungo #61: "wo sieht man die geplanten Slots")
        $t = $this->solcastCallTimes();
        $dayOf = function (int $ts) { return (date('Y-m-d', $ts) === date('Y-m-d', $this->solcastNow())) ? '' : date('d.m. ', $ts); };
        if ($plan['ids'] > 0) {
            $line .= ' ' . $this->t('Last call: %s; earliest next: %s.',
                $t['last'] !== null ? $dayOf($t['last']) . date('H:i', $t['last']) : $this->t('none yet'),
                ($t['next'] !== null && $t['next'] > $this->solcastNow() + 60) ? $dayOf($t['next']) . date('H:i', $t['next']) : $this->t('at the next calculation run'));
        }
        if ($budget > 0 && $n >= $budget) {
            return '⚠️ ' . $line . ' ' . $this->t('The daily budget is reached, until tomorrow the last valid response applies.');
        }
        if ($budget > 0 && $plan['ids'] > $budget) {
            return '⚠️ ' . $line . ' ' . $this->t('There are more different resource IDs than the budget allows calls - give generators of the same site the same ID.');
        }
        return 'ℹ️ ' . $line;
    }

    /** EMS-Kopplung für Sondereffekte: Prognosegüte, Fehler-Korrektur und Selbstkalibrierung. */
    private function emsStatusLine(): string
    {
        $ems = function_exists('EMS_GetSpecialEvents') ? $this->emsInstance() : 0;
        if ($ems <= 0) {
            return $this->t('ℹ️ EMS: not found – days with curtailed generation (grid operator dimming, negative price …) are not removed from the self-calibration or the forecast accuracy, every day counts.');
        }
        $days = max(7, $this->ReadPropertyInteger('PVF_CalibDays'));
        $events = $this->calibrationEvents($days);
        $head = $this->t('EMS: connected to “%s” (#%d, detected automatically)', IPS_GetName($ems), $ems);
        if ($this->specialEventsVersionMismatch !== null) {
            return '⚠️ ' . $this->t('%s, but the contract EMS_GetSpecialEvents has version %s (supported: %d.x) – link switched off until the module is updated.', $head, $this->specialEventsVersionMismatch, self::EMS_EVENTS_MAJOR);
        }
        if ($this->specialEventsContract === null) {
            return '⚠️ ' . $this->t('%s, but EMS_GetSpecialEvents returns no event list – special effects are not taken into account.', $head);
        }
        $pvDays = 0;
        for ($d = 1; $d <= $days; $d++) {
            $ts = strtotime('today -' . $d . ' days');
            if ($this->dayHasSpecialEvent($events, $ts, $this->dayEndExclusive($ts) - 1, 'pv')) { $pvDays++; }
        }
        $line = '✅ ' . $this->t('%s, contract EMS_GetSpecialEvents %s. Taken over: %d special event(s), of which %d day(s) of the last %d affect the PV generation – these days stay out of the self-calibration, the forecast accuracy and the error correction (band, level).',
                $head, $this->specialEventsContract, count($events), $pvDays, $days)
            . ' ' . $this->t('Events that only affect the load (e.g. Grid Rewards) do not count here.');
        if (version_compare($this->specialEventsContract, '1.1', '<')) {
            $line .= ' ' . $this->t('Note: contract %s provides no field “affects” – every event then applies to load and PV.', $this->specialEventsContract);
        }
        return $line;
    }

    /**
     * „Wozu dieses Modul?" — ganz oben, vor dem News-Panel, einmalig
     * dismissible (nicht pro Version, s. SUITE.md „Einheitliche
     * Formular-Optik" Punkt 0). Auslöser: ein Praxistester wusste am
     * Anfang nicht, was er mit dem Modul machen kann/soll.
     */
    private function PurposeIntro(): ?array
    {
        if ($this->ReadAttributeBoolean('PurposeIntroGone')) {
            return null;
        }
        return [
            'type' => 'ExpansionPanel', 'name' => 'PurposeIntroPanel', 'expanded' => true,
            'caption' => '👋  What is this module for?',
            'items' => [
                ['type' => 'Label', 'caption' => 'PVPrognose calculates a physics-based generation forecast with an uncertainty band (P10/P50/P90) for the coming days from weather data (Open-Meteo, Forecast.Solar or Solcast) and the data of your PV system — and keeps learning from the comparison with the actual generation.'],
                ['type' => 'Label', 'caption' => 'The benefit: a reliable planning basis for load management, battery control or an energy management system (EMS), without having to look at the weather yourself.'],
                ['type' => 'Label', 'caption' => 'For the consumption side, Lastprognose (load forecast) is the counterpart; for a combined overview of both forecasts there is the forecast tile in the NRG dashboard.'],
                ['type' => 'Button', 'caption' => 'Understood – do not show again', 'onClick' => 'PVF_AckPurposeIntro($id);'],
            ],
        ];
    }

    public function AckPurposeIntro(): void
    {
        $this->WriteAttributeBoolean('PurposeIntroGone', true);
        $this->UpdateFormField('PurposeIntroPanel', 'visible', false);
    }

    /** Versionszeile im Doku-Panel — dauerhaft sichtbar, anders als der dismissible „Neu"-Banner. */
    private function VersionLabel(): array
    {
        $lib = @IPS_GetLibrary(self::LIBRARY_GUID);
        $txt = (is_array($lib) && isset($lib['Version']))
            ? $this->t('ℹ️ PV forecast — part of the NRG-Stack forecast suite, version %s (build %s)', $lib['Version'], $lib['Build'] ?? '?')
            : $this->t('ℹ️ PV forecast');
        return ['type' => 'Label', 'caption' => $txt];
    }

    /** „Was ist neu"-Banner: erscheint nach einem Update, bis „Verstanden" geklickt wird. */
    private function newsBanner()
    {
        if ($this->ReadAttributeString('SeenNews') === self::NEWS_VERSION) {
            return null;
        }
        $items = [['type' => 'Label', 'caption' => '🆕 New — please take a quick look and check your settings if necessary:']];
        foreach (self::NEWS_ITEMS as $line) {
            $items[] = ['type' => 'Label', 'caption' => '• ' . $this->t($line)];
        }
        $items[] = ['type' => 'Button', 'caption' => 'Understood – do not show again', 'onClick' => 'PVF_AckNews($id);'];
        return ['type' => 'ExpansionPanel', 'name' => 'NewsPanel', 'caption' => $this->t('🆕 New in version %s', self::NEWS_VERSION), 'expanded' => true, 'items' => $items];
    }

    public function AckNews(): void
    {
        $this->WriteAttributeString('SeenNews', self::NEWS_VERSION);
        $this->UpdateFormField('NewsPanel', 'visible', false);
    }

    public function DismissForumHint(): void
    {
        $this->WriteAttributeBoolean(self::ATTR_REVIEW_HINT_GONE, true);
        $this->UpdateFormField('ForumHintPanel', 'visible', false);
    }

    /**
     * "Über dieses Modul" — ganz unten, nach dem Forum-Hinweis, bewusst
     * NICHT dismissible (Lizenz ist kein einmaliger Hinweis). Wortlaut
     * verbundweit identisch (SUITE.md „Einheitliche Formular-Optik" Punkt 5).
     */
    private function LicenseHint(): array
    {
        $info = $this->licenseInfo();
        return [
            'type' => 'ExpansionPanel', 'expanded' => in_array($info['state'], ['trial', 'paused'], true),
            'caption' => '🧡  About this module',
            'items' => [
                ['type' => 'Label', 'name' => 'LicenseStatusLine', 'caption' => $this->licenseStatusLine($info)],
                ['type' => 'ValidationTextBox', 'name' => 'LicenseKey', 'caption' => 'License key (commercial use only)'],
                ['type' => 'Label', 'caption' => 'Born out of genuine enthusiasm for my own installation — and a few evenings of typing. Still: hobby software or not, this is intellectual property and real work went into it.'],
                ['type' => 'Label', 'caption' => 'License: PolyForm Noncommercial 1.0.0 — free for private and non-commercial use; commercial use needs a separate license from the rights holder.'],
                ['type' => 'Button', 'caption' => 'View license text', 'onClick' => "echo '" . self::LICENSE_URL . "';", 'link' => true],
                ['type' => 'Label', 'caption' => 'Commercial use or questions about the license? Just get in touch: dietmar@gureth.eu'],
                ['type' => 'Label', 'caption' => 'Do you like the module and still want to leave something? I would be happy about a small donation — completely voluntary, nothing owed in return.'],
                ['type' => 'Button', 'caption' => '☕  Donate via PayPal', 'onClick' => "echo '" . self::PAYPAL_URL . "';", 'link' => true],
            ],
        ];
    }

    // ----------------------------------------------------------------
    //  Lizenz (ab 0.29): Gewerbegrenze PV > 30 kWp ODER Wechselrichter > 30 kW (SUITE.md „Gewerbegrenze …“)
    // ----------------------------------------------------------------

    /**
     * Zeitpunkt (Unix) des ersten Überschreitens der Gewerbegrenze, 0 = nie überschritten. Öffentlich, damit
     * NRGLicense::trialStart() in den anderen DG65-Modulen die Probezeit weiterträgt, wenn nur ein einzelnes Modul
     * neu installiert wird. Rein lesend.
     */
    public function GetLicenseSince(): int
    {
        return $this->ReadAttributeInteger('LicenseSince');
    }

    /**
     * Ergebnis der Lizenzprüfung (state free|trial|paused|licensed, daysLeft, licensee, licensed) plus kwp/acKw/error.
     * Größe: Summe der Generator-kWp, AC-Leistung aus PVF_ACLimit (0 = nicht angegeben). Der Schlüssel kommt aus dem
     * eigenen Feld, sonst aus irgendeiner DG65-Instanz (NRGLicense::findKey, nur lesend). Das Datum des ersten
     * Überschreitens wird beim ersten Mal ins Attribut geschrieben und nie zurückgesetzt; hat ein anderes Modul schon
     * ein früheres, gilt dieses. 60 s zwischengespeichert. Ein Fehler in der Prüfung stoppt NIE die Prognose
     * (dann gilt sie als lizenziert).
     */
    private function licenseInfo(): array
    {
        if (is_array($this->licCache) && (time() - $this->licCache[0]) < 60) { return $this->licCache[1]; }
        $kwp = 0.0;
        foreach ($this->pvGenerators() as $g) { $kwp += max(0.0, (float)$g['kwp']); }
        $acKw = max(0.0, (float)$this->ReadPropertyFloat('PVF_ACLimit'));
        $info = ['state' => 'free', 'daysLeft' => 0, 'licensee' => '', 'reason' => '', 'text' => '', 'licensed' => true];
        // Der Prüfbaustein durchsucht fremde Instanzen. Warnungen von Symcon (z. B. „Modul mit der GUID … nicht gefunden“
        // bei einer Instanz, deren Modul nicht geladen ist) dürfen nie in die Ausgabe geraten: sie würden das
        // Konfigurationsformular zerstören (JSON mit vorangestelltem Text).
        set_error_handler(function () { return true; });
        try {
            $now = time();
            $own = $this->ReadAttributeInteger('LicenseSince');
            $since = $own;
            // Unter der Grenze nichts nachschlagen: weder andere Instanzen abfragen noch einen Schlüssel suchen.
            if ($kwp > NRGLicense::LIMIT_KWP || $acKw > NRGLicense::LIMIT_KW) {
                $since = NRGLicense::trialStart($own);
                if ($since <= 0) { $since = $now; }
                if ($since !== $own) { $this->WriteAttributeInteger('LicenseSince', $since); }
                $key = trim((string)$this->ReadPropertyString('LicenseKey'));
                if ($key === '') { $key = NRGLicense::findKey(); }
                $lib = @IPS_GetLibrary(self::LIBRARY_GUID);
                $version = is_array($lib) ? (string)($lib['Version'] ?? '0') : '0';
                $date = is_array($lib) ? (int)($lib['Date'] ?? 0) : 0;
                $info = NRGLicense::evaluate($key, 'PVPrognose', $version, $date, $kwp, $acKw, $now, $since);
            }
        } catch (\Throwable $e) {
            $this->log(PVF_LOG_BASIC, $this->t('License check failed: %s', $e->getMessage()));
        } finally {
            restore_error_handler();
        }
        $info['kwp'] = $kwp;
        $info['acKw'] = $acKw;
        $this->licCache = [time(), $info];
        return $info;
    }

    /** True, wenn die Probezeit abgelaufen und kein gültiger Schlüssel da ist: Die Kernfunktion (Prognose) ruht. */
    private function licensePaused(): bool
    {
        return !$this->licenseInfo()['licensed'];
    }

    /** Leere Prognose mit licensed=false (ehrlich leer statt falsch), Form wie emptyForecast(). */
    private function pausedForecast(int $ts): array
    {
        $fc = $this->emptyForecast($ts);
        $fc['licensed'] = false;
        return $fc;
    }

    /** Zahl mit höchstens einer Nachkommastelle, ohne überflüssige Null (30 statt 30.0). */
    private function licenseNumber(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
    }

    /** Kontakt für Lizenzen (in den Hinweistexten). */
    private const LICENSE_CONTACT = 'dietmar@gureth.eu';

    /** Fehlertext eines nicht akzeptierten Schlüssels (aus dem englischen Prüfergebnis), übersetzt. */
    private function licenseKeyError(array $info): string
    {
        if (preg_match('/; The test licen[cs]e expired on (\d{4}-\d{2}-\d{2})\.$/', (string)$info['reason'], $x)) {
            return $this->t('The test license expired on %s.', $x[1]);
        }
        if (!preg_match('/; (The licen[cs]e key [^;]*)$/', (string)$info['reason'], $m)) { return ''; }
        if (strpos($m[1], 'different Symcon licen') !== false) { return $this->t('The license key belongs to a different Symcon license.'); }
        if (preg_match('/covers version (\d+)\.x only/', $m[1], $v)) {
            return $this->t('The license key covers version %d.x only.', (int)$v[1]);
        }
        return $this->t('The license key is invalid.');
    }

    /** Hinweistext zur Lizenzlage für das Formular und die Statuszeile; '' = nichts zu melden (unter der Grenze). */
    private function licenseNotice(array $info): string
    {
        switch ($info['state']) {
            case 'trial':
                $txt = '⚠️ ' . $this->t(
                    'This system exceeds the private-use limit (PV over 30 kWp or inverter over 30 kW). Commercial use requires a license. Trial: %d days left. Contact: %s',
                    (int)$info['daysLeft'], self::LICENSE_CONTACT
                );
                break;
            case 'paused':
                $txt = '⛔ ' . $this->t(
                    'The trial has ended. Forecasts and planning are paused until a license key is entered. Devices are not switched off and no data is deleted. Contact: %s',
                    self::LICENSE_CONTACT
                );
                break;
            case 'licensed':
                // 'expires' fehlt, wenn eine ältere Kopie von NRGLicense zuerst geladen wurde (class_exists).
                $until = (string)($info['expires'] ?? '');
                if (strpos((string)$info['text'], 'cannot be verified') !== false) {
                    $txt = '✅ ' . $this->t('License key present but cannot be verified (PHP sodium missing).');
                } elseif ($until !== '') {
                    $txt = '✅ ' . $this->t('Test license for %s until %s.', $info['licensee'], $until);
                } else {
                    $txt = '✅ ' . ($info['licensee'] !== '' ? $this->t('Licensed to %s.', $info['licensee']) : $this->t('Licensed.'));
                }
                break;
            default:
                return '';
        }
        $err = $this->licenseKeyError($info);
        return $err === '' ? $txt : $txt . ' ' . $err;
    }

    /** Statuszeile im Lizenz-Panel (immer sichtbar, auch unter der Grenze). */
    private function licenseStatusLine(array $info): string
    {
        $notice = $this->licenseNotice($info);
        if ($notice !== '') { return $notice; }
        return '✅ ' . $this->t('This installation is within the private-use limit (%d kWp / %d kW), no license key is needed.', (int)NRGLicense::LIMIT_KWP, (int)NRGLicense::LIMIT_KW);
    }

    /**
     * Pause der Kernfunktion: statt zu rechnen und das Wetter abzurufen, wird überall eine ehrliche Leer-Prognose
     * (licensed=false) abgelegt. Instanz und Formular bleiben bedienbar, ein Schlüssel hebt die Pause beim nächsten
     * Lauf (spätestens nach dem Speichern) wieder auf.
     */
    private function applyLicensePause(): string
    {
        $idents = ['PVF_Today', 'PVF_Tomorrow', 'PVF_DayAfter', 'PVF_Day3', 'PVF_Day4'];
        $kwhIds = ['PVF_kWhToday', 'PVF_kWhTomorrow', 'PVF_kWhDayAfter', 'PVF_kWhDay3', 'PVF_kWhDay4'];
        foreach ($idents as $o => $ident) {
            $this->SetValue($ident, json_encode($this->pausedForecast(strtotime('today +' . $o . ' days'))));
            $this->SetValue($kwhIds[$o], 0.0);
        }
        $msg = $this->licenseNotice($this->licenseInfo());
        $this->SetValue('PVF_Status', $msg);
        return $msg;
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        // Lizenz neu bewerten (Schlüssel/Größe können sich geändert haben) und das Datum des ersten Überschreitens
        // gleich festhalten, nicht erst beim ersten Abruf.
        $this->licCache = null;
        $this->licenseInfo();

        // Gesamte Modulfläche aus der Generatorliste (konfig-abgeleitet).
        $this->SetValue('PVF_ModuleArea', $this->totalModuleArea());

        // Neu eingegebenen Solcast-Schlüssel ins Attribut übernehmen und das
        // Formularfeld per Kurz-Timer (nicht rekursiv) wieder leeren.
        $enteredKey = trim((string)$this->ReadPropertyString('PVF_SolcastKey'));
        if ($enteredKey !== '') {
            $this->WriteAttributeString('PVF_SolcastSecret', $enteredKey);
            $this->SetTimerInterval('PVF_ClearSolcastKeyTimer', 1);
        }

        $active = $this->ReadPropertyBoolean('PVF_Active');
        $hours  = max(1, $this->ReadPropertyInteger('PVF_IntervalHours'));

        if ($active) {
            $this->SetTimerInterval('PVF_RebuildTimer', $hours * 3600 * 1000);
            $this->SetTimerInterval('PVF_DayRollTimer', $this->msToNextMidnight());
            $this->SetStatus(102);
        } else {
            $this->SetTimerInterval('PVF_RebuildTimer', 0);
            $this->SetTimerInterval('PVF_DayRollTimer', 0);
            $this->SetStatus(104);
        }

        // Umschalten der Schnee-Einstellung wirkt sofort auf Warnvariablen und kWh-Werte (ohne Wetterabruf).
        try { $this->publishSnow(); }
        catch (\Throwable $e) { $this->log(PVF_LOG_BASIC, $this->t('Snow warning could not be updated: %s', $e->getMessage())); }
    }

    /** Millisekunden bis 10 s nach der nächsten lokalen Mitternacht. */
    private function msToNextMidnight(): int
    {
        return max(1000, (strtotime('tomorrow') - time() + 10) * 1000);
    }

    /**
     * Tageswechsel: schiebt die gespeicherten Tage weiter (Prognose von gestern-
     * "morgen" wird "heute" usw.), OHNE die Wetter-API zu brauchen. Fund (EMS,
     * 19.09.2026): Bei Netzausfall um Mitternacht blieb in PVF_Today die Kurve von
     * gestern stehen — jeder, der die Variablen direkt liest (Energiebilanz, andere
     * Module), zeigte sie als "heute", obwohl die richtige Prognose in
     * PVF_Tomorrow lag. Läuft als Timer kurz nach Mitternacht und stellt sich
     * selbst für den nächsten Tag neu.
     */
    public function RollDay()
    {
        try {
            $this->rotateForecastCache();
        } finally {
            $this->SetTimerInterval('PVF_DayRollTimer', $this->ReadPropertyBoolean('PVF_Active') ? $this->msToNextMidnight() : 0);
        }
    }

    /**
     * Ordnet die fünf gespeicherten Tagesprognosen nach ihrem 'date' wieder den
     * Offsets zu. Ein Offset ohne passende Quelle bekommt eine ehrliche
     * Leer-Prognose (generated=0) statt einer falschen Kurve mit altem Datum.
     */
    private function rotateForecastCache()
    {
        $idents = ['PVF_Today', 'PVF_Tomorrow', 'PVF_DayAfter', 'PVF_Day3', 'PVF_Day4'];
        $kwhIds = ['PVF_kWhToday', 'PVF_kWhTomorrow', 'PVF_kWhDayAfter', 'PVF_kWhDay3', 'PVF_kWhDay4'];
        $byDate = [];
        foreach ($idents as $ident) {
            $c = json_decode((string)$this->GetValue($ident), true);
            if (is_array($c) && isset($c['date']) && ($c['generated'] ?? 1) !== 0) { $byDate[$c['date']] = $c; }
        }
        foreach ($idents as $o => $ident) {
            $want = date('Y-m-d', strtotime('today +' . $o . ' days'));
            $cur  = json_decode((string)$this->GetValue($ident), true);
            if (is_array($cur) && ($cur['date'] ?? null) === $want) { continue; }
            $fc = $byDate[$want] ?? $this->emptyForecast(strtotime('today +' . $o . ' days'));
            $this->SetValue($ident, json_encode($fc));
            $this->SetValue($kwhIds[$o], round((float)($fc['kwh'] ?? 0), 2));
        }
        try { $this->publishSnow(); }
        catch (\Throwable $e) { $this->log(PVF_LOG_BASIC, $this->t('Snow warning could not be updated: %s', $e->getMessage())); }
    }

    /**
     * Leert das Solcast-Schlüssel-Formularfeld (Property). Läuft als
     * eigenständiger Timer-Aufruf NACH ApplyChanges(), nicht rekursiv
     * innerhalb davon — sicherer Weg für IPS_SetProperty+IPS_ApplyChanges
     * auf die eigene Instanz.
     */
    public function ClearSolcastKey()
    {
        $this->SetTimerInterval('PVF_ClearSolcastKeyTimer', 0);
        if (trim((string)$this->ReadPropertyString('PVF_SolcastKey')) === '') { return; }
        @IPS_SetProperty($this->InstanceID, 'PVF_SolcastKey', '');
        @IPS_ApplyChanges($this->InstanceID);
    }

    // ----------------------------------------------------------------
    //  Öffentlich
    // ----------------------------------------------------------------

    /**
     * Neuberechnung anstoßen. Gibt einen menschenlesbaren Ergebnistext zurück
     * (✅/⚠️/⛔-Präfix) — der Formular-Button ruft das über
     * "echo PVF_Rebuild($id);" auf, damit man ohne Formular-Neuöffnen sofort
     * sieht, dass etwas passiert ist (Verbund-Konvention "Sichtbare
     * Rückmeldung bei jeder Aktion", SUITE.md 20.08.2026). Der Intervall-
     * Timer ruft dieselbe Methode auf und ignoriert den Rückgabewert.
     */
    public function Rebuild(): string
    {
        if (count($this->pvGenerators()) === 0) {
            $msg = $this->t('⛔ No PV generators configured.');
            $this->SetValue('PVF_Status', $msg);
            return $msg;
        }
        if ($this->licensePaused()) { return $this->applyLicensePause(); }

        try {
            $this->modelCache = null;
            $this->calibNotes = [];
            // Schneedaten VOR dem Modell holen: Selbstkalibrierung und Prognosegüte lassen Schneetage aus.
            try { $this->refreshSnowWeather(); }
            catch (\Throwable $e) { $this->log(PVF_LOG_BASIC, $this->t('Snow data could not be loaded: %s', $e->getMessage())); }
            $model = $this->buildModel();
            $this->WriteAttributeInteger('PVF_ModelFailUntil', $model === null ? time() + 120 : 0);
            // Bisher blieb modelCache hier null, computeForecast() lud danach beim
            // ersten Offset alles ein ZWEITES Mal von der Wetter-API (doppelte Abrufe,
            // bei Forecast.Solar ratenbegrenzt) — jetzt wird der Aufbau wiederverwendet.
            $this->modelCache = $model;
            if ($model === null) {
                $why = $this->solcastIssueText();
                $msg = ($why !== '')
                    ? $this->t('⚠️ Forecast could not be loaded: %s — the last valid forecast is kept.', $why)
                    : $this->t('⚠️ Forecast could not be loaded (API/network?) — the last valid forecast is kept.');
                $this->rotateForecastCache(); // Tageswechsel trotzdem nachziehen (siehe RollDay())
                $this->SetValue('PVF_Status', $msg);
                $this->SetStatus(104);
                return $msg;
            }

            // Prognosegüte/Residuen VOR den Prognosen lernen: evaluateAccuracy() liest nur abgeschlossene
            // Vortage (d >= 1), hängt also nicht von den heutigen Prognosen ab. Bisher lief es danach, ein
            // frisch berechnetes Übergangsband (bzw. die neuen Residuen) wirkte dadurch erst ab dem ZWEITEN
            // Rebuild nach dem Update, also ca. 6 h später.
            try { $this->evaluateAccuracy(); }
            catch (\Throwable $e) { $this->log(PVF_LOG_BASIC, $this->t('Forecast accuracy evaluation failed: %s', $e->getMessage())); }

            $idents = ['PVF_Today', 'PVF_Tomorrow', 'PVF_DayAfter', 'PVF_Day3', 'PVF_Day4'];
            $kwhIds = ['PVF_kWhToday', 'PVF_kWhTomorrow', 'PVF_kWhDayAfter', 'PVF_kWhDay3', 'PVF_kWhDay4'];
            $fcs = [];
            for ($offset = 0; $offset <= PVF_MAX_OFFSET; $offset++) {
                $fc = $this->computeForecast($offset);
                $fcs[$offset] = $fc;
                $this->SetValue($idents[$offset], json_encode($fc));
                $this->SetValue($kwhIds[$offset], round($fc['kwh'], 2));
            }
            $this->saveSnapshot($fcs);
            $this->saveIntradaySnapshot($fcs);
            // Erst nach den Snapshots (die bleiben die reine Modellprognose): Warnung und ggf. gekürzte kWh-Werte.
            try { $this->publishSnow(); }
            catch (\Throwable $e) { $this->log(PVF_LOG_BASIC, $this->t('Snow warning could not be updated: %s', $e->getMessage())); }

            $this->SetValue('PVF_LastUpdate', time());
            $status = $this->t(
                '✅ today %.1f / tomorrow %.1f / day after tomorrow %.1f / day 4 %.1f / day 5 %.1f kWh',
                $this->GetValue('PVF_kWhToday'),
                $this->GetValue('PVF_kWhTomorrow'),
                $this->GetValue('PVF_kWhDayAfter'),
                $this->GetValue('PVF_kWhDay3'),
                $this->GetValue('PVF_kWhDay4')
            );
            $stale = $this->checkDataPlausibility();
            if (count($stale) > 0) {
                $status .= ' | ⚠️ ' . implode(' · ', $stale);
            }
            $status .= $this->statusNotices();
            $this->SetValue('PVF_Status', $status);
            $this->SetStatus(102);
            $this->log(PVF_LOG_BASIC, $this->t('Recalculation completed'));
            return $status;

        } catch (Exception $e) {
            $msg = $this->t('⛔ Error: %s', $e->getMessage());
            $this->SetValue('PVF_Status', $msg);
            $this->SetStatus(104);
            $this->log(PVF_LOG_BASIC, $this->t('Error: %s', $e->getMessage()));
            return $msg;
        }
    }

    /**
     * Laufende Plausibilitätskontrolle: läuft bei JEDEM Rebuild() automatisch mit
     * (kein separater Zeitplan nötig — nutzt den ohnehin vorhandenen Intervall-
     * Timer des Moduls). Prüft, ob die für Selbstkalibrierung/Prognosegüte
     * verwendeten PowerVar-Messwerte überhaupt noch aktuell hereinkommen. Genau
     * diese Fehlerklasse (zwei Wochen unbemerkte Daten-Stille durch eine
     * geschlossene Modbus-Verbindung, 09.08.2026) fiel bisher niemandem auf,
     * bis der Vergleich Soll/Ist von Hand angestoßen wurde. 48h Schwelle, weil
     * jeder normale Tag/Nacht-Zyklus mindestens einmal einen echten Wertewechsel
     * zeigen muss (auch bei bewölktem Himmel) — kürzer würde jede Nacht falsch
     * anschlagen, länger verschleppt eine echte Störung unnötig.
     */
    private function checkDataPlausibility(): array
    {
        $warnings = [];
        $staleSec = 48 * 3600;
        foreach ($this->pvGenerators() as $g) {
            if ($g['powervar'] <= 0 || !IPS_VariableExists($g['powervar'])) { continue; }
            // Letzte AKTUALISIERUNG statt letzter Wertänderung (siehe Lastprognose): eine regulär gemeldete
            // Leistung, die 48 h konstant 0 W ist (z. B. Schnee auf den Modulen), ist nicht "ohne Messwert".
            $v   = IPS_GetVariable($g['powervar']);
            $age = time() - max((int)$v['VariableUpdated'], (int)$v['VariableChanged']);
            if ($age > $staleSec) {
                $warnings[] = $this->t('%s: PowerVar without a new measured value for %.1f days', $g['name'], $age / 86400);
            }
        }
        return $warnings;
    }

    /**
     * PV-Prognose für einen Tag als Array. $offset 0/1/2. Für das EMS per
     * PVF_GetForecast($id, $offset) abrufbar.
     *
     * Performance (Fund aus PVMonitor/Dashboard-Sitzung, 20.08.2026, analog
     * zum LFC-Fund): $modelCache ist eine reine Request-lokale Instanzvariable
     * und hilft NUR innerhalb EINER Ausführung (z. B. den 3 Offsets in
     * Rebuild()) — ein externer Aufruf von außen (PVMonitor, EMS, …) ist immer
     * eine frische Skriptausführung und löste bisher jedes Mal buildModel()
     * neu aus (Live-API-Aufrufe an Open-Meteo/Forecast.Solar/Solcast, bei
     * Forecast.Solar sogar ratenbegrenzt). Jetzt: bevorzugt der von Rebuild()
     * bereits berechnete und in PVF_Today/Tomorrow/DayAfter zwischen-
     * gespeicherte Stand, solange das 'date'-Feld noch zum Offset passt.
     * Rebuild() selbst nutzt computeForecast() direkt.
     */
    private function forecastBase(int $offset)
    {
        $idents   = ['PVF_Today', 'PVF_Tomorrow', 'PVF_DayAfter', 'PVF_Day3', 'PVF_Day4'];
        $wantDate = date('Y-m-d', strtotime('today +' . $offset . ' days'));
        // Nach DATUM suchen, nicht nur im Ident des Offsets: Nach Mitternacht (und
        // nach jedem fehlgeschlagenen Rebuild) ist die Prognose von gestern-"morgen"
        // heute der "heute"-Stand — sie steht dann in PVF_Tomorrow, nicht in
        // PVF_Today. Fund (EMS, 19.09.2026): Der Offset-Treffer scheiterte am
        // Datum, jeder Aufruf löste einen Live-Abruf aus (bei Netzausfall im
        // Sekundentakt Timeouts) und lieferte Null- oder Teilwerte, obwohl die
        // richtige Prognose längst gespeichert war.
        foreach ($idents as $i => $ident) {
            $cached = json_decode((string)$this->GetValue($ident), true);
            if (!is_array($cached) || ($cached['date'] ?? null) !== $wantDate) { continue; }
            if (($cached['generated'] ?? 1) === 0) { continue; } // Leer-Platzhalter, keine echten Daten
            // Treffer in einem anderen Speicher als dem des Offsets = Tageswechsel
            // noch nicht verschoben → jetzt nachholen, damit auch direkte Leser stimmen.
            if (isset($idents[$offset]) && $i !== $offset) { $this->rotateForecastCache(); }
            return $cached;
        }
        return $this->computeForecast($offset);
    }

    /**
     * Öffentlicher Vertrag PVF_GetForecast($id, $offset) (siehe Kommentar oben bei forecastBase()).
     *
     * Vertrag 1.4 (additiv): Für HEUTE (Offset 0) steht `moduleCover` im Ergebnis, wenn FrigateHub (Beobachtung
     * `snow_pv`) eine gültige Bedeckung der Module meldet. Das Feld wird beim LESEN aufgelegt, nicht im Cache und
     * nicht im Snapshot: Cache und gespeicherte Day-Ahead-Prognose bleiben die reine Modellprognose, so lernen
     * Prognosegüte und Residuen nie aus einer Schneekorrektur, und „Module wieder frei“ wirkt sofort statt erst
     * beim nächsten Rebuild. Folgetage unverändert (wann Schnee abgeht, weiß keine Quelle).
     */
    public function GetForecast(int $offset)
    {
        // Lizenz-Pause (Probezeit abgelaufen, kein Schlüssel): leer mit licensed=false, ohne zu rechnen oder abzurufen.
        if ($offset >= 0 && $offset <= PVF_MAX_OFFSET && $this->licensePaused()) {
            return $this->stampContract($this->pausedForecast(strtotime('today +' . $offset . ' days')));
        }
        $fc = $this->forecastBase($offset);
        if (!is_array($fc)) { return $this->stampContract($fc); }
        try {
            $fc = $this->withSnow($fc);
        } catch (\Throwable $e) {
            $this->log(PVF_LOG_BASIC, $this->t('Snow warning could not be updated: %s', $e->getMessage()));
        }
        if ($offset !== 0) { return $this->stampContract($fc); }
        if (($fc['date'] ?? '') !== date('Y-m-d') || ($fc['generated'] ?? 0) === 0) { return $this->stampContract($fc); }
        try {
            return $this->stampContract($this->withModuleCover($fc));
        } catch (\Throwable $e) {
            $this->log(PVF_LOG_BASIC, $this->t('Module cover could not be applied: %s', $e->getMessage()));
            return $this->stampContract($fc);
        }
    }

    /**
     * Selbstbeschreibung des Prognosevertrags (1.5, additiv, Fremdanbindung 20.11.2026, SUITE.md Regel 5b):
     * `contractType` = 'forecast', `kind` = 'pv', zusätzlich zu `contractVersion`. Wird beim LESEN aufgelegt, nicht
     * im Cache: so tragen auch Prognosen, die vor dem Update berechnet und gespeichert wurden, die Felder, und
     * `contractVersion` nennt immer die aktuelle Vertragsversion. Leere Antworten ([]) bleiben leer.
     */
    private function stampContract($fc)
    {
        if (!is_array($fc) || $fc === []) { return $fc; }
        // licensed (1.6): true, außer die Lizenz-Pause hat die Prognose geleert (dann trägt sie licensed=false selbst).
        return array_merge(
            ['contractVersion' => PVF_CONTRACT_FORECAST, 'contractType' => 'forecast', 'kind' => 'pv', 'licensed' => true],
            array_diff_key($fc, ['contractVersion' => 1, 'contractType' => 1, 'kind' => 1])
        );
    }

    /**
     * Legt `moduleCover` auf die Tagesprognose von heute und rechnet bei eingeschaltetem Schalter eine
     * vollständige Bedeckung ein: die Slots ab jetzt (inkl. des laufenden) werden 0, bereits vergangene bleiben.
     * Eingerechnet wird nur bei value 2 (bedeckt) und ausreichender Sicherheit; „teilweise“ hat keinen festen Faktor.
     */
    private function withModuleCover(array $fc): array
    {
        $obs = $this->snowObservation();
        if ($obs === null) { return $fc; }
        $cover = [
            'level'      => $obs['level'],
            'since'      => $obs['since'],
            'confidence' => $obs['confidence'],
            'source'     => $obs['source'],
            'calibrated' => $obs['calibrated'],
            'applied'    => false,
        ];
        if (isset($obs['clearedAt'])) { $cover['clearedAt'] = $obs['clearedAt']; }

        $slots = (int)($fc['slots'] ?? 0);
        $adjust = $this->ReadPropertyBoolean('PVF_SnowAdjust')
            && $obs['level'] === 2
            && $obs['confidence'] >= PVF_COVER_MIN_CONFIDENCE
            && $slots > 0 && count($fc['p50'] ?? []) === $slots;
        if ($adjust) {
            $slotMin = intdiv(1440, $slots);
            $from = intdiv((int)date('G') * 60 + (int)date('i'), $slotMin);   // Wanduhr-Slot wie in integrateWindow()
            foreach (['p10', 'p50', 'p90', 'mean'] as $k) {
                if (!is_array($fc[$k] ?? null)) { continue; }
                for ($i = $from; $i < $slots; $i++) { $fc[$k][$i] = 0.0; }
            }
            $cover['kwhWithoutCover'] = $fc['kwh'];
            $fc['kwh'] = round(array_sum($fc['p50']) * ($slotMin / 60.0) / 1000.0, 2);
            $cover['applied'] = true;
        }
        $fc['moduleCover'] = $cover;
        return $fc;
    }

    /**
     * Gültige Beobachtung `snow_pv` aus FrigateHub (FRIGS_GetObservations, Vertrag `observation` 1.x) oder null.
     * null = unbekannt (kein FrigateHub, keine Beobachtung, veraltet, fremder Major): dann ändert sich nichts.
     * Veraltet heißt: validUntil in der Vergangenheit oder letzte Prüfung älter als PVF_COVER_MAX_AGE.
     * Je Aufruf einmal gelesen.
     */
    private $snowObsLoaded = false;
    private $snowObs = null;
    private function snowObservation(): ?array
    {
        if ($this->snowObsLoaded) { return $this->snowObs; }
        $this->snowObsLoaded = true;
        $this->snowObs = null;
        if (!function_exists('FRIGS_GetObservations')) { return null; }
        $ids = @IPS_GetInstanceListByModuleID(PVF_FRIGS_GUID);
        if (!is_array($ids)) { return null; }
        $now = time();
        foreach ($ids as $id) {
            $r = @FRIGS_GetObservations((int)$id);
            if (!is_array($r)) { continue; }
            if ((int)explode('.', (string)($r['contractVersion'] ?? '1.0'))[0] !== 1) { continue; }
            foreach (($r['observations'] ?? []) as $o) {
                if (!is_array($o) || ($o['code'] ?? '') !== 'snow_pv') { continue; }
                $level = $o['value'] ?? null;
                if (is_bool($level) || !is_numeric($level) || (int)$level < 0 || (int)$level > 2) { continue; }
                $until = (int)($o['validUntil'] ?? 0);
                $checked = (int)($o['checkedAt'] ?? 0);
                if ($until > 0 && $until < $now) { continue; }
                if ($checked > 0 && $now - $checked > PVF_COVER_MAX_AGE) { continue; }
                $obs = [
                    'level'      => (int)$level,
                    'since'      => (int)($o['since'] ?? 0),
                    'confidence' => round((float)($o['confidence'] ?? 0), 2),
                    'source'     => (string)($o['source'] ?? ''),
                    'calibrated' => (bool)($o['calibrated'] ?? false),
                    'checkedAt'  => $checked,
                ];
                if (isset($o['clearedAt']) && (int)$o['clearedAt'] > 0) { $obs['clearedAt'] = (int)$o['clearedAt']; }
                // Mehrere FrigateHub-Server: die ungünstigste (höchste) Bedeckung zählt.
                if ($this->snowObs === null || $obs['level'] > $this->snowObs['level']) { $this->snowObs = $obs; }
            }
        }
        return $this->snowObs;
    }

    /** FrigateHub-Kopplung für die Schneebedeckung der Module (Statuszeile im Formular). */
    private function snowStatusLine(): string
    {
        $adjust = $this->ReadPropertyBoolean('PVF_SnowAdjust');
        if (!function_exists('FRIGS_GetObservations')) {
            return $this->t('ℹ️ FrigateHub: not found – snow on the modules is not taken into account.');
        }
        $ids = @IPS_GetInstanceListByModuleID(PVF_FRIGS_GUID);
        if (!is_array($ids) || count($ids) === 0) {
            return $this->t('ℹ️ FrigateHub: not found – snow on the modules is not taken into account.');
        }
        $id = (int)$ids[0];
        $head = $this->t('FrigateHub: connected to “%s” (#%d, detected automatically)', IPS_GetName($id), $id);
        $obs = $this->snowObservation();
        if ($obs === null) {
            return '⚠️ ' . $this->t('%s, but there is currently no valid observation “snow on the modules” (no area assigned, camera down or value too old) – the forecast stays unchanged.', $head);
        }
        $levels = [0 => $this->t('free'), 1 => $this->t('partly covered'), 2 => $this->t('covered')];
        $state = $levels[$obs['level']];
        $line = $this->snowObservationText($obs, $head, $state, $adjust);
        // Ungeeicht (Build 208): die Meldung verändert die Schneeschätzung aus der Wettervorhersage nicht (snowDays()).
        return $obs['calibrated'] ? $line : $line . ' ' . $this->t('The detection is not calibrated: it does not change the snow estimate from the weather forecast.');
    }

    private function snowObservationText(array $obs, string $head, string $state, bool $adjust): string
    {
        if (!$adjust) {
            return '✅ ' . $this->t('%s. Modules: %s (certainty %d %%). The switch below is off – the value is only passed on as “moduleCover”, the forecast stays unchanged.', $head, $state, (int)round($obs['confidence'] * 100));
        }
        if ($obs['level'] === 2 && $obs['confidence'] < PVF_COVER_MIN_CONFIDENCE) {
            return '⚠️ ' . $this->t('%s. Modules: %s, but the certainty (%d %%) is below the minimum of %d %% – the forecast stays unchanged.', $head, $state, (int)round($obs['confidence'] * 100), (int)round(PVF_COVER_MIN_CONFIDENCE * 100));
        }
        if ($obs['level'] === 2) {
            return '✅ ' . $this->t('%s. Modules: %s (certainty %d %%) – the rest of today is set to 0 until FrigateHub reports them free again.', $head, $state, (int)round($obs['confidence'] * 100));
        }
        return '✅ ' . $this->t('%s. Modules: %s (certainty %d %%) – nothing to correct.', $head, $state, (int)round($obs['confidence'] * 100));
    }

    // ----------------------------------------------------------------
    //  Schnee aus den Wetterdaten (Rechnung: libs/SnowModel.php)
    // ----------------------------------------------------------------

    private $snowDaysCache = null;

    /** Generatoren nach Ausrichtung zusammengefasst (gleiche Neigung und Azimut = ein Abruf). */
    private function snowOrientations(): array
    {
        $out = [];
        foreach ($this->pvGenerators() as $g) {
            $key = round($g['tilt'], 1) . '/' . round($g['az'], 1);
            if (!isset($out[$key])) { $out[$key] = ['tilt' => round($g['tilt'], 1), 'az' => round($g['az'], 1), 'kwp' => 0.0]; }
            $out[$key]['kwp'] += max(0.0, (float)$g['kwp']);
        }
        return array_values($out);
    }

    /** Kennung von Standort und Ausrichtungen: Ändert sich etwas davon, gilt der Zwischenspeicher nicht mehr. */
    private function snowKey(array $orients): string
    {
        $parts = [round($this->ReadPropertyFloat('PVF_Latitude'), 4), round($this->ReadPropertyFloat('PVF_Longitude'), 4)];
        foreach ($orients as $o) { $parts[] = $o['tilt'] . '/' . $o['az'] . '/' . round($o['kwp'], 2); }
        return md5(implode('|', $parts));
    }

    /** Open-Meteo: Neuschnee, Schneehöhe, Temperatur und Einstrahlung einer Ausrichtung. protected = Testnaht. */
    protected function fetchSnowWeather(array $orient, int $pastDays)
    {
        $url = sprintf(
            'https://api.open-meteo.com/v1/forecast?latitude=%s&longitude=%s'
            . '&hourly=global_tilted_irradiance,temperature_2m,snowfall,snow_depth&tilt=%s&azimuth=%s'
            . '&forecast_days=%d&past_days=%d&timezone=auto&timeformat=unixtime',
            rawurlencode((string)$this->ReadPropertyFloat('PVF_Latitude')),
            rawurlencode((string)$this->ReadPropertyFloat('PVF_Longitude')),
            rawurlencode((string)$orient['tilt']), rawurlencode((string)$orient['az']),
            PVF_MAX_OFFSET + 1, $pastDays
        );
        $j = $this->httpGetJson($url);
        return (is_array($j) && isset($j['hourly']['time'], $j['hourly']['snowfall'])) ? $j['hourly'] : null;
    }

    /**
     * Holt die stündlichen Schneedaten (Vergangenheit für Modellzustand und Lernausschluss, dazu der Horizont) und
     * speichert sie. Alles oder nichts: Scheitert eine Ausrichtung, bleibt der bisherige Stand (gilt bis 24 h).
     */
    private function refreshSnowWeather(): void
    {
        $this->snowDaysCache = null;
        if ($this->ReadPropertyInteger('PVF_SnowForecast') === PVF_SNOW_OFF) { return; }
        $orients = $this->snowOrientations();
        if (count($orients) === 0) { return; }
        $past = min(92, max($this->ReadPropertyInteger('PVF_CalibDays'), 14) + 7);

        $rows = [];
        foreach ($orients as $n => $orient) {
            $h = $this->fetchSnowWeather($orient, $past);
            if ($h === null) { return; }
            foreach ($h['time'] as $i => $t) {
                $snow = $h['snowfall'][$i] ?? null;
                $temp = $h['temperature_2m'][$i] ?? null;
                $gti  = $h['global_tilted_irradiance'][$i] ?? null;
                if ($snow === null || $temp === null || $gti === null) { continue; }
                $start = (int)$t - 3600;   // Open-Meteo stempelt das Ende der Stunde
                if ($n === 0) {
                    $depth = $h['snow_depth'][$i] ?? null;
                    $rows[$start] = [$start, round((float)$snow, 2), $depth === null ? null : round((float)$depth, 3), round((float)$temp, 1), [(int)round((float)$gti)]];
                } elseif (isset($rows[$start]) && count($rows[$start][4]) === $n) {
                    $rows[$start][4][] = (int)round((float)$gti);
                }
            }
        }
        $count = count($orients);
        $rows = array_values(array_filter($rows, function ($r) use ($count) { return count($r[4]) === $count; }));
        if (count($rows) === 0) { return; }
        $this->WriteAttributeString('PVF_SnowWeather', json_encode([
            'ts' => time(), 'key' => $this->snowKey($orients), 'orients' => $orients, 'hours' => $rows,
        ]));
    }

    /** Gültiger Zwischenspeicher (gleicher Standort/gleiche Ausrichtungen, höchstens 24 h alt) oder null. */
    private function snowWeather(): ?array
    {
        $c = json_decode((string)$this->ReadAttributeString('PVF_SnowWeather'), true);
        if (!is_array($c) || !isset($c['ts'], $c['key'], $c['orients'], $c['hours'])) { return null; }
        if (time() - (int)$c['ts'] > PVF_SNOW_MAX_AGE) { return null; }
        return $c['key'] === $this->snowKey($this->snowOrientations()) ? $c : null;
    }

    /**
     * Modellergebnis je Kalendertag (siehe PVFSnowModel::days), zusätzlich `basis`. Leer = unbekannt (ausgeschaltet,
     * keine oder veraltete Daten). Eine GEEICHTE FrigateHub-Beobachtung (`calibrated`) „frei“ oder „bedeckt“ setzt den
     * Zustand zum Prüfzeitpunkt, das Modell rechnet von dort weiter. Ungeeicht (Build 208) bleibt das Wettermodell
     * unberührt: eine falsche Meldung „frei“ hätte sonst die Warnung für heute und die Folgetage aufgehoben.
     * Tage mit weniger als 20 Stunden Daten fehlen.
     */
    private function snowDays(): array
    {
        if ($this->snowDaysCache !== null) { return $this->snowDaysCache; }
        if ($this->ReadPropertyInteger('PVF_SnowForecast') === PVF_SNOW_OFF) { return $this->snowDaysCache = []; }
        $c = $this->snowWeather();
        if ($c === null) { return $this->snowDaysCache = []; }
        $hours = []; $perDate = [];
        foreach ($c['hours'] as $r) {
            $date = date('Y-m-d', (int)$r[0]);
            $hours[] = ['t' => (int)$r[0], 'date' => $date, 'hour' => (int)date('G', (int)$r[0]),
                'snow' => $r[1], 'depth' => $r[2], 'temp' => $r[3], 'gti' => $r[4]];
            $perDate[$date] = ($perDate[$date] ?? 0) + 1;
        }
        $anchor = null;
        $obs = $this->snowObservation();
        if ($obs !== null && $obs['calibrated'] && ($obs['level'] === 0 || ($obs['level'] === 2 && $obs['confidence'] >= PVF_COVER_MIN_CONFIDENCE))) {
            $anchor = ['t' => $obs['checkedAt'] > 0 ? $obs['checkedAt'] : time(), 'cover' => $obs['level'] === 2 ? 1.0 : 0.0];
        }
        $out = [];
        foreach (PVFSnowModel::days($hours, $c['orients'], $anchor) as $date => $d) {
            if ($perDate[$date] < 20) { continue; }
            $d['basis'] = ($anchor !== null && $date >= date('Y-m-d', $anchor['t'])) ? 'observation' : 'model';
            $out[$date] = $d;
        }
        return $this->snowDaysCache = $out;
    }

    /**
     * Legt das Feld `snow` auf eine Tagesprognose (Vertrag 1.7, additiv, alle Tage) und kürzt bei „Warnung und
     * Ertrag abziehen“ die Slots um den gerechneten Verlustanteil ihrer Stunde. Wie `moduleCover` beim LESEN
     * aufgelegt: Cache und Snapshots bleiben die reine Modellprognose.
     */
    private function withSnow(array $fc): array
    {
        if (($fc['generated'] ?? 0) === 0 || !isset($fc['date'])) { return $fc; }
        $info = $this->snowDays()[$fc['date']] ?? null;
        if ($info === null) { return $fc; }
        $snow = [
            'risk'         => $info['risk'],
            'lossFraction' => round($info['lossFraction'], 2),
            'snowfallCm'   => round($info['snowfallCm'], 1),
            'applied'      => false,
            'basis'        => $info['basis'],
        ];
        $slots = (int)($fc['slots'] ?? 0);
        if ($this->ReadPropertyInteger('PVF_SnowForecast') === PVF_SNOW_REDUCE && $info['lossFraction'] > 0.0
            && $slots > 0 && count($fc['p50'] ?? []) === $slots) {
            $slotMin = intdiv(1440, $slots);
            foreach (['p10', 'p50', 'p90', 'mean'] as $k) {
                if (!is_array($fc[$k] ?? null)) { continue; }
                for ($i = 0; $i < $slots; $i++) {
                    $loss = $info['hourLoss'][intdiv($i * $slotMin, 60)] ?? 0.0;
                    if ($loss > 0.0) { $fc[$k][$i] = round($fc[$k][$i] * (1.0 - $loss), 1); }
                }
            }
            $snow['kwhWithoutSnow'] = $fc['kwh'];
            $fc['kwh'] = round(array_sum($fc['p50']) * ($slotMin / 60.0) / 1000.0, 2);
            $snow['applied'] = true;
        }
        $fc['snow'] = $snow;
        return $fc;
    }

    /** Warnvariablen für heute/morgen und die kWh-Variablen (gekürzt nur bei „Warnung und Ertrag abziehen“). */
    private function publishSnow(): void
    {
        $this->snowDaysCache = null;
        $idents = ['PVF_Today', 'PVF_Tomorrow', 'PVF_DayAfter', 'PVF_Day3', 'PVF_Day4'];
        $kwhIds = ['PVF_kWhToday', 'PVF_kWhTomorrow', 'PVF_kWhDayAfter', 'PVF_kWhDay3', 'PVF_kWhDay4'];
        $days = $this->licensePaused() ? [] : $this->snowDays();
        foreach (['PVF_SnowToday' => 0, 'PVF_SnowTomorrow' => 1] as $ident => $offset) {
            $date = date('Y-m-d', strtotime('today +' . $offset . ' days'));
            $this->SetValue($ident, isset($days[$date]) ? (int)$days[$date]['risk'] : -1);
        }
        if ($this->licensePaused()) { return; }
        foreach ($idents as $o => $ident) {
            $fc = json_decode((string)$this->GetValue($ident), true);
            if (!is_array($fc) || ($fc['generated'] ?? 0) === 0) { continue; }
            $fc = $this->withSnow($fc);
            $this->SetValue($kwhIds[$o], round((float)($fc['kwh'] ?? 0), 2));
        }
    }

    /** Rechnet das Modell für diesen vergangenen Tag überwiegende Bedeckung? Dann taugt er nicht zum Lernen. */
    private function snowCoveredDay(string $date): bool
    {
        $d = $this->snowDays()[$date] ?? null;
        return $d !== null && $d['lossFraction'] >= PVFSnowModel::LIKELY_FRACTION;
    }

    /** „keine“ / „möglich“ / „wahrscheinlich“ mit Neuschnee und Ertragsanteil für Statuszeilen. */
    private function snowDayText(array $d): string
    {
        if ($d['risk'] === 0) { return $this->t('no snow expected'); }
        $head = $d['risk'] === 2 ? $this->t('snow likely') : $this->t('snow possible');
        return $this->t('%s (%.1f cm new snow, about %d %% of the yield affected)', $head, $d['snowfallCm'], (int)round($d['lossFraction'] * 100));
    }

    private function snowForecastStatusLine(): string
    {
        $mode = $this->ReadPropertyInteger('PVF_SnowForecast');
        if ($mode === PVF_SNOW_OFF) { return $this->t('ℹ️ Snow from the weather forecast: switched off.'); }
        $days = $this->snowDays();
        $c = $this->snowWeather();
        $today = $days[date('Y-m-d')] ?? null;
        $tomorrow = $days[date('Y-m-d', strtotime('tomorrow'))] ?? null;
        if ($c === null || $today === null || $tomorrow === null) {
            return $this->t('⚠️ Snow from the weather forecast: no current snow data yet – they are loaded with the next recalculation.');
        }
        $line = $this->t('Snow from the weather forecast (Open-Meteo, loaded %s): today %s · tomorrow %s', date('d.m. H:i', (int)$c['ts']),
            $this->snowDayText($today), $this->snowDayText($tomorrow));
        $later = [];
        for ($o = 2; $o <= PVF_MAX_OFFSET; $o++) {
            $ts = strtotime('today +' . $o . ' days');
            if (($days[date('Y-m-d', $ts)]['risk'] ?? 0) > 0) { $later[] = date('d.m.', $ts); }
        }
        if ($later) { $line .= ' · ' . $this->t('later snow on %s', implode(', ', $later)); }
        $line .= $mode === PVF_SNOW_REDUCE
            ? ' – ' . $this->t('the yield is reduced accordingly.')
            : ' – ' . $this->t('warning only, the forecast values stay unchanged.');
        return (($today['risk'] > 0 || $tomorrow['risk'] > 0) ? '❄️ ' : '✅ ') . $line;
    }

    private function ensureSnowProfile(): void
    {
        if (!function_exists('IPS_SetVariableProfileAssociation') || IPS_VariableProfileExists('PVF.SnowRisk')) { return; }
        IPS_CreateVariableProfile('PVF.SnowRisk', VARIABLETYPE_INTEGER);
        foreach ([-1 => $this->t('unknown'), 0 => $this->t('none'), 1 => $this->t('possible'), 2 => $this->t('likely')] as $v => $name) {
            IPS_SetVariableProfileAssociation('PVF.SnowRisk', $v, $name, '', -1);
        }
    }

    /** Die eigentliche, teure Modellberechnung — siehe forecastBase() für den Cache davor. */
    private function computeForecast(int $offset)
    {
        if ($this->modelCache === null && time() >= $this->ReadAttributeInteger('PVF_ModelFailUntil')) {
            $this->modelCache = $this->buildModel();
            // Bei Fehlschlag 2 Minuten Pause: sonst lädt jeder externe Aufruf
            // (Dashboard, EMS, …) erneut und blockiert bei Netzausfall je 10 s.
            $this->WriteAttributeInteger('PVF_ModelFailUntil', $this->modelCache === null ? time() + 120 : 0);
        }
        $targetTs = strtotime('today +' . $offset . ' days');
        if ($this->modelCache === null || !isset($this->modelCache[$offset])) {
            return $this->emptyForecast($targetTs);
        }

        $day = $this->modelCache[$offset];
        $h10 = []; $h50 = []; $h90 = [];
        for ($h = 0; $h < 24; $h++) {
            $h10[$h] = $day[$h]['p10'];
            $h50[$h] = $day[$h]['p50'];
            $h90[$h] = $day[$h]['p90'];
        }

        // Stündliches Modell auf die gewählte Auflösung bringen (Interpolation).
        $slots = $this->slots();
        $means = $this->sourceIsIntervalMean();
        $p10 = $this->resample($h10, $slots, $means);
        $p50 = $this->resample($h50, $slots, $means);
        $p90 = $this->resample($h90, $slots, $means);

        // Rohe p50 fürs Lernen merken (nicht im Rückgabewert — Vertrag unverändert): Die Residuen
        // müssen gegen die ROHE Modellprognose gelernt werden, sonst konvergiert der Pegel nur gegen
        // die Wurzel des Fehlers (Snapshot = korrigierte Prognose, wird wieder auf Roh multipliziert).
        $this->lastRawP50[$offset] = $p50;

        // Band (und optional Pegel) aus den gemessenen Prognosefehlern ableiten.
        list($p10, $p50, $p90) = $this->applyResiduals($p10, $p50, $p90);
        list($p10, $p50, $p90) = $this->applyPeakCap($p10, $p50, $p90);

        $kwh = array_sum($p50) * $this->slotHours() / 1000.0;

        return [
            'contractVersion' => PVF_CONTRACT_FORECAST,
            'date'       => date('Y-m-d', $targetTs),
            'slots'      => $slots,
            'resolution' => $this->slotMinutes() . 'min',
            'unit'       => 'W',
            'p10'        => array_map(function ($x) { return round($x, 1); }, $p10),
            'p50'        => array_map(function ($x) { return round($x, 1); }, $p50),
            'p90'        => array_map(function ($x) { return round($x, 1); }, $p90),
            'mean'       => array_map(function ($x) { return round($x, 1); }, $p50),
            'kwh'        => round($kwh, 2),
            'neighbors'  => 0,
            'generated'  => time(),
        ];
    }

    private function slotMinutes(): int
    {
        $m = $this->ReadPropertyInteger('PVF_Resolution');
        return in_array($m, [15, 30, 60], true) ? $m : 60;
    }

    private function slots(): int
    {
        return (int)(1440 / $this->slotMinutes());
    }

    private function slotHours(): float
    {
        return $this->slotMinutes() / 60.0;
    }

    /**
     * Ob die stündlichen Modellwerte MITTELWERTE über das Intervall [h, h+1) sind
     * (Open-Meteo: Einstrahlung = Mittel der Stunde, siehe omSlot) oder
     * PUNKTWERTE auf der Stundenmarke (Forecast.Solar: Momentanleistung hh:00;
     * Solcast: zwei Halbstunden-Mittel gruppiert um hh:00, also ebenfalls auf der
     * Marke zentriert).
     */
    private function sourceIsIntervalMean(): bool
    {
        $src = $this->ReadPropertyInteger('PVF_Source');
        return $src !== PVF_SRC_FORECASTSOLAR && $src !== PVF_SRC_SOLCAST;
    }

    /** Kurvenform-Kennung der aktuell erzeugten Prognose (siehe PVF_CURVE_SHAPE_MEANS). */
    private function curveShape(): int
    {
        return $this->sourceIsIntervalMean() ? self::PVF_CURVE_SHAPE_MEANS : 1;
    }

    /**
     * Stündliche Werte (24) auf $slots Slots hochrechnen. Bei 60 min unverändert.
     *
     * $intervalMeans=false (Punktwerte auf der Stundenmarke h:00): lineare
     * Interpolation zwischen den Marken, wie immer.
     *
     * $intervalMeans=true (Mittelwert über [h, h+1)): der Wert gehört zur
     * Stundenmitte h+0,5 — bis Build 114 wurde er auf h:00 gelegt, die Kurve
     * lief der Wahrheit dadurch ca. 30 min voraus (bis ca. 11 % Abweichung in
     * Vormittagsfenstern, Fund EMS/Dietmar 20.09.2026). Jetzt: Interpolation
     * zwischen den Stundenmitten und anschließend je Stunde auf den Stundenmittel-
     * wert normiert, damit die Energie JEDER Stunde exakt erhalten bleibt und
     * eine Stunde mit Mittel 0 (vor Sonnenaufgang/nach Sonnenuntergang) auch in
     * allen ihren Slots 0 bleibt statt Leistung aus der Nachbarstunde zu erben.
     */
    private function resample(array $hourly, int $slots, bool $intervalMeans = false): array
    {
        if ($slots === 24) { return array_values($hourly); }
        $out = [];
        $step = 24.0 / $slots; // Stunden je Slot

        if (!$intervalMeans) {
            for ($s = 0; $s < $slots; $s++) {
                $hf = $s * $step;          // Position in Stunden
                $h0 = (int)floor($hf);
                $h1 = min(23, $h0 + 1);
                $f  = $hf - $h0;
                $out[$s] = $hourly[$h0] * (1.0 - $f) + $hourly[$h1] * $f;
            }
            return $out;
        }

        $k = (int)round($slots / 24); // Slots je Stunde
        for ($s = 0; $s < $slots; $s++) {
            $p  = ($s + 0.5) * $step - 0.5;   // Slotmitte, gemessen ab der Mitte der Stunde 0
            $h0 = (int)floor($p);
            $f  = $p - $h0;
            $a  = $hourly[max(0, min(23, $h0))];
            $b  = $hourly[max(0, min(23, $h0 + 1))];
            $out[$s] = $a * (1.0 - $f) + $b * $f;
        }
        for ($h = 0; $h < 24; $h++) {
            $sum = 0.0;
            for ($j = 0; $j < $k; $j++) { $sum += $out[$h * $k + $j]; }
            $target = (float)$hourly[$h] * $k;   // Summe der Slotwerte = k × Stundenmittel
            for ($j = 0; $j < $k; $j++) {
                $i = $h * $k + $j;
                if ($target <= 0.0)  { $out[$i] = 0.0; }
                elseif ($sum > 0.0)  { $out[$i] *= $target / $sum; }
                else                 { $out[$i] = (float)$hourly[$h]; }
            }
        }
        return $out;
    }

    public function GetStatusText()
    {
        return (string) $this->GetValue('PVF_Status');
    }

    /**
     * Erwartete PV-Erzeugung (kWh) in einem beliebigen Zeitfenster [$fromTs,
     * $toTs) — symmetrisch zu LFC_GetEnergyWindow, eigenständig (keine
     * Kopplung zu LFC; die Netto-Bilanz aus Verbrauch minus Erzeugung bildet
     * der Aufrufer selbst aus beiden Fenster-Funktionen). Deckt bis zu
     * PVF_MAX_OFFSET+1 Tage ab (unser Horizont); 'coverage' (0..1) zeigt an,
     * welcher Anteil des
     * Fensters tatsächlich mit einem ECHTEN Modell abgedeckt ist — anders als
     * bei LFC trägt 'neighbors' bei PVF (physikbasiert, kein k-NN) auch im
     * Erfolgsfall immer 0 und taugt nicht als Signal. Stattdessen wird geprüft,
     * ob buildModel() (API/Netzwerk) tatsächlich ein Modell geliefert hat —
     * bei Fehlschlag bzw. fehlenden Generatoren zählt nichts als abgedeckt,
     * statt "kwh=0, coverage=1.0" vorzutäuschen.
     * Für das EMS per PVF_GetEnergyWindow($id, $fromTs, $toTs) abrufbar.
     */
    public function GetEnergyWindow(int $fromTs, int $toTs): array
    {
        $result = [
            'contractVersion' => PVF_CONTRACT_ENERGYWINDOW,
            'contractType' => 'forecast',
            'kind' => 'pv',
            'from' => $fromTs,
            'to'   => $toTs,
            'kwh'  => 0.0,
            'coverage' => 0.0,
            'licensed' => true,
        ];
        if ($toTs <= $fromTs) { return $result; }
        if (count($this->pvGenerators()) === 0) { return $result; }
        if ($this->licensePaused()) { $result['licensed'] = false; return $result; }

        list($kwh, $coveredSec) = $this->integrateWindow(
            $fromTs, $toTs, $this->slotMinutes(), strtotime('today'),
            function (int $offset) { return $this->GetForecast($offset); }
        );

        $result['kwh'] = round($kwh, 3);
        $result['coverage'] = round($coveredSec / ($toTs - $fromTs), 3);
        return $result;
    }

    /**
     * Energie (kWh) und abgedeckte Sekunden eines Zeitfensters aus den
     * Tagesprofilen. Läuft über die REALE Zeit und ordnet jeden Zeitpunkt seinem
     * WANDUHR-Slot zu (Slot i = i-te Viertelstunde/Halbstunde/Stunde nach
     * Wanduhr, wie in GetForecast). Damit stimmen Zeitumstellungstage: die
     * doppelte Stunde im Oktober (25-h-Tag) zählt zweimal mit dem Slot-Wert,
     * die fehlende Stunde im März (23-h-Tag) gar nicht. Früher wurde
     * "Mitternacht + i * Slotsekunden" gerechnet, das ab 02:00 Wanduhr an diesen
     * zwei Tagen um 1 h versetzt lag (Fund: EMS-Anfrage zur Zeitumstellung,
     * 20.09.2026).
     *
     * $forecastFor(int $offset): array|null liefert die Prognose je Tag-Offset,
     * $todayTs ist die lokale Mitternacht von Offset 0 (Parameter statt time(),
     * damit der Prüfstand beliebige Tage simulieren kann).
     * Rückgabe [kWh, abgedeckteSekunden].
     */
    private function integrateWindow(int $fromTs, int $toTs, int $slotMin, int $todayTs, callable $forecastFor): array
    {
        $kwh = 0.0;
        $coveredSec = 0;
        $cache = [];
        $t = $fromTs;
        while ($t < $toTs) {
            $dayStart = strtotime('today', $t);
            $offset   = (int)round(($dayStart - $todayTs) / 86400);
            $minutes  = (int)date('G', $t) * 60 + (int)date('i', $t);
            $slot     = intdiv($minutes, $slotMin);
            // Nächste Slotgrenze in realer Zeit (Zeitumstellungen sind volle
            // Stunden, Slotgrenzen liegen also weiter auf ganzen Minuten).
            $intoSlot = ($minutes % $slotMin) * 60 + (int)date('s', $t);
            $segEnd   = min($toTs, $t - $intoSlot + $slotMin * 60);
            if ($segEnd <= $t) { $segEnd = min($toTs, $t + 1); }
            if ($offset >= 0 && $offset <= PVF_MAX_OFFSET) {
                if (!array_key_exists($offset, $cache)) { $cache[$offset] = $forecastFor($offset); }
                $fc = $cache[$offset];
                $mean = is_array($fc) ? ($fc['mean'] ?? null) : null;
                if (is_array($mean) && isset($mean[$slot])) {
                    $sec = $segEnd - $t;
                    $kwh += ((float)$mean[$slot]) * ($sec / 3600.0) / 1000.0; // W * h / 1000 = kWh
                    if (($fc['kwh'] ?? 0) > 0) { $coveredSec += $sec; }
                }
            }
            $t = $segEnd;
        }
        return [$kwh, $coveredSec];
    }

    /**
     * Gesamte Modulfläche (m²) über alle Generatoren = Σ Anzahl × Fläche je Modul.
     * Übergabepunkt für andere Module (z.B. InverterHub): PVF_GetModuleArea($id).
     */
    public function GetModuleArea(): float
    {
        return $this->totalModuleArea();
    }

    /**
     * Modulfläche je Generator als Liste [{name, modules, areaPerModule, area}].
     * Übergabepunkt für InverterHub: PVF_GetModuleAreas($id).
     */
    public function GetModuleAreas(): array
    {
        $out = [];
        foreach ($this->pvGenerators() as $g) {
            $out[] = [
                'name'          => $g['name'],
                'modules'       => $g['modules'],
                'lengthMM'      => round($g['modulelength'], 1),
                'widthMM'       => round($g['modulewidth'], 1),
                'areaPerModule' => round($g['modulearea'], 3),
                'area'          => round($g['modules'] * $g['modulearea'], 2),
            ];
        }
        return $out;
    }

    private function totalModuleArea(): float
    {
        $sum = 0.0;
        foreach ($this->pvGenerators() as $g) {
            $sum += $g['modules'] * $g['modulearea'];
        }
        return round($sum, 2);
    }

    /**
     * Außentemperatur-Vorhersage (Tagesmittel, Min, Max in °C) für $offset Tage (0 = heute, bis PVF_MAX_OFFSET).
     * Für Verbraucher, die eine Temperaturprognose brauchen, ohne eine eigene Wetterquelle zu haben (Lastprognose:
     * Wärmepumpe). Quelle immer Open-Meteo (kostenlos, ohne Schlüssel) an den Koordinaten dieser Instanz, unabhängig
     * von der gewählten PV-Quelle; ein einziger kleiner Abruf, 3 Stunden zwischengespeichert, bei Ausfall bis 12 Stunden
     * alter Stand. `mean` = null, wenn keine Vorhersage vorliegt (Aufrufer fällt auf seine eigene Quelle zurück).
     * Vertrag PVF_CONTRACT_TEMPERATURE 1.0: {contractVersion, date, mean, min, max, source, generated}.
     */
    public function GetTemperatureForecast(int $offset): array
    {
        $date = date('Y-m-d', strtotime('today +' . max(0, $offset) . ' days'));
        $out = ['contractVersion' => PVF_CONTRACT_TEMPERATURE, 'date' => $date, 'mean' => null, 'min' => null, 'max' => null,
                'source' => 'open-meteo', 'generated' => 0];
        if ($offset < 0 || $offset > PVF_MAX_OFFSET) { return $out; }
        $cache = $this->temperatureCache();
        if ($cache !== null && isset($cache['days'][$date])) {
            list($mean, $min, $max) = $cache['days'][$date];
            $out['mean'] = $mean; $out['min'] = $min; $out['max'] = $max; $out['generated'] = (int)$cache['ts'];
        }
        return $out;
    }

    /** Zwischengespeicherte Temperaturvorhersage; holt sie bei Bedarf neu (3 h gültig, bei Ausfall bis 12 h alter Stand). */
    private function temperatureCache()
    {
        $lat = $this->ReadPropertyFloat('PVF_Latitude');
        $lon = $this->ReadPropertyFloat('PVF_Longitude');
        $c = json_decode((string)$this->ReadAttributeString('PVF_TempFc'), true);
        $sameSite = is_array($c) && isset($c['ts'], $c['days'])
            && abs((float)($c['lat'] ?? 0) - $lat) < 0.0001 && abs((float)($c['lon'] ?? 0) - $lon) < 0.0001;
        $age = $sameSite ? (time() - (int)$c['ts']) : PHP_INT_MAX;
        if ($sameSite && $age < 3 * 3600) { return $c; }

        $url = sprintf(
            'https://api.open-meteo.com/v1/forecast?latitude=%s&longitude=%s&hourly=temperature_2m'
            . '&forecast_days=%d&timezone=auto&timeformat=unixtime',
            rawurlencode((string)$lat), rawurlencode((string)$lon), PVF_MAX_OFFSET + 1
        );
        $j = $this->httpGetJson($url);
        $times = (is_array($j) && isset($j['hourly']['time'])) ? $j['hourly']['time'] : null;
        $temps = (is_array($j) && isset($j['hourly']['temperature_2m'])) ? $j['hourly']['temperature_2m'] : null;
        if (is_array($times) && is_array($temps)) {
            $byDay = [];
            foreach ($times as $i => $t) {
                if (!isset($temps[$i]) || $temps[$i] === null) { continue; }
                $byDay[date('Y-m-d', (int)$t)][] = (float)$temps[$i];
            }
            $days = [];
            foreach ($byDay as $d => $v) {
                if (count($v) < 20) { continue; } // unvollständiger Tag (Abruf mitten im Tag liefert trotzdem 24 Werte; weniger = Lücke)
                $days[$d] = [round(array_sum($v) / count($v), 2), round(min($v), 1), round(max($v), 1)];
            }
            if (count($days) > 0) {
                $c = ['ts' => time(), 'lat' => $lat, 'lon' => $lon, 'days' => $days];
                $this->WriteAttributeString('PVF_TempFc', json_encode($c));
                return $c;
            }
        }
        // Abruf fehlgeschlagen: alter Stand bis 12 h, sonst nichts.
        return ($sameSite && $age < 12 * 3600) ? $c : null;
    }

    /**
     * Stabile Schnittstelle für andere Module (z.B. InverterHub-Monitor):
     * Performance-Ratio und je Generator die Parameter, mit denen sich aus einer
     * gemessenen Einstrahlung (W/m²) die erwartete Leistung berechnen lässt
     * (P = kWp × E/1000 × PR × Faktor). Aufruf: PVF_GetGenerators($id).
     * Rückgabe: ['pr' => float, 'totalKwp' => float, 'generators' => [
     *   ['name','kwp','tilt','azimuth','factor','area'], … ]].
     */
    public function GetGenerators(): array
    {
        $gens = [];
        $totalKwp = 0.0;
        foreach ($this->pvGenerators() as $g) {
            $gens[] = [
                'name'    => $g['name'],
                'kwp'     => round($g['kwp'], 3),
                'tilt'    => round($g['tilt'], 1),
                'azimuth' => round($g['az'], 1),
                'factor'  => round($g['factor'] > 0 ? $g['factor'] : 1.0, 4),
                'area'    => round($g['modules'] * $g['modulearea'], 2),
            ];
            $totalKwp += $g['kwp'];
        }
        return [
            'contractVersion' => PVF_CONTRACT_GENERATORS,
            'pr'        => round($this->ReadPropertyFloat('PVF_PR'), 4),
            'totalKwp'  => round($totalKwp, 3),
            'acLimitKw' => round(max(0.0, (float)$this->ReadPropertyFloat('PVF_ACLimit')), 3),
            'generators'=> $gens,
        ];
    }

    /**
     * Gespeicherte PV-Prognose (Soll) eines vergangenen Tages ('Y-m-d').
     * Rückgabe [] wenn kein Snapshot vorhanden.
     */
    public function GetSnapshot(string $date)
    {
        if ($this->licensePaused()) { return $this->stampContract($this->pausedForecast((int)(strtotime($date) ?: time()))); }
        $snaps = json_decode((string)$this->ReadAttributeString('PVF_Snapshots'), true);
        if (!is_array($snaps) || !isset($snaps[$date])) { return []; }
        // shape/p50raw sind interne Lernfelder (Prognosegüte) und nicht Teil des Vertrags.
        $snap = $snaps[$date];
        unset($snap['shape'], $snap['p50raw']);
        return $this->stampContract($snap);
    }

    /**
     * Untertägiger Prognose-Stand eines Tages zu einem festen Checkpoint
     * (aktuell '06:00'/'10:00', s. PVF_INTRADAY_CHECKPOINTS) — der
     * Day-Ahead-Stand bleibt GetSnapshot() vorbehalten. Rückgabe [], wenn
     * kein Stand vorhanden (Checkpoint noch nicht erreicht, oder Sammlung
     * lief zu diesem Zeitpunkt noch nicht seit Build 94).
     */
    public function GetIntradaySnapshot(string $date, string $checkpoint)
    {
        if ($this->licensePaused()) { return $this->stampContract($this->pausedForecast((int)(strtotime($date) ?: time()))); }
        $store = json_decode((string)$this->ReadAttributeString('PVF_IntradaySnapshots'), true);
        if (!is_array($store) || !isset($store[$date][$checkpoint])) { return []; }
        $snap = $store[$date][$checkpoint];
        unset($snap['shape']); // interne Kennung, nicht Teil des Vertrags
        return $this->stampContract($snap);
    }

    /**
     * Strukturierte Prognosegüte (Vertrag PVF_CONTRACT_ACCURACY) — Grundlage
     * für EMS' netzdienlichen Baustein B1 (Mittagsspitze, 13.09.2026): ein
     * lesender Abruf, löst KEINEN Wetter-Abruf aus, liefert den Stand der
     * letzten `evaluateAccuracy()`-Auswertung (läuft bei jedem Rebuild).
     *
     * ACHTUNG VORZEICHEN — `bias` und `byDaylightFraction[].factor` zählen
     * in ENTGEGENGESETZTE Richtungen (EMS' ausdrücklicher Wunsch, das hier
     * nebeneinander festzuhalten, damit sich kein Konsument vertut):
     *   - `bias` (%, aus (Soll-Ist)/Ist): POSITIV = Prognose zu HOCH.
     *   - `factor` (Ist/Soll-Median je Bucket): GRÖSSER ALS 1 = Prognose zu
     *     NIEDRIG (Ist übertrifft Soll).
     * Ein optimistischer Bias und ein Bucket-Faktor > 1 sagen also NICHT
     * dasselbe — sie sagen sich sogar tendenziell wörtlich das Gegenteil.
     *
     * `days`/`bias`/`mape` sind `null`, solange noch keine auswertbaren
     * Tage vorliegen (dann auch `days: 0`) — das ist der Fall, den EMS als
     * "zu wenig Daten, beim festen Faktor bleiben" behandeln will.
     * `byDaylightFraction[].factor` ist einzeln `null`, wenn dieser
     * Tagesanteil-Abschnitt (0=Sonnenaufgang…1=Sonnenuntergang) noch keine
     * ausreichende Datenbasis hat (< 20 Werte) — auch dann unabhängig von
     * den anderen Buckets.
     */
    public function GetAccuracy()
    {
        $detail = json_decode((string)$this->ReadAttributeString('PVF_AccuracyDetail'), true);
        if (!is_array($detail)) {
            $detail = [
                'days' => 0, 'excludedSpecialEvent' => 0, 'excludedArchiveFault' => 0,
                'bias' => null, 'mape' => null, 'updated' => 0,
            ];
        }

        $res = json_decode((string)$this->ReadAttributeString('PVF_Residuals'), true);
        // Faktoren aus einer anderen Kurvenform (Übergang Build 115) nicht melden.
        if (is_array($res) && ((int)($res['shape'] ?? 1) !== $this->curveShape() || empty($res['raw']))) { $res = null; }
        $buckets = self::PVF_RESIDUAL_BUCKETS;
        $byDaylightFraction = [];
        for ($b = 0; $b < $buckets; $b++) {
            $factor = null; $n = 0;
            if (is_array($res) && isset($res['q50'][$b])) {
                $factor = $res['q50'][$b] !== null ? (float)$res['q50'][$b] : null;
                $n = (int)($res['n'][$b] ?? 0);
            }
            $byDaylightFraction[] = [
                'from'   => round($b / $buckets, 3),
                'to'     => round(($b + 1) / $buckets, 3),
                'factor' => $factor,
                'n'      => $n,
            ];
        }

        return [
            'contractVersion'      => PVF_CONTRACT_ACCURACY,
            'days'                 => $detail['days'] ?? 0,
            'excludedSpecialEvent' => $detail['excludedSpecialEvent'] ?? 0,
            'excludedArchiveFault' => $detail['excludedArchiveFault'] ?? 0,
            'bias'                 => $detail['bias'] ?? null,
            'mape'                 => $detail['mape'] ?? null,
            'updated'              => $detail['updated'] ?? 0,
            // Vertrag 1.3 (additiv): Anteil der Anlage (kWp), dessen Leistung gemessen wird, gemittelt über die
            // ausgewerteten Tage (1 = alles; null = noch keine Auswertung). Unter 1 vergleicht das Modul die Prognose
            // anteilig (Näherung gleicher Ausbeute je kWp), bias/mape/factor sind darauf bezogen.
            'measuredShare'        => $detail['measuredShare'] ?? null,
            'byDaylightFraction'   => $byDaylightFraction,
            // Übergangs-Marker (additiv, Vertrag 1.1): Kurvenform der aktuellen Prognose (2 = seit
            // Build 115 Stundenmittel auf Stundenmitte; 1 = Stundenbeginn / Punktwert-Quellen), Tage,
            // aus denen byDaylightFraction gelernt wurde, und Tage mit älterer Kurvenform, die dafür
            // (nicht aber für bias/mape) ausgeschlossen sind. Solange slotLevelLegacyDays > 0 oder
            // slotLevelDays < 14, ist byDaylightFraction noch im Einschwingen.
            'curveShape'           => $this->curveShape(),
            'slotLevelDays'        => $detail['slotLevelDays'] ?? 0,
            'slotLevelLegacyDays'  => $detail['slotLevelLegacyDays'] ?? 0,
            // Vertrag 1.2: `factor` ist Ist / ROHE Modellprognose (= die Korrektur, die das Modul anwendet),
            // NICHT Ist / ausgelieferte Prognose. levelCorrectionApplied=true: die ausgelieferte p50
            // enthält diese Faktoren schon — nicht ein zweites Mal anwenden; die Restabweichung der
            // ausgelieferten Prognose steht in bias/mape.
            'factorBasis'          => 'rawModel',
            'levelCorrectionApplied' => ($this->ReadPropertyInteger('PVF_ResidualMode') === 2),
        ];
    }

    /**
     * Prognosegüte: vergleicht je vergangenem Tag (bis 14 zurück) den
     * Day-Ahead-Snapshot (Soll-kWh) mit der gemessenen PV-Erzeugung
     * (Summe der Generator-Leistungsvariablen aus dem Archiv).
     */
    private function evaluateAccuracy()
    {
        $snaps = json_decode((string)$this->ReadAttributeString('PVF_Snapshots'), true);
        if (!is_array($snaps)) { $snaps = []; }

        $gens = [];
        foreach ($this->pvGenerators() as $g) {
            if ($g['powervar'] > 0 && IPS_VariableExists($g['powervar'])) { $gens[] = $g['powervar']; }
        }
        $gens = array_values(array_unique($gens));   // dieselbe Variable in mehreren Zeilen zählt einmal
        if (count($gens) === 0) {
            $this->SetValue('PVF_Accuracy', $this->t('No measured power (PowerVar per generator) configured'));
            return;
        }

        // Teilweise gemessene Anlage: Die Prognose gilt für ALLE Generatoren, gemessen wird nur, was eine
        // Leistungsvariable hat. Ohne Ausgleich wäre die Prognose scheinbar zu hoch (Bias) und die Pegelkorrektur
        // würde die ganze Anlage herunterregeln (Forum Slummi, 29.11.2026). Deshalb wird je Tag das Soll mit dem
        // kWp-Anteil der tatsächlich gemessenen Generatoren multipliziert (Näherung: gleiche Ausbeute je kWp).
        $varKwp = []; $totalKwp = 0.0;
        foreach ($this->pvGenerators() as $g) {
            $kwp = max(0.0, (float)$g['kwp']);
            $totalKwp += $kwp;
            if ($g['powervar'] > 0 && IPS_VariableExists($g['powervar'])) { $varKwp[$g['powervar']] = ($varKwp[$g['powervar']] ?? 0.0) + $kwp; }
        }
        $shareSum = 0.0; $shareDays = 0;

        $slots  = $this->slots();
        $errs   = [];   // Tages-kWh-Fehler (%) → Bias/MAPE
        $bucketRatios = array_fill(0, self::PVF_RESIDUAL_BUCKETS, []); // je Tagesanteil-Bucket, alle Tage (Band)
        $levelRatios  = array_fill(0, self::PVF_RESIDUAL_BUCKETS, []); // nur ruhige Tage (Pegel q50)
        $rDays  = 0;
        $noisyDays = 0; // Wechselwetter-Tage: zählen fürs Band, nicht für den Pegel
        $legacyBucket = array_fill(0, self::PVF_RESIDUAL_BUCKETS, []); // Tage vor der Umstellung → Übergangsband
        $legacyUsed = 0;
        $excluded  = 0; // Tage mit Sondereffekt (EMS_GetSpecialEvents) ausgeschlossen
        $corrupted = 0; // Tage mit Archivstörung (gehaltener Messwert) ausgeschlossen
        $legacyDays = 0; // Tage mit älterer Kurvenform: zählen für Bias/MAPE, nicht für Slot-Residuen
        $snapDays = 0;   // Snapshot-Tage der letzten 14 Tage (für die Erklärung im Leer-Fall)
        $noMeas   = 0;   // davon ohne Messwerte im Archiv (PowerVar nicht archiviert / leer)
        $lowMeas  = 0;   // davon mit gemessener Erzeugung unter 0,5 kWh
        $snowOut  = 0;   // Tage, an denen die Module laut Schneemodell überwiegend bedeckt waren

        $specialEvents = $this->fetchSpecialEvents(14);

        for ($d = 1; $d <= 14; $d++) {
            $ts   = strtotime('today -' . $d . ' days');
            $date = date('Y-m-d', $ts);
            if (!isset($snaps[$date])) { continue; }
            $snapDays++;
            if ($this->dayHasSpecialEvent($specialEvents, $ts, $this->dayEndExclusive($ts) - 1, 'pv')) { $excluded++; continue; }
            if ($this->snowCoveredDay($date)) { $snowOut++; continue; }
            $soll = (float)($snaps[$date]['kwh'] ?? 0);
            if ($soll <= 0) { continue; }

            // Slot-Profil vorab holen (auch für den Archivstörungs-Check
            // gebraucht) — nur bei gleicher Auflösung (Snapshot vs. heute).
            $sp   = $snaps[$date]['p50'] ?? null;
            $prof = (is_array($sp) && count($sp) === $slots) ? $this->measuredProfile($ts, $slots) : null;
            if ($prof !== null && $this->hasNightArtifact($prof, $sp)) { $corrupted++; continue; }

            $ist = 0.0; $any = false; $measuredKwp = 0.0;
            foreach ($gens as $vid) {
                $k = $this->measuredKwh($vid, $ts);
                if ($k !== null) { $ist += $k; $any = true; $measuredKwp += $varKwp[$vid] ?? 0.0; }
            }
            if (!$any) { $noMeas++; continue; }
            if ($ist < 0.5) { $lowMeas++; continue; }
            // Anteil der Anlage, der an diesem Tag gemessen wurde (1 = alles; unbekannte Größe zählt als alles).
            $share = ($totalKwp > 0.0 && $measuredKwp > 0.0) ? min(1.0, $measuredKwp / $totalKwp) : 1.0;
            $scale = ($share < 0.999) ? $share : 1.0;
            $sollPart = $soll * $scale;
            $errs[] = ($sollPart - $ist) / $ist * 100.0;
            $shareSum += $share; $shareDays++;
            $scaleArr = function ($a) use ($scale) { return ($scale === 1.0 || !is_array($a)) ? $a : array_map(function ($v) use ($scale) { return (float)$v * $scale; }, $a); };

            if ($prof === null) { continue; }
            // Slot-Ebene (Residuen/byDaylightFraction) nur aus Snapshots mit der HEUTIGEN Kurvenform
            // UND mit roher Modellkurve (p50raw): ältere Snapshots (Stundenwert auf Stundenbeginn bzw.
            // nur die korrigierte Prognose) würden die Faktoren verfälschen und zählen nur noch für
            // Bias/Fehlerquote (Tagesenergie). Zähler = Übergangs-Marker in GetAccuracy.
            if (!$this->slotLevelEligible($snaps[$date], $slots)) {
                $legacyDays++;
                // Nur fürs Übergangsband: Ist / ausgelieferte Prognose (alte Form), nur das relative Band zählt.
                $ld = $this->daySlotRatios($scaleArr($sp), $prof);
                if ($ld !== null) {
                    foreach ($ld['ratios'] as $b => $vals) { foreach ($vals as $v) { $legacyBucket[$b][] = $v; } }
                    $legacyUsed++;
                }
                continue;
            }
            $day = $this->daySlotRatios($scaleArr($snaps[$date]['p50raw']), $prof);
            if ($day === null) { continue; }
            foreach ($day['ratios'] as $b => $vals) {
                foreach ($vals as $v) {
                    $bucketRatios[$b][] = $v;
                    if ($day['calm']) { $levelRatios[$b][] = $v; }
                }
            }
            if (!$day['calm']) { $noisyDays++; }
            $rDays++;
        }

        $this->storeResiduals($bucketRatios, $levelRatios, $rDays, $noisyDays);
        $this->updateTransitionBand($legacyBucket, $legacyUsed);

        if (count($errs) === 0) {
            // Ausschluss-Zähler auch im Leer-Fall anzeigen — sonst ist nicht
            // erkennbar, ob Snapshots fehlen oder alle Tage ausgeschlossen
            // wurden (genau das verschleierte den Wrapper-Bug, s. fetchSpecialEvents()).
            // Grund nennen (Forum cbeham, 20.10.2026: nach Wochen immer noch "Snapshots sammeln sich", obwohl sie sich sammeln,
            // nur die Messwerte fehlen): ohne Snapshots = es dauert bis morgen; mit Snapshots fehlt die Gegenseite.
            if ($snapDays === 0) {
                $txt = $this->t('No evaluable days yet: there are no snapshots yet (they are created with every recalculation for today and tomorrow and compared with the measurement on the following day)');
            } else {
                $why = [];
                if ($noMeas > 0)  { $why[] = $this->t('%d without measured values in the archive (power variable per generator archived and with values?)', $noMeas); }
                if ($lowMeas > 0) { $why[] = $this->t('%d with measured generation below 0.5 kWh', $lowMeas); }
                $txt = (count($why) > 0)
                    ? $this->t('No evaluable days yet: %d snapshot day(s) present, of which %s', $snapDays, implode(', ', $why))
                    : $this->t('No evaluable days yet: %d snapshot day(s) present', $snapDays);
            }
            if ($excluded > 0) {
                $txt .= ' | ' . $this->t('%d day(s) excluded due to a special effect', $excluded);
            }
            if ($corrupted > 0) {
                $txt .= ' | ' . $this->t('%d day(s) excluded due to an archive fault', $corrupted);
            }
            if ($snowOut > 0) {
                $txt .= ' | ' . $this->t('%d day(s) excluded because of snow on the modules', $snowOut);
            }
            $this->SetValue('PVF_Accuracy', $txt);
            $this->WriteAttributeString('PVF_AccuracyDetail', json_encode([
                'days' => 0, 'excludedSpecialEvent' => $excluded, 'excludedArchiveFault' => $corrupted,
                'bias' => null, 'mape' => null, 'updated' => time(), 'measuredShare' => null,
                'slotLevelDays' => $rDays, 'slotLevelLegacyDays' => $legacyDays, 'slotLevelNoisyDays' => $noisyDays,
            ]));
            return;
        }
        $bias = array_sum($errs) / count($errs);
        $mape = array_sum(array_map('abs', $errs)) / count($errs);
        $avgShare = ($shareDays > 0) ? $shareSum / $shareDays : 1.0;
        $this->SetValue('PVF_ErrorMAPE', round($mape, 1));
        $this->WriteAttributeString('PVF_AccuracyDetail', json_encode([
            'days' => count($errs), 'excludedSpecialEvent' => $excluded, 'excludedArchiveFault' => $corrupted,
            'bias' => round($bias, 2), 'mape' => round($mape, 2), 'updated' => time(), 'measuredShare' => round($avgShare, 3),
            'slotLevelDays' => $rDays, 'slotLevelLegacyDays' => $legacyDays, 'slotLevelNoisyDays' => $noisyDays,
        ]));
        $txt = $this->t('%d days: bias %+.1f %% · |Ø error| %.1f %%', count($errs), $bias, $mape);
        $res = json_decode((string)$this->ReadAttributeString('PVF_Residuals'), true);
        if (is_array($res) && isset($res['q50']) && is_array($res['q50'])) {
            $q50vals = array_filter($res['q50'], function ($v) { return $v !== null; });
            if (count($q50vals) > 0) {
                $txt .= ' | ' . $this->t('time-of-day residuals ×%.2f…×%.2f (%d days)',
                    min($q50vals), max($q50vals), $res['days']);
            }
        }
        if ($excluded > 0) {
            $txt .= ' | ' . $this->t('%d day(s) excluded due to a special effect', $excluded);
        }
        if ($corrupted > 0) {
            $txt .= ' | ' . $this->t('%d day(s) excluded due to an archive fault', $corrupted);
        }
        if ($snowOut > 0) {
            $txt .= ' | ' . $this->t('%d day(s) excluded because of snow on the modules', $snowOut);
        }
        if ($noisyDays > 0) {
            $txt .= ' | ' . $this->t('%d changeable-weather day(s) do not count for the level', $noisyDays);
        }
        if ($avgShare < 0.999) {
            $txt .= ' | ' . $this->t('ℹ️ only %d %% of the plant (by kWp) has a measured power: the forecast is compared proportionally (approximation)', (int)round($avgShare * 100));
        }
        if ($this->specialEventsVersionMismatch !== null) {
            $txt .= ' | ' . $this->t('⚠️ EMS contract %s not supported (major %d expected) — special-effect exclusion inactive, check for a module update',
                $this->specialEventsVersionMismatch, self::EMS_EVENTS_MAJOR);
        }
        $hint = $this->learningHint($bias, count($errs));
        if ($hint !== '') { $txt .= ' | ' . $hint; }
        $this->SetValue('PVF_Accuracy', $txt);
        $this->log(PVF_LOG_BASIC, $this->t('Forecast accuracy (%d days): bias %+.1f %%, MAPE %.1f %%', count($errs), $bias, $mape));
    }

    /**
     * Erster/letzter Slot-Index mit Soll ≥ Schwelle ("Tageslicht" laut
     * Modell). Null, wenn kein Slot die Schwelle erreicht (z.B. bei einem
     * Datenfehler, der $maxS<=0 nicht schon vorher abgefangen hat).
     */
    private function daylightBounds(array $sp, float $floor): ?array
    {
        $n = count($sp);
        $start = null; $end = null;
        for ($i = 0; $i < $n; $i++) {
            if ((float)$sp[$i] >= $floor) {
                if ($start === null) { $start = $i; }
                $end = $i;
            }
        }
        return ($start === null) ? null : [$start, $end];
    }

    /**
     * Position eines Slots innerhalb der Tageslicht-Spanne, 0 (Sonnenaufgang)
     * … 1 (Sonnenuntergang). Bewusst auf dieser Achse statt der Uhrzeit,
     * s. PVF_RESIDUAL_BUCKETS.
     */
    private function daylightFraction(int $i, int $start, int $end): float
    {
        if ($end <= $start) { return 0.0; }
        return max(0.0, min(1.0, ($i - $start) / ($end - $start)));
    }

    /** Tagesanteil (0..1) auf einen Bucket-Index abbilden. */
    private function residualBucket(float $frac): int
    {
        $b = (int)floor($frac * self::PVF_RESIDUAL_BUCKETS);
        return max(0, min(self::PVF_RESIDUAL_BUCKETS - 1, $b));
    }

    /**
     * Darf dieser Snapshot in die Slot-Ebene (Residuen, byDaylightFraction) einfließen?
     * Nur mit heutiger Kurvenform UND roher Modellkurve (p50raw) in passender Auflösung.
     */
    private function slotLevelEligible(array $snap, int $slots): bool
    {
        return (int)($snap['shape'] ?? 1) === $this->curveShape()
            && isset($snap['p50raw']) && is_array($snap['p50raw']) && count($snap['p50raw']) === $slots;
    }

    /**
     * Slot-Verhältnisse Ist/ROH-Prognose eines Tages je Tagesanteil-Bucket. Gelernt wird bewusst
     * gegen die rohe Modellprognose (nicht gegen die ausgelieferte, bereits korrigierte): nur so
     * konvergiert der Pegel gegen den vollen Ausgleich statt gegen die Wurzel des Fehlers.
     * 'calm' = false bei Wechselwetter (Interquartilsverhältnis p75/p25 der Slot-Verhältnisse über
     * PVF_RESIDUAL_MAX_DAY_SPREAD): solche Tage sagen nichts über einen systematischen Pegelfehler.
     * Rückgabe null, wenn nichts auswertbar ist.
     */
    private function daySlotRatios(array $rawSp, array $prof): ?array
    {
        $maxS = (count($rawSp) > 0) ? max($rawSp) : 0.0;
        if ($maxS <= 0) { return null; }
        // Schwelle blendet Nacht/Dämmerung aus — dort ist Soll≈0 und das
        // Verhältnis Ist/Soll wäre bedeutungslos bzw. explodiert.
        $floor  = max(10.0, 0.02 * $maxS);
        $bounds = $this->daylightBounds($rawSp, $floor);
        if ($bounds === null) { return null; }
        [$dStart, $dEnd] = $bounds;
        $ratios = array_fill(0, self::PVF_RESIDUAL_BUCKETS, []);
        $all = [];
        for ($i = $dStart; $i <= $dEnd; $i++) {
            $s = (float)$rawSp[$i];
            if ($s < $floor) { continue; }
            $r = ((float)$prof[$i]) / $s;
            $ratios[$this->residualBucket($this->daylightFraction($i, $dStart, $dEnd))][] = $r;
            $all[] = $r;
        }
        if (count($all) === 0) { return null; }
        $calm = true;
        if (count($all) >= 8) {
            sort($all);
            $q25 = $this->percentileOf($all, 0.25); $q75 = $this->percentileOf($all, 0.75);
            $calm = ($q25 <= 0.0) ? false : (($q75 / $q25) <= self::PVF_RESIDUAL_MAX_DAY_SPREAD);
        }
        return ['ratios' => $ratios, 'calm' => $calm];
    }

    /**
     * Empirische Quantile der Prognosefehler (Ist/ROH-Soll je Slot) ablegen —
     * je Tagesanteil-Bucket getrennt (Tagesgang-Profil, s. PVF_RESIDUAL_BUCKETS),
     * damit sich morgens/abends unterschiedliche Fehler nicht gegenseitig
     * weg mitteln. Ein Bucket ohne ausreichende Datenbasis bleibt null
     * (Passthrough, keine Korrektur) statt aus zu wenigen Werten zu raten.
     * q10/q90 (Band) aus allen Tagen, q50 (Pegel) aus den ruhigen Tagen, sofern
     * dort genug Werte vorliegen, sonst aus allen; q50 zusätzlich auf
     * PVF_LEVEL_MIN…MAX begrenzt.
     */
    private function storeResiduals(array $bucketRatios, array $levelRatios, int $days, int $noisyDays = 0)
    {
        $total = 0;
        foreach ($bucketRatios as $arr) { $total += count($arr); }
        if ($days < 3 || $total < 50) {
            $this->WriteAttributeString('PVF_Residuals', '');
            return;
        }
        $q10 = []; $q50 = []; $q90 = []; $n = [];
        for ($b = 0; $b < self::PVF_RESIDUAL_BUCKETS; $b++) {
            $arr = $bucketRatios[$b] ?? [];
            $n[$b] = count($arr);
            if ($n[$b] < self::PVF_RESIDUAL_MIN_PER_BUCKET) {
                $q10[$b] = null; $q50[$b] = null; $q90[$b] = null;
                continue;
            }
            sort($arr);
            $lvl = $levelRatios[$b] ?? [];
            if (count($lvl) >= self::PVF_RESIDUAL_MIN_PER_BUCKET) { sort($lvl); } else { $lvl = $arr; }
            $q10[$b] = round($this->clampFactor($this->percentileOf($arr, 0.10)), 3);
            $q50[$b] = round(max(self::PVF_LEVEL_MIN, min(self::PVF_LEVEL_MAX, $this->percentileOf($lvl, 0.50))), 3);
            $q90[$b] = round($this->clampFactor($this->percentileOf($arr, 0.90)), 3);
        }
        $this->WriteAttributeString('PVF_Residuals', json_encode([
            'buckets' => self::PVF_RESIDUAL_BUCKETS, 'q10' => $q10, 'q50' => $q50, 'q90' => $q90, 'n' => $n,
            'days' => $days, 'noisyDays' => $noisyDays, 'samples' => $total, 'updated' => time(),
            'shape' => $this->curveShape(), 'raw' => true, // 'raw' = gegen die ROHE Prognose gelernt (ab Build 116)
        ]));
    }

    /** Perzentil aus einer aufsteigend sortierten Liste. */
    private function percentileOf(array $sorted, float $p): float
    {
        $n = count($sorted);
        if ($n === 0) { return 1.0; }
        $idx = (int)floor($p * ($n - 1));
        return (float)$sorted[max(0, min($n - 1, $idx))];
    }

    /** Korrekturfaktoren in einen plausiblen Bereich zwingen. */
    private function clampFactor(float $f): float
    {
        return max(0.3, min(3.0, $f));
    }

    /**
     * Band (und optional Pegel) aus den gemessenen Prognosefehlern — je
     * Tagesanteil-Bucket ein eigener Faktor (Tagesgang-Profil), auf die
     * Tageslicht-Spanne DIESER Prognose abgebildet (eigener Sonnenaufgang/
     * -untergang je Tag/Jahreszeit). Besonders relevant bei Open-Meteo/
     * Forecast.Solar, die p10=p50=p90 liefern — dort entsteht so überhaupt
     * erst ein Unsicherheitsband. Slots ohne Bucket-Datenbasis bleiben
     * unverändert (Passthrough).
     */
    private function applyResiduals(array $p10, array $p50, array $p90): array
    {
        $mode = $this->ReadPropertyInteger('PVF_ResidualMode');
        if ($mode === 0) { return [$p10, $p50, $p90]; }

        $r = json_decode((string)$this->ReadAttributeString('PVF_Residuals'), true);
        // Residuen aus einer anderen Kurvenform (vor Build 115: Stundenwert auf Stundenbeginn) oder ohne
        // 'raw' (gegen die bereits KORRIGIERTE Prognose gelernt, Fehler bis Build 115) passen nicht zur
        // heutigen Rohkurve — nicht anwenden. Statt komplett ohne Korrektur zu liefern (p10 = p50 = p90),
        // bleibt in dieser Übergangsphase das relative Band aus den Tagen davor erhalten, mit Pegel 1,0.
        if (!$this->residualsUsable($r)) {
            return $this->applyTransitionBand($p10, $p50, $p90);
        }
        $q10arr = $r['q10']; $q50arr = $r['q50']; $q90arr = $r['q90'];

        $maxS = (count($p50) > 0) ? max($p50) : 0.0;
        if ($maxS <= 0) { return [$p10, $p50, $p90]; }
        $floor  = max(10.0, 0.02 * $maxS);
        $bounds = $this->daylightBounds($p50, $floor);
        if ($bounds === null) { return [$p10, $p50, $p90]; }
        [$dStart, $dEnd] = $bounds;

        $nP10 = $p10; $nP50 = $p50; $nP90 = $p90;
        foreach ($p50 as $i => $v) {
            if ($i < $dStart || $i > $dEnd) { continue; }
            $b = $this->residualBucket($this->daylightFraction($i, $dStart, $dEnd));
            $q10 = $q10arr[$b] ?? null; $q50 = $q50arr[$b] ?? null; $q90 = $q90arr[$b] ?? null;
            if ($q10 === null || $q50 === null || $q90 === null || (float)$q50 <= 0) { continue; }
            $q10 = (float)$q10; $q50 = (float)$q50; $q90 = (float)$q90;

            if ($mode === 1) {
                $lo = min(1.0, $q10 / $q50); $hi = max(1.0, $q90 / $q50);
                $nP10[$i] = $v * $lo; $nP90[$i] = $v * $hi;
                continue;
            }
            $nP50[$i] = $v * $q50;
            // q50 ist auf 0,5..2,0 begrenzt, q10/q90 auf 0,3..3,0 — ohne Nachziehen könnte P10 über p50
            // (oder P90 darunter) liegen; Reihenfolge P10 <= p50 <= P90 ist Vertragsannahme der Konsumenten.
            $nP10[$i] = min($v * $q10, $nP50[$i]);
            $nP90[$i] = max($v * $q90, $nP50[$i]);
        }
        return [$nP10, $nP50, $nP90];
    }

    /**
     * Plausibilitätsdeckel: kein Slot (p10/p50/p90) über installierter Modulleistung x 1000 W x
     * PVF_PEAK_CAP_FACTOR. Fund 20.09.2026: Das relative Band (p90 = ca. 3 x p50) ergab mittags 16,6 kW bei
     * 9,18 kWp — physikalisch unmöglich. Gilt für alle Quellen (auch Solcast mit eigenem Band); Cap je Wert
     * (min) erhält die Reihenfolge P10 <= p50 <= P90. Ohne konfigurierte kWp kein Deckel.
     */
    private function applyPeakCap(array $p10, array $p50, array $p90): array
    {
        $kwp = 0.0;
        foreach ($this->pvGenerators() as $g) { $kwp += max(0.0, (float)$g['kwp']); }
        if ($kwp <= 0.0) { return [$p10, $p50, $p90]; }
        $cap = $kwp * 1000.0 * self::PVF_PEAK_CAP_FACTOR;
        $lim = $this->acLimitW();
        if ($lim > 0.0) { $cap = min($cap, $lim); }   // nach der Pegel-/Bandkorrektur nicht über die AC-Grenze
        $c = function (array $a) use ($cap) { foreach ($a as $i => $v) { if ($v > $cap) { $a[$i] = $cap; } } return $a; };
        return [$c($p10), $c($p50), $c($p90)];
    }

    /** Sind die gespeicherten Residuen zur heutigen Rohkurve passend (Struktur, Kurvenform, 'raw')? */
    private function residualsUsable($r): bool
    {
        return is_array($r) && isset($r['q10'], $r['q50'], $r['q90']) && is_array($r['q10'])
            && (int)($r['shape'] ?? 1) === $this->curveShape() && !empty($r['raw']);
    }

    /**
     * Übergangsphase (Residuen lernen neu): nur das RELATIVE Band anwenden (P10 = p50·lo, P90 = p50·hi,
     * lo ≤ 1 ≤ hi), p50 bleibt die Rohkurve. Fund (EMS, 20.09.2026): ohne das lieferte PVF ca. 5-7 Tage
     * p10 = p50 = p90, für die konservative Planung (B1) also kein Band.
     */
    private function applyTransitionBand(array $p10, array $p50, array $p90): array
    {
        $band = json_decode((string)$this->ReadAttributeString('PVF_TransitionBand'), true);
        if (!is_array($band) || !isset($band['lo'], $band['hi']) || !is_array($band['lo'])) {
            return [$p10, $p50, $p90];
        }
        $maxS = (count($p50) > 0) ? max($p50) : 0.0;
        if ($maxS <= 0) { return [$p10, $p50, $p90]; }
        $bounds = $this->daylightBounds($p50, max(10.0, 0.02 * $maxS));
        if ($bounds === null) { return [$p10, $p50, $p90]; }
        [$dStart, $dEnd] = $bounds;
        $nP10 = $p10; $nP90 = $p90;
        foreach ($p50 as $i => $v) {
            if ($i < $dStart || $i > $dEnd) { continue; }
            $b  = $this->residualBucket($this->daylightFraction($i, $dStart, $dEnd));
            $lo = $band['lo'][$b] ?? null; $hi = $band['hi'][$b] ?? null;
            if ($lo === null || $hi === null) { continue; }
            // Quellen mit eigenem Band (Solcast: echtes P10/P90) behalten es.
            if ($p10[$i] != $v || $p90[$i] != $v) { continue; }
            $nP10[$i] = $v * min(1.0, (float)$lo);   // Reihenfolge P10 <= p50 <= P90 garantiert
            $nP90[$i] = $v * max(1.0, (float)$hi);
        }
        return [$nP10, $p50, $nP90];
    }

    /**
     * Relatives Band je Bucket aus Slot-Verhältnissen (Ist / ausgelieferte Prognose der Tage vor der
     * Umstellung). Nur das Verhältnis der Quantile zum Median zählt (lo = q10/q50 ≤ 1, hi = q90/q50 ≥ 1),
     * der ungeeignete alte Pegel fällt heraus. Bucket ohne genug Werte bleibt null; null ohne Datenbasis.
     */
    private function transitionBand(array $bucketRatios, int $days): ?array
    {
        $total = 0;
        foreach ($bucketRatios as $arr) { $total += count($arr); }
        if ($days < 3 || $total < 50) { return null; }
        $lo = []; $hi = []; $any = false;
        for ($b = 0; $b < self::PVF_RESIDUAL_BUCKETS; $b++) {
            $arr = $bucketRatios[$b] ?? [];
            if (count($arr) < self::PVF_RESIDUAL_MIN_PER_BUCKET) { $lo[$b] = null; $hi[$b] = null; continue; }
            sort($arr);
            $q50 = $this->percentileOf($arr, 0.50);
            if ($q50 <= 0.0) { $lo[$b] = null; $hi[$b] = null; continue; }
            $lo[$b] = round(min(1.0, $this->clampFactor($this->percentileOf($arr, 0.10) / $q50)), 3);
            $hi[$b] = round(max(1.0, $this->clampFactor($this->percentileOf($arr, 0.90) / $q50)), 3);
            $any = true;
        }
        return $any ? ['lo' => $lo, 'hi' => $hi, 'days' => $days, 'samples' => $total, 'updated' => time()] : null;
    }

    /**
     * Übergangsband pflegen: sobald brauchbare (neu gelernte) Residuen vorliegen, wird es geleert; solange
     * nicht, wird es aus den Vor-Umstellungs-Tagen berechnet und aufgehoben (bleibt bei zu wenig Daten
     * stehen statt gelöscht zu werden).
     */
    private function updateTransitionBand(array $legacyBucketRatios, int $legacyDays)
    {
        $res = json_decode((string)$this->ReadAttributeString('PVF_Residuals'), true);
        if ($this->residualsUsable($res)) {
            $this->WriteAttributeString('PVF_TransitionBand', '');
            return;
        }
        $band = $this->transitionBand($legacyBucketRatios, $legacyDays);
        if ($band !== null) {
            $this->WriteAttributeString('PVF_TransitionBand', json_encode($band));
        }
    }

    /**
     * Speichert je Tag genau einen Prognose-Snapshot (Soll): heute + morgen,
     * jeweils nur wenn für das Datum noch keiner existiert → jeder Tag behält
     * den frühesten (Day-Ahead-)Stand. Auf die letzten 14 Tage begrenzt.
     */
    private function saveSnapshot(array $fcs)
    {
        $snaps = json_decode((string)$this->ReadAttributeString('PVF_Snapshots'), true);
        if (!is_array($snaps)) { $snaps = []; }

        foreach ([0, 1] as $offset) {
            if (!isset($fcs[$offset])) { continue; }
            $fc   = $fcs[$offset];
            $date = date('Y-m-d', strtotime('today +' . $offset . ' days'));
            if (isset($snaps[$date])) { continue; }
            if (array_sum($fc['p50'] ?? []) <= 0) { continue; }
            $snaps[$date] = [
                'slots'      => $fc['slots'],
                'resolution' => $fc['resolution'],
                'p50'        => $fc['p50'],
                'kwh'        => $fc['kwh'],
                'shape'      => $this->curveShape(),
            ];
            if (isset($this->lastRawP50[$offset]) && count($this->lastRawP50[$offset]) === count($fc['p50'])) {
                $snaps[$date]['p50raw'] = array_map(function ($x) { return round($x, 1); }, $this->lastRawP50[$offset]);
            }
        }

        krsort($snaps);
        $snaps = array_slice($snaps, 0, 14, true);
        $this->WriteAttributeString('PVF_Snapshots', json_encode($snaps));
    }

    /**
     * Speichert für JEDEN Checkpoint aus PVF_INTRADAY_CHECKPOINTS, der
     * heute bereits erreicht und noch nicht erfasst ist, den aktuellen
     * "heute"-Prognosestand (offset 0) — unabhängig vom Day-Ahead-Snapshot
     * in PVF_Snapshots, der unberührt bleibt. Läuft der Rebuild-Intervall
     * gröber als der Checkpoint-Abstand, können mehrere Checkpoints in
     * einem Aufruf mit demselben (dann bereits etwas späteren) Stand
     * gefüllt werden — informativer Bestwert statt gar keiner Erfassung,
     * kein Fehler. Auf die letzten 14 Tage begrenzt, analog saveSnapshot().
     */
    private function saveIntradaySnapshot(array $fcs)
    {
        if (!isset($fcs[0])) { return; }
        $fc = $fcs[0];
        if (array_sum($fc['p50'] ?? []) <= 0) { return; }

        $date = date('Y-m-d');
        $now  = date('H:i');

        $store = json_decode((string)$this->ReadAttributeString('PVF_IntradaySnapshots'), true);
        if (!is_array($store)) { $store = []; }
        if (!isset($store[$date])) { $store[$date] = []; }

        $changed = false;
        foreach (self::PVF_INTRADAY_CHECKPOINTS as $cp) {
            if ($now < $cp || isset($store[$date][$cp])) { continue; }
            $store[$date][$cp] = [
                'slots'      => $fc['slots'],
                'resolution' => $fc['resolution'],
                'p50'        => $fc['p50'],
                'kwh'        => $fc['kwh'],
                'shape'      => $this->curveShape(),
            ];
            $changed = true;
        }
        if (!$changed) { return; }

        krsort($store);
        $store = array_slice($store, 0, 14, true);
        $this->WriteAttributeString('PVF_IntradaySnapshots', json_encode($store));
    }

    // ----------------------------------------------------------------
    //  Modellaufbau (Summe der Generatoren)
    // ----------------------------------------------------------------

    /**
     * Baut das Tagesmodell für heute bis Tag PVF_MAX_OFFSET:
     * [offset => [hour => ['p10','p50','p90']]] in W, Summe aller Generatoren.
     * Rückgabe null, wenn keine Quelle Daten liefert.
     */
    private function buildModel()
    {
        $gens = $this->pvGenerators();
        if (count($gens) === 0) { return null; }
        $src = $this->ReadPropertyInteger('PVF_Source');

        $model = [];
        for ($o = 0; $o <= PVF_MAX_OFFSET; $o++) {
            $model[$o] = [];
            for ($h = 0; $h < 24; $h++) { $model[$o][$h] = ['p10' => 0.0, 'p50' => 0.0, 'p90' => 0.0]; }
        }

        $gotAny = false;
        $failed = 0;
        $this->solcastIssues = [];
        foreach ($gens as $g) {
            switch ($src) {
                case PVF_SRC_FORECASTSOLAR: $perDay = $this->fetchForecastSolar($g); break;
                case PVF_SRC_SOLCAST:       $perDay = $this->fetchSolcast($g);       break;
                case PVF_SRC_OPENMETEO:
                default:                    $perDay = $this->fetchOpenMeteo($g);     break;
            }
            if ($perDay === null) {
                // Solcast ohne API-Schlüssel/Resource-ID = nicht konfiguriert, kein Ausfall.
                $unconfigured = ($src === PVF_SRC_SOLCAST && (trim($g['solcast']) === '' || $this->solcastKey() === ''));
                if (!$unconfigured) { $failed++; }
                continue;
            }

            $factor = $this->generatorFactor($g, $src);
            for ($o = 0; $o <= PVF_MAX_OFFSET; $o++) {
                if (!isset($perDay[$o])) { continue; }
                for ($h = 0; $h < 24; $h++) {
                    $cell = $perDay[$o][$h];
                    $model[$o][$h]['p10'] += $cell['p10'] * $factor;
                    $model[$o][$h]['p50'] += $cell['p50'] * $factor;
                    $model[$o][$h]['p90'] += $cell['p90'] * $factor;
                }
            }
            $gotAny = true;
        }

        // Alles oder nichts: Klappt der Abruf nur für einen Teil der Generatoren
        // (typisch bei wackligem Netz — jeder Generator ist ein eigener Abruf),
        // wäre die Summe stillschweigend zu niedrig, bei 3 Generatoren z. B. nur
        // ein Fünftel der Anlage (Fund: EMS, 19.09.2026, Spitze 1,2 statt 6,6 kW
        // bei klarem Himmel). Lieber verwerfen — Rebuild()/GetForecast() greifen
        // dann auf die zuletzt gültige, gespeicherte Prognose zurück.
        if ($failed > 0) {
            $this->log(PVF_LOG_BASIC, $this->t(
                'Forecast discarded: call failed for %d of %d generators — a partial sum would be silently too low',
                $failed, count($gens)
            ));
            return null;
        }

        // AC-Begrenzung: die Summe aller Generatoren kann nicht mehr leisten als Wechselrichter bzw. Netzanschluss (je
        // Stunde als Mittelwert; echtes Klippen innerhalb der Stunde bleibt unberücksichtigt, die Abweichung ist klein).
        $lim = $this->acLimitW();
        if ($gotAny && $lim > 0.0) {
            for ($o = 0; $o <= PVF_MAX_OFFSET; $o++) {
                for ($h = 0; $h < 24; $h++) {
                    foreach (['p10', 'p50', 'p90'] as $k) {
                        if ($model[$o][$h][$k] > $lim) { $model[$o][$h][$k] = $lim; }
                    }
                }
            }
        }

        return $gotAny ? $model : null;
    }

    /** Anteil eines Generators an der AC-Grenze (nach kWp), W; 0 ohne Grenze oder ohne kWp. */
    private function generatorAcShareW(array $g): float
    {
        $lim = $this->acLimitW();
        if ($lim <= 0.0) { return 0.0; }
        $sum = 0.0;
        foreach ($this->pvGenerators() as $x) { $sum += max(0.0, (float)$x['kwp']); }
        return ($sum > 0.0 && $g['kwp'] > 0.0) ? $lim * (float)$g['kwp'] / $sum : 0.0;
    }

    /** AC-Begrenzung der Anlage in W (0 = keine Begrenzung). */
    private function acLimitW(): float
    {
        $kw = $this->ReadPropertyFloat('PVF_ACLimit');
        return (is_finite($kw) && $kw > 0.0) ? $kw * 1000.0 : 0.0;
    }

    private function pvGenerators(): array
    {
        $out  = [];
        $list = json_decode((string)$this->ReadPropertyString('PVGenerators'), true);
        if (is_array($list)) {
            foreach ($list as $row) {
                $out[] = [
                    'name'     => (string)($row['Name'] ?? ''),
                    'tilt'     => (float)($row['Tilt'] ?? 30),
                    'az'       => (float)($row['Azimuth'] ?? 0),
                    'kwp'      => (float)($row['kWp'] ?? 0),
                    'powervar' => (int)($row['PowerVar'] ?? 0),
                    'solcast'  => (string)($row['SolcastId'] ?? ''),
                    'factor'   => (float)($row['Factor'] ?? 1.0),
                    // Selbstkalibrierung je Generator (fehlt = an → rückwärtskompatibel).
                    'calibrate'=> (bool)($row['Calibrate'] ?? true),
                    // Vorzeichen der gemessenen Leistung umkehren (fehlt = aus → rückwärtskompatibel): manche
                    // Wechselrichter/Zähler zählen die Erzeugung negativ (Forum power1625, 19.10.2026).
                    'invert'   => (bool)($row['Invert'] ?? false),
                    // Modul-Metadaten (nur für externe Nutzung, z.B. InverterHub).
                    // Fläche je Modul aus Länge × Breite (mm → m²); Fallback: früher
                    // direkt eingetragene Fläche (ModuleArea, ältere Beta-Konfig).
                    'modules'    => (int)($row['Modules'] ?? 0),
                    'modulelength'=> (float)($row['ModuleLength'] ?? 0),
                    'modulewidth' => (float)($row['ModuleWidth'] ?? 0),
                    'modulearea'  => $this->moduleAreaM2($row),
                ];
            }
        }
        return $out;
    }

    /** Fläche eines Moduls in m² aus Länge × Breite (mm); Fallback ModuleArea (m²). */
    private function moduleAreaM2(array $row): float
    {
        $len = (float)($row['ModuleLength'] ?? 0);
        $wid = (float)($row['ModuleWidth'] ?? 0);
        if ($len > 0 && $wid > 0) {
            return ($len * $wid) / 1000000.0;
        }
        return (float)($row['ModuleArea'] ?? 0); // ältere Beta-Konfig
    }

    /** Wirksamer Korrekturfaktor: manuell × (optional) Selbstkalibrierung. */
    private function generatorFactor(array $g, int $src): float
    {
        $f = ($g['factor'] > 0) ? $g['factor'] : 1.0;
        // Kalibrierung nur wenn Master-Schalter AN und für diesen Generator aktiviert.
        // Abgeregelte Generatoren (z.B. DC-MPPT mit Strom-/Spannungslimit) hier abschalten
        // → sie liefern das reine Wetter-Potenzial statt der gedrosselten Messung.
        if ($src === PVF_SRC_OPENMETEO && $this->ReadPropertyBoolean('PVF_Calibrate')
            && $g['calibrate'] && $g['powervar'] > 0) {
            $cal = $this->calibrationOrCached($g, $this->calibrate($g));
            if ($cal !== null) { $f *= $cal; }
        }
        return $f;
    }

    /**
     * Hinweise für die Status-Zeile: Ersatzwerte im aktuellen Rebuild (Kalibrierfaktor aus dem Cache) und
     * die Lernphase (Übergangsband aktiv). Leer, wenn alles normal ist.
     */
    /**
     * Hinweis auf die Lernkorrektur, wenn die Prognose deutlich daneben liegt und nichts davon gelernt wird
     * (Forum lungo, 08.11.2026: Bias +73 % bei ausgeschalteter Selbstkalibrierung und Pegelkorrektur — beides ist
     * standardmäßig aus). Leer, wenn zu wenige Tage vorliegen, die Abweichung klein ist oder die Korrektur schon läuft.
     * Die Selbstkalibrierung wirkt nur mit Open-Meteo; bei anderen Quellen bleibt allein die Pegelkorrektur.
     */
    private function learningHint(float $bias, int $days): string
    {
        if ($days < 7 || abs($bias) < 30.0) { return ''; }
        $calibActive = ($this->ReadPropertyInteger('PVF_Source') === PVF_SRC_OPENMETEO) && $this->ReadPropertyBoolean('PVF_Calibrate');
        $levelActive = ($this->ReadPropertyInteger('PVF_ResidualMode') === 2);
        $needCalib = !$calibActive && $this->ReadPropertyInteger('PVF_Source') === PVF_SRC_OPENMETEO;
        $needLevel = !$levelActive;
        if (!$needCalib && !$needLevel) { return ''; }
        $pct = (int)round(abs($bias));
        $dir = $bias > 0 ? $this->t('higher') : $this->t('lower');
        if ($needCalib && $needLevel) {
            return $this->t('💡 The forecast is on average %d %% %s than measured. It does not learn from this yet: in the form, switch on the self-calibration and set the uncertainty band to “Forecast errors: band + level”.', $pct, $dir);
        }
        return $needCalib
            ? $this->t('💡 The forecast is on average %d %% %s than measured. It does not learn from this yet: in the form, switch on the self-calibration.', $pct, $dir)
            : $this->t('💡 The forecast is on average %d %% %s than measured. It does not learn from this yet: in the form, set the uncertainty band to “Forecast errors: band + level”.', $pct, $dir);
    }

    /**
     * Ursachen der Solcast-Abrufprobleme dieses Rebuilds als lesbarer Text (leer ohne Probleme). Ersetzt für die
     * Quelle Solcast die pauschale Meldung "API/Netzwerk?": Schlüssel fehlt/abgelehnt, Resource-ID fehlt/unbekannt,
     * Tageskontingent, sonstiger HTTP-Fehler, keine Verbindung. Je Ursache und Generator höchstens einmal.
     */
    private function solcastIssueText(): string
    {
        $parts = []; $seen = [];
        foreach ($this->solcastIssues as $i) {
            $gen = ($i['gen'] !== '') ? $this->t('“%s”', $i['gen']) : $this->t('a generator');
            switch ($i['kind']) {
                case 'nokey':
                    $t = $this->t('⛔ Solcast: no API key stored'); $k = 'nokey'; break;
                case 'norid':
                    $t = $this->t('⛔ Solcast: no resource ID is entered for %s (“Solcast ID” column of the generator list; help: button “Where do I find the Solcast ID?”)', $gen); $k = 'norid' . $i['gen']; break;
                case 'auth':
                    $t = $this->t('⛔ Solcast: key rejected (HTTP %s) – please check the API key', $i['http']); $k = 'auth'; break;
                case 'notfound':
                    $t = $this->t('⛔ Solcast: resource ID “%s” for %s not found (HTTP 404) – please check the Solcast ID', $i['rid'], $gen); $k = 'nf' . $i['rid']; break;
                case 'quota':
                    $t = $this->t('⚠️ Solcast: daily quota used up (HTTP 429), next attempt in 2 hours'); $k = 'quota'; break;
                case 'network':
                    $t = $this->t('⚠️ Solcast: no connection (network, DNS or timeout)'); $k = 'net'; break;
                case 'budget':
                    $t = $this->t('ℹ️ Solcast: daily budget of calls reached, no further call until tomorrow'); $k = 'budget'; break;
                default:
                    $t = $this->t('⚠️ Solcast: call for %s failed (HTTP %s)', $gen, $i['http']); $k = 'http' . $i['http'] . $i['gen'];
            }
            if (isset($seen[$k])) { continue; }
            $seen[$k] = true;
            if (!empty($i['stale'])) { $t .= ' ' . $this->t('(the last valid response continues to be used)'); }
            $parts[] = $t;
        }
        return implode('; ', $parts);
    }

    private function statusNotices(): string
    {
        $out = '';
        $solcast = $this->solcastIssueText();
        if ($solcast !== '') { $out .= ' | ' . $solcast; }
        if ($this->ReadPropertyInteger('PVF_SnowForecast') !== PVF_SNOW_OFF) {
            $days = $this->snowDays();
            foreach (['today' => $this->t('today'), 'tomorrow' => $this->t('tomorrow')] as $rel => $label) {
                $day = $days[date('Y-m-d', strtotime($rel))] ?? null;
                if ($day !== null && $day['risk'] > 0) { $out .= ' | ❄️ ' . $label . ': ' . $this->snowDayText($day); }
            }
            if ($this->snowWeather() === null) { $out .= ' | ' . $this->t('⚠️ no current snow data'); }
        }
        if (count($this->calibNotes) > 0) {
            $names = array_map(function ($n) { return $n['name']; }, $this->calibNotes);
            $oldest = min(array_map(function ($n) { return $n['ts']; }, $this->calibNotes));
            $out .= ' | ' . $this->t('⚠️ Calibration not available — substitute value (last factor from %s) for %s',
                date('d.m. H:i', $oldest), implode(', ', $names));
        }
        if (!$this->residualsUsable(json_decode((string)$this->ReadAttributeString('PVF_Residuals'), true))
            && is_array(json_decode((string)$this->ReadAttributeString('PVF_TransitionBand'), true))) {
            $out .= ' | ' . $this->t('ℹ️ Correction is learning anew — uncertainty band from the days before');
        }
        $d = json_decode((string)$this->ReadAttributeString('PVF_AccuracyDetail'), true);
        if (is_array($d) && isset($d['bias'], $d['days'])) {
            $hint = $this->learningHint((float)$d['bias'], (int)$d['days']);
            if ($hint !== '') { $out .= ' | ' . $hint; }
        }
        return $out;
    }

    /**
     * Fällt die Kalibrier-Abfrage aus (Timeout gegen die Wetter-API, zu wenig Daten), wird bisher still
     * Faktor 1,0 genommen — das Rohmodell sprang dadurch je nach Netz zwischen kalibriert und
     * unkalibriert (Fund 20.09.2026: ein Timeout bei der 21-Tage-Reihe im Rebuild). Jetzt: letzter guter
     * Faktor je Generator (PowerVar) bis 3 Tage alt; gelingt die Kalibrierung, wird er aufgefrischt.
     * $fresh = Ergebnis von calibrate() (null bei Ausfall). Rückgabe null = gar keine Kalibrierung.
     */
    private function calibrationOrCached(array $g, ?float $fresh): ?float
    {
        $cache = json_decode((string)$this->ReadAttributeString('PVF_CalibCache'), true);
        if (!is_array($cache)) { $cache = []; }
        $key = (string)$g['powervar'];
        if ($fresh !== null) {
            $cache[$key] = ['f' => round($fresh, 4), 'ts' => time()];
            $this->WriteAttributeString('PVF_CalibCache', json_encode($cache));
            return $fresh;
        }
        // Fehlen die Tage wegen Schnee, bleibt der letzte gute Faktor länger gültig (sonst fällt er auf das Rohmodell).
        $maxAge = ($this->snowStarved ? 60 : 3) * 86400;
        if (isset($cache[$key]['f'], $cache[$key]['ts']) && (time() - (int)$cache[$key]['ts']) <= $maxAge) {
            $name = $g['name'] !== '' ? $g['name'] : ('#' . $g['powervar']);
            $this->log(PVF_LOG_BASIC, $this->t('Calibration for %s not available — last factor %.3f from %s continues to be used',
                $name, (float)$cache[$key]['f'], date('d.m. H:i', (int)$cache[$key]['ts'])));
            $this->calibNotes[] = ['name' => $name, 'ts' => (int)$cache[$key]['ts']];
            return (float)$cache[$key]['f'];
        }
        return null;
    }

    // ----------------------------------------------------------------
    //  Quelle: Open-Meteo (geneigte Einstrahlung → Leistung)
    // ----------------------------------------------------------------

    // protected = Testnaht des Prüfstands (Abruf-Ausfälle simulieren), sonst unverändert
    protected function fetchOpenMeteo(array $g, int $pastDays = 0)
    {
        $lat = $this->ReadPropertyFloat('PVF_Latitude');
        $lon = $this->ReadPropertyFloat('PVF_Longitude');
        $url = sprintf(
            'https://api.open-meteo.com/v1/forecast?latitude=%s&longitude=%s'
            . '&hourly=global_tilted_irradiance,temperature_2m&tilt=%s&azimuth=%s'
            . '&forecast_days=%d&past_days=%d&timezone=auto&timeformat=unixtime',
            rawurlencode((string)$lat), rawurlencode((string)$lon),
            rawurlencode((string)$g['tilt']), rawurlencode((string)$g['az']),
            PVF_MAX_OFFSET + 1, $pastDays
        );
        $j = $this->httpGetJson($url);
        if ($j === null || !isset($j['hourly']['time'])) { return null; }

        $time = $j['hourly']['time'];
        $gti  = $j['hourly']['global_tilted_irradiance'] ?? [];
        $temp = $j['hourly']['temperature_2m'] ?? [];
        $pr   = $this->ReadPropertyFloat('PVF_PR');
        $tc   = $this->ReadPropertyFloat('PVF_TempCoeff');
        $kwpW = $g['kwp'] * 1000.0;

        // Leistung je Datum/Stunde berechnen (W).
        $byDate = [];
        $n = count($time);
        for ($i = 0; $i < $n; $i++) {
            // Open-Meteo: Strahlung = Mittel der VORANGEHENDEN Stunde →
            // dem Stundenbeginn zuordnen (deckt sich mit dem IPS-Stundenaggregat).
            list($date, $hour) = $this->omSlot((int)$time[$i]);
            $irr  = (float)($gti[$i] ?? 0);
            $ta   = (float)($temp[$i] ?? 20);
            $derate = 1.0;
            if ($tc != 0.0 && $irr > 0) {
                $tcell  = $ta + $irr / 800.0 * 20.0;       // NOCT-Näherung
                $derate = 1.0 + ($tc / 100.0) * ($tcell - 25.0);
            }
            $w = $kwpW * ($irr / 1000.0) * $pr * max(0.0, $derate);
            if (!isset($byDate[$date])) { $byDate[$date] = array_fill(0, 24, 0.0); }
            $byDate[$date][$hour] = $w;
        }
        return $this->mapOffsets($byDate);
    }

    /**
     * Open-Meteo-Zeitstempel (Unix-Sekunden, Ende des Mittelungsintervalls) auf
     * [Datum, Wanduhr-Stunde] des Intervall-BEGINNS abbilden (eine Stunde
     * zurück), damit Prognose und gemessenes Stundenaggregat zeitlich
     * deckungsgleich sind.
     *
     * Bewusst Unix-Zeit statt der Standard-Beschriftung ("Y-m-d\TH:i"): Open-Meteo
     * beschriftet ALLE Stunden einer Antwort mit EINEM festen UTC-Offset (dem
     * zum Abrufzeitpunkt). Reicht das 5-Tage-Fenster über eine Zeitumstellung,
     * wäre jeder Tag danach um 1 h versetzt gelesen worden (Oktober zu spät,
     * März zu früh) — an der Archiv-API belegt: der Sonnenaufgang läuft über
     * den Wechsel glatt weiter statt um 1 h zu springen. Die Umrechnung in
     * Ortszeit übernimmt hier PHP (Zeitzonen-Datenbank, DST-korrekt).
     * Fund: Sitzung Prognose für EMS-Anfrage zur Zeitumstellung, 20.09.2026.
     */
    private function omSlot(int $ts): array
    {
        $start = $ts - 3600;
        return [date('Y-m-d', $start), (int)date('G', $start)];
    }

    /**
     * Selbstkalibrierung: gemessene vs. vorhergesagte Tages-kWh über die
     * letzten Tage (aus echter, vergangener Einstrahlung). Liefert das
     * mittlere Verhältnis gemessen/modelliert (geklammert), sonst null.
     */
    // protected = Testnaht des Prüfstands (Kalibrier-Ausfall simulieren), sonst unverändert
    protected function calibrate(array $g)
    {
        $this->snowStarved = false;
        // Eine Messung, die in mehreren Zeilen steht, gehört keiner einzelnen: Der Vergleich mit der Modellleistung nur
        // dieser Zeile ergäbe einen viel zu hohen Faktor (Forum Slummi, 29.11.2026).
        if ($g['powervar'] > 0 && isset($this->sharedPowerVars()[$g['powervar']])) {
            $this->log(PVF_LOG_VERBOSE, $this->t('Calibration %s skipped: its power variable #%d is entered for several generators',
                $g['name'] !== '' ? $g['name'] : ('#' . $g['powervar']), $g['powervar']));
            return null;
        }
        $days = max(7, $this->ReadPropertyInteger('PVF_CalibDays'));
        // Open-Meteo mit past_days liefert auch vergangene Einstrahlung.
        $perDayPast = $this->fetchOpenMeteoPast($g, $days);
        if ($perDayPast === null) { return null; }

        // Tage, an denen die Erzeugung abgeregelt war (EMS_GetSpecialEvents, `affects` ∋ 'pv':
        // Netzbetreiber-Dimmung, negativer Börsenpreis, Direktvermarktung), zählen nicht: die
        // gedrosselte Messung würde sonst als „Modell zu hoch" gelernt und den Faktor drücken.
        // Ereignisse, die nur die Last betreffen (Grid Rewards, Boost), berühren die Erzeugung nicht.
        $events = $this->calibrationEvents($days);
        $skipped = 0;
        $clipped = 0;
        $snowed = 0;
        $share = $this->generatorAcShareW($g);          // AC-Anteil dieses Generators (0 = keine Begrenzung)
        $ratios = [];
        foreach ($perDayPast as $date => $hours) {
            $pred = array_sum($hours) / 1000.0;          // modellierte kWh
            if ($pred < 0.2) { continue; }               // Nachts/triviale Tage überspringen
            $dayStart = strtotime($date);
            if ($this->dayHasSpecialEvent($events, $dayStart, $this->dayEndExclusive($dayStart) - 1, 'pv')) { $skipped++; continue; }
            // Laut Schneemodell überwiegend bedeckt: Der geringe Ertrag sagt nichts über die Anlage.
            if ($this->snowCoveredDay($date)) { $snowed++; continue; }
            // Tage, an denen die Anlage an die AC-Grenze stößt, zählen nicht: Die Messung ist dann vom Wechselrichter
            // begrenzt und würde als „Modell zu hoch“ gelernt (das Modell begrenzt nur die Summe, nicht diesen Generator).
            if ($share > 0.0 && max($hours) >= 0.97 * $share) { $clipped++; continue; }
            $meas = $this->measuredKwh($g['powervar'], $dayStart);
            if ($meas === null) { continue; }
            $ratios[] = $meas / $pred;
        }
        if ($skipped > 0) {
            $this->log(PVF_LOG_VERBOSE, $this->t('Calibration %s: %d day(s) with curtailed generation (special effect) skipped, %d days used',
                $g['name'] !== '' ? $g['name'] : ('#' . $g['powervar']), $skipped, count($ratios)));
        }
        if ($clipped > 0) {
            $this->log(PVF_LOG_VERBOSE, $this->t('Calibration %s: %d day(s) at the AC limit skipped, %d days used',
                $g['name'] !== '' ? $g['name'] : ('#' . $g['powervar']), $clipped, count($ratios)));
        }
        if ($snowed > 0) {
            $this->log(PVF_LOG_VERBOSE, $this->t('Calibration %s: %d day(s) with snow on the modules skipped, %d days used',
                $g['name'] !== '' ? $g['name'] : ('#' . $g['powervar']), $snowed, count($ratios)));
        }
        $this->snowStarved = $snowed > 0 && count($ratios) < 5;
        if (count($ratios) < 5) { return null; }

        sort($ratios);
        $median = $ratios[(int)floor(count($ratios) / 2)];
        return max(0.4, min(1.6, $median));
    }

    /** Open-Meteo nur für vergangene Tage (Kalibrierung), nach Datum. protected = Testnaht des Prüfstands. */
    protected function fetchOpenMeteoPast(array $g, int $pastDays)
    {
        $lat = $this->ReadPropertyFloat('PVF_Latitude');
        $lon = $this->ReadPropertyFloat('PVF_Longitude');
        $url = sprintf(
            'https://api.open-meteo.com/v1/forecast?latitude=%s&longitude=%s'
            . '&hourly=global_tilted_irradiance,temperature_2m&tilt=%s&azimuth=%s'
            . '&forecast_days=0&past_days=%d&timezone=auto&timeformat=unixtime',
            rawurlencode((string)$lat), rawurlencode((string)$lon),
            rawurlencode((string)$g['tilt']), rawurlencode((string)$g['az']), $pastDays
        );
        $j = $this->httpGetJson($url);
        if ($j === null || !isset($j['hourly']['time'])) { return null; }

        $time = $j['hourly']['time'];
        $gti  = $j['hourly']['global_tilted_irradiance'] ?? [];
        $temp = $j['hourly']['temperature_2m'] ?? [];
        $pr   = $this->ReadPropertyFloat('PVF_PR');
        $tc   = $this->ReadPropertyFloat('PVF_TempCoeff');
        $kwpW = $g['kwp'] * 1000.0;
        $today = date('Y-m-d');

        $byDate = [];
        $n = count($time);
        for ($i = 0; $i < $n; $i++) {
            list($date, $hour) = $this->omSlot((int)$time[$i]); // Stundenbeginn (siehe fetchOpenMeteo)
            if ($date >= $today) { continue; }             // nur abgeschlossene Tage
            $irr = (float)($gti[$i] ?? 0);
            $ta  = (float)($temp[$i] ?? 20);
            // Dieselbe Temperatur-Abminderung wie im eigentlichen Forecast (fetchOpenMeteo).
            // Sonst faengt der Selbstkalibrierungs-Faktor (gemessen/hier-modelliert) den
            // Temperatureffekt zusaetzlich ein und der spaeter im Forecast schon ange-
            // wendete Temperaturabzug wird doppelt gerechnet -> Prognose zu niedrig.
            $derate = 1.0;
            if ($tc != 0.0 && $irr > 0) {
                $tcell  = $ta + $irr / 800.0 * 20.0;
                $derate = 1.0 + ($tc / 100.0) * ($tcell - 25.0);
            }
            $w = $kwpW * ($irr / 1000.0) * $pr * max(0.0, $derate);
            if (!isset($byDate[$date])) { $byDate[$date] = array_fill(0, 24, 0.0); }
            $byDate[$date][$hour] = $w;
        }
        return $byDate;
    }

    // ----------------------------------------------------------------
    //  Quelle: Forecast.Solar (liefert Leistung direkt)
    // ----------------------------------------------------------------

    private function fetchForecastSolar(array $g)
    {
        $lat = $this->ReadPropertyFloat('PVF_Latitude');
        $lon = $this->ReadPropertyFloat('PVF_Longitude');
        $url = sprintf(
            'https://api.forecast.solar/estimate/%s/%s/%s/%s/%s?limit=%d&time=utc',
            rawurlencode((string)$lat), rawurlencode((string)$lon),
            rawurlencode((string)$g['tilt']), rawurlencode((string)$g['az']),
            rawurlencode((string)$g['kwp']), PVF_MAX_OFFSET + 1
        );
        $j = $this->httpGetJson($url);
        if ($j === null || !isset($j['result']['watts'])) {
            $this->log(PVF_LOG_VERBOSE, $this->t('Forecast.Solar returned no result (limit reached?)'));
            return null;
        }

        $byDate = [];
        foreach ($j['result']['watts'] as $ts => $w) {
            // time=utc: eindeutige ISO-Zeit; die Standard-Schlüssel sind lokale
            // Zeitstrings ohne Offset (bei Zeitumstellung mehrdeutig/lückenhaft).
            $t = strtotime((string)$ts);
            if ($t === false) { continue; }
            $date = date('Y-m-d', $t);
            $hour = (int)date('G', $t);
            if (!isset($byDate[$date])) { $byDate[$date] = array_fill(0, 24, 0.0); }
            $byDate[$date][$hour] = (float)$w;            // Stundenwert (volle Stunde gewinnt)
        }
        return $this->mapOffsets($byDate);
    }

    // ----------------------------------------------------------------
    //  Quelle: Solcast (Leistung inkl. P10/P90)
    // ----------------------------------------------------------------

    /**
     * Wirksamer Solcast-API-Schlüssel: aus dem Attribut (sicherer
     * Speicherort); Fallback auf die Property für den kurzen Moment vor
     * dem asynchronen Leeren des Formularfelds nach dem Speichern.
     */
    private function solcastKey(): string
    {
        $secret = trim((string)$this->ReadAttributeString('PVF_SolcastSecret'));
        if ($secret !== '') { return $secret; }
        return trim((string)$this->ReadPropertyString('PVF_SolcastKey'));
    }

    /** Aktuelle Zeit — Testnaht des Prüfstands (Tageslicht-Fenster, Tagesbudget). */
    protected function solcastNow(): int { return time(); }

    /**
     * Tageslicht-Fenster für Solcast-Abrufe: Sonnenaufgang minus Versatz bis Sonnenuntergang plus Versatz
     * (Breiten-/Längengrad des Moduls, PHP date_sun_info). null = nicht bestimmbar (Polartag/-nacht oder
     * ungültige Koordinaten) — dann gilt kein Fenster, es wird wie bisher abgerufen.
     */
    private function solcastDaylightWindow(): ?array
    {
        $now = $this->solcastNow();
        $info = @date_sun_info(strtotime('today 12:00', $now), $this->ReadPropertyFloat('PVF_Latitude'), $this->ReadPropertyFloat('PVF_Longitude'));
        if (!is_array($info) || !is_int($info['sunrise'] ?? null) || !is_int($info['sunset'] ?? null)) { return null; }
        $off = max(0, $this->ReadPropertyInteger('PVF_SolcastOffsetMin')) * 60;
        return [$info['sunrise'] - $off, $info['sunset'] + $off];
    }

    /**
     * Zeitpunkt des letzten Solcast-Abrufs und frühester nächster Abruf (Unix-Zeit, null = unbekannt/jetzt).
     * Der nächste ergibt sich aus dem ältesten Zwischenspeicher-Eintrag plus Mindestalter (Intervall bzw. Abstand
     * aus dem Budget), bei aktivem Tageslicht-Fenster zusätzlich in dessen Grenzen verschoben. "Frühestens", weil
     * der Abruf erst beim nächsten Berechnungslauf stattfindet.
     *
     * @return array{last:?int,next:?int}
     */
    private function solcastCallTimes(): array
    {
        $cache = json_decode((string)$this->ReadAttributeString('PVF_SolcastCache'), true);
        $rids = [];
        foreach ($this->pvGenerators() as $g) { $r = trim($g['solcast']); if ($r !== '') { $rids[$r] = true; } }
        if (!is_array($cache) || count($rids) === 0) { return ['last' => null, 'next' => null]; }
        $last = null; $oldest = null;
        foreach (array_keys($rids) as $rid) {
            $ts = (int)($cache[$rid]['ts'] ?? 0);
            if ($ts <= 0) { return ['last' => $last, 'next' => null]; }   // eine ID noch nie abgerufen: sofort beim nächsten Lauf
            $last = ($last === null) ? $ts : max($last, $ts);
            $oldest = ($oldest === null) ? $ts : min($oldest, $ts);
        }
        $plan = $this->solcastBudgetPlan();
        $minAge = max(max(1, $this->ReadPropertyInteger('PVF_IntervalHours')) * 3600, $plan['gap']);
        $next = $oldest + $minAge;
        $now = $this->solcastNow();
        if ($next < $now) { $next = $now; }
        if ($this->ReadPropertyBoolean('PVF_SolcastDaylightOnly')) {
            $win = $this->solcastDaylightWindow();
            if ($win !== null) {
                if ($next < $win[0]) { $next = $win[0]; }
                elseif ($next > $win[1]) {
                    $off = max(0, $this->ReadPropertyInteger('PVF_SolcastOffsetMin')) * 60;
                    $tm = @date_sun_info(strtotime('tomorrow 12:00', $now), $this->ReadPropertyFloat('PVF_Latitude'), $this->ReadPropertyFloat('PVF_Longitude'));
                    $next = (is_array($tm) && is_int($tm['sunrise'] ?? null)) ? $tm['sunrise'] - $off : strtotime('tomorrow 06:00', $now);
                }
            }
        }
        return ['last' => $last, 'next' => $next];
    }

    /** Eigene Solcast-Abrufe des heutigen Tages (Tagesbudget). */
    private function solcastCallsToday(): int
    {
        $c = json_decode((string)$this->ReadAttributeString('PVF_SolcastCalls'), true);
        return (is_array($c) && ($c['date'] ?? '') === date('Y-m-d', $this->solcastNow())) ? (int)($c['n'] ?? 0) : 0;
    }

    /**
     * Mindestabstand zwischen zwei Solcast-Abrufen derselben Resource-ID aus dem Tagesbudget: Das Budget (Standard 10,
     * Gratiskonto) ist die Zahl der Abrufe, jede VERSCHIEDENE Resource-ID kostet einen je Runde. Daraus folgen
     * Runden = floor(Budget / IDs) und, gleichmäßig über das Tageslicht-Fenster (bzw. 24 h) verteilt, der kürzeste
     * zulässige Abstand = Fenster / Runden. So wird das Budget nicht schon vormittags verbraucht und das Intervall
     * ist nie kürzer, als es das Konto hergibt (Forum lungo 13.10.2026, Dietmar: "es müsste errechnet werden, wie
     * oft man abrufen kann").
     *
     * @return array{gap:int,rounds:int,ids:int,window:int} gap in Sekunden (0 = kein Budget gesetzt)
     */
    private function solcastBudgetPlan(): array
    {
        $ids = [];
        foreach ($this->pvGenerators() as $g) { $r = trim($g['solcast']); if ($r !== '') { $ids[$r] = true; } }
        $n = max(1, count($ids));
        $budget = max(0, $this->ReadPropertyInteger('PVF_SolcastDailyBudget'));
        $win = $this->ReadPropertyBoolean('PVF_SolcastDaylightOnly') ? $this->solcastDaylightWindow() : null;
        $window = ($win !== null) ? max(3600, $win[1] - $win[0]) : 86400;
        if ($budget <= 0) { return ['gap' => 0, 'rounds' => 0, 'ids' => count($ids), 'window' => $window]; }
        $rounds = max(1, intdiv($budget, $n));
        // Abrufe zum Beginn UND Ende des Fensters mitgezählt: n Runden = n-1 Abstände, n=1 = ein Abruf je Fenster.
        $gap = ($rounds > 1) ? (int)ceil($window / ($rounds - 1)) : $window;
        return ['gap' => $gap, 'rounds' => $rounds, 'ids' => count($ids), 'window' => $window];
    }

    private function solcastCountCall(): void
    {
        $this->WriteAttributeString('PVF_SolcastCalls', json_encode(['date' => date('Y-m-d', $this->solcastNow()), 'n' => $this->solcastCallsToday() + 1]));
    }

    /**
     * Solcast mit Antwort-Cache + 429-Schutz (Forum-Meldung cbeham,
     * 30.08.2026 — Details siehe Create()):
     * 1. Frischer Cache (jünger als das Rebuild-Intervall) → KEIN API-Abruf.
     *    Mehrfaches „Prognose jetzt neu berechnen" beim Einrichten kostet
     *    damit keine Abrufe mehr vom knappen Tageskontingent (~10/Tag im
     *    Gratiskonto, je Generator einer pro Neuberechnung).
     * 2. Abkühlphase aktiv (nach 429) → ebenfalls kein Abruf; stattdessen
     *    letzte gecachte Antwort, auch wenn älter (besser eine leicht
     *    veraltete Prognose als eine Null-Prognose).
     * 3. Bei neuem 429 → 2 h Abkühlphase setzen, klare Log-Meldung,
     *    letzte gecachte Antwort weiterverwenden.
     */
    private function fetchSolcast(array $g)
    {
        $key = $this->solcastKey();
        $rid = trim($g['solcast']);
        if ($key === '' || $rid === '') {
            $this->log(PVF_LOG_VERBOSE, $this->t('Solcast: API key or resource ID missing'));
            $this->solcastIssues[] = ['kind' => ($key === '') ? 'nokey' : 'norid', 'gen' => (string)$g['name'], 'rid' => $rid, 'http' => 0];
            return null;
        }

        $cache = json_decode((string)$this->ReadAttributeString('PVF_SolcastCache'), true);
        if (!is_array($cache)) { $cache = []; }
        $entry = $cache[$rid] ?? null;
        $plan = $this->solcastBudgetPlan();
        $minAge = max(max(1, $this->ReadPropertyInteger('PVF_IntervalHours')) * 3600, $plan['gap']);
        $cacheFresh = is_array($entry)
            && ($this->solcastNow() - (int)($entry['ts'] ?? 0)) < $minAge - 60;

        if ($cacheFresh) {
            return $this->mapOffsets($entry['byDate'], true);
        }
        $cooldown = $this->ReadAttributeInteger('PVF_SolcastCooldownUntil');
        if ($cooldown > time()) {
            if (is_array($entry)) {
                $this->log(PVF_LOG_VERBOSE, $this->t('Solcast: cool-down after the daily limit until %s — the last valid response continues to be used.', date('H:i', $cooldown)));
                $this->solcastIssues[] = ['kind' => 'quota', 'gen' => (string)$g['name'], 'rid' => $rid, 'http' => 429, 'stale' => true];
                return $this->mapOffsets($entry['byDate'], true);
            }
            $this->solcastIssues[] = ['kind' => 'quota', 'gen' => (string)$g['name'], 'rid' => $rid, 'http' => 429, 'stale' => false];
            return null;
        }

        // Kontingent schonen: nachts (außerhalb Sonnenaufgang/-untergang mit Versatz) und nach Erreichen des
        // Tagesbudgets KEIN Live-Abruf — die letzte gültige Antwort (Zwischenspeicher, mehrere Tage) reicht dann.
        // Ohne Zwischenspeicher wird beim ersten Mal trotzdem abgerufen (Tageslicht-Fenster), das Budget bleibt hart.
        $budget = max(0, $this->ReadPropertyInteger('PVF_SolcastDailyBudget'));
        if ($budget > 0 && $this->solcastCallsToday() >= $budget) {
            $this->solcastIssues[] = ['kind' => 'budget', 'gen' => (string)$g['name'], 'rid' => $rid, 'http' => 0, 'stale' => is_array($entry)];
            $this->log(PVF_LOG_VERBOSE, $this->t('Solcast: daily budget (%d calls) reached — the last valid response continues to be used.', $budget));
            return is_array($entry) ? $this->mapOffsets($entry['byDate'], true) : null;
        }
        if ($this->ReadPropertyBoolean('PVF_SolcastDaylightOnly') && is_array($entry)) {
            $win = $this->solcastDaylightWindow();
            $now = $this->solcastNow();
            if ($win !== null && ($now < $win[0] || $now > $win[1])) {
                $this->log(PVF_LOG_VERBOSE, $this->t('Solcast: outside the daylight window (%s–%s) — no call, the last valid response continues to be used.', date('H:i', $win[0]), date('H:i', $win[1])));
                return $this->mapOffsets($entry['byDate'], true);
            }
        }

        $url = sprintf('https://api.solcast.com.au/rooftop_sites/%s/forecasts?format=json&hours=%d',
            rawurlencode($rid), (PVF_MAX_OFFSET + 1) * 24);
        $this->solcastCountCall();
        $httpCode = 0;
        $j = $this->httpGetJson($url, ['Authorization: Bearer ' . $key], $httpCode);
        if ($j === null || !isset($j['forecasts'])) {
            if ($httpCode === 429) {
                // Tageskontingent erschöpft — 2 h Pause statt weiter dagegen
                // anzurennen (jeder Versuch würde nur wieder 429 liefern).
                $this->WriteAttributeInteger('PVF_SolcastCooldownUntil', time() + 2 * 3600);
                $this->log(PVF_LOG_BASIC, $this->t('Solcast: daily quota used up (HTTP 429). The free account only allows ~10 calls/day — one per generator per recalculation, other scripts using the same key count as well. Next attempt in 2 hours; until then the last valid response continues to be used.'));
            }
            $kind = ($httpCode === 429) ? 'quota'
                : (($httpCode === 401 || $httpCode === 403) ? 'auth'
                : (($httpCode === 404) ? 'notfound'
                : (($httpCode === 0) ? 'network' : 'http')));
            $this->solcastIssues[] = ['kind' => $kind, 'gen' => (string)$g['name'], 'rid' => $rid, 'http' => (int)$httpCode, 'stale' => is_array($entry)];
            // Letzte gecachte Antwort als Rückfall (stale-if-error) — besser
            // leicht veraltet als Null-Prognose.
            return is_array($entry) ? $this->mapOffsets($entry['byDate'], true) : null;
        }

        // 30-Min-Schätzungen (kW) zu Stunden mitteln; P10/P50/P90.
        $acc = [];
        foreach ($j['forecasts'] as $f) {
            $end = strtotime($f['period_end'] ?? '');
            if ($end <= 0) { continue; }
            $date = date('Y-m-d', $end);
            $hour = (int)date('G', $end);
            $key2 = $date . ' ' . $hour;
            if (!isset($acc[$key2])) { $acc[$key2] = ['p10' => [], 'p50' => [], 'p90' => []]; }
            $acc[$key2]['p50'][] = (float)($f['pv_estimate'] ?? 0) * 1000.0;
            $acc[$key2]['p10'][] = (float)($f['pv_estimate10'] ?? $f['pv_estimate'] ?? 0) * 1000.0;
            $acc[$key2]['p90'][] = (float)($f['pv_estimate90'] ?? $f['pv_estimate'] ?? 0) * 1000.0;
        }
        $byDate = [];
        foreach ($acc as $key2 => $vals) {
            list($date, $hour) = explode(' ', $key2);
            if (!isset($byDate[$date])) {
                $byDate[$date] = [];
                for ($h = 0; $h < 24; $h++) { $byDate[$date][$h] = ['p10' => 0.0, 'p50' => 0.0, 'p90' => 0.0]; }
            }
            $byDate[$date][(int)$hour] = [
                'p10' => array_sum($vals['p10']) / max(1, count($vals['p10'])),
                'p50' => array_sum($vals['p50']) / max(1, count($vals['p50'])),
                'p90' => array_sum($vals['p90']) / max(1, count($vals['p90'])),
            ];
        }

        // Erfolgreiche Antwort cachen (kompakt: aggregiertes Tagesraster statt
        // Roh-Forecasts, nach Datum indiziert — bleibt über Mitternacht gültig,
        // mapOffsets() löst „heute + o" erst beim Lesen auf) und eine evtl.
        // Abkühlphase beenden.
        $cache[$rid] = ['ts' => $this->solcastNow(), 'byDate' => $byDate];
        $this->WriteAttributeString('PVF_SolcastCache', json_encode($cache));
        if ($cooldown > 0) { $this->WriteAttributeInteger('PVF_SolcastCooldownUntil', 0); }

        return $this->mapOffsets($byDate, true);
    }

    // ----------------------------------------------------------------
    //  Hilfen
    // ----------------------------------------------------------------

    /**
     * Ordnet ein nach Datum indiziertes Tagesraster den Offsets 0/1/2 zu.
     * $hasBands=false: skalare W-Werte → p10=p50=p90; true: bereits {p10,p50,p90}.
     */
    private function mapOffsets(array $byDate, bool $hasBands = false): array
    {
        $out = [];
        for ($o = 0; $o <= PVF_MAX_OFFSET; $o++) {
            $date = date('Y-m-d', strtotime('today +' . $o . ' days'));
            $out[$o] = [];
            for ($h = 0; $h < 24; $h++) {
                if (!isset($byDate[$date])) {
                    $out[$o][$h] = ['p10' => 0.0, 'p50' => 0.0, 'p90' => 0.0];
                } elseif ($hasBands) {
                    $out[$o][$h] = $byDate[$date][$h];
                } else {
                    $w = $byDate[$date][$h];
                    $out[$o][$h] = ['p10' => $w, 'p50' => $w, 'p90' => $w];
                }
            }
        }
        return $out;
    }

    /**
     * Exklusives Tagesende (nächste lokale Mitternacht) von $start —
     * DST-sicher statt fixer 86400s-Arithmetik: liefert an Umstellungstagen
     * korrekt 23h/25h statt immer 24h. `strtotime('tomorrow', …)` rechnet in
     * Kalendertagen, nicht in Sekunden, und respektiert damit automatisch
     * Zeitumstellungen (PHP-Verhalten, kein manuelles DST-Handling nötig).
     * Fund: Verbundweite DST-Prüfung (Dashboard, 26.08.2026) — die alte
     * `$start + 86400 - 1`-Grenze überlappte am 23h-Tag (März) 1h in den
     * Folgetag hinein bzw. schnitt am 25h-Tag (Oktober) die letzte reale
     * Stunde ab.
     */
    private function dayEndExclusive(int $start): int
    {
        return strtotime('tomorrow', $start);
    }

    /** Gemessene Tages-kWh einer Leistungsvariablen (W) aus dem Archiv. */
    private function measuredKwh(int $varID, int $ts)
    {
        if ($varID <= 0 || !IPS_VariableExists($varID)) { return null; }
        $aid = $this->archiveID();
        if (!$this->isLogged($aid, $varID)) { return null; }

        $start = strtotime('today', $ts);
        $end   = $this->clampEnd($this->dayEndExclusive($start) - 1);
        $rows  = $this->hourlyRowsQuiet($aid, $varID, $start, $end); // stündlich, aus der 5-Minuten-Stufe (Build 210)
        if (!is_array($rows) || count($rows) === 0) { return null; }
        $f  = $this->varPowerFactor($varID); // Einheit → W
        $inv = $this->powerVarInverted($varID);
        $wh = 0.0;
        foreach ($rows as $r) { $wh += $this->signedWatts((float)$r['Avg'] * $f, $inv); } // Ø-W × 1 h = Wh
        return $wh / 1000.0;
    }

    /** Ist die gemessene Leistung dieser Variable bei einem Generator als „Vorzeichen umkehren" markiert? */
    private function powerVarInverted(int $vid): bool
    {
        foreach ($this->pvGenerators() as $g) {
            if ($g['powervar'] === $vid && $g['invert']) { return true; }
        }
        return false;
    }

    /**
     * Gemessene Leistung (W) im Erzeugungs-Vorzeichen: bei umgekehrter Variable wird negative Erzeugung positiv,
     * ein positiver Wert (Standby-Bezug nachts) wird zu 0 — kein Ertrag.
     */
    private function signedWatts(float $w, bool $invert): float
    {
        return $invert ? max(0.0, -$w) : $w;
    }

    /**
     * AC_GetAggregatedValues, robust gegen ein defektes Stunden-Aggregat im Archiv (Fund 24.09.2026, live
     * bei Dietmar — drei GoodWe-MPPT-Variablen, Zeitstempel einer Stunde lag nicht auf der vollen Stunde).
     * In diesem Fall liefert die native Funktion `false` statt eines Arrays UND feuert eine PHP-Warnung
     * ("Ungültige Aggregation hour"), die ohne Gegenmaßnahme im TimerPool als Fehler auftaucht. Ein
     * simples `@` reicht dafür NICHT zuverlässig: Ist ein eigener Error-Handler registriert (wie bei
     * IP-Symcon selbst), wird der seit PHP 8 trotz `@` aufgerufen — geprüft im Prüfstand
     * `archivstoerung.php`, ein `@` allein ließ die Warnung dort durchrutschen. Deshalb wird der Handler
     * für die Dauer des Aufrufs explizit durch einen No-Op ersetzt und danach wiederhergestellt.
     * Rückgabe: das native Ergebnis unverändert (Array oder `false`) — die Aufrufer prüfen bereits
     * `is_array()` und überspringen den betroffenen Tag/die betroffene Variable sauber, kein Absturz,
     * kein falscher Wert.
     */
    private function aggregatedValuesQuiet(int $aid, int $vid, int $level, int $start, int $end)
    {
        // Kein einschränkender Error-Level: ob die native Warnung als E_WARNING oder E_USER_WARNING
        // ankommt, ist von außen nicht verlässlich bekannt — ein zu enger Filter würde sie NICHT fangen
        // (PHP ruft dann weder diesen noch den vorherigen Handler, sondern den eingebauten Standard-
        // Handler auf; im Prüfstand `archivstoerung.php` live nachvollzogen). E_ALL (Standard ohne
        // zweiten Parameter) deckt das sicher ab, und das Zeitfenster ist auf diesen einen Aufruf begrenzt.
        set_error_handler(function () { return true; });
        $rows = AC_GetAggregatedValues($aid, $vid, $level, $start, $end, 0);
        restore_error_handler();
        return $rows;
    }

    /**
     * Stundenzeilen einer Leistungsvariablen aus der 5-Minuten-Stufe (Build 210). Die Stunden- und Tagesstufe des Archivs rechnen bei
     * Variablen, die mit „ein Wert je Minute“ verdichtet sind, nicht zuverlässig (Fund Archiv-Doktor 26.12.2026: auf Dietmars Anlage
     * Tagessumme der Stufe 1 bis 30 % zu hoch, einzelne Stunden der Stufe 0 über 10 % daneben); die 5-Minuten-Stufe stimmt.
     * Rückgabe wie Stufe 0: eine Zeile je Stunde (`TimeStamp` = Stundenbeginn, `Avg` = zeitgewichtetes Mittel der 5-Minuten-Zeilen).
     * Liefert die 5-Minuten-Stufe nichts (zu alte Daten, nicht verfügbar), gilt unverändert das Stundenaggregat.
     * Rückgabe: Array oder `false` wie bei aggregatedValuesQuiet().
     */
    private function hourlyRowsQuiet(int $aid, int $vid, int $start, int $end)
    {
        $fine = $this->aggregatedValuesQuiet($aid, $vid, 5, $start, $end);
        if (is_array($fine) && count($fine) > 0) {
            $sum = []; $dur = [];
            foreach ($fine as $r) {
                if (!isset($r['TimeStamp'], $r['Avg'])) { continue; }
                $ts = (int)$r['TimeStamp'];
                $h  = $ts - ($ts % 3600);
                $d  = (float)($r['Duration'] ?? 300);
                if ($d <= 0) { $d = 300.0; }
                $sum[$h] = ($sum[$h] ?? 0.0) + (float)$r['Avg'] * $d;
                $dur[$h] = ($dur[$h] ?? 0.0) + $d;
            }
            if (count($sum) > 0) {
                ksort($sum);
                $rows = [];
                foreach ($sum as $h => $s) { $rows[] = ['TimeStamp' => $h, 'Avg' => $s / $dur[$h], 'Duration' => 3600]; }
                return $rows;
            }
        }
        return $this->aggregatedValuesQuiet($aid, $vid, 0, $start, $end);
    }

    /** Archive-Control-Instanz (0 = keine vorhanden). */
    private function archiveID(): int
    {
        $ids = IPS_GetInstanceListByModuleID(PVF_ARCHIVE_GUID);
        return (count($ids) > 0) ? $ids[0] : 0;
    }

    /**
     * Legt das verbund-weite, geteilte Profil NRG.Percent an, falls es noch
     * nicht existiert (kein Eigentümer-Modul — wer zuerst startet, erzeugt
     * es). Nur bei der Erstanlage der Variable wirksam (RegisterVariableFloat
     * setzt das Profil nur beim ersten Anlegen, siehe IPS-Verhalten).
     */
    private function ensureNrgPercentProfile()
    {
        if (IPS_VariableProfileExists('NRG.Percent')) { return; }
        IPS_CreateVariableProfile('NRG.Percent', VARIABLETYPE_FLOAT);
        IPS_SetVariableProfileValues('NRG.Percent', 0, 100, 0);
        IPS_SetVariableProfileDigits('NRG.Percent', 1);
        IPS_SetVariableProfileText('NRG.Percent', '', ' %');
    }

    /**
     * Sondereffekte (§14a, Tibber-Regelenergie, Vermarktung, EMS-Schutz) der
     * letzten $lookbackDays über EMS_GetSpecialEvents (Verbund-Vertrag 1.0)
     * abfragen. Standalone-fähig: ohne EMS bleibt die Liste leer, wirkt sich
     * nirgends aus (kein Fehler, keine Warnung).
     */
    private function fetchSpecialEvents(int $lookbackDays): array
    {
        $this->specialEventsVersionMismatch = null;
        $this->specialEventsContract = null;
        if (!function_exists('EMS_GetSpecialEvents')) { return []; }
        $emsId = $this->emsInstance();
        if ($emsId <= 0) { return []; }
        $from = strtotime('today -' . $lookbackDays . ' days');
        $to   = time();
        $events = @EMS_GetSpecialEvents($emsId, $from, $to);
        if (!is_array($events)) { return []; }

        // EMS liefert einen WRAPPER {contractVersion, events: [...]}, keine
        // flache Event-Liste. Live gefunden (27.08.2026, Dietmars Frage warum
        // die Prognosegüte leer blieb): Der bisherige Code iterierte über den
        // Wrapper selbst — der String "1.0" (contractVersion) wurde dabei in
        // dayHasSpecialEvent() zu einem Pseudo-Event mit from=0/to=0, und
        // to=0 heißt „noch andauernd" → das Pseudo-Event überlappte JEDEN
        // Tag, alle 14 Auswertungstage wurden still als Sondereffekt
        // ausgeschlossen, PVF_Accuracy blieb dauerhaft bei „Noch keine
        // auswertbaren Tage". Version wird jetzt auf Wrapper-Ebene geprüft,
        // zurückgegeben wird die eigentliche Event-Liste; eine flache Liste
        // (falls eine künftige EMS-Version das Format wechselt) bleibt als
        // Rückfall lesbar.
        $verStr = (string)($events['contractVersion'] ?? '1.0');
        $this->specialEventsContract = $verStr;
        $major  = (int)explode('.', $verStr)[0];
        if ($major !== self::EMS_EVENTS_MAJOR) {
            // Update-Meldepflicht (Verbund-Konvention, SUITE.md): volle
            // Kompatibilität nur innerhalb derselben Major — Kopplung
            // deaktivieren statt Felder blind zu deuten, und sichtbar melden.
            $this->specialEventsVersionMismatch = $verStr;
            $this->log(PVF_LOG_BASIC, $this->t(
                'EMS_GetSpecialEvents returns contract %s, only major %d is supported — special-effect exclusion disabled until the module is updated.',
                $verStr, self::EMS_EVENTS_MAJOR
            ));
            return [];
        }
        $list = $events['events'] ?? $events;
        return is_array($list) ? $list : [];
    }

    /** EMS-Instanz für EMS_GetSpecialEvents. 0 = keine vorhanden. */
    private function emsInstance(): int
    {
        $ids = @IPS_GetInstanceListByModuleID(PVF_EMS_GUID);
        return (is_array($ids) && count($ids) > 0) ? (int)$ids[0] : 0;
    }

    /** Überlappt irgendein Sondereffekt-Fenster den Tag [$dayStart, $dayEnd]? */
    private function dayHasSpecialEvent(array $events, int $dayStart, int $dayEnd, string $affects = ''): bool
    {
        foreach ($events as $e) {
            // Nur echte Event-Objekte mit realem Startzeitpunkt werten —
            // from=0 wäre „seit Anbeginn der Zeit" und würde (mit to=0 =
            // „noch andauernd") jeden Tag treffen; genau so entstand der
            // Alle-Tage-ausgeschlossen-Bug (siehe fetchSpecialEvents()).
            if (!is_array($e)) { continue; }
            $from = (int)($e['from'] ?? 0);
            if ($from <= 0) { continue; }
            // Vertrag 1.1: `affects` nennt, WAS das Ereignis verfälscht ('pv' = Erzeugung abgeregelt,
            // 'load' = Last verfälscht). Ohne Feld (Vertrag 1.0, ältere Einträge) gilt beides.
            if ($affects !== '' && !in_array($affects, $this->eventAffects($e), true)) { continue; }
            $to   = (int)($e['to'] ?? 0);
            $effectiveTo = ($to > 0) ? $to : time(); // 0 = noch andauernd → bis jetzt
            if ($from <= $dayEnd && $effectiveTo >= $dayStart) { return true; }
        }
        return false;
    }

    /** Wirkung eines EMS-Ereignisses: ['pv'], ['load'] oder beides; fehlt/ungültig das Feld → beides. */
    private function eventAffects(array $e): array
    {
        $a = $e['affects'] ?? null;
        if (!is_array($a)) { return ['pv', 'load']; }
        $a = array_values(array_filter($a, 'is_string'));
        return count($a) > 0 ? $a : ['pv', 'load'];
    }

    /**
     * Ereignisse für die Selbstkalibrierung, je Request einmal (calibrate() läuft je Generator).
     * Ohne EMS leer, nichts ändert sich. Fehler beim Lesen dürfen die Kalibrierung nicht kippen.
     */
    private function calibrationEvents(int $days): array
    {
        if ($this->calibEvents === null) {
            try {
                $this->calibEvents = $this->fetchSpecialEvents($days + 1);
            } catch (\Throwable $e) {
                $this->log(PVF_LOG_BASIC, $this->t('EMS_GetSpecialEvents not readable for the calibration: %s', $e->getMessage()));
                $this->calibEvents = [];
            }
        }
        return $this->calibEvents;
    }

    /**
     * Ist die Variable im Archiv geloggt? Verhindert Archiv-Warnungen
     * ("Logging nicht verfügbar") bei nicht archivierten Variablen.
     */
    private function isLogged(int $aid, int $vid): bool
    {
        if ($aid <= 0 || $vid <= 0 || !IPS_VariableExists($vid)) { return false; }
        if (!isset($this->loggedCache[$vid])) {
            $this->loggedCache[$vid] = (bool)@AC_GetLoggingStatus($aid, $vid);
        }
        return $this->loggedCache[$vid];
    }

    /**
     * Endzeit nie in die Zukunft (verhindert "Aggregation aus der Zukunft").
     * 2 Sekunden Sicherheitsabstand statt exakt time(): bekannte, seltene
     * Symcon-Archiv-Falle bei minimaler Systemuhr-Korrektur (NTP-Sprung
     * knapp nach einem Sekundenwechsel) — ohne Puffer reicht schon 1
     * Sekunde Jitter, um "Aggregation von Datensatz aus der Zukunft
     * fehlgeschlagen" auszulösen (Fund: Beta-Tester somm, 16.09.2026 bei
     * Lastprognose, analog übernommen — bestätigtes, ungelöstes
     * Symcon-Core-Verhalten, keine offizielle Lösung dokumentiert — wir
     * können es nur seltener machen, nicht ausschließen).
     */
    private function clampEnd(int $end): int
    {
        return min($end, time() - 2);
    }

    /**
     * Gemessenes PV-Slot-Profil (W je Slot) eines Tages: Summe aller
     * Generatoren aus dem Stundenaggregat, auf $slots abgebildet.
     * Rückgabe null ohne Archiv/Daten.
     */
    private function measuredProfile(int $ts, int $slots)
    {
        $aid = $this->archiveID();
        if ($aid === 0) { return null; }

        $start  = strtotime('today', $ts);
        $end    = $this->clampEnd($this->dayEndExclusive($start) - 1);
        $hourly = array_fill(0, 24, 0.0);
        $any    = false;

        $seen = [];
        foreach ($this->pvGenerators() as $g) {
            $vid = $g['powervar'];
            if (isset($seen[$vid])) { continue; }   // dieselbe Variable in mehreren Zeilen: nur einmal zählen
            $seen[$vid] = true;
            if (!$this->isLogged($aid, $vid)) { continue; }
            $rows = $this->hourlyRowsQuiet($aid, $vid, $start, $end); // stündlich, aus der 5-Minuten-Stufe (Build 210)
            if (!is_array($rows) || count($rows) === 0) { continue; }
            $f = $this->varPowerFactor($vid);
            $inv = $this->powerVarInverted($vid);
            // Je Generator erst sauber auf 0..23 Stunden bringen (Kollision
            // bei Zeitumstellung Oktober behandeln: Wanduhr-Stunde 2 kommt
            // real ZWEIMAL vor, date('G') liefert für beide "2" — gemittelt
            // statt aufaddiert, sonst würde diese eine Stunde für den
            // Generator praktisch verdoppelt), erst DANACH über die
            // Generatoren aufsummieren.
            $genHourly = array_fill(0, 24, null);
            $hits = array_fill(0, 24, 0);
            foreach ($rows as $r) {
                $h = (int)date('G', $r['TimeStamp']);
                if ($h < 0 || $h >= 24) { continue; }
                $v = $this->signedWatts((float)$r['Avg'] * $f, $inv);
                if ($hits[$h] > 0) { $genHourly[$h] = ($genHourly[$h] * $hits[$h] + $v) / ($hits[$h] + 1); }
                else { $genHourly[$h] = $v; }
                $hits[$h]++;
            }
            for ($h = 0; $h < 24; $h++) {
                if ($genHourly[$h] !== null) { $hourly[$h] += $genHourly[$h]; $any = true; }
            }
        }
        if (!$any) { return null; }

        // Stundenwerte auf das Slot-Raster abbilden (24/48/96).
        $out = [];
        for ($s = 0; $s < $slots; $s++) {
            $out[$s] = $hourly[(int)floor($s * 24 / $slots)];
        }
        return $out;
    }

    /**
     * Erkennt Archivstörungen, bei denen der letzte Messwert über Stunden
     * gehalten wurde (Fund: EMS-Sitzung bei der Verifikation ihrer
     * Prognosegüte-Analyse, 12.09.2026 — 01.09. zeigte 745 W konstant von
     * 18:45 bis 22:00, obwohl das Modell dort längst Soll=0 ansetzt).
     *
     * KORRIGIERT 13.09.2026 (live Fehlalarm auf Dietmars Instanz #22026
     * gefunden, Erstfassung war zu scharf): direkt an der vom Modell
     * markierten Tageslicht-Grenze prüfen ist falsch — echte PV-Erzeugung
     * reicht durch Zwielicht oft noch 30-60 Min. über das vom Modell
     * angesetzte Soll=0 hinaus (live beobachtet: 20:00 zeigte an JEDEM der
     * 14 Tage 36-131 W, obwohl das Modell dort schon Nacht ansetzt — echte
     * Resterzeugung, keine Störung). Deshalb: erst 90 Minuten nach
     * Sonnenuntergang / vor Sonnenaufgang gilt ein Slot als "tiefe Nacht",
     * UND es müssen mindestens 2 aufeinanderfolgende Slots dort über der
     * Schwelle liegen (ein gehaltener Wert ist über Stunden konstant, eine
     * einzelne Zwielicht-/Rausch-Spitze nicht). Die 745-W-Störung vom
     * 01.09. lag mit 21:15-22:00 weiterhin klar in der so definierten
     * tiefen Nacht und wird weiterhin erkannt.
     */
    private function hasNightArtifact(array $prof, array $sp): bool
    {
        $n = min(count($prof), count($sp));
        if ($n === 0) { return false; }
        $maxS = max($sp);
        if ($maxS <= 0) { return false; }
        $floor = max(10.0, 0.02 * $maxS);

        $start = null; $end = null;
        for ($i = 0; $i < $n; $i++) {
            if ((float)$sp[$i] >= $floor) {
                if ($start === null) { $start = $i; }
                $end = $i;
            }
        }
        if ($start === null) { return false; }

        $slotSec = (int)(86400 / $n);
        $buffer  = max(1, (int)ceil(5400 / $slotSec)); // 90 Minuten Zwielicht-Puffer

        $run = 0;
        for ($i = 0; $i < $n; $i++) {
            $deepNight = ($i > $end + $buffer) || ($i < $start - $buffer);
            if (!$deepNight) { $run = 0; continue; }
            if ((float)$prof[$i] > 20.0) {
                $run++;
                if ($run >= 2) { return true; }
            } else {
                $run = 0;
            }
        }
        return false;
    }

    /** Faktor zur Umrechnung nach W: 0=W, 1=kW, 2=automatisch je Variable. */
    private function varPowerFactor(int $vid): float
    {
        $mode = $this->ReadPropertyInteger('PVF_PowerUnit');
        if ($mode === 0) { return 1.0; }
        if ($mode === 1) { return 1000.0; }
        if (isset($this->unitCache[$vid])) { return $this->unitCache[$vid]; }
        $f = $this->autoPowerFactor($vid);
        $this->unitCache[$vid] = $f;
        return $f;
    }

    /**
     * Automatische Einheiten-Erkennung: 1) Profil-Suffix („W"/„kW"), 2) Suffix der Darstellung (Symcon 9.1),
     * 3) Größenordnung der Tagesmaxima (letzte 365 Tage, < 100 → kW), 4) W.
     * Ein Jahr statt einer Woche (Build 207): Unter Schnee oder in dunklen Wochen bleibt eine W-Variable
     * wochenlang unter 100 W und wurde fälschlich als kW gedeutet (Faktor 1000).
     */
    private function autoPowerFactor(int $vid): float
    {
        return $this->autoPowerUnit($vid)['factor'];
    }

    /**
     * Wie autoPowerFactor(), liefert zusätzlich WOHER die Einheit stammt
     * (für die Formular-Statuszeile): source = profile | magnitude | default,
     * bei „profile" das Suffix, bei „magnitude" das Tagesmaximum (W bzw. kW).
     *
     * @return array{factor:float, source:string, detail:string}
     */
    private function autoPowerUnit(int $vid): array
    {
        $v    = IPS_GetVariable($vid);
        $prof = ($v['VariableCustomProfile'] !== '') ? $v['VariableCustomProfile'] : $v['VariableProfile'];
        $suffixes = [];
        if ($prof !== '' && IPS_VariableProfileExists($prof)) { $suffixes[] = trim((string)IPS_GetVariableProfile($prof)['Suffix']); }
        // Symcon 9.1: Darstellungen ohne Profil tragen das Suffix im Feld SUFFIX (fehlende Schlüssel sind kein Fehler)
        foreach (['VariableCustomPresentation', 'VariablePresentation'] as $key) {
            if (isset($v[$key]) && is_array($v[$key]) && isset($v[$key]['SUFFIX'])) { $suffixes[] = trim((string)$v[$key]['SUFFIX']); }
        }
        foreach ($suffixes as $rawSuffix) {
            $suffix = strtolower($rawSuffix);
            if ($suffix === 'kw') { return ['factor' => 1000.0, 'source' => 'profile', 'detail' => $rawSuffix]; }
            if ($suffix === 'w')  { return ['factor' => 1.0, 'source' => 'profile', 'detail' => $rawSuffix]; }
            if ($suffix === 'mw') { return ['factor' => 1000000.0, 'source' => 'profile', 'detail' => $rawSuffix]; }
        }
        $aid = $this->archiveID();
        if ($this->isLogged($aid, $vid)) {
            $rows = $this->aggregatedValuesQuiet($aid, $vid, 1, strtotime('-365 days'), $this->clampEnd(time()));
            if (is_array($rows) && count($rows) > 0) {
                $max = 0.0;
                // Betrag des Extremwerts: bei negativer Erzeugung (Vorzeichen umkehren) ist das Tagesminimum der
                // große Wert, das Maximum nur der kleine Standby-Bezug.
                // Die Tagesstufe dient nur zur Auswahl der fünf Tage mit dem größten Betrag (Build 210: Stufe 1 rechnet bei „ein Wert je
                // Minute“ verdichteten Variablen unzuverlässig); der Wert selbst kommt aus der 5-Minuten-Stufe, ohne sie aus Stufe 1.
                $cand = [];
                foreach ($rows as $r) {
                    if (!isset($r['TimeStamp'])) { continue; }
                    $cand[] = [(int)$r['TimeStamp'], max((float)($r['Max'] ?? 0), abs((float)($r['Min'] ?? 0)))];
                }
                usort($cand, function ($a, $b) { return $b[1] <=> $a[1]; });
                foreach (array_slice($cand, 0, 5) as $c) {
                    $dayStart = strtotime('today', $c[0]);
                    $fine = $this->aggregatedValuesQuiet($aid, $vid, 5, $dayStart, $this->clampEnd($this->dayEndExclusive($dayStart) - 1));
                    if (!is_array($fine) || count($fine) === 0) { $max = max($max, $c[1]); continue; }
                    foreach ($fine as $r) { $max = max($max, (float)($r['Max'] ?? $r['Avg'] ?? 0), abs((float)($r['Min'] ?? 0))); }
                }
                if ($max > 0 && $max < 100) { return ['factor' => 1000.0, 'source' => 'magnitude', 'detail' => (string)round($max, 1)]; }
                if ($max >= 100) { return ['factor' => 1.0, 'source' => 'magnitude', 'detail' => (string)round($max)]; }
            }
        }
        return ['factor' => 1.0, 'source' => 'default', 'detail' => ''];
    }

    /** $httpCode (out): tatsächlicher HTTP-Status — für Aufrufer, die z. B. 429 gesondert behandeln (fetchSolcast). */
    // protected = Testnaht des Prüfstands (Solcast-Fehlerfälle simulieren), sonst unverändert
    protected function httpGetJson(string $url, array $headers = [], int &$httpCode = 0)
    {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 25);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Symcon PVForecast');
        if (count($headers) > 0) { curl_setopt($ch, CURLOPT_HTTPHEADER, $headers); }
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        $httpCode = $code;

        if ($body === false || $code >= 400) {
            $this->log(PVF_LOG_BASIC, $this->t('HTTP error %s %s at %s', $code, $err, $url));
            return null;
        }
        $j = json_decode($body, true);
        return is_array($j) ? $j : null;
    }

    private function emptyForecast(int $ts)
    {
        $zeros = array_fill(0, 24, 0.0);
        return [
            'contractVersion' => PVF_CONTRACT_FORECAST,
            'date'       => date('Y-m-d', $ts),
            'slots'      => 24,
            'resolution' => '60min',
            'unit'       => 'W',
            'p10' => $zeros, 'p50' => $zeros, 'p90' => $zeros, 'mean' => $zeros,
            'kwh' => 0.0, 'neighbors' => 0,
            'generated' => 0,
        ];
    }

    private function log($level, $message)
    {
        $configLevel = $this->ReadPropertyInteger('PVF_Log_Level');
        if ($level > $configLevel) { return; }
        $prefix = ($level === PVF_LOG_VERBOSE) ? 'VERBOSE' : 'INFO';
        $this->SendDebug($prefix, $message, 0);
        // $this->LogMessage statt IPS_LogMessage (Store-Review 12.10.2026): ordnet den Eintrag der Instanz zu.
        if ($level <= PVF_LOG_BASIC) { $this->LogMessage((string)$message, KL_MESSAGE); }
    }
}
