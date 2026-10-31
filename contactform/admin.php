<?php
/**
 * Contact form module - backend section ("Contact forms").
 *
 * Loaded by backend.php through three one-line hooks (menu link, action
 * dispatch, view switch). Everything else lives in this folder.
 */

declare(strict_types=1);

if (!defined('CMS_ROOT')) {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/embed.php';

const CF_ADMIN_PER_PAGE = 30;

/* =========================================================================
 * ACTIONS (POST) AND CSV DOWNLOAD
 * ====================================================================== */

/** Called by backend.php after authentication, before any output. */
function cf_admin_dispatch(): void
{
    $action = (string)($_POST['action'] ?? '');

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && str_starts_with($action, 'contact_')) {
        b_check_csrf();
        try {
            switch ($action) {
                case 'contact_save_form':
                    cf_admin_action_save_form();
                    break;
                case 'contact_delete_form':
                    $id = b_int('id');
                    $f  = CfData::form($id);
                    if ($f !== null && CfData::deleteForm($id)) {
                        b_flash('ok', 'Form "' . $f['name'] . '" deleted. Its requests were kept in the log.');
                    }
                    b_redirect(['p' => 'contact']);
                    break;
                case 'contact_duplicate_form':
                    cf_admin_action_duplicate_form();
                    break;
                case 'contact_delete_requests':
                    $ids = array_map('intval', is_array($_POST['ids'] ?? null) ? $_POST['ids'] : []);
                    $n   = $ids === [] ? 0 : CfData::deleteRequests($ids);
                    b_flash('ok', $n . ' request(s) deleted.');
                    b_redirect(['p' => 'contact', 'view' => 'requests']);
                    break;
                case 'contact_delete_spam':
                    b_flash('ok', CfData::deleteSpamRequests() . ' spam request(s) deleted.');
                    b_redirect(['p' => 'contact', 'view' => 'requests']);
                    break;
                case 'contact_save_config':
                    cf_admin_action_save_config();
                    break;
                case 'contact_send_test':
                    [$ok, $err] = CfMail::sendTest(b_str('to'));
                    b_flash($ok ? 'ok' : 'err', $ok ? 'Test message sent to ' . b_str('to') . '.' : 'Test failed: ' . $err);
                    b_redirect(['p' => 'contact', 'view' => 'config']);
                    break;
            }
        } catch (RuntimeException $ex) {
            error_log('[FederCMS contact] ' . $ex->getMessage());
            b_flash('err', $ex->getMessage());
            b_redirect(['p' => 'contact']);
        }
        return;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'GET' && b_get('p') === 'contact' && b_get('view') === 'export') {
        cf_admin_export_csv();
    }
}

/** @return array<int,string> */
function cf_admin_placeholder_names(array $fields): array
{
    return array_map(static fn(array $f): string => (string)$f['name'], $fields);
}

/**
 * Turn the posted form into a row. Never fails: problems are returned so the
 * editor can be shown again with what the administrator typed.
 *
 * @param  array<string,mixed> $post
 * @return array{0:array<string,mixed>,1:array<int,string>,2:array<int,string>} [row, errors, warnings]
 */
