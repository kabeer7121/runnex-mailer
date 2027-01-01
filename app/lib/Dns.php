<?php
declare(strict_types=1);

/** Domain authentication + blacklist checks. */
final class Dns
{
    public static function toAscii(string $domain): string
    {
        if ($domain === '' || !preg_match('/[^\x00-\x7f]/', $domain)) {
            return strtolower($domain);
        }
        $domain = mb_strtolower($domain, 'UTF-8');
        if (function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($domain, IDNA_DEFAULT, defined('INTL_IDNA_VARIANT_UTS46') ? INTL_IDNA_VARIANT_UTS46 : 0);
            if (is_string($ascii) && $ascii !== '') return strtolower($ascii);
        }
        $labels = explode('.', $domain);
        foreach ($labels as $i => $label) {
            if ($label === '' || !preg_match('/[^\x00-\x7f]/', $label)) continue;
            $encoded = self::punycode($label);
            if ($encoded === null) return $domain;
            $labels[$i] = 'xn--' . $encoded;
        }
        return implode('.', $labels);
    }

    private static function punycode(string $label): ?string
    {
        if (!mb_check_encoding($label, 'UTF-8')) return null;
        $points = [];
        $len = mb_strlen($label, 'UTF-8');
        for ($i = 0; $i < $len; $i++) {
            $cp = mb_ord(mb_substr($label, $i, 1, 'UTF-8'), 'UTF-8');
            if ($cp === false) return null;
            $points[] = $cp;
        }
        $base = 36; $tmin = 1; $tmax = 26; $skew = 38; $damp = 700;
        $n = 128; $delta = 0; $bias = 72;
        $out = '';
        $basic = 0;
        foreach ($points as $cp) {
            if ($cp < 128) {
                $out .= chr($cp);
                $basic++;
            }
        }
        $h = $basic;
        if ($basic > 0) $out .= '-';
        $total = count($points);
        while ($h < $total) {
            $m = PHP_INT_MAX;
            foreach ($points as $cp) {
                if ($cp >= $n && $cp < $m) $m = $cp;
            }
            $delta += ($m - $n) * ($h + 1);
            $n = $m;
            foreach ($points as $cp) {
                if ($cp < $n) $delta++;
                if ($cp !== $n) continue;
                $q = $delta;
                for ($k = $base; ; $k += $base) {
                    $t = $k <= $bias ? $tmin : ($k >= $bias + $tmax ? $tmax : $k - $bias);
                    if ($q < $t) break;
                    $digit = $t + (($q - $t) % ($base - $t));
                    $out .= $digit < 26 ? chr(97 + $digit) : chr(22 + $digit);
                    $q = intdiv($q - $t, $base - $t);
                }
                $out .= $q < 26 ? chr(97 + $q) : chr(22 + $q);
                $d = $h === $basic ? intdiv($delta, $damp) : intdiv($delta, 2);
                $d += intdiv($d, $h + 1);
                $k = 0;
                while ($d > intdiv(($base - $tmin) * $tmax, 2)) {
                    $d = intdiv($d, $base - $tmin);
                    $k += $base;
                }
                $bias = $k + intdiv(($base - $tmin + 1) * $d, $d + $skew);
                $delta = 0;
                $h++;
            }
            $delta++;
            $n++;
        }
        return $out;
    }

    public static function normalizeDomain(string $input): string
    {
        $s = mb_strtolower(trim($input), 'UTF-8');
        if ($s === '') return '';

        if (str_contains($s, '://')) {
            $host = parse_url($s, PHP_URL_HOST);
            $s = is_string($host) ? $host : '';
        } elseif (str_contains($s, '@')) {
            $s = substr($s, strrpos($s, '@') + 1);
        }

        $s = preg_replace('/[\/?#].*$/', '', $s);
        $s = preg_replace('/:\d+$/', '', $s);
        $s = rtrim(trim($s), '.');

        if (str_starts_with($s, 'www.') && substr_count($s, '.') >= 2) {
            $s = substr($s, 4);
        }

        $s = self::toAscii($s);

        return preg_match('/^[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?)*\.(?:[a-z]{2,}|xn--[a-z0-9]{2,})$/', $s) === 1
            ? $s
            : '';
    }

    public static function check(string $domain): array
    {
        $domain = strtolower(trim($domain));
        $res = ['domain' => $domain, 'managed' => false, 'checks' => []];
        if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
            $res['managed'] = true;
            $res['checks'][] = ['name' => 'SPF / DKIM / DMARC', 'ok' => true, 'info' => 'Managed by Google for @gmail.com addresses. Nothing to configure.'];
            return $res;
        }

