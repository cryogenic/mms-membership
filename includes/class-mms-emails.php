<?php
/**
 * Customisable transactional email templates.
 *
 * Wording is stored in `mms_settings['emails']` and edited in MMS → Settings.
 * Only the message body is customisable; the branded shell, details table and
 * action buttons stay under plugin control.
 *
 * @package MMS_Membership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MMS_Emails
 */
class MMS_Emails {

	const OPTION = 'mms_settings';

	/**
	 * Register the outbound email pause check.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'pre_wp_mail', array( __CLASS__, 'block_when_paused' ), 99, 2 );
	}

	/**
	 * Stop every wp_mail() call while the admin pause switch is on.
	 *
	 * Returning true simulates a successful send so screens and activity logs
	 * behave normally during imports and live testing.
	 *
	 * @param mixed $return Short-circuit value from earlier filters.
	 * @param array $atts   wp_mail() arguments.
	 * @return mixed
	 */
	public static function block_when_paused( $return, $atts ) {
		if ( self::is_paused() ) {
			return true;
		}

		return $return;
	}

	/**
	 * Whether all outbound email is paused.
	 *
	 * @return bool
	 */
	public static function is_paused() {
		$settings = get_option( self::OPTION, array() );

		return is_array( $settings ) && ! empty( $settings['email_paused'] );
	}

	/**
	 * Supported templates: key => label.
	 *
	 * @return array<string,string>
	 */
	public static function template_keys() {
		return array(
			'approved' => __( 'Application approved — payment pending', 'mms-membership' ),
			'payment'  => __( 'Payment received — receipt ready', 'mms-membership' ),
			'account'  => __( 'Member account — login details', 'mms-membership' ),
			'password' => __( 'Member password — reset by admin', 'mms-membership' ),
			'reset_link' => __( 'Password reset — secure one-time link', 'mms-membership' ),
			'company'  => __( 'Existing account — new company added', 'mms-membership' ),
			'renewal_reminder' => __( 'Renewal reminder — membership expiring', 'mms-membership' ),
			'renewal_expired'  => __( 'Renewal reminder — membership expired', 'mms-membership' ),
		);
	}

