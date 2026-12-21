<?php
/**
 * Joining with an agency key.
 *
 * @package Beepo
 */

defined( 'ABSPATH' ) || exit;

/**
 * An agency key (beepo_wpk_…) joins the site to the agency's chat without pressing Connect. The key
 * comes from the BEEPO_CONNECT_KEY constant in wp-config.php, the beepo_connect_key option (set by the
 * small key plugin, a dashboard code snippet, or pasted under Advanced), or a connect-key.php file that the
 * "Beepo with your key" zip carries, and the site trades it once,
 * server to server, for its own token and signing secret.
 */
class Beepo_Enroll {

	const OPTION = 'beepo_connect_key';
	/** Hash of a key that must not join again (after Disconnect or "It's a copy"). */
	const PAUSED = 'beepo_connect_key_paused';
	/** Last failure, shown on the settings page. */
	const ERROR = 'beepo_enroll_error';
	/** Set once the site joined with a key. */
	const JOINED = 'beepo_joined_with_key';
	const WAIT  = 'beepo_enroll_wait';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'beepo_enroll', array( __CLASS__, 'run' ) );
		add_action( 'beepo_heartbeat', array( __CLASS__, 'run' ) );
		add_action( 'admin_init', array( __CLASS__, 'run' ) );
		// Sites with WP-Cron turned off: try after a visit's page is sent, at most every 10 minutes.
		add_action( 'shutdown', array( __CLASS__, 'after_visit' ) );
		// The key plugin or a snippet just put a key here: join now, not in 5 minutes.
		add_action( 'add_option_' . self::OPTION, array( __CLASS__, 'soon' ) );
		add_action( 'update_option_' . self::OPTION, array( __CLASS__, 'soon' ) );
	}

	/**
	 * The agency key, if there is one.
	 *
	 * @return string
	 */
	public static function key() {
		if ( defined( 'BEEPO_CONNECT_KEY' ) ) {
			$key = (string) BEEPO_CONNECT_KEY;
		} else {
			$key = self::bundled();
			$key = '' !== $key ? $key : (string) get_option( self::OPTION, '' );
		}
		$key = trim( $key );
		return 0 === strpos( $key, 'beepo_wpk_' ) ? $key : '';
	}

	/**
	 * A key that came inside the plugin zip (the "Beepo with your key" download from Beepo). Moved into the
	 * option, so it stays after a plugin update replaces the folder. A newer zip's key replaces the old one.
	 *
	 * @return string
	 */
	public static function bundled() {
		$file = BEEPO_DIR . 'connect-key.php';
		if ( ! is_readable( $file ) ) {
			return '';
		}
		$key = trim( (string) include $file );
		// The option holds it now; without the file, "Forget the key" really forgets it.
		wp_delete_file( $file );
		if ( 0 !== strpos( $key, 'beepo_wpk_' ) ) {
			return '';
		}
		if ( (string) get_option( self::OPTION, '' ) !== $key ) {
			update_option( self::OPTION, $key, false );
		}
		return $key;
	}

	/**
	 * Asks Beepo whether the token from a key join still works. A 401 makes Beepo_Client::me() call token_gone().
	 */
	public static function check_token() {
		if ( Beepo_Settings::connected() && '' !== (string) get_option( self::JOINED, '' ) ) {
			Beepo_Client::me();
		}
	}

	/**
	 * Beepo no longer knows this site's token (its chat or source was deleted). A site that joined with a
	 * key forgets the dead keys and joins again with its key, or shows why it can't.
	 */
	public static function token_gone() {
		if ( '' === (string) get_option( self::JOINED, '' ) ) {
			return;
		}
		delete_option( Beepo_Settings::TOKEN );
		delete_option( Beepo_Settings::SECRET );
		delete_option( Beepo_Settings::SITE );
		delete_option( self::JOINED );
		delete_transient( 'beepo_me' );
		delete_transient( self::WAIT );
		self::soon();
	}

	/**
	 * Whether this key was stopped here (Disconnect, or this site is a copy).
	 *
	 * @param string $key Key.
	 * @return bool
	 */
	public static function paused( $key ) {
		return '' !== $key && hash_equals( (string) get_option( self::PAUSED, '' ), hash( 'sha256', $key ) );
	}

	/**
	 * Stops the current key from joining this site again, until another key is set.
	 */
	public static function pause() {
		$key = self::key();
		if ( '' !== $key ) {
			update_option( self::PAUSED, hash( 'sha256', $key ), false );
		}
		delete_option( self::JOINED );
	}

	/**
	 * Lets a key join again (someone pasted it, or pressed Join now).
	 */
	public static function unpause() {
		delete_option( self::PAUSED );
		delete_option( self::ERROR );
		delete_transient( self::WAIT );
	}

	/**
	 * Joins after a visit when WP-Cron can't be counted on. Waits until the page is sent where the server allows it.
	 */
	public static function after_visit() {
		if ( wp_doing_cron() || is_admin() || '' === self::key() || Beepo_Settings::connected() || get_transient( self::WAIT ) ) {
			return;
		}
		if ( ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) && ! self::cron_late() ) {
			return;
		}
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		self::run();
	}

	/**
	 * Whether the join that cron should have run is over 5 minutes late.
	 *
	 * @return bool
	 */
	private static function cron_late() {
		$next = wp_next_scheduled( 'beepo_enroll' );
		$next = $next ? $next : wp_next_scheduled( 'beepo_heartbeat' );
		return ! $next || $next < time() - 5 * MINUTE_IN_SECONDS;
	}

	/**
	 * Joins in a few seconds, from cron.
	 */
	public static function soon() {
		delete_transient( self::WAIT );
		// A new key on a site that joined before: its old keys may be dead.
		self::check_token();
		if ( ! wp_next_scheduled( 'beepo_enroll' ) ) {
			wp_schedule_single_event( time() + 5, 'beepo_enroll' );
		}
	}

	/**
	 * Joins if there is a key and the site isn't connected yet. Waits between tries.
	 *
	 * @return bool|null True when it joined, false when it failed, null when there was nothing to do.
	 */
	public static function run() {
		$key = self::key();
		if ( '' === $key || Beepo_Settings::connected() || self::paused( $key ) || get_transient( self::WAIT ) ) {
			return null;
		}
		set_transient( self::WAIT, 1, 10 * MINUTE_IN_SECONDS );
		$response = wp_remote_post(
			Beepo_Settings::api_url() . '/v1/connect/wordpress/enroll',
			array(
				'timeout' => 10,
				'headers' => array( 'content-type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'key'       => $key,
						'site'      => home_url(),
						'name'      => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
						'wordpress' => get_bloginfo( 'version' ),
						'plugin'    => BEEPO_VERSION,
						'dashboard' => Beepo_Dashboard::info(),
					)
				),
			)
		);
		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$body = is_wp_error( $response ) ? null : json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $body ) || empty( $body['token'] ) || empty( $body['signing_secret'] ) ) {
			$error = is_wp_error( $response ) ? $response->get_error_message() : ( is_array( $body ) && isset( $body['error'] ) ? (string) $body['error'] : __( 'Beepo didn’t answer.', 'beepo' ) );
			update_option(
				self::ERROR,
				array(
					'time'  => time(),
					'error' => $error,
					'code'  => is_array( $body ) && isset( $body['code'] ) ? (string) $body['code'] : '',
				),
				false
			);
			// A wrong key or a site that's already connected won't fix itself in 10 minutes.
			if ( in_array( $code, array( 400, 403, 409 ), true ) ) {
				set_transient( self::WAIT, 1, DAY_IN_SECONDS );
			}
			return false;
		}
		update_option( Beepo_Settings::TOKEN, (string) $body['token'], false );
		update_option( Beepo_Settings::SECRET, (string) $body['signing_secret'], false );
		Beepo_Settings::remember_site();
		update_option( self::JOINED, isset( $body['chat']['name'] ) ? (string) $body['chat']['name'] : '1', false );
		delete_option( self::ERROR );
		delete_transient( self::WAIT );
		delete_transient( 'beepo_me' );
		Beepo_Admin::welcome();
		return true;
	}
}
