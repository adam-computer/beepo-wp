<?php
/**
 * Background sending.
 *
 * @package Beepo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cards are stored in a small table and sent at the end of the request, after the visitor already
 * has their page (when PHP-FPM is used). Cards that fail are retried by WP-Cron with a backoff.
 */
class Beepo_Queue {

	const MAX_ATTEMPTS = 5;
	const BATCH        = 20;

	/**
	 * Row ids queued during this request.
	 *
	 * @var int[]
	 */
	private static $pending = array();

	/**
	 * Hooks the cron job.
	 */
	public static function init() {
		add_action( 'beepo_flush', array( __CLASS__, 'flush_due' ) );
	}

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'beepo_queue';
	}

	/**
	 * Creates or upgrades the table.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$table   = self::table();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				card longtext NOT NULL,
				attempts smallint(5) unsigned NOT NULL DEFAULT 0,
				next_at bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY next_at (next_at)
			) {$charset};"
		);
		update_option( 'beepo_db_version', BEEPO_VERSION, false );
	}

	/**
	 * Queues a card. The beepo_card filter can change it, or return false to drop it.
	 *
	 * @param array  $card     Beepo event fields.
	 * @param string $event_id Plugin event id (for the filter), empty for beepo_send().
	 * @return bool
	 */
	public static function push( array $card, $event_id = '' ) {
		// A copy of the site (staging) sends nothing: its cards would land in the real site's chat.
		if ( ! Beepo_Settings::connected() || '' !== Beepo_Settings::copy_of() ) {
			return false;
		}
		/**
		 * Changes a card before it is sent. Return false to skip it.
		 *
		 * @param array|false $card     Beepo event fields.
		 * @param string      $event_id The plugin's event id, like order.created.
		 */
		$card = apply_filters( 'beepo_card', $card, $event_id );
		if ( ! is_array( $card ) || empty( $card['title'] ) ) {
			return false;
		}
		$card = self::clean( $card );

		global $wpdb;
		if ( get_option( 'beepo_db_version' ) !== BEEPO_VERSION ) {
			self::install();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- own queue table, no cache wanted.
		$ok = $wpdb->insert(
			self::table(),
			array(
				'card'       => wp_json_encode( $card ),
				'attempts'   => 0,
				'next_at'    => time(),
				'created_at' => time(),
			),
			array( '%s', '%d', '%d', '%d' )
		);
		if ( ! $ok ) {
			// No table (or no database): try once right away rather than lose the card.
			$result = Beepo_Client::send( $card, 3 );
			Beepo_Log::add( $card['event'] ?? '', $card['title'], $result['ok'] ? 'sent' : 'failed', $result['code'], $result['error'] );
			return $result['ok'];
		}
		if ( ! self::$pending ) {
			add_action( 'shutdown', array( __CLASS__, 'flush_request' ), 100 );
		}
		self::$pending[] = (int) $wpdb->insert_id;
		return true;
	}

	/**
	 * Sends one card right away, without the queue. For fatal errors, where the database or
	 * the rest of WordPress may be what broke.
	 *
	 * @param array $card Beepo event fields.
	 * @return bool
	 */
	public static function send_now( array $card ) {
		if ( ! Beepo_Settings::connected() ) {
			return false;
		}
		$result = Beepo_Client::send( self::clean( $card ), 3 );
		return $result['ok'];
	}

	/**
	 * Sends this request's cards after the response went out.
	 */
	public static function flush_request() {
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		$ids          = self::$pending;
		self::$pending = array();
		self::send_rows( $ids );
	}

	/**
	 * Cron: sends cards whose retry time has come.
	 */
	public static function flush_due() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is the prefix plus a fixed name.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE next_at <= %d ORDER BY id ASC LIMIT %d", time(), self::BATCH ) );
		self::send_rows( array_map( 'intval', (array) $ids ) );
	}

	/**
	 * Sends rows by id, deleting the ones that are done and rescheduling the rest.
	 *
	 * @param int[] $ids Row ids.
	 */
	private static function send_rows( array $ids ) {
		global $wpdb;
		$table = self::table();
		foreach ( $ids as $id ) {
			// Claim the row first, so a cron run at the same moment can't send it twice.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is the prefix plus a fixed name.
			$claimed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET next_at = %d WHERE id = %d AND next_at <= %d", time() + 300, $id, time() ) );
			if ( ! $claimed ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is the prefix plus a fixed name.
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
			if ( ! $row ) {
				continue;
			}
			$card     = json_decode( $row['card'], true );
			$card     = is_array( $card ) ? $card : array( 'title' => '?' );
			$result   = Beepo_Client::send( $card );
			$attempts = (int) $row['attempts'] + 1;
			$event    = $card['event'] ?? 'beepo_send';
			$title    = $card['title'] ?? '';

			if ( $result['ok'] || ! $result['retry'] || $attempts >= self::MAX_ATTEMPTS ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
				$status = $result['ok'] ? ( 409 === $result['code'] ? 'duplicate' : 'sent' ) : 'failed';
				Beepo_Log::add( $event, $title, $status, $result['code'], 'duplicate' === $status ? '' : $result['error'] );
				continue;
			}
			// Retry after 1, 5, 15, 60 minutes.
			$waits = array( 60, 300, 900, 3600 );
			$wait  = $waits[ min( $attempts - 1, count( $waits ) - 1 ) ];
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $table, array( 'attempts' => $attempts, 'next_at' => time() + $wait ), array( 'id' => $id ), array( '%d', '%d' ), array( '%d' ) );
			Beepo_Log::add( $event, $title, 'retry', $result['code'], $result['error'] );
		}
	}

	/**
	 * Trims fields to Beepo's limits so a long comment or form entry doesn't get the card refused.
	 *
	 * @param array $card Beepo event fields.
	 * @return array
	 */
	public static function clean( array $card ) {
		$card = array_filter(
			$card,
			function ( $value ) {
				return null !== $value;
			}
		);
		$card['title'] = self::cut( wp_strip_all_tags( (string) $card['title'] ), 120 );
		if ( isset( $card['message'] ) ) {
			$card['message'] = self::cut( (string) $card['message'], 4000 );
			if ( '' === $card['message'] ) {
				unset( $card['message'] );
			}
		}
		foreach ( array( 'group', 'dedupe_key' ) as $key ) {
			if ( isset( $card[ $key ] ) ) {
				$card[ $key ] = self::cut( (string) $card[ $key ], 128 );
			}
		}
		if ( isset( $card['url'] ) && 0 !== strpos( (string) $card['url'], 'https://' ) ) {
			unset( $card['url'] ); // Beepo only takes https links.
		}
		if ( isset( $card['actions'] ) ) {
			$card['actions'] = array_slice( array_values( (array) $card['actions'] ), 0, 3 );
			foreach ( $card['actions'] as $i => $action ) {
				$card['actions'][ $i ]['label'] = self::cut( (string) $action['label'], 40 );
			}
			$card['actions'] = Beepo_Actions::prove( $card['actions'] );
			if ( ! $card['actions'] ) {
				unset( $card['actions'] );
			}
		}
		return $card;
	}

	/**
	 * Cuts a string to a length, with an ellipsis.
	 *
	 * @param string $text Text.
	 * @param int    $max  Max characters.
	 * @return string
	 */
	public static function cut( $text, $max ) {
		$text = trim( $text );
		return mb_strlen( $text ) > $max ? rtrim( mb_substr( $text, 0, $max - 1 ) ) . '…' : $text;
	}

	/**
	 * Cards waiting to be sent.
	 *
	 * @return int
	 */
	public static function waiting() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is the prefix plus a fixed name.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}
}
