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
