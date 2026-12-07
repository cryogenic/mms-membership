<?php
/**
 * Admin review panel: applications list, filters, detail screen, document review and member passwords.
 *
 * @package MMS_Membership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MMS_Admin_Applications
 */
class MMS_Admin_Applications {

	const PAGE           = 'mms-applications';
	const NONCE_DOC      = 'mms_update_document';
	const NONCE_DECISION = 'mms_application_decision';
	const NONCE_CERT     = 'mms_admin_certificate';
	const NONCE_BULK     = 'mms_application_bulk';
	const NONCE_PAYMENT  = 'mms_manual_payment';
	const NONCE_PASSWORD = 'mms_admin_member_password';
	const NONCE_ACCOUNT  = 'mms_admin_member_account';
	const NONCE_UPDATE   = 'mms_admin_member_account_update';
	const NONCE_LINK     = 'mms_admin_member_link';
	const NONCE_UNLINK   = 'mms_admin_member_unlink';
	const NONCE_EXPORT   = 'mms_export_companies';
	const NONCE_DELETE   = 'mms_delete_application';
	const NONCE_ARCHIVE  = 'mms_archive_application';
	const NONCE_RESTORE  = 'mms_restore_application';
	const NONCE_UPGRADE  = 'mms_change_membership_type';
	const PER_PAGE       = 20;
	const EXPORT_LIMIT   = 10000;

