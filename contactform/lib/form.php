<?php
/**
 * Contact form module - public side: submission handling and HTML output.
 */

declare(strict_types=1);

if (!defined('CMS_ROOT')) {
    http_response_code(403);
    exit;
}

/* =========================================================================
 * SUBMISSION
 * ====================================================================== */

final class CfHandler
{
    /**
     * Process a POST for $form.
     *
     * @param  array<string,mixed> $form
     * @param  array<string,mixed> $post
     * @return array{ok:bool,message:string,errors:array<string,string>,values:array<string,mixed>}
     */
    public static function submit(array $form, array $post): array
    {
        $cfg  = CfData::config();
        $slug = (string)$form['slug'];

        $fail = static fn(string $key, array $errors = [], array $values = []): array => [
            'ok' => false, 'message' => CfMsg::get($key), 'errors' => $errors, 'values' => $values,
        ];

        // 1. Signed token + time trap, same-site request.
        $token = is_string($post['cf_token'] ?? null) ? $post['cf_token'] : '';
        $check = CfGuard::checkToken($slug, $token, $cfg);
        if ($check === 'fast') {
            return $fail('too_fast');
        }
        if ($check !== 'ok' || !CfGuard::sameSite()) {
            return $fail('expired');
        }

        $ip   = CfGuard::ip();
        $meta = [
            'ip'       => $ip,
            'page_url' => self::pageUrl(),
            'reply_to' => null,
        ];

        // 2. Rate limit (counted before anything else is evaluated).
        if (!CfGuard::allow((int)$form['id'], $cfg)) {
            return $fail('rate');
        }

        // 3. Honeypot: bots tick it. They get a normal looking answer.
        if (isset($post['cf_confirm'])) {
            self::log($form, [], $meta, 'spam', 'honeypot');
            return ['ok' => true, 'message' => '', 'errors' => [], 'values' => []];
        }

        // 4. Read, sanitise and validate every field.
        $raw = (is_array($post['cf'] ?? null) && is_array($post['cf'][$slug] ?? null)) ? $post['cf'][$slug] : [];
        $data    = [];   // ordered list stored in the log / used by the mail
        $display = [];   // name => string
        $keep    = [];   // name => value to refill the form
        $errors  = [];

        foreach ((array)$form['fields'] as $f) {
            [$disp, $value, $error] = self::field($f, $raw[$f['name']] ?? null);
            $display[$f['name']] = $disp;
            $keep[$f['name']]    = $value;
            $data[] = ['name' => (string)$f['name'], 'label' => (string)$f['label'], 'value' => $disp];
            if ($error !== null) {
                $errors[$f['name']] = $error;
            }
            if ($error === null && $disp !== '' && $meta['reply_to'] === null && $f['type'] === 'email') {
                $meta['reply_to'] = [$disp, ''];
            }
        }
        if ($meta['reply_to'] !== null) {
            $meta['reply_to'][1] = self::visitorName($form, $display);
        }

        // 5. Forbidden terms / link flood on every value.
        $reason = CfGuard::spamReason($form, $display);
        if ($reason !== null) {
            self::log($form, $data, $meta, 'spam', $reason);
            return $fail('spam', [], $keep);
        }

        if ($errors !== []) {
            return $fail('form_errors', $errors, $keep);
        }

        // 6. Record first, then send: a crash while mailing never loses the request.
        $logged = self::log($form, $data, $meta, 'pending', '');
        [$sent, $error] = CfMail::sendRequest($form, $data, $meta);
        if ($logged !== null) {
            try {
                CfData::updateRequest((int)$logged['id'], [
                    'status'     => $sent ? 'sent' : 'mail_error',
                    'mail_error' => $sent ? '' : mb_substr($error, 0, 500),
                ]);
            } catch (Throwable $ex) {
                error_log('[FederCMS contact] cannot update request log: ' . $ex->getMessage());
            }
        }
        if (!$sent) {
            return $fail('send_error', [], $keep);
        }
        return ['ok' => true, 'message' => '', 'errors' => [], 'values' => []];
    }

