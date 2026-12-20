<?php
/**
 * Settings page.
 *
 * @package Beepo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings › Beepo: connect, pick events, send a test, see the delivery log.
 */
class Beepo_Admin {

	const SLUG = 'beepo';

	/**
	 * Beepo web app.
	 */
	const APP_URL = 'https://app.beepo.dev';

	/**
	 * Beepo on the App Store.
	 */
	const APP_STORE = 'https://apps.apple.com/app/id6846046842';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_beepo_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_beepo_test', array( __CLASS__, 'test' ) );
		add_action( 'admin_post_beepo_enroll', array( __CLASS__, 'enroll' ) );
		add_action( 'admin_post_beepo_join_key', array( __CLASS__, 'join_key' ) );
		add_action( 'admin_post_beepo_checkin_test', array( __CLASS__, 'checkin_test' ) );
		add_action( 'admin_post_beepo_downtime', array( __CLASS__, 'downtime' ) );
		add_action( 'admin_post_beepo_connect', array( __CLASS__, 'connect' ) );
		add_action( 'admin_post_beepo_connected', array( __CLASS__, 'connected' ) );
		add_action( 'admin_post_beepo_pair', array( __CLASS__, 'pair' ) );
		add_action( 'admin_post_beepo_disconnect', array( __CLASS__, 'disconnect' ) );
		add_action( 'admin_post_beepo_site_moved', array( __CLASS__, 'site_moved' ) );
		add_action( 'admin_post_beepo_forget_copy', array( __CLASS__, 'forget_copy' ) );
		add_action( 'admin_notices', array( __CLASS__, 'copy_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'connect_notice' ) );
		add_action( 'wp_ajax_beepo_dismiss', array( __CLASS__, 'dismiss' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( BEEPO_FILE ), array( __CLASS__, 'links' ) );
	}

	/**
	 * The settings page's stylesheet, on that page only.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function assets( $hook ) {
		if ( 'settings_page_' . self::SLUG === $hook ) {
			wp_enqueue_style( 'beepo-admin', plugins_url( 'assets/admin.css', BEEPO_FILE ), array(), BEEPO_VERSION );
		}
	}

	/**
	 * Menu item.
	 */
	public static function menu() {
		add_options_page( __( 'Beepo', 'beepo' ), __( 'Beepo', 'beepo' ), 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Settings', 'beepo' ) . '</a>' );
		return $links;
	}

	/**
	 * Page address.
	 *
	 * @param array $args Query args.
	 * @return string
	 */
	public static function page_url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'options-general.php' ) );
	}