        $txt = self::txt($domain);
        $spf = array_values(array_filter($txt, fn($t) => preg_match('/^v=spf1(?:\s|$)/i', $t) === 1));
        if (!$spf) {
            $res['checks'][] = ['name' => 'SPF', 'ok' => false, 'info' => 'No SPF record. Add TXT @ "v=spf1 include:_spf.google.com ~all"'];
        } elseif (count($spf) > 1) {
            $res['checks'][] = ['name' => 'SPF', 'ok' => false, 'info' => 'Multiple SPF records found – merge them into one.'];
        } else {
            $google = stripos($spf[0], '_spf.google.com') !== false;
            $passAll = preg_match('/(?:^|\s)\+?all(?:\s|$)/i', $spf[0]) === 1;
            $info = $spf[0];
            if (!$google) $info .= ' — missing include:_spf.google.com';
            if ($passAll) $info .= ' — "+all" lets any server send as this domain; end with ~all or -all instead';
            $res['checks'][] = ['name' => 'SPF', 'ok' => $google && !$passAll, 'info' => $info];
        }

        $dkim = self::txt('google._domainkey.' . $domain);
        $dk = false;
        $dkimInfo = 'Not found. Google Admin → Apps → Gmail → Authenticate email → Generate & publish DKIM, then click "Start authentication".';
        foreach ($dkim as $rec) {
            $tags = [];
            foreach (explode(';', $rec) as $tag) {
                $eq = strpos($tag, '=');
                if ($eq === false) continue;
                $tags[strtolower(trim(substr($tag, 0, $eq)))] = trim(substr($tag, $eq + 1));
            }
            if (isset($tags['v']) && strcasecmp($tags['v'], 'DKIM1') !== 0) continue;
            if (!array_key_exists('p', $tags) && !array_key_exists('v', $tags)) continue;
            if (preg_replace('/\s+/', '', $tags['p'] ?? '') !== '') {
                $dk = true;
                $dkimInfo = 'DKIM key published.';
                break;
            }
            // RFC 6376: an empty p= means the key has been revoked
            $dkimInfo = array_key_exists('p', $tags)
                ? 'DKIM key has been revoked (empty p= tag). Generate and publish a new key in Google Admin.'
                : 'DKIM record has no p= tag. Publish the full key from Google Admin.';
        }
        $res['checks'][] = ['name' => 'DKIM (google selector)', 'ok' => $dk, 'info' => $dkimInfo];

        $dm = array_values(array_filter(self::txt('_dmarc.' . $domain), fn($t) => stripos($t, 'v=DMARC1') === 0));
        if (count($dm) > 1) {
            $res['checks'][] = ['name' => 'DMARC', 'ok' => false, 'info' => 'Multiple DMARC records found – receivers ignore all of them. Keep only one.'];
        } elseif ($dm) {
            $policy = preg_match('/(?:^|;)\s*p\s*=\s*(\w+)/i', $dm[0], $m) ? strtolower($m[1]) : '';
            if (!in_array($policy, ['none', 'quarantine', 'reject'], true)) {
                $res['checks'][] = ['name' => 'DMARC', 'ok' => false, 'info' => $dm[0] . ' — missing or invalid p= tag (use none, quarantine or reject)'];
            } else {
                $res['checks'][] = ['name' => 'DMARC', 'ok' => true, 'info' => $dm[0] . ($policy === 'none' ? ' (policy "none" is fine to start)' : '')];
            }
        } else {
            $res['checks'][] = ['name' => 'DMARC', 'ok' => false, 'info' => 'No DMARC record. Add TXT _dmarc "v=DMARC1; p=none; rua=mailto:dmarc@' . $domain . '"'];
        }

        $mx = @dns_get_record($domain, DNS_MX) ?: [];
        usort($mx, fn($a, $b) => ($a['pri'] ?? 0) <=> ($b['pri'] ?? 0));
        $targets = array_map(fn($r) => rtrim((string)($r['target'] ?? ''), '.'), $mx);
        if ($mx && in_array('', $targets, true)) {
            $res['checks'][] = ['name' => 'MX', 'ok' => false, 'info' => 'Null MX record (RFC 7505) – this domain declares it does not accept email, so replies will bounce.'];
        } else {
            $res['checks'][] = ['name' => 'MX', 'ok' => (bool)$mx, 'info' => $mx ? implode(', ', array_slice($targets, 0, 3)) : 'No MX records – replies cannot be received.'];
        }

        foreach (['dbl.spamhaus.org' => 'Spamhaus DBL', 'multi.uribl.com' => 'URIBL', 'multi.surbl.org' => 'SURBL'] as $zone => $label) {
            $hit = @gethostbyname($domain . '.' . $zone);
            $listed = $hit !== $domain . '.' . $zone && str_starts_with($hit, '127.') && !str_starts_with($hit, '127.255.255.') && $hit !== '127.0.0.1';
            $res['checks'][] = ['name' => 'Blacklist: ' . $label, 'ok' => !$listed, 'info' => $listed ? 'LISTED (' . $hit . ') – request delisting before sending.' : 'Not listed'];
        }
        return $res;
    }

    private static function txt(string $host): array
    {
        $recs = @dns_get_record($host, DNS_TXT) ?: [];
        return array_map(fn($r) => $r['txt'] ?? implode('', $r['entries'] ?? []), $recs);
    }

    /** Cached MX check for import validation. */
    public static function hasMx(string $domain): bool
    {
        static $cache = [];
        if (!isset($cache[$domain])) {
            $cache[$domain] = @checkdnsrr($domain, 'MX') || @checkdnsrr($domain, 'A');
        }
        return $cache[$domain];
    }
}