function cf_admin_parse_form(array $post): array
{
    $errors   = [];
    $warnings = [];
    $str = static function (mixed $v, int $max = 255): string {
        return is_string($v) ? mb_substr(trim($v), 0, $max) : '';
    };
    $text = static function (mixed $v, int $max): string {
        return is_string($v) ? mb_substr(trim(str_replace(["\r\n", "\r"], "\n", $v)), 0, $max) : '';
    };

    $id   = (int)($post['id'] ?? 0);
    $name = $str($post['name'] ?? '', 120);
    if ($name === '') {
        $errors[] = 'The form name is required.';
    }

    $slug = strtolower($str($post['slug'] ?? '', 40));
    if ($slug === '') {
        $slug = mb_substr(cms_slug($name), 0, 40);
    }
    if (preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $slug) !== 1) {
        $errors[] = 'The identifier may only contain lowercase letters, digits and hyphens.';
    } elseif (CfData::slugExists($slug, $id)) {
        $errors[] = 'Another form already uses the identifier "' . $slug . '".';
    }

    /* ---- fields ---- */
    $fields = [];
    $names  = [];
    $input  = is_array($post['fields'] ?? null) ? $post['fields'] : [];
    foreach ($input as $in) {
        if (!is_array($in)) {
            continue;
        }
        $label = $str($in['label'] ?? '', 150);
        $type  = $str($in['type'] ?? 'text', 20);
        $key   = strtolower($str($in['name'] ?? '', 40));
        if ($label === '' && $key === '') {
            continue; // an untouched row
        }
        $pos = count($fields) + 1;
        if ($label === '') {
            $errors[] = "Field #{$pos}: the label is required.";
        }
        if (!isset(CfFields::TYPES[$type])) {
            $errors[] = "Field #{$pos}: unknown type.";
            $type = 'text';
        }
        if ($key === '') {
            $key = CfText::fieldName($label);
        }
        if (!CfText::isValidName($key)) {
            $errors[] = "Field #{$pos}: the name \"{$key}\" must start with a letter and use only a-z, 0-9 and _ (max 40).";
        } elseif (in_array($key, CF_RESERVED_NAMES, true)) {
            $errors[] = "Field #{$pos}: \"{$key}\" is a reserved name.";
        } elseif (isset($names[$key])) {
            $errors[] = "Field #{$pos}: the name \"{$key}\" is used twice.";
        }
        $names[$key] = true;

        $options = [];
        if (in_array($type, CfFields::CHOICE_TYPES, true)) {
            $options = array_slice(CfText::lines($text($in['options'] ?? '', 10000)), 0, 100);
            foreach ($options as $o) {
                if (mb_strlen($o) > 100) {
                    $errors[] = "Field #{$pos}: an option is longer than 100 characters.";
                    break;
                }
            }
            if ($options === []) {
                $errors[] = "Field #{$pos}: add at least one option (one per line).";
            }
        }

        $regex = $str($in['regex'] ?? '', 300);
        if ($regex !== '' && !CfText::regexIsValid($regex)) {
            $errors[] = "Field #{$pos}: the regular expression is not valid.";
        }

        $max = max(0, min(CfFields::hardMax($type), (int)($in['maxlength'] ?? 0)));

        $fields[] = [
            'name'        => $key,
            'label'       => $label,
            'type'        => $type,
            'required'    => !empty($in['required']),
            'maxlength'   => $max,
            'placeholder' => $str($in['placeholder'] ?? '', 150),
            'regex'       => $regex,
            'options'     => $options,
            'css_class'   => CfRenderer::classes($str($in['css_class'] ?? '', 200)),
            'help'        => $str($in['help'] ?? '', 300),
        ];
    }
    if ($fields === []) {
        $errors[] = 'Add at least one field.';
    }
    if (count($fields) > 40) {
        $errors[] = 'A form can have at most 40 fields.';
    }

    /* ---- delivery ---- */
    $recipientsRaw = $str($post['recipients'] ?? '', 500);
    foreach (preg_split('/[\s,;]+/', $recipientsRaw) ?: [] as $addr) {
        if ($addr !== '' && filter_var($addr, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'Invalid recipient address: ' . $addr;
        }
    }
    $recipients = CfMail::recipients($recipientsRaw);
    if ($recipients === []) {
        $errors[] = 'Add at least one recipient email address.';
    }
    $subject = preg_replace('/[\r\n\t]+/', ' ', $str($post['subject'] ?? '', 200));
    $body    = $text($post['body'] ?? '', 5000);

    $known = array_merge(array_keys($names), array_diff(CF_RESERVED_NAMES, ['all_fields_html']));
    preg_match_all('/\[([a-z][a-z0-9_]{0,39})\]/', $subject . ' ' . $body, $m);
    $unknown = array_values(array_diff(array_unique($m[1]), $known));
    if ($unknown !== []) {
        $warnings[] = 'Unknown placeholders (they will be empty in the email): [' . implode('], [', $unknown) . ']';
    }

    $terms = CfText::lines($text($post['spam_terms'] ?? '', 20000));

    $row = [
        'id'              => $id,
        'name'            => $name,
        'slug'            => $slug,
        'active'          => !empty($post['active']),
        'css_class'       => CfRenderer::classes($str($post['css_class'] ?? '', 200)),
        'submit_label'    => $str($post['submit_label'] ?? '', 60),
        'fields'          => $fields,
        'recipients'      => implode(', ', $recipients),
        'subject'         => $subject,
        'body'            => $body,
        'spam_terms'      => implode("\n", array_slice($terms, 0, 500)),
        'max_links'       => max(0, min(50, (int)($post['max_links'] ?? 0))),
        'success_message' => $text($post['success_message'] ?? '', 1000),
    ];
    return [$row, $errors, $warnings];
}

function cf_admin_action_save_form(): void
{
    [$row, $errors, $warnings] = cf_admin_parse_form($_POST);

    if ($errors !== []) {
        foreach ($errors as $e) {
            b_flash('err', $e);
        }
        $_SESSION['cf_draft'] = $row;
        b_redirect(['p' => 'contact', 'view' => 'form'] + ($row['id'] > 0 ? ['id' => $row['id']] : []));
    }

    $saved = CfData::saveForm($row);
    foreach ($warnings as $w) {
        b_flash('warn', $w);
    }
    b_flash('ok', 'Form "' . $saved['name'] . '" saved.');
    b_redirect(['p' => 'contact', 'view' => 'form', 'id' => $saved['id']]);
}

function cf_admin_action_duplicate_form(): void
{
    $src = CfData::form(b_int('id'));
    if ($src === null) {
        b_redirect(['p' => 'contact']);
    }
    $slug = (string)$src['slug'];
    for ($n = 2; CfData::slugExists(mb_substr($slug, 0, 34) . '-' . $n); $n++) {
    }
    $copy = $src;
    unset($copy['id'], $copy['created_at']);
    $copy['name']   = $src['name'] . ' (copy)';
    $copy['slug']   = mb_substr($slug, 0, 34) . '-' . $n;
    $copy['active'] = false;
    $saved = CfData::saveForm($copy);
    b_flash('ok', 'Form duplicated. The copy is inactive until you enable it.');
    b_redirect(['p' => 'contact', 'view' => 'form', 'id' => $saved['id']]);
}

