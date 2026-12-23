<?php

/**
 * Einstellungen unter "Einstellungen -> Headless Live Preview".
 *
 * Alles liegt in einer einzigen Option (snio_headless_live_preview), damit das Plugin
 * beim Deinstallieren nur einen Eintrag hinterlaesst.
 *
 * @package SND_Live_Preview
 */

if (! defined('ABSPATH')) {
	exit;
}

class SND_Live_Preview_Settings
{
	const OPTION = 'snio_headless_live_preview';
	const PAGE   = 'snd-live-preview';

	/**
	 * @return void
	 */
	public static function init()
	{
		add_action('admin_menu', array(__CLASS__, 'add_page'));
		add_action('admin_init', array(__CLASS__, 'register'));
		add_filter('plugin_action_links_' . plugin_basename(SND_LIVE_PREVIEW_FILE), array(__CLASS__, 'action_links'));
	}

	/**
	 * @return array
	 */
	public static function defaults()
	{
		return array(
			'post_types'      => array('page'),
			// Nur die Domain, z. B. http://localhost:8080. Der Pfad kommt
			// aus dem Permalink. Leer = WordPress-Domain.
			'frontend_url'    => '',
			// Gleiche Parameter wie die React-App (acf_format=standard),
			// damit die Vorschau-Daten exakt dieselbe Form haben.
			'rest_query'      => 'acf_format=standard',
			'breakpoints'     => "Mobile|375|667\nTablet|768|1024\nDesktop|1440|900",
			'debounce'        => 300,
			'open_by_default' => 0,
		);
	}

	/**
	 * @param string|null $key
	 * @return mixed
	 */
	public static function get($key = null)
	{
		$options = wp_parse_args((array) get_option(self::OPTION, array()), self::defaults());

		if (null === $key) {
			return $options;
		}

		return isset($options[$key]) ? $options[$key] : null;
	}

	/**
	 * @param string $post_type
	 * @return bool
	 */
	public static function is_enabled_for($post_type)
	{
		return in_array($post_type, (array) self::get('post_types'), true);
	}

	/**
	 * Zerlegt "Label|Breite|Hoehe" je Zeile in eine Liste.
	 *
	 * @return array<int, array{label: string, width: int, height: int}>
	 */
	public static function breakpoints()
	{
		$result = array();
		$lines  = preg_split('/\r\n|\r|\n/', (string) self::get('breakpoints'));

		foreach ($lines as $line) {
			$parts = array_map('trim', explode('|', $line));
			if (3 !== count($parts) || '' === $parts[0]) {
				continue;
			}

			$width  = absint($parts[1]);
			$height = absint($parts[2]);
			if (! $width || ! $height) {
				continue;
			}

			$result[] = array(
				'label'  => $parts[0],
				'width'  => $width,
				'height' => $height,
			);
		}

		return $result;
	}

	/**
	 * Reduziert eine Eingabe auf Schema, Host und Port:
	 * "http://localhost:8080/foo/" -> "http://localhost:8080".
	 *
	 * @param string $url
	 * @return string Leerer String bei ungueltiger Eingabe.
	 */
	public static function to_origin($url)
	{
		$url = trim((string) $url);
		if ('' === $url) {
			return '';
		}

		// "localhost:8080" ohne Schema zulassen.
		if (! preg_match('#^https?://#i', $url)) {
			$url = 'http://' . $url;
		}

		$parts = wp_parse_url($url);
		if (empty($parts['host']) || ! preg_match('/^[a-z0-9.-]+$/i', $parts['host'])) {
			return '';
		}

		return strtolower($parts['scheme']) . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
	}

	/**
	 * @return string Domain des Frontends, z. B. "http://localhost:8080".
	 */
	public static function frontend_url()
	{
		$origin = self::to_origin(self::get('frontend_url'));

		// Fruehere Version hatte ein Feld "url" - dort eingetragene Domain
		// weiter verwenden, bis die Einstellungen neu gespeichert werden.
		if ('' === $origin) {
			$legacy = (string) self::get('url');
			if (false === strpos($legacy, '{')) {
				$origin = self::to_origin($legacy);
			}
		}

		return '' !== $origin ? $origin : self::to_origin(home_url());
	}