	/**
	 * Register the POST handlers.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_mms_update_document', array( __CLASS__, 'handle_document_review' ) );
		add_action( 'admin_post_mms_view_document', array( __CLASS__, 'serve_document' ) );
		add_action( 'admin_post_mms_application_decision', array( __CLASS__, 'handle_decision' ) );
		add_action( 'admin_post_mms_admin_certificate', array( __CLASS__, 'handle_certificate' ) );
		add_action( 'admin_post_mms_bulk_action', array( __CLASS__, 'handle_bulk' ) );
		add_action( 'admin_post_mms_manual_payment', array( __CLASS__, 'handle_manual_payment' ) );
		add_action( 'admin_post_mms_admin_member_password', array( __CLASS__, 'handle_member_password' ) );
		add_action( 'admin_post_mms_admin_member_create', array( __CLASS__, 'handle_member_account_create' ) );
		add_action( 'admin_post_mms_admin_member_update', array( __CLASS__, 'handle_member_account_update' ) );
		add_action( 'admin_post_mms_admin_member_link', array( __CLASS__, 'handle_member_link' ) );
		add_action( 'admin_post_mms_admin_member_unlink', array( __CLASS__, 'handle_member_unlink' ) );
		add_action( 'admin_post_mms_export_companies', array( __CLASS__, 'handle_export' ) );
		add_action( 'admin_post_mms_delete_application', array( __CLASS__, 'handle_delete' ) );
		add_action( 'admin_post_mms_archive_application', array( __CLASS__, 'handle_archive' ) );
		add_action( 'admin_post_mms_restore_application', array( __CLASS__, 'handle_restore' ) );
		add_action( 'admin_post_mms_change_membership_type', array( __CLASS__, 'handle_change_type' ) );
	}

	/**
	 * Admin-only download URL for a generated membership certificate.
	 *
	 * @param int $application_id Application ID.
	 * @return string
	 */
	public static function certificate_url( $application_id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'         => 'mms_admin_certificate',
					'application_id' => (int) $application_id,
				),
				admin_url( 'admin-post.php' )
			),
			self::NONCE_CERT . '_' . (int) $application_id
		);
	}

	/**
	 * Stream a membership certificate to the administrator.
	 *
	 * @return void
	 */
	public static function handle_certificate() {
		if ( ! current_user_can( 'mms_review_application' ) ) {
			wp_die( esc_html__( 'You do not have permission to download certificates.', 'mms-membership' ), 403 );
		}

		$application_id = isset( $_GET['application_id'] ) ? absint( $_GET['application_id'] ) : 0;
		check_admin_referer( self::NONCE_CERT . '_' . $application_id );

		$application = MMS_Applications::get( $application_id );

		if ( ! $application ) {
			wp_die( esc_html__( 'Application not found.', 'mms-membership' ), 404 );
		}

		if ( empty( $application['membership_no'] ) || ! in_array( $application['status'], array( MMS_Status::ACTIVE, MMS_Status::EXPIRED ), true ) ) {
			wp_die( esc_html__( 'A certificate is only available once the membership is active.', 'mms-membership' ), 403 );
		}

		$pdf = MMS_Certificate::generate(
			$application,
			MMS_Applications::get_meta( $application_id ),
			MMS_Membership_Types::get_type( $application['membership_type'] )
		);

		if ( is_wp_error( $pdf ) ) {
			wp_die( esc_html( $pdf->get_error_message() ), 500 );
		}

		MMS_Applications::log(
			$application_id,
			'certificate_downloaded',
			sprintf(
				/* translators: 1: membership number, 2: administrator display name */
				__( 'Certificate %1$s downloaded by %2$s.', 'mms-membership' ),
				$application['membership_no'],
				wp_get_current_user()->display_name
			),
			get_current_user_id()
		);

		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( MMS_Certificate::filename( $application ) ) . '"' );
		header( 'Content-Length: ' . strlen( $pdf ) );
		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/**
	 * Manual payment channels.
	 *
	 * @return array<string,string>
	 */
	public static function manual_channels() {
		return array(
			'bank_transfer' => __( 'Bank transfer', 'mms-membership' ),
			'cash'          => __( 'Cash', 'mms-membership' ),
			'cheque'        => __( 'Cheque', 'mms-membership' ),
			'other'         => __( 'Other', 'mms-membership' ),
		);
	}

	/**
	 * Record a manual payment and activate the membership.
	 *
	 * @return void
	 */
	public static function handle_manual_payment() {
		if ( ! current_user_can( 'mms_review_application' ) ) {
			wp_die( esc_html__( 'You do not have permission to record payments.', 'mms-membership' ), 403 );
		}

		check_admin_referer( self::NONCE_PAYMENT );

		$application_id = isset( $_POST['application_id'] ) ? absint( $_POST['application_id'] ) : 0;
		$application    = MMS_Applications::get( $application_id );

		if ( ! $application ) {
			wp_die( esc_html__( 'Application not found.', 'mms-membership' ), 404 );
		}

		$kind = MMS_Payments::kind_for( $application );

		if ( '' === $kind ) {
			self::back_to( $application_id, 'payment_not_open' );
		}

		$type = MMS_Membership_Types::get_type( $application['membership_type'] );

		if ( ! $type ) {
			self::back_to( $application_id, 'payment_invalid' );
		}

		$meta       = MMS_Applications::get_meta( $application_id );
		$payment_id = isset( $_POST['payment_id'] ) ? absint( $_POST['payment_id'] ) : 0;
		$payment    = $payment_id ? MMS_Payments::get( $payment_id ) : null;

		if ( $payment && (int) $payment['application_id'] !== $application_id ) {
			self::back_to( $application_id, 'payment_invalid' );
		}

		if ( ! $payment ) {
			$payment = MMS_Payments::ensure_invoice( $application, $meta, $type, $kind );
		}

		if ( ! $payment ) {
			self::back_to( $application_id, 'payment_missing' );
		}

		if ( 'paid' === $payment['status'] ) {
			self::back_to( $application_id, 'payment_paid' );
		}

		$amount_raw = isset( $_POST['amount'] ) ? sanitize_text_field( wp_unslash( $_POST['amount'] ) ) : '';
		$amount     = round( (float) str_replace( array( ',', ' ' ), '', $amount_raw ), 2 );

		if ( $amount <= 0 ) {
			self::back_to( $application_id, 'payment_invalid' );
		}

		$paid_date = isset( $_POST['paid_date'] ) ? sanitize_text_field( wp_unslash( $_POST['paid_date'] ) ) : '';
		$tz        = wp_timezone();
		$paid_dt   = DateTimeImmutable::createFromFormat( '!Y-m-d', $paid_date, $tz );

		if ( ! $paid_dt || $paid_date > current_time( 'Y-m-d' ) ) {
			self::back_to( $application_id, 'payment_invalid' );
		}

		$paid_at   = $paid_dt->format( 'Y-m-d' ) . ' 00:00:00';
		$reference = isset( $_POST['payment_reference'] ) ? sanitize_text_field( wp_unslash( $_POST['payment_reference'] ) ) : '';
		$note      = isset( $_POST['payment_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['payment_note'] ) ) : '';
		$channel   = isset( $_POST['payment_channel'] ) ? sanitize_key( wp_unslash( $_POST['payment_channel'] ) ) : '';
		$channels  = self::manual_channels();
		$channel   = isset( $channels[ $channel ] ) ? $channels[ $channel ] : $channels['other'];

		$raw = wp_json_encode(
			array(
				'source'      => 'admin_manual',
				'recorded_by' => get_current_user_id(),
				'channel'     => $channel,
				'reference'   => $reference,
				'note'        => $note,
				'amount'      => $amount,
				'paid_date'   => $paid_date,
			)
		);

		global $wpdb;

		$wpdb->update(
			MMS_DB::table( MMS_DB::PAYMENT ),
			array(
				'amount'          => $amount,
				'base_amount'     => $amount,
				'transaction_fee' => 0.00,
				'fee_bearer'      => 'none',
				'provider'        => 'manual',
				'channel'         => $channel,
				'transaction_ref' => $reference,
				'raw_response'    => $raw,
				'updated_at'      => current_time( 'mysql' ),
			),
			array( 'id' => (int) $payment['id'] ),
			array( '%f', '%f', '%f', '%s', '%s', '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);

		$payment['amount']          = $amount;
		$payment['base_amount']     = $amount;
		$payment['transaction_fee'] = 0.00;
		$payment['fee_bearer']      = 'none';
		$payment['provider']        = 'manual';
		$payment['channel']         = $channel;
		$payment['transaction_ref'] = $reference;

		$done = MMS_Payments::complete_payment( $payment, $reference, $raw, $paid_at );

		if ( ! $done ) {
			self::back_to( $application_id, 'payment_paid' );
		}

		MMS_Applications::log(
			$application_id,
			'payment_recorded_manually',
			sprintf(
				/* translators: 1: formatted amount, 2: channel, 3: reference */
				__( 'Manual payment of %1$s recorded via %2$s%3$s.', 'mms-membership' ),
				MMS_Payments::format_amount( $amount, $payment['currency'] ),
				$channel,
				'' !== $reference ? ' (' . $reference . ')' : ''
			),
			get_current_user_id()
		);

		self::back_to( $application_id, 'manual_payment_saved' );
	}

	/**
	 * Queue a one-time password reset email for the linked member account.
	 *
	 * @return void
	 */
	public static function handle_member_password() {
		if ( ! current_user_can( MMS_Admin_Members::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage member password resets.', 'mms-membership' ), 403 );
		}

		check_admin_referer( self::NONCE_PASSWORD );

		$application_id = isset( $_POST['application_id'] ) ? absint( $_POST['application_id'] ) : 0;
		$application    = MMS_Applications::get( $application_id );

		if ( ! $application ) {
			wp_die( esc_html__( 'Application not found.', 'mms-membership' ), 404 );
		}

		$user = ! empty( $application['member_user_id'] ) ? get_userdata( (int) $application['member_user_id'] ) : false;

		if ( ! $user ) {
			self::back_to( $application_id, 'member_password_no_account' );
		}

		if ( MMS_Members::is_staff_account( $user ) ) {
			self::back_to( $application_id, 'member_password_admin' );
		}

		if ( ! MMS_Password_Reset_Queue::request_allowed( get_current_user_id() ) ) {
			self::back_to( $application_id, 'password_reset_throttled' );
		}

		MMS_Password_Reset_Queue::record_request( get_current_user_id() );
		$result = MMS_Password_Reset_Queue::enqueue( $user->ID, $application_id, get_current_user_id(), 'company' );

		if ( is_wp_error( $result ) ) {
			$codes = array(
				'mms_reset_already_queued' => 'password_reset_already_queued',
				'mms_reset_cooldown'       => 'password_reset_cooldown',
				'mms_reset_invalid_email'  => 'password_reset_invalid_email',
			);
			$code  = isset( $codes[ $result->get_error_code() ] ) ? $codes[ $result->get_error_code() ] : 'password_reset_failed';
			self::back_to( $application_id, $code );
		}

		self::back_to( $application_id, 'password_reset_queued' );
	}

	/**
	 * Create a member account for a company that has none, using an admin-set password.
	 *
	 * @return void
	 */
	public static function handle_member_account_create() {
		if ( ! current_user_can( 'mms_review_application' ) ) {
			wp_die( esc_html__( 'You do not have permission to create member accounts.', 'mms-membership' ), 403 );
		}

		check_admin_referer( self::NONCE_ACCOUNT );

		$application_id = isset( $_POST['application_id'] ) ? absint( $_POST['application_id'] ) : 0;
		$application    = MMS_Applications::get( $application_id );

		if ( ! $application ) {
			wp_die( esc_html__( 'Application not found.', 'mms-membership' ), 404 );
		}

		if ( ! empty( $application['member_user_id'] ) ) {
			self::back_to( $application_id, 'member_account_exists' );
		}

		$meta  = MMS_Applications::get_meta( $application_id );
		$email = isset( $_POST['account_email'] ) ? sanitize_email( wp_unslash( $_POST['account_email'] ) ) : '';

		if ( '' === $email || ! is_email( $email ) ) {
			self::back_to( $application_id, 'member_account_invalid' );
		}

		// Use the admin-entered account email without changing the application's PIC details.
		$meta['pic_email'] = $email;

		$existing = get_user_by( 'email', $email );

		if ( $existing instanceof WP_User ) {
			if ( user_can( $existing, 'mms_review_application' ) ) {
				self::back_to( $application_id, 'member_account_admin' );
			}

			MMS_Applications::link_member( $application_id, (int) $existing->ID );

			if ( '' === (string) get_user_meta( $existing->ID, MMS_Members::META_APPLICATION, true ) ) {
				update_user_meta( $existing->ID, MMS_Members::META_APPLICATION, $application_id );
			}

			MMS_Applications::log(
				$application_id,
				'member_account_linked',
				sprintf(
					/* translators: 1: user ID, 2: account email, 3: administrator display name */
					__( 'Member account #%1$d (%2$s) linked by %3$s.', 'mms-membership' ),
					$existing->ID,
					$existing->user_email,
					wp_get_current_user()->display_name
				),
				get_current_user_id()
			);

			MMS_Members::notify_company_added( $application, $meta, $existing );

			self::back_to( $application_id, 'member_account_linked' );
		}

		$login = isset( $_POST['user_login'] ) ? MMS_Members::normalize_login( wp_unslash( $_POST['user_login'] ) ) : '';

		// Passwords keep every character the admin typed; only the length is enforced.
		$password = isset( $_POST['new_password'] ) && is_string( $_POST['new_password'] )
			? (string) wp_unslash( $_POST['new_password'] )
			: '';

		if ( strlen( $password ) < 8 || strlen( $password ) > 200 ) {
			self::back_to( $application_id, 'member_password_short' );
		}

		$result = MMS_Admin_Company::create_account(
			$application_id,
			$meta,
			array(
				'user_login' => $login,
				'user_pass'  => $password,
			)
		);

		if ( is_wp_error( $result ) ) {
			$notice = 'mms_username_taken' === $result->get_error_code() ? 'member_account_username_taken' : 'member_account_failed';
			self::back_to( $application_id, $notice );
		}

		self::back_to( $application_id, $result['sent'] ? 'member_account_created' : 'member_account_email_failed' );
	}

	/**
	 * Update the username and email of an existing member account.
	 *
	 * @return void
	 */
	public static function handle_member_account_update() {
		if ( ! current_user_can( 'mms_review_application' ) ) {
			wp_die( esc_html__( 'You do not have permission to edit member accounts.', 'mms-membership' ), 403 );
		}

		check_admin_referer( self::NONCE_UPDATE );

		$application_id = isset( $_POST['application_id'] ) ? absint( $_POST['application_id'] ) : 0;
		$application    = MMS_Applications::get( $application_id );

		if ( ! $application ) {
			wp_die( esc_html__( 'Application not found.', 'mms-membership' ), 404 );
		}

		$user = ! empty( $application['member_user_id'] ) ? get_userdata( (int) $application['member_user_id'] ) : false;

		if ( ! $user ) {
			self::back_to( $application_id, 'member_password_no_account' );
		}

		if ( user_can( $user, 'mms_review_application' ) ) {
			self::back_to( $application_id, 'member_account_admin' );
		}

		$login = isset( $_POST['user_login'] ) ? MMS_Members::normalize_login( wp_unslash( $_POST['user_login'] ) ) : '';
		$email = isset( $_POST['account_email'] ) ? sanitize_email( wp_unslash( $_POST['account_email'] ) ) : '';

		if ( '' === $login ) {
			self::back_to( $application_id, 'member_account_username_invalid' );
		}

		if ( '' === $email || ! is_email( $email ) ) {
			self::back_to( $application_id, 'member_account_invalid' );
		}

		$login_owner = get_user_by( 'login', $login );
		if ( $login_owner instanceof WP_User && (int) $login_owner->ID !== (int) $user->ID ) {
			self::back_to( $application_id, 'member_account_username_taken' );
		}

		$email_owner = email_exists( $email );
		if ( $email_owner && (int) $email_owner !== (int) $user->ID ) {
			self::back_to( $application_id, 'member_account_email_taken' );
		}

		$changed = array();

		if ( $login !== $user->user_login ) {
			$changed[] = 'username';
		}

		if ( 0 !== strcasecmp( $email, $user->user_email ) ) {
			$changed[] = 'email';
		}

		if ( ! empty( $changed ) ) {
			$rename = null;

			if ( $login !== $user->user_login ) {
				// Core drops user_login on updates, so inject it for this one write only.
				$rename = static function ( $data, $is_update, $user_id ) use ( $login, $user ) {
					if ( $is_update && (int) $user_id === (int) $user->ID ) {
						$data['user_login'] = $login;
					}

					return $data;
				};

				add_filter( 'wp_pre_insert_user_data', $rename, 10, 3 );
			}

			$result = wp_update_user(
				array(
					'ID'         => $user->ID,
					'user_email' => $email,
				)
			);

			if ( $rename ) {
				remove_filter( 'wp_pre_insert_user_data', $rename, 10 );
			}

			if ( is_wp_error( $result ) ) {
				self::back_to( $application_id, 'member_account_update_failed' );
			}

			MMS_Applications::log(
				$application_id,
				'member_account_updated',
				sprintf(
					/* translators: 1: administrator display name, 2: comma separated fields */
					__( 'Member account updated by %1$s: %2$s.', 'mms-membership' ),
					wp_get_current_user()->display_name,
					implode( ', ', $changed )
				),
				get_current_user_id()
			);
		}

		self::back_to( $application_id, 'member_account_updated' );
	}

	/**
	 * Attach an existing member account to a company.
	 *
	 * @return void
	 */
	public static function handle_member_link() {
		if ( ! current_user_can( 'mms_review_application' ) ) {
			wp_die( esc_html__( 'You do not have permission to link member accounts.', 'mms-membership' ), 403 );
		}

		check_admin_referer( self::NONCE_LINK );

		$application_id = isset( $_POST['application_id'] ) ? absint( $_POST['application_id'] ) : 0;
		$application    = MMS_Applications::get( $application_id );

		if ( ! $application ) {
			wp_die( esc_html__( 'Application not found.', 'mms-membership' ), 404 );
		}

		$lookup = isset( $_POST['account_lookup'] ) ? sanitize_text_field( wp_unslash( $_POST['account_lookup'] ) ) : '';
		$user   = self::find_account( $lookup );

		if ( ! $user ) {
			self::back_to( $application_id, 'member_link_not_found' );
		}

		if ( user_can( $user, 'mms_review_application' ) ) {
			self::back_to( $application_id, 'member_link_admin' );
		}

		$current = isset( $application['member_user_id'] ) ? (int) $application['member_user_id'] : 0;

		if ( $current === (int) $user->ID ) {
			self::back_to( $application_id, 'member_link_same' );
		}

		if ( $current ) {
			self::back_to( $application_id, 'member_link_replace' );
		}

		MMS_Applications::link_member( $application_id, (int) $user->ID );

		if ( '' === (string) get_user_meta( $user->ID, MMS_Members::META_APPLICATION, true ) ) {
			update_user_meta( $user->ID, MMS_Members::META_APPLICATION, $application_id );
		}

		MMS_Applications::log(
			$application_id,
			'member_account_linked',
			sprintf(
				/* translators: 1: user ID, 2: account email, 3: administrator display name */
				__( 'Member account #%1$d (%2$s) linked by %3$s.', 'mms-membership' ),
				$user->ID,
				$user->user_email,
				wp_get_current_user()->display_name
			),
			get_current_user_id()
		);

		MMS_Members::notify_company_added( $application, MMS_Applications::get_meta( $application_id ), $user );

		self::back_to( $application_id, 'member_account_linked' );
	}

	/**
	 * Detach a company from its member account without deleting the account.
	 *
	 * @return void
	 */
	public static function handle_member_unlink() {
		if ( ! current_user_can( 'mms_review_application' ) ) {
			wp_die( esc_html__( 'You do not have permission to unlink member accounts.', 'mms-membership' ), 403 );
		}

		check_admin_referer( self::NONCE_UNLINK );

		$application_id = isset( $_POST['application_id'] ) ? absint( $_POST['application_id'] ) : 0;
		$application    = MMS_Applications::get( $application_id );

		if ( ! $application ) {
			wp_die( esc_html__( 'Application not found.', 'mms-membership' ), 404 );
		}

		$user_id = isset( $application['member_user_id'] ) ? (int) $application['member_user_id'] : 0;

		if ( ! $user_id ) {
			self::back_to( $application_id, 'member_link_none' );
		}

		$user = get_userdata( $user_id );

		if ( $user instanceof WP_User && user_can( $user, 'mms_review_application' ) ) {
			self::back_to( $application_id, 'member_unlink_admin' );
		}

		MMS_Applications::link_member( $application_id, 0 );

		// Legacy meta must not keep granting ownership after the row is unlinked.
		if ( (int) get_user_meta( $user_id, MMS_Members::META_APPLICATION, true ) === $application_id ) {
			$remaining = MMS_Applications::for_member( $user_id, array( 'limit' => 1 ) );

			if ( $remaining ) {
				update_user_meta( $user_id, MMS_Members::META_APPLICATION, (int) $remaining[0]['id'] );
			} else {
				delete_user_meta( $user_id, MMS_Members::META_APPLICATION );
			}
		}

		if ( (int) get_user_meta( $user_id, MMS_Members::META_ACTIVE_APPLICATION, true ) === $application_id ) {
			delete_user_meta( $user_id, MMS_Members::META_ACTIVE_APPLICATION );
		}

		MMS_Applications::log(
			$application_id,
			'member_account_unlinked',
			sprintf(
				/* translators: 1: user ID, 2: account email, 3: administrator display name */
				__( 'Member account #%1$d (%2$s) unlinked by %3$s.', 'mms-membership' ),
				$user_id,
				$user instanceof WP_User ? $user->user_email : '—',
				wp_get_current_user()->display_name
			),
			get_current_user_id()
		);

		self::back_to( $application_id, 'member_account_unlinked' );
	}

	/**
	 * Find a member account by email, username or user ID.
	 *
	 * @param string $value Email address, username or numeric user ID.
	 * @return WP_User|null
	 */
	private static function find_account( $value ) {
		$value = trim( (string) $value );

		if ( '' === $value ) {
			return null;
		}

		if ( is_email( $value ) ) {
			$user = get_user_by( 'email', sanitize_email( $value ) );
			if ( $user instanceof WP_User ) {
				return $user;
			}
		}

		if ( ctype_digit( $value ) ) {
			$user = get_user_by( 'id', (int) $value );
			if ( $user instanceof WP_User ) {
				return $user;
			}
		}

		$login = MMS_Members::normalize_login( $value );
		if ( '' !== $login ) {
			$user = get_user_by( 'login', $login );
			if ( $user instanceof WP_User ) {
				return $user;
			}
		}

		return null;
	}

	/**
	 * Redirect back to the detail screen with a message code.
	 *
	 * @param int    $application_id Application ID.
	 * @param string $message Message code.
	 * @return void
	 */
	private static function back_to( $application_id, $message ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => self::PAGE,
					'application' => (int) $application_id,
					'mms_msg'     => $message,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Permanently delete an eligible draft application.
	 *
	 * @return void
	 */
	public static function handle_delete() {
		if ( ! current_user_can( 'mms_review_application' ) ) {
			wp_die( esc_html__( 'You do not have permission to delete applications.', 'mms-membership' ), 403 );
		}

		check_admin_referer( self::NONCE_DELETE );

		$id     = isset( $_POST['application_id'] ) ? absint( $_POST['application_id'] ) : 0;
		$result = MMS_Applications::delete( $id );

		if ( is_wp_error( $result ) ) {
			$message = 'mms_delete_missing' === $result->get_error_code() ? 'delete_missing' : 'delete_blocked';

			if ( 'mms_delete_missing' === $result->get_error_code() ) {
				wp_safe_redirect(
					add_query_arg(
						array(
							'page'    => self::PAGE,
							'mms_msg' => $message,
						),
						admin_url( 'admin.php' )
					)
				);
				exit;
			}

			self::back_to( $id, $message );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => self::PAGE,
					'mms_msg' => 'deleted',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Archive an expired company from the list or detail screen.
	 *
	 * @return void
	 */
	public static function handle_archive() {
		if ( ! current_user_can( 'mms_review_application' ) ) {
			wp_die( esc_html__( 'You do not have permission to archive companies.', 'mms-membership' ), 403 );
		}

		check_admin_referer( self::NONCE_ARCHIVE );

		$id   = isset( $_POST['application_id'] ) ? absint( $_POST['application_id'] ) : 0;
		$from = isset( $_POST['from'] ) ? sanitize_key( wp_unslash( $_POST['from'] ) ) : '';
		$result = MMS_Applications::archive( $id );

		if ( is_wp_error( $result ) ) {
			$message = 'mms_archive_blocked' === $result->get_error_code() ? 'archive_blocked' : 'archive_missing';
			self::back_to( $id, $message );
		}

		if ( 'list' === $from ) {
			wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'mms_msg' => 'archived' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		self::back_to( $id, 'archived' );
	}

	/**
	 * Restore an archived company.
	 *
	 * @return void
	 */
	public static function handle_restore() {
		if ( ! current_user_can( 'mms_review_application' ) ) {
			wp_die( esc_html__( 'You do not have permission to restore companies.', 'mms-membership' ), 403 );
		}

		check_admin_referer( self::NONCE_RESTORE );

		$id   = isset( $_POST['application_id'] ) ? absint( $_POST['application_id'] ) : 0;
		$from = isset( $_POST['from'] ) ? sanitize_key( wp_unslash( $_POST['from'] ) ) : '';
		$result = MMS_Applications::restore( $id );

		if ( is_wp_error( $result ) ) {
			$message = 'mms_restore_invalid' === $result->get_error_code() ? 'restore_invalid' : 'restore_missing';
			self::back_to( $id, $message );
		}

		if ( 'list' === $from ) {
			wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'mms_msg' => 'restored' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		self::back_to( $id, 'restored' );
	}

	/**
	 * Start a membership type change for an active or expired company.
	 *
	 * @return void
	 */
	public static function handle_change_type() {
		if ( ! current_user_can( 'mms_review_application' ) ) {
			wp_die( esc_html__( 'You do not have permission to change membership types.', 'mms-membership' ), 403 );
		}

		check_admin_referer( self::NONCE_UPGRADE );

		$id       = isset( $_POST['application_id'] ) ? absint( $_POST['application_id'] ) : 0;
		$new_type = isset( $_POST['membership_type'] ) ? sanitize_key( wp_unslash( $_POST['membership_type'] ) ) : '';
		$result   = MMS_Applications::upgrade( $id, $new_type );

		if ( is_wp_error( $result ) ) {
			$message = 'mms_upgrade_invalid' === $result->get_error_code() ? 'upgrade_invalid' : 'upgrade_blocked';
			self::back_to( $id, $message );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => self::PAGE,
					'application' => (int) $result,
					'mms_msg'     => 'upgrade_created',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Entry point: detail screen when `application` is set, otherwise the list.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( 'mms_review_application' ) ) {
			wp_die( esc_html__( 'You do not have permission to review applications.', 'mms-membership' ), 403 );
		}

		$id = isset( $_GET['application'] ) ? absint( $_GET['application'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( $id ) {
			self::render_detail( $id );
			return;
		}

		self::render_list();
	}

	/**
	 * Read the current list filters from the query string.
	 *
	 * @return array{status:string,membership_type:string,search:string,order:string,paged:int}
	 */
	private static function current_filters() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$type   = isset( $_GET['membership_type'] ) ? sanitize_key( wp_unslash( $_GET['membership_type'] ) ) : '';
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$order  = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'newest';
		$paged  = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! in_array( $order, array( 'newest', 'oldest' ), true ) ) {
			$order = 'newest';
		}

		return array(
			'status'          => $status,
			'membership_type' => $type,
			'search'          => $search,
			'order'           => $order,
			'paged'           => max( 1, $paged ),
		);
	}

	/**
	 * Query applications with filters.
	 *
	 * @param array $filters Filters from current_filters().
	 * @return array{rows:array<int,object>,total:int}
	 */
	private static function fetch( $filters ) {
		global $wpdb;

		$app  = MMS_DB::table( MMS_DB::APPLICATION );
		$meta = MMS_DB::table( MMS_DB::APPLICATION_META );
		$doc  = MMS_DB::table( MMS_DB::DOCUMENT );
		$pay  = MMS_DB::table( MMS_DB::PAYMENT );

		list( $where_sql, $params ) = self::filter_where( $filters );

		$count_sql = "SELECT COUNT(*) FROM {$app} a LEFT JOIN {$meta} m ON m.application_id = a.id WHERE {$where_sql}";
		$total     = (int) $wpdb->get_var( $params ? $wpdb->prepare( $count_sql, $params ) : $count_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$per_page  = self::PER_PAGE;
		$offset    = ( $filters['paged'] - 1 ) * $per_page;
		$direction = 'oldest' === $filters['order'] ? 'ASC' : 'DESC';

		$rows_sql = "SELECT a.*, m.company_name, m.company_reg_no, m.pic_name, m.pic_email,
			( SELECT COUNT(*) FROM {$doc} d WHERE d.application_id = a.id ) AS doc_total,
			( SELECT COUNT(*) FROM {$doc} d WHERE d.application_id = a.id AND d.review_status <> 'pending' ) AS doc_reviewed,
			( SELECT COUNT(*) FROM {$pay} p WHERE p.application_id = a.id ) AS pay_count,
			( SELECT COUNT(*) FROM {$pay} p WHERE p.application_id = a.id AND p.status = 'pending' AND p.provider_ref <> '' ) AS open_bill_count
			FROM {$app} a
			LEFT JOIN {$meta} m ON m.application_id = a.id
			WHERE {$where_sql}
			ORDER BY COALESCE(a.submitted_at, a.created_at) {$direction}, a.id {$direction}
			LIMIT %d OFFSET %d";

		$rows = $wpdb->get_results( $wpdb->prepare( $rows_sql, array_merge( $params, array( $per_page, $offset ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return array(
			'rows'  => is_array( $rows ) ? $rows : array(),
			'total' => $total,
		);
	}

	/**
	 * Build the shared WHERE clause for the list and export queries.
	 *
	 * @param array $filters Filters from current_filters().
	 * @return array{0:string,1:array<int,string>}
	 */
	private static function filter_where( $filters ) {
		global $wpdb;

		$where  = array( '1=1' );
		$params = array();

		if ( 'archived' === $filters['status'] ) {
			$where[] = 'a.archived_at IS NOT NULL';
		} else {
			$where[] = 'a.archived_at IS NULL';

			if ( '' !== $filters['status'] && MMS_Status::is_valid( $filters['status'] ) ) {
				$where[]  = 'a.status = %s';
				$params[] = $filters['status'];
			}
		}

		if ( '' !== $filters['membership_type'] ) {
			$where[]  = 'a.membership_type = %s';
			$params[] = $filters['membership_type'];
		}

		if ( '' !== $filters['search'] ) {
			$like     = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
			$where[]  = '(a.reference LIKE %s OR m.company_name LIKE %s OR m.company_reg_no LIKE %s OR m.pic_name LIKE %s OR m.pic_email LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		return array( implode( ' AND ', $where ), $params );
	}

	/**
	 * Nonced download URL for exporting the current Company List view.
	 *
	 * @param string $format  csv, xlsx or pdf.
	 * @param array  $filters Filters from current_filters().
	 * @return string
	 */
	private static function export_url( $format, $filters ) {
		$args = array_filter(
			array(
				'status'          => $filters['status'],
				'membership_type' => $filters['membership_type'],
				's'               => $filters['search'],
				'order'           => $filters['order'],
			),
			'strlen'
		);

		$args['action'] = 'mms_export_companies';
		$args['format'] = $format;

		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), self::NONCE_EXPORT );
	}

	/**
	 * Stream the filtered Company List as CSV, XLSX or PDF.
	 *
	 * @return void
	 */
	public static function handle_export() {
		if ( ! current_user_can( 'mms_review_application' ) ) {
			wp_die( esc_html__( 'You do not have permission to export companies.', 'mms-membership' ), 403 );
		}

		check_admin_referer( self::NONCE_EXPORT );

		$format = isset( $_GET['format'] ) ? sanitize_key( wp_unslash( $_GET['format'] ) ) : '';

		if ( ! in_array( $format, array( 'csv', 'xlsx', 'pdf' ), true ) ) {
			wp_die( esc_html__( 'Unsupported export format.', 'mms-membership' ), 400 );
		}

		$filters  = self::current_filters();
		$data     = self::export_data( $filters );
		$filename = 'mms-companies-' . wp_date( 'Y-m-d' );

		if ( 'csv' === $format ) {
			self::stream_csv( $filename . '.csv', $data['headers'], $data['rows'] );
		}

		if ( 'xlsx' === $format ) {
			self::stream_xlsx( $filename . '.xlsx', $data['headers'], $data['rows'] );
		}

		self::stream_pdf( $filename . '.pdf', $data, $filters );
	}

	/**
	 * Fetch every company matching the filters (not just the current page).
	 *
	 * @param array $filters Filters from current_filters().
	 * @return array<int,object>
	 */
	private static function fetch_for_export( $filters ) {
		global $wpdb;

		$app  = MMS_DB::table( MMS_DB::APPLICATION );
		$meta = MMS_DB::table( MMS_DB::APPLICATION_META );
		$doc  = MMS_DB::table( MMS_DB::DOCUMENT );

		list( $where_sql, $params ) = self::filter_where( $filters );

		$direction = 'oldest' === $filters['order'] ? 'ASC' : 'DESC';
		$limit     = self::EXPORT_LIMIT;

		$sql = "SELECT a.*, m.company_name, m.company_reg_no, m.company_email, m.company_phone, m.company_state, m.pic_name, m.pic_email,
			u.user_login AS member_login, u.user_email AS member_email,
			( SELECT COUNT(*) FROM {$doc} d WHERE d.application_id = a.id ) AS doc_total,
			( SELECT COUNT(*) FROM {$doc} d WHERE d.application_id = a.id AND d.review_status <> 'pending' ) AS doc_reviewed
			FROM {$app} a
			LEFT JOIN {$meta} m ON m.application_id = a.id
			LEFT JOIN {$wpdb->users} u ON u.ID = a.member_user_id
			WHERE {$where_sql}
			ORDER BY COALESCE(a.submitted_at, a.created_at) {$direction}, a.id {$direction}
			LIMIT %d";

		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $params, array( $limit ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Column headers and display values shared by every export format.
	 *
	 * @param array $filters Filters from current_filters().
	 * @return array{headers:array<int,string>,rows:array<int,array<int,string>>}
	 */
	private static function export_data( $filters ) {
		$types       = MMS_Membership_Types::get_types();
		$date_format = get_option( 'date_format' );

		$headers = array(
			__( 'Reference', 'mms-membership' ),
			__( 'Company name', 'mms-membership' ),
			__( 'SSM / Registration no.', 'mms-membership' ),
			__( 'Membership type', 'mms-membership' ),
			__( 'Status', 'mms-membership' ),
			__( 'Membership no.', 'mms-membership' ),
			__( 'Certificate no.', 'mms-membership' ),
			__( 'Validity period', 'mms-membership' ),
			__( 'Member account', 'mms-membership' ),
			__( 'PIC name', 'mms-membership' ),
			__( 'PIC email', 'mms-membership' ),
			__( 'Company email', 'mms-membership' ),
			__( 'Company phone', 'mms-membership' ),
			__( 'State', 'mms-membership' ),
			__( 'Documents', 'mms-membership' ),
			__( 'Submitted', 'mms-membership' ),
			__( 'Activated', 'mms-membership' ),
			__( 'Expiry', 'mms-membership' ),
		);

		$rows = array();

		foreach ( self::fetch_for_export( $filters ) as $row ) {
			$rows[] = array(
				'' !== (string) $row->reference ? $row->reference : '#' . (int) $row->id,
				(string) $row->company_name,
				(string) $row->company_reg_no,
				isset( $types[ $row->membership_type ] ) ? $types[ $row->membership_type ]['label'] : (string) $row->membership_type,
				MMS_Status::label( $row->status ),
				(string) $row->membership_no,
				(string) $row->certificate_no,
				( $row->started_at || $row->expires_at )
					? ( $row->started_at ? mysql2date( 'd/m/Y', $row->started_at ) : '—' ) . ' – ' . ( $row->expires_at ? mysql2date( 'd/m/Y', $row->expires_at ) : '—' )
					: '',
				$row->member_login ? $row->member_login . ' <' . $row->member_email . '>' : '',
				(string) $row->pic_name,
				(string) $row->pic_email,
				(string) $row->company_email,
				(string) $row->company_phone,
				(string) $row->company_state,
				sprintf(
					/* translators: 1: reviewed documents, 2: total documents */
					__( '%1$d / %2$d reviewed', 'mms-membership' ),
					(int) $row->doc_reviewed,
					(int) $row->doc_total
				),
				$row->submitted_at ? mysql2date( $date_format, $row->submitted_at ) : '',
				$row->started_at ? mysql2date( $date_format, $row->started_at ) : '',
				$row->expires_at ? mysql2date( $date_format, $row->expires_at ) : '',
			);
		}

		return array(
			'headers' => $headers,
			'rows'    => $rows,
		);
	}

	/**
	 * Neutralise spreadsheet formula injection in exported values.
	 *
	 * @param string $value Cell value.
	 * @return string
	 */
	private static function csv_safe( $value ) {
		$value = (string) $value;

		if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			$value = "'" . $value;
		}

		return $value;
	}

	/**
	 * Send the rows as a UTF-8 CSV download.
	 *
	 * @param string $filename Filename.
	 * @param array  $headers  Column headers.
	 * @param array  $rows     Rows.
	 * @return void
	 */
	public static function stream_csv( $filename, $headers, $rows ) {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );

		$out = fopen( 'php://output', 'w' );

		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, array_map( array( __CLASS__, 'csv_safe' ), $headers ), ',', '"', '\\' );

		foreach ( $rows as $row ) {
			fputcsv( $out, array_map( array( __CLASS__, 'csv_safe' ), $row ), ',', '"', '\\' );
		}

		fclose( $out );
		exit;
	}

	/**
	 * Send the rows as an XLSX download.
	 *
	 * @param string $filename Filename.
	 * @param array  $headers  Column headers.
	 * @param array  $rows     Rows.
	 * @param string $sheet    Worksheet name.
	 * @return void
	 */
	public static function stream_xlsx( $filename, $headers, $rows, $sheet = 'Companies' ) {
		$zip = self::zip_store(
			array(
				'[Content_Types].xml'           => self::xlsx_content_types(),
				'_rels/.rels'                   => self::xlsx_root_rels(),
				'xl/workbook.xml'               => self::xlsx_workbook( $sheet ),
				'xl/_rels/workbook.xml.rels'    => self::xlsx_workbook_rels(),
				'xl/styles.xml'                 => self::xlsx_styles(),
				'xl/worksheets/sheet1.xml'      => self::xlsx_sheet( $headers, $rows ),
			)
		);

		nocache_headers();
		header( 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );
		header( 'Content-Length: ' . strlen( $zip ) );
		echo $zip; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/**
	 * Build an uncompressed ZIP archive without relying on ext-zip.
	 *
	 * @param array<string,string> $files Archive path => contents.
	 * @return string
	 */
	private static function zip_store( $files ) {
		$local   = '';
		$central = '';
		$offset  = 0;
		$now     = getdate();
		$time    = ( $now['hours'] << 11 ) | ( $now['minutes'] << 5 ) | (int) floor( $now['seconds'] / 2 );
		$date    = ( ( $now['year'] - 1980 ) << 9 ) | ( $now['mon'] << 5 ) | $now['mday'];

		foreach ( $files as $name => $data ) {
			$name = (string) $name;
			$data = (string) $data;
			$crc  = crc32( $data );
			$size = strlen( $data );
			$len  = strlen( $name );

			$local .= pack( 'VvvvvvVVVvv', 0x04034b50, 20, 0, 0, $time, $date, $crc, $size, $size, $len, 0 ) . $name . $data;

			$central .= pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, $time, $date, $crc, $size, $size, $len, 0, 0, 0, 0, 0, $offset ) . $name;

			$offset += 30 + $len + $size;
		}

		$count = count( $files );

		return $local . $central . pack( 'VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen( $central ), strlen( $local ), 0 );
	}

	/**
	 * Minimal XLSX package parts (inline strings, one styled header row).
	 *
	 * @return string
	 */
	private static function xlsx_content_types() {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
			. '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
			. '<Default Extension="xml" ContentType="application/xml"/>'
			. '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
			. '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
			. '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
			. '</Types>';
	}

	/**
	 * Root package relationships.
	 *
	 * @return string
	 */
	private static function xlsx_root_rels() {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
			. '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
			. '</Relationships>';
	}

	/**
	 * Workbook with a single worksheet.
	 *
	 * @param string $sheet Worksheet name.
	 * @return string
	 */
	private static function xlsx_workbook( $sheet = 'Companies' ) {
		$sheet = htmlspecialchars( (string) $sheet, ENT_QUOTES | ENT_XML1, 'UTF-8' );

		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
			. '<sheets><sheet name="' . $sheet . '" sheetId="1" r:id="rId1"/></sheets>'
			. '</workbook>';
	}

	/**
	 * Workbook relationships.
	 *
	 * @return string
	 */
	private static function xlsx_workbook_rels() {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
			. '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
			. '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
			. '</Relationships>';
	}

	/**
	 * Worksheet styles: bold white text on a teal fill for the header row.
	 *
	 * @return string
	 */
	private static function xlsx_styles() {
		return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
			. '<fonts count="2">'
			. '<font><sz val="11"/><name val="Calibri"/></font>'
			. '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
			. '</fonts>'
			. '<fills count="3">'
			. '<fill><patternFill patternType="none"/></fill>'
			. '<fill><patternFill patternType="gray125"/></fill>'
			. '<fill><patternFill patternType="solid"><fgColor rgb="FF0F4C5C"/><bgColor indexed="64"/></patternFill></fill>'
			. '</fills>'
			. '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
			. '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
			. '<cellXfs count="2">'
			. '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
			. '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
			. '</cellXfs>'
			. '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
			. '</styleSheet>';
	}

	/**
	 * Worksheet XML: frozen header row, auto filter and sized columns.
	 *
	 * @param array $headers Column headers.
	 * @param array $rows    Rows.
	 * @return string
	 */
	private static function xlsx_sheet( $headers, $rows ) {
		$cols = '';

		foreach ( $headers as $index => $header ) {
			$width = max( 8, min( 48, self::text_length( $header ) + 2 ) );

			foreach ( $rows as $row ) {
				$width = max( $width, min( 48, self::text_length( $row[ $index ] ) + 2 ) );
			}

			$cols .= '<col min="' . ( $index + 1 ) . '" max="' . ( $index + 1 ) . '" width="' . $width . '" customWidth="1"/>';
		}

		$xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			. '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
			. '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
			. '<cols>' . $cols . '</cols>'
			. '<sheetData>';

		$xml .= '<row r="1">';
		foreach ( $headers as $index => $header ) {
			$xml .= self::xlsx_cell( self::xlsx_column( $index ) . '1', $header, 1 );
		}
		$xml .= '</row>';

		$row_number = 1;

		foreach ( $rows as $row ) {
			$row_number++;
			$xml .= '<row r="' . $row_number . '">';

			foreach ( $row as $index => $value ) {
				$xml .= self::xlsx_cell( self::xlsx_column( $index ) . $row_number, $value, 0 );
			}

			$xml .= '</row>';
		}

		$xml .= '</sheetData><autoFilter ref="A1:' . self::xlsx_column( count( $headers ) - 1 ) . $row_number . '"/></worksheet>';

		return $xml;
	}

	/**
	 * Single inline-string cell.
	 *
	 * @param string $ref   Cell reference (e.g. A2).
	 * @param string $value Cell value.
	 * @param int    $style Style index.
	 * @return string
	 */
	private static function xlsx_cell( $ref, $value, $style ) {
		$clean = preg_replace( '/[^\x{09}\x{0A}\x{0D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', (string) $value );
		$clean = htmlspecialchars( null === $clean ? '' : $clean, ENT_QUOTES | ENT_XML1, 'UTF-8' );

		return '<c r="' . $ref . '" t="inlineStr"' . ( $style ? ' s="' . (int) $style . '"' : '' ) . '><is><t xml:space="preserve">' . $clean . '</t></is></c>';
	}

	/**
	 * Spreadsheet column letter for a zero-based index.
	 *
	 * @param int $index Column index.
	 * @return string
	 */
	private static function xlsx_column( $index ) {
		$name  = '';
		$index = (int) $index + 1;

		while ( $index > 0 ) {
			$remainder = ( $index - 1 ) % 26;
			$name      = chr( 65 + $remainder ) . $name;
			$index     = (int) floor( ( $index - 1 ) / 26 );
		}

		return $name;
	}

	/**
	 * Send the rows as a branded landscape PDF.
	 *
	 * @param string $filename Filename.
	 * @param array  $data     Export data with headers and rows.
	 * @param array  $filters  Filters from current_filters().
	 * @return void
	 */
	private static function stream_pdf( $filename, $data, $filters ) {
		if ( ! class_exists( 'FPDF' ) ) {
			wp_die( esc_html__( 'PDF export requires the bundled PDF library.', 'mms-membership' ), 500 );
		}

		$pdf = new \FPDF( 'L', 'mm', 'A4' );
		$pdf->SetAutoPageBreak( false );
		$pdf->SetMargins( 10, 10, 10 );
		$pdf->SetTitle( __( 'Company list', 'mms-membership' ) );
		$pdf->SetAuthor( MMS_Billing::ORG_NAME );
		$pdf->SetCreator( 'MACM Membership' );
		$pdf->AddPage();

		$columns = array(
			array( __( 'Reference', 'mms-membership' ), 24 ),
			array( __( 'Company', 'mms-membership' ), 46 ),
			array( __( 'SSM / Reg. no.', 'mms-membership' ), 26 ),
			array( __( 'Type', 'mms-membership' ), 27 ),
			array( __( 'Status', 'mms-membership' ), 30 ),
			array( __( 'Membership no.', 'mms-membership' ), 25 ),
			array( __( 'Certificate no.', 'mms-membership' ), 28 ),
			array( __( 'PIC email', 'mms-membership' ), 35 ),
			array( __( 'Validity period', 'mms-membership' ), 36 ),
		);

		$page        = 1;
		$y           = self::pdf_head( $pdf, count( $data['rows'] ), self::pdf_filters_note( $filters ) );
		$y           = self::pdf_table_head( $pdf, $columns, $y );
		$line_height = 4.0;

		foreach ( $data['rows'] as $row ) {
			$pdf->SetFont( 'Helvetica', '', 7.2 );
			$values = array( $row[0], $row[1], $row[2], $row[3], $row[4], $row[5], $row[6], $row[10], $row[7] );

			$cell_lines = array();
			$max_lines  = 1;

			foreach ( $columns as $index => $column ) {
				$cell_lines[ $index ] = self::pdf_wrap( $pdf, $values[ $index ], $column[1] - 5 );
				$max_lines            = max( $max_lines, count( $cell_lines[ $index ] ) );
			}

			$row_height = ( $max_lines * $line_height ) + 2.0;

			if ( $y + $row_height > 194 ) {
				self::pdf_foot( $pdf, $page );
				$pdf->AddPage();
				$page++;
				$y = self::pdf_continued_head( $pdf );
				$y = self::pdf_table_head( $pdf, $columns, $y );
			}

			$x = 10;

			$pdf->SetFont( 'Helvetica', '', 7.2 );
			$pdf->SetTextColor( 29, 35, 39 );
			$pdf->SetDrawColor( 221, 227, 234 );

			foreach ( $columns as $index => $column ) {
				$pdf->SetXY( $x, $y );
				$pdf->Cell( $column[1], $row_height, '', 1, 0, 'L', false );
				$pdf->SetXY( $x + 1.5, $y + 1 );
				$pdf->MultiCell( $column[1] - 3, $line_height, implode( "\n", $cell_lines[ $index ] ), 0, 'L', false );
				$x += $column[1];
			}

			$y += $row_height;
		}

		self::pdf_foot( $pdf, $page );

		$output = $pdf->Output( 'S' );

		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );
		header( 'Content-Length: ' . strlen( $output ) );
		echo $output; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/**
	 * Branded first-page header for the PDF export.
	 *
	 * @param FPDF   $pdf   PDF instance.
	 * @param int    $total Number of companies.
	 * @param string $note  Filter summary.
	 * @return int Y position where the table starts.
	 */
	private static function pdf_head( $pdf, $total, $note ) {
		$logo = MMS_MEMBERSHIP_DIR . 'assets/images/macm-logo.png';

		if ( file_exists( $logo ) ) {
			$pdf->Image( $logo, 10, 8, 46 );
		}

		$pdf->SetTextColor( 90, 96, 110 );
		$pdf->SetFont( 'Helvetica', '', 8 );
		$pdf->SetXY( 150, 9 );
		$pdf->Cell( 137, 4.4, self::pdf_text( MMS_Billing::ORG_NAME, 137 ), 0, 2, 'R' );
		$pdf->Cell( 137, 4.4, 'No. Pendaftaran: ' . MMS_Billing::ORG_REG, 0, 2, 'R' );
		$pdf->Cell( 137, 4.4, self::pdf_text( MMS_Billing::ORG_ADDRESS, 137 ), 0, 2, 'R' );
		$pdf->Cell( 137, 4.4, 'Tel: ' . MMS_Billing::ORG_PHONE, 0, 2, 'R' );

		$pdf->SetTextColor( 15, 76, 92 );
		$pdf->SetFont( 'Helvetica', 'B', 16 );
		$pdf->SetXY( 10, 30 );
		$pdf->Cell( 150, 9, self::pdf_text( __( 'Company list', 'mms-membership' ), 150 ), 0, 0, 'L' );

		$pdf->SetTextColor( 90, 96, 110 );
		$pdf->SetFont( 'Helvetica', '', 8 );
		$pdf->SetXY( 10, 39 );
		$pdf->Cell(
			277,
			5,
			self::pdf_text(
				sprintf(
					/* translators: 1: generation date and time, 2: number of companies */
					__( 'Generated %1$s · %2$d companies', 'mms-membership' ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ),
					$total
				) . ' · ' . $note,
				277
			),
			0,
			0,
			'L'
		);

		return 48;
	}

	/**
	 * Compact header repeated on later PDF pages.
	 *
	 * @param FPDF $pdf PDF instance.
	 * @return int Y position where the table starts.
	 */
	private static function pdf_continued_head( $pdf ) {
		$pdf->SetTextColor( 15, 76, 92 );
		$pdf->SetFont( 'Helvetica', 'B', 10 );
		$pdf->SetXY( 10, 9 );
		$pdf->Cell( 200, 6, self::pdf_text( __( 'Company list (continued)', 'mms-membership' ), 200 ), 0, 0, 'L' );

		return 18;
	}

	/**
	 * Draw the PDF table header row.
	 *
	 * @param FPDF $pdf     PDF instance.
	 * @param array $columns Column label and width pairs.
	 * @param int   $y      Y position.
	 * @return int Y position below the header row.
	 */
	private static function pdf_table_head( $pdf, $columns, $y ) {
		$pdf->SetFillColor( 15, 76, 92 );
		$pdf->SetTextColor( 255, 255, 255 );
		$pdf->SetFont( 'Helvetica', 'B', 7.4 );
		$pdf->SetDrawColor( 221, 227, 234 );

		$x = 10;

		foreach ( $columns as $column ) {
			$pdf->SetXY( $x, $y );
			$pdf->Cell( $column[1], 7, ' ' . self::pdf_text( $column[0], $column[1] - 4 ), 1, 0, 'L', true );
			$x += $column[1];
		}

		return $y + 7;
	}

	/**
	 * Footer line with page number.
	 *
	 * @param FPDF $pdf  PDF instance.
	 * @param int  $page Page number.
	 * @return void
	 */
	private static function pdf_foot( $pdf, $page ) {
		$pdf->SetDrawColor( 221, 227, 234 );
		$pdf->Line( 10, 199, 287, 199 );
		$pdf->SetTextColor( 120, 126, 136 );
		$pdf->SetFont( 'Helvetica', '', 7.4 );
		$pdf->SetXY( 10, 200 );
		$pdf->Cell( 150, 5, self::pdf_text( 'MACM Membership · macm.my', 150 ), 0, 0, 'L' );
		$pdf->SetXY( 187, 200 );
		$pdf->Cell( 100, 5, self::pdf_text( sprintf( /* translators: %d: page number */ __( 'Page %d', 'mms-membership' ), $page ), 100 ), 0, 0, 'R' );
	}

	/**
	 * Short filter summary for the PDF subtitle.
	 *
	 * @param array $filters Filters from current_filters().
	 * @return string
	 */
	private static function pdf_filters_note( $filters ) {
		$parts = array();

		if ( '' !== $filters['status'] && MMS_Status::is_valid( $filters['status'] ) ) {
			$parts[] = __( 'Status', 'mms-membership' ) . ': ' . MMS_Status::label( $filters['status'] );
		}

		if ( '' !== $filters['membership_type'] ) {
			$type    = MMS_Membership_Types::get_type( $filters['membership_type'] );
			$parts[] = __( 'Type', 'mms-membership' ) . ': ' . ( $type ? $type['label'] : $filters['membership_type'] );
		}

		if ( '' !== $filters['search'] ) {
			$parts[] = __( 'Search', 'mms-membership' ) . ': "' . $filters['search'] . '"';
		}

		$parts[] = 'newest' === $filters['order'] ? __( 'Newest first', 'mms-membership' ) : __( 'Oldest first', 'mms-membership' );

		return implode( ' · ', $parts );
	}

	/**
	 * Trim text to fit a cell and convert it to the PDF core-font encoding.
	 *
	 * @param string $value Text.
	 * @param float  $width Cell width in mm.
	 * @return string
	 */
	private static function pdf_text( $value, $width ) {
		$value = trim( preg_replace( '/\s+/u', ' ', (string) $value ) );
		$max   = max( 4, (int) floor( $width / 1.45 ) );

		if ( self::text_length( $value ) > $max ) {
			$value = ( function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max - 3 ) : substr( $value, 0, $max - 3 ) ) . '...';
		}

		$converted = iconv( 'UTF-8', 'Windows-1252//TRANSLIT', $value );

		return false === $converted ? $value : $converted;
	}

	/**
	 * Wrap text to the available cell width using the current PDF font.
	 *
	 * @param FPDF   $pdf   PDF instance.
	 * @param string $value Text.
	 * @param float  $width Usable cell width in mm.
	 * @return array<int,string>
	 */
	private static function pdf_wrap( $pdf, $value, $width ) {
		$value = trim( preg_replace( '/\s+/u', ' ', (string) $value ) );

		if ( '' === $value ) {
			return array( '' );
		}

		$converted = iconv( 'UTF-8', 'Windows-1252//TRANSLIT', $value );
		$text      = false === $converted ? $value : $converted;
		$max       = max( 4, $width );
		$lines     = array();
		$line      = '';

		foreach ( explode( ' ', $text ) as $word ) {
			if ( '' === $word ) {
				continue;
			}

			if ( '' === $line ) {
				$line = $word;
			} elseif ( $pdf->GetStringWidth( $line . ' ' . $word ) <= $max ) {
				$line .= ' ' . $word;
			} else {
				$lines[] = $line;
				$line    = $word;
			}
		}

		if ( '' !== $line ) {
			$lines[] = $line;
		}

		$wrapped = array();

		foreach ( $lines as $part ) {
			while ( '' !== $part && $pdf->GetStringWidth( $part ) > $max ) {
				$take = strlen( $part );
				while ( $take > 1 && $pdf->GetStringWidth( substr( $part, 0, $take ) ) > $max ) {
					$take--;
				}
				$wrapped[] = substr( $part, 0, $take );
				$part      = substr( $part, $take );
			}

			$wrapped[] = $part;
		}

		return $wrapped ? $wrapped : array( '' );
	}

	/**
	 * Character count with an mbstring fallback.
	 *
	 * @param string $value Text.
	 * @return int
	 */
	private static function text_length( $value ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $value ) : strlen( (string) $value );
	}

	/**
	 * Applications list screen.
	 *
	 * @return void
	 */
	private static function render_list() {
		$filters  = self::current_filters();
		$result   = self::fetch( $filters );
		$types    = MMS_Membership_Types::get_types();
		$statuses = MMS_Status::all();
		$pages    = max( 1, (int) ceil( $result['total'] / self::PER_PAGE ) );

		$message      = isset( $_GET['mms_msg'] ) ? sanitize_key( wp_unslash( $_GET['mms_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$bulk_done    = isset( $_GET['mms_bulk'] ) ? absint( $_GET['mms_bulk'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$bulk_skipped = isset( $_GET['mms_skipped'] ) ? absint( $_GET['mms_skipped'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$bulk_blocked = isset( $_GET['mms_blocked'] ) ? absint( $_GET['mms_blocked'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		?>
		<div class="wrap mms-wrap mms-admin-ui">
			<div class="mms-hero mms-hero-compact">
				<div>
					<p class="mms-hero-eyebrow"><?php esc_html_e( 'MACM Membership', 'mms-membership' ); ?></p>
					<h1><?php esc_html_e( 'Company List', 'mms-membership' ); ?></h1>
					<p class="mms-hero-sub"><?php esc_html_e( 'Every company registration, its documents and review status.', 'mms-membership' ); ?></p>
				</div>
				<div class="mms-hero-actions">
					<a class="mms-btn mms-btn-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . MMS_Admin_Company::PAGE ) ); ?>"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span><?php esc_html_e( 'Add company', 'mms-membership' ); ?></a>
					<a class="mms-btn mms-btn-ghost" href="<?php echo esc_url( admin_url( 'admin.php?page=mms-membership' ) ); ?>"><span class="dashicons dashicons-dashboard" aria-hidden="true"></span><?php esc_html_e( 'Dashboard', 'mms-membership' ); ?></a>
				</div>
			</div>

			<?php if ( 'bulk_none' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'Select at least one application and a bulk action before applying.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'bulk_done' === $message ) : ?>
				<div class="notice <?php echo $bulk_done > 0 ? 'notice-success' : 'notice-warning'; ?> is-dismissible">
					<p>
						<?php
						printf(
							/* translators: %d: number of updated applications */
							esc_html( _n( '%d application updated.', '%d applications updated.', $bulk_done, 'mms-membership' ) ),
							(int) $bulk_done
						);
						if ( $bulk_skipped > 0 ) {
							printf(
								/* translators: %d: number of skipped applications */
								esc_html( ' ' . _n( '%d skipped — not waiting for review.', '%d skipped — not waiting for review.', $bulk_skipped, 'mms-membership' ) ),
								(int) $bulk_skipped
							);
						}
						if ( $bulk_blocked > 0 ) {
							printf(
								/* translators: %d: number of applications blocked by insufficient documents */
								esc_html( ' ' . _n( '%d not approved — a document is marked Insufficient.', '%d not approved — documents are marked Insufficient.', $bulk_blocked, 'mms-membership' ) ),
								(int) $bulk_blocked
							);
						}
						?>
					</p>
				</div>
			<?php elseif ( 'deleted' === $message ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Draft application deleted.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'delete_blocked' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'This company cannot be deleted. Only drafts or expired companies without payments or a member account can be deleted.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'delete_missing' === $message ) : ?>
				<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'The application no longer exists.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'archived' === $message ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Company archived. It is hidden from the directory, member portal and renewals.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'restored' === $message ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Company restored from the archive.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'archive_blocked' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'This company cannot be archived. Only expired companies without a pending bill can be archived.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'archive_missing' === $message || 'restore_missing' === $message ) : ?>
				<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'The application no longer exists.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'restore_invalid' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'This company is not archived.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'upgrade_created' === $message ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'New application created for the membership type change. Record the payment to activate the new term.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'upgrade_blocked' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The membership type cannot be changed while a bill is pending, or the company is not active or expired.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'upgrade_invalid' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'Choose a valid, different membership type.', 'mms-membership' ); ?></p></div>
			<?php endif; ?>

			<div class="mms-toolbar">
			<form method="get" class="mms-filters">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>" />

				<label for="mms-filter-status" class="screen-reader-text"><?php esc_html_e( 'Status', 'mms-membership' ); ?></label>
				<select name="status" id="mms-filter-status">
					<option value=""><?php esc_html_e( 'All statuses', 'mms-membership' ); ?></option>
					<?php foreach ( $statuses as $slug => $label ) : ?>
						<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $filters['status'], $slug ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
					<option value="archived" <?php selected( $filters['status'], 'archived' ); ?>><?php esc_html_e( 'Archived', 'mms-membership' ); ?></option>
				</select>

				<label for="mms-filter-type" class="screen-reader-text"><?php esc_html_e( 'Membership type', 'mms-membership' ); ?></label>
				<select name="membership_type" id="mms-filter-type">
					<option value=""><?php esc_html_e( 'All membership types', 'mms-membership' ); ?></option>
					<?php foreach ( $types as $slug => $type ) : ?>
						<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $filters['membership_type'], $slug ); ?>><?php echo esc_html( $type['label'] ); ?></option>
					<?php endforeach; ?>
				</select>

				<label for="mms-filter-search" class="screen-reader-text"><?php esc_html_e( 'Search applications', 'mms-membership' ); ?></label>
				<input type="search" id="mms-filter-search" name="s" value="<?php echo esc_attr( $filters['search'] ); ?>" placeholder="<?php esc_attr_e( 'Reference, company, SSM no. or email', 'mms-membership' ); ?>" />

				<label for="mms-filter-order" class="screen-reader-text"><?php esc_html_e( 'Sort by date', 'mms-membership' ); ?></label>
				<select name="order" id="mms-filter-order">
					<option value="newest" <?php selected( $filters['order'], 'newest' ); ?>><?php esc_html_e( 'Newest first', 'mms-membership' ); ?></option>
					<option value="oldest" <?php selected( $filters['order'], 'oldest' ); ?>><?php esc_html_e( 'Oldest first', 'mms-membership' ); ?></option>
				</select>

				<?php submit_button( __( 'Filter', 'mms-membership' ), 'secondary', '', false ); ?>

				<?php if ( '' !== $filters['status'] || '' !== $filters['membership_type'] || '' !== $filters['search'] || 'newest' !== $filters['order'] ) : ?>
					<a class="mms-filters-reset" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ); ?>"><?php esc_html_e( 'Reset', 'mms-membership' ); ?></a>
				<?php endif; ?>
			</form>

				<div class="mms-toolbar-meta">
					<p class="mms-toolbar-count">
						<?php
						printf(
							/* translators: %d: number of companies */
							esc_html( _n( '%d company found.', '%d companies found.', $result['total'], 'mms-membership' ) ),
							(int) $result['total']
						);
						?>
					</p>

					<div class="mms-export">
						<span class="mms-export-label"><?php esc_html_e( 'Export', 'mms-membership' ); ?></span>
						<a class="mms-export-link" href="<?php echo esc_url( self::export_url( 'pdf', $filters ) ); ?>">PDF</a>
						<a class="mms-export-link" href="<?php echo esc_url( self::export_url( 'xlsx', $filters ) ); ?>">XLSX</a>
						<a class="mms-export-link" href="<?php echo esc_url( self::export_url( 'csv', $filters ) ); ?>">CSV</a>
					</div>
				</div>
			</div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mms-bulk-form">
				<input type="hidden" name="action" value="mms_bulk_action" />
				<?php wp_nonce_field( self::NONCE_BULK ); ?>

			<div class="mms-table-card">
				<div class="mms-bulk-bar">
					<label for="mms-bulk-action" class="screen-reader-text"><?php esc_html_e( 'Bulk action', 'mms-membership' ); ?></label>
					<select name="bulk_action" id="mms-bulk-action">
						<option value=""><?php esc_html_e( 'Bulk actions', 'mms-membership' ); ?></option>
						<option value="under_review"><?php esc_html_e( 'Mark as under review', 'mms-membership' ); ?></option>
						<option value="approved_unpaid"><?php esc_html_e( 'Approve — payment pending', 'mms-membership' ); ?></option>
					</select>
					<button type="submit" class="button mms-bulk-apply" disabled><?php esc_html_e( 'Apply', 'mms-membership' ); ?></button>
					<span class="mms-bulk-count">0 selected</span>
					<span class="mms-bulk-hint"><?php esc_html_e( 'Approval is skipped when a document is marked Insufficient.', 'mms-membership' ); ?></span>
				</div>
			<table class="widefat striped mms-table mms-applications-table">
				<thead>
					<tr>
						<th class="mms-col-check"><input type="checkbox" id="mms-check-all" aria-label="<?php esc_attr_e( 'Select all applications', 'mms-membership' ); ?>" /></th>
						<th><?php esc_html_e( 'Reference', 'mms-membership' ); ?></th>
						<th><?php esc_html_e( 'Company', 'mms-membership' ); ?></th>
						<th><?php esc_html_e( 'Type', 'mms-membership' ); ?></th>
						<th><?php esc_html_e( 'Status', 'mms-membership' ); ?></th>
						<th><?php esc_html_e( 'Documents', 'mms-membership' ); ?></th>
						<th><?php esc_html_e( 'Submitted', 'mms-membership' ); ?></th>
						<th class="mms-col-act"></th>
					</tr>
				</thead>
				<tbody>
				<?php if ( empty( $result['rows'] ) ) : ?>
					<tr>
						<td colspan="8" class="mms-table-empty"><?php esc_html_e( 'No applications match these filters.', 'mms-membership' ); ?></td>
					</tr>
				<?php else : ?>
					<?php foreach ( $result['rows'] as $row ) : ?>
						<?php
						$detail_url = add_query_arg(
							array(
								'page'        => self::PAGE,
								'application' => (int) $row->id,
							),
							admin_url( 'admin.php' )
						);
						$type_label = isset( $types[ $row->membership_type ] ) ? $types[ $row->membership_type ]['label'] : $row->membership_type;
						$doc_total  = (int) $row->doc_total;
						$doc_done   = (int) $row->doc_reviewed;
						$is_archived = ! empty( $row->archived_at ) && '0000-00-00 00:00:00' !== $row->archived_at;
						$can_delete_row = in_array( $row->status, array( MMS_Status::DRAFT, MMS_Status::EXPIRED ), true ) && empty( $row->member_user_id ) && 0 === (int) $row->pay_count;
						$can_archive_row = MMS_Status::EXPIRED === $row->status && ! $is_archived && 0 === (int) $row->open_bill_count;
						?>
						<tr>
							<td class="mms-col-check"><input type="checkbox" class="mms-check-row" name="application_ids[]" value="<?php echo (int) $row->id; ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: application reference */ __( 'Select application %s', 'mms-membership' ), '' !== (string) $row->reference ? $row->reference : '#' . (int) $row->id ) ); ?>" /></td>
							<td><strong><a href="<?php echo esc_url( $detail_url ); ?>"><?php echo esc_html( '' !== (string) $row->reference ? $row->reference : '#' . (int) $row->id ); ?></a></strong></td>
							<td>
								<?php if ( $row->company_name ) : ?>
									<a href="<?php echo esc_url( $detail_url ); ?>"><strong><?php echo esc_html( $row->company_name ); ?></strong></a>
								<?php else : ?>
									—
								<?php endif; ?>
								<?php if ( ! empty( $row->company_reg_no ) ) : ?>
									<br /><span class="mms-muted"><?php echo esc_html( $row->company_reg_no ); ?></span>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( $type_label ); ?></td>
							<td>
								<span class="mms-pill mms-status mms-status-<?php echo esc_attr( $row->status ); ?>"><?php echo esc_html( MMS_Status::label( $row->status ) ); ?></span>
								<?php if ( $is_archived ) : ?>
									<span class="mms-pill mms-status mms-status-archived"><?php esc_html_e( 'Archived', 'mms-membership' ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<?php
								printf(
									/* translators: 1: reviewed documents, 2: total documents */
									esc_html__( '%1$d / %2$d reviewed', 'mms-membership' ),
									(int) $doc_done,
									(int) $doc_total
								);
								?>
							</td>
							<td><?php echo esc_html( $row->submitted_at ? mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $row->submitted_at ) : '—' ); ?></td>
							<td>
								<div class="mms-row-actions">
									<a class="button button-small" href="<?php echo esc_url( $detail_url ); ?>"><?php esc_html_e( 'Review', 'mms-membership' ); ?></a>
									<?php if ( ! empty( $row->membership_no ) && in_array( $row->status, array( MMS_Status::ACTIVE, MMS_Status::EXPIRED ), true ) ) : ?>
										<a class="button button-small" href="<?php echo esc_url( self::certificate_url( (int) $row->id ) ); ?>"><?php esc_html_e( 'Certificate', 'mms-membership' ); ?></a>
									<?php endif; ?>
									<?php if ( $can_archive_row ) : ?>
										<button type="submit" form="mms-list-archive" name="application_id" value="<?php echo (int) $row->id; ?>" class="button button-small" onclick="return confirm('<?php echo esc_js( __( 'Archive this expired company? It will be hidden from the directory, portal and renewals, but its records are kept.', 'mms-membership' ) ); ?>');"><?php esc_html_e( 'Archive', 'mms-membership' ); ?></button>
									<?php elseif ( $is_archived ) : ?>
										<button type="submit" form="mms-list-restore" name="application_id" value="<?php echo (int) $row->id; ?>" class="button button-small"><?php esc_html_e( 'Restore', 'mms-membership' ); ?></button>
									<?php endif; ?>
									<?php if ( $can_delete_row ) : ?>
										<button type="submit" form="mms-list-delete" name="application_id" value="<?php echo (int) $row->id; ?>" class="button button-small mms-row-delete" onclick="return confirm('<?php echo esc_js( __( 'Delete this company permanently?', 'mms-membership' ) ); ?>');"><?php esc_html_e( 'Delete', 'mms-membership' ); ?></button>
									<?php endif; ?>
								</div>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
				</tbody>
			</table>

			<?php if ( $pages > 1 ) : ?>
				<div class="tablenav"><div class="tablenav-pages">
					<?php
					echo wp_kses_post(
						paginate_links(
							array(
								'base'      => add_query_arg(
									array(
										'page'            => self::PAGE,
										'status'          => $filters['status'],
										'membership_type' => $filters['membership_type'],
										's'               => $filters['search'],
										'order'           => $filters['order'],
										'paged'           => '%#%',
									),
									admin_url( 'admin.php' )
								),
								'format'    => '',
								'current'   => $filters['paged'],
								'total'     => $pages,
								'prev_text' => '&laquo;',
								'next_text' => '&raquo;',
							)
						)
					);
					?>
				</div></div>
			<?php endif; ?>
			</div>
			</form>

			<form id="mms-list-delete" class="mms-inline-delete-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="mms_delete_application" />
				<?php wp_nonce_field( self::NONCE_DELETE ); ?>
			</form>

			<form id="mms-list-archive" class="mms-inline-delete-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="mms_archive_application" />
				<input type="hidden" name="from" value="list" />
				<?php wp_nonce_field( self::NONCE_ARCHIVE ); ?>
			</form>

			<form id="mms-list-restore" class="mms-inline-delete-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="mms_restore_application" />
				<input type="hidden" name="from" value="list" />
				<?php wp_nonce_field( self::NONCE_RESTORE ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Application detail screen.
	 *
	 * @param int $id Application ID.
	 * @return void
	 */
	private static function render_detail( $id ) {
		global $wpdb;

		$application = MMS_Applications::get( $id );

		if ( ! $application ) {
			?>
			<div class="wrap mms-wrap mms-admin-ui">
				<h1><?php esc_html_e( 'Application not found', 'mms-membership' ); ?></h1>
				<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ); ?>"><?php esc_html_e( '&larr; Back to Company List', 'mms-membership' ); ?></a></p>
			</div>
			<?php
			return;
		}

		$meta      = MMS_Applications::get_meta( $id );
		$documents = MMS_Applications::get_documents( $id );

		$logs = $wpdb->get_results( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare( 'SELECT * FROM ' . MMS_DB::table( MMS_DB::ACTIVITY_LOG ) . ' WHERE application_id = %d ORDER BY id DESC LIMIT 50', $id ),
			ARRAY_A
		);

		$type        = MMS_Membership_Types::get_type( $application['membership_type'] );
		$type_label  = $type ? $type['label'] : $application['membership_type'];
		$doc_labels  = MMS_Membership_Types::get_document_types();
		$doc_status  = MMS_Status::document_statuses();
		$message     = isset( $_GET['mms_msg'] ) ? sanitize_key( wp_unslash( $_GET['mms_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$back_url    = admin_url( 'admin.php?page=' . self::PAGE );
		$certificate_url = ( ! empty( $application['membership_no'] ) && in_array( $application['status'], array( MMS_Status::ACTIVE, MMS_Status::EXPIRED ), true ) )
			? self::certificate_url( (int) $application['id'] )
			: '';

		$pay_kind = MMS_Payments::kind_for( $application );
		$payments = MMS_Payments::for_application( $id );

		$is_archived = MMS_Applications::is_archived( $application );
		$can_archive = MMS_Applications::can_archive( $application );
		$can_upgrade = MMS_Applications::can_upgrade( $application );
		$types       = MMS_Membership_Types::get_types();
		$previous_application = ! empty( $application['previous_application_id'] )
			? MMS_Applications::get( (int) $application['previous_application_id'] )
			: null;
		$next_application = $wpdb->get_row( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare(
				'SELECT id, reference, status FROM ' . MMS_DB::table( MMS_DB::APPLICATION ) . ' WHERE previous_application_id = %d ORDER BY id DESC LIMIT 1',
				$id
			)
		);

		$member_user     = ! empty( $application['member_user_id'] )
			? get_userdata( (int) $application['member_user_id'] )
			: false;
		$member_is_admin = $member_user && user_can( $member_user, 'mms_review_application' );
		$member_password = MMS_Members::generate_password();
		$member_pic_email = isset( $meta['pic_email'] ) ? sanitize_email( $meta['pic_email'] ) : '';
		$member_login     = MMS_Members::suggest_login( $member_pic_email );
		$account_companies = array();

		if ( $member_user ) {
			foreach ( MMS_Members::applications_for_user( $member_user->ID ) as $account_company ) {
				$company_meta = MMS_Applications::get_meta( (int) $account_company['id'] );
				$company_name = isset( $company_meta['company_name'] ) ? trim( (string) $company_meta['company_name'] ) : '';
				$account_companies[] = array(
					'id'     => (int) $account_company['id'],
					'label'  => '' !== $company_name
						? $company_name
						: ( '' !== (string) $account_company['reference'] ? $account_company['reference'] : '#' . (int) $account_company['id'] ),
					'status' => $account_company['status'],
				);
			}
		}

		if ( MMS_Status::APPROVED_UNPAID === $application['status'] && '' !== $pay_kind && ! MMS_Payments::pending_invoice( $id, $pay_kind ) ) {
			MMS_Payments::ensure_invoice( $application, $meta, $type, $pay_kind );
			$payments = MMS_Payments::for_application( $id );
		}

		$open_invoice = '' !== $pay_kind ? MMS_Payments::pending_invoice( $id, $pay_kind ) : null;
		$manual_open  = '' !== $pay_kind;
		$manual_amount = $open_invoice ? (float) $open_invoice['amount'] : ( $type ? (float) $type['fee'] : 0.0 );
		$channels      = self::manual_channels();
		$pay_labels    = MMS_Payments::statuses();

		?>
		<div class="wrap mms-wrap mms-admin-ui">
			<div class="mms-hero mms-hero-compact">
				<div>
					<p class="mms-hero-eyebrow"><?php esc_html_e( 'Application review', 'mms-membership' ); ?></p>
					<h1>
						<?php
						printf(
							/* translators: %s: reference number */
							esc_html__( 'Application %s', 'mms-membership' ),
							esc_html( '' !== (string) $application['reference'] ? $application['reference'] : '#' . (int) $application['id'] )
						);
						?>
					</h1>
					<p class="mms-hero-sub">
						<?php echo esc_html( $type_label ); ?>
						<?php if ( $type ) : ?>
							· <?php echo esc_html( number_format_i18n( (float) $type['fee'], 2 ) . ' ' . $type['currency'] ); ?>
							· <?php echo esc_html( (int) $type['duration_months'] . ' ' . __( 'months', 'mms-membership' ) ); ?>
						<?php endif; ?>
					</p>
					<p class="mms-hero-sub">
						<span class="mms-pill mms-status mms-status-<?php echo esc_attr( $application['status'] ); ?>"><?php echo esc_html( MMS_Status::label( $application['status'] ) ); ?></span>
						<?php if ( $is_archived ) : ?>
							<span class="mms-pill mms-status mms-status-archived"><?php esc_html_e( 'Archived', 'mms-membership' ); ?></span>
						<?php endif; ?>
						<?php if ( $previous_application ) : ?>
							· <?php esc_html_e( 'Previous:', 'mms-membership' ); ?>
							<a href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE, 'application' => (int) $previous_application['id'] ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html( '' !== (string) $previous_application['reference'] ? $previous_application['reference'] : '#' . (int) $previous_application['id'] ); ?></a>
						<?php endif; ?>
						<?php if ( $next_application ) : ?>
							· <?php esc_html_e( 'Replaced by:', 'mms-membership' ); ?>
							<a href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE, 'application' => (int) $next_application->id ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html( '' !== (string) $next_application->reference ? $next_application->reference : '#' . (int) $next_application->id ); ?></a>
						<?php endif; ?>
					</p>
				</div>
				<div class="mms-hero-actions">
					<?php if ( '' !== $certificate_url ) : ?>
						<a class="mms-btn mms-btn-primary" href="<?php echo esc_url( $certificate_url ); ?>"><span class="dashicons dashicons-media-document" aria-hidden="true"></span><?php esc_html_e( 'Download certificate', 'mms-membership' ); ?></a>
					<?php endif; ?>
					<?php if ( $member_user && current_user_can( MMS_Admin_Members::CAPABILITY ) ) : ?>
						<a class="mms-btn mms-btn-ghost" href="<?php echo esc_url( admin_url( 'admin.php?page=' . MMS_Admin_Members::PAGE . '&user=' . $member_user->ID . '&application=' . $id ) ); ?>"><span class="dashicons dashicons-edit" aria-hidden="true"></span><?php esc_html_e( 'Edit member details', 'mms-membership' ); ?></a>
					<?php endif; ?>
					<a class="mms-btn mms-btn-ghost" href="<?php echo esc_url( $back_url ); ?>"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span><?php esc_html_e( 'All companies', 'mms-membership' ); ?></a>
				</div>
			</div>

			<?php if ( 'company_created' === $message ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Company added. Review the details below.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'doc_saved' === $message ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Document review saved.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'decision_saved' === $message ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Decision saved and the applicant has been notified.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'decision_docs' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'This application cannot be approved while a document is marked Insufficient. Mark the documents Sufficient first, or request more information.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'decision_note' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'A note to the applicant is required when requesting information or rejecting an application.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'decision_status' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'This application is no longer waiting for a review decision.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'manual_payment_saved' === $message ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Payment recorded. The invoice is paid and the receipt is now available.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'payment_paid' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'This invoice has already been paid.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'payment_not_open' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'This membership is not currently awaiting a payment.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'payment_missing' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The invoice could not be found or created.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'payment_invalid' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'Check the payment amount and date, then try again.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'password_reset_queued' === $message ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'A one-time password reset email was queued for the registered account email.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'password_reset_throttled' === $message ) : ?>
				<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'Please wait one minute before requesting another password reset email.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'password_reset_already_queued' === $message ) : ?>
				<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'A password reset email is already active for this account.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'password_reset_cooldown' === $message ) : ?>
				<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'A reset email was sent recently. Please wait five minutes before sending another.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'password_reset_invalid_email' === $message || 'password_reset_failed' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The reset email could not be queued. Check the registered account email and mail configuration.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'member_password_no_account' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'No member account is linked to this company, so the password could not be changed.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'member_password_admin' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The linked account has administrator access. Change its password from the Users screen instead.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'member_account_created' === $message ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Member account created and the login details were emailed to the member.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'member_account_email_failed' === $message ) : ?>
				<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'The member account was created, but the login email could not be sent. Share the username and password with the member through a secure channel.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'member_account_failed' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The member account could not be created. The Person In Charge email may already belong to another user, or the username is already taken.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'member_account_username_taken' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'That username is already taken. Choose another username and submit again.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'member_account_invalid' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'Enter a valid account email address to create the member account.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'member_account_exists' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'This company already has a linked member account. Manage it from Member Accounts or use the reset link action below.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'member_account_updated' === $message ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Member account details saved.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'member_account_email_taken' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'That email address is already used by another account. Choose a different email.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'member_account_username_invalid' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'Enter a valid username using letters, numbers, spaces, underscores and hyphens only.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'member_account_update_failed' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The member account details could not be saved. Check the username and email address, then try again.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'member_account_admin' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The linked account has administrator access. Edit it from the Users screen instead.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'member_account_linked' === $message ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'This company is now linked to the existing member account.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'member_account_unlinked' === $message ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'This company was unlinked from the member account. The account and its other companies were not changed.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'member_link_not_found' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'No account matches that email, username or user ID. Check the spelling and try again.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'member_link_admin' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'Administrator accounts cannot be linked to a company.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'member_link_same' === $message ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'This company is already linked to that account.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'member_link_replace' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'This company is linked to a different account. Unlink it first, then attach the correct account.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'member_link_none' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'This company is not linked to any member account, so there is nothing to unlink.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'member_unlink_admin' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'Administrator accounts cannot be unlinked from this screen.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'delete_blocked' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'This company cannot be deleted. Only drafts or expired companies without payments or a member account can be deleted.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'delete_missing' === $message ) : ?>
				<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'The application no longer exists.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'archived' === $message ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Company archived. It is hidden from the directory, member portal and renewals.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'restored' === $message ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Company restored from the archive.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'archive_blocked' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'This company cannot be archived. Only expired companies without a pending bill can be archived.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'archive_missing' === $message || 'restore_missing' === $message ) : ?>
				<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'The application no longer exists.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'restore_invalid' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'This company is not archived.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'upgrade_created' === $message ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'New application created for the membership type change. Record the payment to activate the new term.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'upgrade_blocked' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The membership type cannot be changed while a bill is pending, or the company is not active or expired.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'upgrade_invalid' === $message ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'Choose a valid, different membership type.', 'mms-membership' ); ?></p></div>
			<?php endif; ?>

			<div class="mms-detail-summary">
				<span class="mms-pill mms-status mms-status-<?php echo esc_attr( $application['status'] ); ?>"><?php echo esc_html( MMS_Status::label( $application['status'] ) ); ?></span>
				<span class="mms-detail-meta">
					<strong><?php echo esc_html( ! empty( $meta['company_name'] ) ? $meta['company_name'] : $type_label ); ?></strong>
				</span>
				<span class="mms-detail-meta">
					<?php
					printf(
						/* translators: %s: date and time */
						esc_html__( 'Submitted %s', 'mms-membership' ),
						esc_html( $application['submitted_at'] ? mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $application['submitted_at'] ) : '—' )
					);
					?>
				</span>
				<?php if ( ! empty( $application['certificate_no'] ) ) : ?>
					<span class="mms-detail-meta">
						<?php
						printf(
							/* translators: %s: certificate number */
							esc_html__( 'Certificate %s', 'mms-membership' ),
							esc_html( $application['certificate_no'] )
						);
						?>
					</span>
				<?php endif; ?>
			</div>

			<div class="mms-detail-grid">
				<div class="mms-card">
					<h2><?php esc_html_e( 'Company details', 'mms-membership' ); ?></h2>
					<table class="mms-kv">
						<tbody>
							<?php
							$company_rows = array(
								__( 'Company name', 'mms-membership' )      => 'company_name',
								__( 'SSM / ROS number', 'mms-membership' )  => 'company_reg_no',
								__( 'State', 'mms-membership' )             => 'company_state',
								__( 'Address', 'mms-membership' )           => 'company_address',
								__( 'Phone', 'mms-membership' )             => 'company_phone',
								__( 'Email', 'mms-membership' )             => 'company_email',
								__( 'Website', 'mms-membership' )           => 'company_website',
							);
							foreach ( $company_rows as $label => $key ) :
								$value = isset( $meta[ $key ] ) ? $meta[ $key ] : '';
								?>
								<tr>
									<th><?php echo esc_html( $label ); ?></th>
									<td>
										<?php
										if ( '' === trim( (string) $value ) ) {
											echo '—';
										} elseif ( 'company_email' === $key ) {
											echo '<a href="mailto:' . esc_attr( $value ) . '">' . esc_html( $value ) . '</a>';
										} elseif ( 'company_website' === $key ) {
											echo '<a href="' . esc_url( $value ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $value ) . '</a>';
										} else {
											echo nl2br( esc_html( $value ) );
										}
										?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>

				<div class="mms-card">
					<h2><?php esc_html_e( 'Person In Charge', 'mms-membership' ); ?></h2>
					<table class="mms-kv">
						<tbody>
							<?php
							$pic_rows = array(
								__( 'Name', 'mms-membership' )     => 'pic_name',
								__( 'IC / passport', 'mms-membership' ) => 'pic_ic',
								__( 'Position', 'mms-membership' ) => 'pic_position',
								__( 'Email', 'mms-membership' )    => 'pic_email',
								__( 'Phone', 'mms-membership' )    => 'pic_phone',
							);
							foreach ( $pic_rows as $label => $key ) :
								$value = isset( $meta[ $key ] ) ? $meta[ $key ] : '';
								?>
								<tr>
									<th><?php echo esc_html( $label ); ?></th>
									<td>
										<?php
										if ( '' === trim( (string) $value ) ) {
											echo '—';
										} elseif ( 'pic_email' === $key ) {
											echo '<a href="mailto:' . esc_attr( $value ) . '">' . esc_html( $value ) . '</a>';
										} else {
											echo esc_html( $value );
										}
										?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			</div>

			<h2 class="mms-section-title"><?php esc_html_e( 'Member account', 'mms-membership' ); ?></h2>

			<div class="mms-card mms-member-account">
				<?php if ( ! $member_user ) : ?>
					<p class="mms-muted"><?php esc_html_e( 'No member account is linked to this company yet. Attach an existing login, or create a new account below.', 'mms-membership' ); ?></p>

					<form class="mms-member-password-form mms-member-attach-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="mms_admin_member_link" />
						<input type="hidden" name="application_id" value="<?php echo (int) $application['id']; ?>" />
						<?php wp_nonce_field( self::NONCE_LINK ); ?>

						<h3><?php esc_html_e( 'Attach to an existing account', 'mms-membership' ); ?></h3>
						<p><?php esc_html_e( 'Use this when the member already signs in for another company. The account keeps its username, email and password, and this company appears in their portal.', 'mms-membership' ); ?></p>

						<div class="mms-form-field">
							<label for="mms-member-attach-lookup"><?php esc_html_e( 'Account email, username or user ID', 'mms-membership' ); ?> <span class="mms-req">*</span></label>
							<input type="text" id="mms-member-attach-lookup" name="account_lookup" value="" autocomplete="off" spellcheck="false" maxlength="100" required />
							<span class="mms-form-hint"><?php esc_html_e( 'No new login details are sent when an account is attached.', 'mms-membership' ); ?></span>
						</div>

						<div class="mms-form-actions">
							<button type="submit" class="mms-btn mms-btn-primary"><?php esc_html_e( 'Link existing account', 'mms-membership' ); ?></button>
						</div>
					</form>

					<form class="mms-member-password-form mms-member-create-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="mms_admin_member_create" />
						<input type="hidden" name="application_id" value="<?php echo (int) $application['id']; ?>" />
						<?php wp_nonce_field( self::NONCE_ACCOUNT ); ?>

						<h3><?php esc_html_e( 'Create member account', 'mms-membership' ); ?></h3>
						<p class="mms-muted"><?php esc_html_e( 'Type the account email manually if the application has no Person In Charge email.', 'mms-membership' ); ?></p>

						<div class="mms-form-field">
							<label for="mms-member-email"><?php esc_html_e( 'Account email', 'mms-membership' ); ?> <span class="mms-req">*</span></label>
							<input type="email" id="mms-member-email" name="account_email" value="<?php echo esc_attr( $member_pic_email ); ?>" autocomplete="email" maxlength="100" required />
							<span class="mms-form-hint"><?php esc_html_e( 'The login details will be sent to this address.', 'mms-membership' ); ?></span>
						</div>

						<div class="mms-form-field">
							<label for="mms-member-username"><?php esc_html_e( 'Username', 'mms-membership' ); ?> <span class="mms-req">*</span></label>
							<input type="text" id="mms-member-username" name="user_login" value="<?php echo esc_attr( $member_login ); ?>" autocomplete="off" spellcheck="false" maxlength="60" required />
							<span class="mms-username-status" id="mms-member-username-status" aria-live="polite"><?php esc_html_e( 'Checking availability…', 'mms-membership' ); ?></span>
						</div>

						<div class="mms-form-field">
							<label for="mms-member-create-password"><?php esc_html_e( 'Password', 'mms-membership' ); ?> <span class="mms-req">*</span></label>
							<div class="mms-password-row">
								<input type="text" id="mms-member-create-password" name="new_password" value="<?php echo esc_attr( $member_password ); ?>" autocomplete="new-password" spellcheck="false" minlength="8" maxlength="200" required />
								<button type="button" class="mms-btn mms-btn-outline mms-generate-member-password"><?php esc_html_e( 'Generate', 'mms-membership' ); ?></button>
							</div>
							<span class="mms-form-hint"><?php esc_html_e( 'At least 8 characters. The member can change this password after signing in.', 'mms-membership' ); ?></span>
						</div>

						<div class="mms-form-actions">
							<button type="submit" class="mms-btn mms-btn-primary"><?php esc_html_e( 'Create account & email login details', 'mms-membership' ); ?></button>
						</div>
					</form>
				<?php else : ?>
					<?php if ( $member_is_admin ) : ?>
						<table class="mms-kv">
							<tbody>
								<tr>
									<th><?php esc_html_e( 'Username', 'mms-membership' ); ?></th>
									<td><strong><?php echo esc_html( $member_user->user_login ); ?></strong></td>
								</tr>
								<tr>
									<th><?php esc_html_e( 'Email', 'mms-membership' ); ?></th>
									<td><a href="mailto:<?php echo esc_attr( $member_user->user_email ); ?>"><?php echo esc_html( $member_user->user_email ); ?></a></td>
								</tr>
							</tbody>
						</table>
						<p class="mms-muted"><?php esc_html_e( 'This account has administrator access. Edit it from the Users screen instead.', 'mms-membership' ); ?></p>
					<?php else : ?>
						<form class="mms-member-password-form mms-member-edit-form" data-mms-user-id="<?php echo (int) $member_user->ID; ?>" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="mms_admin_member_update" />
							<input type="hidden" name="application_id" value="<?php echo (int) $application['id']; ?>" />
							<?php wp_nonce_field( self::NONCE_UPDATE ); ?>

							<h3><?php esc_html_e( 'Account details', 'mms-membership' ); ?></h3>
							<p class="mms-muted"><?php esc_html_e( 'Update the login username or email address. The password is not changed here.', 'mms-membership' ); ?></p>

							<div class="mms-form-field">
								<label for="mms-member-edit-username"><?php esc_html_e( 'Username', 'mms-membership' ); ?> <span class="mms-req">*</span></label>
								<input type="text" id="mms-member-edit-username" name="user_login" value="<?php echo esc_attr( $member_user->user_login ); ?>" autocomplete="off" spellcheck="false" maxlength="60" required />
								<span class="mms-username-status" id="mms-member-edit-username-status" aria-live="polite"><?php esc_html_e( 'Checking availability…', 'mms-membership' ); ?></span>
								<span class="mms-form-hint"><?php esc_html_e( 'The member signs in with this username. Tell them if you change it.', 'mms-membership' ); ?></span>
							</div>

							<div class="mms-form-field">
								<label for="mms-member-edit-email"><?php esc_html_e( 'Email', 'mms-membership' ); ?> <span class="mms-req">*</span></label>
								<input type="email" id="mms-member-edit-email" name="account_email" value="<?php echo esc_attr( $member_user->user_email ); ?>" autocomplete="email" maxlength="100" required />
								<span class="mms-form-hint"><?php esc_html_e( 'Used for login emails and password resets.', 'mms-membership' ); ?></span>
							</div>

							<div class="mms-form-actions">
								<button type="submit" class="mms-btn mms-btn-primary"><?php esc_html_e( 'Save account details', 'mms-membership' ); ?></button>
							</div>
						</form>

					<?php if ( current_user_can( MMS_Admin_Members::CAPABILITY ) && ! MMS_Members::is_staff_account( $member_user ) ) : ?>
						<form class="mms-member-password-form mms-member-reset-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="mms_admin_member_password" />
							<input type="hidden" name="application_id" value="<?php echo (int) $application['id']; ?>" />
							<?php wp_nonce_field( self::NONCE_PASSWORD ); ?>

							<h3><?php esc_html_e( 'Reset password', 'mms-membership' ); ?></h3>
							<p class="mms-muted"><?php esc_html_e( 'Queue a one-time password reset link for the registered account email. The current password is not changed until the member chooses a new one.', 'mms-membership' ); ?></p>

							<div class="mms-form-actions">
								<button type="submit" class="mms-btn mms-btn-primary"><?php esc_html_e( 'Queue reset link email', 'mms-membership' ); ?></button>
								<a class="mms-btn mms-btn-outline" href="<?php echo esc_url( admin_url( 'admin.php?page=' . MMS_Admin_Password_Resets::PAGE ) ); ?>"><?php esc_html_e( 'View reset queue', 'mms-membership' ); ?></a>
							</div>
						</form>
					<?php endif; ?>

						<div class="mms-member-links">
							<h3><?php esc_html_e( 'Companies on this account', 'mms-membership' ); ?></h3>
							<p class="mms-muted"><?php esc_html_e( 'This login can switch between its companies in the member portal. Password changes and resets apply to every company on the account.', 'mms-membership' ); ?></p>
							<ul class="mms-account-companies">
								<?php foreach ( $account_companies as $account_company ) : ?>
									<li>
										<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE . '&application=' . (int) $account_company['id'] ) ); ?>"><?php echo esc_html( $account_company['label'] ); ?></a>
										<span class="mms-pill mms-status mms-status-<?php echo esc_attr( $account_company['status'] ); ?>"><?php echo esc_html( MMS_Status::label( $account_company['status'] ) ); ?></span>
										<?php if ( (int) $account_company['id'] === (int) $application['id'] ) : ?>
											<span class="mms-muted"><?php esc_html_e( 'Current company', 'mms-membership' ); ?></span>
										<?php endif; ?>
									</li>
								<?php endforeach; ?>
							</ul>

							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-mms-confirm="<?php esc_attr_e( 'Unlink this company from the member account? The account and its other companies are not changed.', 'mms-membership' ); ?>">
								<input type="hidden" name="action" value="mms_admin_member_unlink" />
								<input type="hidden" name="application_id" value="<?php echo (int) $application['id']; ?>" />
								<?php wp_nonce_field( self::NONCE_UNLINK ); ?>
								<p class="mms-muted"><?php esc_html_e( 'Unlinking only removes this company from the portal. The login, membership number, invoices and certificate stay as they are.', 'mms-membership' ); ?></p>
								<div class="mms-form-actions">
									<button type="submit" class="mms-btn mms-btn-outline"><?php esc_html_e( 'Unlink this company from the account', 'mms-membership' ); ?></button>
								</div>
							</form>
						</div>
					<?php endif; ?>
				<?php endif; ?>
			</div>

			<h2 class="mms-section-title"><?php esc_html_e( 'Supporting documents', 'mms-membership' ); ?></h2>

			<?php if ( empty( $documents ) ) : ?>
				<p class="mms-muted"><?php esc_html_e( 'No documents were uploaded with this application.', 'mms-membership' ); ?></p>
			<?php else : ?>
				<?php foreach ( $documents as $document ) : ?>
					<?php
					$doc_key     = $document['doc_type'];
					$doc_label   = isset( $doc_labels[ $doc_key ] ) ? $doc_labels[ $doc_key ]['label'] : $doc_key;
					$is_required = $type && in_array( $doc_key, (array) $type['required_docs'], true );
					$view_url    = self::document_url( (int) $document['id'] );
					$is_image    = in_array( $document['mime_type'], array( 'image/jpeg', 'image/png' ), true );
					$status      = isset( $doc_status[ $document['review_status'] ] ) ? $document['review_status'] : 'pending';
					?>
					<div class="mms-doc-card mms-doc-<?php echo esc_attr( $status ); ?>">
						<div class="mms-doc-card-head">
							<div>
								<strong><?php echo esc_html( $doc_label ); ?></strong>
								<?php if ( $is_required ) : ?>
									<span class="mms-badge mms-badge-required"><?php esc_html_e( 'Required', 'mms-membership' ); ?></span>
								<?php endif; ?>
								<div class="mms-muted">
									<?php
									printf(
										/* translators: 1: file name, 2: file size, 3: upload date */
										esc_html__( '%1$s · %2$s · uploaded %3$s', 'mms-membership' ),
										esc_html( $document['original_name'] ),
										esc_html( size_format( (int) $document['file_size'] ) ),
										esc_html( $document['uploaded_at'] ? mysql2date( get_option( 'date_format' ), $document['uploaded_at'] ) : '—' )
									);
									?>
								</div>
							</div>
							<span class="mms-doc-status mms-doc-status-<?php echo esc_attr( $status ); ?>"><?php echo esc_html( $doc_status[ $status ] ); ?></span>
						</div>

						<div class="mms-doc-body">
							<div class="mms-doc-preview">
								<?php if ( $is_image ) : ?>
									<a href="<?php echo esc_url( $view_url ); ?>" target="_blank" rel="noopener noreferrer">
										<img src="<?php echo esc_url( $view_url ); ?>" alt="<?php echo esc_attr( $doc_label ); ?>" />
									</a>
								<?php elseif ( 'application/pdf' === $document['mime_type'] ) : ?>
									<iframe src="<?php echo esc_url( $view_url ); ?>" title="<?php echo esc_attr( $doc_label ); ?>" loading="lazy"></iframe>
								<?php else : ?>
									<p class="mms-muted"><?php esc_html_e( 'This file cannot be previewed here.', 'mms-membership' ); ?></p>
								<?php endif; ?>
								<p class="mms-doc-links">
									<a href="<?php echo esc_url( $view_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open in new tab', 'mms-membership' ); ?></a>
								</p>
							</div>

							<form class="mms-doc-review" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="mms_update_document" />
								<input type="hidden" name="document_id" value="<?php echo (int) $document['id']; ?>" />
								<input type="hidden" name="application_id" value="<?php echo (int) $application['id']; ?>" />
								<?php wp_nonce_field( self::NONCE_DOC ); ?>

								<fieldset>
									<legend><?php esc_html_e( 'Document review', 'mms-membership' ); ?></legend>
									<?php foreach ( $doc_status as $value => $label ) : ?>
										<label class="mms-radio">
											<input type="radio" name="review_status" value="<?php echo esc_attr( $value ); ?>" <?php checked( $status, $value ); ?> />
											<?php echo esc_html( $label ); ?>
										</label>
									<?php endforeach; ?>
								</fieldset>

								<p>
									<label for="mms-note-<?php echo (int) $document['id']; ?>"><?php esc_html_e( 'Note to applicant (optional)', 'mms-membership' ); ?></label>
									<textarea id="mms-note-<?php echo (int) $document['id']; ?>" name="admin_note" rows="2" class="large-text"><?php echo esc_textarea( (string) $document['admin_note'] ); ?></textarea>
								</p>

								<?php submit_button( __( 'Save review', 'mms-membership' ), 'secondary', 'submit', false ); ?>
							</form>
						</div>
					</div>
				<?php endforeach; ?>
			<?php endif; ?>

			<?php
			$insufficient = array_values(
				array_filter(
					$documents,
					function ( $document ) {
						return 'reject' === $document['review_status'];
					}
				)
			);
			$can_decide = in_array(
				$application['status'],
				array( MMS_Status::SUBMITTED, MMS_Status::UNDER_REVIEW, MMS_Status::NEED_INFO ),
				true
			);
			?>

			<h2 class="mms-section-title"><?php esc_html_e( 'Decision', 'mms-membership' ); ?></h2>

			<div class="mms-card mms-decision">
				<?php if ( ! empty( $insufficient ) ) : ?>
					<p class="mms-decision-warning">
						<?php
						printf(
							/* translators: %d: number of documents marked insufficient */
							esc_html( _n( '%d document is marked Insufficient. Approval is blocked until it is resolved.', '%d documents are marked Insufficient. Approval is blocked until they are resolved.', count( $insufficient ), 'mms-membership' ) ),
							count( $insufficient )
						);
						?>
					</p>
				<?php endif; ?>

				<?php if ( ! empty( $application['notes'] ) ) : ?>
					<p class="mms-muted mms-last-note">
						<strong><?php esc_html_e( 'Last decision note:', 'mms-membership' ); ?></strong>
						<?php echo nl2br( esc_html( $application['notes'] ) ); ?>
					</p>
				<?php endif; ?>

				<?php if ( MMS_Status::NEED_INFO === $application['status'] && ! empty( $application['resume_token'] ) ) : ?>
					<p class="mms-resume-link">
						<strong><?php esc_html_e( 'Upload link sent to the applicant:', 'mms-membership' ); ?></strong><br />
						<input type="text" readonly class="large-text code" onclick="this.select();" value="<?php echo esc_attr( MMS_Applications::resume_url( $application['resume_token'] ) ); ?>" />
					</p>
				<?php endif; ?>

				<?php if ( $can_decide ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mms-decision-form">
						<input type="hidden" name="action" value="mms_application_decision" />
						<input type="hidden" name="application_id" value="<?php echo (int) $application['id']; ?>" />
						<?php wp_nonce_field( self::NONCE_DECISION ); ?>

						<fieldset>
							<legend><?php esc_html_e( 'Review outcome', 'mms-membership' ); ?></legend>
							<label class="mms-radio">
								<input type="radio" name="decision" value="under_review" <?php checked( $application['status'], MMS_Status::UNDER_REVIEW ); ?> />
								<?php esc_html_e( 'Mark as under review', 'mms-membership' ); ?>
							</label>
							<label class="mms-radio">
								<input type="radio" name="decision" value="need_info" <?php checked( $application['status'], MMS_Status::NEED_INFO ); ?> />
								<?php esc_html_e( 'Request more information', 'mms-membership' ); ?>
							</label>
							<label class="mms-radio">
								<input type="radio" name="decision" value="rejected" />
								<?php esc_html_e( 'Reject application', 'mms-membership' ); ?>
							</label>
							<label class="mms-radio">
								<input type="radio" name="decision" value="approved_unpaid" />
								<?php esc_html_e( 'Approve — payment pending', 'mms-membership' ); ?>
							</label>
						</fieldset>

						<p>
							<label for="mms-decision-note"><?php esc_html_e( 'Note to applicant', 'mms-membership' ); ?></label>
							<textarea id="mms-decision-note" name="decision_note" rows="3" class="large-text"><?php echo esc_textarea( (string) $application['notes'] ); ?></textarea>
							<span class="mms-muted"><?php esc_html_e( 'Required when requesting more information or rejecting. Sent to the applicant by email.', 'mms-membership' ); ?></span>
						</p>

						<?php submit_button( __( 'Save decision', 'mms-membership' ), 'primary', 'submit', false ); ?>
					</form>
				<?php else : ?>
					<p class="mms-muted">
						<?php
						printf(
							/* translators: %s: current application status */
							esc_html__( 'This application is currently “%s”. Further status changes happen in the payment and renewal phases.', 'mms-membership' ),
							esc_html( MMS_Status::label( $application['status'] ) )
						);
						?>
					</p>
				<?php endif; ?>

				<?php if ( ! empty( $application['reviewed_at'] ) ) : ?>
					<p class="mms-muted">
						<?php
						printf(
							/* translators: %s: date and time */
							esc_html__( 'Last reviewed: %s', 'mms-membership' ),
							esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $application['reviewed_at'] ) )
						);
						?>
					</p>
				<?php endif; ?>
			</div>

			<h2 class="mms-section-title"><?php esc_html_e( 'Payments', 'mms-membership' ); ?></h2>
			<div class="mms-card mms-payments-card">
				<?php if ( empty( $payments ) ) : ?>
					<p class="mms-muted"><?php esc_html_e( 'No invoice has been generated for this application yet.', 'mms-membership' ); ?></p>
				<?php else : ?>
					<div class="mms-table-scroll">
						<table class="widefat mms-table mms-payments-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Date', 'mms-membership' ); ?></th>
									<th><?php esc_html_e( 'Invoice', 'mms-membership' ); ?></th>
									<th><?php esc_html_e( 'Type', 'mms-membership' ); ?></th>
									<th><?php esc_html_e( 'Amount', 'mms-membership' ); ?></th>
									<th><?php esc_html_e( 'Status', 'mms-membership' ); ?></th>
									<th><?php esc_html_e( 'Documents', 'mms-membership' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $payments as $payment ) : ?>
									<?php
									$pay_status = isset( $pay_labels[ $payment['status'] ] ) ? $pay_labels[ $payment['status'] ] : $payment['status'];
									$pay_date   = 'paid' === $payment['status'] && ! empty( $payment['paid_at'] ) ? $payment['paid_at'] : $payment['created_at'];
									?>
									<tr>
										<td><?php echo esc_html( $pay_date ? mysql2date( get_option( 'date_format' ), $pay_date ) : '—' ); ?></td>
										<td><strong><?php echo esc_html( $payment['invoice_no'] ); ?></strong></td>
										<td><?php echo esc_html( MMS_Payments::kind_label( $payment['kind'] ) ); ?></td>
										<td><?php echo esc_html( MMS_Payments::format_amount( $payment['amount'], $payment['currency'] ) ); ?></td>
										<td><span class="mms-pill mms-payment-status is-<?php echo esc_attr( $payment['status'] ); ?>"><?php echo esc_html( $pay_status ); ?></span></td>
										<td class="mms-payment-docs">
											<a href="<?php echo esc_url( MMS_Billing::invoice_url( $payment['id'], true ) ); ?>"><?php esc_html_e( 'Invoice PDF', 'mms-membership' ); ?></a>
											<?php if ( 'paid' === $payment['status'] ) : ?>
												<a href="<?php echo esc_url( MMS_Billing::receipt_url( $payment['id'], true ) ); ?>"><?php esc_html_e( 'Receipt PDF', 'mms-membership' ); ?></a>
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php endif; ?>

				<?php if ( $manual_open ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mms-manual-payment">
						<input type="hidden" name="action" value="mms_manual_payment" />
						<input type="hidden" name="application_id" value="<?php echo (int) $application['id']; ?>" />
						<input type="hidden" name="payment_id" value="<?php echo $open_invoice ? (int) $open_invoice['id'] : 0; ?>" />
						<?php wp_nonce_field( self::NONCE_PAYMENT ); ?>

						<h3><?php esc_html_e( 'Record a manual payment', 'mms-membership' ); ?></h3>
						<p class="mms-muted"><?php esc_html_e( 'Use this for bank transfers, cash or cheques. Recording a payment marks the invoice paid, activates the membership and makes the receipt available.', 'mms-membership' ); ?></p>

						<div class="mms-form-grid">
							<div class="mms-form-field">
								<label for="mms-payment-amount"><?php esc_html_e( 'Amount (MYR)', 'mms-membership' ); ?> <span class="mms-req">*</span></label>
								<input type="number" id="mms-payment-amount" name="amount" step="0.01" min="0.01" value="<?php echo esc_attr( number_format( $manual_amount, 2, '.', '' ) ); ?>" required />
							</div>
							<div class="mms-form-field">
								<label for="mms-payment-date"><?php esc_html_e( 'Payment date', 'mms-membership' ); ?> <span class="mms-req">*</span></label>
								<input type="date" id="mms-payment-date" name="paid_date" value="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>" max="<?php echo esc_attr( current_time( 'Y-m-d' ) ); ?>" required />
							</div>
							<div class="mms-form-field">
								<label for="mms-payment-channel"><?php esc_html_e( 'Channel', 'mms-membership' ); ?></label>
								<select id="mms-payment-channel" name="payment_channel">
									<?php foreach ( $channels as $channel_key => $channel_label ) : ?>
										<option value="<?php echo esc_attr( $channel_key ); ?>"><?php echo esc_html( $channel_label ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>
							<div class="mms-form-field">
								<label for="mms-payment-reference"><?php esc_html_e( 'Reference', 'mms-membership' ); ?></label>
								<input type="text" id="mms-payment-reference" name="payment_reference" maxlength="100" placeholder="<?php esc_attr_e( 'Bank transaction / cheque number', 'mms-membership' ); ?>" />
							</div>
							<div class="mms-form-field is-wide">
								<label for="mms-payment-note"><?php esc_html_e( 'Internal note (optional)', 'mms-membership' ); ?></label>
								<textarea id="mms-payment-note" name="payment_note" rows="2"></textarea>
							</div>
						</div>

						<div class="mms-form-actions">
							<button type="submit" class="mms-btn mms-btn-primary"><?php esc_html_e( 'Record payment', 'mms-membership' ); ?></button>
						</div>
					</form>
				<?php endif; ?>
			</div>

			<h2 class="mms-section-title"><?php esc_html_e( 'Activity log', 'mms-membership' ); ?></h2>
			<?php if ( empty( $logs ) ) : ?>
				<p class="mms-muted"><?php esc_html_e( 'No activity recorded yet.', 'mms-membership' ); ?></p>
			<?php else : ?>
				<div class="mms-table-card">
				<table class="widefat striped mms-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Date', 'mms-membership' ); ?></th>
							<th><?php esc_html_e( 'Action', 'mms-membership' ); ?></th>
							<th><?php esc_html_e( 'Details', 'mms-membership' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $logs as $log ) : ?>
							<tr>
								<td><?php echo esc_html( $log['created_at'] ? mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $log['created_at'] ) : '—' ); ?></td>
								<td><code><?php echo esc_html( $log['action'] ); ?></code></td>
								<td><?php echo esc_html( (string) $log['details'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>
			<?php endif; ?>

			<?php if ( $can_upgrade ) : ?>
				<h2 class="mms-section-title"><?php esc_html_e( 'Change membership type', 'mms-membership' ); ?></h2>
				<div class="mms-card">
					<p><?php esc_html_e( 'A new linked application is created with the full fee of the new type and a fresh 12-month term starting on payment. Company details and documents are copied; the remaining term of the current membership is not carried over.', 'mms-membership' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Create a new application for this membership type change?', 'mms-membership' ) ); ?>');">
						<input type="hidden" name="action" value="mms_change_membership_type" />
						<input type="hidden" name="application_id" value="<?php echo (int) $application['id']; ?>" />
						<?php wp_nonce_field( self::NONCE_UPGRADE ); ?>
						<div class="mms-form-field">
							<label for="mms-new-membership-type"><?php esc_html_e( 'New membership type', 'mms-membership' ); ?> <span class="mms-req">*</span></label>
							<select id="mms-new-membership-type" name="membership_type" required>
								<option value=""><?php esc_html_e( 'Select a type', 'mms-membership' ); ?></option>
								<?php foreach ( $types as $slug => $definition ) : ?>
									<?php if ( $slug === $application['membership_type'] ) : ?>
										<?php continue; ?>
									<?php endif; ?>
									<option value="<?php echo esc_attr( $slug ); ?>">
										<?php
										echo esc_html(
											sprintf(
												/* translators: 1: type name, 2: fee, 3: currency */
												__( '%1$s — %2$s %3$s', 'mms-membership' ),
												$definition['label'],
												number_format_i18n( (float) $definition['fee'], 2 ),
												$definition['currency']
											)
										);
										?>
									</option>
								<?php endforeach; ?>
							</select>
						</div>
						<div class="mms-form-actions">
							<button type="submit" class="mms-btn mms-btn-primary"><?php esc_html_e( 'Create change application', 'mms-membership' ); ?></button>
						</div>
					</form>
				</div>
			<?php endif; ?>

			<?php if ( $can_archive ) : ?>
				<h2 class="mms-section-title"><?php esc_html_e( 'Archive company', 'mms-membership' ); ?></h2>
				<div class="mms-card">
					<p><?php esc_html_e( 'Archiving hides this expired company from the public directory, member portal and renewals. Payment, invoice, certificate and log records are kept for finance and audit, and the company can be restored later.', 'mms-membership' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Archive this expired company?', 'mms-membership' ) ); ?>');">
						<input type="hidden" name="action" value="mms_archive_application" />
						<input type="hidden" name="application_id" value="<?php echo (int) $application['id']; ?>" />
						<?php wp_nonce_field( self::NONCE_ARCHIVE ); ?>
						<button type="submit" class="mms-btn mms-btn-ghost"><span class="dashicons dashicons-archive" aria-hidden="true"></span><?php esc_html_e( 'Archive company', 'mms-membership' ); ?></button>
					</form>
				</div>
			<?php endif; ?>

			<?php if ( $is_archived ) : ?>
				<h2 class="mms-section-title"><?php esc_html_e( 'Archived company', 'mms-membership' ); ?></h2>
				<div class="mms-card">
					<p><?php esc_html_e( 'This company is archived and hidden from the directory, member portal and renewals. Restore it to make it visible again.', 'mms-membership' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="mms_restore_application" />
						<input type="hidden" name="application_id" value="<?php echo (int) $application['id']; ?>" />
						<?php wp_nonce_field( self::NONCE_RESTORE ); ?>
						<button type="submit" class="mms-btn mms-btn-primary"><span class="dashicons dashicons-undo" aria-hidden="true"></span><?php esc_html_e( 'Restore company', 'mms-membership' ); ?></button>
					</form>
				</div>
			<?php endif; ?>

			<?php if ( MMS_Applications::can_delete( $application ) ) : ?>
				<h2 class="mms-section-title"><?php esc_html_e( 'Delete permanently', 'mms-membership' ); ?></h2>
				<div class="mms-card mms-danger-zone">
					<p><?php esc_html_e( 'This draft or expired company has no payments or member account. Deleting it also removes its uploaded documents and activity history. This cannot be undone; archive expired companies with history instead.', 'mms-membership' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this company permanently?', 'mms-membership' ) ); ?>');">
						<input type="hidden" name="action" value="mms_delete_application" />
						<input type="hidden" name="application_id" value="<?php echo (int) $application['id']; ?>" />
						<?php wp_nonce_field( self::NONCE_DELETE ); ?>
						<button type="submit" class="mms-btn mms-btn-danger"><span class="dashicons dashicons-trash" aria-hidden="true"></span><?php esc_html_e( 'Delete permanently', 'mms-membership' ); ?></button>
					</form>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Save the review decision for an application and notify the applicant.
	 *
	 * @return void
	 */
	public static function handle_decision() {
		if ( ! current_user_can( 'mms_review_application' ) ) {
			wp_die( esc_html__( 'You do not have permission to decide on applications.', 'mms-membership' ), 403 );
		}

		check_admin_referer( self::NONCE_DECISION );

		$application_id = isset( $_POST['application_id'] ) ? absint( $_POST['application_id'] ) : 0;
		$application    = MMS_Applications::get( $application_id );

		if ( ! $application ) {
			self::back_to( $application_id, 'not_found' );
		}

		$decidable = array( MMS_Status::SUBMITTED, MMS_Status::UNDER_REVIEW, MMS_Status::NEED_INFO );
		if ( ! in_array( $application['status'], $decidable, true ) ) {
			self::back_to( $application_id, 'decision_status' );
		}

		$decisions = array(
			MMS_Status::UNDER_REVIEW    => __( 'Under review', 'mms-membership' ),
			MMS_Status::NEED_INFO       => __( 'Additional information requested', 'mms-membership' ),
			MMS_Status::REJECTED        => __( 'Rejected', 'mms-membership' ),
			MMS_Status::APPROVED_UNPAID => __( 'Approved — payment pending', 'mms-membership' ),
		);

		$decision = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
		if ( ! isset( $decisions[ $decision ] ) ) {
			self::back_to( $application_id, 'decision_status' );
		}

		$note = isset( $_POST['decision_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['decision_note'] ) ) : '';

		if ( in_array( $decision, array( MMS_Status::NEED_INFO, MMS_Status::REJECTED ), true ) && '' === trim( $note ) ) {
			self::back_to( $application_id, 'decision_note' );
		}

		$documents = MMS_Applications::get_documents( $application_id );

		if ( MMS_Status::APPROVED_UNPAID === $decision ) {
			foreach ( $documents as $document ) {
				if ( 'reject' === $document['review_status'] ) {
					self::back_to( $application_id, 'decision_docs' );
				}
			}
		}

		self::apply_decision( $application, $decision, $note );

		self::back_to( $application_id, 'decision_saved' );
	}

	/**
	 * Apply a review decision, log it and notify the applicant.
	 *
	 * Shared by the detail screen and the bulk action handler.
	 *
	 * @param array  $application Application row.
	 * @param string $decision New status slug.
	 * @param string $note Reviewer note.
	 * @return void
	 */
	private static function apply_decision( $application, $decision, $note ) {
		global $wpdb;

		$application_id = (int) $application['id'];
		$documents      = MMS_Applications::get_documents( $application_id );
		$now            = current_time( 'mysql' );

		$wpdb->update(
			MMS_DB::table( MMS_DB::APPLICATION ),
			array(
				'status'      => $decision,
				'notes'       => $note,
				'reviewed_by' => get_current_user_id(),
				'reviewed_at' => $now,
				'updated_at'  => $now,
			),
			array( 'id' => $application_id ),
			array( '%s', '%s', '%d', '%s', '%s' ),
			array( '%d' )
		);

		MMS_Applications::log(
			$application_id,
			'decision',
			sprintf(
				/* translators: 1: new status label, 2: optional note */
				__( 'Status changed to “%1$s”.%2$s', 'mms-membership' ),
				MMS_Status::label( $decision ),
				'' !== trim( $note ) ? ' — ' . $note : ''
			),
			get_current_user_id()
		);

		$token = MMS_Status::NEED_INFO === $decision ? MMS_Applications::ensure_token( $application_id ) : '';
		if ( '' === $token ) {
			MMS_Applications::clear_token( $application_id );
		}

		$meta              = MMS_Applications::get_meta( $application_id );
		$set_password_url  = '';

		if ( MMS_Status::APPROVED_UNPAID === $decision ) {
			$member = MMS_Members::create_from_application( $application, $meta );

			if ( is_wp_error( $member ) ) {
				MMS_Applications::log(
					$application_id,
					'member_account_failed',
					sprintf(
						/* translators: %s: error message */
						__( 'Member account could not be created: %s', 'mms-membership' ),
						$member->get_error_message()
					),
					get_current_user_id()
				);
			} else {
				MMS_Applications::log(
					$application_id,
					$member['created'] ? 'member_account_created' : 'member_account_linked',
					sprintf(
						/* translators: 1: user ID, 2: account email */
						__( 'Member account #%1$d (%2$s) %3$s.', 'mms-membership' ),
						$member['user_id'],
						isset( $meta['pic_email'] ) ? $meta['pic_email'] : '',
						$member['created'] ? __( 'created', 'mms-membership' ) : __( 'already existed and was linked', 'mms-membership' )
					),
					get_current_user_id()
				);

				if ( $member['created'] ) {
					$password_token   = MMS_Members::issue_set_password_token( $member['user_id'] );
					$set_password_url = MMS_Members::set_password_url( $member['user_id'], $password_token );

					MMS_Applications::log(
						$application_id,
						'set_password_link',
						__( 'One-time set-password link generated (valid 72 hours).', 'mms-membership' ),
						get_current_user_id()
					);
				} else {
					// Existing login: notify the account instead of sending credentials.
					$member_user = get_userdata( $member['user_id'] );

					if ( $member_user instanceof WP_User ) {
						MMS_Members::notify_company_added(
							array_merge( $application, array( 'status' => $decision ) ),
							$meta,
							$member_user
						);
					}
				}
			}

			$invoice = MMS_Payments::ensure_invoice(
				array_merge( $application, array( 'status' => $decision ) ),
				$meta,
				MMS_Membership_Types::get_type( $application['membership_type'] ),
				MMS_Payments::KIND_INITIAL
			);

			if ( ! $invoice ) {
				MMS_Applications::log(
					$application_id,
					'invoice_failed',
					__( 'The approval invoice could not be generated.', 'mms-membership' ),
					get_current_user_id()
				);
			}
		}

		self::send_decision_email( $application, $meta, $documents, $decision, $note, $token, $set_password_url );
	}

	/**
	 * Apply a decision to several applications from the list screen.
	 *
	 * @return void
	 */
	public static function handle_bulk() {
		if ( ! current_user_can( 'mms_review_application' ) ) {
			wp_die( esc_html__( 'You do not have permission to review applications.', 'mms-membership' ), 403 );
		}

		check_admin_referer( self::NONCE_BULK );

		$list_url = admin_url( 'admin.php?page=' . self::PAGE );
		$ids      = array();

		if ( isset( $_POST['application_ids'] ) ) {
			foreach ( (array) wp_unslash( $_POST['application_ids'] ) as $raw_id ) {
				$id = absint( $raw_id );
				if ( $id > 0 ) {
					$ids[ $id ] = $id;
				}
			}
		}

		$bulk    = isset( $_POST['bulk_action'] ) ? sanitize_key( wp_unslash( $_POST['bulk_action'] ) ) : '';
		$allowed = array( MMS_Status::UNDER_REVIEW, MMS_Status::APPROVED_UNPAID );

		if ( empty( $ids ) || ! in_array( $bulk, $allowed, true ) ) {
			wp_safe_redirect( add_query_arg( 'mms_msg', 'bulk_none', $list_url ) );
			exit;
		}

		$decidable = array( MMS_Status::SUBMITTED, MMS_Status::UNDER_REVIEW, MMS_Status::NEED_INFO );
		$done      = 0;
		$skipped   = 0;
		$blocked   = 0;

		foreach ( $ids as $application_id ) {
			$application = MMS_Applications::get( $application_id );

			if ( ! $application || ! in_array( $application['status'], $decidable, true ) ) {
				$skipped++;
				continue;
			}

			if ( MMS_Status::APPROVED_UNPAID === $bulk ) {
				$insufficient = false;
				foreach ( MMS_Applications::get_documents( $application_id ) as $document ) {
					if ( 'reject' === $document['review_status'] ) {
						$insufficient = true;
						break;
					}
				}

				if ( $insufficient ) {
					$blocked++;
					continue;
				}
			}

			self::apply_decision( $application, $bulk, '' );
			$done++;
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'mms_msg'     => 'bulk_done',
					'mms_bulk'    => $done,
					'mms_skipped' => $skipped,
					'mms_blocked' => $blocked,
				),
				$list_url
			)
		);
		exit;
	}

	/**
	 * Email the applicant about a review decision.
	 *
	 * @param array  $application Application row.
	 * @param array  $meta Company / PIC row.
	 * @param array  $documents Documents.
	 * @param string $decision New status slug.
	 * @param string $note Reviewer note.
	 * @param string $token Resume token (need_info only).
	 * @param string $set_password_url One-time set-password URL (approval only).
	 * @return void
	 */
	private static function send_decision_email( $application, $meta, $documents, $decision, $note, $token = '', $set_password_url = '' ) {
		$email = isset( $meta['pic_email'] ) ? $meta['pic_email'] : '';

		if ( '' === $email || ! is_email( $email ) ) {
			return;
		}

		$site      = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$reference = '' !== (string) $application['reference'] ? $application['reference'] : '#' . (int) $application['id'];
		$name      = isset( $meta['pic_name'] ) ? $meta['pic_name'] : '';
		$type      = MMS_Membership_Types::get_type( $application['membership_type'] );
		$type_name = $type ? $type['label'] : $application['membership_type'];

		$subject = '';
		$lines   = array();

		if ( MMS_Status::APPROVED_UNPAID === $decision ) {
			self::send_approval_email( $application, $meta, $reference, $type_name, $note, $set_password_url );
			return;
		}

		switch ( $decision ) {
			case MMS_Status::UNDER_REVIEW:
				/* translators: %s: reference number */
				$subject   = sprintf( __( 'Application %s is under review', 'mms-membership' ), $reference );
				$lines[]   = __( 'We have started reviewing your application. No action is needed from you at this stage.', 'mms-membership' );
				break;

			case MMS_Status::NEED_INFO:
				/* translators: %s: reference number */
				$subject   = sprintf( __( 'Action needed for application %s', 'mms-membership' ), $reference );
				$lines[]   = __( 'We need additional information before your application can be approved.', 'mms-membership' );
				$lines[]   = __( 'Reviewer note:', 'mms-membership' ) . ' ' . $note;

				$doc_labels = MMS_Membership_Types::get_document_types();
				$problems   = array();
				foreach ( $documents as $document ) {
					if ( 'reject' !== $document['review_status'] ) {
						continue;
					}
					$label      = isset( $doc_labels[ $document['doc_type'] ] ) ? $doc_labels[ $document['doc_type'] ]['label'] : $document['doc_type'];
					$problems[] = '- ' . $label . ( ! empty( $document['admin_note'] ) ? ': ' . $document['admin_note'] : '' );
				}

				if ( ! empty( $problems ) ) {
					$lines[] = '';
					$lines[] = __( 'Documents that need attention:', 'mms-membership' );
					$lines   = array_merge( $lines, $problems );
				}

				$lines[] = '';

				if ( '' !== $token ) {
					$lines[] = __( 'Upload the replacement documents here:', 'mms-membership' );
					$lines[] = MMS_Applications::resume_url( $token );
				} else {
					$lines[] = __( 'Please reply to this email with the requested documents or corrections.', 'mms-membership' );
				}
				break;

			case MMS_Status::REJECTED:
				/* translators: %s: reference number */
				$subject   = sprintf( __( 'Application %s — outcome', 'mms-membership' ), $reference );
				$lines[]   = __( 'We are unable to approve your application at this time.', 'mms-membership' );
				$lines[]   = __( 'Reason:', 'mms-membership' ) . ' ' . $note;
				$lines[]   = '';
				$lines[]   = __( 'If you believe this is a mistake or your circumstances have changed, please contact us.', 'mms-membership' );
				break;

			case MMS_Status::APPROVED_UNPAID:
				/* translators: %s: reference number */
				$subject   = sprintf( __( 'Application %s approved', 'mms-membership' ), $reference );
				$lines[]   = __( 'Good news — your membership application has been approved.', 'mms-membership' );
				/* translators: %s: membership type label */
				$lines[]   = sprintf( __( 'Membership type: %s', 'mms-membership' ), $type_name );
				$lines[]   = __( 'Payment instructions will be sent in a separate email. Your membership becomes active once payment is received.', 'mms-membership' );
				if ( '' !== trim( $note ) ) {
					$lines[] = '';
					$lines[] = __( 'Note:', 'mms-membership' ) . ' ' . $note;
				}
				break;
		}

		if ( '' === $subject ) {
			return;
		}

		$body = array(
			/* translators: %s: applicant name */
			sprintf( __( 'Dear %s,', 'mms-membership' ), $name ),
			'',
		);

		$body = array_merge( $body, $lines );
		$body[] = '';
		/* translators: %s: reference number */
		$body[] = sprintf( __( 'Reference number: %s', 'mms-membership' ), $reference );
		$body[] = '';
		$body[] = $site;

		$sent = wp_mail( $email, $subject, implode( "\n", $body ) );

		MMS_Applications::log(
			$application['id'],
			$sent ? 'email_sent' : 'email_failed',
			$sent
				? sprintf(
					/* translators: %s: decision label */
					__( 'Decision email sent to the applicant: %s', 'mms-membership' ),
					MMS_Status::label( $decision )
				)
				: sprintf(
					/* translators: %s: decision label */
					__( 'Decision email (%s) could not be sent — check the site mail configuration.', 'mms-membership' ),
					MMS_Status::label( $decision )
				)
		);
	}

	/**
	 * HTML approval email with the one-time set-password link.
	 *
	 * @param array  $application Application row.
	 * @param array  $meta Company / PIC row.
	 * @param string $reference Reference number.
	 * @param string $type_name Membership type label.
	 * @param string $note Reviewer note.
	 * @param string $set_password_url One-time set-password URL (empty for existing accounts).
	 * @return void
	 */
	private static function send_approval_email( $application, $meta, $reference, $type_name, $note, $set_password_url ) {
		$email = isset( $meta['pic_email'] ) ? $meta['pic_email'] : '';

		if ( '' === $email || ! is_email( $email ) ) {
			return;
		}

		$site   = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$name   = isset( $meta['pic_name'] ) ? $meta['pic_name'] : '';
		$type   = MMS_Membership_Types::get_type( $application['membership_type'] );
		$amount = self::format_fee( $type );
		$status = __( 'Payment pending', 'mms-membership' );
		$login  = MMS_Members::login_url();

		$context = array(
			'name'            => $name,
			'company_name'    => isset( $meta['company_name'] ) ? $meta['company_name'] : '',
			'reference'       => $reference,
			'membership_type' => $type_name,
			'amount'          => $amount,
		);

		$subject = MMS_Emails::subject( 'approved', $context );
		$message = MMS_Emails::body( 'approved', $context );

		$row = '<tr><td style="padding:6px 12px 6px 0;color:#646970;">%1$s</td><td style="padding:6px 0;font-weight:600;">%2$s</td></tr>';

		$details  = sprintf( $row, esc_html__( 'Reference number', 'mms-membership' ), esc_html( $reference ) );
		$details .= sprintf( $row, esc_html__( 'Membership type', 'mms-membership' ), esc_html( $type_name ) );
		$details .= sprintf( $row, esc_html__( 'Amount due', 'mms-membership' ), esc_html( $amount ) );
		$details .= sprintf( $row, esc_html__( 'Status', 'mms-membership' ), esc_html( $status ) );

		$note_html = '';
		if ( '' !== trim( $note ) ) {
			$note_html = '<p style="margin:16px 0 0;padding:12px 14px;background:#f6f7f7;border-left:3px solid #0f4c5c;">'
				. '<strong>' . esc_html__( 'Note from MACM:', 'mms-membership' ) . '</strong><br />'
				. nl2br( esc_html( $note ) ) . '</p>';
		}

		if ( '' !== $set_password_url ) {
			$access_html = '<p style="margin:0 0 12px;">' . esc_html__( 'Set your password to access the member portal:', 'mms-membership' ) . '</p>'
				. '<p style="margin:0 0 8px;"><a href="' . esc_url( $set_password_url ) . '" style="display:inline-block;padding:12px 22px;background:#0f4c5c;color:#ffffff;text-decoration:none;border-radius:4px;font-weight:600;">' . esc_html__( 'Set your password', 'mms-membership' ) . '</a></p>'
				. '<p style="margin:0 0 20px;font-size:13px;color:#646970;">' . esc_html__( 'This one-time link is valid for 72 hours. If it has expired, contact MACM for a new link.', 'mms-membership' ) . '</p>'
				. '<p style="margin:0 0 4px;">' . esc_html__( 'After setting your password, log in to view your membership status and complete the payment:', 'mms-membership' ) . '</p>'
				. '<p style="margin:0 0 20px;"><a href="' . esc_url( $login ) . '" style="color:#0f4c5c;font-weight:600;">' . esc_html__( 'Log in & pay', 'mms-membership' ) . '</a></p>';
		} else {
			$access_html = '<p style="margin:0 0 4px;">' . esc_html__( 'This company has been added to your existing member account. Log in with your usual username and password to view your membership status and complete the payment:', 'mms-membership' ) . '</p>'
				. '<p style="margin:0 0 8px;"><a href="' . esc_url( $login ) . '" style="display:inline-block;padding:12px 22px;background:#0f4c5c;color:#ffffff;text-decoration:none;border-radius:4px;font-weight:600;">' . esc_html__( 'Log in to the member portal', 'mms-membership' ) . '</a></p>'
				. '<p style="margin:0 0 20px;font-size:13px;color:#646970;">' . esc_html__( 'If you need help signing in, contact MACM.', 'mms-membership' ) . '</p>';
		}

		$body = '<!DOCTYPE html><html><body style="margin:0;padding:0;background:#f0f0f1;font-family:Arial,Helvetica,sans-serif;color:#1d2327;">'
			. '<div style="max-width:600px;margin:0 auto;padding:24px 12px;">'
			. '<div style="background:#ffffff;border-radius:6px;padding:32px;">'
			. '<div style="margin:0 0 16px;font-size:15px;line-height:1.55;">' . $message . '</div>'
			. '<table style="width:100%;border-collapse:collapse;margin:0 0 20px;font-size:15px;">' . $details . '</table>'
			. $access_html
			. $note_html
			. '<p style="margin:24px 0 0;font-size:13px;color:#646970;">' . esc_html( $site ) . '</p>'
			. '</div></div></body></html>';

		$sent = wp_mail( $email, $subject, $body, array( 'Content-Type: text/html; charset=UTF-8' ) );

		$log_message = '' !== $set_password_url
			/* translators: %s: recipient email */
			? sprintf( __( 'Approval email with set-password link sent to %s.', 'mms-membership' ), $email )
			/* translators: %s: recipient email */
			: sprintf( __( 'Approval email sent to %s.', 'mms-membership' ), $email );

		MMS_Applications::log(
			$application['id'],
			$sent ? 'email_sent' : 'email_failed',
			$sent
				? $log_message
				: __( 'Approval email could not be sent — check the site mail configuration.', 'mms-membership' )
		);
	}

	/**
	 * Format a membership fee for display (e.g. "RM 300.00").
	 *
	 * @param array|null $type Membership type definition.
	 * @return string
	 */
	private static function format_fee( $type ) {
		if ( ! $type ) {
			return '—';
		}

		$currency = ! empty( $type['currency'] ) ? strtoupper( $type['currency'] ) : 'MYR';
		$fee      = isset( $type['fee'] ) ? (float) $type['fee'] : 0.0;
		$amount   = number_format_i18n( $fee, 2 );

		return ( 'MYR' === $currency ) ? 'RM ' . $amount : $currency . ' ' . $amount;
	}

	/**
	 * Capability-protected URL for viewing a stored document.
	 *
	 * @param int $document_id Document ID.
	 * @return string
	 */
	private static function document_url( $document_id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'      => 'mms_view_document',
					'document_id' => (int) $document_id,
				),
				admin_url( 'admin-post.php' )
			),
			'mms_view_document_' . (int) $document_id
		);
	}

	/**
	 * Save one document review (status + note).
	 *
	 * @return void
	 */
	public static function handle_document_review() {
		if ( ! current_user_can( 'mms_review_application' ) ) {
			wp_die( esc_html__( 'You do not have permission to review documents.', 'mms-membership' ), 403 );
		}

		check_admin_referer( self::NONCE_DOC );

		global $wpdb;

		$document_id    = isset( $_POST['document_id'] ) ? absint( $_POST['document_id'] ) : 0;
		$application_id = isset( $_POST['application_id'] ) ? absint( $_POST['application_id'] ) : 0;

		$table = MMS_DB::table( MMS_DB::DOCUMENT );
		$doc   = $wpdb->get_row( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND application_id = %d", $document_id, $application_id ),
			ARRAY_A
		);

		$redirect = add_query_arg(
			array(
				'page'        => self::PAGE,
				'application' => $application_id,
			),
			admin_url( 'admin.php' )
		);

		if ( ! $doc ) {
			wp_safe_redirect( add_query_arg( 'mms_msg', 'doc_missing', $redirect ) );
			exit;
		}

		$status = isset( $_POST['review_status'] ) ? sanitize_key( wp_unslash( $_POST['review_status'] ) ) : 'pending';
		if ( ! array_key_exists( $status, MMS_Status::document_statuses() ) ) {
			$status = 'pending';
		}

		$note = isset( $_POST['admin_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['admin_note'] ) ) : '';

		$wpdb->update(
			$table,
			array(
				'review_status' => $status,
				'admin_note'    => $note,
			),
			array( 'id' => $document_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		$doc_types = MMS_Membership_Types::get_document_types();
		$doc_label = isset( $doc_types[ $doc['doc_type'] ] ) ? $doc_types[ $doc['doc_type'] ]['label'] : $doc['doc_type'];
		$statuses  = MMS_Status::document_statuses();

		MMS_Applications::log(
			$application_id,
			'document_review',
			sprintf(
				/* translators: 1: document name, 2: review status label */
				__( 'Document “%1$s” marked: %2$s', 'mms-membership' ),
				$doc_label,
				$statuses[ $status ]
			) . ( '' !== $note ? ' — ' . $note : '' ),
			get_current_user_id()
		);

		wp_safe_redirect( add_query_arg( 'mms_msg', 'doc_saved', $redirect ) );
		exit;
	}

	/**
	 * Stream a stored document to a reviewer (never exposed by direct URL).
	 *
	 * @return void
	 */
	public static function serve_document() {
		if ( ! current_user_can( 'mms_review_application' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this document.', 'mms-membership' ), 403 );
		}

		$document_id = isset( $_GET['document_id'] ) ? absint( $_GET['document_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		check_admin_referer( 'mms_view_document_' . $document_id );

		global $wpdb;

		$table = MMS_DB::table( MMS_DB::DOCUMENT );
		$doc   = $wpdb->get_row( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $document_id ),
			ARRAY_A
		);

		if ( ! $doc ) {
			wp_die( esc_html__( 'Document not found.', 'mms-membership' ), 404 );
		}

		$uploads = wp_upload_dir();
		$base    = realpath( $uploads['basedir'] );
		$path    = realpath( $uploads['basedir'] . '/' . ltrim( $doc['stored_path'], '/\\' ) );

		if ( ! $base || ! $path || 0 !== strpos( $path, $base ) || ! is_readable( $path ) ) {
			wp_die( esc_html__( 'Document not found.', 'mms-membership' ), 404 );
		}

		nocache_headers();
		header( 'Content-Type: ' . ( $doc['mime_type'] ? $doc['mime_type'] : 'application/octet-stream' ) );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'Content-Disposition: inline; filename="' . sanitize_file_name( $doc['original_name'] ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );

		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}
}
