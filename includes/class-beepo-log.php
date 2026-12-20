<?php
/**
 * Delivery log.
 *
 * @package Beepo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the last 50 sends, shown on the settings page.
 */
class Beepo_Log {

	const OPTION = 'beepo_log';
	const KEEP   = 50;

	/**
	 * Adds one line.
	 *
	 * @param string $event  Event name.
	 * @param string $title  Card title.
	 * @param string $status sent, duplicate, retry, failed or skipped.
	 * @param int    $code   HTTP status (0 when none).
	 * @param string $note   Short detail, like an error message.
	 */
	public static function add( $event, $title, $status, $code = 0, $note = '' ) {
		$log = get_option( self::OPTION, array() );
		$log = is_array( $log ) ? $log : array();
		array_unshift(
			$log,
			array(
				'time'   => time(),
				'event'  => (string) $event,
				'title'  => mb_substr( (string) $title, 0, 120 ),
				'status' => (string) $status,
				'code'   => (int) $code,
				'note'   => mb_substr( (string) $note, 0, 200 ),
			)
		);
		update_option( self::OPTION, array_slice( $log, 0, self::KEEP ), false );
	}

	/**
	 * All lines, newest first.
	 *
	 * @return array
	 */
	public static function all() {
		$log = get_option( self::OPTION, array() );
		return is_array( $log ) ? $log : array();
	}
}
