<?php

// ============================================================
//  LoadForecast — Verbrauchsprognose für IP-Symcon
//  Autor   : DG65
//  Version : 0.1
//  GUID    : {DC5AD508-507F-40EA-8630-0959AED83050}
//
//  Konzept: Ähnliche-Tage-Verfahren (k-NN).
//  Für jeden Prognosetag wird ein Feature-Vektor gebildet
//  (Tagtyp, Tageslänge, Außentemperatur/Heizgrad, Anwesenheit).
//  Aus dem Archiv werden die k ähnlichsten Vergangenheitstage
//  gesucht und ihre Stundenprofile entfernungsgewichtet zu
//  P10/P50/P90 verdichtet. Optional: WP-Verbrauch separat über
//  lineare Temperaturregression (Heizgradtage).
// ============================================================

// Archive Control Modul-GUID (Kernmodul)
define('LFC_ARCHIVE_GUID', '{43192F0B-135B-4CE7-A0A7-1475603F3060}');

// Prognose-Journal (Build 202): ein kompakter Eintrag je Tag über ein Jahr (Soll, Eingaben, Ist), Grundlage der Güte-Auswertung.
define('LFC_CONTRACT_ACCURACY', '1.0');   // GetAccuracy / GetJournal (rein lesend, kein Archivzugriff beim Abruf)
define('LFC_JOURNAL_DAYS',      365);     // so viele Kalendertage bleiben im Journal
define('LFC_JOURNAL_IST_DAYS',  30);      // so weit zurück wird das Ist nachgetragen (ältere Tage ohne Ist bleiben ohne Auswertung)
define('LFC_JOURNAL_RECHECK',   2);       // die jüngsten Tage werden bei jedem Lauf neu gemessen (späte Stundenaggregate des Archivs)

// Vertragsversion (Verbund-Konvention, additiv). Major.Minor; Major nur bei
// Bruch, Kompatibilität nur innerhalb derselben Major. Fehlend = '1.0'.
// Minor-Bump 1.0→1.1 (20.08.2026, additiv, mit EMS abgestimmt): gültiger
// Offset-Bereich für GetForecast()/GetEnergyWindow() erweitert 0..2 → 0..4
// (Horizont 3→5 Tage). Rückgaben für Offset 0-2 unverändert, kein Major-Bruch.
define('LFC_CONTRACT_FORECAST', '1.5'); // GetForecast / GetSnapshot (1.2: +generated; 1.3: +wpIncluded/kwhBase/kwhWp/base/wp, siehe computeForecast; 1.4: +contractType 'forecast', +kind 'load'; 1.5: +licensed, false = Kernfunktion pausiert, Prognose leer)
define('LFC_CONTRACT_ENERGYWINDOW', '1.4'); // GetEnergyWindow (1.2: +wpIncluded/kwhWp; 1.3: +contractType 'forecast', +kind 'load'; 1.4: +licensed)

// Horizont: gültige Offsets für GetForecast() sind 0..LFC_MAX_OFFSET (0=heute).
// Deckungsgleich mit PVF_MAX_OFFSET. Grenze kommt vom Auto-Temperaturvorhersage-
// Modus: OpenWeatherData (kostenlose OWM-Anbindung) liefert maximal 5 Tage.
define('LFC_MAX_OFFSET', 4);

// EMS — für EMS_GetSpecialEvents (Sondereffekt-Ausschluss). GUID stabil über
// alle Installationen; Instanz wird zur Laufzeit gesucht (optional, kein Fehler
// wenn kein EMS installiert ist).
define('LFC_EMS_GUID', '{31C61A7B-28C4-4F97-9651-1A64B3469E3C}');

// OpenWeatherData (demel42) — für den Auto-Modus der Temperaturvorhersage.
// GUID stabil über alle Installationen; Instanz wird zur Laufzeit gesucht.
define('LFC_OWM_GUID',      '{8072158E-53BF-482A-B925-F4FBE522CEF2}');
define('LFC_PVF_GUID',      '{257DD4E8-9705-462E-89FC-56D0A1038353}'); // PVPrognose: Temperaturvorhersage als zweite Quelle (PVF_GetTemperatureForecast)
define('LFC_OWM_IDENT_TIME','HourlyForecastBegin_%02d');
define('LFC_OWM_IDENT_MIN', 'HourlyForecastTemperatureMin_%02d');
define('LFC_OWM_IDENT_MAX', 'HourlyForecastTemperatureMax_%02d');
define('LFC_OWM_MAX_SLOTS', 50);

// Modi der Temperaturvorhersage
define('LFC_FC_AUTO',  0);  // OpenWeatherData automatisch, sonst Klimatologie
define('LFC_FC_DAILY', 1);  // drei Tagesmittel-Variablen
define('LFC_FC_IDENT', 2);  // Slot-Aggregation über frei wählbare Ident-Muster

// Betriebsart temperaturabhängiger Geräte (separate Prognose)
define('LFC_WP_HEAT', 0);   // nur Heizen   → kWh = a + b·Heizgrad
define('LFC_WP_COOL', 1);   // nur Kühlen   → kWh = a + c·Kühlgrad
define('LFC_WP_BOTH', 2);   // Heizen+Kühlen → V-Kurve a + b·Heizgrad + c·Kühlgrad

// Pegel-Nachführung der temperaturabhängigen Geräte (Build 168): Median von Ist/Regression der letzten Tage,
// nur Tage der letzten LFC_WP_LEVEL_WINDOW Tage mit mindestens 2 kWh erwartetem Verbrauch, mindestens 2 Tage nötig.
define('LFC_WP_LEVEL_DAYS',   3);     // so viele jüngste Tage gehen ein
define('LFC_WP_LEVEL_WINDOW', 7);     // nicht älter als so viele Tage
define('LFC_WP_LEVEL_MIN',    0.7);   // Faktor nach unten begrenzt
define('LFC_WP_LEVEL_MAX',    1.6);   // Faktor nach oben begrenzt

// Logging-Level
define('LFC_LOG_OFF',     0);
define('LFC_LOG_BASIC',   1);
define('LFC_LOG_VERBOSE', 2);

// Tagtypen
define('LFC_DT_WORK', 0);   // Werktag (Mo–Fr, kein Feiertag)
define('LFC_DT_SAT',  1);   // Samstag
define('LFC_DT_SUN',  2);   // Sonntag / Feiertag

// Zeitliche Auflösung (Minuten je Slot). 60 = stündlich (robust über
// AC_GetAggregatedValues), <60 = aus Rohwerten integriert (AC_GetLoggedValues).

// Gemeinsamer Lizenz-Prüfbaustein des NRG-Stack (identische Datei in jedem Modul, Vorlage pflegt das EMS).
require_once __DIR__ . '/../libs/NRGLicense.php';

class Lastprognose extends IPSModule
{
    /** Zwischenspeicher der Lizenzprüfung: [Zeitpunkt, Ergebnis] (60 s, wird in ApplyChanges verworfen). */
    private $licCache = null;
    // Request-lokaler Cache der Prognosetemperaturen [0=>heute,1=>morgen,2=>übermorgen]
    private $fcTempCache = null;
    /** Erkannte Wallboxen (Opt-in), request-lokal — Erkennung läuft höchstens einmal je Ausführung. */
    private $wallboxCache = null;
    // Request-lokaler Cache der automatisch erkannten Einheiten je Variable
    private $unitCache = [];
    // Als Zähler archivierte Variablen (Aggregationstyp „Zähler“), request-lokal: Variable => bool (Build 205).
    private $counterCache = [];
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
    // Ereignisse für das k-NN-Lernmaterial (Lookback-Tiefe), request-lokal — computeForecast() läuft je Rebuild fünfmal.
    // Im Formular gewählte, noch nicht gespeicherte Werte (Name => Wert), nur während PreviewSelection().
    private $formOverride = [];
    // Automatisch erkannter Hausverbrauch (MeterHub, Funktion 'house'), request-lokal — getDayProfile() läuft hunderte Male je Rebuild.
    private $consumptionCache = null;
    // Major des MHUB_GetFunctions-/MHUBV_GetFunctions-Vertrags, den wir lesen; abweichende Major → Zähler nicht verwenden.
    private const METERHUB_MAJOR = 1;
    private $poolEvents = null;
    // Anzahl der im letzten computeForecast() wegen Sondereffekt zurückgestellten Kandidatentage — für die Status-Zeile.
    private $poolExcluded = 0;
    // Temperaturabhängige Geräte (Build 152): Tageshistorie je Variable und Regressionsmodell je Variable|Modus, request-lokal.
    private $wpHistCache = [];
    // Tagesprofile je Variable|Tagesbeginn, request-lokal (Build 211).
    private $dayProfileCache = [];
    private $wpModelCache = [];
    // Pegelfaktor je Variable|Modus (Build 168): ['f' => Faktor, 'n' => Anzahl der eingegangenen Tage], request-lokal.
    private $wpLevelCache = [];
    // Geräte, deren Archivwerte unplausibel sind (z. B. Zählerstand statt Leistung): Variable => ['median' => kWh/Tag, 'cap' => kWh/Tag].
    private $wpRejected = [];
    // Größter Tagesverbrauch (kWh) der Hauptverbrauchsvariable über die Lookback-Tiefe, request-lokal (false = nicht ermittelt).
    private $maxDayKwhCache = null;
    // Grundlast-p50 je Offset aus dem letzten computeForecast() (vor dem Geräteanteil) — für die Residuen-Basis im Snapshot.
    private $baseP50 = [];
    // Eingaben der letzten Berechnung je Offset (Journal, Build 202): Vorhersagetemperatur samt Quelle, Tagtyp, Anwesenheit, Nachbarn, Pegel.
    private $fcInputs = [];
    // Quelle der Vorhersagetemperatur aus buildForecastTemps(): 'owm' | 'pvf' | 'daily' | 'ident' | '' (nichts geliefert).
    private $fcTempSource = '';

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
    // PFLICHT-CHECK-Rückstand behoben (13.09.2026): der Sondereffekt-
    // Ausschluss (Punkt 3) war seit der Einführung fehlerhaft (schloss
    // ALLE Tage aus statt nur die betroffenen) und wurde erst mit dem
    // EMS-Events-Wrapper-Fix zuverlässig — Wortlaut entsprechend geschärft.
    private const NEWS_VERSION = '0.31 (Build 210)';
    private const NEWS_ITEMS = [
        '📊 Improved: measured values from the archive. Symcon\'s hourly and daily archive values are unreliable for power variables that are compacted to one value per minute (the daily value up to 30 % too high, single hours more than 10 % off). The module now reads the 5-minute values (hourly profiles of the house consumption, the largest daily consumption, unit detection) and the hourly mean for daily means such as the outdoor temperature. Nothing to do; if the 5-minute values are missing, it falls back to the old values.',
        '🔑 New: test licenses with an expiry date. Only relevant for plants above 30 kWp / 30 kW: such a key is valid until the date it names, and the form shows that date. All NRG-Stack modules on this Symcon should be up to date, otherwise a test key may be reported as invalid.',
        '📏 Fixed: the automatic unit detection (W/kW, and Wh/kWh for counters). It looked only at the last 7 days; a W variable that stayed under 100 W for a week (for example a PV power under snow, dark weeks, a holiday) was read as kW and the values came out 1000 times too large. Now the whole last year counts, and the suffix of the presentation (Symcon 9.1) is read as well. Nothing to do; if you choose the unit by hand, nothing changes for you.',
        '📟 New: energy counters as a source. House consumption, the deduction list and the devices may now be an energy counter (Wh or kWh) instead of a power, if the archive stores the variable with the aggregation type “Counter”. The module detects the unit, uses the hourly values (5-minute values at a finer grid) and warns if an energy counter is archived as a normal value. Nothing changes for power variables.',
        '🔌 Form: the loads to subtract (wallbox, battery charging) now have their own section “Loads to subtract”, directly after the data sources. Until now they sat in the same section as the outdoor temperature and looked as if the temperature belonged to them. Nothing changes in how the fields work; saved values stay.',
        '📒 New: forecast journal and the panel “Forecast accuracy (journal)”. The module now keeps one entry per day for up to a year (forecast, what it knew at that moment, measured consumption) and evaluates it: bias and error over 7, 30 and 365 days, by outdoor temperature and by cause (weather, devices, base load). Other modules read it with LFC_GetAccuracy and LFC_GetJournal. The forecast itself does not change.',
        '🔌 Fixed: deduction list. Only positive values are subtracted from the house consumption now; a negative value (reversed sign, feed-in, noise around 0) used to ADD load and made the learned base load too high. Negative values count as 0.',
        '🔑 New: license for commercial use. If the plant (taken from the PV forecast module, otherwise from the EMS) is above 30 kWp PV power or 30 kW inverter power, it counts as commercial: a notice appears at the top of this form, and after a 30-day trial the forecast pauses (it returns empty data with licensed = false) until a license key is entered. Up to 30 kWp / 30 kW nothing changes, the module stays free for private use. One key is valid for the whole NRG-Stack; enter it in any module under “About this module”.',
        '🔤 Form: shorter field labels – the explanation now sits in its own line below the field instead of being cut off in the label (house consumption, presence, location, heating and cooling limit, devices …). Nothing changes in how the fields work.',
        '🏷️ Readable type in the object tree (German console): the module shows its full NRG-Stack name instead of the bare identifier.',
        '📈 New: the heat pump/air conditioning follows the last days. The temperature regression knows only the outdoor temperature; in a cold spell the devices consumed up to twice what it expected (on the live system: about a third too low over the last 7 days), and the forecast, especially at night, stayed far too low. Now the daily kWh of each device is multiplied by a level factor: median of actual/regression over the last 3 days, limited to ×0.7 … ×1.6, the same factor for all forecast days. Without at least 2 usable recent days nothing changes. Backtest on the live system (21 days): error of the daily amount 22 % → 15 %, bias of the last 7 days −32 % → −9 %. The status line shows the factor; the new switch under “Temperature-dependent devices” turns it off. The contract is unchanged (kwhWp and the profiles simply contain the factor).',
        '🌍 New: the module is now bilingual (German/English): form, status lines, messages and notices follow the Symcon language. Variables that already exist keep their names; newly created variables are named in the current language.',
        '🪟 New: choose the form layout yourself: in the new “Form: layout” panel (at the bottom, above the forum notice) you set for each section whether it is expanded, collapsed or hidden when the form opens, and at which position it appears. Symcon does not remember expanding and collapsing by itself, so your choice applies every time the form opens. Hidden sections keep working, only their display is missing; “Reset to default” puts everything back.',
        '🌡️ Heat pump and air conditioning now in the forecast (feedback from the EMS, live measurement on Dietmar’s house): until now the forecast contained only the base load, and the devices from the list “Temperature-dependent devices” ran separately in the variables “LFC_WPkWh…”. Now the forecast is base load PLUS devices: daily kWh from the temperature regression, daily profile from the days with a similar temperature, uncertainty band from the spread of the regression. The devices are subtracted automatically when learning the base load. If you do not want this, switch off the new switch under “Temperature-dependent devices”. New, additive fields in the forecast: wpIncluded, kwhBase, kwhWp, base, wp.',
        '🔗 Temperature forecast automatically from PVPrognose (Open-Meteo) when there is no OpenWeatherData instance with an hourly forecast, instead of falling back to the seasonal normal right away. The status line shows where the temperature comes from.',
        '🔗 House consumption automatically: if the field “House consumption” stays empty and there is exactly one MeterHub meter with the function “house consumption” (measured power, archived, current), the load forecast takes over its power itself — the form shows the meter and the variable. With several meters nothing is guessed, and your own variable always takes precedence. An existing setting stays unchanged.',
        '🔗 Form: what is detected automatically is no longer shown as an empty input field. With exactly one OpenWeatherData instance and an empty field, the field is hidden and the instance is shown as “🔗 taken over automatically” with the daily means received. The unit (W/kW) shows for each variable where it comes from; the field for overriding it sits collapsed under “Set unit yourself” and only opens where the automatic detection is unsure. Your own entries (✏️) take precedence, and the lines follow the selection immediately. The house consumption is not determined automatically and always remains an input field.',
        '🧹 Special days stay out of the learning material: with an NRG-Stack EMS, days on which an external intervention distorted the consumption (e.g. Grid Rewards or boost charging, §14a load limitation) are no longer used for the similar-days search, instead of only being removed from the forecast accuracy. Events that only affect the PV generation (negative price) do not count here. If the clean history is not enough for k neighbours, special days are used to fill up. Without an EMS nothing changes.',
        '🔎 New in the form: status lines show live what was detected automatically and which values are taken over — the archive, the unit per power variable (with source: profile suffix or order of magnitude), the OpenWeatherData instance with the daily means received, detected wallboxes and the EMS link. If it says ⚠️ or ⛔ there, the line tells you what to do.',
        '🔌 New, optional: wallboxes of the NRG-Stack hubs (ChargerHub/OCPPHub) can now be subtracted from the house load automatically — switch under “Loads to subtract”, off by default. Each wallbox is subtracted only once, even if it can be reached through both hubs; what was detected is shown in the status line. Remove wallboxes already entered by hand from the list.',
        'The warning “without a new measured value” now counts from the last update instead of the last value change — a regularly reported but permanently constant power (e.g. an unused wallbox at 0 W) no longer triggers it by mistake.',
        'Daylight saving time change (25 Oct / 28 Mar): historic changeover days now enter the forecast by wall clock at 15/30-minute resolution instead of being shifted by up to half an hour; the forecast itself has 96 wall-clock slots as always.',
        'At the change of day, the stored days are shifted on at midnight, so that even direct readers of the forecast variables no longer see yesterday’s curve as “today”.',
    ];

    // ----------------------------------------------------------------
    //  Modul-Lebenszyklus
    // ----------------------------------------------------------------

    /** Gemerkte Übersetzungen: Symcons Translate() liest bei jedem Aufruf die locale.json (SUITE.md Stolperstein 24). */
    private static $textMerkliste = [];

    /**
     * Text in der Sprache der Konsole. Die Quelltexte im Code sind Englisch, die deutsche Fassung steht in
     * locale.json. Jeder Text fragt Symcon höchstens einmal je Prozess; mit Argumenten wie sprintf (%s, %d, %%).
     * Formulartexte (caption/label) übersetzt die Konsole selbst (Store-Review, SUITE.md Punkt 25) — t() ist für
     * Texte mit eingesetzten Werten, Meldungen, Variablennamen und Statuszeilen.
     */
    /** Dezimalzahl mit einer Nachkommastelle in der Schreibweise der Sprache (locale.json übersetzt „.“ zu „,“). */
    private function num(float $v): string
    {
        return number_format($v, 1, $this->t('.'), '');
    }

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

        // ── Allgemein ───────────────────────────────────────────────
        $this->RegisterPropertyBoolean('LFC_Active',         false);
        $this->RegisterPropertyInteger('LFC_IntervalHours',  6);
        $this->RegisterPropertyInteger('LFC_Log_Level',      LFC_LOG_BASIC);

        // ── Datenquellen (Archiv) ───────────────────────────────────
        // Hauptverbrauch als LEISTUNG (W) — z.B. EMS_HousePower.
        $this->RegisterPropertyInteger('VAR_Consumption',    0);
        // Einheit der Leistungsvariablen: 0=W, 1=kW, 2=automatisch je Variable.
        $this->RegisterPropertyInteger('LFC_PowerUnit',      2);
        // Optional abzuziehende Verbraucher (WP, Wallbox …) als Liste.
        $this->RegisterPropertyString('ExcludeVars',         '[]');
        // Opt-in: Wallboxen der NRG-Stack-Hubs (ChargerHub/OCPPHub) über deren Vertrag erkennen und
        // ihre Ladeleistung von der Hauslast abziehen (zusätzlich zur manuellen Liste). Standard AUS:
        // Ob die Verbrauchsvariable die Ladeleistung enthält, weiß nur der Nutzer.
        $this->RegisterPropertyBoolean('LFC_AutoWallboxes',  false);
        // Außentemperatur (Historie, °C).
        $this->RegisterPropertyInteger('VAR_TempHistory',    0);
        // Anwesenheit (bool/0..1), Historie.
        $this->RegisterPropertyInteger('VAR_Presence',       0);
        // Invertierte Logik: Variable meldet ABwesenheit statt Anwesenheit.
        $this->RegisterPropertyBoolean('LFC_PresenceInvert', false);

        // ── Prognose-Eingaben (Zukunft) ─────────────────────────────
        // Quelle der Vorhersagetemperatur. Bewusst modul-agnostisch:
        //   0 = Tagesmittel-Variablen (portabel, keine Abhängigkeit)
        //   1 = Slot-Aggregation über Ident-Muster (z.B. OWM/DWD)
        $this->RegisterPropertyInteger('LFC_TempFcMode',     0);
        // Auto-Modus: konkrete OpenWeatherData-Instanz (0 = erste automatisch).
        $this->RegisterPropertyInteger('LFC_OwmInstance',    0);

        // Modus 0: je eine Tagesmittel-Variable.
        $this->RegisterPropertyInteger('VAR_TempFc_D0',      0);
        $this->RegisterPropertyInteger('VAR_TempFc_D1',      0);
        $this->RegisterPropertyInteger('VAR_TempFc_D2',      0);
        // Horizont-Erweiterung 3→5 Tage (20.08.2026).
        $this->RegisterPropertyInteger('VAR_TempFc_D3',      0);
        $this->RegisterPropertyInteger('VAR_TempFc_D4',      0);

        // Modus 1: Eltern-Objekt + Ident-Muster der Slot-Variablen.
        // Platzhalter %d / %02d wird durch den Slot-Index ersetzt.
        $this->RegisterPropertyInteger('LFC_FcParentID',     0);
        $this->RegisterPropertyString('LFC_FcTempIdentLow',  '');
        $this->RegisterPropertyString('LFC_FcTempIdentHigh', '');
        $this->RegisterPropertyString('LFC_FcTimeIdent',     '');
        $this->RegisterPropertyInteger('LFC_FcStartIndex',   0);
        $this->RegisterPropertyInteger('LFC_FcCount',        40);

        // Geplante Anwesenheit (bool/0..1); leer = aktueller Zustand.
        $this->RegisterPropertyInteger('VAR_PresenceFc',     0);

        // ── Modellparameter ─────────────────────────────────────────
        $this->RegisterPropertyInteger('LFC_LookbackDays',   365);
        $this->RegisterPropertyInteger('LFC_K',              12);
        $this->RegisterPropertyFloat(  'LFC_Latitude',       49.0);
        $this->RegisterPropertyFloat(  'LFC_HDD_Base',       15.0);
        // Zeitliche Auflösung in Minuten je Slot (60/30/15).
        $this->RegisterPropertyInteger('LFC_Resolution',     60);
        // Bundesland-Kürzel für regionale Feiertage ('' = nur bundesweite).
        $this->RegisterPropertyString('LFC_State',           '');

        // ── Temperaturabhängige Geräte (optional, separate Prognose) ─
        // Liste je Gerät: { "PowerVar": <id>, "Mode": 0=Heizen|1=Kühlen|2=beides }.
        $this->RegisterPropertyString('WPDevices',           '[]');
        // Wärmepumpe/Klima (WPDevices) in p10/p50/p90/mean/kwh einrechnen: Grundlast (ohne die Geräte gelernt) + Geräte-Prognose
        // aus Temperaturregression und Tagesprofil. Aus = Verhalten wie vor Build 152 (nur Grundlast, Geräte getrennt in LFC_WPkWh*).
        $this->RegisterPropertyBoolean('LFC_WPInForecast',   true);
        // Pegel der Geräte an die letzten Tage anpassen (Build 168): Standard AN, weil die Regression nur die Außentemperatur kennt.
        $this->RegisterPropertyBoolean('LFC_WPLevel',        true);
        $this->RegisterPropertyFloat('LFC_CDD_Base',         22.0);
        // Legacy-Einzelfeld (vor 0.3) — bleibt als Fallback erhalten.
        $this->RegisterPropertyInteger('VAR_WP_Power',       0);

        // ── Ausgabe-Variablen ───────────────────────────────────────
        $this->ensureNrgPercentProfile();
        $this->RegisterVariableString('LFC_Today',     $this->t('Forecast today (JSON)'),     '', 10);
        $this->RegisterVariableString('LFC_Tomorrow',  $this->t('Forecast tomorrow (JSON)'),    '', 20);
        $this->RegisterVariableString('LFC_DayAfter',  $this->t('Forecast day after tomorrow (JSON)'),'', 30);
        $this->RegisterVariableFloat( 'LFC_kWhToday',     $this->t('Expected today (kWh)'),    '~Electricity', 40);
        $this->RegisterVariableFloat( 'LFC_kWhTomorrow',  $this->t('Expected tomorrow (kWh)'),   '~Electricity', 50);
        $this->RegisterVariableFloat( 'LFC_kWhDayAfter',  $this->t('Expected day after tomorrow (kWh)'),'~Electricity', 60);
        // Horizont-Erweiterung 3→5 Tage (20.08.2026): neue Idents für Tag 3/4,
        // bestehende Today/Tomorrow/DayAfter bewusst unverändert (Archivhistorie).
        $this->RegisterVariableString('LFC_Day3',      $this->t('Forecast in 3 days (JSON)'), '', 65);
        $this->RegisterVariableString('LFC_Day4',      $this->t('Forecast in 4 days (JSON)'), '', 68);
        $this->RegisterVariableFloat( 'LFC_kWhDay3',      $this->t('Expected in 3 days (kWh)'), '~Electricity', 63);
        $this->RegisterVariableFloat( 'LFC_kWhDay4',      $this->t('Expected in 4 days (kWh)'), '~Electricity', 66);
        $this->RegisterVariableFloat( 'LFC_WPkWhToday',   $this->t('Expected heat pump/AC today (kWh)'),     '~Electricity', 70);
        $this->RegisterVariableFloat( 'LFC_WPkWhTomorrow',$this->t('Expected heat pump/AC tomorrow (kWh)'),    '~Electricity', 71);
        $this->RegisterVariableFloat( 'LFC_WPkWhDayAfter',$this->t('Expected heat pump/AC day after tomorrow (kWh)'),'~Electricity', 72);
        $this->RegisterVariableFloat( 'LFC_WPkWhDay3',    $this->t('Expected heat pump/AC in 3 days (kWh)'),'~Electricity', 73);
        $this->RegisterVariableFloat( 'LFC_WPkWhDay4',    $this->t('Expected heat pump/AC in 4 days (kWh)'),'~Electricity', 74);
        $this->RegisterVariableString('LFC_Status',    'Status',                    '', 80);
        $this->RegisterVariableInteger('LFC_LastUpdate',$this->t('Last calculation'),        '~UnixTimestamp', 90);
        $this->RegisterVariableFloat( 'LFC_ErrorMAPE', $this->t('Forecast error |Ø| (%)'),    'NRG.Percent', 92);
        $this->RegisterVariableString('LFC_Accuracy',  $this->t('Forecast accuracy (planned vs. actual)'),'', 94);

