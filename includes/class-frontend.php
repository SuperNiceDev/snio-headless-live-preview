<?php

/**
 * Frontend im Vorschau-Modus (?snio_headless_live_preview=1).
 *
 * Laeuft das Frontend auf derselben WordPress-Installation (Theme mit
 * React-Bundle), wird der Client hier automatisch eingebunden und steht als
 * window.SndLivePreview bereit. Externe Frontends (z. B. Next.js) binden
 * stattdessen client/snd-live-preview.ts ein.
 *
 * @package SND_Live_Preview
 */

if (! defined('ABSPATH')) {
	exit;
}

class SND_Live_Preview_Frontend
{
	/**
	 * @return void
	 */
	public static function init()
	{
		add_action('wp_enqueue_scripts', array(__CLASS__, 'enqueue'), 1);
		add_action('send_headers', array(__CLASS__, 'headers'));
	}

	/**
	 * @return bool
	 */
	public static function is_preview_request()
	{
		return ! is_admin() && ! empty($_GET[SND_LIVE_PREVIEW_QUERY_VAR]); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Vorschau-Seiten duerfen weder im Browser- noch im Proxy-Cache landen.
	 *
	 * @return void
	 */
	public static function headers()
	{
		if (self::is_preview_request()) {
			nocache_headers();
		}
	}

	/**
	 * @return void
	 */
	public static function enqueue()
	{
		if (! self::is_preview_request()) {
			return;
		}

		// Im <head>, nicht im Footer: das App-Bundle soll beim Start schon
		// darauf zugreifen koennen.
		wp_enqueue_script(
			'snd-live-preview-client',
			SND_LIVE_PREVIEW_URL . 'assets/client/snd-live-preview.js',
			array(),
			SND_Live_Preview_Admin::asset_version('assets/client/snd-live-preview.js'),
			false
		);
	}
}
