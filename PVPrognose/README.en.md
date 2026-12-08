🇩🇪 [Deutsche Fassung](README.md)

# PV forecast (PVPrognose)

![Symcon](https://img.shields.io/badge/Symcon-PHPModul-blue)
![Module Version](https://img.shields.io/badge/Module_Version-0.31-blue)
![Symcon Version](https://img.shields.io/badge/Symcon_Version-9.0%2B-blue)
![License](https://img.shields.io/badge/License-PolyForm_Noncommercial_1.0.0-lightgrey)
[![Check Style](https://github.com/DG65/NRGPrognose/actions/workflows/check-style.yml/badge.svg)](https://github.com/DG65/NRGPrognose/actions/workflows/check-style.yml)
[![PayPal](https://img.shields.io/badge/PayPal-Me-blue?logo=paypal)](https://paypal.me/DietmarGureth)

**Physics-based PV generation forecast** for 1–5 days, per generator (roof area / MPP tracker), using a
weather/solar API. Delivers JSON profiles for direct use by an EMS. Prefix: `PVF`.

## How it works

For each generator, the expected power is calculated from **tilt**, **azimuth** and **kWp** using the
irradiance data of an API; all generators are summed to the total PV output.

**Azimuth convention:** 0° = south, −90° = east, +90° = west, ±180° = north. Other programs count differently (Home Assistant “Open-Meteo Solar Forecast” like the compass with 180° = south, Solcast counter-clockwise from north with west = +90°). Under the generator list, the button “Azimuth from another program: convert” converts such values; a status line shows the orientation and warns if the generators point north. The button “Check plant with PVGIS” compares the saved generators with PVGIS (European Commission): expected yearly yield, best orientation at the location and, if the power is archived, the measured yield of the last 365 days. **Privacy:** location, power, tilt and azimuth are only sent to `re.jrc.ec.europa.eu` when you press the button; there is no background call, and nothing is changed. If the DC power of the generators is clearly higher than the inverters’ AC power (for example 2.1 MWp on 1.8 MW), enter the **AC power of the plant** under the generator list: the forecast then stays at or below it, and days at the limit are left out of the self-calibration. Default 0 = no limit.
**Tilt:** 0° = flat, 90° = vertical (a typical pitched roof is 30–45°).

## Data sources

| Source | Properties |
|---|---|
| **Open-Meteo** (default) | Free, no API key. Power = kWp × irradiance/1000 × performance ratio with temperature derating. |
| **Forecast.Solar** | Returns the power directly; the free tier is rate-limited (do not call too often). |
| **Solcast** | API key + resource ID per generator; the only source that delivers a real **P10/P90 band**. The key is stored safely after saving (not visible in the form, not in exports). |

With Open-Meteo/Forecast.Solar, P10 = P50 = P90 (a single line without a band).

## Requirements

- Symcon **9.0** or later
- Per generator: tilt, azimuth, kWp
- For self-calibration and the forecast accuracy: an **archived power variable** per generator
  (`PowerVar`, unit W/kW detected automatically)

## Setup

| Area | Meaning |
|---|---|
| **Generators** | One row per roof area / MPP tracker (name, tilt, azimuth, kWp, optionally PowerVar/factor/Solcast ID). If your inverter reports the generation as **negative** (often with a small positive standby draw at night), switch on “Invert sign” in that column: the power is then read as yield, and a positive value counts as 0. The status line “Sign” under “Self-calibration” checks the values of the last 7 days. |
| **Source** | Open-Meteo / Forecast.Solar / Solcast. |
| **Self-calibration** (Open-Meteo) | Compares measured with modelled generation and learns a correction factor – this accounts for shading, soiling and the real module output. **Can be switched on or off per generator** (“Calibrate” column): switch it off for curtailed generators (DC MPPT with a current/voltage limit, curtailment when the battery is full) so that the forecast shows the **potential** instead of the artificially throttled measurement. |
| **Resolution** | 60 / 30 / 15 minutes – ideally the same as the load forecast. |

## Status variables

| Ident | Description |
|---|---|
| `PVF_Today` / `PVF_Tomorrow` / `PVF_DayAfter` | Forecast profile as JSON (`p10/p50/p90/mean` in W per slot, `kwh`, `slots`, `resolution`) |
| `PVF_kWhToday` / `…Tomorrow` / `…DayAfter` | Daily generation of the forecast (kWh) |
| `PVF_ErrorMAPE` | Mean absolute error of the last days (%) |
| `PVF_Accuracy` | Forecast accuracy as text: number of days, bias, \|Ø error\| |
| `PVF_Status` / `PVF_LastUpdate` | Status and time of the last calculation |

## Uncertainty band from real forecast errors (optional)

**Open-Meteo and Forecast.Solar deliver only a single line** (`p10 = p50 = p90`) — so no uncertainty band
at all. The **measured deviations** of the last days (stored snapshot against actual) make it possible to
form a real band for the first time; P90 then means “in 90 % of cases the real value was below this”.

| Mode | Effect |
|---|---|
| **Band of the data source** (default) | as before (with Open-Meteo/Forecast.Solar: no band) |
| **Band only** | P10/P90 from real errors; forecast value (P50) and kWh stay unchanged |
| **Band + level correction** | additionally corrects a systematic error (bias) |

Night and twilight slots are hidden here (the forecast there is ≈ 0 and the ratio of actual to planned is
meaningless). It only takes effect from **3 evaluable days** and needs the `PowerVar` of each generator;
until then the default stays active. **Solcast** already has a native band. The effective factors are shown
in the variable *Forecast accuracy*.

## Forecast accuracy (planned vs. actual)

Compares the earlier day-ahead forecast of past days (snapshots) with the measured generation (sum of the
`PowerVar`). **Bias** + means overestimated (e.g. shading → enable calibration), **\|Ø error\|** is the mean
absolute value.

**Special effects are excluded** (NRG-Stack, as soon as an EMS with `EMS_GetSpecialEvents` is installed):
days with an external control intervention (§14a dimming, Tibber balancing energy, direct marketing, EMS
protective shutdown, negative exchange price) enter neither bias/\|Ø error\| nor the residual quantiles nor
the self-calibration — otherwise a curtailed measurement would be learned as “model too high”. What counts is
what an event distorts (field `affects` in EMS contract 1.1): it counts if it affects the PV generation; events
that only affect the load (Grid Rewards, boost) are left out. Without an EMS (or without this function) the
behaviour stays unchanged.

## Snow from the weather forecast (since build 206)

The setting “Snow from the weather forecast” (general settings) estimates for today and the following days whether
snow lies on the modules. It uses new snow, snow depth on the ground, temperature and irradiance per orientation
from Open-Meteo (your coordinates, one additional call per orientation and recalculation), even if the forecast
itself comes from Forecast.Solar or Solcast.

| Choice | Effect |
|---|---|
| Off | no call, no field, warning variables “unknown” |
| **Warning only** (default) | no forecast value changes |
| Warning and reduce the yield | `PVF_GetForecast`, `PVF_GetEnergyWindow` and the kWh variables are reduced |

**Model** (NREL, Marion et al. 2013; defaults as in pvlib `snow.coverage_nrel`): more than 1 cm of new snow in one
hour covers the module row. Snow can only slide if air temperature > irradiance / (−80); then 0.197 × sin(tilt) of
the row height slides off per hour. Less than 1 cm of snow on the ground: free. Own addition: from 1 cm of new snow
within 24 hours at least “possible”. “Likely” means at least half of the day's yield is affected; “possible” from 5 %.

**Result:** variables `PVF_SnowToday` / `PVF_SnowTomorrow` (−1 unknown, 0 none, 1 possible, 2 likely) and in
`PVF_GetForecast` the field `snow` (`risk`, `lossFraction` 0…1, `snowfallCm` from noon of the previous day to the end
of the day, `applied`, when reduced `kwhWithoutSnow`, `basis` `model`/`observation`, the latter only with a calibrated camera report). The field is missing without
data, with data older than 24 hours, or data belonging to another location or other generators.

**Learning:** days with at least half of the yield calculated as lost are left out of self-calibration, forecast
accuracy and the time-of-day profile. If too few days remain for that reason, the last calibration factor stays valid
for up to 60 days. Stored day-ahead forecasts remain the pure model forecast.

**Limits:** the model comes from measurements in Colorado and Wisconsin and is not yet verified on our plants. The
snowfall forecast itself is uncertain, especially near 0 °C. Hoar frost, drifts and snow piling up at the lower edge
are not covered. Partial coverage is deducted linearly; because of the string wiring the real loss is often higher.
For decisions that cost money, also check the measured power on the day itself.

## Snow on the modules (FrigateHub)

> ⚠️ **Not yet verified on real snow.** FrigateHub delivers the report from 0.37.0 (currently beta). The detection
> measures the share of white in the zone; its thresholds were set on artificial images only. It therefore reports
> itself as not calibrated (`calibrated` = false) and does **not** change the snow warning from the weather forecast.
>
> Setup: draw a zone around the modules in Frigate and select it in the FrigateHub camera instance under the section
> for snow on PV modules. At night and at dusk there is no report.

If the module **FrigateHub** (observation area of the type “PV modules”, observation `snow_pv`) reports the
modules as covered, the forecast for **today** can take that into account. The switch “Take snow on the modules
into account” (general settings) is **off by default**: no forecast value ever changes without your consent.
When switched on, with “covered” and a certainty of at least 70 %, all slots **from now on** are set to 0 until
FrigateHub reports the modules free again; past slots stay. “Partly covered” has no fixed factor and changes
nothing. This switch does **not change later days**. Only a **calibrated** observation “free” or “covered” sets the
starting state of the estimate from the weather forecast (above). Observations whose last check is
more than 2 hours old (or whose `validUntil` has passed) count as unknown. Without FrigateHub everything stays as
before.

The correction is applied when **reading**: the stored state (`PVF_Today`, snapshots) remains the pure model
forecast, so forecast accuracy, residuals and self-calibration never learn from a snow correction. Anyone reading
`PVF_Today` directly therefore does not see the correction; `PVF_GetForecast($id, 0)` and
`PVF_GetEnergyWindow()` include it.

**When learning**, only the estimate from the weather forecast detects snow days (the EMS does not report a special
effect for them). With it switched off, snow days enter the self-calibration: if snow lies on more than half of the
calibration days, the factor can drop to as low as 0.4.

## Public functions

```php
// Get the forecast of one day: $offset 0=today, 1=tomorrow, 2=day after tomorrow, 3/4=day 4/5
$fc = PVF_GetForecast(int $InstanceID, int $offset);

// Stored forecast (planned) of a past day ('Y-m-d')
$snap = PVF_GetSnapshot(int $InstanceID, string $date); // [] if there is no snapshot

// Immediate recalculation / reload of the forecast
PVF_Rebuild(int $InstanceID);

// Total module area (m²) over all generators = Σ count × area per module
// (e.g. for the InverterHub module). Also available as status variable PVF_ModuleArea.
$m2 = PVF_GetModuleArea(int $InstanceID);

// Module area per generator: list [{name, modules, areaPerModule, area}]
$perGen = PVF_GetModuleAreas(int $InstanceID);

// Expected PV generation (kWh) in any time window — symmetric to LFC_GetEnergyWindow,
// self-contained (no coupling to LFC). Covers up to 5 days; 'coverage' (0..1) shows
// which share is actually covered by a real model (0 on an API/network error or
// missing generators).
$w = PVF_GetEnergyWindow(int $InstanceID, int $fromTs, int $toTs);
// => ['contractVersion'=>'1.0', 'from'=>.., 'to'=>.., 'kwh'=>.., 'coverage'=>..]
```

## Module metadata (for InverterHub)

For each generator you can enter the **number of modules** as well as the **module length** and **module
width (mm)**. The area per module is calculated from them (length × width). This information does **not**
enter the yield forecast; it is summed to the **total area** (count × length × width) and provided as status
variable `PVF_ModuleArea` and through `PVF_GetModuleArea()`. The area **per generator** is returned by
`PVF_GetModuleAreas()` as a list (`name`, `modules`, `lengthMM`, `widthMM`, `areaPerModule`, `area`) – meant
to be taken over by the **InverterHub** module.

## License and commercial limit

The module is free for private and non-commercial use (PolyForm Noncommercial 1.0.0). A plant counts as **commercial** with **more than 30 kWp PV power** (sum of the generator rows) **or more than 30 kW inverter power** (field “inverter power (AC) of the plant”). Exactly 30 counts as private; battery, wallboxes and consumption do not count.

- **As soon as the limit is exceeded** a license notice appears at the top of the form; everything keeps running.
- **After a 30-day trial** the forecast pauses: all calls (`PVF_GetForecast`, `PVF_GetSnapshot`, `PVF_GetIntradaySnapshot`, `PVF_GetEnergyWindow`) return empty data with `licensed = false`, and the variables show 0. The instance stays usable and can be reconfigured at any time; a valid key lifts the pause immediately.
- **The date the limit was first exceeded** is stored once and never reset. Reinstalling a single module does not restart the trial either, because the NRG-Stack modules compare the date with each other (`PVF_GetLicenseSince`).
- **The license key** is valid for the whole NRG-Stack. Enter it once in any module under “About this module”; the other modules only read it there. The check runs offline (signature), no data is sent.
- To buy a license or for questions: see “About this module” in the form.

## Setup assistant (Symcon 9.1 or newer)

Under “PV generators” in the form, the button “Setup assistant: add generators” opens an assistant with several pages:

1. **Location:** on a **map** (the marker is preset to the location of your Symcon installation; move it to the roof of the system). The same map is available in the form under “Forecast source” as the button “Choose the location on the map”.
2. **Generator:** name, **number of modules and power of one module in Wp** (from the data sheet or label; the assistant calculates the kWp of the generator itself, there is no module database), tilt and direction. Module length and width are optional (data sheet, only for the module area). Enter the direction the way your program counts it (like this module, compass as in Home Assistant, or Solcast); the assistant converts it. Optionally select the archived power variable of the inverter. A variable that is already entered for another generator or is not archived is rejected.
3. **Another generator?** Then page 2 starts again. “Back” removes the generator entered last.
4. **inverter power (AC)** (optional).
5. **Summary** with the converted direction and a warning for a north orientation.

With “OK” the generators are **appended to the saved list and saved at once** (nothing is removed); location and inverter power are saved as well. The module first backs up the previous list; the button “Restore last generator list” (shown as soon as a backup exists) brings it back. If the list would not grow, the assistant changes nothing. Afterwards **close the configuration form without saving and open it again**, otherwise it shows the old state; then “Check plant with PVGIS” checks the result. If you cancel, everything stays unchanged.

## Register lookup in the setup assistant

The setup assistant (from Symcon 9.1) has an optional page **“Register”** after the location. It looks up your plant in a **public register** and prefills the following pages. You choose the **country** (proposed from the location). In **Germany** the **MaStR number of the unit** (SEE followed by 12 digits, from your registration in the Marktstammdatenregister) is enough: it finds exactly your plant, without you having to know postcode or power. Without the number the **commissioning** with the postcode is also enough, even without the power: the exact day (DD.MM.YYYY), only the month (MM.YYYY) or only the year (YYYY), from your documents or the letter of the grid operator. The day usually makes the plant unique, with month or year a few plants remain to choose from. The power may be approximate: without a match the assistant widens the search step by step (±2 %, ±10 %, ±25 %). Otherwise you enter the power of the plant in kWp (the postcode is optional and otherwise determined from the location) and, if you like, the number of modules and the year of commissioning. In **Switzerland** you need not enter anything: the plants near the location are listed (with power and year the list gets shorter). If you leave all fields empty in Germany or choose “No lookup”, the page is skipped.

| | Germany | Switzerland |
|---|---|---|
| Register | Marktstammdatenregister of the Bundesnetzagentur | Electricity production plants of the Federal Office of Energy (BFE) |
| Input | MaStR number of the unit, or power (postcode optional, otherwise from the location); optionally number of modules and year | nothing needed (the location comes from the first page); optionally power and year |
| Sent | MaStR number, or postcode and power, to `marktstammdatenregister.de`; without an entered postcode additionally the coordinates of the location to the geocoding service `photon.komoot.io` (OpenStreetMap data) | coordinates of the location (and power, if entered) to `api3.geo.admin.ch` |
| Provides | power, number of modules, net nominal power (inverter), commissioning, **class** of direction and tilt; storages of the same operator | power, commissioning, tilt and direction **per roof area** as exact values; no number of modules, no storages |
| Privacy | private plants anonymized (no address, no name) | the address is in the register but is not taken over |

- **Sent** only on “Next” with filled fields; the page says beforehand what is sent. Nothing is logged.
- **Prefill:** the assistant proposes number of modules, power of one module (kWp divided by number of modules), tilt and direction (Germany: middle of the class; Switzerland: first roof area) and the inverter power (net nominal power). **Please check everything on your roof and on the data sheet.** If a plant in Switzerland has several roof areas, add one generator for each.
- **Coordinates:** the register names coordinates only for non-anonymized units, that is companies and larger plants. If a result with coordinates is at most 300 m from the location, the assistant shows only that one and names the distance. Private plants have no public coordinates in the register.
- **Why in Germany the power or the number is needed:** private plants are anonymized in the register (no address, no coordinates); the postcode alone narrows down to about 1900 plants. One known property (approximate power) or the number of the unit makes the plant unique.
- **Other countries (for example Austria):** there is no comparable public register of single plants; the assistant works by hand. PVGIS and Open-Meteo still cover these countries.
- **Outage:** the registers have no official interface for this purpose; the assistant uses the interfaces of their web pages. They can change or be unavailable. Then a note appears on the generator page and you enter the values by hand as before.
- **Several locations:** every instance has its own assistant and its own lookup. Two plants at two locations are two instances.

### Comparison in the form

If you took over a register plant in the assistant, a line under the inverter power compares your generators with the register entry: the sum of kWp, the number of modules (if entered everywhere) and, in Germany, direction and tilt (the register only knows classes there, hence generous limits). ✅ means “matches”, ℹ️ names the differences. It is **only a hint**: the register can be outdated or wrong, and an enlarged or changed plant is a good reason for a difference. Nothing is blocked, nothing has to be ticked off. Without taken-over register data the line is hidden.

### Register data for other modules: `PVF_GetRegisterInfo($id)`

After “OK” in the assistant the module remembers the register data of the chosen plant (not the register numbers, not the address, not the postcode). Other modules read them with `PVF_GetRegisterInfo($id)` (read-only, contract `PVF_CONTRACT_REGISTER` 1.0):

`{contractVersion, available, source ('mastr'|'bfe'), country ('DE'|'CH'), fetched, kwp, commissioning ('Y-m-d' or ''), feedIn ('full'|'surplus'|''), year, modules, netKw, azimuthClass, azimuth, tiltClass, tilt, areas, storage [{kwh, kw, year, sameLocation}]}`

Without a taken-over entry `available` is false and the fields are empty. `0`/`null` means “unknown”. **`feedIn`** (Germany only) is `full` for full feed-in, `surplus` for partial feed-in with self-consumption, otherwise empty; it is delivered **only for plants commissioned in 2012 or later**, because for older plants the register usually holds the legacy default “full feed-in” (sample: before 2009 for 64 of 66 plants, from 2012 for 9 of 67). The data come from the register, not from the plant: they can be missing, outdated or rounded; in Germany direction and tilt are only classes. A storage counts as “at the same location” (`sameLocation`) if the register assigns it to the same location; otherwise it only belongs to the same operator.

## Back-test (“model against measurement”)

The button “Back-test: model against measurement” under the generator list recalculates the **last 30 days** with the historical weather of Open-Meteo using your saved generators and compares the result with the **archived power**. It compares per power variable: a variable that is entered for several rows measures their sum and is compared with the sum of the rows. The report gives per group the days, model and measurement in kWh, the ratio measurement/model, the median of the days and the deviation in percent (✅ up to 10 %, ℹ️ up to 30 %, ⚠️ above), for 10 to 30 % a value for the column “Correction”, and the total with the share of the plant (kWp) that has a measurement. Days with curtailed generation (special effect) and days at the inverter limit are left out. At most 12 generator rows are compared because every row needs a weather request.

It runs **only when you press the button**; location, tilt and azimuth are sent to Open-Meteo (open-meteo.com). It changes nothing and learns nothing. The model uses the irradiance calculated by Open-Meteo, not your sensors; single days can deviate, the sum is what counts. Large deviations (⚠️) usually come from the orientation (azimuth: 0° = south), the kWp value, the unit of the measured variable (W or kW) or a measurement that also covers other generators.

**Input limits:** a generator row accepts up to 20000 kWp and 100000 modules.

## Estimate the orientation from the measurement

If tilt and azimuth are wrong (another program counts the azimuth differently, the register only says “south, 5 to 20 degrees”, or you simply do not know the orientation), the forecast is wrong, especially in winter with a low sun. The button **“Estimate orientation from measurement”** under the generator list looks for each **power variable** for the tilt (0 to 60°) and the azimuth (−120° to +120°) with which the weather of the **last 90 days** (global, direct and diffuse irradiance per hour from Open-Meteo) best explains the measured **hourly power**.

- **Independent of kWp, performance ratio and correction:** a free scale is fitted per candidate, so a wrongly entered power does not distort the orientation.
- **Honest about the uncertainty:** besides the best orientation the output names the range that fits practically equally well (at most 2 % above the best error). If the tilt range is wide (few or dark days, winter), take over the azimuth rather than the tilt.
- **Check:** if the entered orientation does not fit, the button calculates both, the entered and the best, with the irradiance on the tilted plane that the forecast really uses, and only reports “✅ Confirmed” if the best one matches the measured days better.
- **Not counted:** days with curtailed generation (special effect, EMS), hours at the inverter limit (with the AC power of the plant entered; without it the button recognizes a plateau of the measurement) and nights.
- **Shared measurement:** if several rows share one power variable, the button only evaluates them if all have the same orientation (then as one row); with different orientations the orientation cannot be determined per row.
- At least 5 days with together at least 40 usable hours are needed; at most four measurements per call.

The button runs **only when you press it**; the location and, for the check, tilt and azimuth are sent to Open-Meteo. It **changes nothing and learns nothing**: you enter the result in the generator list yourself. The irradiance is projected onto the plane with a simple model (direct part, evenly distributed diffuse irradiance, ground reflection 0.2); shading, soiling and snow can shift the result.

## Languages

The module is bilingual (German/English): form, status messages, notices and the names of newly created
variables follow the Symcon language. The source texts are English, the German version is in `locale.json`.
Variables that already exist keep their names.

Part of the **[EnergiePrognose suite](https://github.com/DG65/NRGPrognose)** – together with *Lastprognose*
(load forecast) and the forecast tile in the NRG dashboard.

> **Part of the NRG-Stack** — the energy module family by DG65 (measure · know · decide · control · show). The [manifest](https://github.com/DG65/NRGEMS/blob/main/SUITE.md) lists which module versions have been tested together.
