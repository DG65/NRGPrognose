<?php

declare(strict_types=1);

/**
 * NRG-Stack Lizenzprüfung (gemeinsame Datei, in jedem Modul identisch unter libs/NRGLicense.php).
 *
 * Gewerbegrenze: PV > 30 kWp ODER Wechselrichter > 30 kW. Genau 30,0 gilt als privat.
 * Ablauf: Hinweis sofort, 30 Tage Probezeit, danach "paused" (Kernfunktion pausiert nur in
 * PV-Prognose, Lastprognose, EMS-Planung; alle anderen Module zeigen nur den Hinweis).
 *
 * Schlüssel: "NRG1." . base64url(payload-JSON) . "." . base64url(Ed25519-Signatur über payload-JSON)
 * Payload: {"lic":"Name","major":1,"updatesUntil":"2027-12-31","issued":"2026-11-29","id":"…","sym":"…"}
 *   sym          = optional, bindet an die Symcon-Lizenz (sha256 des Lizenznehmers, gekürzt)
 *   major        = dauerhaft lizenziert für alle Releases bis einschließlich dieser Hauptversion
 *   updatesUntil = Subskription: zusätzlich jedes Release mit Datum <= diesem Tag (optional)
 *   exp          = Testschlüssel (ab 1.3.0): gültig bis einschließlich diesem Tag (UTC), unabhängig von major.
 *                  Testschlüssel tragen major -1 und kein updatesUntil, damit Kopien < 1.3.0 sie ablehnen
 *                  (sonst würde aus dem Test eine Dauerlizenz).
 * Prüfung offline, ein Schlüssel gilt für den ganzen Stack (kein Bundle-Bezug, bundle nur für Text/Log).
 */