function cf_admin_action_save_config(): void
{
    $cur    = CfData::config();
    $errors = [];
    $int = static function (string $k, int $min, int $max, int $def): int {
        $v = isset($_POST[$k]) && is_numeric($_POST[$k]) ? (int)$_POST[$k] : $def;
        return max($min, min($max, $v));
    };

    $transport = b_str('transport') === 'mail' ? 'mail' : 'smtp';
    $secure    = in_array(b_str('smtp_secure'), ['tls', 'ssl'], true) ? b_str('smtp_secure') : '';
    $host      = b_str('smtp_host');
    if ($host !== '' && preg_match('/^[A-Za-z0-9.\-]+$|^\[[0-9a-fA-F:]+\]$/', $host) !== 1) {
        $errors[] = 'The SMTP host is not valid.';
        $host = (string)$cur['smtp_host'];
    }
    $from = b_str('from_email');
    if ($from !== '' && filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
        $errors[] = 'The sender address is not valid.';
        $from = (string)$cur['from_email'];
    }
    $user = b_str('smtp_user');
    $pass = (string)$cur['smtp_pass'];
    if (b_bool('clear_pass')) {
        $pass = '';
    } elseif (isset($_POST['smtp_pass']) && is_string($_POST['smtp_pass']) && $_POST['smtp_pass'] !== '') {
        $pass = $_POST['smtp_pass'];
    }

    CfData::saveConfig([
        'transport'      => $transport,
        'smtp_host'      => $host,
        'smtp_port'      => $int('smtp_port', 1, 65535, 587),
        'smtp_secure'    => $secure,
        'smtp_auth'      => b_bool('smtp_auth'),
        'smtp_user'      => $user,
        'smtp_pass'      => $pass,
        'smtp_timeout'   => $int('smtp_timeout', 5, 60, 15),
        'from_email'     => $from,
        'from_name'      => mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F<>"]+/', ' ', b_str('from_name'))), 0, 100),
        'min_seconds'    => $int('min_seconds', 0, 60, 3),
        'token_ttl_min'  => $int('token_ttl_min', 5, 10080, 720),
        'rate_ip_max'    => $int('rate_ip_max', 0, 1000, 8),
        'rate_ip_window' => $int('rate_ip_window', 60, 86400, 600),
        'rate_form_max'  => $int('rate_form_max', 0, 10000, 40),
        'max_requests'   => $int('max_requests', 100, 50000, 2000),
        'store_ip'       => b_bool('store_ip'),
    ]);

    foreach ($errors as $e) {
        b_flash('err', $e);
    }
    b_flash('ok', 'Configuration saved.');
    b_redirect(['p' => 'contact', 'view' => 'config']);
}

/* =========================================================================
 * REQUEST LIST HELPERS
 * ====================================================================== */

/** @return array<int,array<string,mixed>> */
function cf_admin_filtered_requests(): array
{
    $formId = (int)b_get('form');
    $status = b_get('status');
    return array_values(array_filter(
        CfData::requests(),
        static fn(array $r): bool => ($formId === 0 || (int)$r['form_id'] === $formId)
            && ($status === '' || ($r['status'] ?? '') === $status)
    ));
}

function cf_admin_when(string $iso): string
{
    $t = strtotime($iso);
    return $t === false ? $iso : date('Y-m-d H:i', $t);
}

/** Neutralise spreadsheet formulas (=, +, -, @) in exported cells. */
function cf_admin_csv_cell(string $v): string
{
    return ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) ? "'" . $v : $v;
}

