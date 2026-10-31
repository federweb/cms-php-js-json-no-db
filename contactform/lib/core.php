<?php
/**
 * Contact form module - core: JSON storage, configuration, text helpers, messages.
 *
 * Self-contained: it only relies on the CMS helpers (e(), cms_slug(), CMS_DATA_DIR)
 * and never writes into the CMS tables.
 */

declare(strict_types=1);

if (!defined('CMS_ROOT')) {
    http_response_code(403);
    exit;
}

require_once CMS_ROOT . '/includes/core.php';

if (!defined('CF_ROOT')) {
    define('CF_ROOT', dirname(__DIR__));
}
if (!defined('CF_PHPMAILER_DIR')) {
    define('CF_PHPMAILER_DIR', CMS_ROOT . '/PhpMailer');
}

/** Placeholders that cannot be used as field names. */
const CF_RESERVED_NAMES = ['all_fields', 'all_fields_html', 'form_name', 'date', 'ip', 'page_url', 'site_name'];

/* =========================================================================
 * JSON STORAGE
 *
 * data/contact_<table>.json, written atomically (temp file + rename) while
 * holding an exclusive lock. Every change is a read-modify-write INSIDE the
 * lock, so two visitors submitting at the same time never lose a request.
 * ====================================================================== */

final class CfJson
{
    public static function file(string $table): string
    {
        if (!preg_match('/^[a-z_]+$/', $table)) {
            throw new InvalidArgumentException('Invalid table name: ' . $table);
        }
        return CMS_DATA_DIR . '/contact_' . $table . '.json';
    }

    /** @param array<mixed> $default */
    public static function read(string $table, array $default = []): array
    {
        $file = self::file($table);
        if (!is_file($file)) {
            return $default;
        }
        $raw  = @file_get_contents($file);
        $data = ($raw === false || $raw === '') ? null : json_decode($raw, true);
        return is_array($data) ? $data : $default;
    }