// Jede DG65-Bibliothek bringt eine eigene Kopie mit; laufen mehrere im selben PHP-Prozess,
// gewinnt die zuerst geladene. Deshalb muss die Datei in allen Modulen identisch sein (VERSION).
if (!class_exists('NRGLicense', false)) {
    class NRGLicense
    {
        public const VERSION = '1.3.0';
        public const LIMIT_KWP = 30.0;
        public const LIMIT_KW = 30.0;
        public const TRIAL_DAYS = 30;
        public const AUTHOR = 'DG65';
        public const CONTACT = 'dietmar@gureth.eu';
        // Text für Module, die nur hinweisen und nicht pausieren:
        public const TEXT_NOTICE = 'This system exceeds the private-use limit. Commercial use requires a licence. Contact: dietmar@gureth.eu';
        public const PROPERTY = 'LicenseKey';
        // Öffentlicher Schlüssel (base64). Privater Schlüssel liegt nur bei Dietmar.
        public const PUBLIC_KEY = 'bpOYHgZxlVczI7SAXz0oAfiTsjAe5xSid+4p13ADEWw=';

        private const CACHE_SECONDS = 3600;
        private static $cache = null; // [time, key]
        private static $sinceCache = null; // [time, earliest]

        /**
         * @return array{state:string,daysLeft:int,licensee:string,expires:string,reason:string,text:string,licensed:bool}
         * expires = Ablaufdatum Y-m-d bei Testschlüssel, sonst ''
         */
        public static function evaluate(string $key, string $bundle, string $libVersion, int $libDate, float $kwp, float $acKw, int $now, int $firstExceeded): array
        {
            $result = ['state' => 'free', 'daysLeft' => 0, 'licensee' => '', 'expires' => '', 'reason' => '', 'text' => '', 'licensed' => true];

            $commercial = ($kwp > self::LIMIT_KWP) || ($acKw > self::LIMIT_KW);
            if (!$commercial) {
                return $result;
            }
            $result['reason'] = sprintf('PV %.1f kWp / inverter %.1f kW above %d kWp / %d kW', $kwp, $acKw, (int) self::LIMIT_KWP, (int) self::LIMIT_KW);

            $key = trim($key);
            if ($key !== '') {
                $check = self::verify($key, $libVersion, $libDate, $now);
                if ($check['ok']) {
                    $result['state'] = 'licensed';
                    $result['licensee'] = $check['licensee'];
                    $result['expires'] = $check['expires'];
                    $result['text'] = $check['hint'] !== '' ? $check['hint'] : sprintf('Licensed to %s.', $check['licensee']);
                    return $result;
                }
                $result['reason'] .= '; ' . $check['error'];
            }

            $start = $firstExceeded > 0 ? $firstExceeded : $now;
            $daysLeft = self::TRIAL_DAYS - (int) floor(max(0, $now - $start) / 86400);
            if ($daysLeft > 0) {
                $result['state'] = 'trial';
                $result['daysLeft'] = $daysLeft;
                $result['text'] = sprintf('This system exceeds the private-use limit (PV over 30 kWp or inverter over 30 kW). Commercial use requires a licence. Trial: %d days left. Contact: %s', $daysLeft, self::CONTACT);
                return $result;
            }
            $result['state'] = 'paused';
            $result['licensed'] = false;
            $result['text'] = 'The trial has ended. Forecasts and planning are paused until a licence key is entered. Devices are not switched off and no data is deleted. Contact: ' . self::CONTACT;
            return $result;
        }

        /** @return array{ok:bool,licensee:string,expires:string,error:string,hint:string} */
        public static function verify(string $key, string $libVersion, int $libDate, int $now = 0): array
        {
            $out = ['ok' => false, 'licensee' => '', 'expires' => '', 'error' => '', 'hint' => ''];
            if ($now <= 0) {
                $now = time();
            }
            $parts = explode('.', $key);
            if (count($parts) !== 3 || $parts[0] !== 'NRG1') {
                $out['error'] = 'The licence key is invalid.';
                return $out;
            }
            $json = self::b64d($parts[1]);
            $sig = self::b64d($parts[2]);
            $payload = is_string($json) ? json_decode($json, true) : null;
            if (!is_array($payload)) {
                $out['error'] = 'The licence key is invalid.';
                return $out;
            }
            $out['licensee'] = (string) ($payload['lic'] ?? '');

            if (!function_exists('sodium_crypto_sign_verify_detached')) {
                // Ohne sodium nicht prüfbar: zugunsten des Nutzers als lizenziert werten, mit Hinweis.
                $out['ok'] = true;
                $out['hint'] = 'Licence key present but cannot be verified (PHP sodium missing).';
                return $out;
            }
            $pub = base64_decode(self::PUBLIC_KEY, true);
            if ($pub === false || strlen($pub) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || !is_string($sig) || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
                $out['error'] = 'The licence key is invalid.';
                return $out;
            }
            if (!sodium_crypto_sign_verify_detached($sig, $json, $pub)) {
                $out['error'] = 'The licence key is invalid.';
                return $out;
            }

            // Bindung an die Symcon-Lizenz (optional, Feld "sym" = erste 16 Hex-Zeichen von sha256(Lizenznehmer klein)).
        if (isset($payload['sym']) && function_exists('IPS_GetLicensee')) {
            $own = substr(hash('sha256', strtolower(trim((string) @IPS_GetLicensee()))), 0, 16);
            if (!hash_equals((string) $payload['sym'], $own)) {
                $out['error'] = 'The licence key belongs to a different Symcon licence.';
                return $out;
            }
        }

        // Testschlüssel (1.3.0): gilt bis einschließlich exp, unabhängig von der Hauptversion.
        if (isset($payload['exp'])) {
            $exp = strtotime((string) $payload['exp'] . ' 23:59:59 UTC');
            if ($exp === false) {
                $out['error'] = 'The licence key is invalid.';
                return $out;
            }
            if ($now > $exp) {
                $out['error'] = sprintf('The test licence expired on %s.', gmdate('Y-m-d', $exp));
                return $out;
            }
            $out['ok'] = true;
            $out['expires'] = gmdate('Y-m-d', $exp);
            $out['hint'] = sprintf('Test licence for %s until %s.', $out['licensee'], $out['expires']);
            return $out;
        }

        $libMajor = (int) explode('.', $libVersion)[0];
            $major = (int) ($payload['major'] ?? -1);
            if ($libMajor <= $major) {
                $out['ok'] = true;
                return $out;
            }
            $until = isset($payload['updatesUntil']) ? strtotime($payload['updatesUntil'] . ' 23:59:59 UTC') : false;
            if ($until !== false && $libDate > 0 && $libDate <= $until) {
                $out['ok'] = true;
                return $out;
            }
            $out['error'] = sprintf('The licence key covers version %d.x only.', $major);
            return $out;
        }

        /** Sucht einen Schlüssel in allen DG65-Instanzen (nur lesend), Ergebnis 1 h gecacht. */
        public static function findKey(): string
        {
            if (is_array(self::$cache) && (time() - self::$cache[0]) < self::CACHE_SECONDS) {
                return self::$cache[1];
            }
            $found = '';
            foreach (IPS_GetInstanceList() as $id) {
                $inst = @IPS_GetInstance($id);
                if (!is_array($inst) || !isset($inst['ModuleInfo']['ModuleID'])) {
                    continue;
                }
                $mod = @IPS_GetModule($inst['ModuleInfo']['ModuleID']);
                if (!is_array($mod)) {
                    continue; // Modul nicht geladen: Warnung würde das Formular-JSON zerstören
                }
                $lib = @IPS_GetLibrary($mod['LibraryID'] ?? '');
                if (!is_array($lib) || ($lib['Author'] ?? '') !== self::AUTHOR) {
                    continue;
                }
                $cfg = json_decode((string) @IPS_GetConfiguration($id), true);
                if (is_array($cfg) && isset($cfg[self::PROPERTY]) && trim((string) $cfg[self::PROPERTY]) !== '') {
                    $found = trim((string) $cfg[self::PROPERTY]);
                    break;
                }
            }
            self::$cache = [time(), $found];
            return $found;
        }

        /**
         * Frühester Beginn der Probezeit über alle DG65-Instanzen (gegen Neuinstallation einzelner Module).
         * Jedes Modul mit Lizenzprüfung stellt dafür bereit:  public function GetLicenseSince(): int
         * (liefert sein Attribut, 0 = Grenze nie überschritten). Aufruf über <Präfix>_GetLicenseSince.
         * $own = eigener Wert; Ergebnis = kleinster Wert > 0 (oder 0). Nur lesend, 1 h gecacht.
         */
        public static function trialStart(int $own): int
        {
            if (!is_array(self::$sinceCache) || (time() - self::$sinceCache[0]) >= self::CACHE_SECONDS) {
                $min = 0;
                foreach (IPS_GetInstanceList() as $id) {
                    $inst = @IPS_GetInstance($id);
                if (!is_array($inst) || !isset($inst['ModuleInfo']['ModuleID'])) {
                    continue;
                }
                    $mod = @IPS_GetModule($inst['ModuleInfo']['ModuleID']);
                if (!is_array($mod)) {
                    continue; // Modul nicht geladen: Warnung würde das Formular-JSON zerstören
                }
                    $lib = @IPS_GetLibrary($mod['LibraryID'] ?? '');
                    if (!is_array($lib) || ($lib['Author'] ?? '') !== self::AUTHOR) {
                        continue;
                    }
                    $fn = ($mod['Prefix'] ?? '') . '_GetLicenseSince';
                    if (($mod['Prefix'] ?? '') === '' || !function_exists($fn)) {
                        continue;
                    }
                    try {
                        $v = (int) @call_user_func($fn, $id);
                    } catch (\Throwable $e) {
                        continue;
                    }
                    if ($v > 0 && ($min === 0 || $v < $min)) {
                        $min = $v;
                    }
                }
                self::$sinceCache = [time(), $min];
            }
            $min = self::$sinceCache[1];
            if ($own > 0 && ($min === 0 || $own < $min)) {
                $min = $own;
            }
            return $min;
        }

        private static function b64d(string $s)
        {
            return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
        }
    }
}
