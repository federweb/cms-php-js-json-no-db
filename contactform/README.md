# Contact forms module

External component of the CMS: administrator-defined contact forms, request
log with CSV export, PHPMailer delivery, layered anti-spam. It does not touch the
CMS core or its tables.

## Files

```
contactform/embed.php      public entry point (include_once from page code)
contactform/admin.php      backend section "Contact forms"
contactform/lib/core.php   JSON storage with locking, config, field types, messages
contactform/lib/guard.php  token, honeypot, same-site, rate limit, forbidden terms
contactform/lib/mail.php   templates + PHPMailer delivery
contactform/lib/form.php   validation, submission, HTML output
PhpMailer/                 PHPMailer 7.1.1, loaded with include_once (no Composer)
data/contact_forms.json    form definitions
data/contact_requests.json request log          (git-ignored)
data/contact_config.json   mail account + limits (git-ignored, holds the SMTP password)
data/contact_guard.json    rate-limit counters   (git-ignored, hashed IPs)
```

`backend.php` contains three small hooks (sidebar link, action dispatch, view
`case 'contact'`). Delete the `contactform/` folder and the links disappear.

## Embed

In the HTML+PHP of any page or block (the backend shows the exact line for each form):

```php
<?php include_once CMS_ROOT . '/contactform/embed.php'; cms_contact_form('contatti'); ?>
```

`cms_contact_form_html('contatti', ['class' => 'extra'])` returns the markup instead of printing it.
An inactive or unknown form prints nothing.

## Markup (no CSS is shipped)

```html
<div class="cf cf--{slug} {form classes}" id="cf-{slug}">
  <div class="cf__status cf__status--error" role="alert">…</div>          <!-- only after a failed submit -->
  <form class="cf__form" method="post">
    <div class="cf__field cf__field--{type} cf__field--required cf__field--error {field classes}">
      <label class="cf__label" for="cf-{slug}-{name}">Label <span class="cf__req">*</span></label>
      <input class="cf__input cf__input--{type}" …>   <!-- textarea / select use the same cf__input -->
      <p class="cf__help">…</p>  <p class="cf__error">…</p>
    </div>
    <fieldset class="cf__field cf__field--radio|checkboxes"><legend class="cf__label">…</legend>
      <div class="cf__options"><label class="cf__option"><input class="cf__input">
      <span class="cf__option-label">…</span></label>…</div></fieldset>
    <div class="cf__hp">…honeypot…</div>
    <div class="cf__actions"><button class="cf__submit">Send</button></div>
  </form>
</div>
<!-- after a successful send -->
<div class="cf cf--{slug} cf--sent"><div class="cf__status cf__status--success" role="status">…</div></div>
```

Each form and each field has its own "CSS classes" setting, so every site can target them.
The only inline style is the one that moves the honeypot off-screen.

## Anti-spam and injection hardening

1. **Signed token** (HMAC-SHA256, bound to the form) with a minimum fill time and a validity window:
   stateless, works on cached pages, no session cookie for visitors.
2. **Honeypot checkbox**, off-screen, `aria-hidden`, `tabindex=-1`. Bots that tick it get a normal-looking
   answer and no mail; the hit is logged as spam.
3. **Same-site check**: `Sec-Fetch-Site: cross-site` and a foreign `Origin` are refused.
4. **Rate limit** per IP and per form (hashed IPs).
5. **Forbidden terms** per form: every submitted value is lower-cased and searched for each term; on a
   match the visitor sees "Rilevato spam" (localised), nothing is mailed, the request is logged as `spam`.
   Plus a per-form limit on links per value.
6. **Server-side validation** of every field (type, length, required, regex, option whitelist),
   control characters and bidi overrides stripped, invalid UTF-8 refused. Nothing the client says
   about types or limits is trusted.
7. **Output**: every value is escaped (`e()`) in the form, in the backend and in the HTML mail;
   CSV cells that start with `= + - @` are prefixed so spreadsheets do not run them.
8. **Mail**: the sender is always the configured account, the visitor email only goes in `Reply-To`,
   subject and names are stripped of line breaks, placeholders are expanded in a single pass.
   The `Reply-To` display name comes from the text fields named as name fields (`nome`, `cognome`,
   `name`, `first_name`, `last_name`, `surname`, `vorname`, `nachname`, ...), joined in form order;
   the same names get `autocomplete="given-name"` / `"family-name"` (a lone `nome` gets `"name"`).
   Forms without them fall back to the first filled text field.
9. **Backend**: CSRF token on every write, regex and addresses validated when the form is saved.
10. No file uploads and no auto-reply to the visitor, on purpose (both are classic abuse vectors).

## Data

Writes are atomic (temp file + rename) inside an exclusive lock, and every change is a
read-modify-write under that lock, so simultaneous submissions never lose a request.
The log keeps `max_requests` rows (spam is dropped first). IPs are stored anonymised
(`/24` for IPv4, `/48` for IPv6) and can be switched off in Configuration.

## Servers other than Apache

`contactform/` and `PhpMailer/` carry their own `.htaccess` (deny all). On nginx add them to the deny rule:

```nginx
location ~ ^/(data|includes|contactform|PhpMailer)/ { deny all; }
```
