<?php

/**
 * REST-Endpunkt, der aus ungespeicherten Formulardaten die Antwort baut,
 * die das Frontend sonst von /wp/v2/{rest_base}/{id} bekommen wuerde.
 *
 * Payload CMS schickt den Formularzustand direkt ans Frontend und laesst
 * es dort zusammenfuehren. In WordPress geht das nicht so einfach: das
 * Editor-Formular (acf[field_abc][row-0][field_def] ...) hat eine ganz
 * andere Form als die REST-Antwort. Deshalb laeuft der Umweg ueber den
 * Server:
 *
 *   1. Der Admin schickt das serialisierte #post-Formular hierher.
 *   2. ACF-Werte landen per acf_setup_meta() nur im Arbeitsspeicher - ACF
 *      simuliert dabei ein Speichern und faengt jeden Schreibzugriff ab.
 *      Dasselbe Verfahren nutzt ACF fuer die Vorschau von ACF-Blocks.
 *   3. Ein interner GET auf den normalen REST-Endpunkt liefert die
 *      Antwort - mit allen Filtern, die auch im Frontend greifen.
 *   4. Titel, Inhalt, Auszug und Slug werden durch die Formularwerte
 *      ersetzt.
 *
 * In die Datenbank wird dabei nichts geschrieben. Zur Sicherheit sind
 * waehrend der Anfrage alle Post-Meta-Schreibzugriffe gesperrt.
 *
 * @package SND_Live_Preview
 */

if (! defined('ABSPATH')) {
	exit;
}

class SND_Live_Preview_Rest
{
	const NAMESPACE_V1 = 'snd-live-preview/v1';

	/**
	 * Formularwerte, die im aktuellen Durchlauf in die Antwort gehoeren.
	 *
	 * @var array
	 */
	private static $overrides = array();

	/**
	 * @return void
	 */
	public static function init()
	{
		add_action('rest_api_init', array(__CLASS__, 'register_routes'));
	}