	/**
	 * Pfad (inkl. Query) eines Permalinks ohne Domain und ohne Slash am
	 * Ende: "http://localhost:8081/projekte/" -> "/projekte".
	 *
	 * @param string $permalink
	 * @return string
	 */
	public static function permalink_path($permalink)
	{
		$path  = (string) wp_parse_url($permalink, PHP_URL_PATH);
		$query = (string) wp_parse_url($permalink, PHP_URL_QUERY);

		// Liegt WordPress in einem Unterordner, gehoert der nicht zum
		// Frontend-Pfad.
		$home_path = untrailingslashit((string) wp_parse_url(home_url(), PHP_URL_PATH));
		if ('' !== $home_path && 0 === strpos($path, $home_path)) {
			$path = substr($path, strlen($home_path));
		}

		$path = '/' . trim($path, '/');

		return $path . ('' !== $query ? '?' . $query : '');
	}

	/**
	 * Baut die iframe-URL fuer einen Beitrag: Frontend-Domain + Pfad aus
	 * dem Permalink, z. B. http://localhost:8081/projekte/ ->
	 * http://localhost:8080/projekte.
	 *
	 * Der Query-Parameter snio_headless_live_preview=1 wird immer angehaengt - daran
	 * erkennt das Frontend, dass es auf Nachrichten aus dem Editor warten
	 * soll.
	 *
	 * @param WP_Post $post
	 * @return string
	 */
	public static function preview_url($post)
	{
		$permalink = get_permalink($post);

		// Entwuerfe haben noch keinen "schoenen" Permalink - dann den
		// vorlaeufigen aus dem Slug-Editor nehmen.
		if (in_array($post->post_status, array('draft', 'pending', 'auto-draft'), true)) {
			list($permastruct, $post_name) = get_sample_permalink($post->ID);
			$slug = $post_name ? $post_name : sanitize_title($post->post_title ? $post->post_title : (string) $post->ID);
			$permalink = str_replace(array('%pagename%', '%postname%'), $slug, $permastruct);
		}

		$url = self::frontend_url() . self::permalink_path($permalink);
		$url = add_query_arg(SND_LIVE_PREVIEW_QUERY_VAR, '1', $url);

		/**
		 * Filtert die URL, die im Vorschau-iframe geladen wird.
		 *
		 * @param string  $url
		 * @param WP_Post $post
		 */
		return apply_filters('snd_live_preview_url', $url, $post);
	}

	// ------------------------------------------------------------------
	// Einstellungsseite
	// ------------------------------------------------------------------

	/**
	 * @return void
	 */
	public static function add_page()
	{
		add_options_page(
			__('Headless Live Preview', 'snio-headless-live-preview'),
			__('Headless Live Preview', 'snio-headless-live-preview'),
			'manage_options',
			self::PAGE,
			array(__CLASS__, 'render_page')
		);
	}

	/**
	 * @param array $links
	 * @return array
	 */
	public static function action_links($links)
	{
		$url = admin_url('options-general.php?page=' . self::PAGE);
		array_unshift($links, '<a href="' . esc_url($url) . '">' . esc_html__('Einstellungen', 'snio-headless-live-preview') . '</a>');

		return $links;
	}

	/**
	 * @return void
	 */
	public static function register()
	{
		register_setting(self::PAGE, self::OPTION, array(
			'type'              => 'array',
			'sanitize_callback' => array(__CLASS__, 'sanitize'),
			'default'           => self::defaults(),
		));

		add_settings_section('main', '', '__return_false', self::PAGE);

		$fields = array(
			'post_types'      => __('Inhaltstypen', 'snio-headless-live-preview'),
			'frontend_url'    => __('Frontend-Domain', 'snio-headless-live-preview'),
			'rest_query'      => __('REST-Parameter', 'snio-headless-live-preview'),
			'breakpoints'     => __('Breakpoints', 'snio-headless-live-preview'),
			'debounce'        => __('Verzoegerung (ms)', 'snio-headless-live-preview'),
			'open_by_default' => __('Automatisch oeffnen', 'snio-headless-live-preview'),
		);

		foreach ($fields as $key => $label) {
			add_settings_field($key, $label, array(__CLASS__, 'render_field'), self::PAGE, 'main', array('key' => $key, 'label_for' => 'snd-lp-' . $key));
		}
	}

	/**
	 * @param mixed $input
	 * @return array
	 */
	public static function sanitize($input)
	{
		$input    = is_array($input) ? $input : array();
		$defaults = self::defaults();

		$post_types = isset($input['post_types']) ? array_map('sanitize_key', (array) $input['post_types']) : array();

		return array(
			'post_types'      => array_values(array_filter($post_types, 'post_type_exists')),
			'frontend_url'    => isset($input['frontend_url']) ? self::to_origin(sanitize_text_field($input['frontend_url'])) : '',
			'rest_query'      => isset($input['rest_query']) ? sanitize_text_field($input['rest_query']) : '',
			'breakpoints'     => isset($input['breakpoints']) ? sanitize_textarea_field($input['breakpoints']) : '',
			'debounce'        => isset($input['debounce']) ? min(5000, absint($input['debounce'])) : $defaults['debounce'],
			'open_by_default' => empty($input['open_by_default']) ? 0 : 1,
		);
	}