	/**
	 * Default subject and body for each template.
	 *
	 * @return array<string,array<string,string>>
	 */
	public static function defaults() {
		return array(
			'approved' => array(
				'subject' => __( 'Application {reference} approved — payment pending', 'mms-membership' ),
				'body'    => '<p>' . sprintf(
					/* translators: %s: applicant name */
					esc_html__( 'Dear %s,', 'mms-membership' ),
					'{name}'
				) . '</p>'
					. '<p>' . esc_html__( 'Good news — your membership application has been approved. Your membership will be activated once payment is received.', 'mms-membership' ) . '</p>',
			),
			'payment'  => array(
				'subject' => __( 'Payment received — membership {membership_no}', 'mms-membership' ),
				'body'    => '<p>' . sprintf(
					/* translators: %s: applicant name */
					esc_html__( 'Dear %s,', 'mms-membership' ),
					'{name}'
				) . '</p>'
					. '<p>' . esc_html__( 'Thank you. Your payment for {company_name} has been received. Your membership is active until {expiry_date}.', 'mms-membership' ) . '</p>',
			),
			'account'  => array(
				'subject' => __( 'Your MACM member account — {reference}', 'mms-membership' ),
				'body'    => '<p>' . sprintf(
					/* translators: %s: Person In Charge name */
					esc_html__( 'Dear %s,', 'mms-membership' ),
					'{name}'
				) . '</p>'
					. '<p>' . esc_html__( 'A member account has been created for {company_name}. Use the login details below to sign in to the member portal.', 'mms-membership' ) . '</p>'
					. '<p>' . esc_html__( 'For your security, please change your password after signing in.', 'mms-membership' ) . '</p>',
			),
			'password' => array(
				'subject' => __( 'Your MACM member password has been reset — {reference}', 'mms-membership' ),
				'body'    => '<p>' . sprintf(
					/* translators: %s: Person In Charge name */
					esc_html__( 'Dear %s,', 'mms-membership' ),
					'{name}'
				) . '</p>'
					. '<p>' . esc_html__( 'The password for your member account has been reset by MACM. Use the login details below to sign in to the member portal.', 'mms-membership' ) . '</p>'
					. '<p>' . esc_html__( 'If you did not expect this change, contact MACM immediately.', 'mms-membership' ) . '</p>',
			),
			'reset_link' => array(
				'subject' => __( 'Choose a new MACM password — {reference}', 'mms-membership' ),
				'body'    => '<p>' . sprintf(
					/* translators: %s: Person In Charge name */
					esc_html__( 'Dear %s,', 'mms-membership' ),
					'{name}'
				) . '</p>'
					. '<p>' . esc_html__( 'A password reset was requested for {company_name}. Your member username is {username}.', 'mms-membership' ) . '</p>'
					. '<p>' . esc_html__( 'Use the button in this email to choose a new password. The link is valid until {expires_at}.', 'mms-membership' ) . '</p>'
					. '<p>' . esc_html__( 'If you did not request this reset, contact MACM immediately.', 'mms-membership' ) . '</p>',
			),
			'company'  => array(
				'subject' => __( 'A new company has been added to your account — {company_name}', 'mms-membership' ),
				'body'    => '<p>' . sprintf(
					/* translators: %s: Person In Charge name */
					esc_html__( 'Dear %s,', 'mms-membership' ),
					'{name}'
				) . '</p>'
					. '<p>' . esc_html__( 'A new company, {company_name} ({reference}), has been added to your member account.', 'mms-membership' ) . '</p>'
					. '<p>' . esc_html__( 'Sign in with your usual username and password to view its status, invoices and certificate. No new login details are needed.', 'mms-membership' ) . '</p>',
			),
			'renewal_reminder' => array(
				'subject' => __( 'MACM membership expires {days_text} — {membership_no}', 'mms-membership' ),
				'body'    => '<p>' . sprintf(
					/* translators: %s: Person In Charge name */
					esc_html__( 'Dear %s,', 'mms-membership' ),
					'{name}'
				) . '</p>'
					. '<p>' . esc_html__( 'The MACM membership for {company_name} expires {days_text} ({expiry_date}). Renew before the expiry date to keep your membership active.', 'mms-membership' ) . '</p>',
			),
			'renewal_expired'  => array(
				'subject' => __( 'MACM membership expired — {membership_no}', 'mms-membership' ),
				'body'    => '<p>' . sprintf(
					/* translators: %s: Person In Charge name */
					esc_html__( 'Dear %s,', 'mms-membership' ),
					'{name}'
				) . '</p>'
					. '<p>' . esc_html__( 'The MACM membership for {company_name} expired on {expiry_date}. Renew now to restore your membership benefits and receive an updated certificate.', 'mms-membership' ) . '</p>',
			),
		);
	}

	/**
	 * Placeholders available per template, with a short description.
	 *
	 * @param string $key Template key.
	 * @return array<string,string>
	 */
	public static function placeholders( $key ) {
		$common = array(
			'{name}'        => __( 'Person In Charge name', 'mms-membership' ),
			'{company_name}' => __( 'Company name', 'mms-membership' ),
			'{reference}'   => __( 'Application reference number', 'mms-membership' ),
			'{membership_type}' => __( 'Membership type', 'mms-membership' ),
			'{amount}'      => __( 'Amount (e.g. RM 300.00)', 'mms-membership' ),
			'{login_url}'   => __( 'Member login URL', 'mms-membership' ),
			'{portal_url}'  => __( 'Member dashboard URL', 'mms-membership' ),
			'{site_name}'   => __( 'Site name', 'mms-membership' ),
		);

		if ( 'payment' === $key ) {
			$common += array(
				'{invoice_no}'   => __( 'Invoice number', 'mms-membership' ),
				'{membership_no}' => __( 'Membership number', 'mms-membership' ),
				'{start_date}'   => __( 'Membership start date', 'mms-membership' ),
				'{expiry_date}'  => __( 'Membership expiry date', 'mms-membership' ),
			);
		}

		if ( in_array( $key, array( 'account', 'password' ), true ) ) {
			$common += array(
				'{username}' => __( 'Member username', 'mms-membership' ),
				'{password}' => __( 'New or temporary password', 'mms-membership' ),
			);
		}

		if ( 'reset_link' === $key ) {
			$common += array(
				'{username}'  => __( 'Member username', 'mms-membership' ),
				'{reset_url}' => __( 'One-time password reset URL', 'mms-membership' ),
				'{expires_at}' => __( 'Password reset link expiry date and time', 'mms-membership' ),
			);
		}

		if ( in_array( $key, array( 'renewal_reminder', 'renewal_expired' ), true ) ) {
			$common += array(
				'{membership_no}' => __( 'Membership number', 'mms-membership' ),
				'{expiry_date}'   => __( 'Membership expiry date', 'mms-membership' ),
				'{days_left}'     => __( 'Days until expiry (0 on the expiry day)', 'mms-membership' ),
				'{days_text}'     => __( 'Expiry timing text, e.g. "in 10 days" or "today"', 'mms-membership' ),
			);
		}

		return $common;
	}