	/**
	 * @return void
	 */
	public static function register_routes()
	{
		register_rest_route(self::NAMESPACE_V1, '/preview/(?P<id>\d+)', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array(__CLASS__, 'preview'),
			'permission_callback' => array(__CLASS__, 'can_preview'),
			'args'                => array(
				'id' => array(
					'type'     => 'integer',
					'required' => true,
				),
			),
		));
	}

	/**
	 * @param WP_REST_Request $request
	 * @return bool|WP_Error
	 */
	public static function can_preview($request)
	{
		$post = get_post((int) $request['id']);

		if (! $post || ! SND_Live_Preview_Settings::is_enabled_for($post->post_type)) {
			return new WP_Error('snd_live_preview_invalid_post', __('Fuer diesen Inhalt ist keine Live-Vorschau aktiv.', 'snio-headless-live-preview'), array('status' => 404));
		}

		if (! current_user_can('edit_post', $post->ID)) {
			return new WP_Error('rest_forbidden', __('Keine Berechtigung.', 'snio-headless-live-preview'), array('status' => rest_authorization_required_code()));
		}

		return true;
	}

	/**
	 * @param WP_REST_Request $request
	 * @return WP_REST_Response|WP_Error
	 */
	public static function preview($request)
	{
		$post      = get_post((int) $request['id']);
		$post_type = get_post_type_object($post->post_type);
		$form      = $request->get_body_params();

		if (! $post_type || ! $post_type->show_in_rest) {
			return new WP_Error('snd_live_preview_no_rest', __('Dieser Inhaltstyp ist nicht in der REST-API verfuegbar.', 'snio-headless-live-preview'), array('status' => 400));
		}

		self::$overrides = self::collect_overrides($form);

		self::lock_writes();
		add_filter('rest_prepare_' . $post->post_type, array(__CLASS__, 'apply_overrides'), 0, 3);

		$acf_active = function_exists('acf_setup_meta') && ! empty($form['acf']) && is_array($form['acf']);
		if ($acf_active) {
			acf_setup_meta($form['acf'], $post->ID, true);
		}

		$data = self::fetch($post, $post_type);

		if ($acf_active) {
			acf_reset_meta($post->ID);
		}

		remove_filter('rest_prepare_' . $post->post_type, array(__CLASS__, 'apply_overrides'), 0);
		self::unlock_writes();
		self::$overrides = array();

		if (is_wp_error($data)) {
			return $data;
		}

		/**
		 * Letzte Chance, die Vorschau-Daten anzupassen, bevor sie per
		 * postMessage ans Frontend gehen.
		 *
		 * @param array   $data Antwort des REST-Endpunkts.
		 * @param WP_Post $post
		 * @param array   $form Ungespeicherte Formularwerte.
		 */
		$data = apply_filters('snd_live_preview_data', $data, $post, $form);

		$response = rest_ensure_response(array('data' => $data));
		$response->header('Cache-Control', 'no-store');

		return $response;
	}

	/**
	 * Fuehrt den REST-Aufruf aus, den das Frontend selbst machen wuerde.
	 *
	 * @param WP_Post      $post
	 * @param WP_Post_Type $post_type
	 * @return array|WP_Error
	 */
	private static function fetch($post, $post_type)
	{
		$namespace = $post_type->rest_namespace ? $post_type->rest_namespace : 'wp/v2';
		$rest_base = $post_type->rest_base ? $post_type->rest_base : $post_type->name;
		$route     = sprintf('/%s/%s/%d', trim($namespace, '/'), $rest_base, $post->ID);

		/**
		 * Filtert die REST-Route, aus der die Vorschau-Daten stammen.
		 * Nuetzlich, wenn das Frontend einen eigenen Endpunkt verwendet.
		 *
		 * @param string  $route
		 * @param WP_Post $post
		 */
		$route = apply_filters('snd_live_preview_rest_route', $route, $post);

		$query = array();
		wp_parse_str((string) SND_Live_Preview_Settings::get('rest_query'), $query);

		$inner = new WP_REST_Request('GET', $route);
		$inner->set_query_params($query);

		$server   = rest_get_server();
		$response = rest_do_request($inner);
		$response = apply_filters('rest_post_dispatch', rest_ensure_response($response), $server, $inner);

		if ($response->is_error()) {
			return $response->as_error();
		}

		$embed = isset($query['_embed']) ? rest_parse_embed_param($query['_embed']) : false;

		return $server->response_to_data($response, $embed);
	}

	/**
	 * Liest die Kernfelder aus dem klassischen Editor-Formular.
	 *
	 * @param array $form
	 * @return array
	 */
	private static function collect_overrides($form)
	{
		$map = array(
			'post_title' => 'title',
			'content'    => 'content',
			'excerpt'    => 'excerpt',
			'post_name'  => 'slug',
		);

		$overrides = array();
		foreach ($map as $input => $key) {
			if (isset($form[$input]) && is_string($form[$input])) {
				$overrides[$key] = $form[$input];
			}
		}

		// Leerer Slug im Formular = WordPress wuerde ihn beim Speichern
		// aus dem Titel bilden. Dann lieber den bisherigen behalten.
		if (isset($overrides['slug']) && '' === $overrides['slug']) {
			unset($overrides['slug']);
		}

		return $overrides;
	}

	/**
	 * Ersetzt in der REST-Antwort die Felder, die im Formular geaendert
	 * wurden. Rendering wie in WP_REST_Posts_Controller.
	 *
	 * @param WP_REST_Response $response
	 * @param WP_Post          $post
	 * @param WP_REST_Request  $request
	 * @return WP_REST_Response
	 */
	public static function apply_overrides($response, $post, $request)
	{
		$data = $response->get_data();
		$o    = self::$overrides;

		// Fuer the_content & Co. muss der globale Beitrag die neuen Werte
		// tragen - Shortcodes und Filter lesen haeufig $post direkt.
		$preview_post = clone $post;
		if (isset($o['title'])) {
			$preview_post->post_title = $o['title'];
		}
		if (isset($o['content'])) {
			$preview_post->post_content = $o['content'];
		}
		if (isset($o['excerpt'])) {
			$preview_post->post_excerpt = $o['excerpt'];
		}

		$previous_post   = isset($GLOBALS['post']) ? $GLOBALS['post'] : null;
		$GLOBALS['post'] = $preview_post;
		setup_postdata($preview_post);

		if (isset($o['title'], $data['title'])) {
			$data['title']['rendered'] = apply_filters('the_title', $o['title'], $post->ID);
			if (isset($data['title']['raw'])) {
				$data['title']['raw'] = $o['title'];
			}
		}

		if (isset($o['content'], $data['content'])) {
			$data['content']['rendered'] = post_password_required($post) ? '' : apply_filters('the_content', $o['content']);
			if (isset($data['content']['raw'])) {
				$data['content']['raw'] = $o['content'];
			}
		}

		if (isset($o['excerpt'], $data['excerpt'])) {
			$excerpt = '' !== $o['excerpt'] ? $o['excerpt'] : wp_trim_excerpt('', $preview_post);
			$data['excerpt']['rendered'] = post_password_required($post) ? '' : apply_filters('the_excerpt', apply_filters('get_the_excerpt', $excerpt, $preview_post));
			if (isset($data['excerpt']['raw'])) {
				$data['excerpt']['raw'] = $o['excerpt'];
			}
		}

		if (isset($o['slug'], $data['slug'])) {
			$data['slug'] = sanitize_title($o['slug']);
		}

		$GLOBALS['post'] = $previous_post;
		if ($previous_post instanceof WP_Post) {
			setup_postdata($previous_post);
		} else {
			wp_reset_postdata();
		}

		$response->set_data($data);

		return $response;
	}

	// ------------------------------------------------------------------
	// Schreibschutz
	//
	// ACF faengt beim Simulieren des Speicherns alle eigenen Schreib-
	// zugriffe ab. Feldtyp-Hooks (acf/update_value) anderer Plugins koennten
	// aber trotzdem update_post_meta() aufrufen. Eine Vorschau darf
	// niemals etwas speichern - deshalb wird das hier hart unterbunden.
	// ------------------------------------------------------------------

	/**
	 * @return void
	 */
	private static function lock_writes()
	{
		foreach (array('add', 'update', 'delete') as $action) {
			add_filter($action . '_post_metadata', array(__CLASS__, 'block_write'), PHP_INT_MAX);
		}
		add_filter('acf/pre_update_metadata', array(__CLASS__, 'block_write'), PHP_INT_MAX);
		add_filter('acf/pre_delete_metadata', array(__CLASS__, 'block_write'), PHP_INT_MAX);
	}

	/**
	 * @return void
	 */
	private static function unlock_writes()
	{
		foreach (array('add', 'update', 'delete') as $action) {
			remove_filter($action . '_post_metadata', array(__CLASS__, 'block_write'), PHP_INT_MAX);
		}
		remove_filter('acf/pre_update_metadata', array(__CLASS__, 'block_write'), PHP_INT_MAX);
		remove_filter('acf/pre_delete_metadata', array(__CLASS__, 'block_write'), PHP_INT_MAX);
	}

	/**
	 * Gibt einen Wert != null zurueck und bricht damit den Schreibvorgang ab.
	 *
	 * @param mixed $check
	 * @return mixed
	 */
	public static function block_write($check)
	{
		return null === $check ? false : $check;
	}
}