	/**
	 * @param array $args
	 * @return void
	 */
	public static function render_field($args)
	{
		$key   = $args['key'];
		$id    = 'snd-lp-' . $key;
		$name  = self::OPTION . '[' . $key . ']';
		$value = self::get($key);

		switch ($key) {
			case 'post_types':
				$types = get_post_types(array('show_ui' => true, 'show_in_rest' => true), 'objects');
				unset($types['attachment'], $types['wp_block'], $types['wp_navigation']);
				echo '<fieldset id="' . esc_attr($id) . '">';
				foreach ($types as $type) {
					printf(
						'<label style="display:block"><input type="checkbox" name="%s[]" value="%s" %s> %s <code>%s</code></label>',
						esc_attr($name),
						esc_attr($type->name),
						checked(in_array($type->name, (array) $value, true), true, false),
						esc_html($type->labels->name),
						esc_html($type->name)
					);
				}
				echo '<p class="description">' . esc_html__('Nur Inhaltstypen mit REST-Unterstuetzung (show_in_rest) koennen eine Vorschau bekommen.', 'snio-headless-live-preview') . '</p>';
				echo '</fieldset>';
				break;

			case 'frontend_url':
				printf('<input type="url" class="regular-text code" id="%s" name="%s" value="%s" placeholder="%s">', esc_attr($id), esc_attr($name), esc_attr(self::frontend_url()), esc_attr(self::to_origin(home_url())));
				echo '<p class="description">' . wp_kses_post(__('Nur die Domain, z.&nbsp;B. <code>http://localhost:8080</code>. Der Pfad kommt aus der Seite: <code>/projekte</code> wird zu <code>http://localhost:8080/projekte?snio_headless_live_preview=1</code>. Leer = WordPress-Domain.', 'snio-headless-live-preview')) . '</p>';
				break;

			case 'rest_query':
				printf('<input type="text" class="large-text code" id="%s" name="%s" value="%s">', esc_attr($id), esc_attr($name), esc_attr($value));
				echo '<p class="description">' . wp_kses_post(__('Query-String fuer den internen Aufruf von <code>/wp/v2/{rest_base}/{id}</code>, z.&nbsp;B. <code>acf_format=standard&amp;_embed=1</code>. Sollte dieselben Parameter haben, die das Frontend verwendet.', 'snio-headless-live-preview')) . '</p>';
				break;

			case 'breakpoints':
				printf('<textarea class="large-text code" rows="5" id="%s" name="%s">%s</textarea>', esc_attr($id), esc_attr($name), esc_textarea($value));
				echo '<p class="description">' . wp_kses_post(__('Eine Zeile pro Geraet: <code>Label|Breite|Hoehe</code>.', 'snio-headless-live-preview')) . '</p>';
				break;

			case 'debounce':
				printf('<input type="number" min="0" max="5000" step="50" class="small-text" id="%s" name="%s" value="%s">', esc_attr($id), esc_attr($name), esc_attr($value));
				echo '<p class="description">' . esc_html__('Wartezeit nach der letzten Eingabe, bevor die Vorschau aktualisiert wird.', 'snio-headless-live-preview') . '</p>';
				break;

			case 'open_by_default':
				printf(
					'<label><input type="checkbox" id="%s" name="%s" value="1" %s> %s</label>',
					esc_attr($id),
					esc_attr($name),
					checked($value, 1, false),
					esc_html__('Vorschau beim Oeffnen des Editors direkt anzeigen (sonst merkt sich der Browser den letzten Zustand).', 'snio-headless-live-preview')
				);
				break;
		}
	}

	/**
	 * @return void
	 */
	public static function render_page()
	{
		if (! current_user_can('manage_options')) {
			return;
		}
?>
		<div class="wrap">
			<h1><?php esc_html_e('Headless Live Preview', 'snio-headless-live-preview'); ?></h1>
			<form action="options.php" method="post">
				<?php
				settings_fields(self::PAGE);
				do_settings_sections(self::PAGE);
				submit_button();
				?>
			</form>
		</div>
<?php
	}
}
