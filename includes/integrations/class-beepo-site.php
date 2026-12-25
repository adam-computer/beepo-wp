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
			'site.disk_low'           => array(
				'label'    => __( 'Disk almost full', 'beepo' ),
				'help'     => __( 'Once a day while less than 1 GB or 5% of the disk is free. A full disk stops uploads, updates and backups.', 'beepo' ),
				'on'       => true,
				'priority' => 'high',
			),
			'site.cron_stuck'         => array(
				'label'    => __( 'Scheduled tasks stopped running', 'beepo' ),
				'help'     => __( 'Scheduled tasks (WP-Cron) are over an hour late: scheduled posts, emails, backups and renewals wait. Checked when someone opens wp-admin.', 'beepo' ),
				'on'       => true,
				'priority' => 'normal',
			),
			'site.ssl_expiring'       => array(
				'label'    => __( 'SSL certificate running out', 'beepo' ),
				'help'     => __( '14, 7, 3 and 1 days before the site’s https certificate expires, and when it has.', 'beepo' ),
				'on'       => true,
				'priority' => 'high',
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
		add_action( 'beepo_daily', array( $this, 'disk_space' ) );
		add_action( 'beepo_daily', array( $this, 'certificate' ) );
		// Not on a cron job: when WP-Cron is stuck, cron jobs don't run either.
		add_action( 'admin_init', array( $this, 'cron_check' ) );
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

	/** Disk warnings below this many free bytes, or this share of the disk. */
	const DISK_MIN_FREE  = 1073741824;
	const DISK_MIN_SHARE = 0.05;
	/** Scheduled tasks this late count as stuck. */
	const CRON_LATE = HOUR_IN_SECONDS;
	/** Days before expiry that send an SSL card. */
	const SSL_STEPS = array( 14, 7, 3, 1 );

	/**
	 * Daily: a card while the disk with WordPress on it is almost full.
	 */
	public function disk_space() {
		if ( ! $this->on( 'site.disk_low' ) || ! function_exists( 'disk_free_space' ) || ! function_exists( 'disk_total_space' ) ) {
			return;
		}
		// Some hosts turn these off; then there's nothing to check.
		$free  = @disk_free_space( ABSPATH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$total = @disk_total_space( ABSPATH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $free || ! $total ) {
			return;
		}
		if ( $free >= self::DISK_MIN_FREE && $free / $total >= self::DISK_MIN_SHARE ) {
			return;
		}
		Beepo_Events::emit(
			'site.disk_low',
			array(
				/* translators: %s: free space like 512 MB */
				'title'      => sprintf( __( 'Disk almost full: %s free', 'beepo' ), size_format( $free, 1 ) ),
				/* translators: 1: percent free, 2: disk size */
				'message'    => sprintf( __( '%1$s%% of %2$s is free. A full disk stops uploads, updates and backups, and can take the site down.', 'beepo' ), number_format_i18n( 100 * $free / $total, 1 ), size_format( $total, 0 ) ),
				'status'     => 'error',
				'group'      => 'disk',
				'dedupe_key' => 'disk-' . gmdate( 'Ymd' ),
				'url'        => admin_url( 'site-health.php?tab=debug' ),
				'data'       => array(
					'free'  => (int) $free,
					'total' => (int) $total,
				),
			)
		);
	}

	/**
	 * When an admin page loads (at most once an hour): a card when scheduled tasks are over an hour late,
	 * which means WP-Cron isn't running. One card a day while it stays that way.
	 */
	public function cron_check() {
		if ( wp_doing_ajax() || ! $this->on( 'site.cron_stuck' ) ) {
			return;
		}
		$checked = (int) get_option( 'beepo_cron_checked', 0 );
		if ( $checked > time() - HOUR_IN_SECONDS ) {
			return;
		}
		update_option( 'beepo_cron_checked', time(), true );
		$late = self::late_tasks( time() );
		if ( ! $late['count'] ) {
			return;
		}
		$disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		Beepo_Events::emit(
			'site.cron_stuck',
			array(
				/* translators: %d: number of tasks */
				'title'      => sprintf( _n( '%d scheduled task is over an hour late', '%d scheduled tasks are over an hour late', $late['count'], 'beepo' ), $late['count'] ),
				'message'    => sprintf(
					/* translators: 1: time like 3 hours, 2: task names */
					__( 'The oldest has waited %1$s: %2$s.', 'beepo' ),
					human_time_diff( $late['oldest'] ),
					implode( ', ', $late['hooks'] )
				) . "\n\n" . ( $disabled
					? __( 'WP-Cron is turned off in wp-config.php (DISABLE_WP_CRON), so a server cron job must run wp-cron.php. It doesn’t seem to.', 'beepo' )
					: __( 'WP-Cron runs when someone visits the site. If the site is quiet or blocks its own requests, add a server cron job for wp-cron.php.', 'beepo' ) ),
				'status'     => 'warning',
				'group'      => 'cron',
				'dedupe_key' => 'cron-' . gmdate( 'Ymd' ),
				'url'        => admin_url( 'site-health.php' ),
				'data'       => array(
					'late'     => $late['count'],
					'disabled' => $disabled,
				),
			)
		);
	}

	/**
	 * Scheduled tasks more than CRON_LATE past their time.
	 *
	 * @param int $now Now.
	 * @return array{count: int, oldest: int, hooks: string[]}
	 */
	public static function late_tasks( $now ) {
		$crons  = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		$out    = array(
			'count'  => 0,
			'oldest' => $now,
			'hooks'  => array(),
		);
		foreach ( (array) $crons as $time => $hooks ) {
			if ( (int) $time > $now - self::CRON_LATE ) {
				continue;
			}
			foreach ( (array) $hooks as $hook => $events ) {
				$out['count'] += count( (array) $events );
				if ( count( $out['hooks'] ) < 5 && ! in_array( $hook, $out['hooks'], true ) ) {
					$out['hooks'][] = $hook;
				}
			}
			$out['oldest'] = min( $out['oldest'], (int) $time );
		}
		return $out;
	}

	/**
	 * Daily: a card at 14, 7, 3 and 1 days before the site's https certificate expires, and once it has.
	 */
	public function certificate() {
		if ( ! $this->on( 'site.ssl_expiring' ) ) {
			return;
		}
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( 'https' !== wp_parse_url( home_url(), PHP_URL_SCHEME ) || ! $host || ! function_exists( 'openssl_x509_parse' ) ) {
			return;
		}
		$expires = self::certificate_expiry( $host );
		if ( ! $expires ) {
			return;
		}
		$days = (int) floor( ( $expires - time() ) / DAY_IN_SECONDS );
		$step = null;
		if ( $days < 0 ) {
			$step = 0;
		} else {
			foreach ( self::SSL_STEPS as $s ) {
				if ( $days <= $s ) {
					$step = $s;
				}
			}
		}
		// Each step once per certificate: a renewed certificate starts over.
		$sent = get_option( 'beepo_ssl_sent', array() );
		if ( null === $step || ( is_array( $sent ) && ( $sent['expires'] ?? 0 ) === $expires && in_array( $step, (array) ( $sent['steps'] ?? array() ), true ) ) ) {
			return;
		}
		$steps = is_array( $sent ) && ( $sent['expires'] ?? 0 ) === $expires ? (array) $sent['steps'] : array();
		$steps[] = $step;
		update_option(
			'beepo_ssl_sent',
			array(
				'expires' => $expires,
				'steps'   => $steps,
			),
			false
		);
		Beepo_Events::emit(
			'site.ssl_expiring',
			array(
				'title'      => $days < 0
					/* translators: %s: host */
					? sprintf( __( 'The SSL certificate for %s has expired', 'beepo' ), $host )
					/* translators: 1: host, 2: number of days */
					: sprintf( _n( 'The SSL certificate for %1$s expires in %2$d day', 'The SSL certificate for %1$s expires in %2$d days', max( 1, $days ), 'beepo' ), $host, max( 1, $days ) ),
				'message'    => $days < 0
					? __( 'Visitors see a security warning instead of the site. Renew it with your host.', 'beepo' )
					/* translators: %s: date */
					: sprintf( __( 'It runs out on %s. Most hosts renew it by themselves a few weeks early, so this one may be stuck. Check with your host.', 'beepo' ), wp_date( get_option( 'date_format' ), $expires ) ),
				'status'     => $days <= 3 ? 'error' : 'warning',
				'group'      => 'ssl-' . $expires,
				'dedupe_key' => 'ssl-' . $expires . '-' . $step,
				'data'       => array(
					'host'    => $host,
					'expires' => gmdate( 'c', $expires ),
					'days'    => $days,
				),
			)
		);
	}

	/**
	 * When the certificate the site serves runs out, as a timestamp. 0 when it can't be read.
	 *
	 * @param string $host Host.
	 * @return int
	 */
	public static function certificate_expiry( $host ) {
		$context = stream_context_create(
			array(
				'ssl' => array(
					'capture_peer_cert' => true,
					// Only the date is read: an expired or self-signed certificate must still be readable.
					'verify_peer'       => false,
					'verify_peer_name'  => false,
					'SNI_enabled'       => true,
					'peer_name'         => $host,
				),
			)
		);
		$socket  = @stream_socket_client( 'ssl://' . $host . ':443', $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $context ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $socket ) {
			return 0;
		}
		$params = stream_context_get_params( $socket );
		fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$cert = $params['options']['ssl']['peer_certificate'] ?? null;
		$info = $cert ? openssl_x509_parse( $cert ) : false;
		return is_array( $info ) && ! empty( $info['validTo_time_t'] ) ? (int) $info['validTo_time_t'] : 0;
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
			// Only the path: the part after ? can hold email addresses or password reset keys.
			$path = isset( $_SERVER['REQUEST_URI'] ) ? strtok( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), '?' ) : '';
			$card = self::fatal_card( $error, (string) $path );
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
	 * @param string $path  Request path, without the query string.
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
