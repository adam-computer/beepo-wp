<?php
/**
 * A MainWP Dashboard tells Beepo it is one, and how many client sites it manages, so agency setup in
 * Beepo can show how many of them joined ("12 of 40").
 *
 * @package Beepo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reports the dashboard's site count: when it connects, once a day, and soon after a site is added or removed.
 */
class Beepo_Dashboard {

	const HOOK = 'beepo_dashboard_report';
	/** Cache of what Beepo knows about this dashboard's chat. */
	const AGENCY = 'beepo_agency';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'beepo_daily', array( __CLASS__, 'report' ) );
		add_action( self::HOOK, array( __CLASS__, 'report' ) );
		add_action( 'mainwp_added_new_site', array( __CLASS__, 'soon' ) );
		add_action( 'mainwp_delete_site', array( __CLASS__, 'soon' ) );
	}

	/**
	 * What this site is besides a site: a MainWP Dashboard and its number of client sites, or null.
	 *
	 * @return array|null
	 */
	public static function info() {
		if ( ! class_exists( '\MainWP\Dashboard\MainWP_DB' ) ) {
			return null;
		}
		$sites = null;
		try {
			$db = \MainWP\Dashboard\MainWP_DB::instance();
			if ( method_exists( $db, 'get_websites_count' ) ) {
				$sites = (int) $db->get_websites_count( null, true );
			}
		} catch ( \Throwable $e ) {
			$sites = null;
		}
		return array(
			'kind'  => 'mainwp',
			'sites' => $sites,
		);
	}

	/**
	 * Reports in a minute, once, after MainWP adds or removes a site.
	 */
	public static function soon() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK );
		}
	}

	/**
	 * Sends the count to Beepo.
	 */
	public static function report() {
		$info  = self::info();
		$token = Beepo_Settings::token();
		if ( null === $info || '' === $token || '' !== Beepo_Settings::copy_of() ) {
			return;
		}
		wp_remote_post(
			Beepo_Settings::api_url() . '/v1/connect/wordpress/dashboard',
			array(
				'timeout' => 5,
				'headers' => array(
					'content-type'  => 'application/json',
					'Authorization' => 'Bearer ' . $token,
				),
				'body'    => wp_json_encode( $info ),
			)
		);
	}

	/**
	 * The client sites MainWP manages, not suspended, by name.
	 *
	 * @return array<int, array{name: string, url: string}>
	 */
	public static function sites() {
		global $wpdb;
		if ( null === self::info() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- MainWP's own table, read on the settings page only.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT name, url FROM %i WHERE suspended = 0 ORDER BY name', $wpdb->prefix . 'mainwp_wp' ) );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'name' => (string) $row->name,
				'url'  => (string) $row->url,
			);
		}
		return $out;
	}

	/**
	 * A site address without scheme, www and trailing slash, to match MainWP's URLs with Beepo's.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function same( $url ) {
		$url = strtolower( trim( (string) $url ) );
		$url = preg_replace( '#^https?://(www\.)?#', '', $url );
		return rtrim( (string) $url, '/' );
	}

	/**
	 * What Beepo knows about this dashboard's chat: its agency key (hint only) and the client sites that joined.
	 * Cached for 15 seconds, so a page load doesn't ask twice; Refresh asks again.
	 *
	 * @param bool $fresh Skip the cache.
	 * @return array|WP_Error
	 */
	public static function agency( $fresh = false ) {
		$cached = $fresh ? false : get_transient( self::AGENCY );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$body = self::call( 'GET' );
		if ( ! is_wp_error( $body ) ) {
			set_transient( self::AGENCY, $body, 15 );
		}
		return $body;
	}

	/**
	 * The chat's agency key and a download link for Beepo with the key inside. Makes the key if the chat has none.
	 *
	 * @return array|WP_Error
	 */
	public static function agency_key() {
		delete_transient( self::AGENCY );
		return self::call( 'POST' );
	}

	/**
	 * Calls /v1/connect/wordpress/agency with this site's token.
	 *
	 * @param string $method GET or POST.
	 * @return array|WP_Error
	 */
	private static function call( $method ) {
		$token = Beepo_Settings::token();
		if ( '' === $token ) {
			return new WP_Error( 'beepo_agency', __( 'This dashboard isn’t connected to Beepo.', 'beepo' ) );
		}
		$response = wp_remote_request(
			Beepo_Settings::api_url() . '/v1/connect/wordpress/agency',
			array(
				'method'  => $method,
				'timeout' => 10,
				'headers' => array( 'Authorization' => 'Bearer ' . $token ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $body ) ) {
			$message = is_array( $body ) && isset( $body['error'] ) ? Beepo_Settings::clean_text( $body['error'] ) : sprintf( 'HTTP %d', $code );
			return new WP_Error( 'beepo_agency', $message );
		}
		// Only what the settings page uses: some of it is cached.
		$out = array( 'joined' => array() );
		foreach ( isset( $body['joined'] ) && is_array( $body['joined'] ) ? $body['joined'] : array() as $row ) {
			if ( is_array( $row ) && isset( $row['site'] ) ) {
				$out['joined'][] = array( 'site' => Beepo_Settings::clean_text( $row['site'] ) );
			}
		}
		$key = Beepo_Settings::clean_key( $body['key'] ?? '', 'beepo_wpk_' );
		if ( '' !== $key ) {
			$out['key'] = $key;
		}
		if ( isset( $body['download_url'] ) && is_string( $body['download_url'] ) ) {
			$out['download_url'] = esc_url_raw( $body['download_url'], array( 'https' ) );
		}
		return $out;
	}
}
