<?php

/**
 * Editor-Integration: Button, Vorschau-Panel und Konfiguration fuer das
 * Admin-Skript.
 *
 * @package SND_Live_Preview
 */

if (! defined('ABSPATH')) {
	exit;
}

class SND_Live_Preview_Admin
{
	/**
	 * @return void
	 */
	public static function init()
	{
		add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue'));
	}

	/**
	 * @param string $hook_suffix
	 * @return void
	 */
	public static function enqueue($hook_suffix)
	{
		if (! in_array($hook_suffix, array('post.php', 'post-new.php'), true)) {
			return;
		}

		$screen = get_current_screen();
		if (! $screen || ! SND_Live_Preview_Settings::is_enabled_for($screen->post_type)) {
			return;
		}

		// Nur der klassische Editor - im Block-Editor gibt es kein #post-
		// Formular, das sich serialisieren liesse.
		if (method_exists($screen, 'is_block_editor') && $screen->is_block_editor()) {
			return;
		}

		$post = get_post();
		if (! $post) {
			return;
		}

		$preview_url = SND_Live_Preview_Settings::preview_url($post);

		wp_enqueue_style(
			'snd-live-preview-admin',
			SND_LIVE_PREVIEW_URL . 'assets/admin/live-preview.css',
			array(),
			self::asset_version('assets/admin/live-preview.css')
		);

		wp_enqueue_script(
			'snd-live-preview-admin',
			SND_LIVE_PREVIEW_URL . 'assets/admin/live-preview.js',
			array('wp-api-fetch'),
			self::asset_version('assets/admin/live-preview.js'),
			true
		);

		wp_localize_script('snd-live-preview-admin', 'sndLivePreview', array(
			'postId'        => $post->ID,
			'postType'      => $post->post_type,
			'restPath'      => '/' . SND_Live_Preview_Rest::NAMESPACE_V1 . '/preview/' . $post->ID,
			'previewUrl'    => $preview_url,
			'messageType'   => SND_LIVE_PREVIEW_MESSAGE_TYPE,
			'breakpoints'   => SND_Live_Preview_Settings::breakpoints(),
			'debounce'      => (int) SND_Live_Preview_Settings::get('debounce'),
			'openByDefault' => (bool) SND_Live_Preview_Settings::get('open_by_default'),
			'i18n'          => array(
				'toggle'      => __('Headless Live Preview', 'snio-headless-live-preview'),
				'close'       => __('Vorschau schliessen', 'snio-headless-live-preview'),
				'responsive'  => __('Responsive', 'snio-headless-live-preview'),
				'zoom'        => __('Zoom', 'snio-headless-live-preview'),
				'fit'         => __('Einpassen', 'snio-headless-live-preview'),
				'reload'      => __('Neu laden', 'snio-headless-live-preview'),
				'popout'      => __('In neuem Fenster oeffnen', 'snio-headless-live-preview'),
				'device'      => __('Geraet', 'snio-headless-live-preview'),
				'connecting'  => __('Verbinde ...', 'snio-headless-live-preview'),
				'connected'   => __('Live', 'snio-headless-live-preview'),
				'updating'    => __('Aktualisiere ...', 'snio-headless-live-preview'),
				'popoutOpen'  => __('Vorschau laeuft im separaten Fenster.', 'snio-headless-live-preview'),
				'popoutBack'  => __('Zurueck holen', 'snio-headless-live-preview'),
				'error'       => __('Fehler', 'snio-headless-live-preview'),
				'noHandshake' => __('Das Frontend meldet sich nicht. Ist der Live-Preview-Client dort eingebunden? Ohne Client zeigt die Vorschau nur den gespeicherten Stand.', 'snio-headless-live-preview'),
			),
		));
	}

	/**
	 * Cache-Buster aus filemtime(), damit Aenderungen sofort greifen.
	 *
	 * @param string $relative_path
	 * @return string
	 */
	public static function asset_version($relative_path)
	{
		$file = SND_LIVE_PREVIEW_DIR . $relative_path;

		return file_exists($file) ? (string) filemtime($file) : SND_LIVE_PREVIEW_VERSION;
	}
}
