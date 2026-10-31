<?php
/**
 * Contact form module - anti-spam layers.
 *
 * 1. signed form token (HMAC) with a time trap: no session needed, so it works
 *    on cached pages and does not add a cookie to every visitor
 * 2. honeypot checkbox
 * 3. same-site check (Sec-Fetch-Site / Origin)
 * 4. rate limit per IP and per form
 * 5. per-form forbidden terms and link limit, checked on every submitted value
 */

declare(strict_types=1);

if (!defined('CMS_ROOT')) {
    http_response_code(403);
    exit;
}

final class CfGuard
{
    /** Client IP. X-Forwarded-For is only read behind a proxy listed in config.php. */
    public static function ip(): string
    {
        $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        if (!in_array($remote, CMS_TRUSTED_PROXIES, true)) {
            return $remote;
        }
        $hops = array_map('trim', explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')));
        foreach (array_reverse($hops) as $hop) {
            if (filter_var($hop, FILTER_VALIDATE_IP) !== false && !in_array($hop, CMS_TRUSTED_PROXIES, true)) {
                return $hop;
            }
        }
        return $remote;
    }

    /** Anonymised IP kept in the log: /24 for IPv4, /48 for IPv6. */
    public static function maskIp(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $p = explode('.', $ip);
            return $p[0] . '.' . $p[1] . '.' . $p[2] . '.0';
        }
        $bin = @inet_pton($ip);
        if ($bin === false || strlen($bin) !== 16) {
            return '';
        }
        $hextets = str_split(bin2hex($bin), 4);
        return implode(':', array_slice($hextets, 0, 3)) . '::';
    }

    /* ---- token -------------------------------------------------------------- */

    /** @param array<string,mixed> $cfg */
    public static function token(string $slug, array $cfg): string
    {
        $ts = (string)time();
        return $ts . '.' . hash_hmac('sha256', 'cf1|' . $slug . '|' . $ts, (string)$cfg['secret']);
    }

    /**
     * @param  array<string,mixed> $cfg
     * @return string ok | invalid | expired | fast
     */
    public static function checkToken(string $slug, string $token, array $cfg): string
    {
        if (!preg_match('/^(\d{9,11})\.([0-9a-f]{64})$/', $token, $m)) {
            return 'invalid';
        }
        $expected = hash_hmac('sha256', 'cf1|' . $slug . '|' . $m[1], (string)$cfg['secret']);
        if (!hash_equals($expected, $m[2])) {
            return 'invalid';
        }
        $age = time() - (int)$m[1];
        if ($age < 0) {
            return 'invalid';
        }
        if ($age > max(1, (int)$cfg['token_ttl_min']) * 60) {
            return 'expired';
        }
        if ($age < (int)$cfg['min_seconds']) {
            return 'fast';
        }
        return 'ok';
    }

    /* ---- same-site ------------------------------------------------------------ */

    public static function sameSite(): bool
    {
        if (strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')) === 'cross-site') {
            return false;
        }
        $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin === '' || $origin === 'null') {
            return true; // not sent (privacy settings, old browsers): the token still applies
        }
        $originHost = strtolower((string)parse_url($origin, PHP_URL_HOST));
        if ($originHost === '') {
            return false;
        }

