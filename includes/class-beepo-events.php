<?php
/**
 * Event list.
 *
 * @package Beepo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every event the plugin can send, collected from the integrations.
 */
class Beepo_Events {

	/**
	 * One event's definition.
	 *
	 * @param string $event_id Event id like order.created.
	 * @return array|null label, help, on, priority, integration.
	 */
	public static function get( $event_id ) {
		foreach ( Beepo_Plugin::integrations() as $integration ) {
			$events = $integration->events();
			if ( isset( $events[ $event_id ] ) ) {
				return $events[ $event_id ] + array( 'integration' => $integration->id() );
			}
		}
		return null;
	}

	/**
	 * Builds a card for an event and queues it, if the event is switched on.
	 * Adds the event name and the chosen priority.
	 *
	 * @param string $event_id Event id like order.created.
	 * @param array  $card     Beepo event fields (title, message, group, url, actions…).
	 * @param bool   $now      Send right away instead of queueing (fatal errors).
	 * @return bool Whether the card was queued or sent.
	 */
	public static function emit( $event_id, array $card, $now = false ) {
		$setting = Beepo_Settings::event( $event_id );
		if ( ! $setting['on'] || ! Beepo_Settings::connected() ) {
			return false;
		}
		$card['event'] = $event_id;
		if ( empty( $card['priority'] ) ) {
			$card['priority'] = $setting['priority'];
		}
		if ( 'high' !== $card['priority'] ) {
			unset( $card['repeat'] ); // Beepo repeats only high-priority cards.
		}
		$card['data'] = array_merge( array( 'site' => home_url( '/' ) ), $card['data'] ?? array() );
		if ( $now ) {
			$card = apply_filters( 'beepo_card', $card, $event_id );
			if ( ! is_array( $card ) ) {
				return false;
			}
			$ok = Beepo_Queue::send_now( $card );
			try {
				Beepo_Log::add( $event_id, (string) $card['title'], $ok ? 'sent' : 'failed' );
			} catch ( \Throwable $e ) {
				unset( $e ); // The database may be what broke.
			}
			return $ok;
		}
		return Beepo_Queue::push( $card, $event_id );
	}

	/**
	 * A button for a card, pointing at this site's REST route. Returns null when buttons can't work:
	 * no signing secret, or the site isn't on https (Beepo only calls https addresses).
	 *
	 * @param string $id      Handler id, like comment.approve.
	 * @param string $label   Button text.
	 * @param array  $payload Echoed back on press (object ids).
	 * @param string $style   default, primary or danger.
	 * @return array|null
	 */
	public static function button( $id, $label, array $payload, $style = 'default' ) {
		if ( ! Beepo_Actions::buttons_available() ) {
			return null;
		}
		$button = array(
			'id'      => $id,
			'label'   => $label,
			'url'     => Beepo_Actions::url(),
			'payload' => $payload,
		);
		if ( 'default' !== $style ) {
			$button['style'] = $style;
		}
		return $button;
	}

	/**
	 * A Copy button: the app copies the text, nothing is sent back.
	 *
	 * @param string $label Button text.
	 * @param string $text  Text to copy.
	 * @return array
	 */
	public static function copy_button( $label, $text ) {
		return array(
			'id'    => 'copy-' . substr( md5( $label ), 0, 6 ),
			'label' => $label,
			'copy'  => mb_substr( $text, 0, 1024 ),
		);
	}

	/**
	 * Drops nulls (buttons that can't work) from a list of buttons.
	 *
	 * @param array $buttons Buttons, some null.
	 * @return array
	 */
	public static function buttons( array $buttons ) {
		return array_values( array_filter( $buttons ) );
	}
}
