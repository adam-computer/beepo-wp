<?php
/**
 * Site health: PHP errors, failed emails and updates.
 *
 * @package Beepo
 */

defined( 'ABSPATH' ) || exit;

/**
 * PHP fatal errors, failed emails, updates waiting, failed auto-updates and core updates.
 */
class Beepo_Site extends Beepo_Integration {

	const FATAL = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR );

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'site';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Site health', 'beepo' );
	}

	/**
	 * Events.
	 *
	 * @return array
	 */
	public function events() {
		return array(
			'site.fatal_error'        => array(
				'label'    => __( 'PHP fatal error', 'beepo' ),
				'help'     => __( 'A page crashed. One card per error per hour.', 'beepo' ),
				'on'       => true,
				'priority' => 'high',
			),
			'site.auto_update_failed' => array(
				'label'    => __( 'Automatic update failed', 'beepo' ),
				'on'       => true,
				'priority' => 'high',
			),
			'site.updates_available'  => array(
				'label'    => __( 'Updates waiting', 'beepo' ),
				'help'     => __( 'Once a day, when new plugin, theme or WordPress updates are waiting.', 'beepo' ),
				'on'       => true,
				'priority' => 'low',
			),
			'site.email_failed'       => array(
				'label'    => __( 'Email failed to send', 'beepo' ),
				'help'     => __( 'WordPress couldn’t send an email, like an order confirmation or a password reset. One card per error per hour.', 'beepo' ),
				'on'       => true,
				'priority' => 'normal',
			),
			'site.core_updated'       => array(
				'label'    => __( 'WordPress updated', 'beepo' ),
				'on'       => false,
				'priority' => 'low',
			),
		);
	}

	/**
	 * Hooks.
	 */
	public function register() {
		add_action( 'automatic_updates_complete', array( $this, 'auto_updates' ) );
		add_action( '_core_updated_successfully', array( $this, 'core_updated' ) );
		add_action( 'beepo_daily', array( $this, 'updates_waiting' ) );
		add_action( 'wp_mail_failed', array( $this, 'mail_failed' ) );
	}

	/**
	 * An email WordPress couldn't send.
	 *
	 * @param WP_Error $error Error from wp_mail().
	 */
	public function mail_failed( $error ) {
		if ( ! is_wp_error( $error ) || ! $this->on( 'site.email_failed' ) ) {
			return;
		}
		$data    = (array) $error->get_error_data();
		$subject = isset( $data['subject'] ) ? wp_strip_all_tags( (string) $data['subject'] ) : '';
		$reason  = wp_strip_all_tags( $error->get_error_message() );
		if ( defined( 'ABSPATH' ) ) {
			$reason = str_replace( ABSPATH, '', $reason ); // No server folders on the card.
		}
		$to    = isset( $data['to'] ) ? array_filter( (array) $data['to'] ) : array();
		$lines = array();
		if ( $subject ) {
			/* translators: %s: email subject */
			$lines[] = sprintf( __( 'Subject: %s', 'beepo' ), $subject );
		}
		if ( $to ) {
			$lines[] = Beepo_Settings::get( 'customer_details', false )
				/* translators: %s: email addresses */
				? sprintf( __( 'To: %s', 'beepo' ), implode( ', ', array_map( 'sanitize_email', $to ) ) )
				/* translators: %d: number of people */
				: sprintf( _n( 'To %d person', 'To %d people', count( $to ), 'beepo' ), count( $to ) );
		}
		$lines[] = $reason ? $reason : __( 'No reason given.', 'beepo' );
		$key     = md5( $reason );
		Beepo_Events::emit(
			'site.email_failed',
			array(
				'title'      => __( 'An email failed to send', 'beepo' ),
				'message'    => implode( "\n", $lines ),
				'status'     => 'error',
				'group'      => 'email-failed',
				// The same error on every email would be a card per email: one per hour is enough.
				'dedupe_key' => 'email-failed-' . $key . '-' . gmdate( 'YmdH' ),
				'url'        => admin_url( 'site-health.php' ),
				'data'       => array( 'reason' => $reason ),
			)
		);
	}

	/**
	 * Registers the fatal error catcher. Runs when the plugin file loads, before other plugins.
	 */
	public static function watch_fatal_errors() {
		register_shutdown_function( array( __CLASS__, 'on_shutdown' ) );
	}

	/**
	 * Sends a card when the request ended with a fatal error.
	 */
	public static function on_shutdown() {
		$error = error_get_last();
		if ( ! $error || ! in_array( $error['type'], self::FATAL, true ) ) {
			return;
		}
		try {
			if ( ! function_exists( 'home_url' ) || ! function_exists( 'wp_remote_post' ) ) {
				return;
			}
			$card = self::fatal_card( $error, isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '' );
			Beepo_Events::emit( 'site.fatal_error', $card, true );
		} catch ( \Throwable $e ) {
			// Never make a crash worse.
			unset( $e );
		}
	}

	/**
	 * The card for a fatal error.
	 *
	 * @param array  $error Result of error_get_last().
	 * @param string $path  Request path.
	 * @return array
	 */
	public static function fatal_card( array $error, $path ) {
		$file    = (string) $error['file'];
		$where   = self::short_path( $file ) . ':' . (int) $error['line'];
		$first   = (string) strtok( (string) $error['message'], "\n" );
		if ( defined( 'ABSPATH' ) ) {
			$first = str_replace( ABSPATH, '', $first ); // No server folders on the card.
		}
		$culprit = self::culprit( $file );
		$key     = md5( $file . ':' . $error['line'] . ':' . $first );
		return array(
			'title'      => $culprit
				/* translators: %s: plugin or theme name */
				? sprintf( __( 'PHP fatal error in %s', 'beepo' ), $culprit )
				: __( 'PHP fatal error', 'beepo' ),
			'message'    => $first . "\n\n" . $where . ( $path ? "\n" . $path : '' ),
			'status'     => 'error',
			'group'      => 'fatal-' . $key,
			// One card per error per hour, even if every page crashes.
			'dedupe_key' => 'fatal-' . $key . '-' . gmdate( 'YmdH' ),
			'url'        => admin_url( 'site-health.php' ),
			'data'       => array(
				'file'    => $where,
				'path'    => $path,
				'php'     => PHP_VERSION,
				'culprit' => $culprit,
			),
		);
	}

	/**
	 * Path relative to wp-content, so cards don't show the server's folders.
	 *
	 * @param string $file Full path.
	 * @return string
	 */
	public static function short_path( $file ) {
		$pos = strpos( $file, 'wp-content/' );
		return false === $pos ? basename( $file ) : substr( $file, $pos + 11 );
	}

	/**
	 * "plugin foo" or "theme bar" for a file inside a plugin or theme.
	 *
	 * @param string $file Full path.
	 * @return string
	 */
	public static function culprit( $file ) {
		if ( preg_match( '#wp-content/(plugins|mu-plugins|themes)/([^/]+)#', $file, $m ) ) {
			return ( 'themes' === $m[1] ? 'theme ' : 'plugin ' ) . $m[2];
		}
		return '';
	}

	/**
	 * Background auto-update results.
	 *
	 * @param array $results Results by type (core, plugin, theme, translation).
	 */
	public function auto_updates( $results ) {
		if ( ! $this->on( 'site.auto_update_failed' ) ) {
			return;
		}
		$failed = array();
		foreach ( array( 'core', 'plugin', 'theme' ) as $type ) {
			foreach ( (array) ( $results[ $type ] ?? array() ) as $item ) {
				if ( empty( $item->result ) || is_wp_error( $item->result ) ) {
					$name     = isset( $item->name ) ? (string) $item->name : $type;
					$why      = is_wp_error( $item->result ) ? ': ' . $item->result->get_error_message() : '';
					$failed[] = $name . $why;
				}
			}
		}
		if ( ! $failed ) {
			return;
		}
		Beepo_Events::emit(
			'site.auto_update_failed',
			array(
				/* translators: %d: number of failed updates */
				'title'   => sprintf( _n( '%d automatic update failed', '%d automatic updates failed', count( $failed ), 'beepo' ), count( $failed ) ),
				'message' => implode( "\n", $failed ),
				'status'  => 'error',
				'url'     => admin_url( 'update-core.php' ),
			)
		);
	}

	/**
	 * WordPress itself was updated.
	 *
	 * @param string $version New version.
	 */
	public function core_updated( $version ) {
		if ( ! $this->on( 'site.core_updated' ) ) {
			return;
		}
		Beepo_Events::emit(
			'site.core_updated',
			array(
				/* translators: %s: version */
				'title'      => sprintf( __( 'WordPress updated to %s', 'beepo' ), $version ),
				'status'     => 'success',
				'dedupe_key' => 'core-' . $version,
			)
		);
	}

	/**
	 * Daily: tells you when the set of waiting updates changed and isn't empty.
	 */
	public function updates_waiting() {
		if ( ! $this->on( 'site.updates_available' ) ) {
			return;
		}
		$names   = array();
		$plugins = get_site_transient( 'update_plugins' );
		if ( $plugins && ! empty( $plugins->response ) ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$all = get_plugins();
			foreach ( $plugins->response as $file => $update ) {
				$names[] = ( $all[ $file ]['Name'] ?? $file ) . ' ' . $update->new_version;
			}
		}
		$themes = get_site_transient( 'update_themes' );
		if ( $themes && ! empty( $themes->response ) ) {
			foreach ( $themes->response as $slug => $update ) {
				$names[] = $slug . ' ' . $update['new_version'];
			}
		}
		$core = get_site_transient( 'update_core' );
		if ( $core && ! empty( $core->updates ) && 'upgrade' === ( $core->updates[0]->response ?? '' ) ) {
			$names[] = 'WordPress ' . $core->updates[0]->current;
		}
		$hash = md5( implode( '|', $names ) );
		if ( ! $names || get_option( 'beepo_updates_hash' ) === $hash ) {
			return;
		}
		update_option( 'beepo_updates_hash', $hash, false );
		Beepo_Events::emit(
			'site.updates_available',
			array(
				/* translators: %d: number of updates */
				'title'   => sprintf( _n( '%d update waiting', '%d updates waiting', count( $names ), 'beepo' ), count( $names ) ),
				'message' => implode( "\n", $names ),
				'group'   => 'updates',
				'url'     => admin_url( 'update-core.php' ),
			)
		);
	}
}
