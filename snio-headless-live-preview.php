<?php

/**
 * Plugin Name: Headless Live Preview
 * Description: Live-Vorschau im Editor nach dem Vorbild von Payload CMS: das Frontend laeuft in einem iframe neben dem Formular und bekommt jede Aenderung per postMessage - ohne zu speichern.
 * Version:     1.0.0
 * Author:      supernice.io
 * Requires PHP: 7.4
 * Requires at least: 6.0
 * Text Domain: snio-headless-live-preview
 *
 * @package SND_Live_Preview
 */

if (! defined('ABSPATH')) {
	exit;
}

define('SND_LIVE_PREVIEW_VERSION', '1.0.0');
define('SND_LIVE_PREVIEW_FILE', __FILE__);
define('SND_LIVE_PREVIEW_DIR', plugin_dir_path(__FILE__));
define('SND_LIVE_PREVIEW_URL', plugin_dir_url(__FILE__));

// Kennung im postMessage-Protokoll. Admin und Frontend filtern danach,
// damit fremde Nachrichten (Browser-Extensions, andere iframes) ignoriert
// werden.
define('SND_LIVE_PREVIEW_MESSAGE_TYPE', 'snd-live-preview');

// Query-Parameter, an dem das Frontend erkennt, dass es im Editor laeuft.
define('SND_LIVE_PREVIEW_QUERY_VAR', 'snio_headless_live_preview');

require_once SND_LIVE_PREVIEW_DIR . 'includes/class-settings.php';
require_once SND_LIVE_PREVIEW_DIR . 'includes/class-rest.php';
require_once SND_LIVE_PREVIEW_DIR . 'includes/class-admin.php';
require_once SND_LIVE_PREVIEW_DIR . 'includes/class-frontend.php';

SND_Live_Preview_Settings::init();
SND_Live_Preview_Rest::init();
SND_Live_Preview_Admin::init();
SND_Live_Preview_Frontend::init();
