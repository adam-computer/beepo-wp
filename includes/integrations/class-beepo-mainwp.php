<?php
/**
 * MainWP Dashboard: cards about every client site.
 *
 * @package Beepo
 */

defined( 'ABSPATH' ) || exit;

/**
 * On a MainWP Dashboard site: client sites going down and coming back (MainWP's own uptime checks),
 * syncs that fail, updates that fail, and a daily "updates waiting" card with an Update all button.
 * Everything comes from MainWP's hooks on this dashboard, so nothing is needed on the client sites.
 */
class Beepo_MainWP extends Beepo_Integration {

	/** Per-site state: last sync ok, when it went down. */
	const STATE = 'beepo_mainwp_state';
	/** What the last "updates waiting" card counted, so the same list isn't sent every day. */
	const UPDATES_HASH = 'beepo_mainwp_updates_hash';
	/** Cron job that runs Update all after a tap. */
	const UPDATE_JOB = 'beepo_mainwp_update_all';

	/** MainWP's uptime statuses. */
	const DOWN = 0;
	const UP   = 1;

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'mainwp';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'MainWP client sites', 'beepo' );
	}

	/**
	 * Only on a MainWP Dashboard site.
	 *
	 * @return bool
	 */
	public function is_available() {
		return class_exists( '\\MainWP\\Dashboard\\MainWP_DB' );
	}

	/**
	 * Note when MainWP isn't here.
	 *
	 * @return string
	 */
	public function unavailable_note() {
		return __( 'For agencies: install Beepo on your MainWP Dashboard site to hear about all your client sites from one place.', 'beepo' );
	}

	/**
	 * Events.
	 *
	 * @return array
	 */
	public function events() {
		return array(
			'mainwp.site_down'        => array(
				'label'    => __( 'A client site is down', 'beepo' ),
				'help'     => __( 'From MainWP’s uptime checks, once when it goes down. Turn on uptime monitoring in MainWP › Monitoring.', 'beepo' ),
				'on'       => true,
				'priority' => 'high',
			),
			'mainwp.site_up'          => array(
				'label'    => __( 'A client site is back up', 'beepo' ),
				'help'     => __( 'With how long it was down.', 'beepo' ),
				'on'       => true,
				'priority' => 'normal',
			),
			'mainwp.sync_failed'      => array(
				'label'    => __( 'Sync failed', 'beepo' ),
				'help'     => __( 'MainWP couldn’t reach a client site: the MainWP Child plugin is off, the site is down, or a firewall blocks the dashboard. Once until it works again.', 'beepo' ),
				'on'       => true,
				'priority' => 'normal',
			),
			'mainwp.update_failed'    => array(
				'label'    => __( 'Update failed on a client site', 'beepo' ),
				'help'     => __( 'A plugin, theme or WordPress update from MainWP, by hand or automatic.', 'beepo' ),
				'on'       => true,
				'priority' => 'high',
			),
			'mainwp.updates_waiting'  => array(
				'label'    => __( 'Updates waiting on client sites', 'beepo' ),
				'help'     => __( 'One card a day across all sites, when the list changed. With an Update all plugins button.', 'beepo' ),
				'on'       => true,
				'priority' => 'low',
			),
			'mainwp.updates_done'     => array(
				'label'    => __( 'Update all finished', 'beepo' ),
				'help'     => __( 'What Update all did, site by site.', 'beepo' ),
				'on'       => true,
				'priority' => 'normal',
			),
			'mainwp.site_added'       => array(
				'label'    => __( 'Client site added', 'beepo' ),
				'on'       => false,
				'priority' => 'low',
			),
		);
	}

	/**
	 * Hooks.
	 */
	public function register() {
		add_filter( 'mainwp_uptime_monitoring_check_importance', array( $this, 'uptime' ), 10, 2 );
		add_filter( 'mainwp_sync_site_after_sync_result', array( $this, 'synced' ), 10, 3 );
		add_action( 'mainwp_after_upgrade_wp_core', array( $this, 'core_updated' ), 10, 4 );
		add_action( 'mainwp_after_plugin_theme_translation_update', array( $this, 'items_updated' ), 10, 4 );
		add_action( 'mainwp_site_added', array( $this, 'site_added' ), 10, 1 );
		add_action( 'beepo_daily', array( $this, 'updates_waiting' ) );
		add_action( self::UPDATE_JOB, array( $this, 'run_update_all' ) );
		add_filter( 'beepo_action_handlers', array( $this, 'handlers' ) );
	}

	// ---------------------------------------------------------------- Sites.

	/**
	 * A client site, as MainWP stores it.
	 *
	 * @param int $id MainWP site id.
	 * @return object|null id, name, url, plugin_upgrades, theme_upgrades.
	 */
	protected function site( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- MainWP's own table; MainWP_DB needs a signed-in user.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, name, url, plugin_upgrades, theme_upgrades, suspended FROM %i WHERE id = %d', $wpdb->prefix . 'mainwp_wp', (int) $id ) );
		return $row ? $row : null;
	}

	/**
	 * Every client site that isn't suspended.
	 *
	 * @return object[]
	 */
	protected function sites() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see site().
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, url, plugin_upgrades, theme_upgrades, ignored_plugins, ignored_themes, is_ignorePluginUpdates, is_ignoreThemeUpdates, is_ignoreCoreUpdates FROM %i WHERE suspended = 0 ORDER BY name', $wpdb->prefix . 'mainwp_wp' ) );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Plugins and themes ignored for every site in MainWP › Updates › Ignored.
	 *
	 * @return array{plugins: array, themes: array}
	 */
	protected function ignored_everywhere() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see site().
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ignored_plugins, ignored_themes FROM %i', $wpdb->prefix . 'mainwp_users' ) );
		$out  = array(
			'plugins' => array(),
			'themes'  => array(),
		);
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$plugins        = json_decode( (string) $row->ignored_plugins, true );
			$themes         = json_decode( (string) $row->ignored_themes, true );
			$out['plugins'] = array_merge( $out['plugins'], is_array( $plugins ) ? $plugins : array() );
			$out['themes']  = array_merge( $out['themes'], is_array( $themes ) ? $themes : array() );
		}
		return $out;
	}

	/**
	 * Drops updates MainWP was told to ignore, for this site or everywhere.
	 *
	 * @param array  $updates Slug => update info.
	 * @param string $own     The site's own ignored list (JSON).
	 * @param array  $global  Ignored everywhere.
	 * @return array
	 */
	protected function not_ignored( array $updates, $own, array $global ) {
		$own = json_decode( (string) $own, true );
		$own = is_array( $own ) ? $own : array();
		return array_diff_key( $updates, $own, $global );
	}

	/**
	 * Core update waiting on a site (MainWP keeps it in its site options).
	 *
	 * @param int $id Site id.
	 * @return array Empty, or current and new version.
	 */
	protected function core_update( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see site().
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT value FROM %i WHERE wpid = %d AND name = %s', $wpdb->prefix . 'mainwp_wp_options', (int) $id, 'wp_upgrades' ) );
		$data  = $value ? json_decode( (string) $value, true ) : array();
		return is_array( $data ) && ! empty( $data['new'] ) ? $data : array();
	}

	/**
	 * The site's page in MainWP.
	 *
	 * @param int $id Site id.
	 * @return string
	 */
	protected function site_admin_url( $id ) {
		return admin_url( 'admin.php?page=managesites&dashboard=' . (int) $id );
	}

	/**
	 * A site's name for a card: its name in MainWP, else its address.
	 *
	 * @param object $site Site row.
	 * @return string
	 */
	protected function name_of( $site ) {
		$name = trim( wp_strip_all_tags( (string) ( $site->name ?? '' ) ) );
		return '' !== $name ? $name : (string) preg_replace( '#^https?://#', '', untrailingslashit( (string) ( $site->url ?? '' ) ) );
	}

	/**
	 * Per-site state.
	 *
	 * @param int        $id    Site id.
	 * @param array|null $value New state to save.
	 * @return array
	 */
	protected function state( $id, $value = null ) {
		$all = get_option( self::STATE, array() );
		$all = is_array( $all ) ? $all : array();
		if ( null !== $value ) {
			$all[ (int) $id ] = $value;
			update_option( self::STATE, $all, false );
			return $value;
		}
		return isset( $all[ (int) $id ] ) && is_array( $all[ (int) $id ] ) ? $all[ (int) $id ] : array();
	}

	// ---------------------------------------------------------------- Uptime.

	/**
	 * MainWP's uptime check, when the status changed (MainWP calls such a heartbeat "important").
	 *
	 * @param int   $importance 1 when the status changed.
	 * @param array $heartbeat  monitor_id, status, msg, http_code, time.
	 * @return int
	 */
	public function uptime( $importance, $heartbeat ) {
		if ( ! $importance || ! is_array( $heartbeat ) || empty( $heartbeat['monitor_id'] ) ) {
			return $importance;
		}
		try {
			$monitor = \MainWP\Dashboard\MainWP_DB_Uptime_Monitoring::instance()->get_monitor_by( 0, 'monitor_id', (int) $heartbeat['monitor_id'] );
		} catch ( \Throwable $e ) {
			return $importance;
		}
		// Sub-page monitors would read as the whole site going down; only the site's main monitor sends.
		$site = $monitor && ! empty( $monitor->wpid ) && empty( $monitor->issub ) ? $this->site( (int) $monitor->wpid ) : null;
		if ( ! $site || ! empty( $site->suspended ) ) {
			return $importance;
		}
		$status = (int) $heartbeat['status'];
		$url    = ! empty( $monitor->_monitor_url ) ? (string) $monitor->_monitor_url : (string) $site->url;
		$state  = $this->state( (int) $site->id );
		if ( self::DOWN === $status ) {
			$this->state( (int) $site->id, array_merge( $state, array( 'down_since' => time() ) ) );
			$this->send_down( $site, $url, (string) ( $heartbeat['msg'] ?? '' ) );
		} elseif ( self::UP === $status ) {
			$since = (int) ( $state['down_since'] ?? 0 );
			unset( $state['down_since'] );
			$this->state( (int) $site->id, $state );
			$this->send_up( $site, $url, $since ? time() - $since : 0 );
		}
		return $importance;
	}

	/**
	 * "Site is down" card.
	 *
	 * @param object $site Site row.
	 * @param string $url  Checked address.
	 * @param string $msg  MainWP's check result, like "500 - down. Internal Server Error".
	 */
	protected function send_down( $site, $url, $msg ) {
		$name = $this->name_of( $site );
		Beepo_Events::emit(
			'mainwp.site_down',
			array(
				/* translators: %s: site name */
				'title'   => sprintf( __( '%s is down', 'beepo' ), $name ),
				'message' => '' !== $msg ? Beepo_Queue::cut( wp_strip_all_tags( $msg ), 300 ) : $url,
				'status'  => 'error',
				'group'   => 'mainwp-uptime-' . (int) $site->id,
				'url'     => $this->site_admin_url( (int) $site->id ),
				'data'    => array(
					'mainwp_site_id' => (int) $site->id,
					'client_site'    => (string) $site->url,
				),
			)
		);
	}

	/**
	 * "Site is back up" card.
	 *
	 * @param object $site Site row.
	 * @param string $url  Checked address.
	 * @param int    $down Seconds it was down, 0 when unknown.
	 */
	protected function send_up( $site, $url, $down ) {
		$name = $this->name_of( $site );
		Beepo_Events::emit(
			'mainwp.site_up',
			array(
				/* translators: %s: site name */
				'title'   => sprintf( __( '%s is back up', 'beepo' ), $name ),
				'message' => $down > 0
					/* translators: %s: how long, like 12 mins */
					? sprintf( __( 'It was down for %s.', 'beepo' ), human_time_diff( time() - $down ) )
					: $url,
				'status'  => 'success',
				'group'   => 'mainwp-uptime-' . (int) $site->id,
				'url'     => $this->site_admin_url( (int) $site->id ),
				'data'    => array(
					'mainwp_site_id' => (int) $site->id,
					'client_site'    => (string) $site->url,
					'down_seconds'   => (int) $down,
				),
			)
		);
	}

	// ---------------------------------------------------------------- Sync.

	/**
	 * After each sync, failed or not. Sends once when a site stops syncing.
	 *
	 * @param bool   $error       Whether the sync failed.
	 * @param object $website     MainWP site.
	 * @param array  $information What the client site answered.
	 * @return bool
	 */
	public function synced( $error, $website, $information ) {
		if ( ! is_object( $website ) || empty( $website->id ) ) {
			return $error;
		}
		$state = $this->state( (int) $website->id );
		$was   = ! empty( $state['sync_failed'] );
		if ( $error && ! $was ) {
			$this->state( (int) $website->id, array_merge( $state, array( 'sync_failed' => time() ) ) );
			$why = is_array( $information ) && ! empty( $information['error'] ) ? (string) $information['error'] : '';
			if ( '' === $why && ! empty( $website->sync_errors ) ) {
				$why = (string) $website->sync_errors;
			}
			$why = trim( wp_strip_all_tags( $why ) );
			Beepo_Events::emit(
				'mainwp.sync_failed',
				array(
					/* translators: %s: site name */
					'title'   => sprintf( __( 'MainWP can’t reach %s', 'beepo' ), $this->name_of( $website ) ),
					'message' => '' !== $why ? Beepo_Queue::cut( $why, 300 ) : __( 'The sync failed. Is the MainWP Child plugin still active on the site?', 'beepo' ),
					'status'  => 'warning',
					'group'   => 'mainwp-sync-' . (int) $website->id,
					'url'     => $this->site_admin_url( (int) $website->id ),
					'data'    => array(
						'mainwp_site_id' => (int) $website->id,
						'client_site'    => (string) $website->url,
					),
				)
			);
		} elseif ( ! $error && $was ) {
			unset( $state['sync_failed'] );
			$this->state( (int) $website->id, $state );
		}
		return $error;
	}

	// ---------------------------------------------------------------- Updates.

	/**
	 * WordPress update done from MainWP.
	 *
	 * @param object $website     Site.
	 * @param array  $information Answer.
	 * @param bool   $success     Whether it worked.
	 * @param string $message     MainWP's message.
	 */
	public function core_updated( $website, $information, $success, $message ) {
		if ( $success || ! is_object( $website ) ) {
			return;
		}
		$this->send_failed( $website, __( 'WordPress', 'beepo' ), wp_strip_all_tags( (string) $message ) );
	}

	/**
	 * Plugin, theme or translation update done from MainWP.
	 *
	 * @param array  $information Answer: upgrades (slug => bool), upgrades_error (slug => message), error.
	 * @param string $type        plugin, theme or translation.
	 * @param string $slugs       Comma-separated slugs.
	 * @param object $website     Site.
	 */
	public function items_updated( $information, $type, $slugs, $website ) {
		if ( ! is_object( $website ) || 'translation' === $type ) {
			return;
		}
		$failed = array();
		if ( is_array( $information ) ) {
			foreach ( (array) ( $information['upgrades_error'] ?? array() ) as $slug => $why ) {
				$failed[ (string) $slug ] = wp_strip_all_tags( (string) $why );
			}
			foreach ( (array) ( $information['upgrades'] ?? array() ) as $slug => $ok ) {
				if ( ! $ok && ! isset( $failed[ (string) $slug ] ) ) {
					$failed[ (string) $slug ] = '';
				}
			}
			if ( ! $failed && ! empty( $information['error'] ) ) {
				$failed[ (string) $slugs ] = wp_strip_all_tags( (string) $information['error'] );
			}
		}
		foreach ( array_slice( $failed, 0, 5, true ) as $slug => $why ) {
			$this->send_failed( $website, $this->item_name( $slug ), $why );
		}
	}

	/**
	 * "plugin-dir/plugin.php" → "plugin-dir".
	 *
	 * @param string $slug Slug.
	 * @return string
	 */
	protected function item_name( $slug ) {
		$slug = (string) $slug;
		return false !== strpos( $slug, '/' ) ? dirname( $slug ) : $slug;
	}

	/**
	 * "Update failed" card.
	 *
	 * @param object $website Site.
	 * @param string $what    What was updated.
	 * @param string $why     Error, maybe empty.
	 */
	protected function send_failed( $website, $what, $why ) {
		Beepo_Events::emit(
			'mainwp.update_failed',
			array(
				/* translators: 1: plugin, theme or WordPress, 2: site name */
				'title'   => sprintf( __( 'Updating %1$s failed on %2$s', 'beepo' ), $what, $this->name_of( $website ) ),
				'message' => '' !== $why ? Beepo_Queue::cut( $why, 300 ) : __( 'MainWP didn’t say why. Check the site, it may be in maintenance mode.', 'beepo' ),
				'status'  => 'error',
				'url'     => $this->site_admin_url( (int) $website->id ),
				'data'    => array(
					'mainwp_site_id' => (int) $website->id,
					'client_site'    => (string) $website->url,
					'item'           => $what,
				),
			)
		);
	}

	/**
	 * Plugin and theme updates waiting, per site.
	 *
	 * @return array{sites: array, plugins: int, themes: int, core: int}
	 */
	public function waiting() {
		$out = array(
			'sites'   => array(),
			'plugins' => 0,
			'themes'  => 0,
			'core'    => 0,
		);
		$ignored = $this->ignored_everywhere();
		foreach ( $this->sites() as $site ) {
			$plugins = json_decode( (string) $site->plugin_upgrades, true );
			$themes  = json_decode( (string) $site->theme_upgrades, true );
			// Updates ignored in MainWP (per site, everywhere, or all of a kind on a site) are left out,
			// so Update all never touches what the agency held back.
			$plugins = is_array( $plugins ) && empty( $site->is_ignorePluginUpdates ) ? $this->not_ignored( $plugins, $site->ignored_plugins, $ignored['plugins'] ) : array();
			$themes  = is_array( $themes ) && empty( $site->is_ignoreThemeUpdates ) ? $this->not_ignored( $themes, $site->ignored_themes, $ignored['themes'] ) : array();
			$core    = empty( $site->is_ignoreCoreUpdates ) ? $this->core_update( (int) $site->id ) : array();
			if ( ! $plugins && ! $themes && ! $core ) {
				continue;
			}
			$out['sites'][ (int) $site->id ] = array(
				'name'    => $this->name_of( $site ),
				'plugins' => array_keys( $plugins ),
				'themes'  => array_keys( $themes ),
				'core'    => $core ? (string) $core['new'] : '',
			);
			$out['plugins'] += count( $plugins );
			$out['themes']  += count( $themes );
			$out['core']    += $core ? 1 : 0;
		}
		return $out;
	}

	/**
	 * Once a day: what's waiting across all sites, when it changed since the last card.
	 */
	public function updates_waiting() {
		if ( ! $this->on( 'mainwp.updates_waiting' ) ) {
			return;
		}
		$w = $this->waiting();
		if ( ! $w['sites'] ) {
			delete_option( self::UPDATES_HASH );
			return;
		}
		$hash = md5( (string) wp_json_encode( $w['sites'] ) );
		if ( get_option( self::UPDATES_HASH ) === $hash ) {
			return;
		}
		update_option( self::UPDATES_HASH, $hash, false );

		$parts = array();
		if ( $w['plugins'] ) {
			/* translators: %d: count */
			$parts[] = sprintf( _n( '%d plugin', '%d plugins', $w['plugins'], 'beepo' ), $w['plugins'] );
		}
		if ( $w['themes'] ) {
			/* translators: %d: count */
			$parts[] = sprintf( _n( '%d theme', '%d themes', $w['themes'], 'beepo' ), $w['themes'] );
		}
		if ( $w['core'] ) {
			/* translators: %d: count */
			$parts[] = sprintf( _n( 'WordPress on %d site', 'WordPress on %d sites', $w['core'], 'beepo' ), $w['core'] );
		}
		$lines = array();
		foreach ( array_slice( $w['sites'], 0, 8, true ) as $site ) {
			$n       = count( $site['plugins'] ) + count( $site['themes'] ) + ( '' !== $site['core'] ? 1 : 0 );
			$lines[] = sprintf( '%s: %d', $site['name'], $n );
		}
		if ( count( $w['sites'] ) > 8 ) {
			/* translators: %d: count */
			$lines[] = sprintf( __( 'and %d more sites', 'beepo' ), count( $w['sites'] ) - 8 );
		}
		$count = count( $w['sites'] );
		Beepo_Events::emit(
			'mainwp.updates_waiting',
			array(
				/* translators: 1: list like "12 plugins, 2 themes", 2: count of sites */
				'title'   => sprintf( _n( '%1$s to update on %2$d site', '%1$s to update on %2$d sites', $count, 'beepo' ), implode( ', ', $parts ), $count ),
				'message' => implode( "\n", $lines ),
				'group'   => 'mainwp-updates',
				'url'     => admin_url( 'admin.php?page=UpdatesManage' ),
				'actions' => $w['plugins'] ? Beepo_Events::buttons(
					array(
						Beepo_Events::button(
							'mainwp.update_all',
							/* translators: %d: count */
							sprintf( _n( 'Update %d plugin', 'Update all %d plugins', $w['plugins'], 'beepo' ), $w['plugins'] ),
							array( 'hash' => $hash ),
							'primary'
						),
					)
				) : array(),
				'data'    => array(
					'sites'   => $count,
					'plugins' => $w['plugins'],
					'themes'  => $w['themes'],
					'core'    => $w['core'],
				),
			)
		);
	}

	/**
	 * Button handlers.
	 *
	 * @param array $handlers Handlers by button id.
	 * @return array
	 */
	public function handlers( $handlers ) {
		$handlers['mainwp.update_all'] = array( $this, 'press_update_all' );
		return $handlers;
	}

	/**
	 * "Update all plugins": runs in the background (it can take minutes), then a card says how it went.
	 *
	 * @param array  $payload Payload.
	 * @param string $who     Who pressed.
	 * @return string|WP_Error
	 */
	public function press_update_all( $payload, $who ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'beepo_cant', __( 'The user buttons act as can’t run updates in MainWP.', 'beepo' ) );
		}
		$w = $this->waiting();
		if ( ! $w['plugins'] ) {
			return __( 'Nothing to update any more.', 'beepo' );
		}
		if ( get_transient( self::UPDATE_JOB ) ) {
			return __( 'Update all is already running. A card follows when it’s done.', 'beepo' );
		}
		set_transient( self::UPDATE_JOB, 1, 30 * MINUTE_IN_SECONDS );
		wp_schedule_single_event( time(), self::UPDATE_JOB, array( (int) get_current_user_id(), (string) $who ) );
		spawn_cron();
		$sites = count( $w['sites'] );
		/* translators: 1: count of plugins, 2: count of sites */
		return sprintf( _n( 'Updating %1$d plugins on %2$d site. A card follows when it’s done.', 'Updating %1$d plugins on %2$d sites. A card follows when it’s done.', $sites, 'beepo' ), $w['plugins'], $sites );
	}

	/**
	 * Runs Update all, site by site, through MainWP.
	 *
	 * @param int    $user_id Who buttons act as.
	 * @param string $who     Who pressed, for the result card.
	 */
	public function run_update_all( $user_id = 0, $who = '' ) {
		if ( $user_id ) {
			wp_set_current_user( (int) $user_id );
		}
		if ( ! class_exists( '\\MainWP\\Dashboard\\MainWP_Updates_Handler' ) ) {
			delete_transient( self::UPDATE_JOB );
			return;
		}
		// Many sites take a while; WP-Cron's usual limit would stop it halfway.
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a long background job.
		}
		$ok     = array();
		$failed = array();
		foreach ( $this->waiting()['sites'] as $id => $site ) {
			if ( ! $site['plugins'] ) {
				continue;
			}
			try {
				$result = \MainWP\Dashboard\MainWP_Updates_Handler::upgrade_plugin_theme_translation( (string) $id, 'plugin', implode( ',', $site['plugins'] ) );
				$errors = is_array( $result ) && ! empty( $result['result_error'] ) ? count( (array) $result['result_error'] ) : 0;
				if ( $errors ) {
					$failed[] = sprintf( '%s: %d', $site['name'], $errors );
				} else {
					$ok[] = $site['name'];
				}
			} catch ( \Throwable $e ) {
				$failed[] = $site['name'] . ': ' . wp_strip_all_tags( $e->getMessage() );
			}
		}
		delete_option( self::UPDATES_HASH );
		delete_transient( self::UPDATE_JOB );
		$lines = array();
		if ( $ok ) {
			/* translators: %s: site names */
			$lines[] = sprintf( __( 'Updated: %s', 'beepo' ), implode( ', ', array_slice( $ok, 0, 10 ) ) . ( count( $ok ) > 10 ? '…' : '' ) );
		}
		if ( $failed ) {
			/* translators: %s: sites with errors */
			$lines[] = sprintf( __( 'Failed: %s', 'beepo' ), implode( '; ', array_slice( $failed, 0, 10 ) ) );
		}
		Beepo_Events::emit(
			'mainwp.updates_done',
			array(
				'title'   => $failed
					/* translators: 1: sites done, 2: sites with errors */
					? sprintf( __( 'Update all: %1$d sites done, %2$d with errors', 'beepo' ), count( $ok ), count( $failed ) )
					/* translators: %d: sites */
					: sprintf( _n( 'Update all: %d site updated', 'Update all: %d sites updated', count( $ok ), 'beepo' ), count( $ok ) ),
				'message' => implode( "\n", $lines ) . ( '' !== $who ? "\n" . sprintf( /* translators: %s: person */ __( 'Started by %s.', 'beepo' ), $who ) : '' ),
				'status'  => $failed ? 'warning' : 'success',
				'group'   => 'mainwp-updates',
				'url'     => admin_url( 'admin.php?page=UpdatesManage' ),
			)
		);
	}

	// ---------------------------------------------------------------- Sites added.

	/**
	 * A new client site in MainWP.
	 *
	 * @param object $website Site.
	 */
	public function site_added( $website ) {
		if ( ! is_object( $website ) || ! $this->on( 'mainwp.site_added' ) ) {
			return;
		}
		Beepo_Events::emit(
			'mainwp.site_added',
			array(
				/* translators: %s: site name */
				'title'   => sprintf( __( '%s added to MainWP', 'beepo' ), $this->name_of( $website ) ),
				'message' => (string) $website->url,
				'url'     => $this->site_admin_url( (int) $website->id ),
			)
		);
	}
}