        $allowed = [strtolower((string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')))];
        $site = strtolower((string)parse_url(cms_site_url(), PHP_URL_HOST));
        if ($site !== '') {
            $allowed[] = $site;
        }
        if (in_array((string)($_SERVER['REMOTE_ADDR'] ?? ''), CMS_TRUSTED_PROXIES, true)) {
            $fwd = strtolower(trim((string)strtok((string)($_SERVER['HTTP_X_FORWARDED_HOST'] ?? ''), ',')));
            if ($fwd !== '') {
                $allowed[] = (string)preg_replace('/:\d+$/', '', $fwd);
            }
        }
        return in_array($originHost, $allowed, true);
    }

    /* ---- rate limit ------------------------------------------------------------- */

    /**
     * Count one submission; false when the IP or the form is over its limit.
     *
     * @param array<string,mixed> $cfg
     */
    public static function allow(int $formId, array $cfg): bool
    {
        $ipMax   = (int)$cfg['rate_ip_max'];
        $window  = max(60, (int)$cfg['rate_ip_window']);
        $formMax = (int)$cfg['rate_form_max'];
        if ($ipMax <= 0 && $formMax <= 0) {
            return true;
        }
        $key = substr(hash_hmac('sha256', self::ip(), (string)$cfg['secret']), 0, 32);

        return (bool)CfJson::mutate('guard', ['ip' => [], 'form' => []], static function (array &$d) use ($key, $formId, $ipMax, $window, $formMax): bool {
            $now = time();
            foreach (($d['ip'] ?? []) as $k => $hits) {
                $d['ip'][$k] = array_values(array_filter((array)$hits, static fn($t) => (int)$t > $now - 86400));
                if ($d['ip'][$k] === []) {
                    unset($d['ip'][$k]);
                }
            }
            if (count($d['ip']) > 20000) {
                $d['ip'] = array_slice($d['ip'], -10000, null, true);
            }
            $d['form'] = is_array($d['form'] ?? null) ? $d['form'] : [];

            $ipHits   = array_filter((array)($d['ip'][$key] ?? []), static fn($t) => (int)$t > $now - $window);
            $formHits = array_filter((array)($d['form'][$formId] ?? []), static fn($t) => (int)$t > $now - 3600);

            if (($ipMax > 0 && count($ipHits) >= $ipMax) || ($formMax > 0 && count($formHits) >= $formMax)) {
                return false;
            }
            $d['ip'][$key]      = array_merge(array_values((array)($d['ip'][$key] ?? [])), [$now]);
            $d['form'][$formId] = array_merge(array_values($formHits), [$now]);
            return true;
        });
    }

    /* ---- content checks -------------------------------------------------------- */

    /**
     * Forbidden terms and link flood. Every submitted value is lower-cased and
     * searched for each term of the form.
     *
     * @param  array<string,mixed>  $form
     * @param  array<string,string> $values display value of every field
     * @return string|null reason, or null when the content looks fine
     */
    public static function spamReason(array $form, array $values): ?string
    {
        $terms = [];
        foreach (CfText::lines((string)($form['spam_terms'] ?? '')) as $t) {
            $terms[] = CfText::lower($t);
        }
        $maxLinks = (int)($form['max_links'] ?? 0);

        foreach ($values as $value) {
            $value = (string)$value;
            if ($value === '') {
                continue;
            }
            $lower = CfText::lower($value);
            foreach ($terms as $term) {
                if (mb_strpos($lower, $term) !== false) {
                    return 'term: ' . $term;
                }
            }
            if ($maxLinks > 0 && preg_match_all('~(?:https?://|ftp://|www\.|\[url[=\]])~i', $value) > $maxLinks) {
                return 'links';
            }
        }
        return null;
    }

    /* ---- "message sent" cookie (post / redirect / get) ------------------------------- */

    private const SENT_COOKIE = 'cf_sent';

    private static function cookiePath(): string
    {
        return CMS_BASE_PATH === '' ? '/' : CMS_BASE_PATH;
    }

    /** @param array<string,mixed> $cfg */
    public static function setSentCookie(string $slug, array $cfg): void
    {
        $ts = (string)time();
        $value = $slug . '|' . $ts . '|' . hash_hmac('sha256', 'sent|' . $slug . '|' . $ts, (string)$cfg['secret']);
        setcookie(self::SENT_COOKIE, $value, [
            'expires'  => time() + 120,
            'path'     => self::cookiePath(),
            'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /** True (and the cookie is dropped) when this visitor has just sent the form. */
    public static function consumeSentCookie(string $slug, array $cfg): bool
    {
        $raw = $_COOKIE[self::SENT_COOKIE] ?? null;
        if (!is_string($raw) || substr_count($raw, '|') !== 2) {
            return false;
        }
        [$s, $ts, $mac] = explode('|', $raw);
        $expected = hash_hmac('sha256', 'sent|' . $s . '|' . $ts, (string)$cfg['secret']);
        if ($s !== $slug || !hash_equals($expected, $mac) || time() - (int)$ts > 120) {
            return false;
        }
        if (!headers_sent()) {
            setcookie(self::SENT_COOKIE, '', ['expires' => time() - 3600, 'path' => self::cookiePath()]);
        }
        return true;
    }
}