        // ── Timer ───────────────────────────────────────────────────
        // Tages-Snapshots der Prognose (für spätere Soll-vs-Ist-Kontrolle je Tag)
        $this->RegisterAttributeString('LFC_Snapshots', '');
        // Prognose-Journal (Build 202): je Tag Soll, Eingaben und Ist, bis zu einem Jahr (siehe journalRecord/journalComplete).
        $this->RegisterAttributeString('LFC_Journal', '');
        // Empirische Quantile der Prognosefehler (Ist/Soll) für Band/Korrektur.
        $this->RegisterAttributeString('LFC_Residuals', '');
        // 0 = aus (Band aus k-NN-Nachbarn), 1 = Band aus Residuen,
        // 2 = Band + Bias-Korrektur aus Residuen.
        $this->RegisterPropertyInteger('LFC_ResidualMode', 0);

        $this->RegisterTimer('LFC_RebuildTimer', 0, 'LFC_Rebuild($_IPS[\'TARGET\']);');
        // Tageswechsel: gespeicherte Tage um Mitternacht verschieben (siehe RollDay()).
        $this->RegisterPropertyString('FormLayout', '[]');
        $this->RegisterPropertyBoolean('FormLayoutDefault', false);
        $this->RegisterTimer('LFC_DayRollTimer', 0, 'LFC_RollDay($_IPS[\'TARGET\']);');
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

        // Verbund-Verbindungen live sichtbar machen (SUITE.md „Formular-Konvention",
        // Statuszeilen): je automatischer Erkennung eine live berechnete Zeile.
        $lines = $this->connectionStatusLines();
        foreach ($lines as $name => $caption) {
            $this->patchElementByName($form['elements'], $name, ['caption' => $caption, 'color' => $this->lineColor($caption)]);
        }
        // Wert kommt automatisch (🔗) und das Feld ist leer: Eingabefeld ausblenden statt leer stehen
        // lassen (SUITE.md „Eingabefeld ersetzen"); eigene Angabe (✏️) bleibt sichtbar und hat Vorrang.
        // Der automatische Wert wird nie ins Feld geschrieben.
        if (strpos($lines['ConnStatusOwm'], '🔗') === 0 && $this->ReadPropertyInteger('LFC_OwmInstance') === 0) {
            $this->patchElementByName($form['elements'], 'LFC_OwmInstance', ['visible' => false]);
            // Wird ein Feld per Code ausgeblendet, geht seine Erklärung mit (SUITE.md „Einheitliche Formular-Optik“)
            $this->patchElementByName($form['elements'], 'LFC_OwmInstanceHint', ['visible' => false]);
        }
        // Hausverbrauch: kommt er automatisch (🔗), liegt das Auswahlfeld eingeklappt unter „Eigene Variable
        // stattdessen verwenden" (bewusstes Überschreiben ist gewollt — der Zähler kann eine andere Größe
        // erfassen als der Nutzer meint); in allen anderen Zuständen (✏️/⚠️/⛔) ist es aufgeklappt.
        $this->patchElementByName($form['elements'], 'ConsumptionOverridePanel', ['expanded' => strpos($lines['ConnStatusConsumption'], '🔗') !== 0]);
        // Einheit: die Erkennung über Größenordnung kann bei großen kW-Anlagen irren, deshalb bleibt ein
        // bewusstes Überschreiben möglich — das Feld liegt in einem eingeklappten Panel „Einheit selbst
        // festlegen"; nur wo die Automatik nichts Sicheres liefert (⚠️) oder eine eigene Angabe gilt (✏️),
        // ist es aufgeklappt.
        $unitOpen = (strpos($lines['ConnStatusUnit'], '⚠️') === 0 || strpos($lines['ConnStatusUnit'], '✏️') === 0);
        $this->patchElementByName($form['elements'], 'UnitOverridePanel', ['expanded' => $unitOpen]);

        // Güte-Panel aus dem Journal (Build 202): reine Anzeige der gespeicherten Werte
        foreach ($this->journalFormLines() as $name => $patch) {
            $this->patchElementByName($form['elements'], $name, $patch);
        }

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
                    ['type' => 'Button', 'caption' => 'Got it – don’t show again', 'onClick' => 'LFC_DismissForumHint($id);'],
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
    private const FACH_PANELS = ['allgemein' => 'PanelAllgemein', 'daten' => 'PanelDaten', 'abzug' => 'PanelAbzug', 'temperatur' => 'PanelTemperatur', 'anwesenheit' => 'PanelAnwesenheit', 'modell' => 'PanelModell', 'geraete' => 'PanelGeraete', 'guete' => 'PanelGuete'];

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
                ['type' => 'Button', 'caption' => '↩️ Reset to default', 'onClick' => 'echo LFC_ResetFormLayout($id);'],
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

