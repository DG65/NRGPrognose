<?php

/**
 * Schnee auf den Modulen aus Wetterdaten: reine Rechnung ohne Symcon-Bezug.
 *
 * Grundlage ist das Schneemodell des NREL (Marion u. a. 2013, Solar Energy 97; Ryberg/Freeman 2017,
 * NREL/TP-6A20-68705), Vorgaben wie in pvlib `snow.coverage_nrel`:
 *  - mehr als 1 cm Neuschnee in einer Stunde: Modulreihe ganz bedeckt, in dieser Stunde rutscht nichts ab;
 *  - Abrutschen nur, wenn Lufttemperatur > Einstrahlung in Modulebene / (−80);
 *  - dann je Stunde 0,197 × sin(Neigung) der Reihenhöhe;
 *  - weniger als 1 cm Schnee am Boden: Module frei.
 * Eigene Ergänzung (nicht Teil des Modells): ab 1 cm Neuschnee in 24 Stunden mindestens „möglich“, weil langer
 * leichter Schneefall die Stundenschwelle nie erreicht.
 *
 * Eine Stunde ist ein Feld ['t' => Beginn (Unix), 'date' => 'Y-m-d', 'hour' => 0..23, 'snow' => cm in dieser Stunde,
 * 'depth' => m am Boden am Ende der Stunde oder null, 'temp' => °C, 'gti' => [W/m² je Ausrichtung]].
 * Eine Ausrichtung ist ['tilt' => Grad, 'kwp' => Gewicht].
 */
final class PVFSnowModel
{
    const HOURLY_COVER_CM   = 1.0;    // Neuschnee je Stunde, ab dem die Reihe bedeckt ist (strikt größer)
    const SLIDE_COEFFICIENT = 0.197;  // Anteil der Reihenhöhe je Stunde bei senkrechter Fläche
    const CAN_SLIDE_W_PER_C = -80.0;
    const FREE_DEPTH_M      = 0.01;
    const DAY_NEW_SNOW_CM   = 1.0;    // eigene Ergänzung: Neuschnee in 24 h für „möglich“
    const LIKELY_FRACTION   = 0.5;
    const POSSIBLE_FRACTION = 0.05;

    /**
     * Bedeckung je Stunde und Ausrichtung (Anteil 0..1 am ENDE der Stunde).
     * $anchor (optional) = ['t' => Zeitpunkt der Beobachtung, 'cover' => 0.0|1.0]: Ab der Stunde, die den Zeitpunkt
     * enthält, rechnet das Modell vom beobachteten Zustand weiter.
     */
    public static function coverage(array $hours, array $orients, ?array $anchor = null): array
    {
        $cover = array_fill(0, count($orients), 0.0);
        $out = [];
        foreach ($hours as $i => $h) {
            $anchored = $anchor !== null && $anchor['t'] >= $h['t'] && $anchor['t'] < $h['t'] + 3600;
            foreach ($orients as $o => $orient) {
                $c = $cover[$o];
                if ((float)$h['snow'] > self::HOURLY_COVER_CM) {
                    $c = 1.0;
                } elseif ($c > 0.0) {
                    if ($h['depth'] !== null && (float)$h['depth'] < self::FREE_DEPTH_M && (float)$h['snow'] <= 0.0) {
                        $c = 0.0;
                    } elseif ((float)$h['temp'] > (float)($h['gti'][$o] ?? 0.0) / self::CAN_SLIDE_W_PER_C) {
                        $c = max(0.0, $c - self::SLIDE_COEFFICIENT * sin(deg2rad(max(0.0, min(90.0, (float)$orient['tilt'])))));
                    }
                }
                if ($anchored) { $c = (float)$anchor['cover']; }
                $cover[$o] = $c;
            }
            $out[$i] = $cover;
        }
        return $out;
    }

    /**
     * Auswertung je Kalendertag: ['Y-m-d' => ['lossFraction' => 0..1 (ertragsgewichtet), 'snowfallCm' => Neuschnee
     * von Vortag 12 Uhr bis Tagesende, 'risk' => 0|1|2, 'hourLoss' => [Stunde => Verlustanteil]]].
     */
    public static function days(array $hours, array $orients, ?array $anchor = null): array
    {
        $cover = self::coverage($hours, $orients, $anchor);
        $kwpSum = 0.0;
        foreach ($orients as $or) { $kwpSum += max(0.0, (float)$or['kwp']); }
        $n = count($orients);

        $days = [];
        $window = [];   // [t, cm] der letzten 24 Stunden
        foreach ($hours as $i => $h) {
            $date = $h['date'];
            if (!isset($days[$date])) {
                $days[$date] = ['w' => 0.0, 'lw' => 0.0, 'plain' => 0.0, 'plainN' => 0, 'newSnow' => false, 'hourLoss' => []];
            }
            $window[] = [$h['t'], max(0.0, (float)$h['snow'])];
            while ($window && $window[0][0] <= $h['t'] - 86400) { array_shift($window); }

            $num = 0.0; $den = 0.0; $plain = 0.0;
            foreach ($orients as $o => $orient) {
                $kwp = $kwpSum > 0.0 ? max(0.0, (float)$orient['kwp']) : 1.0;
                $p = $kwp * max(0.0, (float)($h['gti'][$o] ?? 0.0));
                $num += $p * $cover[$i][$o]; $den += $p;
                $plain += $cover[$i][$o] * ($kwpSum > 0.0 ? $kwp / $kwpSum : 1.0 / max(1, $n));
            }
            $loss = $den > 0.0 ? $num / $den : $plain;
            $days[$date]['hourLoss'][(int)$h['hour']] = $loss;
            $days[$date]['w'] += $den; $days[$date]['lw'] += $num;
            $days[$date]['plain'] += $plain; $days[$date]['plainN']++;
            if ($den > 0.0 && array_sum(array_column($window, 1)) >= self::DAY_NEW_SNOW_CM) { $days[$date]['newSnow'] = true; }
        }

        $out = [];
        foreach ($days as $date => $d) {
            $loss = $d['w'] > 0.0 ? $d['lw'] / $d['w'] : ($d['plainN'] > 0 ? $d['plain'] / $d['plainN'] : 0.0);
            $from = strtotime($date . ' 00:00:00') - 12 * 3600;
            $to   = strtotime($date . ' 00:00:00 +1 day');
            $cm = 0.0;
            foreach ($hours as $h) {
                if ($h['t'] >= $from && $h['t'] < $to) { $cm += max(0.0, (float)$h['snow']); }
            }
            $risk = 0;
            if ($loss >= self::LIKELY_FRACTION) { $risk = 2; }
            elseif ($loss >= self::POSSIBLE_FRACTION || $d['newSnow']) { $risk = 1; }
            $out[$date] = ['lossFraction' => $loss, 'snowfallCm' => $cm, 'risk' => $risk, 'hourLoss' => $d['hourLoss']];
        }
        return $out;
    }
}
