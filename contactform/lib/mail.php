<?php
/**
 * Contact form module - e-mail composition and delivery (PHPMailer).
 */

declare(strict_types=1);

if (!defined('CMS_ROOT')) {
    http_response_code(403);
    exit;
}

use PHPMailer\PHPMailer\Exception as MailException;
use PHPMailer\PHPMailer\PHPMailer;

final class CfMail
{
    public static function available(): bool
    {
        return is_file(CF_PHPMAILER_DIR . '/src/PHPMailer.php')
            && is_file(CF_PHPMAILER_DIR . '/src/SMTP.php')
            && is_file(CF_PHPMAILER_DIR . '/src/Exception.php');
    }

    /* ---- templates ----------------------------------------------------------------- */

    /**
     * Replace [placeholders] in one pass: a value that itself contains "[x]" is
     * never expanded again. Unknown placeholders become empty. In HTML mode the
     * literal template text and every value are escaped.
     *
     * @param array<string,string> $map
     */
    public static function fill(string $template, array $map, bool $html): string
    {
        $parts = preg_split('/(\[[a-z][a-z0-9_]{0,39}\])/', $template, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$template];
        $out   = '';
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $out .= $html ? e($part) : $part;
                continue;
            }
            $key = substr($part, 1, -1);
            if ($html) {
                $out .= $key === 'all_fields' ? ($map['all_fields_html'] ?? '') : e($map[$key] ?? '');
            } else {
                $out .= $map[$key] ?? '';
            }
        }
        return $html ? nl2br($out, false) : $out;
    }

    /**
     * Placeholder values: one entry per field, plus the system placeholders.
     *
     * @param  array<string,mixed>  $form
     * @param  array<int,array{name:string,label:string,value:string}> $data
     * @param  array<string,mixed>  $meta
     * @return array<string,string>
     */
    public static function map(array $form, array $data, array $meta): array
    {
        $types = [];
        foreach ((array)($form['fields'] ?? []) as $f) {
            $types[(string)($f['name'] ?? '')] = (string)($f['type'] ?? '');
        }
        $map   = [];
        $text  = [];
        $html  = [];
        foreach ($data as $d) {
            if (($types[$d['name']] ?? '') === 'date') {
                $d['value'] = self::italianDate($d['value']);
            }
            $map[$d['name']] = $d['value'];
            $value  = $d['value'] === '' ? '-' : $d['value'];
            $text[] = $d['label'] . ': ' . (str_contains($value, "\n") ? "\n" . $value : $value);
            $html[] = '<strong>' . e($d['label']) . '</strong><br>' . nl2br(e($value), false);
        }
        $map['all_fields']      = implode("\n", $text);
        $map['all_fields_html'] = implode('<br><br>', $html);
        $map['form_name']       = (string)$form['name'];
        $map['date']            = date('d/m/Y H:i');
        $map['ip']              = (string)($meta['ip'] ?? '');
        $map['page_url']        = (string)($meta['page_url'] ?? '');
        $map['site_name']       = (string)Settings::get('site_name', '');
        return $map;
    }

    /** "2026-12-16" -> "16/12/2026"; anything else is returned unchanged. */
    private static function italianDate(string $iso): string
    {
        $d = DateTime::createFromFormat('!Y-m-d', $iso);
        return $d !== false && $d->format('Y-m-d') === $iso ? $d->format('d/m/Y') : $iso;
    }

    /* ---- delivery ------------------------------------------------------------------- */

    /**
     * Send the request to the form's recipients.
     *
     * @param  array<string,mixed> $form
     * @param  array<int,array{name:string,label:string,value:string}> $data
     * @param  array<string,mixed> $meta ip, page_url, reply_to
     * @return array{0:bool,1:string} [sent, error for the administrator]
     */
    public static function sendRequest(array $form, array $data, array $meta): array
    {
        $recipients = self::recipients((string)($form['recipients'] ?? ''));
        if ($recipients === []) {
            return [false, 'The form has no valid recipient.'];
        }

        // Subject: single line, no header injection, bounded.
        $map     = self::map($form, $data, $meta);
        $subject = self::fill((string)($form['subject'] ?? ''), $map, false);
        $subject = trim((string)preg_replace('/[\r\n\t]+/', ' ', $subject));
        $subject = mb_substr($subject, 0, 200) ?: ('Contact form: ' . $form['name']);

        $textTpl = (string)($form['body'] ?? '') !== '' ? (string)$form['body'] : '[all_fields]';
        $text    = self::fill($textTpl, $map, false);
        $html    = self::fill($textTpl, $map, true);

        return self::deliver($recipients, $subject, $html, $text, $meta['reply_to'] ?? null);
    }

    /** @return array{0:bool,1:string} */
    public static function sendTest(string $to): array
    {
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return [false, 'Invalid recipient address.'];
        }
        $site = (string)Settings::get('site_name', 'FederCMS');
        $text = "This is a test message from the contact form module of {$site}.\nIf you can read it, the mail settings work.";
        return self::deliver([$to], 'Contact form test - ' . $site, nl2br(e($text), false), $text, null);
    }

    /**
     * @param  array<int,string>       $to
     * @param  array{0:string,1:string}|null $replyTo [address, name]
     * @return array{0:bool,1:string}
     */
    private static function deliver(array $to, string $subject, string $html, string $text, ?array $replyTo): array
    {
        if (!self::available()) {
            return [false, 'PhpMailer folder not found: expected ' . CF_PHPMAILER_DIR . '/src/PHPMailer.php'];
        }
        include_once CF_PHPMAILER_DIR . '/src/Exception.php';
        include_once CF_PHPMAILER_DIR . '/src/PHPMailer.php';
        include_once CF_PHPMAILER_DIR . '/src/SMTP.php';

        $cfg = CfData::config();
        if (filter_var((string)$cfg['from_email'], FILTER_VALIDATE_EMAIL) === false) {
            return [false, 'Sender address missing: set it under Contact forms > Configuration.'];
        }

        try {
            $mail = new PHPMailer(true);
            $mail->CharSet  = 'UTF-8';
            $mail->XMailer  = ' ';
            $mail->Timeout  = max(5, (int)$cfg['smtp_timeout']);

            if ($cfg['transport'] === 'smtp') {
                if (trim((string)$cfg['smtp_host']) === '') {
                    return [false, 'SMTP host missing: set it under Contact forms > Configuration.'];
                }
                $mail->isSMTP();
                $mail->Host       = (string)$cfg['smtp_host'];
                $mail->Port       = (int)$cfg['smtp_port'];
                $mail->SMTPAuth   = !empty($cfg['smtp_auth']);
                $mail->Username   = (string)$cfg['smtp_user'];
                $mail->Password   = (string)$cfg['smtp_pass'];
                $mail->SMTPSecure = match ((string)$cfg['smtp_secure']) {
                    'ssl'   => PHPMailer::ENCRYPTION_SMTPS,
                    'tls'   => PHPMailer::ENCRYPTION_STARTTLS,
                    default => '',
                };
                $mail->SMTPAutoTLS = ((string)$cfg['smtp_secure'] !== '');
            } else {
                $mail->isMail();
            }

            // The sender is always the configured account (never visitor input),
            // so SPF/DMARC keep passing and nobody can forge the From header.
            $mail->setFrom((string)$cfg['from_email'], self::headerText((string)$cfg['from_name']));
            $mail->Sender = (string)$cfg['from_email'];

            foreach ($to as $address) {
                $mail->addAddress($address);
            }
            if ($replyTo !== null && filter_var($replyTo[0], FILTER_VALIDATE_EMAIL) !== false) {
                $mail->addReplyTo($replyTo[0], self::headerText($replyTo[1]));
            }

            $mail->Subject = $subject;
            $mail->isHTML(true);
            $mail->Body    = $html;
            $mail->AltBody = $text;
            $mail->send();
            return [true, ''];
        } catch (MailException $ex) {
            error_log('[FederCMS contact] mail failed: ' . $ex->getMessage());
            return [false, $ex->getMessage()];
        } catch (Throwable $ex) {
            error_log('[FederCMS contact] mail error: ' . $ex->getMessage());
            return [false, $ex->getMessage()];
        }
    }

    /** @return array<int,string> valid, unique addresses (max 5) */
    public static function recipients(string $list): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', $list) ?: [] as $address) {
            $address = trim($address);
            if ($address !== '' && filter_var($address, FILTER_VALIDATE_EMAIL) !== false
                && !in_array(strtolower($address), array_map('strtolower', $out), true)) {
                $out[] = $address;
            }
        }
        return array_slice($out, 0, 5);
    }

    /** Display names go into headers: strip line breaks and angle brackets. */
    private static function headerText(string $s): string
    {
        return trim((string)preg_replace('/[\x00-\x1F\x7F<>"]+/', ' ', $s));
    }
}
