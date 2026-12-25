<?php
/**
 * Buttons that act on the site.
 *
 * @package Beepo
 */

defined( 'ABSPATH' ) || exit;

/**
 * When someone presses a button on a card, Beepo POSTs a signed body to
 * /wp-json/beepo/v1/action. This class checks the signature and runs the matching handler.
 */
class Beepo_Actions {

	const MAX_AGE = 300;
	/** Payload field with this site's own proof that it made the button. */
	const PROOF = 'site_proof';

	/**
	 * Registers the REST route.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'beepo_action_handlers', array( __CLASS__, 'test_handler' ) );
	}

	/**
	 * The test card's button: proves a tap gets from Beepo back to this site.
	 *
	 * @param array $handlers Handlers by button id.
	 * @return array
	 */
	public static function test_handler( $handlers ) {
		$handlers['beepo.test'] = array( __CLASS__, 'test_press' );
		return $handlers;
	}

	/**
	 * Remembers the tap, for the settings page.
	 *
	 * @param array  $payload Button payload.
	 * @param string $who     Who pressed.
	 * @return string
	 */
	public static function test_press( $payload, $who ) {
		update_option(
			'beepo_button_test',
			array(
				'time' => time(),
				'who'  => $who,
			),
			false
		);
		/* translators: %s: site name */
		return sprintf( __( 'Buttons work: %s got your tap.', 'beepo' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
	}

	/**
	 * The route.
	 */
	public static function routes() {
		register_rest_route(
			'beepo/v1',
			'/action',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => array( __CLASS__, 'verify' ),
			)
		);
	}

	/**
	 * Where buttons point.
	 *
	 * @return string
	 */
	public static function url() {
		return rest_url( 'beepo/v1/action' );
	}

	/**
	 * This site's proof for one button: made with the site's own salt, which Beepo never sees. So Beepo can
	 * only pass on a tap on a button this site put on a card, not make up another action or another id.
	 *
	 * @param string $action_id Handler id, like comment.approve.
	 * @param array  $payload   Payload, with or without a proof.
	 * @return string
	 */
	public static function proof( $action_id, array $payload ) {
		unset( $payload[ self::PROOF ] );
		return hash_hmac( 'sha256', 'beepo-button|' . $action_id . '|' . wp_json_encode( self::sorted( $payload ) ), wp_salt( 'auth' ) );
	}

	/**
	 * Adds the proof to a card's buttons that point at this site.
	 *
	 * @param array $actions Buttons.
	 * @return array
	 */
	public static function prove( array $actions ) {
		foreach ( $actions as $i => $action ) {
			if ( ! isset( $action['id'], $action['url'] ) || self::url() !== $action['url'] ) {
				continue;
			}
			$payload                  = isset( $action['payload'] ) && is_array( $action['payload'] ) ? $action['payload'] : array();
			$payload[ self::PROOF ]   = self::proof( (string) $action['id'], $payload );
			$actions[ $i ]['payload'] = $payload;
		}
		return $actions;
	}

	/**
	 * Sorts keys at every level: a payload can come back from Beepo in another order.
	 *
	 * @param array $data Data.
	 * @return array
	 */
	private static function sorted( array $data ) {
		ksort( $data );
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$data[ $key ] = self::sorted( $value );
			}
		}
		return $data;
	}

	/**
	 * The user buttons act as, picked by an administrator. 0 when nobody was picked or the user is gone.
	 *
	 * @return int
	 */
	public static function user_id() {
		$user_id = (int) Beepo_Settings::get( 'action_user', 0 );
		return $user_id && get_userdata( $user_id ) ? $user_id : 0;
	}

	/**
	 * The administrator who connects the site is who buttons act as, until they pick someone else.
	 */
	public static function adopt_user() {
		if ( ! self::user_id() && current_user_can( 'manage_options' ) ) {
			Beepo_Settings::update( array( 'action_user' => get_current_user_id() ) );
		}
	}

	/**
	 * Whether cards can carry buttons: a signing secret is saved, someone is picked for buttons to act as,
	 * and the site is reachable on https.
	 *
	 * @return bool
	 */
	public static function buttons_available() {
		if ( '' === Beepo_Settings::secret() || ! self::user_id() ) {
			return false;
		}
		$url    = self::url();
		$host   = (string) wp_parse_url( $url, PHP_URL_HOST );
		$public = 0 === strpos( $url, 'https://' ) && ! in_array( $host, array( 'localhost', '127.0.0.1' ), true ) && ! preg_match( '/\.(local|test|localhost)$/', $host );
		/**
		 * Whether cards get buttons. Beepo only calls public https addresses, so local sites get none.
		 *
		 * @param bool $public Whether the REST URL looks public and https.
		 */
		return (bool) apply_filters( 'beepo_buttons_available', $public );
	}

	/**
	 * Checks x-beepo-signature: t=<unix time>,v1=<hex HMAC-SHA256 of "t.body" with the signing secret>.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function verify( WP_REST_Request $request ) {
		$secret = Beepo_Settings::secret();
		if ( '' === $secret ) {
			return new WP_Error( 'beepo_no_secret', __( 'No signing secret is saved in the Beepo plugin.', 'beepo' ), array( 'status' => 401 ) );
		}
		$check = self::check_signature( (string) $request->get_header( 'x-beepo-signature' ), $request->get_body(), $secret, time() );
		return true === $check ? true : new WP_Error( 'beepo_signature', $check, array( 'status' => 401 ) );
	}

	/**
	 * Signature check, kept apart from WordPress so it can be tested on its own.
	 *
	 * @param string $header Header value.
	 * @param string $body   Raw request body.
	 * @param string $secret Signing secret.
	 * @param int    $now    Current unix time.
	 * @return true|string True, or why it failed.
	 */
	public static function check_signature( $header, $body, $secret, $now ) {
		$parts = array();
		foreach ( explode( ',', $header ) as $piece ) {
			$kv = explode( '=', trim( $piece ), 2 );
			if ( 2 === count( $kv ) ) {
				$parts[ $kv[0] ] = $kv[1];
			}
		}
		if ( empty( $parts['t'] ) || empty( $parts['v1'] ) ) {
			return 'missing signature';
		}
		if ( abs( $now - (int) $parts['t'] ) > self::MAX_AGE ) {
			return 'signature too old';
		}
		$expected = hash_hmac( 'sha256', $parts['t'] . '.' . $body, $secret );
		return hash_equals( $expected, strtolower( $parts['v1'] ) ) ? true : 'bad signature';
	}

	/**
	 * Runs a press.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function handle( WP_REST_Request $request ) {
		$press = json_decode( $request->get_body(), true );
		if ( ! is_array( $press ) || empty( $press['action_id'] ) ) {
			return new WP_REST_Response( array( 'error' => 'not a button press' ), 400 );
		}

		// A press is run once, even if Beepo or a proxy sends it twice.
		$seen = 'beepo_press_' . md5( (string) ( $press['id'] ?? '' ) );
		if ( ! empty( $press['id'] ) && get_transient( $seen ) ) {
			return new WP_REST_Response( array( 'ok' => true, 'message' => __( 'Already done', 'beepo' ) ), 200 );
		}

		$handlers = self::handlers();
		$action   = (string) $press['action_id'];
		if ( ! isset( $handlers[ $action ] ) ) {
			return new WP_REST_Response( array( 'error' => 'unknown button ' . $action ), 404 );
		}

		$payload = is_array( $press['payload'] ?? null ) ? $press['payload'] : array();
		$proof   = is_string( $payload[ self::PROOF ] ?? null ) ? $payload[ self::PROOF ] : '';
		if ( ! hash_equals( self::proof( $action, $payload ), $proof ) ) {
			return new WP_REST_Response( array( 'error' => __( 'This site didn’t make that button, or it’s from before Beepo was updated. Open it in WordPress instead.', 'beepo' ) ), 403 );
		}
		unset( $payload[ self::PROOF ] );

		// Handlers run as a real user, so WordPress checks what they may do and other plugins see who changed things.
		$user_id = self::user_id();
		if ( ! $user_id ) {
			return new WP_REST_Response( array( 'error' => __( 'Pick who buttons act as in Settings › Beepo › Cards.', 'beepo' ) ), 403 );
		}
		wp_set_current_user( $user_id );
		$who     = sanitize_text_field( (string) ( $press['user_name'] ?? '' ) );
		$result  = call_user_func( $handlers[ $action ], $payload, $who );

		if ( is_wp_error( $result ) ) {
			return new WP_REST_Response( array( 'error' => $result->get_error_message() ), 422 );
		}
		if ( ! empty( $press['id'] ) ) {
			set_transient( $seen, 1, DAY_IN_SECONDS );
		}
		return new WP_REST_Response(
			array(
				'ok'      => true,
				'message' => is_string( $result ) ? $result : __( 'Done', 'beepo' ),
			),
			200
		);
	}

	/**
	 * Handlers by button id. Each gets the button's payload and the presser's name, and returns a
	 * short message or a WP_Error. Add your own with the beepo_action_handlers filter.
	 *
	 * @return array<string, callable>
	 */
	public static function handlers() {
		return (array) apply_filters( 'beepo_action_handlers', array() );
	}
}
