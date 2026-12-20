<?php
/**
 * Bookings: WooCommerce Bookings and Amelia.
 *
 * @package Beepo
 */

defined( 'ABSPATH' ) || exit;

/**
 * New and cancelled bookings. WooCommerce Bookings that need confirming get Confirm and Decline
 * buttons; Amelia bookings link to Amelia's own page.
 */
class Beepo_Bookings extends Beepo_Integration {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'bookings';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Bookings', 'beepo' );
	}

	/**
	 * Events.
	 *
	 * @return array
	 */
	public function events() {
		return array(
			'booking.created'   => array(
				'label'    => __( 'New booking', 'beepo' ),
				'help'     => __( 'WooCommerce Bookings that need confirming get Confirm and Decline buttons.', 'beepo' ),
				'on'       => true,
				'priority' => 'normal',
			),
			'booking.cancelled' => array(
				'label'    => __( 'Booking cancelled', 'beepo' ),
				'on'       => true,
				'priority' => 'normal',
			),
		);
	}

	/**
	 * WooCommerce Bookings.
	 *
	 * @return bool
	 */
	private function woo_bookings() {
		return function_exists( 'get_wc_booking' );
	}

	/**
	 * Amelia.
	 *
	 * @return bool
	 */
	private function amelia() {
		return defined( 'AMELIA_VERSION' );
	}

	/**
	 * Available with either booking plugin.
	 *
	 * @return bool
	 */
	public function is_available() {
		return $this->woo_bookings() || $this->amelia();
	}

	/**
	 * Note when neither is there.
	 *
	 * @return string
	 */
	public function unavailable_note() {
		return __( 'Install WooCommerce Bookings or Amelia to use these.', 'beepo' );
	}

	/**
	 * Hooks.
	 */
	public function register() {
		if ( $this->woo_bookings() ) {
			add_action( 'woocommerce_booking_pending-confirmation', array( $this, 'woo_new' ), 20 );
			add_action( 'woocommerce_booking_confirmed', array( $this, 'woo_new' ), 20 );
			add_action( 'woocommerce_booking_paid', array( $this, 'woo_new' ), 20 );
			add_action( 'woocommerce_booking_cancelled', array( $this, 'woo_cancelled' ), 20 );
			add_filter( 'beepo_action_handlers', array( $this, 'handlers' ) );
		}
		if ( $this->amelia() ) {
			add_action( 'amelia_after_appointment_booking_saved', array( $this, 'amelia_new' ), 20, 3 );
			add_action( 'amelia_after_booking_canceled', array( $this, 'amelia_cancelled' ), 20 );
		}
	}

	/**
	 * A WooCommerce booking that needs confirming, or was confirmed or paid.
	 * One card per booking: the dedupe key drops the later status changes.
	 *
	 * @param int $booking_id Booking id.
	 */
	public function woo_new( $booking_id ) {
		if ( ! $this->on( 'booking.created' ) ) {
			return;
		}
		$booking = get_wc_booking( $booking_id );
		if ( ! $booking ) {
			return;
		}
		$pending = 'pending-confirmation' === $booking->get_status();
		$lines   = $this->woo_lines( $booking );
		if ( $pending ) {
			$lines[] = __( 'Waiting for you to confirm.', 'beepo' );
		}
		Beepo_Events::emit(
			'booking.created',
			array(
				'title'      => sprintf(
					/* translators: 1: product or service, 2: date and time */
					__( 'New booking: %1$s, %2$s', 'beepo' ),
					$this->woo_product( $booking ),
					$this->when( (int) $booking->get_start() )
				),
				'message'    => implode( "\n", $lines ),
				'group'      => 'booking-' . $booking_id,
				'dedupe_key' => 'booking-' . $booking_id,
				'url'        => admin_url( 'post.php?action=edit&post=' . (int) $booking_id ),
				'actions'    => $pending ? Beepo_Events::buttons(
					array(
						Beepo_Events::button( 'booking.confirm', __( 'Confirm', 'beepo' ), array( 'booking' => (int) $booking_id ), 'primary' ),
						Beepo_Events::button( 'booking.decline', __( 'Decline', 'beepo' ), array( 'booking' => (int) $booking_id ), 'danger' ),
					)
				) : array(),
				'data'       => array(
					'booking_id' => (int) $booking_id,
					'start'      => gmdate( 'c', (int) $booking->get_start() ),
				),
			)
		);
	}

	/**
	 * A WooCommerce booking was cancelled.
	 *
	 * @param int $booking_id Booking id.
	 */
	public function woo_cancelled( $booking_id ) {
		if ( ! $this->on( 'booking.cancelled' ) ) {
			return;
		}
		$booking = get_wc_booking( $booking_id );
		if ( ! $booking ) {
			return;
		}
		Beepo_Events::emit(
			'booking.cancelled',
			array(
				'title'      => sprintf(
					/* translators: 1: product or service, 2: date and time */
					__( 'Booking cancelled: %1$s, %2$s', 'beepo' ),
					$this->woo_product( $booking ),
					$this->when( (int) $booking->get_start() )
				),
				'message'    => implode( "\n", $this->woo_lines( $booking ) ),
				'status'     => 'warning',
				'group'      => 'booking-' . $booking_id,
				'dedupe_key' => 'booking-cancelled-' . $booking_id,
				'url'        => admin_url( 'post.php?action=edit&post=' . (int) $booking_id ),
			)
		);
	}

	/**
	 * Product name of a WooCommerce booking.
	 *
	 * @param WC_Booking $booking Booking.
	 * @return string
	 */
	private function woo_product( $booking ) {
		$product = $booking->get_product();
		return $product ? $product->get_name() : __( 'Booking', 'beepo' );
	}

	/**
	 * Detail lines of a WooCommerce booking: who and how many.
	 *
	 * @param WC_Booking $booking Booking.
	 * @return array
	 */
	private function woo_lines( $booking ) {
		$lines   = array();
		$persons = method_exists( $booking, 'get_persons_total' ) ? (int) $booking->get_persons_total() : 0;
		if ( $persons > 1 ) {
			/* translators: %d: number of people */
			$lines[] = sprintf( _n( '%d person', '%d people', $persons, 'beepo' ), $persons );
		}
		if ( Beepo_Settings::get( 'customer_details', false ) && method_exists( $booking, 'get_customer' ) ) {
			$customer = $booking->get_customer();
			if ( $customer && ! empty( $customer->name ) ) {
				$lines[] = (string) $customer->name;
			}
		}
		return $lines;
	}

	/**
	 * A new Amelia appointment booking.
	 *
	 * @param array $booking     Booking.
	 * @param array $service     Service.
	 * @param array $appointment Appointment.
	 */
	public function amelia_new( $booking, $service, $appointment ) {
		if ( ! $this->on( 'booking.created' ) || ! is_array( $booking ) || empty( $booking['id'] ) ) {
			return;
		}
		$lines = $this->amelia_lines( $booking );
		if ( 'pending' === ( $booking['status'] ?? '' ) ) {
			$lines[] = __( 'Waiting for you to approve it in Amelia.', 'beepo' );
		}
		Beepo_Events::emit(
			'booking.created',
			array(
				'title'      => sprintf(
					/* translators: 1: service, 2: date and time */
					__( 'New booking: %1$s, %2$s', 'beepo' ),
					is_array( $service ) && ! empty( $service['name'] ) ? $service['name'] : __( 'Appointment', 'beepo' ),
					$this->amelia_when( is_array( $appointment ) ? (string) ( $appointment['bookingStart'] ?? '' ) : '' )
				),
				'message'    => implode( "\n", $lines ),
				'group'      => 'amelia-' . (int) $booking['id'],
				'dedupe_key' => 'amelia-' . (int) $booking['id'],
				'url'        => admin_url( 'admin.php?page=wpamelia-appointments' ),
				'data'       => array( 'amelia_booking_id' => (int) $booking['id'] ),
			)
		);
	}

	/**
	 * An Amelia booking was cancelled.
	 *
	 * @param array|null $booking Booking.
	 */
	public function amelia_cancelled( $booking ) {
		if ( ! $this->on( 'booking.cancelled' ) || ! is_array( $booking ) || empty( $booking['id'] ) ) {
			return;
		}
		Beepo_Events::emit(
			'booking.cancelled',
			array(
				'title'      => __( 'Booking cancelled', 'beepo' ),
				'message'    => implode( "\n", $this->amelia_lines( $booking ) ),
				'status'     => 'warning',
				'group'      => 'amelia-' . (int) $booking['id'],
				'dedupe_key' => 'amelia-cancelled-' . (int) $booking['id'],
				'url'        => admin_url( 'admin.php?page=wpamelia-appointments' ),
			)
		);
	}

	/**
	 * Detail lines of an Amelia booking.
	 *
	 * @param array $booking Booking.
	 * @return array
	 */
	private function amelia_lines( array $booking ) {
		$lines   = array();
		$persons = (int) ( $booking['persons'] ?? 0 );
		if ( $persons > 1 ) {
			/* translators: %d: number of people */
			$lines[] = sprintf( _n( '%d person', '%d people', $persons, 'beepo' ), $persons );
		}
		$customer = $booking['customer'] ?? null;
		if ( Beepo_Settings::get( 'customer_details', false ) && is_array( $customer ) ) {
			$name = trim( ( $customer['firstName'] ?? '' ) . ' ' . ( $customer['lastName'] ?? '' ) );
			if ( $name ) {
				$lines[] = $name;
			}
		}
		return $lines;
	}

	/**
	 * Amelia's start time (site time, Y-m-d H:i:s) for a card.
	 *
	 * @param string $start Start.
	 * @return string
	 */
	private function amelia_when( $start ) {
		$date = $start ? date_create_immutable( $start, wp_timezone() ) : false;
		return $date ? $this->when( $date->getTimestamp() ) : '?';
	}

	/**
	 * A start time in the site's date and time format.
	 *
	 * @param int $timestamp Timestamp.
	 * @return string
	 */
	private function when( $timestamp ) {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}

	/**
	 * Confirm and Decline for WooCommerce Bookings.
	 *
	 * @param array $handlers Handlers.
	 * @return array
	 */
	public function handlers( $handlers ) {
		$change = function ( $payload, $who, $to ) {
			$booking = get_wc_booking( (int) ( $payload['booking'] ?? 0 ) );
			if ( ! $booking ) {
				return new WP_Error( 'gone', __( 'That booking no longer exists.', 'beepo' ) );
			}
			if ( ! current_user_can( 'edit_post', $booking->get_id() ) ) {
				return new WP_Error( 'cap', __( 'The plugin’s user can’t edit bookings.', 'beepo' ) );
			}
			if ( 'pending-confirmation' !== $booking->get_status() ) {
				/* translators: %s: status */
				return new WP_Error( 'state', sprintf( __( 'The booking is already %s.', 'beepo' ), $booking->get_status() ) );
			}
			$booking->update_status( $to );
			$order = method_exists( $booking, 'get_order' ) ? $booking->get_order() : null;
			if ( $order ) {
				$order->add_order_note(
					'confirmed' === $to
						/* translators: 1: booking id, 2: person who pressed */
						? sprintf( __( 'Booking #%1$d confirmed in Beepo by %2$s.', 'beepo' ), $booking->get_id(), $who ? $who : '?' )
						/* translators: 1: booking id, 2: person who pressed */
						: sprintf( __( 'Booking #%1$d declined in Beepo by %2$s.', 'beepo' ), $booking->get_id(), $who ? $who : '?' )
				);
			}
			return 'confirmed' === $to ? __( 'Booking confirmed', 'beepo' ) : __( 'Booking declined', 'beepo' );
		};
		$handlers['booking.confirm'] = fn( $payload, $who ) => $change( $payload, $who, 'confirmed' );
		$handlers['booking.decline'] = fn( $payload, $who ) => $change( $payload, $who, 'cancelled' );
		return $handlers;
	}
}