    /** onChange von Einheit und OpenWeatherData-Auswahl: Statuszeile live nachziehen (SUITE.md „Zeile folgt der Auswahl"). */
    public function PreviewSelection(string $prop, int $value): void
    {
        $lineFor = [
            'LFC_PowerUnit'   => ['ConnStatusUnit'],
            'LFC_OwmInstance' => ['ConnStatusOwm'],
            // Der Hausverbrauch bestimmt auch, was Archiv-Zeile und Einheiten-Zeile prüfen.
            'VAR_Consumption' => ['ConnStatusConsumption', 'ConnStatusArchive', 'ConnStatusUnit'],
        ];
        if (!isset($lineFor[$prop])) { return; }
        $this->formOverride[$prop] = $value;
        $lines = $this->connectionStatusLines();
        foreach ($lineFor[$prop] as $name) {
            $this->UpdateFormField($name, 'caption', $lines[$name]);
            $this->UpdateFormField($name, 'color', $this->lineColor($lines[$name]));
        }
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
            'ConnStatusArchive'  => 'archiveStatusLine',
            'ConnStatusConsumption' => 'consumptionStatusLine',
            'ConnStatusUnit'     => 'unitStatusLine',
            'ConnStatusOwm'      => 'owmStatusLine',
            'ConnStatusWallbox'  => 'wallboxStatusLine',
            'ConnStatusEms'      => 'emsStatusLine',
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

    /**
     * Hausverbrauch-Variable, die das Modul tatsächlich verwendet: die eigene Angabe (Property, Vorrang) oder —
     * nur bei leerem Feld — der Leistungszähler eines MeterHub mit Funktion „Hausverbrauch“ (siehe
     * detectedConsumption()). 0 = keine. $selected = im Formular gewählter, noch nicht gespeicherter Wert.
     */
    private function consumptionVar(?int $selected = null): int
    {
        $p = $selected ?? $this->ReadPropertyInteger('VAR_Consumption');
        if ($p > 0) { return $p; }
        return $this->detectedConsumption()['varID'];
    }

    /**
     * Zuordnungen mit Funktion 'house' aus den MeterHub-Verträgen (MHUB_GetFunctions, MHUBV_GetFunctions; hinter
     * function_exists — ohne MeterHub bleibt alles wie bisher). Der Vertrag liefert einen JSON-String
     * {contractVersion, ready?, assignments[]}; ein Zähler im Neuladen meldet ready=false und wird übersprungen.
     * protected = Testnaht des Prüfstands.
     */
    protected function hubHouseMeters(): array
    {
        $out = [];
        foreach (['MHUB' => 'MeterHub', 'MHUBV' => $this->t('MeterHub (virtual)')] as $prefix => $hub) {
            $fn = $prefix . '_GetFunctions';
            if (!function_exists($fn)) { continue; }
            foreach (IPS_GetInstanceList() as $iid) {
                $m = @IPS_GetModule(IPS_GetInstance($iid)['ModuleInfo']['ModuleID']);   // @: Instanzen ohne geladenes Modul melden sonst eine Warnung ins Formular
                if (($m['Prefix'] ?? '') !== $prefix) { continue; }
                $raw = @$fn($iid);
                $c = is_string($raw) ? json_decode($raw, true) : $raw;
                if (!is_array($c) || ($c['ready'] ?? true) === false) { continue; }
                foreach ((array)($c['assignments'] ?? []) as $a) {
                    if (is_array($a) && ($a['function'] ?? '') === 'house') {
                        $a['_hub'] = $hub; $a['_instance'] = $iid; $a['_contract'] = (string)($c['contractVersion'] ?? '1.0');
                        $out[] = $a;
                    }
                }
            }
        }
        return $out;
    }

    /**
     * Automatisch erkannter Hausverbrauch: NUR ein gemessener Hauslast-Zähler eines MeterHub (Funktion 'house'),
     * dessen Leistung (W) archiviert und aktuell ist. Bewusst nichts anderes: das abgeleitete EMS_HousePower
     * (PV + Batterie − Netz − Wallbox) ist keine Messung und erst kurz archiviert; „Last gesamt“ des InverterHub
     * ist je Hersteller nicht die Hauslast. Mehrere brauchbare Zähler werden nicht geraten (state 'ambiguous').
     *
     * @return array{varID:int,state:string,usable:array,issues:array} state: auto | ambiguous | unusable | none
     */
    private function detectedConsumption(): array
    {
        if ($this->consumptionCache !== null) { return $this->consumptionCache; }
        $out = ['varID' => 0, 'state' => 'none', 'usable' => [], 'issues' => []];
        $aid = (int)$this->getArchiveID();
        $seen = [];
        foreach ($this->hubHouseMeters() as $a) {
            $pid   = (int)($a['powerID'] ?? 0);
            $label = trim((string)($a['label'] ?? '')) !== '' ? trim((string)$a['label']) : IPS_GetName((int)$a['_instance']);
            $e = ['label' => $label, 'hub' => $a['_hub'], 'instance' => (int)$a['_instance'], 'powerID' => $pid, 'contract' => $a['_contract']];
            $slot = (string)($a['slot'] ?? '');
            $major = (int)explode('.', (string)$a['_contract'])[0];
            if ($major !== self::METERHUB_MAJOR) {
                $reason = $this->t('Contract %s is not supported (major %d expected) – check for a module update', $a['_contract'], self::METERHUB_MAJOR);
            } elseif (!in_array($slot, ['total', 'main'], true)) {
                $reason = $this->t('only a partial value of one phase (%s), not the total house consumption', $slot);
            } elseif ($pid <= 0 || !IPS_VariableExists($pid)) {
                $reason = $this->t('power variable missing');
            } elseif (array_key_exists('measured', $a) && $a['measured'] === false) {
                $reason = $this->t('power not measured');
            } elseif (array_key_exists('energyMeasured', $a) && $a['energyMeasured'] === false) {
                // Nur der echte MeterHub liefert es (Zählerstand aus der Leistung hochgerechnet, z. B. blue'Log): laut
                // Vertragsbesitzer nicht als Hausverbrauch-Lernmaterial nehmen. Fehlt das Feld, gilt „gemessen“.
                $reason = $this->t('meter reading extrapolated, not measured');
            } elseif ($aid <= 0 || !$this->isLogged($aid, $pid)) {
                $reason = $this->t('power not archived');
            } else {
                $v = IPS_GetVariable($pid);
                $age = time() - max((int)$v['VariableUpdated'], (int)$v['VariableChanged']);
                $reason = ($age > 48 * 3600) ? $this->t('for %s days without a new measured value', $this->num($age / 86400)) : '';
                if ($reason === '') { $reason = $this->consumptionSignReason($aid, $pid); }
            }
            if ($reason !== '') { $e['reason'] = $reason; $out['issues'][] = $e; continue; }
            if (isset($seen[$pid])) { continue; }    // dieselbe Variable über zwei Wege gemeldet
            $seen[$pid] = true;
            $out['usable'][] = $e;
        }
        if (count($out['usable']) === 1) {
            $out['varID'] = $out['usable'][0]['powerID'];
            $out['state'] = 'auto';
        } elseif (count($out['usable']) > 1) {
            $out['state'] = 'ambiguous';
        } elseif (count($out['issues']) > 0) {
            $out['state'] = 'unusable';
        }
        return $this->consumptionCache = $out;
    }

    /**
     * Sicherheitsnetz gegen ein falsch geführtes Vorzeichen: Der Vertrag legt für function='house' nicht fest,
     * ob Verbrauch positiv oder negativ ist. Ein verkehrtes Vorzeichen würde das Lernmaterial (365 Tage) still
     * verkehren. Deshalb wird ein Zähler nur automatisch genommen, wenn seine Stundenwerte der letzten 7 Tage wie
     * eine Hauslast aussehen: Median deutlich über 0 und höchstens ein Fünftel der Werte negativ. Zu wenige
     * Archivdaten (< 12 Stundenwerte) gelten als „nicht prüfbar“ — dann nicht raten. '' = plausibel.
     */
    private function consumptionSignReason(int $aid, int $pid): string
    {
        $rows = $this->hourlyRowsQuiet((int)$aid, (int)$pid, (int)strtotime('-7 days'), (int)$this->clampEnd(time()));
        $vals = [];
        if (is_array($rows)) {
            foreach ($rows as $r) { if (isset($r['Avg'])) { $vals[] = (float)$r['Avg']; } }
        }
        $n = count($vals);
        if ($n < 12) {
            return $this->t('Sign cannot be checked: fewer than 12 hourly values of the last 7 days in the archive');
        }
        sort($vals);
        $median = ($n % 2) ? $vals[intdiv($n, 2)] : ($vals[$n / 2 - 1] + $vals[$n / 2]) / 2;
        $negShare = count(array_filter($vals, function ($x) { return $x < 0; })) / $n;
        if ($median < 0) {
            // Vertrag (MeterHub-Sitzung, SUITE.md „Vorzeichen-Konvention MHUB/MHUBV“): für function='house' gilt + = Verbrauch.
            // Dauerhaft negativ ist eine falsch gestellte Richtung am Zähler, kein Messwert — nicht still umdrehen, melden.
            return $this->t('House consumption permanently negative (median of the last 7 days %s), check the direction at the meter', $this->num($median));
        }
        if ($median == 0) {
            return $this->t('Sign unclear: the median of the last 7 days is 0 (a house load should be positive on average)');
        }
        if ($negShare > 0.2) {
            return $this->t('Sign unclear: %d %% of the hourly values are negative', round($negShare * 100));
        }
        return '';
    }

    /** Hausverbrauch: eigene Variable (✏️), automatisch von einem MeterHub-Zähler (🔗) oder nichts (⚠️/⛔). */
    private function consumptionStatusLine(): string
    {
        $sel = $this->selectedInt('VAR_Consumption');
        $det = $this->detectedConsumption();
        $meter = function (array $e) { return $this->t('MeterHub “%s” (#%d)', $e['label'], $e['instance']); };

        if ($sel > 0) {
            if (!IPS_VariableExists($sel)) {
                return $this->t('⚠️ House consumption: the chosen variable #%d does not exist.', $sel);
            }
            $line = $this->t('✏️ House consumption: own variable “%s” (#%d), takes precedence over the automatic detection.', IPS_GetName($sel), $sel);
            if ($det['state'] === 'auto' && $det['varID'] !== $sel) {
                $line .= ' ' . $this->t('For comparison: %s would supply the house consumption automatically (power #%d).', $meter($det['usable'][0]), $det['varID']);
            }
            return $line;
        }
        switch ($det['state']) {
            case 'auto':
                $e = $det['usable'][0];
                return $this->t('🔗 House consumption: taken over automatically from %s, function “house consumption”, contract MHUB %s – power “%s” (#%d), archived. If this meter does not capture what you mean by house consumption (e.g. with or without heat pump), choose your own variable below.',
                    $meter($e), $e['contract'], IPS_GetName($e['powerID']), $e['powerID']);
            case 'ambiguous':
                return $this->t('⚠️ House consumption: %d MeterHub meters with the function “house consumption” found (%s) – none is guessed, please choose the variable yourself below.',
                    count($det['usable']), implode(', ', array_map(function ($e) { return $this->t('“%s” #%d', $e['label'], $e['instance']); }, $det['usable'])));
            case 'unusable':
                $parts = array_map(function ($e) { return $this->t('“%s” (#%d): %s', $e['label'], $e['instance'], $e['reason']); }, $det['issues']);
                return $this->t('⚠️ House consumption: MeterHub meters with the function “house consumption” found, but not usable – %s. Please choose the variable yourself below.', implode('; ', $parts));
            default:
                return $this->t('⛔ House consumption: required entry missing. There is no MeterHub meter with the function “house consumption” – please choose the power variable yourself below (e.g. the house consumption of your energy management).');
        }
    }

    /** Archiv-Control und Archivierung des Hauptverbrauchs. */
    private function archiveStatusLine(): string
    {
        $aid = (int)$this->getArchiveID();
        if ($aid <= 0) {
            return $this->t('⛔ Archive: no Archive Control instance found – without an archive there is no forecast.');
        }
        $head = $this->t('Archive: connected to “%s” (#%d, detected automatically)', IPS_GetName($aid), $aid);
        $vid = $this->consumptionVar($this->selectedInt('VAR_Consumption'));
        if ($vid <= 0) {
            return 'ℹ️ ' . $this->t('%s. The house consumption is not set yet (see below) – without it there is no forecast.', $head);
        }
        if (!IPS_VariableExists($vid)) {
            return '⛔ ' . $this->t('%s. The chosen house consumption variable #%d does not exist.', $head, $vid);
        }
        if (!$this->isLogged($aid, $vid)) {
            return '⛔ ' . $this->t('%s, but the house consumption “%s” (#%d) is not archived – please enable it in the archive.', $head, IPS_GetName($vid), $vid);
        }
        return '✅ ' . $this->t('%s. Taken over: history of the house consumption “%s” (#%d) for learning the daily profiles.', $head, IPS_GetName($vid), $vid);
    }

    /** Einheit (W/kW) je Leistungsvariable, mit Quelle der Erkennung. */
    private function unitStatusLine(): string
    {
        $mode = $this->selectedInt('LFC_PowerUnit');
        if ($mode === 0 || $mode === 1) {
            $txt = $this->t('✏️ Unit: fixed to %s (own setting, overrides the automatic detection) – applies to house consumption, deduction list and devices.', $mode === 1 ? 'kW' : 'W');
            $cnt = [];
            foreach (array_merge([$this->consumptionVar($this->selectedInt('VAR_Consumption'))], $this->excludeVarIds(), array_column($this->wpDevices(), 'var')) as $vid) {
                if ($vid > 0 && IPS_VariableExists($vid) && $this->isCounterVar($vid)) { $cnt[$vid] = $this->t('%s “%s” (#%d)', $this->t('Energy counter'), IPS_GetName($vid), $vid); }
            }
            if (count($cnt) > 0) {
                $txt .= "\n" . $this->t('Energy counters are then read as %s: %s', $mode === 1 ? 'kWh' : 'Wh', implode(', ', $cnt));
            }
            return $txt;
        }

        $entries = [];
        $cons = $this->consumptionVar($this->selectedInt('VAR_Consumption'));
        if ($cons > 0) { $entries[$cons] = $this->t('House consumption'); }
        foreach ($this->excludeVarIds() as $vid) { if (!isset($entries[$vid])) { $entries[$vid] = $this->t('Deduction'); } }
        foreach ($this->wpDevices() as $dev) { if (!isset($entries[$dev['var']])) { $entries[$dev['var']] = $this->t('Device'); } }
        if (count($entries) === 0) {
            return $this->t('ℹ️ Unit: no power variable selected yet – the unit (W/kW) is detected automatically per variable as soon as one is selected.');
        }

        $lines = [];
        $unsure = false;
        foreach ($entries as $vid => $role) {
            $name = $this->t('%s “%s” (#%d)', $role, IPS_VariableExists($vid) ? IPS_GetName($vid) : '?', $vid);
            if (!IPS_VariableExists($vid)) {
                $lines[] = $this->t('• %s: variable does not exist', $name);
                $unsure = true;
                continue;
            }
            if ($this->isCounterVar($vid)) {
                $cu = $this->autoCounterUnit($vid);
                $cunit = ($cu['factor'] == 1000.0) ? 'kWh' : (($cu['factor'] == 1000000.0) ? 'MWh' : 'Wh');
                if ($cu['source'] === 'profile') {
                    $lines[] = $this->t('• %s: energy counter in %s – from the profile suffix “%s”', $name, $cunit, $cu['detail']);
                } elseif ($cu['source'] === 'magnitude') {
                    $lines[] = $this->t('• %s: energy counter in %s – from the order of magnitude (largest daily consumption of the last 365 days %s)', $name, $cunit, $cu['detail']);
                } else {
                    $lines[] = $this->t('• %s: energy counter, kWh assumed – neither a profile suffix nor evaluable archive data; for a counter in Wh please set it manually above', $name);
                    $unsure = true;
                }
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

    /** Temperaturvorhersage: welche OpenWeatherData-Instanz, welche Werte kommen an. */
    private function owmStatusLine(): string
    {
        $mode = $this->ReadPropertyInteger('LFC_TempFcMode');
        if ($mode === LFC_FC_DAILY) {
            $n = 0;
            foreach (['VAR_TempFc_D0', 'VAR_TempFc_D1', 'VAR_TempFc_D2', 'VAR_TempFc_D3', 'VAR_TempFc_D4'] as $prop) {
                $vid = $this->ReadPropertyInteger($prop);
                if ($vid > 0 && IPS_VariableExists($vid)) { $n++; }
            }
            return ($n > 0)
                ? $this->t('✏️ Temperature forecast: mode “Daily-mean variables” – %d of 5 days own variables, OpenWeatherData is not used.', $n)
                : $this->t('⚠️ Temperature forecast: mode “Daily-mean variables”, but no variable chosen – the seasonal normal from the temperature archive applies.');
        }
        if ($mode === LFC_FC_IDENT) {
            $parent = $this->ReadPropertyInteger('LFC_FcParentID');
            return ($parent > 0 && IPS_ObjectExists($parent))
                ? $this->t('✏️ Temperature forecast: mode “Ident pattern” with parent object “%s” (#%d), OpenWeatherData is not used.', IPS_GetName($parent), $parent)
                : $this->t('⚠️ Temperature forecast: mode “Ident pattern”, but no parent object chosen – the seasonal normal from the temperature archive applies.');
        }

        $list = IPS_GetInstanceListByModuleID(LFC_OWM_GUID);
        $list = is_array($list) ? array_values($list) : [];
        $tempHist = $this->ReadPropertyInteger('VAR_TempHistory');
        $fallback = ($tempHist > 0 && IPS_VariableExists($tempHist))
            ? $this->t('the seasonal normal from the temperature archive applies')
            : $this->t('the heating limit temperature applies, because no outdoor temperature history is chosen either');

        if (count($list) === 0) {
            $pvf = $this->pvfTemperatures();
            if ($pvf !== null) { return $this->pvfTemperatureLine($pvf, ''); }
            return $this->t('ℹ️ Temperature forecast: no OpenWeatherData instance found – %s.', $fallback);
        }
        $sel = $this->selectedInt('LFC_OwmInstance');
        $owm = (int)$this->owmInstance($sel);
        $chosen = ($sel > 0 && $owm === $sel);
        $ignored = ($sel > 0 && !$chosen);
        $src = $this->t('OpenWeatherData “%s” (#%d)', IPS_GetName($owm), $owm);
        $head = $chosen
            ? $this->t('Temperature forecast: own choice %s, takes precedence over the automatic detection', $src)
            : $this->t('Temperature forecast: taken over automatically from %s', $src);

        $res = $this->aggregateForecastSlots($owm, LFC_OWM_IDENT_TIME, LFC_OWM_IDENT_MIN, LFC_OWM_IDENT_MAX, 0, LFC_OWM_MAX_SLOTS);
        $days = array_filter($res, function ($v) { return $v !== null; });
        $warn = '';
        if ($ignored) {
            $warn .= ' ' . $this->t('The chosen instance #%d is not an OpenWeatherData instance and is ignored – please choose again or clear it.', $sel);
        } elseif (count($list) > 1 && !$chosen) {
            $warn .= ' ' . $this->t('There are %d OpenWeatherData instances and none is chosen, so the first is taken – please choose the right one.', count($list));
        }
        if (count($days) === 0) {
            $pvf = $this->pvfTemperatures();
            if ($pvf !== null) { return $this->pvfTemperatureLine($pvf, IPS_GetName($owm)); }
            return $this->t('⚠️ %s, but without an hourly forecast – set “hourly_forecast_count” to at least 40 there (full 5-day horizon); until then: %s.', $head, $fallback) . $warn;
        }
        $sample = [];
        foreach ($days as $off => $t) { $sample[] = $this->tempSample((int)$off, (float)$t); }
        $line = $this->t('%s. Values: daily mean for %d of 5 days (%s).', $head, count($days), implode(', ', array_slice($sample, 0, 3)) . (count($sample) > 3 ? ' …' : '')) . $warn;
        return ($warn !== '' ? '⚠️ ' : ($chosen ? '✏️ ' : '🔗 ')) . $line;
    }

    /** Statuszeile, wenn die Temperaturvorhersage von der PVPrognose kommt. */
    private function pvfTemperatureLine(array $pvf, string $owmName): string
    {
        $sample = [];
        foreach ($pvf['days'] as $off => $t) {
            if ($t !== null) { $sample[] = $this->tempSample((int)$off, (float)$t); }
        }
        $list = implode(', ', array_slice($sample, 0, 3)) . (count($sample) > 3 ? ' …' : '');
        // $owmName <> '': eine OpenWeatherData-Instanz ist da, liefert aber keine Stundenvorhersage
        return ($owmName !== '')
            ? $this->t('🔗 Temperature forecast: taken over automatically from PVPrognose “%s” (#%d, Open-Meteo) (OpenWeatherData instance “%s” delivers no hourly forecast). Values: daily mean for %d of 5 days (%s).', IPS_GetName($pvf['id']), $pvf['id'], $owmName, count($sample), $list)
            : $this->t('🔗 Temperature forecast: taken over automatically from PVPrognose “%s” (#%d, Open-Meteo). Values: daily mean for %d of 5 days (%s).', IPS_GetName($pvf['id']), $pvf['id'], count($sample), $list);
    }

    /** Tagesmittel einer Vorhersage für die Statuszeile: „heute 12,3 °C“ / „+1 T 11,0 °C“. */
    private function tempSample(int $off, float $t): string
    {
        return ($off === 0) ? $this->t('today %s °C', $this->num($t)) : $this->t('+%d d %s °C', $off, $this->num($t));
    }

    /** Wallboxen der Hubs: Schalter, was erkannt und abgezogen wird. */
    private function wallboxStatusLine(): string
    {
        if (!$this->ReadPropertyBoolean('LFC_AutoWallboxes')) {
            $n = count($this->hubChargers());
            if ($n === 0) {
                return $this->t('ℹ️ Wallboxes: automatic detection off (default); no hubs (ChargerHub/OCPPHub) with wallboxes found – enter wallboxes via the deduction list if needed.');
            }
            return ($n === 1)
                ? $this->t('ℹ️ Wallboxes: automatic detection off (default). The hubs report 1 wallbox entry – switch it on if the house consumption includes the charging power.')
                : $this->t('ℹ️ Wallboxes: automatic detection off (default). The hubs report %d wallbox entries – switch it on if the house consumption includes the charging power.', $n);
        }
        $w = $this->detectedWallboxes();
        $parts = [];
        foreach ($w['use'] as $x) {
            $age = ($x['ageDays'] === null) ? '' : (($x['ageDays'] < 1) ? $this->t(', value current') : $this->t(', last updated %s days ago', $this->num((float)$x['ageDays'])));
            $parts[] = $this->t('• %s (%s, charging power #%d%s)', $x['label'], $x['hub'], $x['powerID'], $age);
        }
        $warn = false;
        foreach ($w['use'] as $x) { if (($x['ageDays'] ?? 0) > 7) { $warn = true; } }
        foreach ($w['skipped'] as $x) { $parts[] = $this->t('• %s: ignored – %s', $x['label'], $x['reason']); $warn = true; }
        $manual = array_filter((array)json_decode((string)$this->ReadPropertyString('ExcludeVars'), true), function ($r) { return (int)($r['VariableID'] ?? 0) > 0; });
        if (count($w['use']) === 0 && count($w['skipped']) === 0) {
            return $this->t('ℹ️ Wallboxes: automatic detection on, but no wallbox with an archived charging power found.');
        }
        if (count($w['use']) > 0 && count($manual) > 0) {
            $parts[] = $this->t('Note: the manual deduction list is also active – if it contains the same wallboxes, they are subtracted twice.');
            $warn = true;
        }
        return ($warn ? '⚠️' : '✅') . ' ' . $this->t('Wallboxes: %d detected and subtracted automatically:', count($w['use'])) . "\n" . implode("\n", $parts);
    }

    /** EMS-Kopplung für Sondereffekte: Prognosegüte, Fehler-Korrektur und k-NN-Lernmaterial. */
    private function emsStatusLine(): string
    {
        $ems = function_exists('EMS_GetSpecialEvents') ? $this->emsInstance() : 0;
        if ($ems <= 0) {
            return $this->t('ℹ️ EMS: not found – days with special effects (Grid Rewards, boost, §14a load limitation …) are removed neither from the learning material nor from the forecast accuracy, every day counts.');
        }
        $lookback = $this->ReadPropertyInteger('LFC_LookbackDays');
        $events = $this->poolSpecialEvents($lookback);
        $head = $this->t('EMS: connected to “%s” (#%d, detected automatically)', IPS_GetName($ems), $ems);
        if ($this->specialEventsVersionMismatch !== null) {
            return '⚠️ ' . $this->t('%s, but the contract EMS_GetSpecialEvents has version %s (supported: %d.x) – link switched off until the module is updated.', $head, $this->specialEventsVersionMismatch, self::EMS_EVENTS_MAJOR);
        }
        if ($this->specialEventsContract === null) {
            return '⚠️ ' . $this->t('%s, but EMS_GetSpecialEvents returns no event list – special effects are not taken into account.', $head);
        }
        $days = 0;
        for ($d = 1; $d <= $lookback; $d++) {
            $ts = strtotime('today -' . $d . ' days');
            if ($this->dayHasSpecialEvent($events, $ts, $this->dayEndExclusive($ts) - 1, 'load')) { $days++; }
        }
        $line = '✅ ' . $this->t('%s, contract EMS_GetSpecialEvents %s. Taken over: %d special event(s), of which %d day(s) of the last %d affect the load – these days stay out of the learning material (similar-days search), the forecast accuracy and the error correction (band).',
                $head, $this->specialEventsContract, count($events), $days, $lookback)
            . ' ' . $this->t('Events that only affect the PV generation (e.g. negative price) do not count here.');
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
                ['type' => 'Label', 'caption' => 'Lastprognose predicts your electricity consumption for the coming days — from your consumption history using a similar-days method (k-NN), taking weekday, season, outdoor temperature and presence into account.'],
                ['type' => 'Label', 'caption' => 'The benefit: a reliable planning basis for load management or an energy management system (EMS), without a weather station or manual estimating.'],
                ['type' => 'Label', 'caption' => 'For the generation side, PVPrognose (PV forecast) is the counterpart; for a combined overview of both forecasts there is the forecast tile in the NRG dashboard.'],
                ['type' => 'Button', 'caption' => 'Understood – do not show again', 'onClick' => 'LFC_AckPurposeIntro($id);'],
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
            ? $this->t('ℹ️ Load forecast — part of the NRG-Stack forecast suite, version %s (build %s)', $lib['Version'], $lib['Build'] ?? '?')
            : $this->t('ℹ️ Load forecast');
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
        $items[] = ['type' => 'Button', 'caption' => 'Understood – do not show again', 'onClick' => 'LFC_AckNews($id);'];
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
     * Größe der Anlage für die Lizenzprüfung: [Summe kWp, AC-Leistung kW]. Die Lastprognose kennt die Anlage nicht
     * selbst. Sie fragt (nur lesend, hinter function_exists) die PVPrognose-Instanzen (Summe der Generator-kWp und
     * AC-Angabe), ersatzweise das EMS (EMS_GetPlantInfo, kwp). Ohne beides [0, 0]: keine Prüfung, kein Modul wird
     * dadurch Pflicht.
     */
    private function plantSize(): array
    {
        $kwp = 0.0;
        $ac  = 0.0;
        $found = false;
        if (function_exists('PVF_GetGenerators')) {
            $ids = @IPS_GetInstanceListByModuleID(LFC_PVF_GUID);
            foreach ((is_array($ids) ? $ids : []) as $id) {
                try { $r = PVF_GetGenerators((int)$id); } catch (\Throwable $e) { continue; }
                if (!is_array($r) || !isset($r['totalKwp'])) { continue; }
                $kwp += max(0.0, (float)$r['totalKwp']);
                $ac  += max(0.0, (float)($r['acLimitKw'] ?? 0.0));
                $found = true;
            }
        }
        if (!$found && function_exists('EMS_GetPlantInfo')) {
            $ems = $this->emsInstance();
            if ($ems > 0) {
                try { $r = EMS_GetPlantInfo($ems); } catch (\Throwable $e) { $r = null; }
                if (is_array($r) && isset($r['kwp']) && is_numeric($r['kwp'])) { $kwp = max(0.0, (float)$r['kwp']); }
            }
        }
        return [$kwp, $ac];
    }

    /**
     * Ergebnis der Lizenzprüfung (state free|trial|paused|licensed, daysLeft, licensee, licensed) plus kwp/acKw/error.
     * Der Schlüssel kommt aus dem eigenen Feld, sonst aus irgendeiner DG65-Instanz (NRGLicense::findKey, nur lesend).
     * Das Datum des ersten Überschreitens wird beim ersten Mal ins Attribut geschrieben und nie zurückgesetzt; hat ein
     * anderes Modul schon ein früheres, gilt dieses. 60 s zwischengespeichert. Ein Fehler in der Prüfung stoppt NIE die
     * Prognose (dann gilt sie als lizenziert).
     */
    private function licenseInfo(): array
    {
        if (is_array($this->licCache) && (time() - $this->licCache[0]) < 60) { return $this->licCache[1]; }
        $info = ['state' => 'free', 'daysLeft' => 0, 'licensee' => '', 'reason' => '', 'text' => '', 'licensed' => true];
        $kwp = 0.0;
        $acKw = 0.0;
        // Der Prüfbaustein durchsucht fremde Instanzen. Warnungen von Symcon (z. B. „Modul mit der GUID … nicht gefunden“
        // bei einer Instanz, deren Modul nicht geladen ist) dürfen nie in die Ausgabe geraten: sie würden das
        // Konfigurationsformular zerstören (JSON mit vorangestelltem Text).
        set_error_handler(function () { return true; });
        try {
            list($kwp, $acKw) = $this->plantSize();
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
                $info = NRGLicense::evaluate($key, 'Lastprognose', $version, $date, $kwp, $acKw, $now, $since);
            }
        } catch (\Throwable $e) {
            $this->log(LFC_LOG_BASIC, $this->t('License check failed: %s', $e->getMessage()));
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

    /** Statuszeile im Lizenz-Panel (immer sichtbar, auch unter der Grenze oder ohne bekannte Anlagengröße). */
    private function licenseStatusLine(array $info): string
    {
        $notice = $this->licenseNotice($info);
        if ($notice !== '') { return $notice; }
        return '✅ ' . $this->t('This installation is within the private-use limit (%d kWp / %d kW), no license key is needed.', (int)NRGLicense::LIMIT_KWP, (int)NRGLicense::LIMIT_KW);
    }

    /**
     * Pause der Kernfunktion: statt zu rechnen wird überall eine ehrliche Leer-Prognose (licensed=false) abgelegt.
     * Instanz und Formular bleiben bedienbar, ein Schlüssel hebt die Pause beim nächsten Lauf wieder auf.
     */
    private function applyLicensePause(): string
    {
        $idents = ['LFC_Today', 'LFC_Tomorrow', 'LFC_DayAfter', 'LFC_Day3', 'LFC_Day4'];
        $kwhIds = ['LFC_kWhToday', 'LFC_kWhTomorrow', 'LFC_kWhDayAfter', 'LFC_kWhDay3', 'LFC_kWhDay4'];
        foreach ($idents as $o => $ident) {
            $this->SetValue($ident, json_encode($this->pausedForecast(strtotime('today +' . $o . ' days'))));
            $this->SetValue($kwhIds[$o], 0.0);
        }
        $msg = $this->licenseNotice($this->licenseInfo());
        $this->SetValue('LFC_Status', $msg);
        return $msg;
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        // Lizenz neu bewerten (Schlüssel/Größe können sich geändert haben) und das Datum des ersten Überschreitens
        // gleich festhalten, nicht erst beim ersten Abruf.
        $this->licCache = null;
        $this->licenseInfo();

        $active = $this->ReadPropertyBoolean('LFC_Active');
        $hours  = max(1, $this->ReadPropertyInteger('LFC_IntervalHours'));

        if ($active) {
            $this->SetTimerInterval('LFC_RebuildTimer', $hours * 3600 * 1000);
            $this->SetTimerInterval('LFC_DayRollTimer', $this->msToNextMidnight());
            $this->SetStatus(102);
            $this->log(LFC_LOG_BASIC, $this->t('Active, recalculation every %d h', $hours));
        } else {
            $this->SetTimerInterval('LFC_RebuildTimer', 0);
            $this->SetTimerInterval('LFC_DayRollTimer', 0);
            $this->SetStatus(104);
            $this->log(LFC_LOG_BASIC, $this->t('Deactivated'));
        }
    }

    /** Millisekunden bis 10 s nach der nächsten lokalen Mitternacht. */
    private function msToNextMidnight(): int
    {
        return max(1000, (strtotime('tomorrow') - time() + 10) * 1000);
    }

    /**
     * Tageswechsel: schiebt die gespeicherten Tage weiter (gestern-"morgen" wird
     * "heute" usw.), ohne bis zum nächsten Rebuild zu warten. Sonst zeigt jeder,
     * der LFC_Today direkt liest (Energiebilanz u. a.), bis dahin die Kurve von
     * gestern als "heute" (Fund bei PVPrognose, EMS 19.09.2026 — gleiche
     * Cache-Struktur). Läuft als Timer kurz nach Mitternacht, stellt sich selbst neu.
     */
    public function RollDay()
    {
        try {
            $this->rotateForecastCache();
        } finally {
            $this->SetTimerInterval('LFC_DayRollTimer', $this->ReadPropertyBoolean('LFC_Active') ? $this->msToNextMidnight() : 0);
        }
    }

    /**
     * Ordnet die fünf gespeicherten Tagesprognosen nach ihrem 'date' wieder den
     * Offsets zu. Ein Offset ohne passende Quelle bekommt eine ehrliche
     * Leer-Prognose (generated=0) statt einer falschen Kurve mit altem Datum.
     */
    private function rotateForecastCache()
    {
        $idents = ['LFC_Today', 'LFC_Tomorrow', 'LFC_DayAfter', 'LFC_Day3', 'LFC_Day4'];
        $kwhIds = ['LFC_kWhToday', 'LFC_kWhTomorrow', 'LFC_kWhDayAfter', 'LFC_kWhDay3', 'LFC_kWhDay4'];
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
    }

    // ----------------------------------------------------------------
    //  Öffentliche Funktionen
    // ----------------------------------------------------------------

    /**
     * Vollständige Neuberechnung aller Prognose-Horizonte.
     */
    /**
     * Neuberechnung anstoßen. Gibt einen menschenlesbaren Ergebnistext zurück
     * (✅/⚠️/⛔-Präfix) — der Formular-Button ruft das über
     * "echo LFC_Rebuild($id);" auf, damit man ohne Formular-Neuöffnen sofort
     * sieht, dass etwas passiert ist (Verbund-Konvention "Sichtbare
     * Rückmeldung bei jeder Aktion", SUITE.md 20.08.2026). Der Intervall-
     * Timer ruft dieselbe Methode auf und ignoriert den Rückgabewert.
     */
    public function Rebuild(): string
    {
        if ($this->consumptionVar() <= 0) {
            $msg = $this->t('⛔ No consumption variable configured and no unique MeterHub house consumption meter found.');
            $this->SetValue('LFC_Status', $msg);
            return $msg;
        }
        if ($this->licensePaused()) { return $this->applyLicensePause(); }

        try {
            $idents = ['LFC_Today', 'LFC_Tomorrow', 'LFC_DayAfter', 'LFC_Day3', 'LFC_Day4'];
            $kwhIds = ['LFC_kWhToday', 'LFC_kWhTomorrow', 'LFC_kWhDayAfter', 'LFC_kWhDay3', 'LFC_kWhDay4'];

            $fcs = [];
            for ($offset = 0; $offset <= LFC_MAX_OFFSET; $offset++) {
                $fc = $this->computeForecast($offset);
                $fcs[$offset] = $fc;
                $this->SetValue($idents[$offset], json_encode($fc));
                $this->SetValue($kwhIds[$offset], round($fc['kwh'], 2));
            }
            $newSnaps = $this->saveSnapshot($fcs);
            $this->journalUpdate($fcs, $newSnaps);
            $this->evaluateAccuracy();

            // Optional: separate WP-/Klima-Prognose über den vollen Horizont
            $wpIds = ['LFC_WPkWhToday', 'LFC_WPkWhTomorrow', 'LFC_WPkWhDayAfter', 'LFC_WPkWhDay3', 'LFC_WPkWhDay4'];
            for ($offset = 0; $offset <= LFC_MAX_OFFSET; $offset++) {
                $wp = $this->wpForecast($offset);
                if ($wp !== null) {
                    $this->SetValue($wpIds[$offset], round($wp, 2));
                }
            }

            $this->SetValue('LFC_LastUpdate', time());
            $status = $this->t(
                '✅ today %.1f / tomorrow %.1f / day after tomorrow %.1f / day 4 %.1f / day 5 %.1f kWh',
                $this->GetValue('LFC_kWhToday'),
                $this->GetValue('LFC_kWhTomorrow'),
                $this->GetValue('LFC_kWhDayAfter'),
                $this->GetValue('LFC_kWhDay3'),
                $this->GetValue('LFC_kWhDay4')
            );
            // Nicht archivierte Variablen melden (werden ignoriert / nicht abgezogen).
            $missing = $this->unloggedVars();
            if (count($missing) > 0) {
                $status .= ' | ' . $this->t('⚠ not archived (ignored): %s', implode(', ', $missing));
                $this->log(LFC_LOG_BASIC, $this->t('Variables not archived: %s', implode(', ', $missing)));
            }
            $stale = $this->checkDataPlausibility();
            if (count($stale) > 0) {
                $status .= ' | ⚠️ ' . implode(' · ', $stale);
            }
            $status .= $this->wpNotice($fcs[0] ?? null);
            $status .= $this->wallboxNotices();
            if ($this->ReadPropertyInteger('VAR_Consumption') <= 0 && $this->detectedConsumption()['state'] === 'auto') {
                $e = $this->detectedConsumption()['usable'][0];
                $status .= ' | ' . $this->t('🔗 House consumption automatically from MeterHub “%s” (power #%d)', $e['label'], $e['powerID']);
            }
            if ($this->poolExcluded > 0) {
                $status .= ' | ' . $this->t('ℹ️ Learning material without %d day(s) with a special effect (EMS)', $this->poolExcluded);
            }
            $this->SetValue('LFC_Status', $status);
            $this->SetStatus(102);
            $this->log(LFC_LOG_BASIC, $this->t('Recalculation completed'));
            return $status;

        } catch (Exception $e) {
            $msg = $this->t('⛔ Error: %s', $e->getMessage());
            $this->SetValue('LFC_Status', $msg);
            $this->log(LFC_LOG_BASIC, $this->t('Error: %s', $e->getMessage()));
            return $msg;
        }
    }

    /**
     * Statushinweis zum Geräteanteil (Wärmepumpe/Klima) im Rebuild-Status: eingerechnet (mit kWh heute) oder
     * Warnung, wenn Geräte konfiguriert sind, aber keine Regression möglich war. Leer ohne Geräte oder bei Schalter aus.
     */
    private function wpNotice($todayFc): string
    {
        if (!$this->wpInForecast()) { return ''; }
        $notes = '';
        foreach ($this->wpRejected as $vid => $r) {
            $notes .= ' | ' . $this->t('⚠️ Device “%s” (#%d) not in the forecast: typically delivers %.0f kWh/day, more than three times the largest daily consumption (%.0f kWh) - meter reading (kWh) instead of power (W) or wrong unit?',
                IPS_VariableExists($vid) ? IPS_GetName($vid) : '?', $vid, $r['median'], $r['cap'] / 3.0);
        }
        if (is_array($todayFc) && !empty($todayFc['wpIncluded'])) {
            // Pegel-Nachführung: nur nennen, wo sie spürbar wirkt (Abweichung ab 2 %).
            $lvl = [];
            foreach ($this->wpLevelCache as $key => $l) {
                if ($l['n'] >= 2 && abs($l['f'] - 1.0) >= 0.02) { $lvl[] = '×' . number_format($l['f'], 2, $this->t('.'), ''); }
            }
            if (count($lvl) > 0) {
                $notes = ' | ' . $this->t('📈 Device level adjusted to the last days (%s)', implode(', ', $lvl)) . $notes;
            }
            return ' | ' . $this->t('🌡️ incl. heat pump/AC: today %.1f kWh (base load %.1f)', $todayFc['kwhWp'] ?? 0, $todayFc['kwhBase'] ?? 0) . $notes;
        }
        if ($notes !== '') { return $notes; }
        return ' | ' . $this->t('⚠️ Heat pump/AC not in the forecast: too little archive data (power and outdoor temperature) for the temperature regression');
    }

    /**
     * Liefert die Prognose für einen Tag als Array. $offset: 0 = heute,
     * 1 = morgen, 2 = übermorgen. Für das EMS per LFC_GetForecast($id, $offset)
     * abrufbar.
     *
     * Performance (Fund aus PVMonitor/Dashboard-Sitzung, 20.08.2026): liest
     * bevorzugt den von Rebuild() bereits berechneten und in LFC_Today/
     * Tomorrow/DayAfter zwischengespeicherten Stand, statt bei JEDEM externen
     * Aufruf die komplette k-NN-Suche (bis zu LFC_LookbackDays=365 Kandidaten-
     * tage, je ein Archivzugriff) neu zu rechnen — das war bei jedem Konsumenten
     * (PVMonitor, EMS, …) unnötig teuer, weil Rebuild() denselben Wert für
     * denselben Kalendertag ohnehin schon periodisch vorhält. Der Cache ist nur
     * gültig, solange sein 'date'-Feld noch zum angefragten Offset passt (fällt
     * nach Mitternacht automatisch auf eine frische Berechnung zurück). Rebuild()
     * selbst nutzt computeForecast() direkt, damit es nie den eigenen alten
     * Stand zurückbekommt statt neu zu rechnen.
     */
    public function GetForecast(int $offset)
    {
        // Lizenz-Pause (Probezeit abgelaufen, kein Schlüssel): leer mit licensed=false, ohne zu rechnen.
        if ($offset >= 0 && $offset <= LFC_MAX_OFFSET && $this->licensePaused()) {
            return $this->stampContract($this->pausedForecast(strtotime('today +' . $offset . ' days')));
        }
        $idents   = ['LFC_Today', 'LFC_Tomorrow', 'LFC_DayAfter', 'LFC_Day3', 'LFC_Day4'];
        $wantDate = date('Y-m-d', strtotime('today +' . $offset . ' days'));
        // Nach DATUM suchen, nicht nur im Ident des Offsets: Nach Mitternacht ist
        // der gestrige "morgen"-Stand heute der "heute"-Stand (steht in LFC_Tomorrow).
        // Sonst wird bis zum nächsten Rebuild jeder Aufruf teuer neu berechnet
        // (Fund bei PVPrognose, EMS 19.09.2026 — gleiche Cache-Struktur hier).
        foreach ($idents as $i => $ident) {
            $cached = json_decode((string)$this->GetValue($ident), true);
            if (!is_array($cached) || ($cached['date'] ?? null) !== $wantDate) { continue; }
            if (($cached['generated'] ?? 1) === 0) { continue; } // Leer-Platzhalter aus rotateForecastCache()
            // Treffer in anderem Speicher als dem des Offsets = Tageswechsel noch
            // nicht verschoben → nachholen, damit auch direkte Leser stimmen.
            if (isset($idents[$offset]) && $i !== $offset) { $this->rotateForecastCache(); }
            return $this->stampContract($cached);
        }
        return $this->stampContract($this->computeForecast($offset));
    }

    /**
     * Selbstbeschreibung des Prognosevertrags (1.4, additiv, Fremdanbindung 20.11.2026, SUITE.md Regel 5b):
     * `contractType` = 'forecast', `kind` = 'load', zusätzlich zu `contractVersion`. Wird beim LESEN aufgelegt, nicht
     * im Cache: so tragen auch Prognosen, die vor dem Update berechnet und gespeichert wurden, die Felder, und
     * `contractVersion` nennt immer die aktuelle Vertragsversion. Leere Antworten ([]) bleiben leer.
     */
    private function stampContract($fc)
    {
        if (!is_array($fc) || $fc === []) { return $fc; }
        // licensed (1.5): true, außer die Lizenz-Pause hat die Prognose geleert (dann trägt sie licensed=false selbst).
        return array_merge(
            ['contractVersion' => LFC_CONTRACT_FORECAST, 'contractType' => 'forecast', 'kind' => 'load', 'licensed' => true],
            array_diff_key($fc, ['contractVersion' => 1, 'contractType' => 1, 'kind' => 1])
        );
    }

    /** Die eigentliche, teure k-NN-Berechnung — siehe GetForecast() für den Cache davor. */
    private function computeForecast(int $offset)
    {
        $targetTs = strtotime('today +' . $offset . ' days');
        $tf       = $this->dayFeatures($targetTs, true);

        $lookback = $this->ReadPropertyInteger('LFC_LookbackDays');
        $k        = max(1, $this->ReadPropertyInteger('LFC_K'));

        // Kandidaten: alle Tage von gestern rückwärts. Tage mit einem Sondereffekt, der die LAST
        // verfälscht (Grid Rewards, Boost, §14a-Lastbegrenzung — EMS_GetSpecialEvents, `affects`
        // ∋ 'load'), kommen nicht ins Lernmaterial: sonst steckt z. B. die Ladeleistung einer
        // Regelenergie-Ladung im Ähnliche-Tage-Mittel. Zurückgestellt statt verworfen: reicht
        // die saubere Historie nicht für k Nachbarn (junge Installation), werden die nächsten
        // zurückgestellten Tage aufgefüllt — eine Prognose mit Sondertagen ist besser als keine.
        $events = $this->poolSpecialEvents($lookback);
        $cands = [];
        $held  = [];
        for ($d = 1; $d <= $lookback; $d++) {
            $ts      = strtotime('today -' . $d . ' days');
            $profile = $this->getDayProfile($ts);
            if ($profile === null) {
                continue; // kein/zu wenig Datum an diesem Tag
            }
            $cf   = $this->dayFeatures($ts, false);
            $dist = $this->distance($tf, $cf);
            $cand = ['dist' => $dist, 'profile' => $profile];
            if ($this->dayHasSpecialEvent($events, $ts, $this->dayEndExclusive($ts) - 1, 'load')) {
                $held[] = $cand;
            } else {
                $cands[] = $cand;
            }
        }
        $this->poolExcluded = count($held);
        if (count($held) > 0 && count($cands) < $k) {
            usort($held, function ($a, $b) { return $a['dist'] <=> $b['dist']; });
            $fill = array_slice($held, 0, $k - count($cands));
            $this->log(LFC_LOG_BASIC, $this->t('Only %d days without a special effect, k=%d: %d day(s) with a special effect used to fill up',
                count($cands), $k, count($fill)));
            $cands = array_merge($cands, $fill);
        }

        if (count($cands) === 0) {
            return $this->emptyForecast($targetTs, time()); // echtes Ergebnis "kein Nachbar", kein Platzhalter
        }

        // k nächste Nachbarn auswählen.
        usort($cands, function ($a, $b) {
            return $a['dist'] <=> $b['dist'];
        });
        $neighbors = array_slice($cands, 0, $k);

        // Entfernungsgewichtung (Gauß-Kernel über mittlere Distanz).
        $distSum = 0.0;
        foreach ($neighbors as $n) { $distSum += $n['dist']; }
        $sigma   = max(0.0001, $distSum / max(1, count($neighbors)));
        foreach ($neighbors as $i => $n) {
            $neighbors[$i]['w'] = exp(-0.5 * ($n['dist'] * $n['dist']) / ($sigma * $sigma));
        }

        // Pro Slot P10/P50/P90 und gewichteten Mittelwert bilden.
        $slots = $this->slots();
        $p10 = []; $p50 = []; $p90 = []; $mean = [];
        for ($s = 0; $s < $slots; $s++) {
            $pairs = [];
            $wsum  = 0.0; $vsum = 0.0;
            foreach ($neighbors as $n) {
                $v = $n['profile'][$s];
                $pairs[] = ['v' => $v, 'w' => $n['w']];
                $wsum += $n['w'];
                $vsum += $n['w'] * $v;
            }
            $mean[$s] = ($wsum > 0) ? $vsum / $wsum : 0.0;
            $p10[$s]  = $this->weightedPercentile($pairs, 0.10);
            $p50[$s]  = $this->weightedPercentile($pairs, 0.50);
            $p90[$s]  = $this->weightedPercentile($pairs, 0.90);
        }

        // Band (und optional Pegel) aus den gemessenen Prognosefehlern ableiten.
        list($p10, $p50, $p90, $mean) = $this->applyResiduals($p10, $p50, $p90, $mean);

        // Grundlast festhalten (vor dem Geräteanteil): Basis der Residuen im Snapshot.
        $round1 = function ($x) { return round($x, 1); };
        $this->baseP50[$offset] = array_map($round1, $p50);
        $kwhBase = array_sum($mean) * $this->slotHours() / 1000.0;
        $baseMean = $mean;

        // Wärmepumpe/Klima einrechnen (Build 152): Grundlast (ohne die Geräte gelernt) + Geräteanteil aus Temperaturregression
        // und Tagesprofil. Das Band addiert die Bänder der Teile (konservativ: nimmt an, dass beide gleichzeitig daneben liegen).
        $wp = $this->wpInForecast() ? $this->wpForecastProfile($offset) : null;
        if ($wp !== null) {
            for ($i = 0; $i < $slots; $i++) {
                $p10[$i]  += $wp['p10'][$i];
                $p50[$i]  += $wp['p50'][$i];
                $p90[$i]  += $wp['p90'][$i];
                $mean[$i] += $wp['mean'][$i];
            }
        }

        // Ø-Leistung (W) je Slot → Energie mit Slot-Dauer in Stunden.
        $kwh = array_sum($mean) * $this->slotHours() / 1000.0;

        // Eingaben dieser Berechnung für das Journal (Build 202): was das Modell wusste, als es „kwh“ sagte.
        $tinfo = $this->forecastTempInfo($targetTs);
        $lvl = [];
        if ($wp !== null) {
            foreach ($this->wpDevices() as $dev) {
                if ($this->wpModel($dev['var'], $dev['mode']) !== null) { $lvl[] = round($this->wpLevel($dev['var'], $dev['mode']), 2); }
            }
        }
        $this->fcInputs[$offset] = [
            'tf' => round((float)$tinfo['t'], 1), 'ts' => (string)$tinfo['src'], 'dt' => (int)$tf['dt'],
            'pr' => round((float)$tf['pres'], 2), 'nb' => count($neighbors), 'lv' => $lvl,
        ];

        $fc = [
            'contractVersion' => LFC_CONTRACT_FORECAST,
            'date'      => date('Y-m-d', $targetTs),
            'slots'     => $slots,
            'resolution'=> $this->slotMinutes() . 'min',
            'unit'      => 'W',
            'p10'       => array_map($round1, $p10),
            'p50'       => array_map($round1, $p50),
            'p90'       => array_map($round1, $p90),
            'mean'      => array_map($round1, $mean),
            'kwh'       => round($kwh, 2),
            'neighbors' => count($neighbors),
            'generated' => time(),
            // Vertrag 1.3 (additiv): wpIncluded=true heißt, p10/p50/p90/mean/kwh enthalten den Geräteanteil (Wärmepumpe/Klima).
            'wpIncluded' => ($wp !== null),
        ];
        if ($wp !== null) {
            $fc['kwhBase'] = round($kwhBase, 2);                       // Grundlast (kWh)
            $fc['kwhWp']   = round($wp['kwh'], 2);                      // Geräteanteil (kWh)
            $fc['base']    = array_map($round1, $baseMean);             // Grundlast, Ø-Leistung je Slot (W)
            $fc['wp']      = array_map($round1, $wp['mean']);           // Geräteanteil, Ø-Leistung je Slot (W)
        }
        return $fc;
    }

    public function GetStatusText()
    {
        return (string)$this->GetValue('LFC_Status');
    }

    /**
     * Erwarteter Hausverbrauch (kWh) in einem beliebigen Zeitfenster
     * [$fromTs, $toTs) — z.B. "von jetzt bis morgen früh, wenn die PV
     * wieder produziert". Bewusst ohne PV-Bezug: DIESES Modul beantwortet
     * nur "wie viel Verbrauch im Fenster", die Wahl des Fensters (z.B. der
     * PV-Startzeitpunkt) obliegt dem Aufrufer — keine Abhängigkeit zu PVF.
     * Deckt bis zu LFC_MAX_OFFSET+1 Tage ab (unser Horizont); darüber hinaus
     * fehlende Anteile werden nicht ergänzt. 'coverage' zeigt
     * an, welcher Anteil des Fensters tatsächlich mit einer ECHTEN Prognose
     * abgedeckt ist — Tage ohne Nachbarn (z.B. unkonfigurierte Instanz, siehe
     * emptyForecast()) zählen NICHT als abgedeckt, auch wenn ihr Nullprofil
     * strukturell gültig ist. Sonst würde eine kaputte Konfiguration einem
     * unbeaufsichtigten Aufrufer "kwh=0, coverage=1.0" vortäuschen statt
     * ehrlich "keine Daten" zu melden (Verbund-Ziel „Zuverlässigkeit ohne
     * KI-Krücke" — niemand schaut hier live nach, ob's stimmt).
     * Für das EMS per LFC_GetEnergyWindow($id, $fromTs, $toTs) abrufbar.
     */
    public function GetEnergyWindow(int $fromTs, int $toTs): array
    {
        $result = [
            'contractVersion' => LFC_CONTRACT_ENERGYWINDOW,
            'contractType' => 'forecast',
            'kind' => 'load',
            'from' => $fromTs,
            'to'   => $toTs,
            'kwh'  => 0.0,
            'coverage' => 0.0,
            'licensed' => true,
        ];
        if ($toTs <= $fromTs) { return $result; }
        if ($this->licensePaused()) { $result['licensed'] = false; return $result; }

        list($kwh, $coveredSec) = $this->integrateWindow(
            $fromTs, $toTs, $this->slotMinutes(), strtotime('today'),
            function (int $offset) { return $this->GetForecast($offset); }
        );

        $result['kwh'] = round($kwh, 3);
        $result['coverage'] = round($coveredSec / ($toTs - $fromTs), 3);

        // Vertrag 1.2 (additiv): kwh enthält den Geräteanteil (Wärmepumpe/Klima), wenn die Tagesprognosen im Fenster ihn
        // enthalten; kwhWp = der darin steckende Anteil. Ohne Geräteanteil: wpIncluded=false, kwhWp=0.
        $wpAny = false;
        list($kwhWp) = $this->integrateWindow(
            $fromTs, $toTs, $this->slotMinutes(), strtotime('today'),
            function (int $offset) use (&$wpAny) {
                $fc = $this->GetForecast($offset);
                if (!is_array($fc) || empty($fc['wpIncluded']) || !isset($fc['wp'])) { return null; }
                $wpAny = true;
                return ['mean' => $fc['wp'], 'neighbors' => $fc['neighbors'] ?? 0];
            }
        );
        $result['wpIncluded'] = $wpAny;
        $result['kwhWp'] = round($wpAny ? $kwhWp : 0.0, 3);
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
     * Rückgabe [kWh, abgedeckteSekunden]. "Abgedeckt" nur bei echten Nachbarn —
     * ein emptyForecast()-Nullprofil zählt nicht.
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
            if ($offset >= 0 && $offset <= LFC_MAX_OFFSET) {
                if (!array_key_exists($offset, $cache)) { $cache[$offset] = $forecastFor($offset); }
                $fc   = $cache[$offset];
                $mean = is_array($fc) ? ($fc['mean'] ?? null) : null;
                if (is_array($mean) && isset($mean[$slot])) {
                    $sec = $segEnd - $t;
                    $kwh += ((float)$mean[$slot]) * ($sec / 3600.0) / 1000.0; // W * h / 1000 = kWh
                    if (($fc['neighbors'] ?? 0) > 0) { $coveredSec += $sec; }
                }
            }
            $t = $segEnd;
        }
        return [$kwh, $coveredSec];
    }

    /**
     * Gespeicherte Prognose (Soll) eines vergangenen Tages ('Y-m-d').
     * Rückgabe [] wenn kein Snapshot vorhanden.
     */
    public function GetSnapshot(string $date)
    {
        if ($this->licensePaused()) { return $this->stampContract($this->pausedForecast((int)(strtotime($date) ?: time()))); }
        $snaps = json_decode((string)$this->ReadAttributeString('LFC_Snapshots'), true);
        if (!is_array($snaps) || !isset($snaps[$date])) { return []; }
        return $this->stampContract($snaps[$date]);
    }

    /**
     * Prognosegüte: vergleicht je vergangenem Tag (bis 14 zurück) den
     * Day-Ahead-Snapshot (Soll-kWh) mit dem gemessenen Ist aus dem Archiv
     * (identisch zum Trainings-Ziel: Hauptverbrauch minus Abzugsliste).
     * Bias = mittlere vorzeichenbehaftete Abweichung, |Ø| = mittlerer Betrag.
     */
    private function evaluateAccuracy()
    {
        $snaps = json_decode((string)$this->ReadAttributeString('LFC_Snapshots'), true);
        if (!is_array($snaps)) { $snaps = []; }

        $slots  = $this->slots();
        $errs   = [];   // Tages-kWh-Fehler (%) → Bias/MAPE
        $ratios = [];   // Slot-Verhältnisse Ist/Soll → Residuen-Quantile
        $rDays  = 0;
        $excluded = 0;  // Tage mit Sondereffekt (EMS_GetSpecialEvents) ausgeschlossen
        $snapDays = 0;  // Snapshot-Tage der letzten 14 Tage (für die Erklärung im Leer-Fall)
        $noMeas   = 0;  // davon ohne Messwerte im Archiv (Hausverbrauch nicht archiviert / leer)
        $lowMeas  = 0;  // davon mit gemessenem Verbrauch unter 0,5 kWh

        $specialEvents = $this->fetchSpecialEvents(14);

        for ($d = 1; $d <= 14; $d++) {
            $ts   = strtotime('today -' . $d . ' days');
            $date = date('Y-m-d', $ts);
            if (!isset($snaps[$date])) { continue; }
            $snapDays++;
            if ($this->dayHasSpecialEvent($specialEvents, $ts, $this->dayEndExclusive($ts) - 1, 'load')) { $excluded++; continue; }
            $soll = (float)($snaps[$date]['kwh'] ?? 0);
            if ($soll <= 0) { continue; }
            // Ziel passend zum Snapshot (Build 152): 'total' = Prognose enthielt den Geräteanteil → gegen den Gesamtverbrauch
            // ohne Geräte-Abzug messen; 'base' = nur Grundlast; ohne Angabe = Stand vor Build 152 (nur Abzugsliste).
            $target = $snaps[$date]['target'] ?? 'legacy';
            $prof = $this->getDayProfile($ts, in_array($target, ['total', 'base'], true) ? $target : 'legacy');
            if ($prof === null) { $noMeas++; continue; }
            $ist = array_sum($prof) * $this->slotHours() / 1000.0;
            if ($ist < 0.5) { $lowMeas++; continue; }
            $errs[] = ($soll - $ist) / $ist * 100.0;

            // Slot-Residuen nur bei gleicher Auflösung (Snapshot vs. heute). Sie gelten der GRUNDLAST (die Residuen-Korrektur
            // wirkt in computeForecast() vor dem Geräteanteil): bei 'total' gegen die Grundlast-p50 und das Grundlast-Ist.
            if ($target === 'total') {
                $sp = $snaps[$date]['baseP50'] ?? null;
                $prof = $this->getDayProfile($ts, 'base');
                if ($prof === null) { continue; }
            } else {
                $sp = $snaps[$date]['p50'] ?? null;
            }
            if (!is_array($sp) || count($sp) !== $slots || count($prof) !== $slots) { continue; }
            $maxS = max($sp);
            if ($maxS <= 0) { continue; }
            $floor = max(10.0, 0.02 * $maxS); // Mini-Nenner ausschließen (Nacht/0-Werte)
            $used  = 0;
            for ($i = 0; $i < $slots; $i++) {
                $s = (float)$sp[$i];
                if ($s < $floor) { continue; }
                $ratios[] = ((float)$prof[$i]) / $s;
                $used++;
            }
            if ($used > 0) { $rDays++; }
        }

        $this->storeResiduals($ratios, $rDays);

        if (count($errs) === 0) {
            // Ausschluss-Zähler auch im Leer-Fall anzeigen — sonst ist nicht
            // erkennbar, ob Snapshots fehlen oder alle Tage ausgeschlossen
            // wurden (genau das verschleierte den Wrapper-Bug, s. fetchSpecialEvents()).
            // Grund nennen (Forum cbeham, 20.10.2026, dort PVPrognose): ohne Snapshots dauert es bis morgen, sonst fehlt die Messung.
            if ($snapDays === 0) {
                $txt = $this->t('No evaluable days yet: there are no snapshots yet (they are created with every recalculation for today and tomorrow and compared with the measurement on the following day)');
            } else {
                $why = [];
                if ($noMeas > 0)  { $why[] = $this->t('%d without measured values in the archive (house consumption archived and with values?)', $noMeas); }
                if ($lowMeas > 0) { $why[] = $this->t('%d with measured consumption below 0.5 kWh', $lowMeas); }
                $txt = (count($why) > 0)
                    ? $this->t('No evaluable days yet: %d snapshot day(s) present, of which %s', $snapDays, implode(', ', $why))
                    : $this->t('No evaluable days yet: %d snapshot day(s) present', $snapDays);
            }
            if ($excluded > 0) {
                $txt .= ' | ' . $this->t('%d day(s) excluded due to a special effect', $excluded);
            }
            $this->SetValue('LFC_Accuracy', $txt);
            return;
        }
        $bias = array_sum($errs) / count($errs);
        $mape = array_sum(array_map('abs', $errs)) / count($errs);
        $this->SetValue('LFC_ErrorMAPE', round($mape, 1));
        $txt = $this->t('%d days: bias %+.1f %% · |Ø error| %.1f %%', count($errs), $bias, $mape);
        $res = json_decode((string)$this->ReadAttributeString('LFC_Residuals'), true);
        if (is_array($res) && isset($res['q10'])) {
            $txt .= ' | ' . $this->t('residuals ×%.2f…×%.2f (median ×%.2f, %d days)',
                $res['q10'], $res['q90'], $res['q50'], $res['days']);
        }
        if ($excluded > 0) {
            $txt .= ' | ' . $this->t('%d day(s) excluded due to a special effect', $excluded);
        }
        // Journal (Build 202): das längere Fenster neben den 14 Tagen der Snapshots
        $js = $this->journalSummary($this->journalRows($this->journalLoad(), 30));
        if ($js['days'] >= 3) {
            $txt .= ' | ' . $this->t('📒 Journal %d days: bias %s %% · actual/forecast ×%s', $js['days'], $this->numS($js['bias']), $this->num2($js['ratio']));
        }
        if ($this->specialEventsVersionMismatch !== null) {
            $txt .= ' | ' . $this->t('⚠️ EMS contract %s not supported (major %d expected) — special-effect exclusion inactive, check for a module update',
                $this->specialEventsVersionMismatch, self::EMS_EVENTS_MAJOR);
        }
        $this->SetValue('LFC_Accuracy', $txt);
        $this->log(LFC_LOG_BASIC, $this->t('Forecast accuracy (%d days): bias %+.1f %%, MAPE %.1f %%', count($errs), $bias, $mape));
    }

    /**
     * Empirische Quantile der Prognosefehler (Ist/Soll je Slot) ablegen.
     * Braucht eine Mindestbasis, sonst wird nichts gespeichert (→ k-NN-Band bleibt).
     */
    private function storeResiduals(array $ratios, int $days)
    {
        if ($days < 3 || count($ratios) < 50) {
            $this->WriteAttributeString('LFC_Residuals', '');
            return;
        }
        sort($ratios);
        $q10 = $this->clampFactor($this->percentileOf($ratios, 0.10));
        $q50 = $this->clampFactor($this->percentileOf($ratios, 0.50));
        $q90 = $this->clampFactor($this->percentileOf($ratios, 0.90));
        $this->WriteAttributeString('LFC_Residuals', json_encode([
            'q10' => round($q10, 3), 'q50' => round($q50, 3), 'q90' => round($q90, 3),
            'days' => $days, 'samples' => count($ratios), 'updated' => time(),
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
     * Band (und optional Bias) aus den gemessenen Prognosefehlern statt aus der
     * Streuung der k-NN-Nachbarn. Modus 1 lässt p50/kWh unverändert und legt nur
     * das Band (auf den Median normiert) darum; Modus 2 korrigiert zusätzlich
     * den Pegel. Ohne ausreichende Datenbasis bleibt alles unverändert.
     */
    private function applyResiduals(array $p10, array $p50, array $p90, array $mean): array
    {
        $mode = $this->ReadPropertyInteger('LFC_ResidualMode');
        if ($mode === 0) { return [$p10, $p50, $p90, $mean]; }

        $r = json_decode((string)$this->ReadAttributeString('LFC_Residuals'), true);
        if (!is_array($r) || !isset($r['q10'], $r['q50'], $r['q90'])) {
            return [$p10, $p50, $p90, $mean];
        }
        $q10 = (float)$r['q10']; $q50 = (float)$r['q50']; $q90 = (float)$r['q90'];
        if ($q50 <= 0) { return [$p10, $p50, $p90, $mean]; }

        $nP10 = []; $nP50 = []; $nP90 = []; $nMean = $mean;
        if ($mode === 1) {
            // Nur Streuung: Band auf den Median normiert → p50/kWh bleiben.
            $lo = $q10 / $q50; $hi = $q90 / $q50;
            foreach ($p50 as $i => $v) { $nP10[$i] = $v * $lo; $nP90[$i] = $v * $hi; }
            return [$nP10, $p50, $nP90, $mean];
        }
        // Modus 2: vollständige Kalibrierung (Pegel + Band).
        foreach ($p50 as $i => $v) {
            $nP10[$i] = $v * $q10;
            $nP50[$i] = $v * $q50;
            $nP90[$i] = $v * $q90;
        }
        foreach ($mean as $i => $v) { $nMean[$i] = $v * $q50; }
        return [$nP10, $nP50, $nP90, $nMean];
    }

    /**
     * Speichert je Tag genau einen Prognose-Snapshot (Soll): heute + morgen,
     * jeweils nur wenn für das Datum noch keiner existiert → jeder Tag behält
     * den frühesten (Day-Ahead-)Stand. Auf die letzten 14 Tage begrenzt.
     * Rückgabe: die in diesem Lauf NEU angelegten Snapshots (Datum => Offset) — nur für sie kennt das Journal die Eingaben.
     */
    private function saveSnapshot(array $fcs): array
    {
        $new = [];
        $snaps = json_decode((string)$this->ReadAttributeString('LFC_Snapshots'), true);
        if (!is_array($snaps)) { $snaps = []; }

        foreach ([0, 1] as $offset) {
            if (!isset($fcs[$offset])) { continue; }
            $fc   = $fcs[$offset];
            $date = date('Y-m-d', strtotime('today +' . $offset . ' days'));
            if (isset($snaps[$date])) { continue; }
            $sum = array_sum($fc['p50'] ?? []);
            if ($sum <= 0) { continue; } // nichts Sinnvolles (z.B. keine Nachbarn)
            $snaps[$date] = [
                'slots'      => $fc['slots'],
                'resolution' => $fc['resolution'],
                'p50'        => $fc['p50'],
                'kwh'        => $fc['kwh'],
                // Build 152: Ziel des Vergleichs ('total' = Gesamt inkl. Geräteanteil, 'base' = Grundlast mit abgezogenen
                // Geräten) und die Grundlast-p50 für die Residuen. Fehlt 'target' (älterer Snapshot): Stand vor Build 152.
                'target'     => !empty($fc['wpIncluded']) ? 'total' : 'base',
                'baseP50'    => $this->baseP50[$offset] ?? $fc['p50'],
            ];
            $new[$date] = $offset;
        }

        krsort($snaps);
        $snaps = array_slice($snaps, 0, 14, true);
        $this->WriteAttributeString('LFC_Snapshots', json_encode($snaps));
        return $new;
    }

    // ----------------------------------------------------------------
    //  Prognose-Journal (Build 202)
    // ----------------------------------------------------------------
    //
    // Je Tag ein kompakter Eintrag (nur Zahlen, kein Profil), bis zu LFC_JOURNAL_DAYS Kalendertage:
    //   Soll    k = kWh des ersten (Day-Ahead-)Stands, tg = Ziel ('total' | 'base' | 'legacy', wie im Snapshot), g = Berechnungszeit,
    //           kb/kw = Grundlast/Geräteanteil in kWh (nur mit eingerechneten Geräten)
    //   Eingaben tf = Vorhersagetemperatur (°C), ts = Quelle, dt = Tagtyp, pr = Anwesenheit, nb = Nachbartage, lv = Pegelfaktor je Gerät
    //           (fehlen bei Einträgen, die aus den älteren Snapshots stammen: bf = 1)
    //   Ist     i = gemessene kWh (Ziel wie tg), ib = Grundlast, iw = Geräte, ti = Tagesmitteltemperatur,
    //           dw = Anteil der Temperaturabweichung an Soll−Ist (kWh, + = Soll zu hoch), fl = Marken ('sp' Sondereffekt,
    //           'gap' keine Messwerte, 'low' unter 0,5 kWh), ev = Zeit der Messung
    // Marken-Tage und Tage ohne Ist zählen nicht für die Auswertung (wie in evaluateAccuracy()).

    /** Journal aus dem Attribut: Datum (Y-m-d) => Eintrag. */
    private function journalLoad(): array
    {
        $j = json_decode((string)$this->ReadAttributeString('LFC_Journal'), true);
        return is_array($j) ? $j : [];
    }

    /** Journal speichern: neueste LFC_JOURNAL_DAYS Tage, nur bei Änderung schreiben. */
    private function journalSave(array $j): void
    {
        krsort($j);
        $json = json_encode(array_slice($j, 0, LFC_JOURNAL_DAYS, true));
        if ($json !== (string)$this->ReadAttributeString('LFC_Journal')) {
            $this->WriteAttributeString('LFC_Journal', $json);
        }
    }

    /**
     * Pflegt das Journal bei jedem Neuaufbau: neue Day-Ahead-Stände mit ihren Eingaben eintragen, Tage der älteren Snapshots ohne
     * Eintrag (erster Lauf nach dem Update) nur mit dem Soll nachtragen, danach das Ist der vergangenen Tage messen.
     * Ein Fehler hier darf die Prognose nie verhindern.
     */
    private function journalUpdate(array $fcs, array $newSnaps): void
    {
        try {
            $j = $this->journalLoad();
            foreach ($newSnaps as $date => $offset) {
                if (isset($j[$date]) || !isset($fcs[$offset])) { continue; }
                $j[$date] = $this->journalEntry($fcs[$offset], $this->fcInputs[$offset] ?? []);
            }
            $snaps = json_decode((string)$this->ReadAttributeString('LFC_Snapshots'), true);
            foreach (is_array($snaps) ? $snaps : [] as $date => $sn) {
                if (isset($j[$date]) || (float)($sn['kwh'] ?? 0) <= 0) { continue; }
                $j[$date] = ['k' => round((float)$sn['kwh'], 2), 'tg' => (string)($sn['target'] ?? 'legacy'), 'bf' => 1];
            }
            $this->journalSave($this->journalComplete($j));
        } catch (\Throwable $e) {
            $this->log(LFC_LOG_BASIC, $this->t('Forecast journal not updated: %s', $e->getMessage()));
        }
    }

    /** Journal-Eintrag (Soll und Eingaben) aus einer frisch berechneten Tagesprognose. */
    private function journalEntry(array $fc, array $in): array
    {
        $e = ['k' => round((float)($fc['kwh'] ?? 0), 2), 'tg' => !empty($fc['wpIncluded']) ? 'total' : 'base', 'g' => (int)($fc['generated'] ?? 0)];
        if (isset($fc['kwhBase'], $fc['kwhWp'])) {
            $e['kb'] = round((float)$fc['kwhBase'], 2);
            $e['kw'] = round((float)$fc['kwhWp'], 2);
        }
        return array_merge($e, array_intersect_key($in, array_flip(['tf', 'ts', 'dt', 'pr', 'nb', 'lv'])));
    }

    /**
     * Misst das Ist der vergangenen Tage nach: jeder Tag ohne Messung, dazu die jüngsten LFC_JOURNAL_RECHECK Tage noch einmal
     * (das letzte Stundenaggregat des Archivs kann gleich nach Mitternacht noch fehlen). Ältere Tage als LFC_JOURNAL_IST_DAYS
     * bleiben ohne Ist. Sondereffekte holt EMS_GetSpecialEvents (ohne EMS leer).
     */
    private function journalComplete(array $j): array
    {
        $today   = strtotime('today');
        $oldest  = strtotime('today -' . LFC_JOURNAL_IST_DAYS . ' days');
        $recheck = strtotime('today -' . LFC_JOURNAL_RECHECK . ' days');
        $events  = null;
        foreach ($j as $date => $e) {
            $ts = strtotime((string)$date);
            if ($ts === false || $ts >= $today || $ts < $oldest) { continue; }
            if (isset($e['ev']) && $ts < $recheck) { continue; }
            if ($events === null) { $events = $this->fetchSpecialEvents(LFC_JOURNAL_IST_DAYS); }
            $j[$date] = $this->journalMeasure($e, (string)$date, $ts, $events);
        }
        return $j;
    }

    /** Ist eines Tages in den Eintrag schreiben (Messwerte, Temperatur, Geräteanteil, Wetteranteil, Marken). */
    private function journalMeasure(array $e, string $date, int $ts, array $events): array
    {
        $tg = (string)($e['tg'] ?? 'legacy');
        foreach (['i', 'ib', 'iw', 'ti', 'dw', 'fl'] as $k) { unset($e[$k]); }
        $fl = [];
        if ($this->dayHasSpecialEvent($events, $ts, $this->dayEndExclusive($ts) - 1, 'load')) { $fl[] = 'sp'; }
        $prof = $this->getDayProfile($ts, in_array($tg, ['total', 'base'], true) ? $tg : 'legacy');
        if ($prof === null) {
            $fl[] = 'gap';
        } else {
            $kwh = array_sum($prof) * $this->slotHours() / 1000.0;
            $e['i'] = round($kwh, 2);
            if ($kwh < 0.5) { $fl[] = 'low'; }
            if ($tg === 'total') {
                $bp = $this->getDayProfile($ts, 'base');
                if ($bp !== null) { $e['ib'] = round(array_sum($bp) * $this->slotHours() / 1000.0, 2); }
                $iw = $this->journalDeviceKwh($date);
                if ($iw !== null) { $e['iw'] = round($iw, 2); }
            }
            $t = $this->dailyMean($this->ReadPropertyInteger('VAR_TempHistory'), $ts);
            if ($t !== null) { $e['ti'] = round($t, 1); }
            $dw = $this->journalWeatherEffect($e);
            if ($dw !== null) { $e['dw'] = round($dw, 2); }
        }
        if ($fl !== []) { $e['fl'] = $fl; }
        $e['ev'] = time();
        return $e;
    }

    /** Gemessene kWh der temperaturabhängigen Geräte (Wärmepumpe/Klima) an einem Tag, aus der Gerätehistorie; null ohne Wert. */
    private function journalDeviceKwh(string $date)
    {
        $sum = 0.0; $any = false;
        foreach ($this->wpUsableVarIds() as $vid) {
            foreach ($this->wpHistory($vid) as $row) {
                if (date('Y-m-d', $row['ts']) === $date) { $sum += max(0.0, $row['kwh']); $any = true; break; }
            }
        }
        return $any ? $sum : null;
    }

    /**
     * Anteil der Temperaturabweichung an Soll−Ist in kWh (+ = Soll zu hoch): wie viel der Geräteanteil mit der tatsächlichen statt
     * der vorhergesagten Tagestemperatur anders ausgefallen wäre (Regression je Gerät, mit dem damaligen Pegelfaktor).
     * null ohne Vorhersage-/Ist-Temperatur oder ohne Geräteanteil im Soll.
     */
    private function journalWeatherEffect(array $e)
    {
        if (!isset($e['tf'], $e['ti'], $e['kw'])) { return null; }
        $devs = [];
        foreach ($this->wpDevices() as $dev) {
            if ($this->wpModel($dev['var'], $dev['mode']) !== null) { $devs[] = $dev; }
        }
        if ($devs === []) { return null; }
        $lv = (array)($e['lv'] ?? []);
        $useLv = (count($lv) === count($devs));
        $dw = 0.0;
        foreach ($devs as $i => $dev) {
            $f = $useLv ? (float)$lv[$i] : 1.0;
            $dw += ($this->wpRegression($dev['var'], $dev['mode'], (float)$e['tf']) - $this->wpRegression($dev['var'], $dev['mode'], (float)$e['ti'])) * $f;
        }
        return $dw;
    }

    /** Auswertbare Tage der letzten $days Tage: Ist vorhanden, kein Sondereffekt, keine Lücke, nicht unter 0,5 kWh. Neueste zuerst. */
    private function journalRows(array $j, int $days): array
    {
        $oldest = date('Y-m-d', strtotime('today -' . max(1, $days) . ' days'));
        krsort($j);
        $rows = [];
        foreach ($j as $date => $e) {
            if ($date < $oldest) { break; }
            if (!isset($e['i']) || (float)($e['k'] ?? 0) <= 0 || (float)$e['i'] < 0.5 || !empty($e['fl'])) { continue; }
            $rows[$date] = $e;
        }
        return $rows;
    }

    /**
     * Kennzahlen über Tage: Bias und |Ø-Fehler| in % mit dem Vorzeichen von evaluateAccuracy() ((Soll−Ist)/Ist, POSITIV = Prognose zu hoch),
     * dazu `ratio` = Summe Ist / Summe Soll (GRÖSSER ALS 1 = Prognose zu niedrig, wie der Lastfaktor des EMS). Ohne Tage alles null.
     */
    private function journalSummary(array $rows): array
    {
        $n = count($rows);
        if ($n === 0) { return ['days' => 0, 'bias' => null, 'mape' => null, 'ratio' => null, 'sollKwh' => null, 'istKwh' => null]; }
        $err = []; $sk = 0.0; $si = 0.0;
        foreach ($rows as $e) {
            $err[] = ((float)$e['k'] - (float)$e['i']) / (float)$e['i'] * 100.0;
            $sk += (float)$e['k']; $si += (float)$e['i'];
        }
        return [
            'days'    => $n,
            'bias'    => round(array_sum($err) / $n, 1),
            'mape'    => round(array_sum(array_map('abs', $err)) / $n, 1),
            'ratio'   => round($si / $sk, 3),
            'sollKwh' => round($sk / $n, 1),
            'istKwh'  => round($si / $n, 1),
        ];
    }

    /** Auswertung nach der tatsächlichen Tagesmitteltemperatur (Klassen unter 2 °C, 2 bis unter 8 °C, ab 8 °C). */
    private function journalByTemperature(array $rows): array
    {
        $out = [];
        foreach ([[null, 2.0], [2.0, 8.0], [8.0, null]] as $c) {
            $sel = array_filter($rows, function ($e) use ($c) {
                if (!isset($e['ti'])) { return false; }
                return ($c[0] === null || $e['ti'] >= $c[0]) && ($c[1] === null || $e['ti'] < $c[1]);
            });
            $out[] = array_merge(['from' => $c[0], 'to' => $c[1]], $this->journalSummary($sel));
        }
        return $out;
    }

    /**
     * Woher die Abweichung kommt, Ø in kWh je Tag über Tage mit allen Teilwerten (Ziel 'total', Geräteanteil im Soll):
     * weather = Temperaturabweichung, devices = übriger Geräteanteil (Pegel/Modell), base = Grundlast, rest = Rundung und Abzugsliste.
     * Vorzeichen wie bias: + = Soll zu hoch. Alle Teile zusammen = Ø(Soll−Ist).
     */
    private function journalDecomposition(array $rows): array
    {
        $sel = array_filter($rows, function ($e) {
            return ($e['tg'] ?? '') === 'total' && isset($e['kb'], $e['kw'], $e['ib'], $e['iw'], $e['dw']);
        });
        $n = count($sel);
        if ($n === 0) { return ['days' => 0, 'weather' => null, 'devices' => null, 'base' => null, 'rest' => null, 'total' => null]; }
        $w = $d = $b = $r = $t = 0.0;
        foreach ($sel as $e) {
            $tot = (float)$e['k'] - (float)$e['i'];
            $dw  = (float)$e['dw'];
            $dd  = ((float)$e['kw'] - (float)$e['iw']) - $dw;
            $db  = (float)$e['kb'] - (float)$e['ib'];
            $w += $dw; $d += $dd; $b += $db; $t += $tot; $r += $tot - $dw - $dd - $db;
        }
        return ['days' => $n, 'weather' => round($w / $n, 2), 'devices' => round($d / $n, 2), 'base' => round($b / $n, 2), 'rest' => round($r / $n, 2), 'total' => round($t / $n, 2)];
    }

    /** Zeitpunkt der jüngsten Messung im Journal (0 = keine). */
    private function journalUpdated(array $j): int
    {
        $u = 0;
        foreach ($j as $e) { $u = max($u, (int)($e['ev'] ?? 0)); }
        return $u;
    }

    /**
     * Strukturierte Güte aus dem Journal (Vertrag LFC_CONTRACT_ACCURACY 1.0), rein lesend — kein Archiv-, kein Wetterabruf.
     * ACHTUNG VORZEICHEN (wie bei PVF_GetAccuracy, bewusst nebeneinander festgehalten): `bias` = (Soll−Ist)/Ist in %, POSITIV = Prognose
     * zu HOCH; `ratio` = Summe Ist / Summe Soll, GRÖSSER ALS 1 = Prognose zu NIEDRIG (derselbe Sinn wie der Lastfaktor im EMS).
     * Zerlegung `decomposition` in kWh je Tag mit dem Vorzeichen von `bias`. `days` = 0 und die Kennzahlen null, solange nichts auswertbar ist.
     * Tage mit Sondereffekt, Messlücke oder unter 0,5 kWh zählen nicht.
     * Aufbau: windows.d7/d30/d365 {days,bias,mape,ratio,sollKwh,istKwh}, byTemperature[{from,to,…wie windows}] nach der tatsächlichen
     * Tagesmitteltemperatur (null = offen), decomposition {days,weather,devices,base,rest,total}, journalDays (Einträge), updated (Unix-Zeit).
     */
    public function GetAccuracy()
    {
        $head = ['contractVersion' => LFC_CONTRACT_ACCURACY, 'contractType' => 'accuracy', 'kind' => 'load'];
        $j = $this->journalLoad();
        if ($this->licensePaused()) {
            return $head + ['licensed' => false, 'journalDays' => 0, 'updated' => 0, 'windows' => ['d7' => $this->journalSummary([]), 'd30' => $this->journalSummary([]), 'd365' => $this->journalSummary([])],
                'byTemperature' => $this->journalByTemperature([]), 'decomposition' => $this->journalDecomposition([])];
        }
        $r365 = $this->journalRows($j, 365);
        return $head + [
            'licensed'      => true,
            'journalDays'   => count($j),
            'updated'       => $this->journalUpdated($j),
            'windows'       => ['d7' => $this->journalSummary($this->journalRows($j, 7)), 'd30' => $this->journalSummary($this->journalRows($j, 30)), 'd365' => $this->journalSummary($r365)],
            'byTemperature' => $this->journalByTemperature($r365),
            'decomposition' => $this->journalDecomposition($this->journalRows($j, 30)),
        ];
    }

    /**
     * Tageseinträge des Journals (Vertrag LFC_CONTRACT_ACCURACY 1.0): die vergangenen $days Kalendertage (1 … 365) plus heute und die schon berechneten kommenden Tage, neueste zuerst, rein lesend.
     * Je Tag: date, sollKwh, istKwh (null = noch nicht gemessen), errorPct ((Soll−Ist)/Ist, + = zu hoch), sollBaseKwh/sollDevicesKwh/
     * istBaseKwh/istDevicesKwh, tempForecast/tempForecastSource/tempActual (°C; Quelle owm, pvf, daily, ident oder clim/last/base = nur ein
     * Normalwert, keine Vorhersage), dayType (0 Werktag, 1 Samstag, 2 Sonntag/Feiertag), presence, neighbors, deviceLevel[], weatherKwh,
     * flags[] (special = Sondereffekt, gap = keine Messwerte, low = unter 0,5 kWh), hasInputs (false = nur das Soll war bekannt).
     * Nicht gemessene Felder sind null. `evaluated` = true, wenn der Tag in die Auswertung eingeht.
     */
    public function GetJournal(int $days)
    {
        $days = max(1, min(LFC_JOURNAL_DAYS, $days));
        $head = ['contractVersion' => LFC_CONTRACT_ACCURACY, 'contractType' => 'accuracy', 'kind' => 'load'];
        if ($this->licensePaused()) { return $head + ['licensed' => false, 'days' => []]; }
        $j = $this->journalLoad();
        krsort($j);
        $oldest = date('Y-m-d', strtotime('today -' . $days . ' days'));
        $flagName = ['sp' => 'special', 'gap' => 'gap', 'low' => 'low'];
        $out = [];
        foreach ($j as $date => $e) {
            if ($date < $oldest) { break; }
            $flags = [];
            foreach ((array)($e['fl'] ?? []) as $f) { $flags[] = $flagName[$f] ?? (string)$f; }
            $soll = (float)($e['k'] ?? 0);
            $ist = isset($e['i']) ? (float)$e['i'] : null;
            $out[] = [
                'date' => (string)$date, 'sollKwh' => $soll, 'istKwh' => $ist,
                'errorPct' => ($ist !== null && $ist > 0) ? round(($soll - $ist) / $ist * 100.0, 1) : null,
                'sollBaseKwh' => $e['kb'] ?? null, 'sollDevicesKwh' => $e['kw'] ?? null, 'istBaseKwh' => $e['ib'] ?? null, 'istDevicesKwh' => $e['iw'] ?? null,
                'tempForecast' => $e['tf'] ?? null, 'tempForecastSource' => $e['ts'] ?? null, 'tempActual' => $e['ti'] ?? null,
                'dayType' => $e['dt'] ?? null, 'presence' => $e['pr'] ?? null, 'neighbors' => $e['nb'] ?? null, 'deviceLevel' => $e['lv'] ?? null,
                'weatherKwh' => $e['dw'] ?? null, 'flags' => $flags, 'hasInputs' => empty($e['bf']),
                'evaluated' => ($ist !== null && $ist >= 0.5 && $soll > 0 && $flags === []),
                'generated' => (int)($e['g'] ?? 0), 'measured' => (int)($e['ev'] ?? 0),
            ];
        }
        return $head + ['licensed' => true, 'days' => $out];
    }

    /** Zahl mit Vorzeichen (+ für positive Werte) und einer Nachkommastelle in der Schreibweise der Sprache. */
    private function numS(float $v): string
    {
        return ($v > 0.05 ? '+' : '') . $this->num($v);
    }

    /** Zahl mit zwei Nachkommastellen in der Schreibweise der Sprache (Faktoren). */
    private function num2(float $v): string
    {
        return number_format($v, 2, $this->t('.'), '');
    }

    /**
     * Zeilen des Güte-Panels aus dem Journal: Name des Labels => ['caption' => Text, 'visible' => bool].
     * Reine Anzeige aus dem gespeicherten Journal, kein Archivzugriff. Zeilen ohne Inhalt bleiben unsichtbar.
     */
    private function journalFormLines(): array
    {
        $j = $this->journalLoad();
        $r365 = $this->journalRows($j, 365);
        $lines = [];
        $hide = ['caption' => '', 'visible' => false];
        if (count($r365) === 0) {
            $lines['GueteEmpty'] = ['caption' => $this->t('ℹ️ No evaluable days yet (%d journal entries so far). Every day the forecast is stored and, from the next day on, compared with the measured consumption; the first evaluation appears after the first complete day.', count($j)), 'visible' => true];
        } else {
            $lines['GueteEmpty'] = $hide;
        }
        foreach ([7 => 'GueteLine7', 30 => 'GueteLine30', 365 => 'GueteLine365'] as $days => $name) {
            $s = $this->journalSummary($this->journalRows($j, $days));
            if ($s['days'] === 0) { $lines[$name] = $hide; continue; }
            $lines[$name] = ['visible' => true, 'caption' => $this->t(
                'Last %d days: %d evaluated · bias %s %% · |Ø error| %s %% · actual/forecast ×%s · Ø %s kWh forecast, %s kWh actual per day',
                $days, $s['days'], $this->numS($s['bias']), $this->num($s['mape']), $this->num2($s['ratio']), $this->num($s['sollKwh']), $this->num($s['istKwh']))];
        }
        // Nach der tatsächlichen Temperatur
        $parts = [];
        foreach ($this->journalByTemperature($r365) as $c) {
            $name = ($c['from'] === null) ? $this->t('below %d °C', (int)$c['to']) : (($c['to'] === null) ? $this->t('from %d °C', (int)$c['from']) : $this->t('%d to %d °C', (int)$c['from'], (int)$c['to']));
            $parts[] = ($c['days'] > 0)
                ? $this->t('%s: %d days, bias %s %%, ×%s', $name, $c['days'], $this->numS($c['bias']), $this->num2($c['ratio']))
                : $this->t('%s: no days', $name);
        }
        $lines['GueteLineTemp'] = ($r365 === []) ? $hide : ['visible' => true, 'caption' => $this->t('By actual outdoor temperature (last year): %s', implode(' · ', $parts))];
        // Woher die Abweichung kommt
        $d = $this->journalDecomposition($this->journalRows($j, 30));
        $lines['GueteLineParts'] = ($d['days'] === 0) ? $hide : ['visible' => true, 'caption' => $this->t(
            'Where the deviation comes from (Ø of %d days in the last 30, kWh per day, + = forecast too high): weather %s · devices %s · base load %s · rest %s · together %s',
            $d['days'], $this->numS($d['weather']), $this->numS($d['devices']), $this->numS($d['base']), $this->numS($d['rest']), $this->numS($d['total']))];
        // Letzte Tage
        $lines['GueteDaysHead'] = ($j === []) ? $hide : ['visible' => true, 'caption' => $this->t('Last days (forecast · actual · deviation · outdoor temperature forecast / actual):')];
        krsort($j);
        $i = 0;
        foreach ($j as $date => $e) {
            if ($i >= 14) { break; }
            if (strtotime((string)$date) >= strtotime('today')) { continue; }   // heute und Zukunft: noch kein Ist
            $soll = (float)($e['k'] ?? 0);
            $ist = isset($e['i']) ? (float)$e['i'] : null;
            $note = [];
            foreach ((array)($e['fl'] ?? []) as $f) {
                if ($f === 'sp') { $note[] = $this->t('⚠️ special effect, not counted'); }
                if ($f === 'gap') { $note[] = $this->t('⚠️ no measured values'); }
                if ($f === 'low') { $note[] = $this->t('⚠️ under 0.5 kWh, not counted'); }
            }
            if ($ist === null && empty($e['fl'])) { $note[] = $this->t('ℹ️ not measured yet'); }
            if (!empty($e['bf'])) { $note[] = $this->t('ℹ️ inputs unknown (from the older snapshot)'); }
            if (in_array((string)($e['ts'] ?? ''), ['clim', 'last', 'base'], true)) { $note[] = $this->t('ℹ️ no weather forecast, only a normal value'); }
            $lines['GueteDay' . $i] = ['visible' => true, 'caption' => $this->t(
                '%s: %s kWh · %s kWh · %s · %s / %s °C%s',
                date('d.m.', strtotime((string)$date)), $this->num($soll), ($ist !== null ? $this->num($ist) : '–'),
                ($ist !== null && $ist > 0 ? $this->numS(($soll - $ist) / $ist * 100.0) . ' %' : '–'),
                isset($e['tf']) ? $this->num((float)$e['tf']) : '–', isset($e['ti']) ? $this->num((float)$e['ti']) : '–',
                $note === [] ? '' : ' · ' . implode(' · ', $note))];
            $i++;
        }
        for (; $i < 14; $i++) { $lines['GueteDay' . $i] = $hide; }
        return $lines;
    }

    // ----------------------------------------------------------------
    //  Feature-Engineering
    // ----------------------------------------------------------------

    /**
     * Bildet den Feature-Vektor eines Tages.
     * $future = true → Prognose-Eingaben (Wettervorhersage, geplante
     * Anwesenheit). $future = false → historische Archivwerte.
     */
    private function dayFeatures(int $ts, bool $future)
    {
        $dt   = $this->dayType($ts);
        $dl   = $this->dayLength($ts);

        if ($future) {
            $temp = $this->forecastTemp($ts);
            $pres = $this->forecastPresence();
        } else {
            $temp = $this->dailyMean($this->ReadPropertyInteger('VAR_TempHistory'), $ts);
            if ($temp === null) { $temp = $this->ReadPropertyFloat('LFC_HDD_Base'); }
            $pres = $this->dailyMean($this->ReadPropertyInteger('VAR_Presence'), $ts);
            if ($pres === null) { $pres = $this->ReadPropertyBoolean('LFC_PresenceInvert') ? 0.0 : 1.0; }
            $pres = $this->applyPresence($pres);
        }

        $base = $this->ReadPropertyFloat('LFC_HDD_Base');
        $hdd  = max(0.0, $base - $temp); // Heizgrad

        return ['dt' => $dt, 'dl' => $dl, 'hdd' => $hdd, 'pres' => $pres];
    }

    /**
     * Gewichtete euklidische Distanz im Feature-Raum.
     * Tagtyp kategorial (harter Aufschlag bei Abweichung), übrige
     * Features auf vergleichbare Skalen normiert.
     */
    private function distance(array $a, array $b)
    {
        // Gewichte (siehe README): Tagtyp dominiert die Form.
        $wDT = 4.0; $wDL = 1.0; $wHDD = 2.0; $wPres = 3.0;
        $sDL = 4.0;  // h
        $sHDD = 8.0; // K

        $d2  = $wDT  * (($a['dt'] !== $b['dt']) ? 1.0 : 0.0);
        $d2 += $wDL  * pow(($a['dl']  - $b['dl'])  / $sDL,  2);
        $d2 += $wHDD * pow(($a['hdd'] - $b['hdd']) / $sHDD, 2);
        $d2 += $wPres * pow(($a['pres'] - $b['pres']), 2);

        return sqrt($d2);
    }

    /**
     * Tagtyp: Sonntag/Feiertag = 2, Samstag = 1, sonst Werktag = 0.
     */
    private function dayType(int $ts)
    {
        if ($this->isHoliday($ts)) { return LFC_DT_SUN; }
        $wd = (int)date('N', $ts); // 1=Mo … 7=So
        if ($wd === 7) { return LFC_DT_SUN; }
        if ($wd === 6) { return LFC_DT_SAT; }
        return LFC_DT_WORK;
    }

    /**
     * Tageslänge (Sonnenscheindauer in Stunden) als Saison-Proxy.
     * CBM-Modell nach Forsythe et al., abhängig von Breitengrad
     * und Tag des Jahres.
     */
    private function dayLength(int $ts)
    {
        $lat = deg2rad($this->ReadPropertyFloat('LFC_Latitude'));
        $n   = (int)date('z', $ts) + 1; // Tag des Jahres 1..366
        $p   = asin(0.39795 * cos(0.2163108 + 2 * atan(0.9671396 * tan(0.00860 * ($n - 186)))));
        $arg = (sin(deg2rad(0.8333)) + sin($lat) * sin($p)) / (cos($lat) * cos($p));
        $arg = max(-1.0, min(1.0, $arg));
        return 24.0 - (24.0 / M_PI) * acos($arg);
    }

    /**
     * Deutsche Feiertage. Bundesweite immer, regionale je nach
     * konfiguriertem Bundesland (LFC_State, '' = nur bundesweite).
     */
    private function isHoliday(int $ts)
    {
        $y     = (int)date('Y', $ts);
        $md    = date('m-d', $ts);
        $ymd   = date('Y-m-d', $ts);
        $state = strtoupper(trim((string)$this->ReadPropertyString('LFC_State')));

        // Bundesweite feste Feiertage
        $fixed = ['01-01', '05-01', '10-03', '12-25', '12-26'];

        // Regionale feste Feiertage je Bundesland
        $heiligeDreiKoenige = ['BW', 'BY', 'ST'];
        $allerheiligen      = ['BW', 'BY', 'NW', 'RP', 'SL'];
        $reformationstag    = ['BB', 'MV', 'SN', 'ST', 'TH', 'HB', 'HH', 'NI', 'SH'];
        if (in_array($state, $heiligeDreiKoenige, true)) { $fixed[] = '01-06'; }
        if (in_array($state, $allerheiligen, true))      { $fixed[] = '11-01'; }
        if (in_array($state, $reformationstag, true))    { $fixed[] = '10-31'; }
        if ($state === 'SL')                              { $fixed[] = '08-15'; } // Mariä Himmelfahrt
        if ($state === 'BE')                              { $fixed[] = '03-08'; } // Frauentag
        if ($state === 'MV')                              { $fixed[] = '03-08'; }
        if ($state === 'TH')                              { $fixed[] = '09-20'; } // Weltkindertag

        if (in_array($md, $fixed, true)) { return true; }

        // Bundesweite osterbasierte Feiertage
        $easter  = easter_date($y); // Ostersonntag (Mittag)
        $movable = [
            strtotime('-2 days', $easter),  // Karfreitag
            strtotime('+1 day',  $easter),  // Ostermontag
            strtotime('+39 days', $easter), // Christi Himmelfahrt
            strtotime('+50 days', $easter), // Pfingstmontag
        ];
        // Fronleichnam (Ostern +60) — regional
        $fronleichnam = ['BW', 'BY', 'HE', 'NW', 'RP', 'SL'];
        if (in_array($state, $fronleichnam, true)) {
            $movable[] = strtotime('+60 days', $easter);
        }
        foreach ($movable as $m) {
            if (date('Y-m-d', $m) === $ymd) { return true; }
        }

        // Buß- und Bettag (Mittwoch vor dem 23.11.) — nur Sachsen
        if ($state === 'SN' && $ymd === $this->bussUndBettag($y)) { return true; }

        return false;
    }

    /** Buß- und Bettag: Mittwoch vor dem 23. November. */
    private function bussUndBettag(int $y): string
    {
        $ref = strtotime($y . '-11-23');
        $dow = (int)date('w', $ref);           // 0=So … 3=Mi
        $back = ($dow >= 3) ? ($dow - 3) : ($dow + 4);
        return date('Y-m-d', strtotime("-{$back} days", $ref));
    }

    // ----------------------------------------------------------------
    //  Archivzugriff
    // ----------------------------------------------------------------

    /**
     * Tagesprofil (slots() Werte, Ø-Leistung in W) eines Tages.
     * Zieht optional konfigurierte Verbraucher (WP, Wallbox) ab,
     * sodass die planbare Grundlast übrig bleibt.
     * Rückgabe null, wenn der Tag kaum Daten hat.
     */
    private function getDayProfile(int $ts, string $mode = 'base')
    {
        $slots = $this->slots();
        $main = $this->dayProfile($this->consumptionVar(), $ts);
        if ($main === null) { return null; }

        foreach ($this->subtractVarIds($mode) as $vid) {
            $sub = $this->dayProfile($vid, $ts);
            if ($sub === null) { continue; }
            // Abgezogen wird nur der Verbrauch dieser Last: ein negativer Wert (umgekehrtes Vorzeichen, Einspeisung,
            // Rauschen um 0) würde sonst Last HINZUFÜGEN und die Grundlast zu hoch lernen. Negatives zählt als 0.
            $neg = 0;
            for ($s = 0; $s < $slots; $s++) {
                if ($sub[$s] < 0.0) { $neg++; }
                $main[$s] = max(0.0, $main[$s] - max(0.0, $sub[$s]));
            }
            if ($neg > 0) { $this->log(LFC_LOG_VERBOSE, $this->t('Deduction variable #%d: %d negative value(s) per slot counted as 0', $vid, $neg)); }
        }
        return $main;
    }

    /**
     * Abzuziehende Variablen je Ziel (Build 152):
     *  'base'   = Grundlast: Abzugsliste plus (bei eingerechneter Wärmepumpe) die Geräte der Temperaturregression,
     *             damit Welten mit und ohne Gerät sich im Lernmaterial nicht mischen,
     *  'total'  = Gesamt für die Prognosegüte der eingerechneten Prognose: Abzugsliste OHNE die Geräte,
     *  'legacy' = Stand vor Build 152 (nur Abzugsliste) für ältere Snapshots.
     */
    private function subtractVarIds(string $mode): array
    {
        $ids = $this->excludeVarIds();
        if ($mode === 'legacy') { return $ids; }
        $wp = $this->wpUsableVarIds();
        if ($mode === 'total') {
            return array_values(array_filter($ids, function ($v) use ($wp) { return !in_array($v, $wp, true); }));
        }
        if ($this->wpInForecast()) {
            foreach ($wp as $v) { if (!in_array($v, $ids, true)) { $ids[] = $v; } }
        }
        return $ids;
    }

    /**
     * Geräte-Variablen, deren Anteil wirklich in die Prognose eingeht: WPDevices ohne die als unplausibel abgelehnten
     * (siehe wpModel()). Ein abgelehntes Gerät wird weder prognostiziert noch von der Grundlast abgezogen - sonst würde
     * ein falscher Wert (z. B. ein Zählerstand in kWh, als Watt gelesen) die Grundlast auf 0 drücken.
     */
    private function wpUsableVarIds(): array
    {
        foreach ($this->wpDevices() as $dev) { $this->wpModel($dev['var'], $dev['mode']); }
        return array_values(array_filter($this->wpVarIds(), function ($v) { return !isset($this->wpRejected[$v]); }));
    }

    /** Variablen der temperaturabhängigen Geräte (WPDevices, bestehend), ohne Doppelte. */
    private function wpVarIds(): array
    {
        $out = [];
        foreach ($this->wpDevices() as $dev) { if (!in_array($dev['var'], $out, true)) { $out[] = $dev['var']; } }
        return $out;
    }

    /** Geräteanteil wird eingerechnet: Schalter an UND mindestens ein Gerät mit Variable. */
    private function wpInForecast(): bool
    {
        return $this->ReadPropertyBoolean('LFC_WPInForecast') && count($this->wpVarIds()) > 0;
    }

    /**
     * Alle abzuziehenden Leistungsvariablen: die manuelle Liste (unverändert, Reihenfolge und
     * Mehrfacheinträge wie eingetragen) plus — nur mit dem Opt-in-Schalter — die automatisch erkannten
     * Wallboxen der NRG-Stack-Hubs, sofern ihre Variable nicht schon in der manuellen Liste steht.
     */
    private function excludeVarIds(): array
    {
        $ids = [];
        foreach ((array)json_decode((string)$this->ReadPropertyString('ExcludeVars'), true) as $row) {
            $vid = (int)($row['VariableID'] ?? 0);
            if ($vid > 0) { $ids[] = $vid; }
        }
        foreach ($this->detectedWallboxes()['use'] as $wb) {
            if (!in_array($wb['powerID'], $ids, true)) { $ids[] = $wb['powerID']; }
        }
        return $ids;
    }

    /**
     * Wallboxen aus den Verträgen der NRG-Stack-Hubs (CHUB_GetFunctions, OHUB_GetFunctions; hinter
     * function_exists — ohne die Hubs bleibt alles wie bisher). Nur mit Opt-in-Schalter.
     * Dieselbe physische Wallbox erscheint bei Nutzung beider Hubs zweimal (gleiche deviceSerial,
     * duplicateOf ist verbundweit bewusst null): je deviceSerial wird GENAU EINE Variable gewählt, sonst
     * würde doppelt abgezogen. Wahl unter den gemessenen, archivierten Kandidaten: erst der aktive Weg
     * (active=false zuletzt), dann die zuletzt aktualisierte Variable. Ohne deviceSerial gilt jede
     * Hub-Instanz/Bezeichnung als eigene Box.
     * Rückgabe: use = [{label, hub, powerID, ageDays}], skipped = [{label, reason}].
     */
    private function detectedWallboxes(): array
    {
        if ($this->wallboxCache !== null) { return $this->wallboxCache; }
        $out = ['use' => [], 'skipped' => []];
        if (!$this->ReadPropertyBoolean('LFC_AutoWallboxes')) { return $this->wallboxCache = $out; }

        $aid = $this->getArchiveID();
        $groups = [];
        foreach ($this->hubChargers() as $f) {
            $pid    = (int)($f['powerID'] ?? 0);
            $serial = trim((string)($f['deviceSerial'] ?? ''));
            $label  = trim((string)($f['label'] ?? '')) !== '' ? trim((string)$f['label']) : ($serial !== '' ? 'Wallbox ' . $serial : 'Wallbox');
            $key    = ($serial !== '') ? 'sn:' . $serial : 'hub:' . $f['_hub'] . ':' . ($f['_instance'] ?? 0) . ':' . $label;
            $exists = ($pid > 0 && IPS_VariableExists($pid));
            $c = [
                'label' => $label, 'hub' => $f['_hub'], 'powerID' => $pid, 'exists' => $exists,
                'measured' => !empty($f['measured']), 'logged' => ($exists && $aid > 0 && $this->isLogged($aid, $pid)),
                'active' => array_key_exists('active', $f) ? ($f['active'] === false ? 0 : 2) : 1, // false=0 < unbekannt=1 < true=2
                'ageDays' => null,
            ];
            if ($exists) {
                $v = IPS_GetVariable($pid);
                $c['ageDays'] = (time() - max((int)$v['VariableUpdated'], (int)$v['VariableChanged'])) / 86400;
            }
            $groups[$key][] = $c;
        }
        foreach ($groups as $cands) {
            $ok = array_values(array_filter($cands, function ($c) { return $c['exists'] && $c['measured'] && $c['logged']; }));
            if (count($ok) === 0) {
                $c = $cands[0];
                $reason = !$c['exists'] ? $this->t('charging power missing') : (!$c['measured'] ? $this->t('power not measured') : $this->t('charging power not archived'));
                $out['skipped'][] = ['label' => $c['label'], 'reason' => $reason];
                continue;
            }
            usort($ok, function ($a, $b) {
                if ($a['active'] !== $b['active']) { return $b['active'] <=> $a['active']; }
                return ($a['ageDays'] ?? 1e9) <=> ($b['ageDays'] ?? 1e9);
            });
            $out['use'][] = ['label' => $ok[0]['label'], 'hub' => $ok[0]['hub'], 'powerID' => $ok[0]['powerID'], 'ageDays' => $ok[0]['ageDays']];
        }
        return $this->wallboxCache = $out;
    }

    /**
     * Alle Wallboxen der Hub-Verträge, ein Eintrag je Gerät mit '_hub' und '_instance' ergänzt.
     * protected = Testnaht des Prüfstands. Ohne Hubs (Funktion fehlt) leer, kein Fehler.
     */
    protected function hubChargers(): array
    {
        $out = [];
        foreach (['CHUB' => 'ChargerHub', 'OHUB' => 'OCPPHub'] as $prefix => $hub) {
            $fn = $prefix . '_GetFunctions';
            if (!function_exists($fn)) { continue; }
            foreach (IPS_GetInstanceList() as $iid) {
                $m = @IPS_GetModule(IPS_GetInstance($iid)['ModuleInfo']['ModuleID']);   // @: Instanzen ohne geladenes Modul melden sonst eine Warnung ins Formular
                if (($m['Prefix'] ?? '') !== $prefix) { continue; }
                $funcs = @$fn($iid);
                if (!is_array($funcs)) { continue; }
                foreach ($funcs as $f) {
                    if (is_array($f) && ($f['function'] ?? '') === 'charger') { $f['_hub'] = $hub; $f['_instance'] = $iid; $out[] = $f; }
                }
            }
        }
        return $out;
    }

    /** Status-Zeile zur automatischen Wallbox-Erkennung (leer ohne Opt-in). */
    private function wallboxNotices(): string
    {
        if (!$this->ReadPropertyBoolean('LFC_AutoWallboxes')) { return ''; }
        $w = $this->detectedWallboxes();
        $out = '';
        if (count($w['use']) > 0) {
            $out .= ' | ' . $this->t('🔌 Wallboxes subtracted automatically: %s', implode(', ', array_map(function ($x) { return $x['label'] . ' (' . $x['hub'] . ')'; }, $w['use'])));
            $stale = array_filter($w['use'], function ($x) { return ($x['ageDays'] ?? 0) > 7; });
            foreach ($stale as $x) { $out .= ' | ' . $this->t('⚠️ %s: no update for %.1f days', $x['label'], $x['ageDays']); }
            $manual = array_filter((array)json_decode((string)$this->ReadPropertyString('ExcludeVars'), true), function ($r) { return (int)($r['VariableID'] ?? 0) > 0; });
            if (count($manual) > 0) { $out .= ' | ' . $this->t('ℹ️ Manual deduction list also active — if it contains the same wallboxes, they are subtracted twice'); }
        } else {
            $out .= ' | ' . $this->t('ℹ️ Automatic wallbox detection: no wallbox with an archived charging power found');
        }
        foreach ($w['skipped'] as $x) { $out .= ' | ' . $this->t('⚠️ %s (%s) — ignored', $x['label'], $x['reason']); }
        return $out;
    }

    /**
     * Archivzugriff ohne native Warnung. Ein defekter Datensatz im Archiv („Aggregation von Datensatz aus der Zukunft fehlgeschlagen“,
     * „Ungültige Aggregation hour …“) lässt AC_GetAggregatedValues/AC_GetLoggedValues `false` liefern und schreibt zusätzlich eine
     * PHP-Warnung ins Meldungslog. Die Aufrufer prüfen `is_array()` und rechnen ohne den betroffenen Tag weiter; nur die Warnung
     * (bei jedem Neuaufbau, Fund Dashboard-Sitzung/Forum 01.12.2026) soll nicht mehr erscheinen. Ein bloßes `@` reicht nicht: IP-Symcon
     * hat einen eigenen Error-Handler, der trotz `@` aufgerufen wird. Deshalb für die Dauer genau dieses Aufrufs ein No-Op-Handler
     * (ohne einschränkenden Error-Level: ob E_WARNING oder E_USER_WARNING ankommt, ist von außen nicht bekannt), danach wiederhergestellt.
     * Das Ergebnis bleibt unverändert (Array oder `false`).
     */
    private function aggregatedQuiet(int $aid, int $vid, int $level, int $start, int $end)
    {
        set_error_handler(function () { return true; });
        try {
            return AC_GetAggregatedValues($aid, $vid, $level, $start, $end, 0);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Stundenzeilen einer Leistungs- oder Zeitreihenvariablen aus der 5-Minuten-Stufe (Build 210). Die Stunden- und Tagesstufe des
     * Archivs rechnen bei Variablen, die mit „ein Wert je Minute“ verdichtet sind, nicht zuverlässig (Fund Archiv-Doktor 26.12.2026:
     * auf Dietmars Anlage Tagessumme der Stufe 1 bis 30 % zu hoch, einzelne Stunden der Stufe 0 über 10 % daneben); die 5-Minuten-Stufe
     * stimmt. Rückgabe wie Stufe 0: eine Zeile je Stunde (`TimeStamp` = Stundenbeginn, `Avg` = zeitgewichtetes Mittel der 5-Minuten-Zeilen).
     * Liefert die 5-Minuten-Stufe nichts (zu alte Daten, nicht verfügbar), gilt unverändert das Stundenaggregat.
     * Rückgabe: Array oder `false` wie bei aggregatedQuiet().
     */
    private function hourlyRowsQuiet(int $aid, int $vid, int $start, int $end)
    {
        $fine = $this->aggregatedQuiet($aid, $vid, 5, $start, $end);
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
        return $this->aggregatedQuiet($aid, $vid, 0, $start, $end);
    }

    /**
     * Die Tage mit den größten Werten aus der Tagesstufe (Stufe 1) als Kandidaten — die Tagesstufe taugt bei Leistungsvariablen nur
     * zur Auswahl, nicht für den Wert selbst (siehe hourlyRowsQuiet). Rückgabe: [[Tagesbeginn, Stufe-1-Wert], …], größte zuerst.
     */
    private function topDays(array $rows, string $key, int $n): array
    {
        $c = [];
        foreach ($rows as $r) {
            if (!isset($r['TimeStamp'])) { continue; }
            $c[] = [(int)$r['TimeStamp'], (float)($r[$key] ?? 0)];
        }
        usort($c, function ($a, $b) { return $b[1] <=> $a[1]; });
        return array_slice($c, 0, $n);
    }

    /** 5-Minuten-Zeilen eines Tages; null, wenn die Stufe nichts liefert. */
    private function fineDay(int $aid, int $vid, int $dayTs)
    {
        $s = strtotime('today', $dayTs);
        $rows = $this->aggregatedQuiet($aid, $vid, 5, (int)$s, (int)$this->clampEnd($this->dayEndExclusive($s) - 1));
        return (is_array($rows) && count($rows) > 0) ? $rows : null;
    }

    /** Wie aggregatedQuiet für AC_GetLoggedValues (Rohwerte). */
    private function loggedQuiet(int $aid, int $vid, int $start, int $end, int $limit)
    {
        set_error_handler(function () { return true; });
        try {
            return AC_GetLoggedValues($aid, $vid, $start, $end, $limit);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Ø-Leistung (W) je Slot einer Variablen für einen Tag.
     * 60 min: schnell über AC_GetAggregatedValues (Stundenaggregat).
     * <60 min: zeitgewichtet aus den Rohwerten (AC_GetLoggedValues).
     * Erwartet eine LEISTUNGS-Variable (W). Rückgabe null bei
     * unzureichender Datenlage (< halber Tag belegt).
     */
    /**
     * Exklusives Tagesende (nächste lokale Mitternacht) von $start —
     * DST-sicher statt fixer 86400s-Arithmetik: liefert an Umstellungstagen
     * korrekt 23h/25h statt immer 24h. `strtotime('tomorrow', …)` rechnet in
     * Kalendertagen, nicht in Sekunden, und respektiert damit automatisch
     * Zeitumstellungen (PHP-Verhalten, kein manuelles DST-Handling nötig).
     * Fund: Verbundweite DST-Prüfung (Dashboard, 26.08.2026) — die alte
     * `$start + 86400 - 1`-Grenze überlappte am 23h-Tag (März) 1h in den
     * Folgetag hinein bzw. schnitt am 25h-Tag (Oktober) die letzte reale
     * Stunde ab. Betrifft hier direkt die k-NN-Trainingsprofile
     * (dayProfile()/integratedProfile()) — ein Umstellungstag unter den
     * nächsten Nachbarn wäre sonst systematisch leicht verfälscht.
     */
    private function dayEndExclusive(int $start): int
    {
        return strtotime('tomorrow', $start);
    }

    /** Tagesprofil je Variable und Tag, einmal je Aufruf: die fünf Prognosetage lesen dieselbe Historie (Build 211). */
    private function dayProfile(int $varID, int $ts)
    {
        $key = $varID . '|' . strtotime('today', $ts);
        if (!array_key_exists($key, $this->dayProfileCache)) { $this->dayProfileCache[$key] = $this->readDayProfile($varID, $ts); }
        return $this->dayProfileCache[$key];
    }

    private function readDayProfile(int $varID, int $ts)
    {
        if ($varID <= 0 || !IPS_VariableExists($varID)) { return null; }
        $aid = $this->getArchiveID();
        if ($aid === 0 || !$this->isLogged($aid, $varID)) { return null; }

        $slots = $this->slots();
        $start = strtotime('today', $ts);
        $end   = $this->clampEnd($this->dayEndExclusive($start) - 1);

        // Energiezähler (Wh/kWh, im Archiv als „Zähler“ aggregiert): das Archiv liefert je Zeitraum den Verbrauch, nicht den Stand
        if ($this->isCounterVar($varID)) {
            return $this->counterDayProfile((int)$aid, (int)$varID, (int)$start, (int)$end, $slots);
        }

        if ($this->slotMinutes() === 60) {
            $profile = array_fill(0, $slots, null);
            $hits = array_fill(0, $slots, 0);
            $rows = $this->hourlyRowsQuiet((int)$aid, (int)$varID, (int)$start, (int)$end); // Stunden aus der 5-Minuten-Stufe (Build 210)
            if (!is_array($rows) || count($rows) === 0) { return null; }
            foreach ($rows as $r) {
                $h = (int)date('G', $r['TimeStamp']);
                if ($h < 0 || $h >= $slots) { continue; }
                $v = (float)$r['Avg'];
                // Zeitumstellung Oktober: Wanduhr-Stunde 2 kommt real ZWEIMAL
                // vor — beide Archivzeilen liefern denselben date('G')-Wert.
                // Bisher schrieb die zweite Zeile die erste stillschweigend
                // über (eine reale Stunde ging verloren); jetzt gemittelt.
                if ($hits[$h] > 0) { $profile[$h] = ($profile[$h] * $hits[$h] + $v) / ($hits[$h] + 1); }
                else { $profile[$h] = $v; }
                $hits[$h]++;
            }
            return $this->scaleProfile($this->finishProfile($profile, $slots), $varID);
        }

        return $this->scaleProfile($this->integratedProfile($aid, $varID, $start, $end, $slots), $varID);
    }

    /** Profil auf W normieren (Einheit je Variable: manuell oder automatisch). */
    private function scaleProfile($profile, int $varID)
    {
        if (!is_array($profile)) { return $profile; }
        $f = $this->varPowerFactor($varID);
        if ($f === 1.0) { return $profile; }
        foreach ($profile as $i => $v) { if ($v !== null) { $profile[$i] = $v * $f; } }
        return $profile;
    }

    /**
     * Zeitgewichtetes Slot-Profil aus den Rohwerten. Jeder geloggte Wert
     * gilt bis zum nächsten Wechsel; die Leistung wird über die Slots
     * integriert (Ø-Leistung = Σ v·Δt / Σ Δt je Slot).
     */
    private function integratedProfile(int $aid, int $varID, int $start, int $end, int $slots)
    {
        // Slots sind WANDUHR-Slots (Slot i = i-te Viertelstunde/Halbstunde nach Wanduhr), unabhängig
        // von der realen Taglänge. Bis Build 119 wurde die reale Taglänge (25 h/23 h an Umstellungstagen)
        // durch $slots geteilt: ein historischer Umstellungstag stand dann als Nachbar in einem
        // "verstrichene Zeit"-Raster (Slot 38 = 09:25 statt 09:30, Abend um bis zu 35 min verschoben) und
        // verfälschte die Prognose um bis zu ca. 6 % je Slot, am 28.03.2027 die Abendspitze um einen Slot
        // (Fund: Prüfstand für EMS-Anfrage, 20.09.2026). Jetzt: jeder Zeitpunkt wird über seine Wanduhrzeit
        // dem Slot zugeordnet. Die doppelte Stunde im Oktober fließt gewichtet in dieselben Slots (Mittel),
        // die fehlende im März bleibt leer und wird von finishProfile() vorwärts gefüllt — wie im 60-min-Pfad.
        $slotSec = 86400 / $slots;

        // Wert, der zu Tagesbeginn aktiv ist (letzter Wechsel davor).
        $carry = null;
        $pre = $this->loggedQuiet((int)$aid, (int)$varID, 0, (int)($start - 1), 1);
        if (is_array($pre) && count($pre) > 0) { $carry = (float)$pre[0]['Value']; }

        $rows = $this->loggedQuiet((int)$aid, (int)$varID, (int)$start, (int)$end, 0);
        if (!is_array($rows)) { $rows = []; }
        usort($rows, function ($a, $b) { return $a['TimeStamp'] <=> $b['TimeStamp']; });

        // Zeitachse aufbauen: (Zeit, Wert) ab Tagesbeginn.
        $points = [];
        $first  = ($carry !== null) ? $carry : (count($rows) > 0 ? (float)$rows[0]['Value'] : null);
        $points[] = ['t' => $start, 'v' => $first];
        foreach ($rows as $r) {
            $t = (int)$r['TimeStamp'];
            if ($t > $start && $t <= $end) { $points[] = ['t' => $t, 'v' => (float)$r['Value']]; }
        }
        if ($first === null && count($points) <= 1) { return null; }

        $sumW   = array_fill(0, $slots, 0.0);
        $sumSec = array_fill(0, $slots, 0.0);
        $cnt    = count($points);
        for ($p = 0; $p < $cnt; $p++) {
            $v  = $points[$p]['v'];
            if ($v === null) { continue; }
            $t0 = $points[$p]['t'];
            $t1 = ($p + 1 < $cnt) ? $points[$p + 1]['t'] : ($end + 1);
            while ($t0 < $t1) {
                $wall    = (int)date('G', $t0) * 3600 + (int)date('i', $t0) * 60 + (int)date('s', $t0); // Sekunden seit Wanduhr-Mitternacht
                $slot    = (int)floor($wall / $slotSec);
                if ($slot < 0 || $slot >= $slots) { break; }
                // Slotgrenzen liegen an vollen Minuten; Umstellungen an vollen Stunden, also nie innerhalb eines Slots.
                $segEnd  = min($t1, $t0 + (int)ceil(($slot + 1) * $slotSec - $wall));
                $dur     = $segEnd - $t0;
                if ($dur <= 0) { break; }
                $sumW[$slot]   += $v * $dur;
                $sumSec[$slot] += $dur;
                $t0 = $segEnd;
            }
        }

        $profile = array_fill(0, $slots, null);
        for ($s = 0; $s < $slots; $s++) {
            if ($sumSec[$s] > 0) { $profile[$s] = $sumW[$s] / $sumSec[$s]; }
        }
        return $this->finishProfile($profile, $slots);
    }

    /** Mindestabdeckung prüfen und Lücken per Nachbarwert füllen. */
    private function finishProfile(array $profile, int $slots)
    {
        $have = 0;
        foreach ($profile as $v) { if ($v !== null) { $have++; } }
        if ($have < $slots / 2) { return null; }

        $last = 0.0;
        for ($s = 0; $s < $slots; $s++) {
            if ($profile[$s] === null) { $profile[$s] = $last; }
            else { $last = $profile[$s]; }
        }
        return $profile;
    }

    /**
     * Tagesmittel einer Variablen aus dem Archiv (z.B. Temperatur,
     * Anwesenheitsanteil). Rückgabe null bei fehlenden Daten.
     */
    private function dailyMean(int $varID, int $ts)
    {
        if ($varID <= 0 || !IPS_VariableExists($varID)) { return null; }
        $aid = $this->getArchiveID();
        if ($aid === 0 || !$this->isLogged($aid, $varID)) { return null; }

        $start = strtotime('today', $ts);
        $end   = $this->clampEnd($this->dayEndExclusive($start) - 1);

        // Mittel der Stundenwerte statt der Tagesstufe (Build 210): Stufe 1 rechnet bei „ein Wert je Minute“ verdichteten Variablen
        // unzuverlässig (Archiv-Doktor 26.12.2026), 24 Stundenwerte bleiben billig. Ohne Stundenwerte gilt die Tagesstufe wie bisher.
        $hours = $this->aggregatedQuiet((int)$aid, (int)$varID, 0 /* stündlich */, (int)$start, (int)$end);
        if (is_array($hours) && count($hours) > 0) {
            $sum = 0.0; $n = 0;
            foreach ($hours as $h) { if (isset($h['Avg'])) { $sum += (float)$h['Avg']; $n++; } }
            if ($n > 0) { return $sum / $n; }
        }
        $rows = $this->aggregatedQuiet((int)$aid, (int)$varID, 1 /* täglich */, (int)$start, (int)$end);
        if (!is_array($rows) || count($rows) === 0) { return null; }
        return (float)$rows[0]['Avg'];
    }

    private function getArchiveID()
    {
        $ids = IPS_GetInstanceListByModuleID(LFC_ARCHIVE_GUID);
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
     * Ereignisse für das Lernmaterial über die ganze Lookback-Tiefe, je Request einmal. Die Tiefe
     * hängt am Bestand des EMS (höchstens 500 Einträge, erst ab dem Zeitpunkt, an dem das EMS sie
     * führt) — ältere Tage sind dann schlicht nicht markiert. Ohne EMS leer, nichts ändert sich.
     */
    private function poolSpecialEvents(int $lookbackDays): array
    {
        if ($this->poolEvents === null) {
            try {
                $this->poolEvents = $this->fetchSpecialEvents($lookbackDays);
            } catch (\Throwable $e) {
                $this->log(LFC_LOG_BASIC, $this->t('EMS_GetSpecialEvents not readable for the learning material: %s', $e->getMessage()));
                $this->poolEvents = [];
            }
        }
        return $this->poolEvents;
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
        // ausgeschlossen, LFC_Accuracy blieb dauerhaft bei „Noch keine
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
            $this->log(LFC_LOG_BASIC, $this->t(
                'EMS_GetSpecialEvents returns contract %s, only major %d is supported — special-effect exclusion disabled until the module is updated.',
                $verStr, self::EMS_EVENTS_MAJOR
            ));
            return [];
        }
        $list = $events['events'] ?? $events;
        return is_array($list) ? $list : [];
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
     * Ist die Variable im Archiv geloggt? Verhindert Archiv-Warnungen
     * ("Logging nicht verfügbar") bei nicht archivierten Variablen. Cache
     * je Request. Ohne Logging liefern die Leser sauber null.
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
     * fehlgeschlagen" auszulösen (Fund: Beta-Tester somm, 16.09.2026,
     * bestätigtes, ungelöstes Symcon-Core-Verhalten, keine offizielle
     * Lösung dokumentiert — wir können es nur seltener machen, nicht
     * ausschließen).
     */
    private function clampEnd(int $end): int
    {
        return min($end, time() - 2);
    }

    /**
     * Namen aller konfigurierten, aber NICHT archivierten Variablen — für eine
     * klare Statusmeldung. Nicht archivierte Abzugs-Variablen können nicht
     * abgezogen werden, Historien-Variablen fließen nicht in die Prognose ein.
     */
    private function unloggedVars(): array
    {
        $aid = $this->getArchiveID();
        if ($aid === 0) { return [$this->t('(no Archive Control found)')]; }

        $missing = [];
        $check = function (int $vid) use ($aid, &$missing) {
            if ($vid > 0 && IPS_VariableExists($vid) && !$this->isLogged($aid, $vid)) {
                $missing[] = IPS_GetName($vid);
            }
        };

        $check($this->consumptionVar());
        $check($this->ReadPropertyInteger('VAR_TempHistory'));
        $check($this->ReadPropertyInteger('VAR_Presence'));
        foreach ((array)json_decode((string)$this->ReadPropertyString('ExcludeVars'), true) as $row) {
            $check((int)($row['VariableID'] ?? 0));
        }
        foreach ((array)json_decode((string)$this->ReadPropertyString('WPDevices'), true) as $row) {
            $check((int)($row['PowerVar'] ?? 0));
        }
        $check($this->ReadPropertyInteger('VAR_WP_Power'));

        return array_values(array_unique($missing));
    }

    /**
     * Laufende Plausibilitätskontrolle: läuft bei JEDEM Rebuild() automatisch mit
     * (kein separater Zeitplan nötig — nutzt den ohnehin vorhandenen Intervall-
     * Timer des Moduls). Prüft, ob die für die Prognose genutzten Messwerte
     * überhaupt noch aktuell hereinkommen — anders als unloggedVars() (prüft nur
     * die Konfiguration: "ist Archivierung eingeschaltet") erkennt das auch eine
     * zur Laufzeit ausgefallene Quelle (z. B. abgebrochene Modbus-Verbindung),
     * die weiter als archiviert gilt, aber keine frischen Werte mehr liefert.
     *
     * Zwei Schwellen, bewusst unterschiedlich (Lektion 09.08.2026: eine erste
     * Fassung meldete den Wallbox-Ladewert einer kaum genutzten Wallbox
     * fälschlich als "kaputt", obwohl "seit 3 Wochen konstant 0 kW" bei einem
     * optionalen Verbraucher schlicht "niemand hat geladen" bedeuten kann):
     * Hausverbrauch MUSS in jedem 48h-Fenster echt schwanken (ein Haus hat
     * nie über zwei volle Tage exakt konstante Last) — kurze, strenge Schwelle.
     * Abzugsliste/WP-Geräte sind OPTIONALE Lasten (Wallbox, Wärmepumpe/Klima),
     * die legitim wochenlang inaktiv sein können (kein Ladevorgang, Saison
     * ohne Heizen/Kühlen) — deutlich längere, lockere Schwelle, damit nur eine
     * wirklich verdächtig lange Stille auffällt, nicht der Normalfall.
     */
    private function checkDataPlausibility(): array
    {
        $warnings = [];
        $check = function (int $vid, string $label, int $staleSec) use (&$warnings) {
            if ($vid <= 0 || !IPS_VariableExists($vid)) { return; }
            // Letztes Lebenszeichen = letzte AKTUALISIERUNG, nicht letzte Wertänderung: eine Ladeleistung, die
            // wochenlang regulär gemeldet 0 W ist (Wallbox ungenutzt), ändert ihren Wert nie und wäre sonst
            // fälschlich "seit Monaten ohne Messwert" (Fund 20.09.2026: frische Hub-Variable mit
            // VariableChanged = 01.01.). Umgekehrt zeigte die alte Angabe bei einer wirklich toten Variable
            // die letzte Wertänderung (64 Tage) statt der letzten Aktualisierung (50 Tage).
            $v   = IPS_GetVariable($vid);
            $age = time() - max((int)$v['VariableUpdated'], (int)$v['VariableChanged']);
            if ($age > $staleSec) {
                $warnings[] = $this->t('%s: no new measured value for %.1f days', $label, $age / 86400);
            }
        };

        $check($this->consumptionVar(), $this->t('House consumption'), 48 * 3600);
        foreach ((array)json_decode((string)$this->ReadPropertyString('ExcludeVars'), true) as $row) {
            $vid = (int)($row['VariableID'] ?? 0);
            $check($vid, $vid > 0 && IPS_VariableExists($vid) ? IPS_GetName($vid) : $this->t('Deduction list'), 30 * 86400);
        }
        foreach ((array)json_decode((string)$this->ReadPropertyString('WPDevices'), true) as $row) {
            $vid = (int)($row['PowerVar'] ?? 0);
            $check($vid, $vid > 0 && IPS_VariableExists($vid) ? IPS_GetName($vid) : $this->t('Heat pump device'), 30 * 86400);
        }
        // Ein Energiezähler, den das Archiv nicht als Zähler führt, würde als Leistung gelesen (Mittel der Stände, Unsinn): melden
        $counterVars = [$this->consumptionVar(), $this->ReadPropertyInteger('VAR_WP_Power')];
        foreach ((array)json_decode((string)$this->ReadPropertyString('ExcludeVars'), true) as $row) { $counterVars[] = (int)($row['VariableID'] ?? 0); }
        foreach ((array)json_decode((string)$this->ReadPropertyString('WPDevices'), true) as $row) { $counterVars[] = (int)($row['PowerVar'] ?? 0); }
        foreach (array_unique($counterVars) as $vid) {
            try {   // eine Zusatzprüfung darf die Statuszeile nie verhindern
                if ($vid > 0 && IPS_VariableExists($vid) && $this->looksLikeEnergyCounter($vid) && $this->isLogged($this->getArchiveID(), $vid) && !$this->isCounterVar($vid)) {
                    $warnings[] = $this->t('“%s” looks like an energy counter (%s), but the archive does not store it as “Counter” — set the aggregation type of the variable to “Counter” in the archive, otherwise the readings are taken as power', IPS_GetName($vid), $this->varProfileSuffix($vid));
                }
            } catch (\Throwable $e) {
            }
        }

        return $warnings;
    }

    /** Minuten je Slot (60, 30 oder 15). */
    private function slotMinutes(): int
    {
        $m = $this->ReadPropertyInteger('LFC_Resolution');
        return in_array($m, [15, 30, 60], true) ? $m : 60;
    }

    /** Anzahl Slots pro Tag (24, 48 oder 96). */
    private function slots(): int
    {
        return (int)(1440 / $this->slotMinutes());
    }

    /** Dauer eines Slots in Stunden (für die Energie-/kWh-Rechnung). */
    private function slotHours(): float
    {
        return $this->slotMinutes() / 60.0;
    }

    // ----------------------------------------------------------------
    //  Prognose-Eingaben
    // ----------------------------------------------------------------

    private function forecastTemp(int $ts)
    {
        return $this->forecastTempInfo($ts)['t'];
    }

    /**
     * Vorhersagetemperatur eines Tages samt Quelle (für das Journal): ['t' => °C, 'src' => 'owm'|'pvf'|'daily'|'ident'|'clim'|'last'|'base'].
     * 'clim' = saisonales Normal, 'last' = gestriger Mittelwert, 'base' = Heizgrenze als letzter Ausweg (keine echte Vorhersage).
     */
    private function forecastTempInfo(int $ts): array
    {
        if ($this->fcTempCache === null) {
            $this->fcTempSource = '';
            $this->fcTempCache = $this->buildForecastTemps();
        }
        // Auf lokale Mitternacht normiert VOR der Division — sonst würde ein
        // $ts mitten am Tag den Tagesoffset über eine Zeitumstellung hinweg
        // (23h/25h-Tag dazwischen) im Grenzfall falsch runden.
        $offset = (int)round((strtotime('today', $ts) - strtotime('today')) / 86400);
        if (isset($this->fcTempCache[$offset]) && $this->fcTempCache[$offset] !== null) {
            return ['t' => $this->fcTempCache[$offset], 'src' => $this->fcTempSource];
        }
        // Fallback-Kaskade: saisonales Normal (Klimatologie) → gestern → Basis.
        $clim = $this->climatologyTemp($ts);
        if ($clim !== null) { return ['t' => $clim, 'src' => 'clim']; }
        $t = $this->dailyMean($this->ReadPropertyInteger('VAR_TempHistory'), strtotime('yesterday'));
        return ($t !== null) ? ['t' => $t, 'src' => 'last'] : ['t' => $this->ReadPropertyFloat('LFC_HDD_Base'), 'src' => 'base'];
    }

    /**
     * Ermittelt die Vorhersage-Tagesmittel [0=>heute,1=>morgen,2=>übermorgen].
     * Modul-agnostisch: keine Instanz-ID fest verdrahtet. Nicht ermittelbare
     * Tage bleiben null (Klimatologie-Fallback greift in forecastTemp).
     */
    private function buildForecastTemps()
    {
        $mode = $this->ReadPropertyInteger('LFC_TempFcMode');

        switch ($mode) {
            case LFC_FC_DAILY:
                $this->fcTempSource = 'daily';
                return $this->forecastFromDailyVars();

            case LFC_FC_IDENT:
                $this->fcTempSource = 'ident';
                return $this->forecastFromIdentPattern();

            case LFC_FC_AUTO:
            default:
                // OpenWeatherData automatisch finden und auswerten.
                $owm = $this->owmInstance();
                if ($owm > 0) {
                    $res = $this->aggregateForecastSlots(
                        $owm, LFC_OWM_IDENT_TIME, LFC_OWM_IDENT_MIN, LFC_OWM_IDENT_MAX,
                        0, LFC_OWM_MAX_SLOTS
                    );
                    if (array_filter($res, function ($v) { return $v !== null; }) !== []) {
                        $this->fcTempSource = 'owm';
                        return $res;
                    }
                    $this->log(LFC_LOG_VERBOSE, $this->t('OWM found, but no hourly forecast (enabled?)'));
                }
                // Zweite Quelle (Build 152): Temperaturvorhersage der PVPrognose (Open-Meteo).
                $pvf = $this->pvfTemperatures();
                if ($pvf !== null) { $this->fcTempSource = 'pvf'; return $pvf['days']; }
                // Sonst leer lassen → Klimatologie übernimmt in forecastTemp.
                return $this->emptyTempForecast();
        }
    }

    /**
     * Temperaturvorhersage der PVPrognose (PVF_GetTemperatureForecast, Vertrag 1.0, Open-Meteo) als zweite Quelle
     * nach OpenWeatherData, vor dem saisonalen Normal. Rückgabe ['id' => Instanz, 'days' => [Offset => Tagesmittel|null]]
     * oder null (keine PVPrognose, Funktion fehlt, keine Werte, unbekannte Vertrags-Major).
     * Hinter function_exists: ohne PVPrognose bleibt alles wie bisher (Eigenständigkeit).
     */
    private function pvfTemperatures()
    {
        if (!function_exists('PVF_GetTemperatureForecast')) { return null; }
        $ids = IPS_GetInstanceListByModuleID(LFC_PVF_GUID);
        if (!is_array($ids)) { return null; }
        foreach ($ids as $id) {
            $days = $this->emptyTempForecast();
            $any = false;
            for ($o = 0; $o <= LFC_MAX_OFFSET; $o++) {
                try { $r = PVF_GetTemperatureForecast($id, $o); } catch (\Throwable $e) { continue 2; }
                if (!is_array($r) || (int)explode('.', (string)($r['contractVersion'] ?? '1.0'))[0] !== 1) { continue 2; }
                if (isset($r['mean']) && $r['mean'] !== null) { $days[$o] = (float)$r['mean']; $any = true; }
            }
            if ($any) { return ['id' => (int)$id, 'days' => $days]; }
        }
        return null;
    }

    /** [0=>null, 1=>null, ...] über den vollen Horizont — Fallback-Gerüst. */
    private function emptyTempForecast(): array
    {
        $out = [];
        for ($o = 0; $o <= LFC_MAX_OFFSET; $o++) { $out[$o] = null; }
        return $out;
    }

    /** Modus DAILY: direkte Tagesmittel-Variablen über den vollen Horizont. */
    private function forecastFromDailyVars()
    {
        $out = $this->emptyTempForecast();
        $map = [
            0 => 'VAR_TempFc_D0', 1 => 'VAR_TempFc_D1', 2 => 'VAR_TempFc_D2',
            3 => 'VAR_TempFc_D3', 4 => 'VAR_TempFc_D4',
        ];
        foreach ($map as $off => $prop) {
            $vid = $this->ReadPropertyInteger($prop);
            if ($vid > 0 && IPS_VariableExists($vid)) {
                $out[$off] = (float)GetValue($vid);
            }
        }
        return $out;
    }

    /** Modus IDENT: frei konfigurierte Slot-Idents aggregieren. */
    private function forecastFromIdentPattern()
    {
        $parent  = $this->ReadPropertyInteger('LFC_FcParentID');
        $patLow  = trim((string)$this->ReadPropertyString('LFC_FcTempIdentLow'));
        $patHigh = trim((string)$this->ReadPropertyString('LFC_FcTempIdentHigh'));
        $patTime = trim((string)$this->ReadPropertyString('LFC_FcTimeIdent'));
        $start   = $this->ReadPropertyInteger('LFC_FcStartIndex');
        $count   = $this->ReadPropertyInteger('LFC_FcCount');

        if ($parent <= 0 || !IPS_ObjectExists($parent) || $patLow === '' || $patTime === '') {
            $this->log(LFC_LOG_VERBOSE, $this->t('Temperature forecast ident mode configured incompletely'));
            return $this->emptyTempForecast();
        }
        return $this->aggregateForecastSlots($parent, $patTime, $patLow, $patHigh, $start, $count);
    }

    /**
     * Aggregiert nummerierte Slot-Variablen zu Tagesmitteln je Kalendertag.
     * Bucketing über den Unix-Zeitstempel jedes Slots; (Min+Max)/2, falls
     * ein Max-Muster angegeben ist. Wird von Auto- und Ident-Modus genutzt.
     */
    private function aggregateForecastSlots(int $parent, string $patTime, string $patLow, string $patHigh, int $start, int $count)
    {
        $today = strtotime('today');
        $sum = []; $cnt = [];
        for ($o = 0; $o <= LFC_MAX_OFFSET; $o++) { $sum[$o] = 0.0; $cnt[$o] = 0; }

        for ($i = $start; $i < $start + $count; $i++) {
            $tId = $this->identToVar($parent, $patTime, $i);
            $lId = $this->identToVar($parent, $patLow,  $i);
            if ($tId === 0 || $lId === 0) { continue; }

            $slotTs = (int)GetValue($tId);
            if ($slotTs <= 0) { continue; }
            // Auf lokale Mitternacht normiert VOR der Division (DST-sicher,
            // wie forecastTemp()) — sonst könnte der Tagesoffset über eine
            // Zeitumstellung hinweg im Grenzfall falsch abgerundet werden.
            $off = (int)round((strtotime('today', $slotTs) - $today) / 86400);
            if ($off < 0 || $off > LFC_MAX_OFFSET) { continue; } // nur heute..Horizontende

            $val = (float)GetValue($lId);
            if ($patHigh !== '') {
                $hId = $this->identToVar($parent, $patHigh, $i);
                if ($hId !== 0) { $val = ($val + (float)GetValue($hId)) / 2.0; }
            }
            $sum[$off] += $val;
            $cnt[$off]++;
        }

        $out = [];
        for ($o = 0; $o <= LFC_MAX_OFFSET; $o++) {
            $out[$o] = ($cnt[$o] > 0) ? $sum[$o] / $cnt[$o] : null;
        }
        return $out;
    }

    /**
     * OpenWeatherData-Instanz für die Auto-Vorhersage. Wenn explizit gewählt
     * (LFC_OwmInstance) und gültig, diese; sonst die erste gefundene.
     * 0 = keine vorhanden.
     */
    private function owmInstance(?int $selected = null)
    {
        $sel = $selected ?? $this->ReadPropertyInteger('LFC_OwmInstance');
        if ($sel > 0 && IPS_InstanceExists($sel)
            && (IPS_GetInstance($sel)['ModuleInfo']['ModuleID'] ?? '') === LFC_OWM_GUID) {
            return $sel;
        }
        $ids = IPS_GetInstanceListByModuleID(LFC_OWM_GUID);
        return (is_array($ids) && count($ids) > 0) ? $ids[0] : 0;
    }

    /** EMS-Instanz für EMS_GetSpecialEvents. 0 = keine vorhanden. */
    private function emsInstance(): int
    {
        $ids = @IPS_GetInstanceListByModuleID(LFC_EMS_GUID);
        return (is_array($ids) && count($ids) > 0) ? (int)$ids[0] : 0;
    }

    /**
     * Saisonales Normal (Klimatologie) als Fallback ohne Vorhersage:
     * Mittel desselben Kalendertags ±7 Tage über alle verfügbaren
     * Vorjahre aus dem Temperatur-Archiv. Nutzt „die Daten vom letzten
     * Jahr", aber geglättet statt eines einzelnen verrauschten Tages.
     * Rückgabe null, wenn keine Temperatur-Historie konfiguriert ist.
     */
    private function climatologyTemp(int $ts)
    {
        $vid = $this->ReadPropertyInteger('VAR_TempHistory');
        if ($vid <= 0 || !IPS_VariableExists($vid)) { return null; }

        $yearsBack = max(1, (int)ceil($this->ReadPropertyInteger('LFC_LookbackDays') / 365));
        $yearsBack = min(5, $yearsBack);

        $sum = 0.0; $n = 0;
        for ($y = 1; $y <= $yearsBack; $y++) {
            for ($d = -7; $d <= 7; $d++) {
                $day = strtotime("-{$y} year {$d} day", $ts);
                $m   = $this->dailyMean($vid, $day);
                if ($m !== null) { $sum += $m; $n++; }
            }
        }
        return ($n > 0) ? $sum / $n : null;
    }

    /**
     * Löst eine Slot-Variable über ein Ident-Muster relativ zum
     * Eltern-Objekt auf. Muster mit %d/%02d wird per Index ersetzt.
     * Rückgabe 0, wenn nicht vorhanden.
     */
    private function identToVar(int $parent, string $pattern, int $index)
    {
        $ident = (strpos($pattern, '%') !== false) ? sprintf($pattern, $index) : $pattern;
        $id    = @IPS_GetObjectIDByIdent($ident, $parent);
        return ($id !== false && $id > 0 && IPS_VariableExists($id)) ? $id : 0;
    }

    private function forecastPresence()
    {
        $vid = $this->ReadPropertyInteger('VAR_PresenceFc');
        if ($vid <= 0) { $vid = $this->ReadPropertyInteger('VAR_Presence'); }
        if ($vid > 0 && IPS_VariableExists($vid)) {
            return $this->applyPresence((float)GetValue($vid));
        }
        return 1.0;
    }

    /** Invertiert das Anwesenheitssignal, falls die Variable Abwesenheit meldet. */
    private function applyPresence(float $pres): float
    {
        $pres = max(0.0, min(1.0, $pres));
        return $this->ReadPropertyBoolean('LFC_PresenceInvert') ? (1.0 - $pres) : $pres;
    }

    /**
     * Faktor zur Umrechnung einer Leistungsvariablen nach W.
     * 0=W, 1=kW, 2=automatisch je Variable (Profil-Suffix, sonst Größenordnung).
     */
    private function varPowerFactor(int $vid): float
    {
        $mode = $this->ReadPropertyInteger('LFC_PowerUnit');
        if ($mode === 0) { return 1.0; }
        if ($mode === 1) { return 1000.0; }

        if (isset($this->unitCache[$vid])) { return $this->unitCache[$vid]; }
        $f = $this->autoPowerFactor($vid);
        $this->unitCache[$vid] = $f;
        $this->log(LFC_LOG_VERBOSE, $this->t('Unit of variable %d: %s (automatic)', $vid, $f == 1000.0 ? 'kW' : 'W'));
        return $f;
    }

    /**
     * Automatische Einheiten-Erkennung: 1) Suffix des Variablenprofils
     * („W"/„kW") oder der Darstellung (Symcon 9.1), 2) Größenordnung der Tagesmaxima der
     * letzten 365 Tage (< 100 nur als kW plausibel), 3) Default W. Ein Jahr statt einer
     * Woche (Build 207): Eine W-Variable, die wochenlang unter 100 W bleibt, wurde sonst als kW gedeutet.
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
        foreach ($this->variableSuffixes($vid) as $rawSuffix) {
            $suffix = strtolower($rawSuffix);
            if ($suffix === 'kw') { return ['factor' => 1000.0, 'source' => 'profile', 'detail' => $rawSuffix]; }
            if ($suffix === 'w')  { return ['factor' => 1.0, 'source' => 'profile', 'detail' => $rawSuffix]; }
            if ($suffix === 'mw') { return ['factor' => 1000000.0, 'source' => 'profile', 'detail' => $rawSuffix]; }
        }

        $aid = $this->getArchiveID();
        if ($this->isLogged($aid, $vid)) {
            $rows = $this->aggregatedQuiet((int)$aid, (int)$vid, 1 /* täglich */, (int)strtotime('-365 days'), (int)$this->clampEnd(time()));
            if (is_array($rows) && count($rows) > 0) {
                // Die Tagesstufe dient nur zur Auswahl der fünf Tage mit dem größten Maximum (Build 210: Stufe 1 rechnet bei „ein Wert
                // je Minute“ verdichteten Variablen unzuverlässig); der Wert selbst kommt aus der 5-Minuten-Stufe, ohne sie aus Stufe 1.
                $max = 0.0;
                foreach ($this->topDays($rows, 'Max', 5) as $cand) {
                    $fine = $this->fineDay((int)$aid, (int)$vid, $cand[0]);
                    if ($fine === null) { $max = max($max, $cand[1]); continue; }
                    foreach ($fine as $r) { $max = max($max, (float)($r['Max'] ?? $r['Avg'] ?? 0)); }
                }
                if ($max > 0 && $max < 100) { return ['factor' => 1000.0, 'source' => 'magnitude', 'detail' => (string)round($max, 1)]; }
                if ($max >= 100) { return ['factor' => 1.0, 'source' => 'magnitude', 'detail' => (string)round($max)]; }
            }
        }
        return ['factor' => 1.0, 'source' => 'default', 'detail' => ''];
    }

    // ----------------------------------------------------------------
    //  Energiezähler als Quelle (Build 205)
    // ----------------------------------------------------------------
    //
    // Hausverbrauch, Abzugsliste und Geräte dürfen statt einer Leistung (W/kW) auch ein Energiezähler (Wh/kWh) sein, wenn die
    // Variable im Archiv mit dem Aggregationstyp „Zähler“ geführt wird. Das Archiv liefert dann in `Avg` den Verbrauch je Zeitraum
    // (Differenz, Überläufe und Zählerwechsel behandelt Symcon selbst) — nie roh Stand minus Stand bilden. Stundenraster: Stundenaggregat;
    // Viertel-/Halbstunde: die 5-Minuten-Stufe (eine 15-Minuten-Stufe gibt es nicht), ohne sie das Stundenaggregat gleichmäßig verteilt.

    /** Ist die Variable im Archiv als Zähler aggregiert (AC_GetAggregationType = 1)? Request-lokal gemerkt. */
    private function isCounterVar(int $vid): bool
    {
        if (isset($this->counterCache[$vid])) { return $this->counterCache[$vid]; }
        $c = false;
        $aid = $this->getArchiveID();
        if ($aid > 0 && $vid > 0 && function_exists('AC_GetAggregationType') && IPS_VariableExists($vid)) {
            $c = ((int)@AC_GetAggregationType($aid, $vid) === 1);
        }
        return $this->counterCache[$vid] = $c;
    }

    /**
     * Alle Suffixe der Variable, das des Profils zuerst, dann die der Darstellungen (Symcon 9.1: Darstellungen ohne Profil
     * tragen das Suffix im Feld SUFFIX; fehlende Schlüssel sind kein Fehler). Leere Suffixe entfallen.
     *
     * @return string[]
     */
    private function variableSuffixes(int $vid): array
    {
        $v = IPS_GetVariable($vid);
        $out = [];
        $prof = (($v['VariableCustomProfile'] ?? '') !== '') ? $v['VariableCustomProfile'] : ($v['VariableProfile'] ?? '');
        if ($prof !== '' && IPS_VariableProfileExists($prof)) { $out[] = trim((string)IPS_GetVariableProfile($prof)['Suffix']); }
        foreach (['VariableCustomPresentation', 'VariablePresentation'] as $key) {
            if (isset($v[$key]) && is_array($v[$key]) && isset($v[$key]['SUFFIX'])) { $out[] = trim((string)$v[$key]['SUFFIX']); }
        }
        return array_values(array_filter($out, function ($s) { return $s !== ''; }));
    }

    /** Erstes Suffix der Variable (z. B. „kWh“, „W“), '' ohne Profil und Darstellung. */
    private function varProfileSuffix(int $vid): string
    {
        $s = $this->variableSuffixes($vid);
        return count($s) > 0 ? $s[0] : '';
    }

    /** Sieht die Variable nach einem Energiezähler aus (Profil-Suffix Wh/kWh/MWh), unabhängig davon, wie sie archiviert ist? */
    private function looksLikeEnergyCounter(int $vid): bool
    {
        return in_array(strtolower($this->varProfileSuffix($vid)), ['wh', 'kwh', 'mwh'], true);
    }

    /**
     * Einheit eines Zählers: Faktor nach Wh. Feste Wahl (LFC_PowerUnit 0 = W → Wh, 1 = kW → kWh), sonst automatisch: Profil-Suffix
     * (Wh/kWh/MWh), sonst die Größenordnung des größten Tagesverbrauchs der letzten 365 Tage (unter 1000 nur als kWh plausibel), sonst kWh.
     *
     * @return array{factor:float, source:string, detail:string}
     */
    private function autoCounterUnit(int $vid): array
    {
        $raw = $this->varProfileSuffix($vid);
        $suffix = strtolower($raw);
        if ($suffix === 'kwh') { return ['factor' => 1000.0, 'source' => 'profile', 'detail' => $raw]; }
        if ($suffix === 'wh')  { return ['factor' => 1.0, 'source' => 'profile', 'detail' => $raw]; }
        if ($suffix === 'mwh') { return ['factor' => 1000000.0, 'source' => 'profile', 'detail' => $raw]; }
        $aid = $this->getArchiveID();
        if ($this->isLogged($aid, $vid)) {
            $rows = $this->aggregatedQuiet((int)$aid, (int)$vid, 1 /* täglich */, (int)strtotime('-365 days'), (int)$this->clampEnd(time()));
            if (is_array($rows) && count($rows) > 0) {
                $max = 0.0;
                foreach ($rows as $r) { $max = max($max, (float)$r['Avg']); }
                if ($max > 0 && $max < 1000) { return ['factor' => 1000.0, 'source' => 'magnitude', 'detail' => (string)round($max, 1)]; }
                if ($max >= 1000) { return ['factor' => 1.0, 'source' => 'magnitude', 'detail' => (string)round($max)]; }
            }
        }
        return ['factor' => 1000.0, 'source' => 'default', 'detail' => ''];
    }

    /** Faktor eines Zählers nach Wh (feste Einheit oder automatisch), je Variable gemerkt. */
    private function counterWhFactor(int $vid): float
    {
        $mode = $this->ReadPropertyInteger('LFC_PowerUnit');
        if ($mode === 0) { return 1.0; }
        if ($mode === 1) { return 1000.0; }
        $key = 'c' . $vid;
        if (isset($this->unitCache[$key])) { return $this->unitCache[$key]; }
        $f = $this->autoCounterUnit($vid)['factor'];
        $this->unitCache[$key] = $f;
        $this->log(LFC_LOG_VERBOSE, $this->t('Unit of variable %d: %s (energy counter, automatic)', $vid, $f == 1000.0 ? 'kWh' : ($f == 1000000.0 ? 'MWh' : 'Wh')));
        return $f;
    }

    /** Ø-Leistung (W) je Slot aus einem Energiezähler: Stunden- oder 5-Minuten-Aggregat, bei Viertel-/Halbstunde mit Rückfall auf Stunden. */
    private function counterDayProfile(int $aid, int $varID, int $start, int $end, int $slots)
    {
        $f = $this->counterWhFactor($varID);
        if ($this->slotMinutes() < 60) {
            $p = $this->counterSlotProfile($aid, $varID, $start, $end, $slots, $f, 5);
            if ($p !== null) { return $p; }
        }
        return $this->counterSlotProfile($aid, $varID, $start, $end, $slots, $f, 0);
    }

    /**
     * Slot-Profil (W) aus Verbrauchszeilen einer Aggregationsstufe (0 = Stunde, 5 = 5 Minuten): Energie je Zeile (Wh) auf die Slots
     * ihrer Wanduhrzeit verteilt, Ø-Leistung = Σ Wh · 3600 / Σ Sekunden. Die doppelte Stunde im Oktober fließt gemittelt in dieselben
     * Slots, die fehlende im März bleibt leer (finishProfile füllt vorwärts). null bei zu wenig Daten.
     */
    private function counterSlotProfile(int $aid, int $varID, int $start, int $end, int $slots, float $f, int $level)
    {
        $rows = $this->aggregatedQuiet($aid, $varID, $level, $start, $end);
        if (!is_array($rows) || count($rows) === 0) { return null; }
        $slotSec = 86400 / $slots;
        $defDur  = ($level === 5) ? 300 : 3600;
        $sumWh = array_fill(0, $slots, 0.0);
        $sumSec = array_fill(0, $slots, 0.0);
        foreach ($rows as $r) {
            $t = (int)$r['TimeStamp'];
            $dur = (int)($r['Duration'] ?? $defDur);
            if ($dur <= 0) { $dur = $defDur; }
            $wall = (int)date('G', $t) * 3600 + (int)date('i', $t) * 60 + (int)date('s', $t);
            $first = (int)floor($wall / $slotSec);
            $last  = (int)floor(min($wall + $dur - 1, 86399) / $slotSec);
            $n = max(1, $last - $first + 1);
            $wh = (float)($r['Avg'] ?? 0) * $f;
            for ($i = $first; $i <= $last && $i < $slots; $i++) {
                $sumWh[$i]  += $wh / $n;
                $sumSec[$i] += $dur / $n;
            }
        }
        $profile = array_fill(0, $slots, null);
        for ($i = 0; $i < $slots; $i++) {
            if ($sumSec[$i] > 0) { $profile[$i] = $sumWh[$i] * 3600.0 / $sumSec[$i]; }
        }
        return $this->finishProfile($profile, $slots);
    }

    // ----------------------------------------------------------------
    //  Temperaturabhängige Geräte — separate Regression (optional)
    // ----------------------------------------------------------------

    /**
     * Erwarteter Tagesverbrauch (kWh) ALLER temperaturabhängigen Geräte
     * (WP, Klima) für $offset Tage — Summe der Einzelprognosen.
     * Rückgabe null, wenn nichts konfiguriert ist oder kein Gerät genug
     * Daten für eine Regression hat.
     */
    private function wpForecast(int $offset)
    {
        $devices = $this->wpDevices();
        if (count($devices) === 0) { return null; }

        $total = 0.0; $any = false;
        foreach ($devices as $dev) {
            $kwh = $this->wpDeviceForecast($dev['var'], $dev['mode'], $offset);
            if ($kwh !== null) { $total += $kwh; $any = true; }
        }
        return $any ? $total : null;
    }

    /**
     * Geräteliste aus der Konfiguration. Fällt auf das Legacy-Einzelfeld
     * (vor 0.3) als Heiz-Gerät zurück, solange die Liste leer ist.
     */
    private function wpDevices(): array
    {
        $out  = [];
        $list = json_decode((string)$this->ReadPropertyString('WPDevices'), true);
        if (is_array($list)) {
            foreach ($list as $row) {
                $vid = isset($row['PowerVar']) ? (int)$row['PowerVar'] : 0;
                if ($vid > 0 && IPS_VariableExists($vid)) {
                    $out[] = ['var' => $vid, 'mode' => (int)($row['Mode'] ?? LFC_WP_HEAT)];
                }
            }
        }
        if (count($out) === 0) {
            $legacy = $this->ReadPropertyInteger('VAR_WP_Power');
            if ($legacy > 0 && IPS_VariableExists($legacy)) {
                $out[] = ['var' => $legacy, 'mode' => LFC_WP_HEAT];
            }
        }
        return $out;
    }

    /**
     * Tagesverbrauch (kWh) eines einzelnen Geräts für $offset Tage.
     * Modell je nach Betriebsart:
     *   Heizen  : kWh = a + b·Heizgrad
     *   Kühlen  : kWh = a + c·Kühlgrad
     *   beides  : kWh = a + b·Heizgrad + c·Kühlgrad  (V-Kurve)
     * Heizgrad = max(0, Heizgrenze − T), Kühlgrad = max(0, T − Kühlgrenze).
     * Rückgabe null bei zu wenig Daten oder singulärer Regression.
     */
    private function wpDeviceForecast(int $vid, int $mode, int $offset)
    {
        $pred = $this->wpRegression($vid, $mode, $this->forecastTemp(strtotime('today +' . $offset . ' days')));
        if ($pred === null) { return null; }
        return $pred * $this->wpLevel($vid, $mode);
    }

    /**
     * Reine Regressionsprognose (kWh/Tag, ohne Pegelfaktor) eines Geräts bei der Tagesmitteltemperatur $temp; null ohne Modell.
     * Gemeinsam für die Prognose und für die Zerlegung des Wetteranteils im Journal.
     */
    private function wpRegression(int $vid, int $mode, float $temp)
    {
        $model = $this->wpModel($vid, $mode);
        if ($model === null) { return null; }
        $hdd = max(0.0, $this->ReadPropertyFloat('LFC_HDD_Base') - $temp);
        $cdd = max(0.0, $temp - $this->ReadPropertyFloat('LFC_CDD_Base'));
        $row = $this->wpFeatureRow($mode, $hdd, $cdd);
        $pred = 0.0;
        foreach ($model['coef'] as $i => $b) { $pred += $b * $row[$i]; }
        return max(0.0, $pred);
    }

    /**
     * Pegel-Nachführung (Build 168): die Regression kennt nur die Außentemperatur. Verbraucht das Gerät in den letzten Tagen
     * deutlich mehr oder weniger, als sie erwartet (Kälteperiode, geänderte Einstellung, Warmwasser), folgt die Tagesmenge
     * dem mit wenigen Tagen Verzug. Faktor = Median von Ist/Regression der jüngsten Tage (höchstens LFC_WP_LEVEL_DAYS, nicht
     * älter als LFC_WP_LEVEL_WINDOW Tage, nur Tage mit mindestens 2 kWh erwartetem Verbrauch), begrenzt auf
     * LFC_WP_LEVEL_MIN … LFC_WP_LEVEL_MAX. Weniger als 2 brauchbare Tage oder Schalter aus: 1,0 (wie bisher).
     * Rückblick-Test auf Dietmars Privat-Archiv (21 Tage, kausal): Fehler der Tagesmenge 22 % → 15 %, Bias der letzten
     * 7 Tage −32 % → −9 %. Gilt für alle Vorhersagetage gleich (kein Abklingen mit dem Horizont).
     */
    private function wpLevel(int $vid, int $mode): float
    {
        $key = $vid . '|' . $mode;
        if (isset($this->wpLevelCache[$key])) { return $this->wpLevelCache[$key]['f']; }
        $this->wpLevelCache[$key] = ['f' => 1.0, 'n' => 0];
        if (!$this->ReadPropertyBoolean('LFC_WPLevel')) { return 1.0; }
        $model = $this->wpModel($vid, $mode);
        if ($model === null) { return 1.0; }

        $hBase  = $this->ReadPropertyFloat('LFC_HDD_Base');
        $cBase  = $this->ReadPropertyFloat('LFC_CDD_Base');
        $oldest = strtotime('today -' . LFC_WP_LEVEL_WINDOW . ' days');
        $ratios = [];
        foreach ($this->wpHistory($vid) as $row) {   // jüngster Tag zuerst
            if ($row['ts'] < $oldest) { break; }
            $feat = $this->wpFeatureRow($mode, max(0.0, $hBase - $row['t']), max(0.0, $row['t'] - $cBase));
            $pred = 0.0;
            foreach ($model['coef'] as $i => $b) { $pred += $b * $feat[$i]; }
            if ($pred < 2.0) { continue; }
            $ratios[] = $row['kwh'] / $pred;
            if (count($ratios) >= LFC_WP_LEVEL_DAYS) { break; }
        }
        if (count($ratios) < 2) { return 1.0; }
        sort($ratios);
        $n = count($ratios);
        $med = ($n % 2 === 1) ? $ratios[intdiv($n, 2)] : ($ratios[$n / 2 - 1] + $ratios[$n / 2]) / 2.0;
        $f = max(LFC_WP_LEVEL_MIN, min(LFC_WP_LEVEL_MAX, $med));
        $this->wpLevelCache[$key] = ['f' => $f, 'n' => $n];
        return $f;
    }

    /**
     * Tageshistorie eines Geräts über die Lookback-Tiefe: je Tag Tagesmitteltemperatur, Tages-kWh und Slot-Profil (W).
     * Je Request einmal pro Variable (Build 152) — vorher las jede Gerätevorhersage die ganze Tiefe neu aus dem Archiv,
     * fünfmal je Rebuild. Tage ohne Profil oder ohne Temperatur fehlen.
     */
    private function wpHistory(int $vid): array
    {
        if (isset($this->wpHistCache[$vid])) { return $this->wpHistCache[$vid]; }
        $lookback = $this->ReadPropertyInteger('LFC_LookbackDays');
        $tempVar  = $this->ReadPropertyInteger('VAR_TempHistory');
        $rows = [];
        for ($d = 1; $d <= $lookback; $d++) {
            $ts   = strtotime('today -' . $d . ' days');
            $prof = $this->dayProfile($vid, $ts);
            $temp = $this->dailyMean($tempVar, $ts);
            if ($prof === null || $temp === null) { continue; }
            $rows[] = ['ts' => $ts, 't' => $temp, 'kwh' => array_sum($prof) * $this->slotHours() / 1000.0, 'prof' => $prof];
        }
        return $this->wpHistCache[$vid] = $rows;
    }

    /**
     * Größter Tagesverbrauch (kWh) der Hauptverbrauchsvariable über die Lookback-Tiefe, aus einem einzigen täglichen
     * Archiv-Aggregat (Ø-Leistung x 24 h). null, wenn nicht ermittelbar.
     */
    private function maxDayKwh()
    {
        if ($this->maxDayKwhCache !== null) { return $this->maxDayKwhCache === false ? null : $this->maxDayKwhCache; }
        $this->maxDayKwhCache = false;
        $vid = $this->consumptionVar();
        $aid = $this->getArchiveID();
        if ($vid <= 0 || $aid === 0 || !$this->isLogged($aid, $vid)) { return null; }
        $start = strtotime('today -' . max(1, $this->ReadPropertyInteger('LFC_LookbackDays')) . ' days');
        $rows = $this->aggregatedQuiet((int)$aid, (int)$vid, 1 /* täglich */, (int)$start, (int)$this->clampEnd(time()));
        if (!is_array($rows) || count($rows) === 0) { return null; }
        $max = 0.0;
        if ($this->isCounterVar($vid)) {
            // Zähler: das Tagesaggregat ist schon der Verbrauch des Tages in Wh bzw. kWh
            $wh = $this->counterWhFactor($vid);
            foreach ($rows as $r) { $max = max($max, (float)$r['Avg'] * $wh / 1000.0); }
        } else {
            $f = $this->varPowerFactor($vid);
            // Tagesstufe nur zur Auswahl der acht Tage mit dem größten Ø; den Tagesverbrauch rechnet die 5-Minuten-Stufe (Build 210,
            // Stufe 1 war bei „ein Wert je Minute“ verdichteten Variablen bis 30 % zu hoch). Ohne sie bleibt der Wert der Tagesstufe.
            foreach ($this->topDays($rows, 'Avg', 8) as $cand) {
                $fine = $this->fineDay((int)$aid, (int)$vid, $cand[0]);
                if ($fine === null) { $max = max($max, $cand[1] * $f * 24.0 / 1000.0); continue; }
                $wh = 0.0;
                foreach ($fine as $r) { $d = (float)($r['Duration'] ?? 300); $wh += (float)($r['Avg'] ?? 0) * ($d > 0 ? $d : 300.0) / 3600.0; }
                $max = max($max, $wh * $f / 1000.0);
            }
        }
        if ($max <= 0) { return null; }
        $this->maxDayKwhCache = $max;
        return $max;
    }

    /**
     * Temperaturregression eines Geräts (Koeffizienten) plus Streuung der Tagesergebnisse: Verhältnis Ist/Regression
     * an Tagen mit mindestens 2 kWh erwartetem Verbrauch (Quantile r10/r50/r90, begrenzt auf 0,3…3). Daraus entsteht das
     * Unsicherheitsband des Geräteanteils. Rückgabe null bei zu wenig Daten oder singulärer Regression.
     */
    private function wpModel(int $vid, int $mode)
    {
        $key = $vid . '|' . $mode;
        if (array_key_exists($key, $this->wpModelCache)) { return $this->wpModelCache[$key]; }

        // Plausibilität (Build 156, Forum somm #119: Wärmepumpen-Anteil 748 kWh/Tag, weil die Geräte-Variable offenbar ein
        // Zählerstand in kWh war, der als Leistung in W gelesen wurde): liegt der typische Tagesverbrauch des Geräts über dem
        // Dreifachen des größten Tagesverbrauchs des ganzen Hauses, ist die Variable keine brauchbare Leistungsmessung.
        $cap = $this->maxDayKwh();
        if ($cap !== null && $cap > 0) {
            $kwhs = [];
            foreach ($this->wpHistory($vid) as $row) { $kwhs[] = $row['kwh']; }
            if (count($kwhs) >= 5) {
                sort($kwhs);
                $median = $kwhs[(int)floor(count($kwhs) / 2)];
                if ($median > 3.0 * $cap) {
                    $this->wpRejected[$vid] = ['median' => $median, 'cap' => 3.0 * $cap];
                    $this->log(LFC_LOG_BASIC, $this->t('Device #%d (“%s”) typically delivers %.0f kWh/day, more than three times the largest daily consumption (%.0f kWh): not in the forecast (meter reading instead of power? unit?)',
                        $vid, IPS_VariableExists($vid) ? IPS_GetName($vid) : '?', $median, $cap));
                    return $this->wpModelCache[$key] = null;
                }
            }
        }

        $hBase = $this->ReadPropertyFloat('LFC_HDD_Base');
        $cBase = $this->ReadPropertyFloat('LFC_CDD_Base');
        $X = []; $y = [];
        foreach ($this->wpHistory($vid) as $row) {
            $X[] = $this->wpFeatureRow($mode, max(0.0, $hBase - $row['t']), max(0.0, $row['t'] - $cBase));
            $y[] = $row['kwh'];
        }
        $need = ($mode === LFC_WP_BOTH) ? 20 : 10;
        $coef = (count($X) >= $need) ? $this->fitLeastSquares($X, $y) : null;
        if ($coef === null) { return $this->wpModelCache[$key] = null; }

        $ratios = [];
        foreach ($X as $i => $row) {
            $pred = 0.0;
            foreach ($coef as $j => $b) { $pred += $b * $row[$j]; }
            if ($pred >= 2.0) { $ratios[] = $y[$i] / $pred; }
        }
        sort($ratios);
        if (count($ratios) >= 15) {
            $r10 = $this->clampFactor($this->percentileOf($ratios, 0.10));
            $r50 = $this->clampFactor($this->percentileOf($ratios, 0.50));
            $r90 = $this->clampFactor($this->percentileOf($ratios, 0.90));
        } else { // zu wenig Tage für eine Streuung: vorsichtiges Standardband
            $r10 = 0.7; $r50 = 1.0; $r90 = 1.35;
        }
        return $this->wpModelCache[$key] = ['coef' => $coef, 'r10' => $r10, 'r50' => $r50, 'r90' => $r90, 'days' => count($X)];
    }

    /**
     * Typisches Tagesprofil eines Geräts bei einer Temperatur: Mittel der auf Summe 1 normierten Slot-Profile der
     * 7 Tage mit der ähnlichsten Tagesmitteltemperatur (nur Tage mit mindestens 0,2 kWh). Ohne solche Tage: gleichverteilt.
     */
    private function wpShape(int $vid, float $temp): array
    {
        $slots = $this->slots();
        $cands = [];
        foreach ($this->wpHistory($vid) as $row) {
            if ($row['kwh'] < 0.2) { continue; }
            $cands[] = ['d' => abs($row['t'] - $temp), 'prof' => $row['prof']];
        }
        if (count($cands) === 0) { return array_fill(0, $slots, 1.0 / $slots); }
        usort($cands, function ($a, $b) { return $a['d'] <=> $b['d']; });
        $use = array_slice($cands, 0, 7);
        $shape = array_fill(0, $slots, 0.0);
        foreach ($use as $c) {
            $sum = array_sum($c['prof']);
            if ($sum <= 0) { continue; }
            for ($i = 0; $i < $slots; $i++) { $shape[$i] += $c['prof'][$i] / $sum; }
        }
        $tot = array_sum($shape);
        if ($tot <= 0) { return array_fill(0, $slots, 1.0 / $slots); }
        foreach ($shape as $i => $v) { $shape[$i] = $v / $tot; }
        return $shape;
    }

    /**
     * Geräteanteil für $offset: Summe über alle Geräte aus Regression (Tages-kWh) × Tagesprofil, Band aus der
     * Streuung der Regression. Slots in W wie die Grundlast. Rückgabe null, wenn kein Gerät ein Modell hat
     * (zu wenig Archivdaten) — dann bleibt die Prognose bei der Grundlast und es steht eine Warnung im Status.
     * 'mean' = Erwartungswert der Regression, 'p50' = Median (Regression × r50).
     */
    private function wpForecastProfile(int $offset)
    {
        $slots    = $this->slots();
        $targetTs = strtotime('today +' . $offset . ' days');
        $temp     = $this->forecastTemp($targetTs);
        $out = ['kwh' => 0.0, 'p10' => array_fill(0, $slots, 0.0), 'p50' => array_fill(0, $slots, 0.0),
                'p90' => array_fill(0, $slots, 0.0), 'mean' => array_fill(0, $slots, 0.0)];
        $any = false;
        foreach ($this->wpDevices() as $dev) {
            $model = $this->wpModel($dev['var'], $dev['mode']);
            if ($model === null) { continue; }
            $kwh = $this->wpDeviceForecast($dev['var'], $dev['mode'], $offset);
            if ($kwh === null) { continue; }
            $shape = $this->wpShape($dev['var'], $temp);
            $wSum  = $kwh * 1000.0 / $this->slotHours(); // Summe der Slot-Leistungen (W), die genau diese Tages-kWh ergibt
            for ($i = 0; $i < $slots; $i++) {
                $m = $wSum * $shape[$i];
                $out['mean'][$i] += $m;
                $out['p50'][$i]  += $m * $model['r50'];
                $out['p10'][$i]  += $m * $model['r10'];
                $out['p90'][$i]  += $m * $model['r90'];
            }
            $out['kwh'] += $kwh;
            $any = true;
        }
        return $any ? $out : null;
    }

    /** Feature-Zeile (mit Achsenabschnitt 1.0) je nach Betriebsart. */
    private function wpFeatureRow(int $mode, float $hdd, float $cdd): array
    {
        switch ($mode) {
            case LFC_WP_COOL: return [1.0, $cdd];
            case LFC_WP_BOTH: return [1.0, $hdd, $cdd];
            case LFC_WP_HEAT:
            default:          return [1.0, $hdd];
        }
    }

    /**
     * Lineare Kleinste-Quadrate-Regression über die Normalgleichungen
     * (XᵀX)·b = Xᵀy, gelöst per Gauß-Elimination mit Teilpivotisierung.
     * $X = Zeilen aus Features (inkl. führender 1.0). Rückgabe null bei
     * singulärer Matrix (z.B. kein Kühlbedarf in der Historie).
     */
    private function fitLeastSquares(array $X, array $y)
    {
        $n = count($X);
        if ($n === 0) { return null; }
        $k = count($X[0]);

        // Normalgleichungen aufbauen: A = XᵀX (k×k), g = Xᵀy (k).
        $A = array_fill(0, $k, array_fill(0, $k, 0.0));
        $g = array_fill(0, $k, 0.0);
        for ($r = 0; $r < $n; $r++) {
            for ($i = 0; $i < $k; $i++) {
                $g[$i] += $X[$r][$i] * $y[$r];
                for ($j = 0; $j < $k; $j++) {
                    $A[$i][$j] += $X[$r][$i] * $X[$r][$j];
                }
            }
        }

        // Gauß-Elimination mit Teilpivotisierung.
        for ($col = 0; $col < $k; $col++) {
            $piv = $col;
            for ($r = $col + 1; $r < $k; $r++) {
                if (abs($A[$r][$col]) > abs($A[$piv][$col])) { $piv = $r; }
            }
            if (abs($A[$piv][$col]) < 1e-9) { return null; } // singulär
            if ($piv !== $col) {
                $tmp = $A[$piv]; $A[$piv] = $A[$col]; $A[$col] = $tmp;
                $tg = $g[$piv]; $g[$piv] = $g[$col]; $g[$col] = $tg;
            }
            for ($r = 0; $r < $k; $r++) {
                if ($r === $col) { continue; }
                $f = $A[$r][$col] / $A[$col][$col];
                for ($j = $col; $j < $k; $j++) { $A[$r][$j] -= $f * $A[$col][$j]; }
                $g[$r] -= $f * $g[$col];
            }
        }

        $b = array_fill(0, $k, 0.0);
        for ($i = 0; $i < $k; $i++) { $b[$i] = $g[$i] / $A[$i][$i]; }
        return $b;
    }

    // ----------------------------------------------------------------
    //  Hilfsfunktionen
    // ----------------------------------------------------------------

    /**
     * Gewichtetes Perzentil aus [['v'=>wert,'w'=>gewicht], …].
     */
    private function weightedPercentile(array $pairs, float $p)
    {
        if (count($pairs) === 0) { return 0.0; }
        usort($pairs, function ($x, $y) { return $x['v'] <=> $y['v']; });

        $total = 0.0;
        foreach ($pairs as $pp) { $total += $pp['w']; }
        if ($total <= 0) { return $pairs[0]['v']; }

        $cum = 0.0;
        $target = $p * $total;
        foreach ($pairs as $pp) {
            $cum += $pp['w'];
            if ($cum >= $target) { return $pp['v']; }
        }
        return end($pairs)['v'];
    }

    /** $generated=0 = Platzhalter ohne echte Daten; ein echt berechnetes Ergebnis "kein Nachbar" bekommt time(). */
    private function emptyForecast(int $ts, int $generated = 0)
    {
        $slots = $this->slots();
        $zeros = array_fill(0, $slots, 0.0);
        return [
            'contractVersion' => LFC_CONTRACT_FORECAST,
            'date'      => date('Y-m-d', $ts),
            'slots'     => $slots,
            'resolution'=> $this->slotMinutes() . 'min',
            'unit'      => 'W',
            'p10' => $zeros, 'p50' => $zeros, 'p90' => $zeros, 'mean' => $zeros,
            'kwh' => 0.0, 'neighbors' => 0,
            'generated' => $generated,
            'wpIncluded' => false,
        ];
    }

    private function log($level, $message)
    {
        $configLevel = $this->ReadPropertyInteger('LFC_Log_Level');
        if ($level > $configLevel) { return; }
        $prefix = ($level === LFC_LOG_VERBOSE) ? 'VERBOSE' : 'INFO';
        $this->SendDebug($prefix, $message, 0);
        if ($level <= LFC_LOG_BASIC) {
            // $this->LogMessage statt IPS_LogMessage (Store-Review 12.10.2026): ordnet den Eintrag der Instanz zu.
            $this->LogMessage((string)$message, KL_MESSAGE);
        }
    }
}
