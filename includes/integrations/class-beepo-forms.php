<?php
/**
 * Form plugins.
 *
 * @package Beepo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Entries from Contact Form 7, WPForms, Gravity Forms, Elementor Pro, Fluent Forms and Ninja Forms.
 */
class Beepo_Forms extends Beepo_Integration {

	/** Fields shown on the card at most. */
	const MAX_FIELDS = 8;

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'forms';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Forms', 'beepo' );
	}

	/**
	 * Events.
	 *
	 * @return array
	 */
	public function events() {
		return array(
			'form.entry' => array(
				'label'    => __( 'New form entry', 'beepo' ),
				'help'     => __( 'Contact Form 7, WPForms, Gravity Forms, Elementor Pro, Fluent Forms, Ninja Forms.', 'beepo' ),
				'on'       => true,
				'priority' => 'normal',
			),
		);
	}

	/**
	 * Available when any supported form plugin is active.
	 *
	 * @return bool
	 */
	public function is_available() {
		return (bool) $this->active_plugins();
	}

	/**
	 * Note when none is installed.
	 *
	 * @return string
	 */
	public function unavailable_note() {
		return __( 'Install one of the form plugins above to use this.', 'beepo' );
	}

	/**
	 * Names of the active form plugins.
	 *
	 * @return string[]
	 */
	public function active_plugins() {
		$found = array();
		if ( defined( 'WPCF7_VERSION' ) ) {
			$found[] = 'Contact Form 7';
		}
		if ( function_exists( 'wpforms' ) ) {
			$found[] = 'WPForms';
		}
		if ( class_exists( 'GFForms' ) ) {
			$found[] = 'Gravity Forms';
		}
		if ( defined( 'ELEMENTOR_PRO_VERSION' ) ) {
			$found[] = 'Elementor Pro';
		}
		if ( defined( 'FLUENTFORM' ) ) {
			$found[] = 'Fluent Forms';
		}
		if ( class_exists( 'Ninja_Forms' ) ) {
			$found[] = 'Ninja Forms';
		}
		return $found;
	}

	/**
	 * Hooks for every supported plugin (a hook of a plugin that isn't there never fires).
	 */
	public function register() {
		add_action( 'wpcf7_mail_sent', array( $this, 'cf7' ) );
		add_action( 'wpcf7_mail_failed', array( $this, 'cf7_mail_failed' ) );
		add_action( 'wpforms_process_complete', array( $this, 'wpforms' ), 20, 4 );
		add_action( 'gform_after_submission', array( $this, 'gravity' ), 20, 2 );
		add_action( 'elementor_pro/forms/new_record', array( $this, 'elementor' ), 20, 2 );
		add_action( 'fluentform/submission_inserted', array( $this, 'fluent' ), 20, 3 );
		add_action( 'ninja_forms_after_submission', array( $this, 'ninja' ), 20 );
	}

	/**
	 * Contact Form 7.
	 *
	 * @param WPCF7_ContactForm $form Form.
	 */
	public function cf7( $form, $mail_failed = false ) {
		if ( ! $this->on( 'form.entry' ) || ! class_exists( 'WPCF7_Submission' ) ) {
			return;
		}
		$submission = WPCF7_Submission::get_instance();
		$posted     = $submission ? (array) $submission->get_posted_data() : array();
		$fields     = array();
		foreach ( $posted as $name => $value ) {
			if ( 0 === strpos( (string) $name, '_' ) ) {
				continue;
			}
			$fields[ $this->label_from_name( (string) $name ) ] = $value;
		}
		$this->send( 'Contact Form 7', $form->title(), $fields, admin_url( 'admin.php?page=wpcf7&post=' . $form->id() . '&action=edit' ), 'cf7-' . $form->id(), '', $mail_failed );
	}

	/**
	 * Contact Form 7 couldn't send its email. The entry still comes to the phone, because Contact Form 7 keeps no
	 * copy of its own (unless Flamingo is installed) and this card may be the only one.
	 *
	 * @param WPCF7_ContactForm $form Form.
	 */
	public function cf7_mail_failed( $form ) {
		$this->cf7( $form, true );
	}

	/**
	 * WPForms.
	 *
	 * @param array $fields    Fields.
	 * @param array $entry     Raw entry.
	 * @param array $form_data Form settings.
	 * @param int   $entry_id  Entry id (0 in WPForms Lite).
	 */
	public function wpforms( $fields, $entry, $form_data, $entry_id ) {
		if ( ! $this->on( 'form.entry' ) ) {
			return;
		}
		$out = array();
		foreach ( (array) $fields as $field ) {
			$out[ (string) ( $field['name'] ?? '' ) ] = $field['value'] ?? '';
		}
		$form_id = (int) ( $form_data['id'] ?? 0 );
		$url     = $entry_id ? admin_url( 'admin.php?page=wpforms-entries&view=details&entry_id=' . (int) $entry_id ) : admin_url( 'admin.php?page=wpforms-overview' );
		$this->send( 'WPForms', (string) ( $form_data['settings']['form_title'] ?? 'WPForms' ), $out, $url, 'wpforms-' . $form_id, $entry_id ? 'wpforms-' . $entry_id : '' );
	}

	/**
	 * Gravity Forms.
	 *
	 * @param array $entry Entry.
	 * @param array $form  Form.
	 */
	public function gravity( $entry, $form ) {
		if ( ! $this->on( 'form.entry' ) ) {
			return;
		}
		$out = array();
		foreach ( (array) ( $form['fields'] ?? array() ) as $field ) {
			$id    = is_object( $field ) ? $field->id : ( $field['id'] ?? 0 );
			$label = is_object( $field ) ? $field->label : ( $field['label'] ?? '' );
			if ( isset( $entry[ $id ] ) ) {
				$out[ (string) $label ] = $entry[ $id ];
			} elseif ( is_object( $field ) && is_array( $field->inputs ) ) {
				// Name and address fields keep their parts under ids like 1.3 and 1.6.
				$parts = array();
				foreach ( $field->inputs as $input ) {
					if ( ! empty( $entry[ (string) $input['id'] ] ) ) {
						$parts[] = $entry[ (string) $input['id'] ];
					}
				}
				$out[ (string) $label ] = implode( ' ', $parts );
			}
		}
		$url = admin_url( 'admin.php?page=gf_entries&view=entry&id=' . (int) ( $form['id'] ?? 0 ) . '&lid=' . (int) ( $entry['id'] ?? 0 ) );
		$this->send( 'Gravity Forms', (string) ( $form['title'] ?? 'Gravity Forms' ), $out, $url, 'gf-' . (int) ( $form['id'] ?? 0 ), 'gf-' . (int) ( $entry['id'] ?? 0 ) );
	}

	/**
	 * Elementor Pro forms.
	 *
	 * @param object $record  Form record.
	 * @param object $handler Ajax handler.
	 */
	public function elementor( $record, $handler ) {
		unset( $handler );
		if ( ! $this->on( 'form.entry' ) || ! method_exists( $record, 'get' ) ) {
			return;
		}
		$out = array();
		foreach ( (array) $record->get( 'fields' ) as $id => $field ) {
			$out[ (string) ( $field['title'] ?? $id ) ] = $field['value'] ?? '';
		}
		$this->send( 'Elementor', (string) $record->get_form_settings( 'form_name' ), $out, admin_url( 'admin.php?page=e-form-submissions' ), 'elementor-' . md5( (string) $record->get_form_settings( 'form_name' ) ) );
	}

	/**
	 * Fluent Forms.
	 *
	 * @param int    $entry_id  Entry id.
	 * @param array  $form_data Submitted values by field name.
	 * @param object $form      Form.
	 */
	public function fluent( $entry_id, $form_data, $form ) {
		if ( ! $this->on( 'form.entry' ) ) {
			return;
		}
		$out = array();
		foreach ( (array) $form_data as $name => $value ) {
			if ( 0 === strpos( (string) $name, '_' ) ) {
				continue;
			}
			$out[ $this->label_from_name( (string) $name ) ] = $value;
		}
		$form_id = is_object( $form ) ? (int) $form->id : 0;
		$url     = admin_url( 'admin.php?page=fluent_forms&route=entries&form_id=' . $form_id . '#/entries/' . (int) $entry_id );
		$this->send( 'Fluent Forms', is_object( $form ) ? (string) $form->title : 'Fluent Forms', $out, $url, 'fluent-' . $form_id, 'fluent-' . (int) $entry_id );
	}

	/**
	 * Ninja Forms.
	 *
	 * @param array $data Submission.
	 */
	public function ninja( $data ) {
		if ( ! $this->on( 'form.entry' ) ) {
			return;
		}
		$out = array();
		foreach ( (array) ( $data['fields'] ?? array() ) as $field ) {
			if ( in_array( $field['type'] ?? '', array( 'submit', 'html', 'hr' ), true ) ) {
				continue;
			}
			$out[ (string) ( $field['label'] ?? $field['key'] ?? '' ) ] = $field['value'] ?? '';
		}
		$form_id = (int) ( $data['form_id'] ?? 0 );
		$title   = (string) ( $data['settings']['title'] ?? 'Ninja Forms' );
		$this->send( 'Ninja Forms', $title, $out, admin_url( 'edit.php?post_status=all&post_type=nf_sub&form_id=' . $form_id ), 'ninja-' . $form_id );
	}

	/**
	 * Builds and queues the card.
	 *
	 * @param string $plugin   Form plugin.
	 * @param string $form     Form name.
	 * @param array  $fields   Label => value.
	 * @param string $url      Where to see the entry.
	 * @param string $group    One group per form.
	 * @param string $entry_key Stable entry id for dedupe, if the plugin has one.
	 * @param bool   $mail_failed Whether the form's own email failed.
	 */
	public function send( $plugin, $form, array $fields, $url, $group, $entry_key = '', $mail_failed = false ) {
		$card = self::card( $plugin, $form, $fields, (bool) Beepo_Settings::get( 'form_fields', false ), $mail_failed );
		$card['url']   = $url;
		$card['group'] = $group;
		if ( $entry_key ) {
			$card['dedupe_key'] = $entry_key;
		}
		Beepo_Events::emit( 'form.entry', $card );
	}

	/**
	 * The card, without WordPress (tested on its own).
	 *
	 * @param string $plugin      Form plugin.
	 * @param string $form        Form name.
	 * @param array  $fields      Label => value.
	 * @param bool   $with_values Whether field values may leave the site.
	 * @param bool   $mail_failed Whether the form's own email failed.
	 * @return array
	 */
	public static function card( $plugin, $form, array $fields, $with_values, $mail_failed = false ) {
		$lines = array();
		$email = '';
		$data  = array();
		foreach ( $fields as $label => $value ) {
			if ( self::is_secret( (string) $label ) ) {
				continue; // Passwords and card details never leave the site, even with Form fields on.
			}
			$value = is_array( $value ) ? implode( ', ', array_map( 'strval', array_filter( $value, 'is_scalar' ) ) ) : (string) $value;
			$value = trim( wp_strip_all_tags( $value ) );
			if ( '' === $value || '' === trim( (string) $label ) ) {
				continue;
			}
			if ( ! $email && is_email( $value ) ) {
				$email = $value;
			}
			if ( count( $lines ) < self::MAX_FIELDS ) {
				$lines[] = $label . ': ' . Beepo_Queue::cut( $value, 400 );
			}
			$data[ (string) $label ] = Beepo_Queue::cut( $value, 1000 );
		}
		$card = array(
			/* translators: %s: form name */
			'title' => sprintf( __( 'New entry: %s', 'beepo' ), '' !== trim( $form ) ? $form : $plugin ),
			'data'  => array( 'form' => $form, 'plugin' => $plugin ),
		);
		if ( $with_values ) {
			$card['message']        = implode( "\n", $lines );
			$card['data']['fields'] = $data;
			if ( $email ) {
				$card['actions'] = array( Beepo_Events::copy_button( __( 'Copy email', 'beepo' ), $email ) );
			}
		} else {
			/* translators: %d: number of fields */
			$card['message'] = sprintf( _n( '%d field filled in. Open the entry to read it.', '%d fields filled in. Open the entry to read them.', count( $data ), 'beepo' ), count( $data ) );
		}
		if ( $mail_failed ) {
			$card['priority'] = 'high';
			$card['status']   = 'warning';
			$card['message']  = __( 'The form’s email to you failed, so this card may be the only copy.', 'beepo' ) . "\n" . $card['message'];
		}
		return $card;
	}

	/**
	 * Fields that hold a password or card details, by their label.
	 *
	 * @param string $label Field label.
	 * @return bool
	 */
	public static function is_secret( $label ) {
		return (bool) preg_match( '/\bpass(word|wd|code)?\b|card.?(number|no)|credit.?card|\bcc.?(num|number)\b|\bcvc\b|\bcvv\b|security.?code|\biban\b/i', $label );
	}

	/**
	 * "your-email" → "Your email".
	 *
	 * @param string $name Field name.
	 * @return string
	 */
	private function label_from_name( $name ) {
		return ucfirst( trim( str_replace( array( '-', '_' ), ' ', preg_replace( '/^your-/', '', $name ) ) ) );
	}
}