	/**
	 * Get the active subject and body for a template, falling back to defaults.
	 *
	 * @param string $key Template key.
	 * @return array{subject:string,body:string}|null
	 */
	public static function get( $key ) {
		$defaults = self::defaults();

		if ( ! isset( $defaults[ $key ] ) ) {
			return null;
		}

		$settings = get_option( self::OPTION, array() );
		$stored   = ( is_array( $settings ) && isset( $settings['emails'][ $key ] ) && is_array( $settings['emails'][ $key ] ) )
			? $settings['emails'][ $key ]
			: array();

		$subject = isset( $stored['subject'] ) ? trim( (string) $stored['subject'] ) : '';
		$body    = isset( $stored['body'] ) ? trim( (string) $stored['body'] ) : '';

		return array(
			'subject' => '' !== $subject ? $subject : $defaults[ $key ]['subject'],
			'body'    => '' !== $body ? $body : $defaults[ $key ]['body'],
		);
	}

	/**
	 * Render the subject with escaped, plain-text placeholder values.
	 *
	 * @param string              $key  Template key.
	 * @param array<string,mixed> $args Placeholder values.
	 * @return string
	 */
	public static function subject( $key, $args ) {
		$template = self::get( $key );

		return $template ? self::render( $template['subject'], $args, false ) : '';
	}

	/**
	 * Render the body with escaped placeholder values.
	 *
	 * @param string              $key  Template key.
	 * @param array<string,mixed> $args Placeholder values.
	 * @return string
	 */
	public static function body( $key, $args ) {
		$template = self::get( $key );

		return $template ? self::render( $template['body'], $args, true ) : '';
	}

	/**
	 * Render a template preview with sample member data and the branded shell.
	 *
	 * @param string $key     Template key.
	 * @param string $subject Current subject, placeholders allowed.
	 * @param string $body    Current body HTML, placeholders allowed.
	 * @return array{subject:string,body:string}|null
	 */
	public static function preview( $key, $subject, $body ) {
		$key = sanitize_key( $key );

		if ( ! isset( self::template_keys()[ $key ] ) ) {
			return null;
		}

		$args = array(
			'name'            => 'Ahmad bin Abdullah',
			'company_name'    => 'Syarikat Contoh Sdn Bhd',
			'reference'       => 'MMS-0001',
			'membership_type' => 'Corporate Member',
			'amount'          => 'RM 300.00',
			'invoice_no'      => 'INV-2026-0001',
			'membership_no'   => 'MACM-2026-0001',
			'start_date'      => '1 January 2026',
			'expiry_date'     => '31 December 2026',
			'username'        => 'ahmad.abdullah',
			'password'        => 'ContohKataLaluan1!',
			'reset_url'       => MMS_Members::login_url(),
			'expires_at'      => '2 January 2026, 12:00 PM',
			'days_left'       => '10',
			'days_text'       => 'in 10 days',
		);

		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );

		return array(
			'subject' => self::render( (string) $subject, $args, false ),
			'body'    => '<!DOCTYPE html><html><body style="margin:0;padding:0;background:#f0f0f1;font-family:Arial,Helvetica,sans-serif;color:#1d2327;">'
				. '<div style="max-width:600px;margin:0 auto;padding:24px 12px;">'
				. '<div style="background:#ffffff;border-radius:6px;padding:32px;">'
				. '<div style="margin:0 0 16px;font-size:15px;line-height:1.55;">' . self::render( (string) $body, $args, true ) . '</div>'
				. '<p style="margin:24px 0 0;font-size:13px;color:#646970;">' . esc_html( $site ) . '</p>'
				. '</div></div></body></html>',
		);
	}

	/**
	 * Replace `{placeholder}` tokens.
	 *
	 * @param string              $text   Template text.
	 * @param array<string,mixed> $args   Placeholder values.
	 * @param bool                $is_html Whether the output is HTML.
	 * @return string
	 */
	private static function render( $text, $args, $is_html ) {
		$values = array(
			'name'            => isset( $args['name'] ) ? (string) $args['name'] : '',
			'company_name'    => isset( $args['company_name'] ) ? (string) $args['company_name'] : '',
			'reference'       => isset( $args['reference'] ) ? (string) $args['reference'] : '',
			'membership_type' => isset( $args['membership_type'] ) ? (string) $args['membership_type'] : '',
			'amount'          => isset( $args['amount'] ) ? (string) $args['amount'] : '',
			'invoice_no'      => isset( $args['invoice_no'] ) ? (string) $args['invoice_no'] : '',
			'membership_no'   => isset( $args['membership_no'] ) ? (string) $args['membership_no'] : '',
			'start_date'      => isset( $args['start_date'] ) ? (string) $args['start_date'] : '',
			'expiry_date'     => isset( $args['expiry_date'] ) ? (string) $args['expiry_date'] : '',
			'username'        => isset( $args['username'] ) ? (string) $args['username'] : '',
			'password'        => isset( $args['password'] ) ? (string) $args['password'] : '',
			'reset_url'       => isset( $args['reset_url'] ) ? (string) $args['reset_url'] : '',
			'expires_at'      => isset( $args['expires_at'] ) ? (string) $args['expires_at'] : '',
			'days_left'       => isset( $args['days_left'] ) ? (string) $args['days_left'] : '',
			'days_text'       => isset( $args['days_text'] ) ? (string) $args['days_text'] : '',
			'login_url'       => MMS_Members::login_url(),
			'portal_url'      => MMS_Members::portal_url(),
			'site_name'       => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
		);

		$url_keys = array( 'login_url', 'portal_url', 'reset_url' );
		$replace  = array();

		foreach ( $values as $name => $value ) {
			if ( $is_html ) {
				$replace[ '{' . $name . '}' ] = in_array( $name, $url_keys, true ) ? esc_url( $value ) : esc_html( $value );
			} else {
				$replace[ '{' . $name . '}' ] = wp_strip_all_tags( $value );
			}
		}

		$output = strtr( $text, $replace );

		return $is_html ? self::inline_image_alignment( $output ) : $output;
	}

	/**
	 * Convert WordPress alignment classes to inline styles.
	 *
	 * The editor relies on theme CSS for `.aligncenter` and friends, but the
	 * email shell and most mail clients do not load theme styles.
	 *
	 * @param string $html Rendered HTML body.
	 * @return string
	 */
	private static function inline_image_alignment( $html ) {
		return preg_replace_callback(
			'/<(img|figure)\b([^>]*)>/i',
			function ( $matches ) {
				$attrs = $matches[2];

				if ( ! preg_match( '/\bclass\s*=\s*("|\')([^"\']*)\1/i', $attrs, $class_match ) ) {
					return $matches[0];
				}

				$classes = preg_split( '/\s+/', trim( $class_match[2] ) );
				$style   = '';

				if ( in_array( 'aligncenter', $classes, true ) ) {
					$style = 'display:block;margin-left:auto;margin-right:auto;';
				} elseif ( in_array( 'alignleft', $classes, true ) ) {
					$style = 'float:left;margin:0 1em 1em 0;';
				} elseif ( in_array( 'alignright', $classes, true ) ) {
					$style = 'float:right;margin:0 0 1em 1em;';
				}

				if ( '' === $style ) {
					return $matches[0];
				}

				$self_close = preg_match( '/\s*\/\s*$/', $attrs ) ? ' /' : '';
				$attrs      = preg_replace( '/\s*\/\s*$/', '', $attrs );

				if ( preg_match( '/\bstyle\s*=\s*("|\')([^"\']*)\1/i', $attrs, $style_match, PREG_OFFSET_CAPTURE ) ) {
					$existing = rtrim( trim( $style_match[2][0] ), ';' );
					$new_attr = 'style="' . esc_attr( $existing . ';' . $style ) . '"';
					$attrs    = substr_replace( $attrs, $new_attr, $style_match[0][1], strlen( $style_match[0][0] ) );
				} else {
					$attrs .= ' style="' . esc_attr( $style ) . '"';
				}

				return '<' . $matches[1] . $attrs . $self_close . '>';
			},
			$html
		);
	}

	public static function deliver( $to, $subject, $body, $headers = array() ) {
		$headers = array_merge(
			array( 'Content-Type: text/html; charset=UTF-8' ),
			is_array( $headers ) ? $headers : array()
		);

		return (bool) wp_mail( $to, $subject, $body, $headers );
	}
}