    /**
     * Run $fn(array &$data) under an exclusive lock and save $data back.
     *
     * @param array<mixed> $default value when the file does not exist yet
     */
    public static function mutate(string $table, array $default, callable $fn): mixed
    {
        if (!is_dir(CMS_DATA_DIR)) {
            throw new RuntimeException('The data/ folder does not exist.');
        }
        $file = self::file($table);
        $lock = @fopen($file . '.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot open the lock file of ' . basename($file) . ': is data/ writable?');
        }
        flock($lock, LOCK_EX);
        try {
            $data   = self::read($table, $default);
            $result = $fn($data);
            $json   = json_encode(
                $data,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            );
            if ($json === false) {
                throw new RuntimeException('Cannot encode ' . basename($file) . ': ' . json_last_error_msg());
            }
            $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
            if (file_put_contents($tmp, $json) === false) {
                throw new RuntimeException('Cannot write ' . basename($file));
            }
            @chmod($tmp, 0664);
            if (!rename($tmp, $file)) {
                @unlink($tmp);
                throw new RuntimeException('Cannot commit ' . basename($file));
            }
            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

/* =========================================================================
 * DATA ACCESS
 * ====================================================================== */

final class CfData
{
    public const CONFIG_DEFAULTS = [
        'secret'          => '',
        'transport'       => 'smtp',   // smtp | mail
        'smtp_host'       => '',
        'smtp_port'       => 587,
        'smtp_secure'     => 'tls',    // tls (STARTTLS) | ssl (SMTPS) | '' (none)
        'smtp_auth'       => true,
        'smtp_user'       => '',
        'smtp_pass'       => '',
        'smtp_timeout'    => 15,
        'from_email'      => '',
        'from_name'       => '',
        'min_seconds'     => 3,        // time trap: faster submissions are bots
        'token_ttl_min'   => 720,      // how long a rendered form stays valid
        'rate_ip_max'     => 8,        // submissions per IP within rate_ip_window (0 = off)
        'rate_ip_window'  => 600,
        'rate_form_max'   => 40,       // submissions per form per hour (0 = off)
        'max_requests'    => 2000,     // stored requests, oldest spam is dropped first
        'store_ip'        => true,     // keep the (anonymised) IP in the request log
    ];

    /** @var array<string,mixed>|null */
    private static ?array $config = null;

    /** @return array<string,mixed> */
    public static function config(): array
    {
        if (self::$config !== null) {
            return self::$config;
        }
        $stored = CfJson::read('config');
        if (!isset($stored['secret']) || !is_string($stored['secret']) || strlen($stored['secret']) < 32) {
            // First use: create the HMAC secret (under the lock, so it is created once).
            $stored = CfJson::mutate('config', [], static function (array &$d): array {
                if (!isset($d['secret']) || !is_string($d['secret']) || strlen($d['secret']) < 32) {
                    $d['secret'] = bin2hex(random_bytes(32));
                }
                return $d;
            });
        }
        return self::$config = array_merge(self::CONFIG_DEFAULTS, $stored);
    }

    /** @param array<string,mixed> $values */
    public static function saveConfig(array $values): void
    {
        unset($values['secret']);
        CfJson::mutate('config', [], static function (array &$d) use ($values): void {
            $d = array_merge($d, $values);
        });
        self::$config = null;
    }

    /* ---- generic {auto_increment, rows} tables ---------------------------- */

    /** @return array<int,array<string,mixed>> */
    private static function rows(string $table): array
    {
        $d = CfJson::read($table, ['auto_increment' => 1, 'rows' => []]);
        return isset($d['rows']) && is_array($d['rows']) ? array_values($d['rows']) : [];
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function insert(string $table, array $row, ?callable $after = null): array
    {
        return CfJson::mutate($table, ['auto_increment' => 1, 'rows' => []], static function (array &$d) use ($row, $after): array {
            $d['rows'] = isset($d['rows']) && is_array($d['rows']) ? array_values($d['rows']) : [];
            $row['id'] = max((int)($d['auto_increment'] ?? 1), 1);
            $d['auto_increment'] = $row['id'] + 1;
            $d['rows'][] = $row;
            if ($after !== null) {
                $d['rows'] = $after($d['rows']);
            }
            return $row;
        });
    }

    /** @param array<string,mixed> $values */
    private static function update(string $table, int $id, array $values): bool
    {
        return (bool)CfJson::mutate($table, ['auto_increment' => 1, 'rows' => []], static function (array &$d) use ($id, $values): bool {
            foreach (($d['rows'] ?? []) as $i => $row) {
                if ((int)($row['id'] ?? 0) === $id) {
                    unset($values['id']);
                    $d['rows'][$i] = array_merge($row, $values);
                    return true;
                }
            }
            return false;
        });
    }

    /** @param array<int,int> $ids */
    private static function deleteIds(string $table, array $ids): int
    {
        return (int)CfJson::mutate($table, ['auto_increment' => 1, 'rows' => []], static function (array &$d) use ($ids): int {
            $before = count($d['rows'] ?? []);
            $d['rows'] = array_values(array_filter(
                $d['rows'] ?? [],
                static fn(array $r): bool => !in_array((int)($r['id'] ?? 0), $ids, true)
            ));
            return $before - count($d['rows']);
        });
    }

    /* ---- forms -------------------------------------------------------------- */

    /** @return array<int,array<string,mixed>> */
    public static function forms(): array
    {
        $rows = self::rows('forms');
        usort($rows, static fn(array $a, array $b): int => strcasecmp((string)$a['name'], (string)$b['name']));
        return $rows;
    }

    /** @return array<string,mixed>|null */
    public static function form(int $id): ?array
    {
        foreach (self::rows('forms') as $row) {
            if ((int)$row['id'] === $id) {
                return $row;
            }
        }
        return null;
    }

    /** @return array<string,mixed>|null */
    public static function formBySlug(string $slug): ?array
    {
        foreach (self::rows('forms') as $row) {
            if ((string)($row['slug'] ?? '') === $slug) {
                return $row;
            }
        }
        return null;
    }

    public static function slugExists(string $slug, int $exceptId = 0): bool
    {
        foreach (self::rows('forms') as $row) {
            if ((string)$row['slug'] === $slug && (int)$row['id'] !== $exceptId) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    public static function saveForm(array $row): array
    {
        $id = (int)($row['id'] ?? 0);
        $row['updated_at'] = cms_now();
        if ($id > 0 && self::form($id) !== null) {
            self::update('forms', $id, $row);
            return self::form($id) ?? $row;
        }
        unset($row['id']);
        $row['created_at'] = cms_now();
        return self::insert('forms', $row);
    }

    public static function deleteForm(int $id): bool
    {
        return self::deleteIds('forms', [$id]) > 0;
    }

    /* ---- requests ------------------------------------------------------------ */

    /** @return array<int,array<string,mixed>> newest first */
    public static function requests(): array
    {
        return array_reverse(self::rows('requests'));
    }

    /** @return array<string,mixed>|null */
    public static function request(int $id): ?array
    {
        foreach (self::rows('requests') as $row) {
            if ((int)$row['id'] === $id) {
                return $row;
            }
        }
        return null;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    public static function addRequest(array $row, int $max): array
    {
        $row['created_at'] = $row['created_at'] ?? cms_now();
        return self::insert('requests', $row, static function (array $rows) use ($max): array {
            if ($max > 0 && count($rows) > $max) {
                // Keep the table bounded: spam goes first, then the oldest rows.
                $excess = count($rows) - $max;
                foreach ($rows as $i => $r) {
                    if ($excess <= 0) {
                        break;
                    }
                    if (($r['status'] ?? '') === 'spam') {
                        unset($rows[$i]);
                        $excess--;
                    }
                }
                $rows = array_values($rows);
                if ($excess > 0) {
                    $rows = array_slice($rows, $excess);
                }
            }
            return $rows;
        });
    }

    /** @param array<string,mixed> $values */
    public static function updateRequest(int $id, array $values): bool
    {
        return self::update('requests', $id, $values);
    }

    /** @param array<int,int> $ids */
    public static function deleteRequests(array $ids): int
    {
        return self::deleteIds('requests', array_map('intval', $ids));
    }

    public static function deleteSpamRequests(): int
    {
        return (int)CfJson::mutate('requests', ['auto_increment' => 1, 'rows' => []], static function (array &$d): int {
            $before = count($d['rows'] ?? []);
            $d['rows'] = array_values(array_filter(
                $d['rows'] ?? [],
                static fn(array $r): bool => ($r['status'] ?? '') !== 'spam'
            ));
            return $before - count($d['rows']);
        });
    }
}

/* =========================================================================
 * FIELD TYPES
 * ====================================================================== */

final class CfFields
{
    public const TYPES = [
        'text'       => 'Text',
        'email'      => 'Email',
        'tel'        => 'Phone',
        'url'        => 'Web address (URL)',
        'number'     => 'Number',
        'date'       => 'Date',
        'textarea'   => 'Text area',
        'select'     => 'Dropdown list',
        'radio'      => 'Radio buttons',
        'checkbox'   => 'Single checkbox (e.g. consent)',
        'checkboxes' => 'Checkbox group',
    ];

    public const CHOICE_TYPES = ['select', 'radio', 'checkboxes'];

    /** Hard upper bound of a value, whatever the administrator configures. */
    public static function hardMax(string $type): int
    {
        return $type === 'textarea' ? 20000 : 1000;
    }

    public static function defaultMax(string $type): int
    {
        return match ($type) {
            'textarea' => 5000,
            'email'    => 254,
            'tel'      => 30,
            'url'      => 500,
            'number'   => 30,
            'date'     => 10,
            default    => 255,
        };
    }
}

/* =========================================================================
 * TEXT HELPERS
 * ====================================================================== */

final class CfText
{
    public static function lower(string $s): string
    {
        return mb_strtolower($s, 'UTF-8');
    }

    /**
     * Non-empty, trimmed, de-duplicated lines of a textarea.
     *
     * @return array<int,string>
     */
    public static function lines(string $s): array
    {
        $out = [];
        foreach (preg_split('/\R/u', $s) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && !in_array($line, $out, true)) {
                $out[] = $line;
            }
        }
        return $out;
    }

    /**
     * Normalise a submitted value: no control characters (NUL included), no
     * bidi overrides, normalised line endings. Single-line values lose newlines.
     */
    public static function clean(string $s, bool $multiline): string
    {
        $s = str_replace(["\r\n", "\r"], "\n", $s);
        $s = (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $s);
        $s = (string)preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $s);
        if (!$multiline) {
            $s = (string)preg_replace('/[\n\t]+/', ' ', $s);
        }
        return trim($s);
    }

    /** Field key from a label: ascii, lowercase, [a-z][a-z0-9_]*. */
    public static function fieldName(string $label): string
    {
        $name = str_replace('-', '_', cms_slug($label));
        $name = (string)preg_replace('/[^a-z0-9_]/', '', $name);
        if ($name === '' || !ctype_alpha($name[0])) {
            $name = 'field_' . $name;
        }
        return rtrim(substr($name, 0, 40), '_') ?: 'field';
    }

    public static function isValidName(string $name): bool
    {
        return (bool)preg_match('/^[a-z][a-z0-9_]{0,39}$/', $name);
    }

    /** Build the PCRE for an administrator supplied pattern (no delimiters needed). */
    public static function regex(string $pattern): string
    {
        return '~' . str_replace('~', '\~', $pattern) . '~u';
    }

    /** True when the pattern compiles. */
    public static function regexIsValid(string $pattern): bool
    {
        return @preg_match(self::regex($pattern), '') !== false;
    }
}

/* =========================================================================
 * VISITOR MESSAGES (it / en / de)
 * ====================================================================== */

final class CfMsg
{
    private const M = [
        'en' => [
            'required'    => 'This field is required.',
            'invalid'     => 'The value is not valid.',
            'email'       => 'Enter a valid email address.',
            'url'         => 'Enter a valid web address (http:// or https://).',
            'number'      => 'Enter a valid number.',
            'tel'         => 'Enter a valid phone number.',
            'date'        => 'Enter a valid date.',
            'option'      => 'Choose one of the available options.',
            'too_long'    => 'At most %d characters are allowed.',
            'form_errors' => 'Please check the highlighted fields.',
            'spam'        => 'Spam detected: the message was not sent.',
            'expired'     => 'The form has expired. Reload the page and try again.',
            'too_fast'    => 'That was too fast. Wait a few seconds and send again.',
            'rate'        => 'Too many requests. Please try again later.',
            'send_error'  => 'The message could not be sent. Please try again later.',
            'thanks'      => 'Thank you, your message has been sent.',
            'submit'      => 'Send',
            'yes'         => 'Yes',
            'hp_label'    => 'Leave this box unchecked',
        ],
        'it' => [
            'required'    => 'Campo obbligatorio.',
            'invalid'     => 'Il valore non è valido.',
            'email'       => 'Inserisci un indirizzo email valido.',
            'url'         => 'Inserisci un indirizzo web valido (http:// o https://).',
            'number'      => 'Inserisci un numero valido.',
            'tel'         => 'Inserisci un numero di telefono valido.',
            'date'        => 'Inserisci una data valida.',
            'option'      => 'Scegli una delle opzioni disponibili.',
            'too_long'    => 'Sono consentiti al massimo %d caratteri.',
            'form_errors' => 'Controlla i campi evidenziati.',
            'spam'        => 'Rilevato spam: il messaggio non è stato inviato.',
            'expired'     => 'Il modulo è scaduto. Ricarica la pagina e riprova.',
            'too_fast'    => 'Invio troppo rapido. Attendi qualche secondo e riprova.',
            'rate'        => 'Troppe richieste. Riprova più tardi.',
            'send_error'  => 'Non è stato possibile inviare il messaggio. Riprova più tardi.',
            'thanks'      => 'Grazie, il tuo messaggio è stato inviato.',
            'submit'      => 'Invia',
            'yes'         => 'Sì',
            'hp_label'    => 'Lascia questa casella non selezionata',
        ],
        'de' => [
            'required'    => 'Pflichtfeld.',
            'invalid'     => 'Der Wert ist ungültig.',
            'email'       => 'Bitte eine gültige E-Mail-Adresse eingeben.',
            'url'         => 'Bitte eine gültige Webadresse eingeben (http:// oder https://).',
            'number'      => 'Bitte eine gültige Zahl eingeben.',
            'tel'         => 'Bitte eine gültige Telefonnummer eingeben.',
            'date'        => 'Bitte ein gültiges Datum eingeben.',
            'option'      => 'Bitte eine der verfügbaren Optionen wählen.',
            'too_long'    => 'Maximal %d Zeichen erlaubt.',
            'form_errors' => 'Bitte die markierten Felder prüfen.',
            'spam'        => 'Spam erkannt: die Nachricht wurde nicht gesendet.',
            'expired'     => 'Das Formular ist abgelaufen. Seite neu laden und erneut versuchen.',
            'too_fast'    => 'Zu schnell. Bitte einige Sekunden warten und erneut senden.',
            'rate'        => 'Zu viele Anfragen. Bitte später erneut versuchen.',
            'send_error'  => 'Die Nachricht konnte nicht gesendet werden. Bitte später erneut versuchen.',
            'thanks'      => 'Vielen Dank, Ihre Nachricht wurde gesendet.',
            'submit'      => 'Senden',
            'yes'         => 'Ja',
            'hp_label'    => 'Dieses Kästchen nicht ankreuzen',
        ],
    ];

    public static function lang(): string
    {
        $lang = strtolower(substr((string)cms_current_lang(), 0, 2));
        return isset(self::M[$lang]) ? $lang : 'en';
    }

    public static function get(string $key): string
    {
        $lang = self::lang();
        return self::M[$lang][$key] ?? self::M['en'][$key] ?? $key;
    }
}
