<?php
/**
 * WooCommerce.
 *
 * @package Beepo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Orders, failed payments, refunds, stock, reviews, failed subscription renewals and a daily summary.
 */
class Beepo_Woo extends Beepo_Integration {

	/** Statuses an order leaves when it becomes a real order. */
	const FROM = array( 'pending', 'failed', 'checkout-draft', 'draft' );
	/** Statuses that make it a real order. */
	const TO = array( 'processing', 'on-hold', 'completed' );

	/** Cron hook for the daily sales summary. */
	const SUMMARY_HOOK = 'beepo_daily_summary';

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'woo';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'WooCommerce', 'beepo' );
	}

	/**
	 * Events.
	 *
	 * @return array
	 */
	public function events() {
		$events = array(
			'order.created'        => array(
				'label'    => __( 'New order', 'beepo' ),
				'help'     => __( 'Off by default: the WooCommerce app already pushes new orders. Turn it on for buttons, a minimum total or ringing.', 'beepo' ),
				'on'       => false,
				'priority' => 'normal',
			),
			'order.failed'         => array(
				'label'    => __( 'Payment failed', 'beepo' ),
				'on'       => true,
				'priority' => 'normal',
			),
			'order.refunded'       => array(
				'label'    => __( 'Refund', 'beepo' ),
				'on'       => true,
				'priority' => 'normal',
			),
			'product.low_stock'    => array(
				'label'    => __( 'Low stock', 'beepo' ),
				'on'       => true,
				'priority' => 'low',
			),
			'product.out_of_stock' => array(
				'label'    => __( 'Out of stock', 'beepo' ),
				'on'       => true,
				'priority' => 'normal',
			),
			'product.review'       => array(
				'label'    => __( 'New product review', 'beepo' ),
				'on'       => true,
				'priority' => 'low',
			),
		);
		$events['shop.daily_summary'] = array(
			'label'    => __( 'Daily sales summary', 'beepo' ),
			'help'     => __( 'One card at 9 PM with today’s orders, revenue and best seller.', 'beepo' ),
			'on'       => false,
			'priority' => 'low',
		);
		if ( class_exists( 'WC_Subscriptions' ) || function_exists( 'wcs_get_subscription' ) ) {
			$events['subscription.renewal_failed'] = array(
				'label'    => __( 'Subscription renewal failed', 'beepo' ),
				'on'       => true,
				'priority' => 'high',
			);
		}
		return $events;
	}

	/**
	 * Available with WooCommerce.
	 *
	 * @return bool
	 */
	public function is_available() {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Note when WooCommerce isn't there.
	 *
	 * @return string
	 */
	public function unavailable_note() {
		return __( 'Install WooCommerce to use these.', 'beepo' );
	}

	/**
	 * Hooks.
	 */
	public function register() {
		add_action( 'woocommerce_order_status_changed', array( $this, 'status_changed' ), 20, 4 );
		add_action( 'woocommerce_order_refunded', array( $this, 'refunded' ), 20, 2 );
		add_action( 'woocommerce_low_stock', array( $this, 'low_stock' ) );
		add_action( 'woocommerce_no_stock', array( $this, 'no_stock' ) );
		add_action( 'comment_post', array( $this, 'review' ), 20, 3 );
		add_action( 'woocommerce_subscription_renewal_payment_failed', array( $this, 'renewal_failed' ), 20, 2 );
		add_filter( 'beepo_action_handlers', array( $this, 'handlers' ) );
		add_action( 'init', array( $this, 'schedule_summary' ) );
		add_action( self::SUMMARY_HOOK, array( $this, 'daily_summary' ) );
	}

	/**
	 * Schedules the summary for 9 PM site time, when it is switched on.
	 */
	public function schedule_summary() {
		$next = wp_next_scheduled( self::SUMMARY_HOOK );
		if ( ! $this->on( 'shop.daily_summary' ) ) {
			if ( $next ) {
				wp_clear_scheduled_hook( self::SUMMARY_HOOK );
			}
			return;
		}
		if ( ! $next ) {
			$at = new DateTimeImmutable( 'today 21:00', wp_timezone() );
			if ( $at->getTimestamp() <= time() ) {
				$at = $at->modify( '+1 day' );
			}
			wp_schedule_event( $at->getTimestamp(), 'daily', self::SUMMARY_HOOK );
		}
	}

	/**
	 * Today's orders, revenue and best seller, in one card.
	 */
	public function daily_summary() {
		if ( ! $this->on( 'shop.daily_summary' ) ) {
			return;
		}
		$start    = new DateTimeImmutable( 'today', wp_timezone() );
		$currency = get_woocommerce_currency();
		$orders   = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => array_map( fn( $s ) => 'wc-' . $s, wc_get_is_paid_statuses() ),
				'date_created' => '>=' . $start->getTimestamp(),
				'limit'        => 2000,
			)
		);
		$count   = 0;
		$revenue = 0.0;
		$sold    = array();
		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order || $order->get_currency() !== $currency ) {
				continue;
			}
			++$count;
			$revenue += (float) $order->get_total() - (float) $order->get_total_refunded();
			foreach ( $order->get_items() as $item ) {
				$name          = $item->get_name();
				$sold[ $name ] = ( $sold[ $name ] ?? 0 ) + (int) $item->get_quantity();
			}
		}
		arsort( $sold );
		$best  = array_key_first( $sold );
		$lines = array();
		if ( $best ) {
			/* translators: 1: product, 2: quantity */
			$lines[] = sprintf( __( 'Best seller: %1$s (%2$d sold)', 'beepo' ), $best, $sold[ $best ] );
		}
		if ( $count ) {
			/* translators: %s: average order value */
			$lines[] = sprintf( __( 'Average order: %s', 'beepo' ), $this->money( $revenue / $count, $currency ) );
		}
		Beepo_Events::emit(
			'shop.daily_summary',
			array(
				'title'      => $count
					? sprintf(
						/* translators: 1: number of orders, 2: revenue */
						_n( 'Today: %1$d order · %2$s', 'Today: %1$d orders · %2$s', $count, 'beepo' ),
						$count,
						$this->money( $revenue, $currency )
					)
					: __( 'Today: no orders', 'beepo' ),
				'message'    => implode( "\n", $lines ),
				'group'      => 'daily-summary',
				'dedupe_key' => 'daily-summary-' . $start->format( 'Ymd' ),
				'url'        => admin_url( 'admin.php?page=wc-admin' ),
				'data'       => array(
					'date'     => $start->format( 'Y-m-d' ),
					'orders'   => $count,
					'revenue'  => round( $revenue, 2 ),
					'currency' => $currency,
				),
			)
		);
	}

	/**
	 * Order status changes: new orders and failed payments.
	 *
	 * @param int      $order_id Order id.
	 * @param string   $from     Old status.
	 * @param string   $to       New status.
	 * @param WC_Order $order    Order.
	 */
	public function status_changed( $order_id, $from, $to, $order ) {
		if ( 'failed' === $to && $this->on( 'order.failed' ) ) {
			$card               = $this->order_card( $order );
			$card['title']      = sprintf(
				/* translators: 1: order number, 2: total */
				__( 'Payment failed for order #%1$s · %2$s', 'beepo' ),
				$order->get_order_number(),
				$this->money( $order->get_total(), $order->get_currency() )
			);
			$card['status']     = 'error';
			$card['dedupe_key'] = 'order-failed-' . $order_id . '-' . gmdate( 'YmdHi' );
			Beepo_Events::emit( 'order.failed', $card );
			return;
		}
		if ( ! in_array( $from, self::FROM, true ) || ! in_array( $to, self::TO, true ) || ! $this->on( 'order.created' ) ) {
			return;
		}
		$min = (float) Beepo_Settings::get( 'order_min_total', 0 );
		if ( $min > 0 && (float) $order->get_total() < $min ) {
			return;
		}
		$ring               = (bool) Beepo_Settings::get( 'order_ring', false );
		$card               = $this->order_card( $order );
		$card['dedupe_key'] = 'order-created-' . $order_id;
		$buttons            = array();
		if ( $ring ) {
			// Restaurants and pickup shops: ring through Focus and repeat every minute (up to 5 times) until someone opens the chat or taps a button.
			$card['priority'] = 'high';
			$card['repeat']   = array(
				'every' => '1m',
				'max'   => 5,
			);
			$buttons[]        = Beepo_Events::button( 'order.accept', __( 'Accept', 'beepo' ), array( 'order' => (int) $order_id ), 'primary' );
		}
		if ( 'completed' !== $to ) {
			$buttons[] = Beepo_Events::button( 'order.complete', __( 'Mark complete', 'beepo' ), array( 'order' => (int) $order_id ), $ring ? 'default' : 'primary' );
		}
		$buttons         = Beepo_Events::buttons( $buttons );
		$card['actions'] = array_merge( $buttons, $card['actions'] ?? array() );
		Beepo_Events::emit( 'order.created', $card );
	}

	/**
	 * The shared part of order cards.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private function order_card( $order ) {
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = $item->get_quantity() . ' × ' . $item->get_name();
		}
		$lines = array( implode( "\n", array_slice( $items, 0, 10 ) ) . ( count( $items ) > 10 ? "\n…" : '' ) );
		$more  = array_filter( array( $order->get_payment_method_title(), $order->get_shipping_method() ) );
		if ( $more ) {
			$lines[] = implode( ' · ', $more );
		}
		$card = array(
			'title'   => sprintf(
				/* translators: 1: order number, 2: total */
				__( 'New order #%1$s · %2$s', 'beepo' ),
				$order->get_order_number(),
				$this->money( $order->get_total(), $order->get_currency() )
			),
			'group'   => 'order-' . $order->get_id(),
			'url'     => $order->get_edit_order_url(),
			'data'    => array(
				'order_id' => $order->get_id(),
				'number'   => $order->get_order_number(),
				'total'    => (float) $order->get_total(),
				'currency' => $order->get_currency(),
				'items'    => count( $items ),
				'status'   => $order->get_status(),
			),
			'actions' => array(),
		);
		if ( Beepo_Settings::get( 'customer_details', false ) ) {
			$name    = trim( $order->get_formatted_billing_full_name() );
			$email   = (string) $order->get_billing_email();
			$lines[] = trim( $name . ( $email ? ' · ' . $email : '' ) );
			if ( $email ) {
				$card['actions'][] = Beepo_Events::copy_button( __( 'Copy email', 'beepo' ), $email );
			}
			$card['data']['customer'] = $name;
		}
		$card['message'] = trim( implode( "\n\n", array_filter( $lines ) ) );
		return $card;
	}

	/**
	 * Refund.
	 *
	 * @param int $order_id  Order id.
	 * @param int $refund_id Refund id.
	 */
	public function refunded( $order_id, $refund_id ) {
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		if ( ! $order || ! $refund || ! $this->on( 'order.refunded' ) ) {
			return;
		}
		Beepo_Events::emit(
			'order.refunded',
			array(
				'title'      => sprintf(
					/* translators: 1: amount, 2: order number */
					__( 'Refunded %1$s on order #%2$s', 'beepo' ),
					$this->money( abs( (float) $refund->get_amount() ), $order->get_currency() ),
					$order->get_order_number()
				),
				'message'    => (string) $refund->get_reason(),
				'status'     => 'warning',
				'group'      => 'order-' . $order_id,
				'dedupe_key' => 'refund-' . $refund_id,
				'url'        => $order->get_edit_order_url(),
			)
		);
	}

	/**
	 * Low stock.
	 *
	 * @param WC_Product $product Product.
	 */
	public function low_stock( $product ) {
		/* translators: 1: product name, 2: quantity left */
		$this->stock( 'product.low_stock', $product, __( 'Low stock: %1$s (%2$d left)', 'beepo' ), 'warning' );
	}

	/**
	 * Out of stock.
	 *
	 * @param WC_Product $product Product.
	 */
	public function no_stock( $product ) {
		/* translators: %1$s: product name */
		$this->stock( 'product.out_of_stock', $product, __( 'Out of stock: %1$s', 'beepo' ), 'error' );
	}

	/**
	 * Stock card.
	 *
	 * @param string     $event   Event id.
	 * @param WC_Product $product Product.
	 * @param string     $format  Title format (name, quantity).
	 * @param string     $status  Card status.
	 */
	private function stock( $event, $product, $format, $status ) {
		if ( ! $product || ! $this->on( $event ) ) {
			return;
		}
		$edit = get_edit_post_link( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id(), 'raw' );
		Beepo_Events::emit(
			$event,
			array(
				'title'      => sprintf( $format, $product->get_name(), (int) $product->get_stock_quantity() ),
				'message'    => $product->get_sku() ? 'SKU ' . $product->get_sku() : '',
				'status'     => $status,
				'group'      => 'stock-' . $product->get_id(),
				'dedupe_key' => $event . '-' . $product->get_id() . '-' . gmdate( 'Ymd' ),
				'url'        => $edit ? $edit : admin_url( 'edit.php?post_type=product' ),
				'data'       => array(
					'product_id' => $product->get_id(),
					'sku'        => $product->get_sku(),
					'stock'      => $product->get_stock_quantity(),
				),
			)
		);
	}

	/**
	 * Product review.
	 *
	 * @param int        $comment_id Comment id.
	 * @param int|string $approved   1, 0 or spam.
	 * @param array      $data       Comment data.
	 */
	public function review( $comment_id, $approved, $data ) {
		if ( 'review' !== ( $data['comment_type'] ?? '' ) || 'spam' === $approved || ! $this->on( 'product.review' ) ) {
			return;
		}
		$comment = get_comment( $comment_id );
		$rating  = (int) get_comment_meta( $comment_id, 'rating', true );
		$product = $comment ? wc_get_product( $comment->comment_post_ID ) : null;
		if ( ! $comment || ! $product ) {
			return;
		}
		$pending = 0 === $approved || '0' === $approved;
		Beepo_Events::emit(
			'product.review',
			array(
				'title'      => sprintf(
					/* translators: 1: stars, 2: product */
					__( '%1$s review of %2$s', 'beepo' ),
					$rating ? str_repeat( '★', $rating ) . str_repeat( '☆', 5 - $rating ) : __( 'New', 'beepo' ),
					$product->get_name()
				),
				'message'    => wp_strip_all_tags( $comment->comment_content ),
				'status'     => $rating && $rating <= 2 ? 'warning' : null,
				// A bad review is worth a normal push even when reviews are low priority.
				'priority'   => $rating && $rating <= 2 ? 'normal' : null,
				'dedupe_key' => 'review-' . $comment_id,
				'url'        => admin_url( 'comment.php?action=editcomment&c=' . $comment_id ),
				'actions'    => $pending ? Beepo_Events::buttons(
					array(
						Beepo_Events::button( 'comment.approve', __( 'Approve', 'beepo' ), array( 'comment' => (int) $comment_id ), 'primary' ),
						Beepo_Events::button( 'comment.spam', __( 'Spam', 'beepo' ), array( 'comment' => (int) $comment_id ), 'danger' ),
					)
				) : array(),
				'data'       => array( 'rating' => $rating ),
			)
		);
	}

	/**
	 * Failed renewal (WooCommerce Subscriptions), after its own retries.
	 *
	 * @param WC_Subscription $subscription Subscription.
	 * @param WC_Order        $last_order   Renewal order.
	 */
	public function renewal_failed( $subscription, $last_order ) {
		if ( ! $this->on( 'subscription.renewal_failed' ) || ! $subscription ) {
			return;
		}
		$order = $last_order ? $last_order : $subscription;
		Beepo_Events::emit(
			'subscription.renewal_failed',
			array(
				'title'      => sprintf(
					/* translators: 1: subscription number, 2: amount */
					__( 'Renewal failed for subscription #%1$s · %2$s', 'beepo' ),
					$subscription->get_order_number(),
					$this->money( $order->get_total(), $order->get_currency() )
				),
				'message'    => implode( ', ', array_map( fn( $i ) => $i->get_name(), array_values( $subscription->get_items() ) ) ),
				'status'     => 'error',
				'group'      => 'subscription-' . $subscription->get_id(),
				'dedupe_key' => 'renewal-failed-' . ( $last_order ? $last_order->get_id() : $subscription->get_id() . '-' . gmdate( 'Ymd' ) ),
				'url'        => $subscription->get_edit_order_url(),
			)
		);
	}

	/**
	 * Button handlers.
	 *
	 * @param array $handlers Handlers.
	 * @return array
	 */
	public function handlers( $handlers ) {
		$handlers['order.accept']   = function ( $payload, $who ) {
			$order = wc_get_order( (int) ( $payload['order'] ?? 0 ) );
			if ( ! $order ) {
				return new WP_Error( 'gone', __( 'That order no longer exists.', 'beepo' ) );
			}
			if ( ! current_user_can( 'edit_shop_orders' ) ) {
				return new WP_Error( 'cap', __( 'The plugin’s user can’t edit orders.', 'beepo' ) );
			}
			/* translators: %s: person who pressed */
			$order->add_order_note( sprintf( __( 'Accepted in Beepo by %s.', 'beepo' ), $who ? $who : '?' ) );
			do_action( 'beepo_order_accepted', $order, $who );
			/* translators: %s: order number */
			return sprintf( __( 'Order #%s accepted', 'beepo' ), $order->get_order_number() );
		};
		$handlers['order.complete'] = function ( $payload, $who ) {
			$order = wc_get_order( (int) ( $payload['order'] ?? 0 ) );
			if ( ! $order ) {
				return new WP_Error( 'gone', __( 'That order no longer exists.', 'beepo' ) );
			}
			if ( ! current_user_can( 'edit_shop_orders' ) ) {
				return new WP_Error( 'cap', __( 'The plugin’s user can’t edit orders.', 'beepo' ) );
			}
			if ( 'completed' === $order->get_status() ) {
				/* translators: %s: order number */
				return sprintf( __( 'Order #%s was already complete', 'beepo' ), $order->get_order_number() );
			}
			if ( ! in_array( $order->get_status(), array( 'processing', 'on-hold' ), true ) ) {
				/* translators: %s: status */
				return new WP_Error( 'state', sprintf( __( 'The order is %s, so it can’t be completed from here.', 'beepo' ), wc_get_order_status_name( $order->get_status() ) ) );
			}
			/* translators: %s: person who pressed */
			$order->update_status( 'completed', sprintf( __( 'Completed in Beepo by %s.', 'beepo' ), $who ? $who : '?' ) );
			/* translators: %s: order number */
			return sprintf( __( 'Order #%s marked complete', 'beepo' ), $order->get_order_number() );
		};
		return $handlers;
	}

	/**
	 * Plain-text money, like €54.90.
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency Currency code.
	 * @return string
	 */
	private function money( $amount, $currency ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $currency ) ) ), ENT_QUOTES, 'UTF-8' );
	}
}
