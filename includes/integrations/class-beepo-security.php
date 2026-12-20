<?php
/**
 * Security events.
 *
 * @package Beepo
 */

defined( 'ABSPATH' ) || exit;

/**
 * New administrators, failed-login bursts, plugins added or removed.
 */
class Beepo_Security extends Beepo_Integration {

	const LOGIN_WINDOW = 600;
	/** Failed logins in the window that send a card. */
	const LOGIN_STEPS = array( 5, 25, 100, 500 );

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'security';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Security', 'beepo' );
	}

	/**
	 * Events.
	 *
	 * @return array
	 */
	public function events() {
		return array(
			'security.new_admin'        => array(
				'label'    => __( 'New administrator', 'beepo' ),
				'help'     => __( 'A user was created as, or changed to, an administrator.', 'beepo' ),
				'on'       => true,
				'priority' => 'high',
			),
			'security.failed_logins'    => array(
				'label'    => __( 'Failed logins', 'beepo' ),
				'help'     => __( 'At 5, 25, 100 and 500 failed logins within 10 minutes, as one card.', 'beepo' ),
				'on'       => true,
				'priority' => 'normal',
			),
			'security.admin_login'      => array(
				'label'    => __( 'Administrator signed in from a new device', 'beepo' ),
				'help'     => __( 'A browser or computer this administrator hasn’t used here before, with a Log them out button.', 'beepo' ),
				'on'       => true,
				'priority' => 'normal',
			),
			'security.plugin_activated' => array(
				'label'    => __( 'Plugin activated', 'beepo' ),
				'on'       => true,
				'priority' => 'normal',
			),
			'security.plugin_deleted'   => array(
				'label'    => __( 'Plugin deleted', 'beepo' ),
				'on'       => true,
				'priority' => 'normal',
			),
		);
	}

	/**
	 * Hooks.
	 */
	public function register() {
		add_action( 'user_register', array( $this, 'user_created' ), 20 );
		add_action( 'set_user_role', array( $this, 'role_set' ), 20, 3 );
		add_action( 'add_user_role', array( $this, 'role_added' ), 20, 2 );
		add_action( 'wp_login_failed', array( $this, 'login_failed' ) );
		add_action( 'wp_login', array( $this, 'logged_in' ), 10, 2 );
		add_filter( 'beepo_action_handlers', array( $this, 'handlers' ) );
		add_action( 'activated_plugin', array( $this, 'plugin_activated' ) );
		add_action( 'deleted_plugin', array( $this, 'plugin_deleted' ), 10, 2 );
	}

	/**
	 * New user who is an admin.
	 *
	 * @param int $user_id User id.
	 */
	public function user_created( $user_id ) {
		$user = get_userdata( $user_id );
		if ( $user && in_array( 'administrator', (array) $user->roles, true ) ) {
			$this->new_admin( $user, 'created' );
		}
	}

	/**
	 * Role replaced.
	 *
	 * @param int    $user_id   User id.
	 * @param string $role      New role.
	 * @param array  $old_roles Old roles.
	 */
	public function role_set( $user_id, $role, $old_roles ) {
		// A brand-new user has no old roles: user_created() covers that case.
		if ( 'administrator' === $role && $old_roles && ! in_array( 'administrator', (array) $old_roles, true ) ) {
			$this->new_admin( get_userdata( $user_id ), 'promoted' );
		}
	}

	/**
	 * Role added.
	 *
	 * @param int    $user_id User id.
	 * @param string $role    Role.
	 */
	public function role_added( $user_id, $role ) {
		if ( 'administrator' === $role ) {
			$this->new_admin( get_userdata( $user_id ), 'promoted' );
		}
	}

	/**
	 * Card for a new admin.
	 *
	 * @param WP_User|false $user User.
	 * @param string        $how  created or made administrator.
	 */
	private function new_admin( $user, $how ) {
		static $sent = array();
		if ( ! $user || isset( $sent[ $user->ID ] ) || ! $this->on( 'security.new_admin' ) ) {
			return;
		}
		// Role hooks also fire while a user is being created; user_created() sends that one.
		if ( 'created' !== $how && ! doing_action( 'user_register' ) && strtotime( $user->user_registered . ' UTC' ) > time() - 10 && ! did_action( 'user_register' ) ) {
			return;
		}
		$sent[ $user->ID ] = true;
		$by = wp_get_current_user();
		Beepo_Events::emit(
			'security.new_admin',
			array(
				'title'      => 'created' === $how
					/* translators: %s: username */
					? sprintf( __( 'New administrator: %s', 'beepo' ), $user->user_login )
					/* translators: %s: username */
					: sprintf( __( '%s was made administrator', 'beepo' ), $user->user_login ),
				'message'    => $by && $by->exists()
					/* translators: %s: username */
					? sprintf( __( 'By %s', 'beepo' ), $by->user_login )
					: __( 'Not by a logged-in user (code, WP-CLI or a plugin).', 'beepo' ),
				'status'     => 'warning',
				// Same user within the hour = one card, however many role hooks fire.
				'dedupe_key' => 'new-admin-' . $user->ID . '-' . gmdate( 'YmdH' ),
				'url'        => admin_url( 'user-edit.php?user_id=' . $user->ID ),
				'data'       => array(
					'user_id' => $user->ID,
					'login'   => $user->user_login,
				),
			)
		);
	}

	/**
	 * Counts failed logins and sends one card at each step.
	 *
	 * @param string $username Username tried.
	 */
	public function login_failed( $username ) {
		if ( ! $this->on( 'security.failed_logins' ) ) {
			return;
		}
		$state = get_transient( 'beepo_failed_logins' );
		if ( ! is_array( $state ) ) {
			$state = array(
				'start' => time(),
				'n'     => 0,
				'names' => array(),
			);
		}
		++$state['n'];
		$name = sanitize_user( (string) $username );
		if ( $name && count( $state['names'] ) < 10 && ! in_array( $name, $state['names'], true ) ) {
			$state['names'][] = $name;
		}
		set_transient( 'beepo_failed_logins', $state, self::LOGIN_WINDOW );
		if ( ! in_array( $state['n'], self::LOGIN_STEPS, true ) ) {
			return;
		}
		Beepo_Events::emit(
			'security.failed_logins',
			array(
				/* translators: %d: number of failed logins */
				'title'      => sprintf( __( '%d failed logins in 10 minutes', 'beepo' ), $state['n'] ),
				/* translators: %s: usernames */
				'message'    => sprintf( __( 'Usernames tried: %s', 'beepo' ), implode( ', ', $state['names'] ) ),
				'status'     => 'warning',
				'group'      => 'failed-logins-' . $state['start'],
				'dedupe_key' => 'failed-logins-' . $state['start'] . '-' . $state['n'],
				'data'       => array(
					'count'     => $state['n'],
					'usernames' => $state['names'],
				),
			)
		);
	}

	/** Devices remembered per administrator. */
	const KNOWN_DEVICES = 20;

	/**
	 * An administrator signed in: a card when it's from a browser and system they haven't used here.
	 * The first sign-in after installing only learns the device.
	 *
	 * @param string  $login User login.
	 * @param WP_User $user  User.
	 */
	public function logged_in( $login, $user ) {
		if ( ! $user instanceof WP_User || ! user_can( $user, 'manage_options' ) || ! $this->on( 'security.admin_login' ) ) {
			return;
		}
		$agent  = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$device = self::device( $agent );
		$key    = self::device( $agent, true );
		$known  = get_user_meta( $user->ID, 'beepo_devices', true );
		$known  = is_array( $known ) ? $known : array();
		$first  = ! $known;
		$new    = ! isset( $known[ $key ] );
		$known[ $key ] = time();
		arsort( $known );
		update_user_meta( $user->ID, 'beepo_devices', array_slice( $known, 0, self::KNOWN_DEVICES, true ) );
		if ( $first || ! $new ) {
			return;
		}
		$ip      = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$country = isset( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ? strtoupper( substr( sanitize_key( wp_unslash( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ), 0, 2 ) ) : '';
		$where   = trim( $ip . ( $country && 'XX' !== $country ? ' (' . $country . ')' : '' ) );
		Beepo_Events::emit(
			'security.admin_login',
			array(
				/* translators: 1: username, 2: device like Chrome on Windows */
				'title'      => sprintf( __( '%1$s signed in on %2$s', 'beepo' ), $user->user_login, $device ),
				'message'    => $where
					/* translators: %s: IP address and country */
					? sprintf( __( 'A device this administrator hasn’t used here before. From %s.', 'beepo' ), $where )
					: __( 'A device this administrator hasn’t used here before.', 'beepo' ),
				'status'     => 'warning',
				'dedupe_key' => 'admin-login-' . $user->ID . '-' . md5( $device ) . '-' . gmdate( 'YmdH' ),
				'url'        => admin_url( 'user-edit.php?user_id=' . $user->ID ),
				'actions'    => Beepo_Events::buttons(
					array( Beepo_Events::button( 'security.logout', __( 'Log them out', 'beepo' ), array( 'user' => (int) $user->ID ), 'danger' ) )
				),
				'data'       => array(
					'user_id' => (int) $user->ID,
					'login'   => $user->user_login,
					'device'  => $device,
					'ip'      => $ip,
					'country' => $country,
				),
			)
		);
	}

	/**
	 * "Chrome on Windows" from a user agent. Versions are left out, so updates don't count as new devices.
	 *
	 * @param string $agent User agent.
	 * @param bool   $key   The untranslated key to remember it by, instead of the label.
	 * @return string
	 */
	public static function device( $agent, $key = false ) {
		$browsers = array(
			'Edge'    => '/Edg(e|A|iOS)?\//',
			'Opera'   => '/OPR\/|Opera/',
			'Firefox' => '/Firefox\/|FxiOS/',
			'Chrome'  => '/Chrome\/|CriOS/',
			'Safari'  => '/Safari\//',
		);
		$systems  = array(
			'iPhone'    => '/iPhone/',
			'iPad'      => '/iPad/',
			'Android'   => '/Android/',
			'Windows'   => '/Windows/',
			'Mac'       => '/Macintosh|Mac OS X/',
			'ChromeOS'  => '/CrOS/',
			'Linux'     => '/Linux/',
		);
		$browser  = '';
		foreach ( $browsers as $name => $re ) {
			if ( preg_match( $re, $agent ) ) {
				$browser = $name;
				break;
			}
		}
		$system = '';
		foreach ( $systems as $name => $re ) {
			if ( preg_match( $re, $agent ) ) {
				$system = $name;
				break;
			}
		}
		if ( $key ) {
			return $browser || $system ? $browser . '|' . $system : 'ua:' . md5( $agent );
		}
		if ( ! $browser && ! $system ) {
			/* translators: shown when the browser isn't recognised */
			return '' === $agent ? __( 'an unknown device', 'beepo' ) : mb_substr( $agent, 0, 40 );
		}
		if ( ! $browser || ! $system ) {
			return $browser . $system;
		}
		/* translators: 1: browser, 2: operating system */
		return sprintf( __( '%1$s on %2$s', 'beepo' ), $browser, $system );
	}

	/**
	 * Log them out: ends every session of that user, on every device.
	 *
	 * @param array $handlers Handlers.
	 * @return array
	 */
	public function handlers( $handlers ) {
		$handlers['security.logout'] = function ( $payload, $who ) {
			$user = get_userdata( (int) ( $payload['user'] ?? 0 ) );
			if ( ! $user ) {
				return new WP_Error( 'gone', __( 'That user no longer exists.', 'beepo' ) );
			}
			if ( ! current_user_can( 'edit_user', $user->ID ) ) {
				return new WP_Error( 'cap', __( 'The plugin’s user can’t edit that user.', 'beepo' ) );
			}
			WP_Session_Tokens::get_instance( $user->ID )->destroy_all();
			/* translators: 1: username, 2: person who pressed */
			update_user_meta( $user->ID, 'beepo_logged_out', sprintf( __( '%1$s was logged out from Beepo by %2$s', 'beepo' ), $user->user_login, $who ) );
			/* translators: %s: username */
			return sprintf( __( '%s is logged out everywhere. Change their password if it wasn’t them.', 'beepo' ), $user->user_login );
		};
		return $handlers;
	}

	/**
	 * Plugin activated.
	 *
	 * @param string $plugin Plugin file.
	 */
	public function plugin_activated( $plugin ) {
		if ( ! $this->on( 'security.plugin_activated' ) || 0 === strpos( $plugin, 'beepo' ) ) {
			return;
		}
		Beepo_Events::emit(
			'security.plugin_activated',
			array(
				/* translators: %s: plugin name */
				'title' => sprintf( __( 'Plugin activated: %s', 'beepo' ), $this->plugin_name( $plugin ) ),
				'message' => $this->by_line(),
				'url'   => admin_url( 'plugins.php' ),
			)
		);
	}

	/**
	 * Plugin deleted.
	 *
	 * @param string $plugin  Plugin file.
	 * @param bool   $deleted Whether it worked.
	 */
	public function plugin_deleted( $plugin, $deleted ) {
		if ( ! $deleted || ! $this->on( 'security.plugin_deleted' ) ) {
			return;
		}
		Beepo_Events::emit(
			'security.plugin_deleted',
			array(
				/* translators: %s: plugin folder */
				'title'   => sprintf( __( 'Plugin deleted: %s', 'beepo' ), dirname( $plugin ) === '.' ? $plugin : dirname( $plugin ) ),
				'message' => $this->by_line(),
				'url'     => admin_url( 'plugins.php' ),
			)
		);
	}

	/**
	 * Plugin's name from its header.
	 *
	 * @param string $plugin Plugin file.
	 * @return string
	 */
	private function plugin_name( $plugin ) {
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$path = WP_PLUGIN_DIR . '/' . $plugin;
		$data = file_exists( $path ) ? get_plugin_data( $path, false, false ) : array();
		return ! empty( $data['Name'] ) ? $data['Name'] : $plugin;
	}

	/**
	 * "By admin" or "Not by a logged-in user".
	 *
	 * @return string
	 */
	private function by_line() {
		$by = wp_get_current_user();
		/* translators: %s: username */
		return $by && $by->exists() ? sprintf( __( 'By %s', 'beepo' ), $by->user_login ) : __( 'Not by a logged-in user (code, WP-CLI or a plugin).', 'beepo' );
	}
}