function cf_admin_export_csv(): void
{
    $rows = array_reverse(cf_admin_filtered_requests()); // oldest first
    $cols = [];                                           // name => label
    $formId = (int)b_get('form');
    if ($formId > 0 && ($form = CfData::form($formId)) !== null) {
        foreach ((array)$form['fields'] as $f) {
            $cols[(string)$f['name']] = (string)$f['label'];
        }
    }
    foreach ($rows as $r) {
        foreach ((array)($r['data'] ?? []) as $d) {
            $cols[(string)$d['name']] ??= (string)$d['label'];
        }
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="contact-requests-' . date('Ymd-His') . '.csv"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM: Excel opens it as UTF-8
    $put = static function (array $cells) use ($out): void {
        fputcsv($out, array_map(static fn($c) => cf_admin_csv_cell((string)$c), $cells), ';', '"', '');
    };
    $put(array_merge(['ID', 'Date', 'Form', 'Status', 'Reason', 'IP', 'Page'], array_values($cols)));
    foreach ($rows as $r) {
        $values = [];
        foreach ((array)($r['data'] ?? []) as $d) {
            $values[(string)$d['name']] = (string)$d['value'];
        }
        $line = [$r['id'], cf_admin_when((string)$r['created_at']), $r['form_name'], $r['status'],
                 $r['reason'] ?? '', $r['ip'] ?? '', $r['page_url'] ?? ''];
        foreach (array_keys($cols) as $name) {
            $line[] = $values[$name] ?? '';
        }
        $put($line);
    }
    fclose($out);
    exit;
}

/* =========================================================================
 * VIEWS
 * ====================================================================== */

/** The section is entered from the sidebar link; this is the view switch. */
function cf_admin_render(): void
{
    $view = b_get('view', 'forms');
    echo '<style>
.cfa-nav{display:flex;gap:.5rem;flex-wrap:wrap;margin-bottom:1.25rem}
.cfa-badge{display:inline-block;min-width:1.4em;padding:0 .4em;margin-left:.35em;border-radius:20px;background:var(--err);color:#fff;font-size:.72rem;text-align:center}
.cfa-field{padding:1rem}
.cfa-field-head{display:flex;align-items:center;gap:.5rem;margin-bottom:.75rem}
.cfa-field-head .cfa-title{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.cfa-tag{color:var(--err);border-color:var(--err)}
.cfa-unread td{font-weight:700}
.cfa-pre{white-space:pre-wrap;word-break:break-word;margin:0;font:inherit}
.cfa-embed{width:100%}
.cfa-hidden{display:none}
</style>';

    if (!CfMail::available()) {
        echo '<p class="flash err"><strong>PhpMailer not found.</strong> Copy the library into <span class="mono">'
            . e(CF_PHPMAILER_DIR) . '/src</span>: no email can be sent until it is there.</p>';
    }
    cf_admin_nav($view);

    match ($view) {
        'form'     => cf_admin_view_form(),
        'requests' => cf_admin_view_requests(),
        'request'  => cf_admin_view_request(),
        'config'   => cf_admin_view_config(),
        default    => cf_admin_view_forms(),
    };
}

function cf_admin_nav(string $view): void
{
    $unread = count(array_filter(
        CfData::requests(),
        static fn(array $r): bool => empty($r['is_read']) && ($r['status'] ?? '') !== 'spam'
    ));
    $tabs = [
        ['forms', 'Forms', ['forms', 'form']],
        ['requests', 'Requests', ['requests', 'request']],
        ['config', 'Configuration', ['config']],
    ];
    echo '<nav class="cfa-nav" aria-label="Contact forms">';
    foreach ($tabs as [$key, $label, $views]) {
        echo '<a class="btn sm' . (in_array($view, $views, true) ? '' : ' sec') . '" href="'
            . b_link(['p' => 'contact', 'view' => $key]) . '">' . e($label);
        if ($key === 'requests' && $unread > 0) {
            echo '<span class="cfa-badge">' . $unread . '</span>';
        }
        echo '</a>';
    }
    echo '</nav>';
}

function cf_admin_embed_code(string $slug): string
{
    return "<?php include_once CMS_ROOT . '/contactform/embed.php'; cms_contact_form('" . $slug . "'); ?>";
}

/* ---- forms list ------------------------------------------------------------ */

function cf_admin_view_forms(): void
{
    $forms = CfData::forms();
    $count = [];
    foreach (CfData::requests() as $r) {
        $count[(int)$r['form_id']] = ($count[(int)$r['form_id']] ?? 0) + 1;
    }
    ?>
    <h1>Contact forms</h1>
    <p><a class="btn" href="<?= b_link(['p' => 'contact', 'view' => 'form']) ?>">New form</a></p>

    <?php if ($forms === []): ?>
        <div class="panel"><p class="muted" style="margin:0">No form yet. Create the first one.</p></div>
    <?php endif; ?>

    <?php foreach ($forms as $f): ?>
        <div class="panel">
            <div style="display:flex;gap:.75rem;align-items:center;flex-wrap:wrap">
                <strong style="font-size:1.05rem"><?= e((string)$f['name']) ?></strong>
                <span class="tag <?= !empty($f['active']) ? 'ok' : 'draft' ?>"><?= !empty($f['active']) ? 'active' : 'inactive' ?></span>
                <span class="muted"><?= count((array)$f['fields']) ?> field(s) &middot;
                    to <?= e((string)$f['recipients']) ?> &middot;
                    <a href="<?= b_link(['p' => 'contact', 'view' => 'requests', 'form' => $f['id']]) ?>"><?= (int)($count[(int)$f['id']] ?? 0) ?> request(s)</a></span>
            </div>
            <div class="field" style="margin:.75rem 0 0">
                <label>Embed code <span class="hint">paste it in the HTML+PHP of a page or block</span></label>
                <input class="cfa-embed mono" type="text" readonly value="<?= e(cf_admin_embed_code((string)$f['slug'])) ?>" onclick="this.select()">
            </div>
            <div class="actions">
                <a class="btn sm" href="<?= b_link(['p' => 'contact', 'view' => 'form', 'id' => $f['id']]) ?>">Edit</a>
                <form method="post" style="display:inline">
                    <input type="hidden" name="csrf" value="<?= e(b_csrf()) ?>">
                    <input type="hidden" name="action" value="contact_duplicate_form">
                    <input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
                    <button class="btn sm sec">Duplicate</button>
                </form>
                <form method="post" style="display:inline" onsubmit="return confirm('Delete this form? Requests already received are kept.')">
                    <input type="hidden" name="csrf" value="<?= e(b_csrf()) ?>">
                    <input type="hidden" name="action" value="contact_delete_form">
                    <input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
                    <button class="btn sm danger">Delete</button>
                </form>
            </div>
        </div>
    <?php endforeach;
}

/* ---- form editor -------------------------------------------------------------- */

/** @param array<string,mixed> $f */
function cf_admin_field_row(string $i, array $f): void
{
    $n = 'fields[' . $i . ']';
    $types = CfFields::TYPES;
    ?>
    <div class="panel cfa-field" data-row>
        <div class="cfa-field-head">
            <strong class="cfa-title"><?= e((string)($f['label'] ?? '') !== '' ? (string)$f['label'] : 'New field') ?></strong>
            <span class="tag mono" data-tag></span>
            <button type="button" class="btn sm sec" data-act="up" title="Move up" aria-label="Move up">&uarr;</button>
            <button type="button" class="btn sm sec" data-act="down" title="Move down" aria-label="Move down">&darr;</button>
            <button type="button" class="btn sm danger" data-act="remove" title="Remove field" aria-label="Remove field">&times;</button>
        </div>
        <div class="row">
            <div class="field"><label>Label
                <input type="text" name="<?= e($n) ?>[label]" value="<?= e((string)($f['label'] ?? '')) ?>" maxlength="150" data-label></label></div>
            <div class="field"><label>Name <span class="hint">used as [name] in the email</span>
                <input type="text" name="<?= e($n) ?>[name]" value="<?= e((string)($f['name'] ?? '')) ?>" maxlength="40" pattern="[a-z][a-z0-9_]*" data-name></label></div>
            <div class="field"><label>Type
                <select name="<?= e($n) ?>[type]" data-type>
                    <?php foreach ($types as $k => $v): ?>
                        <option value="<?= e($k) ?>"<?= ($f['type'] ?? 'text') === $k ? ' selected' : '' ?>><?= e($v) ?></option>
                    <?php endforeach; ?>
                </select></label></div>
        </div>
        <div class="row" data-textonly>
            <div class="field"><label>Placeholder
                <input type="text" name="<?= e($n) ?>[placeholder]" value="<?= e((string)($f['placeholder'] ?? '')) ?>" maxlength="150"></label></div>
            <div class="field"><label>Max length <span class="hint">0 = default</span>
                <input type="number" min="0" max="20000" name="<?= e($n) ?>[maxlength]" value="<?= (int)($f['maxlength'] ?? 0) ?>"></label></div>
            <div class="field"><label>Regex check <span class="hint">e.g. ^[0-9]{5}$</span>
                <input type="text" name="<?= e($n) ?>[regex]" value="<?= e((string)($f['regex'] ?? '')) ?>" maxlength="300" class="mono"></label></div>
        </div>
        <div class="field cfa-options"><label>Options <span class="hint">one per line</span>
            <textarea name="<?= e($n) ?>[options]" rows="4"><?= e(implode("\n", (array)($f['options'] ?? []))) ?></textarea></label></div>
        <div class="row">
            <div class="field"><label>CSS class <span class="hint">added to the field wrapper</span>
                <input type="text" name="<?= e($n) ?>[css_class]" value="<?= e((string)($f['css_class'] ?? '')) ?>" maxlength="200"></label></div>
            <div class="field"><label>Help text
                <input type="text" name="<?= e($n) ?>[help]" value="<?= e((string)($f['help'] ?? '')) ?>" maxlength="300"></label></div>
        </div>
        <div class="field check"><label><input type="checkbox" name="<?= e($n) ?>[required]" value="1"<?= !empty($f['required']) ? ' checked' : '' ?>> Required</label></div>
    </div>
    <?php
}

function cf_admin_view_form(): void
{
    $id   = (int)b_get('id');
    $form = $id > 0 ? CfData::form($id) : null;

    if ($id > 0 && $form === null) {
        echo '<p class="flash err">Form not found.</p>';
        return;
    }
    if (isset($_SESSION['cf_draft']) && is_array($_SESSION['cf_draft'])
        && (int)($_SESSION['cf_draft']['id'] ?? 0) === $id) {
        $form = $_SESSION['cf_draft'];
    }
    unset($_SESSION['cf_draft']);

    if ($form === null) {
        $form = [
            'id' => 0, 'name' => '', 'slug' => '', 'active' => true, 'css_class' => '', 'submit_label' => 'Invia',
            'fields' => [
                ['name' => 'nome', 'label' => 'Nome e cognome', 'type' => 'text', 'required' => true, 'maxlength' => 0,
                 'placeholder' => '', 'regex' => '', 'options' => [], 'css_class' => '', 'help' => ''],
                ['name' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true, 'maxlength' => 0,
                 'placeholder' => '', 'regex' => '', 'options' => [], 'css_class' => '', 'help' => ''],
                ['name' => 'messaggio', 'label' => 'Messaggio', 'type' => 'textarea', 'required' => true, 'maxlength' => 3000,
                 'placeholder' => '', 'regex' => '', 'options' => [], 'css_class' => '', 'help' => ''],
                ['name' => 'privacy', 'label' => 'Ho letto l\'informativa sulla privacy', 'type' => 'checkbox', 'required' => true,
                 'maxlength' => 0, 'placeholder' => '', 'regex' => '', 'options' => [], 'css_class' => '', 'help' => ''],
            ],
            'recipients' => '', 'subject' => 'Nuova richiesta dal sito: [form_name]',
            'body' => "Hai ricevuto una nuova richiesta dal modulo [form_name] del sito [site_name].\n\n[all_fields]\n\nPagina: [page_url]",
            'spam_terms' => "viagra\ncasino\ncrypto\nseo services\nloan offer", 'max_links' => 2,
            'success_message' => 'Grazie, il tuo messaggio è stato inviato. Ti risponderemo il prima possibile.',
        ];
    }
    ?>
    <h1><?= $id > 0 ? 'Edit form' : 'New form' ?></h1>

    <form method="post" id="cf-form">
        <input type="hidden" name="csrf" value="<?= e(b_csrf()) ?>">
        <input type="hidden" name="action" value="contact_save_form">
        <input type="hidden" name="id" value="<?= (int)$form['id'] ?>">

        <div class="panel">
            <h2 style="margin-top:0">General</h2>
            <div class="row">
                <?php b_input('name', 'Form name', (string)$form['name'], 'text', '', ['maxlength' => 120, 'required' => 'required']); ?>
                <?php b_input('slug', 'Identifier', (string)$form['slug'], 'text', 'used in the embed code; empty = from the name', ['maxlength' => 40, 'pattern' => '[a-z0-9][a-z0-9\-]*']); ?>
            </div>
            <div class="row">
                <?php b_input('submit_label', 'Submit button text', (string)$form['submit_label'], 'text', '', ['maxlength' => 60]); ?>
                <?php b_input('css_class', 'CSS classes of the form', (string)$form['css_class'], 'text', 'space separated, added to the outer wrapper', ['maxlength' => 200]); ?>
            </div>
            <?php b_checkbox('active', 'Form active (an inactive form prints nothing on the page)', !empty($form['active'])); ?>
            <?php if ($id > 0): ?>
                <div class="field"><label>Embed code</label>
                    <input class="cfa-embed mono" type="text" readonly value="<?= e(cf_admin_embed_code((string)$form['slug'])) ?>" onclick="this.select()"></div>
            <?php endif; ?>
        </div>

        <h2>Fields</h2>
        <div id="cf-fields">
            <?php foreach (array_values((array)$form['fields']) as $i => $f) { cf_admin_field_row((string)$i, $f); } ?>
        </div>
        <p><button type="button" class="btn sec" id="cf-add">+ Add field</button></p>
        <template id="cf-tpl"><?php cf_admin_field_row('__i__', ['type' => 'text']); ?></template>

        <div class="panel">
            <h2 style="margin-top:0">Delivery</h2>
            <?php b_input('recipients', 'Recipient email address(es)', (string)$form['recipients'], 'text', 'comma separated, max 5', ['maxlength' => 500]); ?>
            <?php b_input('subject', 'Email subject', (string)$form['subject'], 'text', '', ['maxlength' => 200]); ?>
            <?php b_textarea('body', 'Email text', (string)$form['body'], 9, 'plain text with [placeholders]'); ?>
            <p class="muted" style="margin:0">Placeholders:
                <span id="cf-ph" class="mono"></span>
                <span class="mono">[all_fields] [form_name] [site_name] [date] [ip] [page_url]</span></p>
            <p class="muted">The visitor's email (first Email field) becomes the Reply-To; the sender is always the account set in Configuration.</p>
        </div>

        <div class="panel">
            <h2 style="margin-top:0">Spam control</h2>
            <p class="muted">A honeypot checkbox, a signed token with a minimum fill time and the rate limits are always on. In addition:</p>
            <?php b_textarea('spam_terms', 'Forbidden terms', (string)$form['spam_terms'], 6, 'one per line - every submitted value is lower-cased and searched for each term (substring match)'); ?>
            <?php b_input('max_links', 'Max links per value', (string)(int)$form['max_links'], 'number', '0 = no limit; more links than this is treated as spam', ['min' => 0, 'max' => 50]); ?>
        </div>

        <div class="panel">
            <h2 style="margin-top:0">After sending</h2>
            <?php b_textarea('success_message', 'Thank-you message', (string)$form['success_message'], 3, 'plain text; empty = default message in the page language'); ?>
        </div>

        <div class="actions">
            <button class="btn" type="submit">Save form</button>
            <a class="btn sec" href="<?= b_link(['p' => 'contact']) ?>">Back</a>
        </div>
    </form>

    <script>
    (function () {
        var list = document.getElementById('cf-fields'), tpl = document.getElementById('cf-tpl'),
            ph = document.getElementById('cf-ph'), counter = list.children.length + 100;
        var choice = ['select', 'radio', 'checkboxes'], plain = ['select', 'radio', 'checkboxes', 'checkbox'];

        function slug(s) {
            s = s.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '');
            if (s === '' || !/^[a-z]/.test(s)) { s = 'field_' + s; }
            return s.replace(/_+$/, '').slice(0, 40);
        }
        function sync(row) {
            var type = row.querySelector('[data-type]').value, name = row.querySelector('[data-name]'),
                label = row.querySelector('[data-label]');
            row.querySelector('.cfa-options').classList.toggle('cfa-hidden', choice.indexOf(type) === -1);
            row.querySelector('[data-textonly]').classList.toggle('cfa-hidden', plain.indexOf(type) !== -1);
            row.querySelector('.cfa-title').textContent = label.value || 'New field';
            var key = name.value || (label.value ? slug(label.value) : '');
            row.querySelector('[data-tag]').textContent = key ? '[' + key + ']' : '';
        }
        function all() {
            var tags = [];
            list.querySelectorAll('[data-row]').forEach(function (row) {
                sync(row);
                var t = row.querySelector('[data-tag]').textContent;
                if (t) { tags.push(t); }
            });
            ph.textContent = tags.join(' ') + ' ';
        }
        function add(html) { list.insertAdjacentHTML('beforeend', html); all(); }

        document.getElementById('cf-add').addEventListener('click', function () {
            add(tpl.innerHTML.replace(/__i__/g, String(counter++)));
            list.lastElementChild.querySelector('[data-label]').focus();
        });
        list.addEventListener('input', function (e) {
            if (e.target.matches('[data-name]')) { e.target.dataset.touched = '1'; }
            all();
        });
        list.addEventListener('change', all);
        list.addEventListener('click', function (e) {
            var b = e.target.closest('[data-act]');
            if (!b) { return; }
            var row = b.closest('[data-row]');
            if (b.dataset.act === 'remove') {
                if (confirm('Remove this field?')) { row.remove(); }
            } else if (b.dataset.act === 'up' && row.previousElementSibling) {
                list.insertBefore(row, row.previousElementSibling);
            } else if (b.dataset.act === 'down' && row.nextElementSibling) {
                list.insertBefore(row.nextElementSibling, row);
            }
            all();
        });
        all();
    }());
    </script>
    <?php
}

/* ---- requests ------------------------------------------------------------------ */

function cf_admin_status_tag(string $status): string
{
    $map = ['sent' => ['ok', 'sent'], 'pending' => ['draft', 'pending'], 'mail_error' => ['draft', 'mail error'], 'spam' => ['cfa-tag', 'spam']];
    [$cls, $label] = $map[$status] ?? ['', $status];
    return '<span class="tag ' . e($cls) . '">' . e($label) . '</span>';
}

function cf_admin_view_requests(): void
{
    $rows   = cf_admin_filtered_requests();
    $total  = count($rows);
    $pages  = max(1, (int)ceil($total / CF_ADMIN_PER_PAGE));
    $cur    = max(1, min($pages, (int)b_get('n', '1')));
    $slice  = array_slice($rows, ($cur - 1) * CF_ADMIN_PER_PAGE, CF_ADMIN_PER_PAGE);
    $filter = array_filter(['form' => b_get('form'), 'status' => b_get('status')], static fn($v) => $v !== '' && $v !== '0');
    $statuses = ['' => 'All statuses', 'sent' => 'Sent', 'mail_error' => 'Mail error', 'pending' => 'Pending', 'spam' => 'Spam'];
    ?>
    <h1>Requests</h1>

    <form method="get" class="panel" style="display:flex;gap:.75rem;align-items:flex-end;flex-wrap:wrap">
        <input type="hidden" name="p" value="contact">
        <input type="hidden" name="view" value="requests">
        <div class="field" style="margin:0"><label for="cf-f-form">Form</label>
            <select id="cf-f-form" name="form">
                <option value="">All forms</option>
                <?php foreach (CfData::forms() as $f): ?>
                    <option value="<?= (int)$f['id'] ?>"<?= (int)b_get('form') === (int)$f['id'] ? ' selected' : '' ?>><?= e((string)$f['name']) ?></option>
                <?php endforeach; ?>
            </select></div>
        <div class="field" style="margin:0"><label for="cf-f-status">Status</label>
            <select id="cf-f-status" name="status">
                <?php foreach ($statuses as $k => $v): ?>
                    <option value="<?= e($k) ?>"<?= b_get('status') === $k ? ' selected' : '' ?>><?= e($v) ?></option>
                <?php endforeach; ?>
            </select></div>
        <button class="btn sm">Filter</button>
        <a class="btn sm sec" href="<?= b_link(['p' => 'contact', 'view' => 'export'] + $filter) ?>">Export CSV (<?= $total ?>)</a>
    </form>

    <?php if ($slice === []): ?>
        <div class="panel"><p class="muted" style="margin:0">No request found.</p></div>
    <?php else: ?>
    <form method="post" onsubmit="return confirm('Delete the selected requests?')">
        <input type="hidden" name="csrf" value="<?= e(b_csrf()) ?>">
        <input type="hidden" name="action" value="contact_delete_requests">
        <div class="panel" style="padding:0;overflow:auto">
        <table>
            <tr><th style="width:2rem"><input type="checkbox" aria-label="Select all"
                onclick="document.querySelectorAll('.cf-sel').forEach(function(c){c.checked=this.checked}.bind(this))"></th>
                <th>Date</th><th>Form</th><th>Status</th><th>Summary</th><th>IP</th><th></th></tr>
            <?php foreach ($slice as $r):
                $summary = [];
                foreach (array_slice((array)($r['data'] ?? []), 0, 3) as $d) {
                    if ((string)$d['value'] !== '') {
                        $summary[] = (string)$d['value'];
                    }
                }
                ?>
                <tr<?= empty($r['is_read']) && ($r['status'] ?? '') !== 'spam' ? ' class="cfa-unread"' : '' ?>>
                    <td><input class="cf-sel" type="checkbox" name="ids[]" value="<?= (int)$r['id'] ?>" aria-label="Select request <?= (int)$r['id'] ?>"></td>
                    <td class="mono"><?= e(cf_admin_when((string)$r['created_at'])) ?></td>
                    <td><?= e((string)$r['form_name']) ?></td>
                    <td><?= cf_admin_status_tag((string)$r['status']) ?>
                        <?php if (($r['reason'] ?? '') !== ''): ?><span class="muted mono"><?= e((string)$r['reason']) ?></span><?php endif; ?></td>
                    <td><?= e(mb_strimwidth(implode(' | ', $summary), 0, 90, '...')) ?></td>
                    <td class="mono muted"><?= e((string)($r['ip'] ?? '')) ?></td>
                    <td><a class="btn sm sec" href="<?= b_link(['p' => 'contact', 'view' => 'request', 'id' => $r['id']]) ?>">Open</a></td>
                </tr>
            <?php endforeach; ?>
        </table>
        </div>
        <div class="actions"><button class="btn sm danger">Delete selected</button></div>
    </form>
    <?php endif; ?>

    <?php if ($pages > 1): ?>
        <p class="actions">
            <?php for ($i = 1; $i <= $pages; $i++): ?>
                <a class="btn sm<?= $i === $cur ? '' : ' sec' ?>" href="<?= b_link(['p' => 'contact', 'view' => 'requests', 'n' => $i] + $filter) ?>"><?= $i ?></a>
            <?php endfor; ?>
        </p>
    <?php endif; ?>

    <form method="post" style="margin-top:1.5rem" onsubmit="return confirm('Delete every request flagged as spam?')">
        <input type="hidden" name="csrf" value="<?= e(b_csrf()) ?>">
        <input type="hidden" name="action" value="contact_delete_spam">
        <button class="btn sm sec">Delete all spam</button>
        <span class="muted">The log keeps at most <?= (int)CfData::config()['max_requests'] ?> requests; spam is dropped first.</span>
    </form>
    <?php
}

function cf_admin_view_request(): void
{
    $r = CfData::request((int)b_get('id'));
    if ($r === null) {
        echo '<p class="flash err">Request not found.</p>';
        return;
    }
    if (empty($r['is_read'])) {
        CfData::updateRequest((int)$r['id'], ['is_read' => true]);
    }
    ?>
    <h1>Request #<?= (int)$r['id'] ?></h1>
    <div class="panel">
        <table>
            <tr><th style="width:11rem">Form</th><td><?= e((string)$r['form_name']) ?></td></tr>
            <tr><th>Received</th><td class="mono"><?= e(cf_admin_when((string)$r['created_at'])) ?></td></tr>
            <tr><th>Status</th><td><?= cf_admin_status_tag((string)$r['status']) ?>
                <?php if (($r['reason'] ?? '') !== ''): ?> <span class="mono"><?= e((string)$r['reason']) ?></span><?php endif; ?></td></tr>
            <?php if (($r['mail_error'] ?? '') !== ''): ?>
                <tr><th>Mail error</th><td class="mono"><?= e((string)$r['mail_error']) ?></td></tr>
            <?php endif; ?>
            <tr><th>IP (anonymised)</th><td class="mono"><?= e((string)($r['ip'] ?? '')) ?: '<span class="muted">not stored</span>' ?></td></tr>
            <tr><th>Page</th><td class="mono"><?= e((string)($r['page_url'] ?? '')) ?></td></tr>
            <tr><th>Browser</th><td class="mono muted"><?= e((string)($r['user_agent'] ?? '')) ?></td></tr>
        </table>
    </div>
    <div class="panel">
        <h2 style="margin-top:0">Data</h2>
        <?php if (empty($r['data'])): ?>
            <p class="muted" style="margin:0">No data was recorded (the honeypot blocked it before reading the fields).</p>
        <?php else: ?>
        <table>
            <?php foreach ((array)$r['data'] as $d): ?>
                <tr><th style="width:11rem;text-transform:none;letter-spacing:0"><?= e((string)$d['label']) ?></th>
                    <td><p class="cfa-pre"><?= e((string)$d['value']) ?></p></td></tr>
            <?php endforeach; ?>
        </table>
        <?php endif; ?>
    </div>
    <div class="actions">
        <a class="btn sec" href="<?= b_link(['p' => 'contact', 'view' => 'requests']) ?>">Back</a>
        <form method="post" onsubmit="return confirm('Delete this request?')" style="display:inline">
            <input type="hidden" name="csrf" value="<?= e(b_csrf()) ?>">
            <input type="hidden" name="action" value="contact_delete_requests">
            <input type="hidden" name="ids[]" value="<?= (int)$r['id'] ?>">
            <button class="btn danger">Delete</button>
        </form>
    </div>
    <?php
}

/* ---- configuration ------------------------------------------------------------- */

function cf_admin_view_config(): void
{
    $c = CfData::config();
    ?>
    <h1>Configuration</h1>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= e(b_csrf()) ?>">
        <input type="hidden" name="action" value="contact_save_config">

        <div class="panel">
            <h2 style="margin-top:0">Mail account</h2>
            <?php b_select('transport', 'Transport', (string)$c['transport'], ['smtp' => 'SMTP server (recommended)', 'mail' => 'PHP mail() of the hosting']); ?>
            <div class="row">
                <?php b_input('smtp_host', 'SMTP host', (string)$c['smtp_host'], 'text', 'e.g. smtp.example.com', ['maxlength' => 255]); ?>
                <?php b_input('smtp_port', 'Port', (string)$c['smtp_port'], 'number', '587 STARTTLS, 465 SSL', ['min' => 1, 'max' => 65535]); ?>
                <?php b_select('smtp_secure', 'Encryption', (string)$c['smtp_secure'], ['tls' => 'STARTTLS (TLS)', 'ssl' => 'SSL/TLS (SMTPS)', '' => 'None']); ?>
            </div>
            <?php b_checkbox('smtp_auth', 'The server requires authentication', !empty($c['smtp_auth'])); ?>
            <div class="row">
                <?php b_input('smtp_user', 'Username', (string)$c['smtp_user'], 'text', '', ['maxlength' => 255, 'autocomplete' => 'off']); ?>
                <div class="field"><label for="f_smtp_pass">Password
                    <span class="hint"><?= (string)$c['smtp_pass'] !== '' ? 'a password is stored; leave empty to keep it' : 'not set' ?></span></label>
                    <input type="password" id="f_smtp_pass" name="smtp_pass" value="" autocomplete="new-password"
                           placeholder="<?= (string)$c['smtp_pass'] !== '' ? '••••••••' : '' ?>"></div>
            </div>
            <?php if ((string)$c['smtp_pass'] !== ''): ?>
                <?php b_checkbox('clear_pass', 'Remove the stored password', false); ?>
            <?php endif; ?>
            <div class="row">
                <?php b_input('from_email', 'Sender address (From)', (string)$c['from_email'], 'email', 'normally the mailbox above', ['maxlength' => 254]); ?>
                <?php b_input('from_name', 'Sender name', (string)$c['from_name'], 'text', '', ['maxlength' => 100]); ?>
                <?php b_input('smtp_timeout', 'Timeout (s)', (string)$c['smtp_timeout'], 'number', '', ['min' => 5, 'max' => 60]); ?>
            </div>
            <p class="muted" style="margin:0">Certificates are always verified. The password is kept in
                <span class="mono">data/contact_config.json</span>, which the web server refuses to serve
                (<span class="mono">data/.htaccess</span>); on nginx keep the <span class="mono">/data/</span> deny rule.</p>
        </div>

        <div class="panel">
            <h2 style="margin-top:0">Anti-spam limits</h2>
            <div class="row">
                <?php b_input('min_seconds', 'Minimum fill time (s)', (string)$c['min_seconds'], 'number', 'faster submissions are bots', ['min' => 0, 'max' => 60]); ?>
                <?php b_input('token_ttl_min', 'Form validity (minutes)', (string)$c['token_ttl_min'], 'number', 'then the visitor must reload', ['min' => 5, 'max' => 10080]); ?>
            </div>
            <div class="row">
                <?php b_input('rate_ip_max', 'Max submissions per IP', (string)$c['rate_ip_max'], 'number', '0 = unlimited', ['min' => 0, 'max' => 1000]); ?>
                <?php b_input('rate_ip_window', 'in this window (s)', (string)$c['rate_ip_window'], 'number', '', ['min' => 60, 'max' => 86400]); ?>
                <?php b_input('rate_form_max', 'Max submissions per form / hour', (string)$c['rate_form_max'], 'number', '0 = unlimited', ['min' => 0, 'max' => 10000]); ?>
            </div>
            <div class="row">
                <?php b_input('max_requests', 'Requests kept in the log', (string)$c['max_requests'], 'number', 'spam is removed first', ['min' => 100, 'max' => 50000]); ?>
            </div>
            <?php b_checkbox('store_ip', 'Store the visitor IP in the log (anonymised: last octet / last 80 bits removed)', !empty($c['store_ip'])); ?>
        </div>

        <div class="actions"><button class="btn" type="submit">Save configuration</button></div>
    </form>

    <div class="panel" style="margin-top:1.5rem">
        <h2 style="margin-top:0">Send a test email</h2>
        <p class="muted">Uses the saved configuration. Save first if you just changed something.</p>
        <form method="post" style="display:flex;gap:.75rem;align-items:flex-end;flex-wrap:wrap">
            <input type="hidden" name="csrf" value="<?= e(b_csrf()) ?>">
            <input type="hidden" name="action" value="contact_send_test">
            <div class="field" style="margin:0;flex:1;min-width:16rem"><label for="cf-test-to">Send to</label>
                <input type="email" id="cf-test-to" name="to" value="<?= e((string)$c['from_email']) ?>" required maxlength="254"></div>
            <button class="btn sec">Send test</button>
        </form>
    </div>
    <?php
}