	/**
	 * One dismissible notice on the dashboard and Plugins screen until the plugin is connected.
	 */
	public static function connect_notice() {
		$screen = get_current_screen();
		if ( Beepo_Settings::connected() || ! current_user_can( 'manage_options' ) || ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) || get_user_meta( get_current_user_id(), 'beepo_notice_dismissed', true ) ) {
			return;
		}
		printf(
			'<div class="notice notice-info is-dismissible beepo-connect-notice"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'Beepo is installed. Connect it to start getting alerts on your phone.', 'beepo' ),
			esc_url( self::page_url() ),
			esc_html__( 'Connect Beepo', 'beepo' )
		);
		wp_enqueue_script( 'beepo-notice', plugins_url( 'assets/notice.js', BEEPO_FILE ), array(), BEEPO_VERSION, true );
		wp_localize_script( 'beepo-notice', 'beepoNotice', array( 'nonce' => wp_create_nonce( 'beepo_dismiss' ) ) );
	}

	/**
	 * On every admin screen while this looks like a copy of the connected site: nothing is sent until
	 * someone says what it is.
	 */
	public static function copy_notice() {
		$copy_of = Beepo_Settings::copy_of();
		$screen  = get_current_screen();
		// The settings page shows its own box.
		if ( '' === $copy_of || ! current_user_can( 'manage_options' ) || ( $screen && 'settings_page_beepo' === $screen->id ) ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %s: the original site's address */
					__( 'Beepo has paused: this site looks like a copy of %s (staging, a clone or a move), so its cards would land in that site’s chat.', 'beepo' ),
					$copy_of
				)
			),
			esc_url( self::page_url() ),
			esc_html__( 'Tell Beepo what this site is', 'beepo' )
		);
	}

	/**
	 * "This is the same site, it moved here": the keys belong to this address now.
	 */
	public static function site_moved() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You can’t do that.', 'beepo' ) );
		}
		check_admin_referer( 'beepo_site_moved' );
		Beepo_Settings::remember_site();
		self::back( array( 'beepo_saved' => 1 ) );
	}

	/**
	 * "It's a copy": forgets the keys here only, so this copy can be connected on its own.
	 */
	public static function forget_copy() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You can’t do that.', 'beepo' ) );
		}
		check_admin_referer( 'beepo_forget_copy' );
		Beepo_Settings::forget_keys();
		self::back( array() );
	}

	/**
	 * Remembers that the notice was closed.
	 */
	public static function dismiss() {
		check_ajax_referer( 'beepo_dismiss' );
		update_user_meta( get_current_user_id(), 'beepo_notice_dismissed', 1 );
		wp_send_json_success();
	}

	/**
	 * Saves the form.
	 */
	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You can’t change these settings.', 'beepo' ) );
		}
		check_admin_referer( 'beepo_save' );

		$token = isset( $_POST['beepo_token'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['beepo_token'] ) ) ) : '';
		if ( '' !== $token && false === strpos( $token, '•' ) ) {
			if ( 0 !== strpos( $token, 'beepo_tk_' ) ) {
				self::back( array( 'beepo_error' => 'token' ) );
			}
			update_option( Beepo_Settings::TOKEN, $token, false );
			Beepo_Settings::remember_site();
			delete_transient( 'beepo_test_result' );
		}
		if ( ! empty( $_POST['beepo_forget_token'] ) ) {
			delete_option( Beepo_Settings::TOKEN );
			delete_transient( 'beepo_test_result' );
		}
		$secret = isset( $_POST['beepo_secret'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['beepo_secret'] ) ) ) : '';
		if ( '' !== $secret && false === strpos( $secret, '•' ) ) {
			if ( 0 !== strpos( $secret, 'beepo_sk_' ) ) {
				self::back( array( 'beepo_error' => 'secret' ) );
			}
			update_option( Beepo_Settings::SECRET, $secret, false );
		}
		if ( ! empty( $_POST['beepo_forget_secret'] ) ) {
			delete_option( Beepo_Settings::SECRET );
		}

		$key = isset( $_POST['beepo_connect_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['beepo_connect_key'] ) ) ) : '';
		if ( '' !== $key && false === strpos( $key, '•' ) && ! defined( 'BEEPO_CONNECT_KEY' ) ) {
			if ( 0 !== strpos( $key, 'beepo_wpk_' ) ) {
				self::back( array( 'beepo_error' => 'key' ) );
			}
			Beepo_Enroll::unpause();
			update_option( Beepo_Enroll::OPTION, $key, false );
			Beepo_Enroll::run();
		}
		if ( ! empty( $_POST['beepo_forget_key'] ) ) {
			delete_option( Beepo_Enroll::OPTION );
			delete_option( Beepo_Enroll::ERROR );
		}

		$tab = isset( $_POST['beepo_tab'] ) ? sanitize_key( wp_unslash( $_POST['beepo_tab'] ) ) : 'connection';
		$tab = in_array( $tab, array( 'connection', 'cards', 'mainwp' ), true ) ? $tab : 'connection';

		// Each tab saves only what it shows; the rest keeps its saved value.
		$checkin = (string) Beepo_Settings::get( 'checkin_url', '' );
		if ( 'connection' === $tab ) {
			$checkin = isset( $_POST['checkin_url'] ) ? trim( esc_url_raw( wp_unslash( $_POST['checkin_url'] ) ) ) : '';
			if ( '' !== $checkin && ! Beepo_Heartbeat::valid_url( $checkin ) ) {
				self::back( array( 'beepo_error' => 'checkin', 'tab' => $tab ) );
			}
		}

		$events = (array) Beepo_Settings::get( 'events', array() );
		$posted = isset( $_POST['events'] ) && is_array( $_POST['events'] ) ? map_deep( wp_unslash( $_POST['events'] ), 'sanitize_text_field' ) : array();
		foreach ( self::tab_integrations( $tab ) as $integration ) {
			foreach ( array_keys( $integration->events() ) as $event_id ) {
				$row                 = isset( $posted[ $event_id ] ) && is_array( $posted[ $event_id ] ) ? $posted[ $event_id ] : array();
				$priority            = isset( $row['priority'] ) && in_array( $row['priority'], array( 'low', 'normal', 'high' ), true ) ? $row['priority'] : 'normal';
				$events[ $event_id ] = array(
					'on'       => ! empty( $row['on'] ),
					'priority' => $priority,
				);
			}
		}

		$values = array(
			'events'       => $events,
			'checkin_url'  => $checkin,
			// Pasting another URL under Advanced makes it a check-in of your own.
			'checkin_auto' => Beepo_Settings::get( 'checkin_auto' ) && Beepo_Settings::get( 'checkin_url' ) === $checkin,
		);
		if ( 'cards' === $tab ) {
			$values['customer_details'] = ! empty( $_POST['customer_details'] );
			$values['form_fields']      = ! empty( $_POST['form_fields'] );
			$values['action_user']      = isset( $_POST['action_user'] ) ? absint( $_POST['action_user'] ) : 0;
			// Only shown with WooCommerce.
			if ( isset( $_POST['order_min_total'] ) ) {
				$values['order_min_total'] = max( 0, (float) sanitize_text_field( wp_unslash( $_POST['order_min_total'] ) ) );
				$values['order_ring']      = ! empty( $_POST['order_ring'] );
			}
		}
		Beepo_Settings::update( $values );
		if ( 'connection' === $tab && $checkin ) {
			Beepo_Heartbeat::ping();
		}
		self::back( array( 'beepo_saved' => 1, 'tab' => $tab ) );
	}

	/**
	 * Sends a test card right away and shows the result.
	 */
	public static function test() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You can’t do that.', 'beepo' ) );
		}
		check_admin_referer( 'beepo_test' );
		$card   = array(
			'event'   => 'beepo.test',
			/* translators: %s: site name */
			'title'   => sprintf( __( 'Test from %s', 'beepo' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			'message' => __( 'The WordPress plugin is connected. Cards for the events you ticked will arrive here.', 'beepo' ),
			'status'  => 'success',
			'actions' => Beepo_Events::buttons( array( Beepo_Events::button( 'beepo.test', __( 'Tap to test buttons', 'beepo' ), array( 'sent' => time() ), 'primary' ) ) ),
			'url'     => self::page_url(),
			'data'    => array(
				'site'      => home_url( '/' ),
				'wordpress' => get_bloginfo( 'version' ),
				'plugin'    => BEEPO_VERSION,
			),
		);
		if ( $card['actions'] ) {
			$card['message'] = __( 'The WordPress plugin is connected. Tap the button to check that buttons reach the site.', 'beepo' );
		} else {
			unset( $card['actions'] );
		}
		$result = Beepo_Client::send( Beepo_Queue::clean( $card ), 10 );
		Beepo_Log::add( 'beepo.test', $card['title'], $result['ok'] ? 'sent' : 'failed', $result['code'], $result['error'] );
		set_transient(
			'beepo_test_result',
			array(
				'ok'    => (bool) $result['ok'],
				'time'  => time(),
				'title' => $card['title'],
				'error' => $result['error'] ? $result['error'] : ( $result['code'] ? 'HTTP ' . $result['code'] : '' ),
				'button' => ! empty( $card['actions'] ),
			),
			DAY_IN_SECONDS
		);
		self::back( array( 'beepo_test' => $result['ok'] ? 'ok' : 'fail' ) );
	}

	/**
	 * "Connect to Beepo": asks Beepo for a connect link and sends the browser there. Beepo sends it back
	 * to connected() with a one-time code.
	 */
	public static function connect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You can’t do that.', 'beepo' ) );
		}
		check_admin_referer( 'beepo_connect' );
		$state = wp_generate_password( 40, false );
		update_option(
			'beepo_connect_state',
			array(
				'state' => $state,
				'time'  => time(),
			),
			false
		);
		$response = wp_remote_post(
			Beepo_Settings::api_url() . '/v1/connect/wordpress/start',
			array(
				'timeout' => 10,
				'headers' => array( 'content-type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'site'       => home_url(),
						'name'       => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
						'return_url' => admin_url( 'admin-post.php?action=beepo_connected' ),
						'state'      => $state,
					)
				),
			)
		);
		$body = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
		$url  = is_array( $body ) && isset( $body['url'] ) ? (string) $body['url'] : '';
		if ( 0 !== strpos( $url, 'https://' ) ) {
			self::connect_failed( is_wp_error( $response ) ? $response->get_error_message() : ( is_array( $body ) && isset( $body['error'] ) ? (string) $body['error'] : __( 'Beepo didn’t answer.', 'beepo' ) ) );
		}
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Beepo's own connect page.
		wp_redirect( $url );
		exit;
	}

	/**
	 * Back from Beepo with a one-time code: checks it is the connect this site started, then claims the keys.
	 */
	public static function connected() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You can’t do that.', 'beepo' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the state started by connect() is the check.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['beepo_code'] ) ? sanitize_text_field( wp_unslash( $_GET['beepo_code'] ) ) : '';
		// phpcs:enable
		$saved = get_option( 'beepo_connect_state' );
		delete_option( 'beepo_connect_state' );
		if ( ! is_array( $saved ) || '' === $state || ! hash_equals( (string) $saved['state'], $state ) || time() - (int) $saved['time'] > HOUR_IN_SECONDS ) {
			self::connect_failed( __( 'This connect link is old or wasn’t started here. Press Connect to Beepo again.', 'beepo' ) );
		}
		self::claim( $code );
	}

	/**
	 * "Have a pairing code?": the code from the Beepo app.
	 */
	public static function pair() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You can’t do that.', 'beepo' ) );
		}
		check_admin_referer( 'beepo_pair' );
		$code = isset( $_POST['beepo_pair_code'] ) ? sanitize_text_field( wp_unslash( $_POST['beepo_pair_code'] ) ) : '';
		if ( '' === trim( $code ) ) {
			self::connect_failed( __( 'Type the pairing code from the Beepo app.', 'beepo' ) );
		}
		self::claim( $code );
	}

	/**
	 * Trades a code for the token and signing secret, saves them, and sends a welcome card.
	 *
	 * @param string $code One-time code.
	 */
	private static function claim( $code ) {
		$response = wp_remote_post(
			Beepo_Settings::api_url() . '/v1/connect/wordpress/claim',
			array(
				'timeout' => 10,
				'headers' => array( 'content-type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'code'      => $code,
						'site'      => home_url(),
						'name'      => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
						'wordpress' => get_bloginfo( 'version' ),
						'plugin'    => BEEPO_VERSION,
						'dashboard' => Beepo_Dashboard::info(),
					)
				),
			)
		);
		$body = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || empty( $body['token'] ) || empty( $body['signing_secret'] ) ) {
			self::connect_failed( is_wp_error( $response ) ? $response->get_error_message() : ( is_array( $body ) && isset( $body['error'] ) ? (string) $body['error'] : __( 'Beepo didn’t answer.', 'beepo' ) ) );
		}
		update_option( Beepo_Settings::TOKEN, (string) $body['token'], false );
		update_option( Beepo_Settings::SECRET, (string) $body['signing_secret'], false );
		Beepo_Settings::remember_site();
		delete_transient( 'beepo_me' );
		delete_transient( 'beepo_test_result' );
		delete_option( 'beepo_button_test' );
		self::welcome();
		self::back( array( 'beepo_connected' => 1 ) );
	}

	/**
	 * The first card: what the site has, so the chat isn't empty.
	 */
	public static function welcome() {
		$found = array();
		foreach ( Beepo_Plugin::integrations() as $integration ) {
			if ( $integration->is_available() && ! in_array( $integration->id(), array( 'site', 'security', 'content' ), true ) ) {
				$found[] = $integration->label();
			}
		}
		$name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		Beepo_Client::send(
			Beepo_Queue::clean(
				array(
					'event'   => 'beepo.connected',
					/* translators: %s: site name */
					'title'   => sprintf( __( '%s is connected', 'beepo' ), $name ),
					/* translators: 1: WordPress version, 2: what was found */
					'message' => sprintf( __( 'WordPress %1$s%2$s. You’ll hear about crashes, new admins, failed logins and comments. Pick what to send in Settings › Beepo.', 'beepo' ), get_bloginfo( 'version' ), $found ? ' · ' . implode( ', ', $found ) : '' ),
					'status'  => 'success',
					'url'     => self::page_url(),
				)
			),
			10
		);
	}

	/**
	 * "Join with the agency key": tries now, also after Disconnect paused the key.
	 */
	public static function enroll() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You can’t do that.', 'beepo' ) );
		}
		check_admin_referer( 'beepo_enroll' );
		Beepo_Enroll::unpause();
		$joined = Beepo_Enroll::run();
		self::back( $joined ? array( 'beepo_connected' => 1 ) : array() );
	}

	/**
	 * "Connecting many client sites?": saves the agency key typed under Connect and joins right away.
	 */
	public static function join_key() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You can’t do that.', 'beepo' ) );
		}
		check_admin_referer( 'beepo_join_key' );
		$key = isset( $_POST['beepo_join_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['beepo_join_key'] ) ) ) : '';
		if ( defined( 'BEEPO_CONNECT_KEY' ) ) {
			$key = '';
		}
		if ( 0 !== strpos( $key, 'beepo_wpk_' ) ) {
			self::back( array( 'beepo_error' => 'key' ) );
		}
		update_option( Beepo_Enroll::OPTION, $key, false );
		delete_option( Beepo_Enroll::ERROR );
		Beepo_Enroll::unpause();
		delete_transient( Beepo_Enroll::WAIT );
		$joined = Beepo_Enroll::run();
		self::back( $joined ? array( 'beepo_connected' => 1 ) : array() );
	}

	/**
	 * Forgets the keys. The source stays in Beepo until it is deleted there.
	 */
	public static function disconnect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You can’t do that.', 'beepo' ) );
		}
		check_admin_referer( 'beepo_disconnect' );
		// The token stops working in Beepo too, so no copy of this site can keep sending with it.
		// A copy only forgets its own keys: the original site still uses them.
		$token = Beepo_Settings::token();
		if ( '' !== $token && '' === Beepo_Settings::copy_of() ) {
			wp_remote_post(
				Beepo_Settings::api_url() . '/v1/connect/wordpress/disconnect',
				array(
					'timeout' => 5,
					'headers' => array( 'Authorization' => 'Bearer ' . $token ),
				)
			);
		}
		Beepo_Settings::forget_keys();
		self::back( array( 'beepo_disconnected' => 1 ) );
	}

	/**
	 * The "Downtime alerts" part of the Connected box.
	 *
	 * @param array $settings Settings.
	 */
	private static function downtime_box( array $settings ) {
		if ( '' !== Beepo_Settings::copy_of() ) {
			return;
		}
		$state = isset( $_GET['beepo_downtime'] ) ? sanitize_key( $_GET['beepo_downtime'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$url   = (string) $settings['checkin_url'];
		$auto  = $url && ! empty( $settings['checkin_auto'] );
		$beat  = get_option( 'beepo_heartbeat' );
		$ctest = get_transient( 'beepo_checkin_test' );
		?>
		<div class="beepo-downtime">
			<h3><?php esc_html_e( 'Downtime alerts', 'beepo' ); ?></h3>
			<?php if ( 'failed' === $state ) : ?>
				<p class="beepo-bad">
					<?php
					/* translators: %s: reason */
					printf( esc_html__( '✗ That didn’t work: %s', 'beepo' ), esc_html( (string) get_transient( 'beepo_downtime_error' ) ) );
					?>
				</p>
			<?php endif; ?>
			<?php if ( $url ) : ?>
				<p class="beepo-ok">
					<?php
					echo esc_html(
						$auto
							? __( '✓ On. The site checks in with Beepo every 5 minutes, and you get a card when it misses 10 minutes.', 'beepo' )
							: __( '✓ On, with the check-in URL under Advanced.', 'beepo' )
					);
					?>
				</p>
				<?php if ( is_array( $beat ) ) : ?>
					<p class="description">
						<?php
						printf(
							/* translators: 1: time ago, 2: ok or failed */
							esc_html__( 'Last check-in %1$s ago: %2$s.', 'beepo' ),
							esc_html( human_time_diff( (int) $beat['time'] ) ),
							$beat['ok'] ? esc_html__( 'OK', 'beepo' ) : esc_html__( 'failed', 'beepo' )
						);
						?>
					</p>
				<?php endif; ?>
				<p>
					<button type="submit" form="beepo-checkin-test-form" class="button"><?php esc_html_e( 'Send a test alert', 'beepo' ); ?></button>
					<?php if ( $auto ) : ?>
						<button type="submit" form="beepo-downtime-off" class="button-link"><?php esc_html_e( 'Turn off', 'beepo' ); ?></button>
					<?php endif; ?>
				</p>
				<?php if ( is_array( $ctest ) && $ctest['time'] > time() - 10 * MINUTE_IN_SECONDS ) : ?>
					<p class="<?php echo $ctest['ok'] ? 'beepo-ok' : 'beepo-bad'; ?>">
						<?php
						if ( $ctest['ok'] ) {
							esc_html_e( '✓ Test alert sent: a “failed” card, then a “back up” card. Check your phone.', 'beepo' );
						} else {
							/* translators: %s: error */
							printf( esc_html__( '✗ The test alert wasn’t sent: %s', 'beepo' ), esc_html( $ctest['error'] ? $ctest['error'] : __( 'no answer from Beepo', 'beepo' ) ) );
						}
						?>
					</p>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="beepo-downtime-off">
					<input type="hidden" name="action" value="beepo_downtime">
					<input type="hidden" name="on" value="">
					<?php wp_nonce_field( 'beepo_downtime' ); ?>
				</form>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="beepo_downtime">
					<input type="hidden" name="on" value="1">
					<?php wp_nonce_field( 'beepo_downtime' ); ?>
					<?php submit_button( __( 'Tell me if this site goes down', 'beepo' ), 'secondary', 'beepo_downtime_on', false ); ?>
				</form>
				<p class="description"><?php esc_html_e( 'The site checks in with Beepo every 5 minutes. If it misses 10 minutes, because the site is down or its scheduled tasks stopped, you get a card. WP-Cron only runs when someone visits, so on a quiet site add a real cron job for wp-cron.php.', 'beepo' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * "Tell me if this site goes down": Beepo makes a check-in for this site (every 5 minutes, alert after
	 * 10 minutes without a ping) and the site starts pinging it. Off deletes it in Beepo.
	 */
	public static function downtime() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You can’t do that.', 'beepo' ) );
		}
		check_admin_referer( 'beepo_downtime' );
		$on    = ! empty( $_POST['on'] );
		$token = Beepo_Settings::token();
		if ( '' === $token || '' !== Beepo_Settings::copy_of() ) {
			self::back( array() );
		}
		$response = wp_remote_post(
			Beepo_Settings::api_url() . '/v1/connect/wordpress/checkin',
			array(
				'timeout' => 10,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'on'   => $on,
						'site' => home_url( '/' ),
						'name' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
					)
				),
			)
		);
		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$body = is_wp_error( $response ) ? null : json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $body ) ) {
			$why = is_wp_error( $response ) ? $response->get_error_message() : ( is_array( $body ) && ! empty( $body['error'] ) ? (string) $body['error'] : 'HTTP ' . $code );
			set_transient( 'beepo_downtime_error', $why, 5 * MINUTE_IN_SECONDS );
			self::back( array( 'beepo_downtime' => 'failed' ) );
		}
		if ( ! $on ) {
			Beepo_Settings::update(
				array(
					'checkin_url'  => '',
					'checkin_auto' => false,
				)
			);
			delete_option( 'beepo_heartbeat' );
			self::back( array( 'beepo_downtime' => 'off' ) );
		}
		$url = isset( $body['checkin']['url'] ) ? (string) $body['checkin']['url'] : '';
		if ( ! Beepo_Heartbeat::valid_url( $url ) ) {
			set_transient( 'beepo_downtime_error', __( 'Beepo answered without a check-in address.', 'beepo' ), 5 * MINUTE_IN_SECONDS );
			self::back( array( 'beepo_downtime' => 'failed' ) );
		}
		Beepo_Settings::update(
			array(
				'checkin_url'  => $url,
				'checkin_auto' => true,
			)
		);
		Beepo_Heartbeat::ping();
		self::back( array( 'beepo_downtime' => 'on' ) );
	}

	/**
	 * Back to the page with the reason connecting failed.
	 *
	 * @param string $why Reason.
	 */
	private static function connect_failed( $why ) {
		set_transient( 'beepo_connect_error', $why, 5 * MINUTE_IN_SECONDS );
		self::back( array( 'beepo_connect_failed' => 1 ) );
	}

	/**
	 * Tests the downtime check-in: reports a failure, then a good ping, so a "failed" card and a
	 * "back up" card arrive. The check-in ends up as it was: up.
	 */
	public static function checkin_test() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You can’t do that.', 'beepo' ) );
		}
		check_admin_referer( 'beepo_checkin_test' );
		$url = untrailingslashit( (string) Beepo_Settings::get( 'checkin_url', '' ) );
		if ( '' === $url || ! Beepo_Heartbeat::valid_url( $url ) ) {
			self::back( array() );
		}
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$fail = wp_remote_post(
			$url . '/fail',
			array(
				'timeout' => 10,
				'headers' => array( 'content-type' => 'text/plain' ),
				/* translators: %s: site name */
				'body'    => sprintf( __( 'Test from Settings › Beepo on %s. The site is fine: this is what a downtime alert looks like. A “back up” card follows.', 'beepo' ), $site ),
			)
		);
		$ok    = ! is_wp_error( $fail ) && 200 === (int) wp_remote_retrieve_response_code( $fail );
		$error = $ok ? '' : ( is_wp_error( $fail ) ? $fail->get_error_message() : 'HTTP ' . (int) wp_remote_retrieve_response_code( $fail ) );
		if ( $ok ) {
			// Back up straight away, so the test doesn't leave the check-in down.
			Beepo_Heartbeat::ping();
		}
		set_transient(
			'beepo_checkin_test',
			array(
				'ok'    => $ok,
				'time'  => time(),
				'error' => 404 === (int) wp_remote_retrieve_response_code( $fail ) ? __( 'Beepo doesn’t know this check-in URL. Was the check-in deleted, or its URL changed?', 'beepo' ) : $error,
			),
			HOUR_IN_SECONDS
		);
		self::back( array( 'beepo_checkin_tested' => 1 ) );
	}

	/**
	 * Redirects back to the page.
	 *
	 * @param array $args Query args.
	 */
	private static function back( array $args ) {
		wp_safe_redirect( self::page_url( $args ) );
		exit;
	}

	/**
	 * Masked value for a saved secret.
	 *
	 * @param string $value Secret.
	 * @return string
	 */
	private static function mask( $value ) {
		return '' === $value ? '' : substr( $value, 0, 9 ) . str_repeat( '•', 8 ) . substr( $value, -4 );
	}

	/**
	 * Integrations a tab shows: Cards has this site's own (only those it can use), Client sites has
	 * MainWP's (Beepo for MainWP on a MainWP Dashboard).
	 *
	 * @param string $tab Tab.
	 * @return Beepo_Integration[]
	 */
	private static function tab_integrations( $tab ) {
		$out = array();
		foreach ( Beepo_Plugin::integrations() as $integration ) {
			$mainwp = 'mainwp' === $integration->id();
			if ( ( 'mainwp' === $tab ) === $mainwp && $integration->is_available() ) {
				$out[] = $integration;
			}
		}
		return 'cards' === $tab || 'mainwp' === $tab ? $out : array();
	}

	/**
	 * Tabs: Connection, Client sites (MainWP Dashboards only, before Cards), Cards, Delivery log.
	 *
	 * @return array<string, string>
	 */
	private static function tabs() {
		$tabs = array( 'connection' => __( 'Connection', 'beepo' ) );
		if ( self::tab_integrations( 'mainwp' ) ) {
			$tabs['mainwp'] = __( 'Client sites', 'beepo' );
		}
		$tabs['cards'] = __( 'Cards', 'beepo' );
		$tabs['log']   = __( 'Delivery log', 'beepo' );
		return $tabs;
	}

	/**
	 * The event table of one integration.
	 *
	 * @param Beepo_Integration $integration Integration.
	 * @param array             $settings    Settings.
	 */
	private static function integration_events( $integration, array $settings ) {
		?>
		<h3><?php echo esc_html( $integration->label() ); ?></h3>
		<?php if ( $integration instanceof Beepo_Forms ) : ?>
			<p class="description">
				<?php
				/* translators: %s: plugin names */
				printf( esc_html__( 'Found: %s.', 'beepo' ), esc_html( implode( ', ', $integration->active_plugins() ) ) );
				?>
			</p>
		<?php endif; ?>
		<table class="widefat striped beepo-events" role="presentation">
			<tbody>
			<?php foreach ( $integration->events() as $event_id => $def ) : ?>
				<?php $setting = Beepo_Settings::event( $event_id ); ?>
				<tr>
					<td class="beepo-check">
						<label>
							<input type="checkbox" name="events[<?php echo esc_attr( $event_id ); ?>][on]" value="1" <?php checked( $setting['on'] ); ?>>
							<strong><?php echo esc_html( $def['label'] ); ?></strong>
						</label>
						<?php if ( ! empty( $def['help'] ) ) : ?>
							<br><span class="description"><?php echo esc_html( $def['help'] ); ?></span>
						<?php endif; ?>
					</td>
					<td class="beepo-priority">
						<select name="events[<?php echo esc_attr( $event_id ); ?>][priority]" aria-label="<?php esc_attr_e( 'Priority', 'beepo' ); ?>">
							<option value="high" <?php selected( $setting['priority'], 'high' ); ?>><?php esc_html_e( 'High', 'beepo' ); ?></option>
							<option value="normal" <?php selected( $setting['priority'], 'normal' ); ?>><?php esc_html_e( 'Normal', 'beepo' ); ?></option>
							<option value="low" <?php selected( $setting['priority'], 'low' ); ?>><?php esc_html_e( 'Low (silent)', 'beepo' ); ?></option>
						</select>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( '' !== $integration->settings_note() ) : ?>
			<p class="description"><?php echo esc_html( $integration->settings_note() ); ?></p>
		<?php endif; ?>
		<?php if ( $integration instanceof Beepo_Woo ) : ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="order_min_total"><?php esc_html_e( 'Only orders from', 'beepo' ); ?></label></th>
					<td>
						<input name="order_min_total" id="order_min_total" type="number" min="0" step="0.01" class="small-text" value="<?php echo esc_attr( (string) $settings['order_min_total'] ); ?>">
						<span class="description"><?php esc_html_e( '0 sends every order.', 'beepo' ); ?></span>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Ring for new orders', 'beepo' ); ?></th>
					<td>
						<label><input type="checkbox" name="order_ring" value="1" <?php checked( $settings['order_ring'] ); ?>> <?php esc_html_e( 'Ring through Focus and repeat every minute (up to 5 times) until someone opens the chat or taps Accept. For restaurants and pickup shops.', 'beepo' ); ?></label>
					</td>
				</tr>
			</table>
		<?php endif; ?>
		<?php
	}

	/**
	 * The page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$settings = Beepo_Settings::all();
		$token    = Beepo_Settings::token();
		$secret   = Beepo_Settings::secret();
		$me       = $token ? get_transient( 'beepo_me' ) : false;
		if ( $token && false === $me ) {
			$me = Beepo_Client::me();
			$me = is_wp_error( $me ) ? array( 'error' => $me->get_error_message() ) : $me;
			set_transient( 'beepo_me', $me, 10 * MINUTE_IN_SECONDS );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only flags after a redirect.
		$flags = array(
			'saved' => isset( $_GET['beepo_saved'] ),
			'test'  => isset( $_GET['beepo_test'] ) ? sanitize_key( $_GET['beepo_test'] ) : '',
			'error' => isset( $_GET['beepo_error'] ) ? sanitize_key( $_GET['beepo_error'] ) : '',
			'connected'    => isset( $_GET['beepo_connected'] ),
			'disconnected' => isset( $_GET['beepo_disconnected'] ),
			'failed'       => isset( $_GET['beepo_connect_failed'] ),
		);
		// phpcs:enable
		if ( $flags['saved'] ) {
			delete_transient( 'beepo_me' );
		}
		$copy_of    = Beepo_Settings::copy_of();
		$connected  = '' === $copy_of && $token && is_array( $me ) && isset( $me['chat']['name'] );
		// Connect comes back to wp-admin, which must be on the site's own address; else a pairing code.
		$same_host  = wp_parse_url( admin_url(), PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST );
		$chat_url   = $connected && isset( $me['chat']['id'] ) ? self::APP_URL . '/chats/' . rawurlencode( (string) $me['chat']['id'] ) : self::APP_URL;
		$test       = $connected ? get_transient( 'beepo_test_result' ) : false;
		/* translators: %s: site name */
		$test_title = sprintf( __( 'Test from %s', 'beepo' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		$errors     = array(
			'token'   => __( 'That doesn’t look like a source token. It starts with beepo_tk_.', 'beepo' ),
			'secret'  => __( 'That doesn’t look like a signing secret. It starts with beepo_sk_.', 'beepo' ),
			'checkin' => __( 'That doesn’t look like a check-in URL. It looks like https://in.beepo.dev/c/…', 'beepo' ),
			'key'     => __( 'That doesn’t look like an agency key. It starts with beepo_wpk_.', 'beepo' ),
		);
		$tabs = self::tabs();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which tab to show.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'connection';
		$tab = isset( $tabs[ $tab ] ) ? $tab : 'connection';
		$agency_key   = Beepo_Enroll::key();
		$joined_chat  = (string) get_option( Beepo_Enroll::JOINED, '' );
		$enroll_error = get_option( Beepo_Enroll::ERROR );
		?>
		<div class="wrap beepo-settings">
			<h1><?php esc_html_e( 'Beepo', 'beepo' ); ?></h1>
			<p><?php esc_html_e( 'Get a push on your phone when something on this site needs you.', 'beepo' ); ?></p>

			<?php if ( $flags['saved'] ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'beepo' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $flags['connected'] ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Connected. A welcome card is on its way to your phone.', 'beepo' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $flags['disconnected'] ) : ?>
				<div class="notice notice-info is-dismissible"><p><?php esc_html_e( 'Disconnected. The site’s key no longer works in Beepo, and the chat keeps its history. Connect again any time to pick up where you left off.', 'beepo' ); ?></p></div>
				<?php if ( '' !== $agency_key ) : ?>
					<div class="notice notice-info"><p><?php esc_html_e( 'The agency key on this site won’t join it again by itself. Press “Join with the agency key” to join again.', 'beepo' ); ?></p></div>
				<?php endif; ?>
			<?php endif; ?>
			<?php
			$connect_error = $flags['failed'] ? get_transient( 'beepo_connect_error' ) : false;
			if ( $connect_error ) :
				?>
				<div class="notice notice-error"><p><?php echo esc_html( sprintf( /* translators: %s: reason */ __( 'Couldn’t connect: %s', 'beepo' ), $connect_error ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $errors[ $flags['error'] ] ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $errors[ $flags['error'] ] ); ?></p></div>
			<?php endif; ?>
			<?php if ( class_exists( '\\MainWP\\Dashboard\\MainWP_DB' ) && ! class_exists( 'Beepo_MainWP_Addon' ) ) : ?>
				<div class="notice notice-info"><p><?php esc_html_e( 'This is a MainWP Dashboard. Client site cards (a site down or back up, failed syncs and updates, updates waiting) now come from the free Beepo for MainWP add-on. Install it next to Beepo to keep getting them.', 'beepo' ); ?> <a href="https://beepo.dev/recipes/mainwp" target="_blank" rel="noopener"><?php esc_html_e( 'Get Beepo for MainWP', 'beepo' ); ?></a></p></div>
			<?php endif; ?>

			<nav class="nav-tab-wrapper wp-clearfix" aria-label="<?php esc_attr_e( 'Beepo settings', 'beepo' ); ?>">
				<?php foreach ( $tabs as $tab_id => $tab_label ) : ?>
					<a href="<?php echo esc_url( self::page_url( array( 'tab' => $tab_id ) ) ); ?>" class="nav-tab <?php echo $tab === $tab_id ? 'nav-tab-active' : ''; ?>" <?php echo $tab === $tab_id ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $tab_label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<?php if ( 'connection' === $tab ) : ?>
			<?php if ( $connected ) : ?>
				<div class="beepo-card">
					<h2><?php esc_html_e( 'Connected to Beepo', 'beepo' ); ?></h2>
					<p>
						<?php
						printf(
							/* translators: %s: chat name */
							esc_html__( 'Cards from this site go to the chat “%s”.', 'beepo' ),
							esc_html( $me['chat']['name'] )
						);
						?>
						<a href="<?php echo esc_url( $chat_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open the chat', 'beepo' ); ?> ↗</a>
					</p>
					<?php if ( '' !== $joined_chat ) : ?>
						<p class="description"><?php esc_html_e( 'Joined with your agency key.', 'beepo' ); ?></p>
					<?php endif; ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="beepo-test">
						<input type="hidden" name="action" value="beepo_test">
						<?php wp_nonce_field( 'beepo_test' ); ?>
						<?php submit_button( __( 'Send a test card to my phone', 'beepo' ), 'primary', 'beepo_send_test', false ); ?>
						<span class="description">
							<?php
							printf(
								/* translators: 1: card title, 2: chat name */
								esc_html__( 'Sends a card called “%1$s” to “%2$s” right now.', 'beepo' ),
								esc_html( $test_title ),
								esc_html( $me['chat']['name'] )
							);
							?>
						</span>
					</form>
					<?php if ( is_array( $test ) ) : ?>
						<?php if ( $test['ok'] ) : ?>
							<p class="beepo-ok">
								<?php
								printf(
									/* translators: %s: time ago */
									esc_html__( '✓ Test card sent %s ago. Check your phone.', 'beepo' ),
									esc_html( human_time_diff( (int) $test['time'] ) )
								);
								?>
							</p>
							<?php
							$tap = get_option( 'beepo_button_test' );
							$tap = is_array( $tap ) && (int) $tap['time'] >= (int) $test['time'] ? $tap : null;
							?>
							<?php if ( $tap ) : ?>
								<p class="beepo-ok">
									<?php
									printf(
										/* translators: 1: person, 2: time ago */
										esc_html__( '✓ Buttons work: %1$s tapped the test button %2$s ago.', 'beepo' ),
										esc_html( $tap['who'] ? $tap['who'] : __( 'someone', 'beepo' ) ),
										esc_html( human_time_diff( (int) $tap['time'] ) )
									);
									?>
								</p>
							<?php elseif ( ! empty( $test['button'] ) ) : ?>
								<p>
									<?php esc_html_e( 'Now tap “Tap to test buttons” on the card.', 'beepo' ); ?>
									<a href="<?php echo esc_url( self::page_url() ); ?>"><?php esc_html_e( 'Refresh to see if it arrived', 'beepo' ); ?></a>
								</p>
							<?php elseif ( '' !== $secret ) : ?>
								<p class="description"><?php esc_html_e( 'This card has no button: buttons need the site on a public https address.', 'beepo' ); ?></p>
							<?php else : ?>
								<p class="description"><?php esc_html_e( 'Add the signing secret below to get buttons, then send another test card to try one.', 'beepo' ); ?></p>
							<?php endif; ?>
							<?php if ( ! $tap ) : ?>
							<p class="description">
								<?php
								printf(
									/* translators: 1: App Store link, 2: web app link */
									esc_html__( 'Not there? Make sure the Beepo app is on your phone (%1$s) and its notifications are on, or look in the chat on %2$s.', 'beepo' ),
									'<a href="' . esc_url( self::APP_STORE ) . '" target="_blank" rel="noopener">' . esc_html__( 'iPhone', 'beepo' ) . '</a>',
									'<a href="' . esc_url( $chat_url ) . '" target="_blank" rel="noopener">app.beepo.dev</a>'
								);
								?>
							</p>
							<?php endif; ?>
						<?php else : ?>
							<p class="beepo-bad">
								<?php
								printf(
									/* translators: %s: error */
									esc_html__( '✗ The test card wasn’t sent: %s', 'beepo' ),
									esc_html( $test['error'] ? $test['error'] : __( 'no answer from Beepo', 'beepo' ) )
								);
								?>
							</p>
						<?php endif; ?>
					<?php endif; ?>
					<?php self::downtime_box( $settings ); ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="beepo-disconnect">
						<input type="hidden" name="action" value="beepo_disconnect">
						<?php wp_nonce_field( 'beepo_disconnect' ); ?>
						<button type="submit" class="button-link"><?php esc_html_e( 'Disconnect', 'beepo' ); ?></button>
					</form>
				</div>
			<?php endif; ?>

			<?php if ( '' !== $copy_of ) : ?>
				<div class="beepo-card beepo-copy">
					<h2><?php esc_html_e( 'Is this a copy of your site?', 'beepo' ); ?></h2>
					<p>
						<?php
						printf(
							/* translators: 1: the original address, 2: this address */
							esc_html__( 'Beepo was connected on %1$s, but this site is %2$s. Staging sites and clones copy the keys too, so Beepo has paused here until you say which it is.', 'beepo' ),
							'<strong>' . esc_html( $copy_of ) . '</strong>',
							'<strong>' . esc_html( home_url() ) . '</strong>'
						);
						?>
					</p>
					<div class="beepo-copy-actions">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="beepo_forget_copy">
							<?php wp_nonce_field( 'beepo_forget_copy' ); ?>
							<?php submit_button( __( 'It’s a copy: connect it separately', 'beepo' ), 'primary', 'beepo_forget_copy_go', false ); ?>
						</form>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="beepo_site_moved">
							<?php wp_nonce_field( 'beepo_site_moved' ); ?>
							<?php submit_button( __( 'It’s the same site, it moved here', 'beepo' ), 'secondary', 'beepo_site_moved_go', false ); ?>
						</form>
					</div>
					<p class="description"><?php esc_html_e( 'A copy forgets the keys only here, so the original site keeps sending.', 'beepo' ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( ! $connected && '' === $copy_of ) : ?>
				<div class="beepo-card beepo-connect">
					<h2><?php esc_html_e( 'Connect this site', 'beepo' ); ?></h2>
					<?php if ( null !== Beepo_Dashboard::info() ) : ?>
						<p class="beepo-dashboard-hint"><strong><?php esc_html_e( 'This is a MainWP Dashboard.', 'beepo' ); ?></strong> <?php esc_html_e( 'Press Connect to Beepo and pick the chat your client sites use, so their downtime and updates land in one place. Then put the agency key on your client sites from MainWP › Plugins.', 'beepo' ); ?></p>
					<?php endif; ?>
					<?php if ( '' !== $agency_key ) : ?>
						<div class="beepo-agency">
							<?php if ( Beepo_Enroll::paused( $agency_key ) ) : ?>
								<p><?php esc_html_e( 'This site has an agency key, paused after Disconnect.', 'beepo' ); ?></p>
							<?php elseif ( is_array( $enroll_error ) ) : ?>
								<p class="beepo-bad">
									<?php
									/* translators: %s: reason */
									echo esc_html( sprintf( __( 'This site has an agency key, but it couldn’t join: %s', 'beepo' ), $enroll_error['error'] ) );
									?>
								</p>
							<?php else : ?>
								<p><?php esc_html_e( 'This site has an agency key and joins your Beepo chat by itself within a few minutes.', 'beepo' ); ?></p>
							<?php endif; ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="beepo_enroll">
								<?php wp_nonce_field( 'beepo_enroll' ); ?>
								<?php submit_button( __( 'Join with the agency key', 'beepo' ), 'primary', 'beepo_enroll_go', false ); ?>
							</form>
							<p class="description"><?php esc_html_e( 'Or connect it on its own:', 'beepo' ); ?></p>
						</div>
					<?php endif; ?>
					<?php if ( $same_host ) : ?>
					<p><?php esc_html_e( 'Sign in to Beepo, pick the chat for this site’s cards, and you’re back here. No keys to copy.', 'beepo' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="beepo_connect">
						<?php wp_nonce_field( 'beepo_connect' ); ?>
						<?php submit_button( __( 'Connect to Beepo', 'beepo' ), 'primary hero', 'beepo_connect_go', false ); ?>
					</form>
					<?php else : ?>
					<p><?php esc_html_e( 'This site’s admin is on a different address than the site itself, so connect it with a pairing code: in the Beepo app, Add a source › A WordPress site › Get a pairing code, then type it below.', 'beepo' ); ?></p>
					<?php endif; ?>
					<p class="description">
						<?php
						printf(
							/* translators: 1: App Store link, 2: web app link */
							esc_html__( 'No account yet? You can make one on the next page, free for 5,000 events a month. Cards arrive in the Beepo app: %1$s, or %2$s.', 'beepo' ),
							'<a href="' . esc_url( self::APP_STORE ) . '" target="_blank" rel="noopener">' . esc_html__( 'download it for iPhone', 'beepo' ) . ' ↗</a>',
							'<a href="' . esc_url( self::APP_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'use it in your browser', 'beepo' ) . ' ↗</a>'
						);
						?>
					</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="beepo-pair">
						<input type="hidden" name="action" value="beepo_pair">
						<?php wp_nonce_field( 'beepo_pair' ); ?>
						<label for="beepo_pair_code"><strong><?php esc_html_e( 'Have a pairing code?', 'beepo' ); ?></strong></label>
						<input name="beepo_pair_code" id="beepo_pair_code" type="text" class="code" autocomplete="off" placeholder="K7Q4-M2XD" maxlength="20">
						<?php submit_button( __( 'Pair', 'beepo' ), 'secondary', 'beepo_pair_go', false ); ?>
						<span class="description"><?php esc_html_e( 'For when Beepo is open on another device: in the app, Add a source › A WordPress site › Get a pairing code.', 'beepo' ); ?></span>
					</form>
					<?php if ( '' === $agency_key ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="beepo-pair beepo-join-key">
							<input type="hidden" name="action" value="beepo_join_key">
							<?php wp_nonce_field( 'beepo_join_key' ); ?>
							<label for="beepo_join_key"><strong><?php esc_html_e( 'Connecting many client sites?', 'beepo' ); ?></strong></label>
							<input name="beepo_join_key" id="beepo_join_key" type="text" class="code regular-text" autocomplete="off" placeholder="beepo_wpk_…" maxlength="80">
							<?php submit_button( __( 'Join', 'beepo' ), 'secondary', 'beepo_join_key_go', false ); ?>
							<span class="description">
								<?php
								printf(
									/* translators: %s: link to the agency key guide */
									esc_html__( 'Paste the agency key from Beepo (Add a source › A WordPress site › Many client sites). For many sites at once, use the key plugin or a wp-config line instead: %s', 'beepo' ),
									'<a href="https://docs.beepo.dev/guides/wordpress#many-client-sites-agency-keys" target="_blank" rel="noopener">' . esc_html__( 'how', 'beepo' ) . ' ↗</a>'
								);
								?>
							</span>
						</form>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="beepo_save">
				<?php wp_nonce_field( 'beepo_save' ); ?>
				<input type="hidden" name="beepo_tab" value="connection">

				<details class="beepo-advanced">
					<summary><?php esc_html_e( 'Advanced: keys by hand and a downtime check-in', 'beepo' ); ?></summary>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="beepo_connect_key"><?php esc_html_e( 'Agency key', 'beepo' ); ?></label></th>
						<td>
							<input name="beepo_connect_key" id="beepo_connect_key" type="text" class="regular-text code" autocomplete="off" value="<?php echo esc_attr( self::mask( $agency_key ) ); ?>" placeholder="beepo_wpk_…" <?php disabled( defined( 'BEEPO_CONNECT_KEY' ) ); ?>>
							<p class="description"><?php esc_html_e( 'For agencies with many sites: one key from Beepo (Add a source › A WordPress site › Many client sites) joins every site to the same chat by itself. You can also set it with BEEPO_CONNECT_KEY in wp-config.php.', 'beepo' ); ?></p>
							<?php if ( $agency_key && ! defined( 'BEEPO_CONNECT_KEY' ) ) : ?>
								<label><input type="checkbox" name="beepo_forget_key" value="1"> <?php esc_html_e( 'Remove the key', 'beepo' ); ?></label>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="beepo_token"><?php esc_html_e( 'Source token', 'beepo' ); ?></label></th>
						<td>
							<input name="beepo_token" id="beepo_token" type="text" class="regular-text code" autocomplete="off" value="<?php echo esc_attr( self::mask( $token ) ); ?>" placeholder="beepo_tk_…" <?php disabled( defined( 'BEEPO_TOKEN' ) ); ?>>
							<?php if ( $token && is_array( $me ) && isset( $me['error'] ) ) : ?>
								<p class="description beepo-bad">
									<?php
									/* translators: %s: error */
									printf( esc_html__( 'Beepo didn’t accept this token: %s', 'beepo' ), esc_html( $me['error'] ) );
									?>
								</p>
							<?php endif; ?>
							<?php if ( $token && ! defined( 'BEEPO_TOKEN' ) ) : ?>
								<label><input type="checkbox" name="beepo_forget_token" value="1"> <?php esc_html_e( 'Remove the token', 'beepo' ); ?></label>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="beepo_secret"><?php esc_html_e( 'Signing secret', 'beepo' ); ?></label></th>
						<td>
							<input name="beepo_secret" id="beepo_secret" type="text" class="regular-text code" autocomplete="off" value="<?php echo esc_attr( self::mask( $secret ) ); ?>" placeholder="beepo_sk_…" <?php disabled( defined( 'BEEPO_SIGNING_SECRET' ) ); ?>>
							<p class="description">
								<?php
								if ( Beepo_Actions::buttons_available() ) {
									esc_html_e( 'Buttons are on: Approve, Spam, Mark complete and Accept act on this site.', 'beepo' );
								} elseif ( '' !== $secret ) {
									esc_html_e( 'Buttons need the site to be reachable on https. Cards still link to wp-admin.', 'beepo' );
								} else {
									esc_html_e( 'Optional. With it, cards get buttons that act on this site, like Approve comment or Mark order complete. In Beepo, open this site’s source and press Copy secret under Action buttons.', 'beepo' );
								}
								?>
							</p>
							<?php if ( $secret && ! defined( 'BEEPO_SIGNING_SECRET' ) ) : ?>
								<label><input type="checkbox" name="beepo_forget_secret" value="1"> <?php esc_html_e( 'Remove the secret', 'beepo' ); ?></label>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="checkin_url"><?php esc_html_e( 'Downtime check-in', 'beepo' ); ?></label></th>
						<td>
							<input name="checkin_url" id="checkin_url" type="url" class="regular-text code" value="<?php echo esc_attr( $settings['checkin_url'] ); ?>" placeholder="https://in.beepo.dev/c/…">
							<p class="description"><?php printf( /* translators: %s: link */ esc_html__( 'Optional. The site pings this address every 5 minutes, and Beepo tells you when the pings stop. %s, set it to every 5 minutes and paste its URL here. WP-Cron only runs when someone visits the site, so on a quiet site use a real cron job for wp-cron.php, or you’ll get false alarms.', 'beepo' ), '<a href="' . esc_url( self::APP_URL . '/new?start=checkin' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Make a check-in in Beepo', 'beepo' ) . ' ↗</a>' ); ?></p>
							<?php
							$beat = get_option( 'beepo_heartbeat' );
							if ( $settings['checkin_url'] && is_array( $beat ) ) :
								?>
								<p class="description <?php echo $beat['ok'] ? 'beepo-ok' : 'beepo-bad'; ?>">
									<?php
									printf(
										/* translators: 1: time ago, 2: ok or failed */
										esc_html__( 'Last ping %1$s ago: %2$s.', 'beepo' ),
										esc_html( human_time_diff( (int) $beat['time'] ) ),
										$beat['ok'] ? esc_html__( 'OK', 'beepo' ) : esc_html__( 'failed', 'beepo' )
									);
									?>
								</p>
							<?php endif; ?>
							<?php if ( $settings['checkin_url'] && '' === Beepo_Settings::copy_of() ) : ?>
								<?php $ctest = get_transient( 'beepo_checkin_test' ); ?>
								<p class="beepo-test" id="beepo-checkin-test">
									<button type="submit" form="beepo-checkin-test-form" class="button"><?php esc_html_e( 'Send a test alert', 'beepo' ); ?></button>
									<span class="description"><?php esc_html_e( 'You get a “failed” card, then a “back up” card a moment later. The check-in stays on.', 'beepo' ); ?></span>
								</p>
								<?php if ( is_array( $ctest ) ) : ?>
									<p class="<?php echo $ctest['ok'] ? 'beepo-ok' : 'beepo-bad'; ?>">
										<?php
										if ( $ctest['ok'] ) {
											/* translators: %s: time ago */
											printf( esc_html__( '✓ Test alert sent %s ago. Check your phone.', 'beepo' ), esc_html( human_time_diff( (int) $ctest['time'] ) ) );
										} else {
											/* translators: %s: error */
											printf( esc_html__( '✗ The test alert wasn’t sent: %s', 'beepo' ), esc_html( $ctest['error'] ? $ctest['error'] : __( 'no answer from Beepo', 'beepo' ) ) );
										}
										?>
									</p>
								<?php endif; ?>
							<?php endif; ?>
						</td>
					</tr>
				</table>
				</details>
				<?php submit_button( __( 'Save settings', 'beepo' ) ); ?>
			</form>
			<?php elseif ( 'cards' === $tab ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="beepo_save">
				<?php wp_nonce_field( 'beepo_save' ); ?>
				<input type="hidden" name="beepo_tab" value="cards">
				<h2><?php esc_html_e( 'What to send', 'beepo' ); ?></h2>
				<p><?php esc_html_e( 'High rings through Focus and silent mode. Normal is a regular push. Low lands in the chat without a sound.', 'beepo' ); ?></p>
				<?php foreach ( self::tab_integrations( 'cards' ) as $integration ) : ?>
					<?php self::integration_events( $integration, $settings ); ?>
				<?php endforeach; ?>
				<?php
				$elsewhere = array();
				foreach ( Beepo_Plugin::integrations() as $integration ) {
					if ( 'mainwp' !== $integration->id() && ! $integration->is_available() ) {
						$elsewhere[] = $integration;
					}
				}
				?>
				<?php if ( $elsewhere ) : ?>
					<details class="beepo-elsewhere">
						<summary>
							<?php
							/* translators: %s: list like "Forms, WooCommerce, Bookings" */
							printf( esc_html__( 'Also works with %s. Install one and its cards show up here.', 'beepo' ), esc_html( implode( ', ', array_map( static function ( $i ) { return $i->label(); }, $elsewhere ) ) ) );
							?>
						</summary>
						<ul>
							<?php foreach ( $elsewhere as $integration ) : ?>
								<li><strong><?php echo esc_html( $integration->label() ); ?></strong>: <?php echo esc_html( implode( ', ', wp_list_pluck( $integration->events(), 'label' ) ) ); ?>. <?php echo esc_html( $integration->unavailable_note() ); ?></li>
							<?php endforeach; ?>
						</ul>
					</details>
				<?php endif; ?>

				<h2><?php esc_html_e( 'Privacy and buttons', 'beepo' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Customer details', 'beepo' ); ?></th>
						<td><label><input type="checkbox" name="customer_details" value="1" <?php checked( $settings['customer_details'] ); ?>> <?php esc_html_e( 'Include customers’ and new users’ names and email addresses on cards', 'beepo' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Form fields', 'beepo' ); ?></th>
						<td><label><input type="checkbox" name="form_fields" value="1" <?php checked( $settings['form_fields'] ); ?>> <?php esc_html_e( 'Include what people typed in forms. Off sends only the form’s name.', 'beepo' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><label for="action_user"><?php esc_html_e( 'Buttons act as', 'beepo' ); ?></label></th>
						<td>
							<?php
							wp_dropdown_users(
								array(
									'name'             => 'action_user',
									'id'               => 'action_user',
									'selected'         => (int) $settings['action_user'],
									'role__in'         => array( 'administrator', 'shop_manager', 'editor' ),
									'show_option_none' => __( 'First administrator', 'beepo' ),
									'option_none_value' => 0,
								)
							);
							?>
							<p class="description"><?php esc_html_e( 'The WordPress user that buttons act as. Order notes and comment logs also name the person who pressed.', 'beepo' ); ?></p>
						</td>
					</tr>
				</table>

				<?php submit_button( __( 'Save settings', 'beepo' ) ); ?>
			</form>
			<?php elseif ( 'mainwp' === $tab ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="beepo_save">
				<?php wp_nonce_field( 'beepo_save' ); ?>
				<input type="hidden" name="beepo_tab" value="mainwp">
				<p><?php esc_html_e( 'Cards about the client sites this dashboard manages. A client site moved to its own chat in Beepo gets its cards there.', 'beepo' ); ?></p>
				<?php foreach ( self::tab_integrations( 'mainwp' ) as $integration ) : ?>
					<?php self::integration_events( $integration, $settings ); ?>
				<?php endforeach; ?>
				<?php submit_button( __( 'Save settings', 'beepo' ) ); ?>
			</form>
			<?php else : ?>
			<h2><?php esc_html_e( 'Delivery log', 'beepo' ); ?></h2>
			<p class="description">
				<?php
				$remaining = get_option( 'beepo_quota_remaining', null );
				$waiting   = Beepo_Queue::waiting();
				/* translators: %d: number of cards */
				echo esc_html( sprintf( _n( '%d card waiting to be sent.', '%d cards waiting to be sent.', $waiting, 'beepo' ), $waiting ) );
				if ( null !== $remaining ) {
					echo ' ';
					/* translators: %s: number of events */
					echo esc_html( sprintf( __( '%s events left on your Beepo plan this month.', 'beepo' ), number_format_i18n( (int) $remaining ) ) );
				}
				?>
			</p>
			<?php $log = Beepo_Log::all(); ?>
			<?php if ( ! $log ) : ?>
				<p><?php esc_html_e( 'Nothing sent yet.', 'beepo' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead><tr><th><?php esc_html_e( 'When', 'beepo' ); ?></th><th><?php esc_html_e( 'Event', 'beepo' ); ?></th><th><?php esc_html_e( 'Card', 'beepo' ); ?></th><th><?php esc_html_e( 'Result', 'beepo' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $log as $line ) : ?>
						<tr>
							<td>
								<?php
								/* translators: %s: time ago */
								echo esc_html( sprintf( __( '%s ago', 'beepo' ), human_time_diff( (int) $line['time'] ) ) );
								?>
							</td>
							<td><code><?php echo esc_html( $line['event'] ); ?></code></td>
							<td><?php echo esc_html( $line['title'] ); ?></td>
							<td class="<?php echo in_array( $line['status'], array( 'sent', 'duplicate' ), true ) ? 'beepo-ok' : 'beepo-bad'; ?>">
								<?php
								echo esc_html( $line['status'] . ( $line['code'] ? ' · ' . $line['code'] : '' ) . ( $line['note'] ? ' · ' . $line['note'] : '' ) );
								?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="beepo-checkin-test-form">
				<input type="hidden" name="action" value="beepo_checkin_test">
				<?php wp_nonce_field( 'beepo_checkin_test', '_wpnonce', true, true ); ?>
			</form>
		</div>
		<?php
	}
}
