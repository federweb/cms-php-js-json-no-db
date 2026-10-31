<?php
/**
 * Contact form module - public entry point.
 *
 * In the HTML+PHP of any page or block:
 *
 *   <?php include_once CMS_ROOT . '/contactform/embed.php'; cms_contact_form('contact'); ?>
 *
 * cms_contact_form_html('contact') returns the markup instead of printing it.
 * Optional second argument: ['class' => 'extra-class'].
 */

declare(strict_types=1);

if (!defined('CMS_ROOT')) {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/lib/core.php';
require_once __DIR__ . '/lib/guard.php';
require_once __DIR__ . '/lib/mail.php';
require_once __DIR__ . '/lib/form.php';