    /**
     * Validate one field.
     *
     * @param  array<string,mixed> $f
     * @return array{0:string,1:string|array<int,string>,2:string|null} [display, value to refill, error]
     */
    private static function field(array $f, mixed $in): array
    {
        $type     = (string)$f['type'];
        $required = !empty($f['required']);
        $options  = (array)($f['options'] ?? []);
        $max      = (int)($f['maxlength'] ?? 0);
        $max      = min(CfFields::hardMax($type), $max > 0 ? $max : CfFields::defaultMax($type));
        $reqErr   = $required ? CfMsg::get('required') : null;

        if ($type === 'checkboxes') {
            if ($in !== null && !is_array($in)) {
                return ['', [], CfMsg::get('invalid')];
            }
            $picked = [];
            foreach ((array)$in as $v) {
                if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) {
                    return ['', [], CfMsg::get('invalid')];
                }
                $v = CfText::clean($v, false);
                if ($v === '') {
                    continue;
                }
                if (!in_array($v, $options, true)) {
                    return ['', [], CfMsg::get('option')];
                }
                $picked[$v] = true;
            }
            $list = array_values(array_filter($options, static fn($o) => isset($picked[$o])));
            return [implode(', ', $list), $list, $list === [] ? $reqErr : null];
        }

        if ($in !== null && !is_string($in)) {
            return ['', '', CfMsg::get('invalid')];
        }
        $s = (string)$in;
        if (!mb_check_encoding($s, 'UTF-8')) {
            return ['', '', CfMsg::get('invalid')];
        }
        $s = CfText::clean($s, $type === 'textarea');

        if ($type === 'checkbox') {
            return $s === '1' ? [CfMsg::get('yes'), '1', null] : ['', '', $reqErr];
        }
        if ($s === '') {
            return ['', '', $reqErr];
        }
        if (mb_strlen($s) > $max) {
            return [$s, $s, sprintf(CfMsg::get('too_long'), $max)];
        }

        $error = match ($type) {
            'email'  => (filter_var($s, FILTER_VALIDATE_EMAIL) === false) ? CfMsg::get('email') : null,
            'tel'    => preg_match('/^[+(]?[0-9][0-9 ()\-.\/]{3,29}$/', $s) !== 1 ? CfMsg::get('tel') : null,
            'url'    => (filter_var($s, FILTER_VALIDATE_URL) === false || preg_match('~^https?://~i', $s) !== 1)
                            ? CfMsg::get('url') : null,
            'number' => preg_match('/^-?\d+(?:[.,]\d+)?$/', $s) !== 1 ? CfMsg::get('number') : null,
            'date'   => self::validDate($s) ? null : CfMsg::get('date'),
            'select', 'radio' => in_array($s, $options, true) ? null : CfMsg::get('option'),
            default  => null,
        };

        $pattern = (string)($f['regex'] ?? '');
        if ($error === null && $pattern !== '' && !in_array($type, CfFields::CHOICE_TYPES, true)
            && @preg_match(CfText::regex($pattern), $s) !== 1) {
            $error = CfMsg::get('invalid');
        }

