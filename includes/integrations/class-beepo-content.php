<?php
/**
 * Comments, posts and signups.
 *
 * @package Beepo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Comments waiting for approval (with Approve and Spam buttons), posts submitted for review,
 * and new user signups.
 */
class Beepo_Content extends Beepo_Integration {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'content';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Comments and users', 'beepo' );
	}

	/**
	 * Events.
	 *
	 * @return array
	 */
	public function events() {
		return array(
			'comment.pending' => array(
				'label'    => __( 'Comment waiting for approval', 'beepo' ),
				'help'     => __( 'With Approve and Spam buttons.', 'beepo' ),
				'on'       => true,
				'priority' => 'normal',
			),
			'post.pending'    => array(
				'label'    => __( 'Post submitted for review', 'beepo' ),
				'on'       => true,
				'priority' => 'normal',
			),
			'user.registered' => array(
				'label'    => __( 'New user signup', 'beepo' ),
				'on'       => false,
				'priority' => 'low',
			),
		);
	}

	/**
	 * Hooks.
	 */
	public function register() {
		add_action( 'comment_post', array( $this, 'comment_posted' ), 20, 3 );
		add_action( 'transition_post_status', array( $this, 'post_status' ), 20, 3 );
		add_action( 'user_register', array( $this, 'user_registered' ), 20 );
		add_filter( 'beepo_action_handlers', array( $this, 'handlers' ) );
	}

	/**
	 * New comment.
	 *
	 * @param int        $comment_id Comment id.
	 * @param int|string $approved   1, 0 or 'spam'.
	 * @param array      $data       Comment data.
	 */
	public function comment_posted( $comment_id, $approved, $data ) {
		// Product reviews are sent by the WooCommerce integration.
		$pending = 0 === $approved || '0' === $approved;
		if ( ! $pending || 'review' === ( $data['comment_type'] ?? '' ) || ! $this->on( 'comment.pending' ) ) {
			return;
		}
		$comment = get_comment( $comment_id );
		if ( ! $comment ) {
			return;
		}
		$post = get_post( $comment->comment_post_ID );
		Beepo_Events::emit(
			'comment.pending',
			array(
				/* translators: 1: author, 2: post title */
				'title'      => sprintf( __( '%1$s commented on %2$s', 'beepo' ), $comment->comment_author ? $comment->comment_author : __( 'Someone', 'beepo' ), $post ? get_the_title( $post ) : '?' ),
				'message'    => wp_strip_all_tags( $comment->comment_content ),
				'group'      => 'comment-' . $comment_id,
				'dedupe_key' => 'comment-' . $comment_id,
				'url'        => admin_url( 'comment.php?action=editcomment&c=' . $comment_id ),
				'actions'    => Beepo_Events::buttons(
					array(
						Beepo_Events::button( 'comment.approve', __( 'Approve', 'beepo' ), array( 'comment' => (int) $comment_id ), 'primary' ),
						Beepo_Events::button( 'comment.spam', __( 'Spam', 'beepo' ), array( 'comment' => (int) $comment_id ), 'danger' ),
					)
				),
				'data'       => array(
					'comment_id' => (int) $comment_id,
					'post'       => $post ? get_permalink( $post ) : null,
				),
			)
		);
	}

	/**
	 * Post moved to pending review.
	 *
	 * @param string  $new  New status.
	 * @param string  $old  Old status.
	 * @param WP_Post $post Post.
	 */
	public function post_status( $new, $old, $post ) {
		if ( 'pending' !== $new || 'pending' === $old || wp_is_post_revision( $post ) || ! $this->on( 'post.pending' ) ) {
			return;
		}
		$author = get_userdata( (int) $post->post_author );
		Beepo_Events::emit(
			'post.pending',
			array(
				/* translators: %s: post title */
				'title'      => sprintf( __( 'Waiting for review: %s', 'beepo' ), get_the_title( $post ) ),
				/* translators: %s: author name */
				'message'    => $author ? sprintf( __( 'By %s', 'beepo' ), $author->display_name ) : '',
				'dedupe_key' => 'post-pending-' . $post->ID . '-' . gmdate( 'Ymd' ),
				'url'        => admin_url( 'post.php?action=edit&post=' . $post->ID ),
				'actions'    => Beepo_Events::buttons( array( Beepo_Events::button( 'post.publish', __( 'Publish', 'beepo' ), array( 'post' => (int) $post->ID ), 'primary' ) ) ),
			)
		);
	}

	/**
	 * New user (admins are sent by the security integration).
	 *
	 * @param int $user_id User id.
	 */
	public function user_registered( $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user || in_array( 'administrator', (array) $user->roles, true ) || ! $this->on( 'user.registered' ) ) {
			return;
		}
		$details = (bool) Beepo_Settings::get( 'customer_details', false );
		Beepo_Events::emit(
			'user.registered',
			array(
				'title'      => $details
					/* translators: %s: username */
					? sprintf( __( 'New user: %s', 'beepo' ), $user->user_login )
					: __( 'New user signed up', 'beepo' ),
				'message'    => $details ? $user->user_email : implode( ', ', (array) $user->roles ),
				'group'      => 'signups-' . gmdate( 'Ymd' ),
				'dedupe_key' => 'user-' . $user_id,
				'url'        => admin_url( 'user-edit.php?user_id=' . $user_id ),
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
		$handlers['comment.approve'] = function ( $payload, $who ) {
			$id = (int) ( $payload['comment'] ?? 0 );
			if ( ! get_comment( $id ) ) {
				return new WP_Error( 'gone', __( 'That comment no longer exists.', 'beepo' ) );
			}
			if ( ! current_user_can( 'moderate_comments' ) ) {
				return new WP_Error( 'cap', __( 'The plugin’s user can’t moderate comments.', 'beepo' ) );
			}
			wp_set_comment_status( $id, 'approve' );
			/* translators: %s: person who pressed */
			add_comment_meta( $id, 'beepo_moderated', sprintf( __( 'Approved from Beepo by %s', 'beepo' ), $who ) );
			return __( 'Comment approved', 'beepo' );
		};
		$handlers['comment.spam']    = function ( $payload ) {
			$id = (int) ( $payload['comment'] ?? 0 );
			if ( ! get_comment( $id ) ) {
				return new WP_Error( 'gone', __( 'That comment no longer exists.', 'beepo' ) );
			}
			if ( ! current_user_can( 'moderate_comments' ) ) {
				return new WP_Error( 'cap', __( 'The plugin’s user can’t moderate comments.', 'beepo' ) );
			}
			wp_spam_comment( $id );
			return __( 'Marked as spam', 'beepo' );
		};
		$handlers['post.publish']    = function ( $payload ) {
			$post = get_post( (int) ( $payload['post'] ?? 0 ) );
			if ( ! $post || 'pending' !== $post->post_status ) {
				return new WP_Error( 'state', __( 'That post isn’t waiting for review any more.', 'beepo' ) );
			}
			if ( ! current_user_can( 'publish_post', $post->ID ) ) {
				return new WP_Error( 'cap', __( 'The plugin’s user can’t publish posts.', 'beepo' ) );
			}
			wp_publish_post( $post );
			return __( 'Post published', 'beepo' );
		};
		return $handlers;
	}
}