        return [$s, $s, $error];
    }

    /**
     * Text fields recognised by their name as the visitor's name, mapped to the
     * HTML autocomplete token: "nome" + "cognome" become given-name +
     * family-name; a lone "nome" (e.g. labelled "Nome e cognome") stays "name".
     *
     * @param  array<int,array<string,mixed>> $fields
     * @return array<string,string> field name => autocomplete token, in form order
     */
    public static function nameRoles(array $fields): array
    {
        static $given  = ['nome', 'first_name', 'firstname', 'given_name', 'vorname'];
        static $family = ['cognome', 'last_name', 'lastname', 'surname', 'family_name', 'nachname'];
        static $full   = ['name', 'full_name', 'fullname', 'nome_cognome', 'nominativo'];

        $roles     = [];
        $hasFamily = false;
        foreach ($fields as $f) {
            if ((string)($f['type'] ?? '') !== 'text') {
                continue;
            }
            $n = strtolower((string)($f['name'] ?? ''));
            if (in_array($n, $family, true)) {
                $roles[$n] = 'family-name';
                $hasFamily = true;
            } elseif (in_array($n, $given, true)) {
                $roles[$n] = 'given-name';
            } elseif (in_array($n, $full, true)) {
                $roles[$n] = 'name';
            }
        }
        if (!$hasFamily) {
            $roles = array_map(static fn(string $r): string => $r === 'given-name' ? 'name' : $r, $roles);
        }
        return $roles;
    }

    /**
     * Display name for Reply-To: the name fields joined in form order; without
     * any, the first filled text field (the old behaviour).
     *
     * @param array<string,mixed>  $form
     * @param array<string,string> $display
     */
    private static function visitorName(array $form, array $display): string
    {
        $parts = [];
        foreach (array_keys(self::nameRoles((array)$form['fields'])) as $n) {
            if (($display[$n] ?? '') !== '') {
                $parts[] = $display[$n];
            }
        }
        if ($parts === []) {
            foreach ((array)$form['fields'] as $f) {
                if ($f['type'] === 'text' && ($display[$f['name']] ?? '') !== '') {
                    $parts[] = $display[$f['name']];
                    break;
                }
            }
        }
        return mb_substr(implode(' ', $parts), 0, 80);
    }

    private static function validDate(string $s): bool
    {
        $d = DateTime::createFromFormat('!Y-m-d', $s);
        return $d !== false && $d->format('Y-m-d') === $s;
    }

    private static function pageUrl(): string
    {
        $page = cms_current_page();
        return $page !== null ? cms_page_abs_url($page) : '';
    }

    /**
     * Add a row to the request log. Never throws: a log failure must not stop the mail.
     *
     * @param  array<string,mixed> $form
     * @param  array<int,array{name:string,label:string,value:string}> $data
     * @param  array<string,mixed> $meta
     * @return array<string,mixed>|null
     */
    private static function log(array $form, array $data, array $meta, string $status, string $reason): ?array
    {
        try {
            $cfg = CfData::config();
            $ua  = CfText::clean((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), false);
            return CfData::addRequest([
                'form_id'    => (int)$form['id'],
                'form_slug'  => (string)$form['slug'],
                'form_name'  => (string)$form['name'],
                'status'     => $status,
                'reason'     => $reason,
                'mail_error' => '',
                'ip'         => !empty($cfg['store_ip']) ? CfGuard::maskIp((string)$meta['ip']) : '',
                'user_agent' => mb_substr($ua, 0, 200),
                'page_url'   => (string)$meta['page_url'],
                'data'       => $data,
                'is_read'    => false,
            ], (int)$cfg['max_requests']);
        } catch (Throwable $ex) {
            error_log('[FederCMS contact] cannot log request: ' . $ex->getMessage());
            return null;
        }
    }
}

/* =========================================================================
 * HTML OUTPUT
 *
 * No styling is shipped. Every element carries BEM style classes (cf__*) and
 * the administrator can add classes to the form and to every field.
 * ====================================================================== */

final class CfRenderer
{
    /** Keep only safe class tokens. */
    public static function classes(string $s): string
    {
        $out = [];
        foreach (preg_split('/\s+/', trim($s)) ?: [] as $c) {
            if ($c !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_-]*$/', $c) === 1) {
                $out[] = $c;
            }
        }
        return implode(' ', array_unique($out));
    }

    /**
     * @param array<string,mixed> $form
     * @param array{sent:bool,message:string,errors:array<string,string>,values:array<string,mixed>} $state
     * @param array<string,mixed> $opts class
     */
    public static function render(array $form, array $state, array $opts = []): string
    {
        $slug = (string)$form['slug'];
        $root = trim('cf cf--' . $slug . ' ' . self::classes((string)($form['css_class'] ?? ''))
            . ' ' . self::classes((string)($opts['class'] ?? '')));
        $id   = 'cf-' . $slug;

        if ($state['sent']) {
            $thanks = trim((string)($form['success_message'] ?? '')) !== ''
                ? (string)$form['success_message'] : CfMsg::get('thanks');
            return '<div class="' . e($root) . ' cf--sent" id="' . e($id) . '">'
                . '<div class="cf__status cf__status--success" role="status">' . nl2br(e($thanks), false) . '</div>'
                . '</div>';
        }

        $cfg    = CfData::config();
        $page   = cms_current_page();
        $action = $page !== null ? cms_page_url($page) : '';

        $h  = '<div class="' . e($root) . ($state['errors'] !== [] || $state['message'] !== '' ? ' cf--invalid' : '')
            . '" id="' . e($id) . '">' . "\n";
        if ($state['message'] !== '') {
            $h .= '<div class="cf__status cf__status--error" role="alert">' . e($state['message']) . '</div>' . "\n";
        }
        $h .= '<form class="cf__form" method="post" action="' . e($action . '#' . $id) . '" accept-charset="UTF-8">' . "\n";
        $h .= '<input type="hidden" name="cf_form" value="' . e($slug) . '">' . "\n";
        $h .= '<input type="hidden" name="cf_token" value="' . e(CfGuard::token($slug, $cfg)) . '">' . "\n";

        $roles = CfHandler::nameRoles((array)$form['fields']);
        foreach ((array)$form['fields'] as $f) {
            $h .= self::field($slug, $f, $state['values'][$f['name']] ?? null, $state['errors'][$f['name']] ?? null,
                $roles[$f['name']] ?? '');
        }

        // Honeypot checkbox: moved off-screen (not display:none, which bots detect),
        // hidden from assistive technology and from keyboard navigation.
        $h .= '<div class="cf__hp" aria-hidden="true" style="position:absolute;left:-10000px;top:auto;width:1px;height:1px;overflow:hidden">'
            . '<label>' . e(CfMsg::get('hp_label')) . ' <input type="checkbox" name="cf_confirm" value="1" tabindex="-1" autocomplete="off"></label>'
            . '</div>' . "\n";

        $label = trim((string)($form['submit_label'] ?? '')) !== '' ? (string)$form['submit_label'] : CfMsg::get('submit');
        $h .= '<div class="cf__actions"><button type="submit" class="cf__submit">' . e($label) . '</button></div>' . "\n";
        $h .= '</form>' . "\n</div>";
        return $h;
    }

    /** @param array<string,mixed> $f */
    private static function field(string $slug, array $f, mixed $value, ?string $error, string $autocomplete = ''): string
    {
        $type  = (string)$f['type'];
        $name  = (string)$f['name'];
        $id    = 'cf-' . $slug . '-' . $name;
        $req   = !empty($f['required']);
        $label = (string)$f['label'];
        $help  = trim((string)($f['help'] ?? ''));
        $input = 'cf[' . $slug . '][' . $name . ']';

        $cls = 'cf__field cf__field--' . $type . ($req ? ' cf__field--required' : '')
            . ($error !== null ? ' cf__field--error' : '');
        $extra = self::classes((string)($f['css_class'] ?? ''));
        if ($extra !== '') {
            $cls .= ' ' . $extra;
        }

        $describedBy = [];
        if ($help !== '') {
            $describedBy[] = $id . '-help';
        }
        if ($error !== null) {
            $describedBy[] = $id . '-error';
        }
        $common = ($req ? ' required aria-required="true"' : '')
            . ($error !== null ? ' aria-invalid="true"' : '')
            . ($describedBy !== [] ? ' aria-describedby="' . e(implode(' ', $describedBy)) . '"' : '');
        $mark = $req ? ' <span class="cf__req" aria-hidden="true">*</span>' : '';

        $helpHtml  = $help !== '' ? '<p class="cf__help" id="' . e($id . '-help') . '">' . e($help) . '</p>' : '';
        $errorHtml = $error !== null ? '<p class="cf__error" id="' . e($id . '-error') . '">' . e($error) . '</p>' : '';

        /* ---- groups: fieldset + legend ---- */
        if ($type === 'radio' || $type === 'checkboxes') {
            $multi = $type === 'checkboxes';
            $h  = '<fieldset class="' . e($cls) . '"' . ($describedBy !== [] ? ' aria-describedby="' . e(implode(' ', $describedBy)) . '"' : '') . '>';
            $h .= '<legend class="cf__label">' . e($label) . $mark . '</legend>';
            $h .= '<div class="cf__options">';
            foreach ((array)$f['options'] as $i => $opt) {
                $checked = $multi ? in_array($opt, (array)$value, true) : ((string)$value === $opt);
                $oid = $id . '-' . ($i + 1);
                $h .= '<label class="cf__option" for="' . e($oid) . '"><input class="cf__input cf__input--' . $type . '" type="'
                    . ($multi ? 'checkbox' : 'radio') . '" id="' . e($oid) . '" name="' . e($input . ($multi ? '[]' : ''))
                    . '" value="' . e($opt) . '"' . ($checked ? ' checked' : '')
                    . ($req && !$multi ? ' required' : '') . '> <span class="cf__option-label">' . e($opt) . '</span></label>';
            }
            return $h . '</div>' . $helpHtml . $errorHtml . '</fieldset>' . "\n";
        }

        /* ---- single checkbox ---- */
        if ($type === 'checkbox') {
            return '<div class="' . e($cls) . '"><label class="cf__option" for="' . e($id) . '"><input class="cf__input cf__input--checkbox" type="checkbox" id="'
                . e($id) . '" name="' . e($input) . '" value="1"' . ((string)$value === '1' ? ' checked' : '') . $common
                . '> <span class="cf__option-label">' . e($label) . $mark . '</span></label>' . $helpHtml . $errorHtml . '</div>' . "\n";
        }

        $h = '<div class="' . e($cls) . '"><label class="cf__label" for="' . e($id) . '">' . e($label) . $mark . '</label>';
        $max = (int)($f['maxlength'] ?? 0);
        $max = min(CfFields::hardMax($type), $max > 0 ? $max : CfFields::defaultMax($type));
        $ph  = trim((string)($f['placeholder'] ?? ''));
        $phAttr = $ph !== '' ? ' placeholder="' . e($ph) . '"' : '';
        $val = is_string($value) ? $value : '';

        if ($type === 'textarea') {
            $h .= '<textarea class="cf__input cf__input--textarea" id="' . e($id) . '" name="' . e($input) . '" rows="6" maxlength="'
                . $max . '"' . $phAttr . $common . '>' . e($val) . '</textarea>';
        } elseif ($type === 'select') {
            $h .= '<select class="cf__input cf__input--select" id="' . e($id) . '" name="' . e($input) . '"' . $common . '>';
            $h .= '<option value="">' . e($ph !== '' ? $ph : '') . '</option>';
            foreach ((array)$f['options'] as $opt) {
                $h .= '<option value="' . e($opt) . '"' . ($val === $opt ? ' selected' : '') . '>' . e($opt) . '</option>';
            }
            $h .= '</select>';
        } else {
            [$htmlType, $extraAttrs] = match ($type) {
                'email'  => ['email', ' autocomplete="email"'],
                'tel'    => ['tel', ' autocomplete="tel" inputmode="tel"'],
                'url'    => ['url', ' inputmode="url"'],
                'number' => ['text', ' inputmode="decimal"'],
                'date'   => ['date', ''],
                default  => ['text', $autocomplete !== '' ? ' autocomplete="' . e($autocomplete) . '"' : ''],
            };
            $h .= '<input class="cf__input cf__input--' . $type . '" type="' . $htmlType . '" id="' . e($id) . '" name="' . e($input)
                . '" value="' . e($val) . '"' . ($type === 'date' ? '' : ' maxlength="' . $max . '"') . $phAttr . $extraAttrs . $common . '>';
        }
        return $h . $helpHtml . $errorHtml . '</div>' . "\n";
    }
}

/* =========================================================================
 * PUBLIC API (used inside page code)
 * ====================================================================== */

/** Return the HTML of a form; handles the POST when the form was submitted. */
function cms_contact_form_html(string $slug, array $opts = []): string
{
    try {
        $form = CfData::formBySlug($slug);
        if ($form === null || empty($form['active'])) {
            return '<!-- contact form "' . e($slug) . '" is not available -->';
        }

        $state = ['sent' => false, 'message' => '', 'errors' => [], 'values' => []];
        $isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

        if ($isPost && ($_POST['cf_form'] ?? null) === $slug) {
            $result = CfHandler::submit($form, $_POST);
            if ($result['ok']) {
                // Post / redirect / get: a reload never sends the form twice.
                $page = cms_current_page();
                if ($page !== null && !headers_sent()) {
                    CfGuard::setSentCookie($slug, CfData::config());
                    while (ob_get_level() > 0) {
                        ob_end_clean();
                    }
                    header('Location: ' . cms_page_url($page) . '#cf-' . $slug, true, 303);
                    exit;
                }
                $state['sent'] = true;
            } else {
                $state['message'] = $result['message'];
                $state['errors']  = $result['errors'];
                $state['values']  = $result['values'];
            }
        } elseif (!$isPost && isset($_COOKIE['cf_sent']) && CfGuard::consumeSentCookie($slug, CfData::config())) {
            $state['sent'] = true;
        }

        return CfRenderer::render($form, $state, $opts);
    } catch (Throwable $ex) {
        error_log('[FederCMS contact] ' . $ex->getMessage() . ' in ' . $ex->getFile() . ':' . $ex->getLine());
        return '<!-- contact form unavailable -->';
    }
}

/** Print a form: <?php cms_contact_form('contact'); ?> */
function cms_contact_form(string $slug, array $opts = []): void
{
    echo cms_contact_form_html($slug, $opts);
}
