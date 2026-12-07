<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MMS_Password_Reset_Queue {

	const TABLE_KEY = 'password_reset_queue';
	const CRON_HOOK = 'mms_process_password_reset_queue';
	const CRON_SCHEDULE = 'mms_every_minute';
	const RUN_LOCK = 'mms_password_reset_runner';
	const NEXT_SEND_OPTION = 'mms_password_reset_next_send';
	const REQUEST_TRANSIENT = 'mms_password_reset_request_';
	const MAX_ATTEMPTS = 5;
	const BATCH_LIMIT = 10;
	const SEND_INTERVAL = 30;
	const RECIPIENT_COOLDOWN = 300;
	const REQUEST_COOLDOWN = 60;
	const LEASE_TTL = 600;

	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'add_schedule' ) );
		self::schedule();
	}

	public static function add_schedule( $schedules ) {
		if ( ! isset( $schedules[ self::CRON_SCHEDULE ] ) ) {
			$schedules[ self::CRON_SCHEDULE ] = array(
				'interval' => 60,
				'display'  => __( 'Every minute (MMS reset email queue)', 'mms-membership' ),
			);
		}

		return $schedules;
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::CRON_SCHEDULE, self::CRON_HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	public static function request_allowed( $user_id ) {
		return ! get_transient( self::REQUEST_TRANSIENT . (int) $user_id );
	}

	public static function record_request( $user_id ) {
		set_transient( self::REQUEST_TRANSIENT . (int) $user_id, 1, self::REQUEST_COOLDOWN );
	}

	public static function enqueue( $user_id, $application_id = 0, $requested_by = 0, $source = 'admin' ) {
		global $wpdb;

		$user_id = (int) $user_id;
		$user    = $user_id ? get_userdata( $user_id ) : false;

		if ( ! $user || ( ! in_array( MMS_Members::ROLE, (array) $user->roles, true ) && ! MMS_Members::applications_for_user( $user_id ) ) ) {
			return new WP_Error( 'mms_reset_invalid_account', __( 'That member account could not be found.', 'mms-membership' ) );
		}

		if ( MMS_Members::is_staff_account( $user ) ) {
			return new WP_Error( 'mms_reset_staff', __( 'Password reset links are not sent to staff accounts.', 'mms-membership' ) );
		}

		if ( '' === (string) $user->user_email || ! is_email( $user->user_email ) ) {
			return new WP_Error( 'mms_reset_invalid_email', __( 'The registered account email is not valid.', 'mms-membership' ) );
		}

		$application_id = (int) $application_id;
		if ( $application_id ) {
			$application = MMS_Applications::get( $application_id );
			if ( ! $application || ! MMS_Members::user_owns_application( $user_id, $application ) ) {
				return new WP_Error( 'mms_reset_invalid_application', __( 'That company is not linked to this member account.', 'mms-membership' ) );
			}
		} else {
			$applications   = MMS_Members::applications_for_user( $user_id );
			$application_id = $applications ? (int) $applications[0]['id'] : 0;
		}

		$active = self::get_active_job( $user_id );
		if ( $active ) {
			return new WP_Error( 'mms_reset_already_queued', __( 'A password reset email is already queued or being processed for this account.', 'mms-membership' ) );
		}

		$last_sent = self::last_sent_job( $user_id );
		if ( $last_sent && self::mysql_timestamp( (int) strtotime( $last_sent['sent_at'] ) + self::RECIPIENT_COOLDOWN ) > self::now() ) {
			return new WP_Error( 'mms_reset_cooldown', __( 'A reset email was sent recently. Please wait five minutes before sending another.', 'mms-membership' ) );
		}

		$table = self::table();
		$now   = self::now();
		$data  = array(
			'job_key'             => bin2hex( random_bytes( 32 ) ),
			'active_user_id'      => $user_id,
			'user_id'             => $user_id,
			'application_id'      => $application_id,
			'requested_by'        => (int) $requested_by,
			'source'              => substr( sanitize_key( $source ), 0, 20 ),
			'status'              => 'queued',
			'attempts'            => 0,
			'max_attempts'        => self::MAX_ATTEMPTS,
			'available_at'        => $now,
			'lease_until'         => null,
			'cooldown_until'      => null,
			'last_error_code'     => '',
			'last_error_message'  => null,
			'token_expires_at'    => null,
			'sent_at'             => null,
			'finished_at'         => null,
			'created_at'          => $now,
			'updated_at'          => $now,
		);

		$inserted = $wpdb->insert( $table, $data );
		if ( ! $inserted ) {
			$active = self::get_active_job( $user_id );
			if ( $active ) {
				return new WP_Error( 'mms_reset_already_queued', __( 'A password reset email is already queued or being processed for this account.', 'mms-membership' ) );
			}

			return new WP_Error( 'mms_reset_queue_failed', __( 'The reset email could not be queued. Please try again.', 'mms-membership' ) );
		}

		$job_id = (int) $wpdb->insert_id;
		self::log(
			$application_id,
			$job_id,
			'password_reset_queued',
			sprintf(
				/* translators: %s: member username */
				__( 'Password reset link queued for %s.', 'mms-membership' ),
				$user->user_login
			),
			(int) $requested_by
		);

		return $job_id;
	}

	public static function run( $limit = self::BATCH_LIMIT ) {
		global $wpdb;

		if ( get_transient( self::RUN_LOCK ) ) {
			return 0;
		}

		set_transient( self::RUN_LOCK, 1, self::LEASE_TTL );
		$sent = 0;

		try {
			$now = self::now();
			self::recover_expired_leases( $now );
			$limit = max( 1, min( 50, (int) $limit ) );

			for ( $i = 0; $i < $limit; $i++ ) {
				if ( (int) get_option( self::NEXT_SEND_OPTION, 0 ) > time() ) {
					break;
				}

				$job = self::claim_next( self::now() );
				if ( ! $job ) {
					break;
				}

				if ( self::process_job( $job ) ) {
					$sent++;
				}
			}
		} finally {
			delete_transient( self::RUN_LOCK );
		}

		return $sent;
	}

	public static function get( $job_id ) {
		global $wpdb;

		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $job_id ), ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	public static function get_active_job( $user_id ) {
		global $wpdb;

		$table = self::table();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE active_user_id = %d AND status IN ('queued', 'processing', 'retry_wait') ORDER BY id DESC LIMIT 1",
				(int) $user_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	public static function latest_for_user( $user_id ) {
		$jobs = self::latest_for_users( array( (int) $user_id ) );

		return isset( $jobs[ (int) $user_id ] ) ? $jobs[ (int) $user_id ] : null;
	}

	public static function latest_for_users( $user_ids ) {
		global $wpdb;

		$user_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $user_ids ) ) ) );
		if ( ! $user_ids ) {
			return array();
		}

		$table      = self::table();
		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		$rows       = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE user_id IN ({$placeholders}) ORDER BY id DESC", $user_ids ),
			ARRAY_A
		);
		$latest     = array();

		foreach ( (array) $rows as $row ) {
			$user_id = (int) $row['user_id'];
			if ( ! isset( $latest[ $user_id ] ) ) {
				$latest[ $user_id ] = $row;
			}
		}

		return $latest;
	}

	public static function last_sent_job( $user_id ) {
		global $wpdb;

		$table = self::table();
		$row   = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d AND status = 'sent' ORDER BY sent_at DESC, id DESC LIMIT 1", (int) $user_id ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	public static function status_counts() {
		global $wpdb;

		$table = self::table();
		$rows  = $wpdb->get_results( "SELECT status, COUNT(*) AS total FROM {$table} GROUP BY status", ARRAY_A );
		$counts = array_fill_keys( array( 'queued', 'processing', 'retry_wait', 'sent', 'dead', 'cancelled' ), 0 );

		foreach ( (array) $rows as $row ) {
			if ( isset( $counts[ $row['status'] ] ) ) {
				$counts[ $row['status'] ] = (int) $row['total'];
			}
		}

		return $counts;
	}

	public static function cancel( $job_id, $reason = 'cancelled' ) {
		global $wpdb;

		$job = self::get( $job_id );
		if ( ! $job || ! self::is_active_status( $job['status'] ) ) {
			return false;
		}

		$table = self::table();
		$now   = self::now();
		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'cancelled', active_user_id = NULL, lease_until = NULL, token_expires_at = NULL, finished_at = %s, updated_at = %s WHERE id = %d AND status IN ('queued', 'processing', 'retry_wait')",
				$now,
				$now,
				(int) $job_id
			)
		);

		if ( ! $changed ) {
			return false;
		}

		MMS_Members::clear_token( (int) $job['user_id'], (int) $job_id );
		self::log(
			(int) $job['application_id'],
			(int) $job_id,
			'password_reset_cancelled',
			sprintf( __( 'Password reset email cancelled (%s).', 'mms-membership' ), sanitize_key( $reason ) ),
			(int) $job['requested_by']
		);

		return true;
	}

	public static function cancel_for_user( $user_id, $reason = 'password_changed' ) {
		global $wpdb;

		$table = self::table();
		$ids   = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE user_id = %d AND status IN ('queued', 'processing', 'retry_wait')",
				(int) $user_id
			)
		);
		$cancelled = 0;

		foreach ( (array) $ids as $job_id ) {
			if ( self::cancel( $job_id, $reason ) ) {
				$cancelled++;
			}
		}

		return $cancelled;
	}

	public static function retry( $job_id ) {
		global $wpdb;

		$job = self::get( $job_id );
		if ( ! $job || ! in_array( $job['status'], array( 'dead', 'cancelled' ), true ) ) {
			return new WP_Error( 'mms_reset_retry_invalid', __( 'Only failed or cancelled reset emails can be retried.', 'mms-membership' ) );
		}

		$user = get_userdata( (int) $job['user_id'] );
		if ( ! $user || MMS_Members::is_staff_account( $user ) || ! is_email( $user->user_email ) ) {
			return new WP_Error( 'mms_reset_retry_invalid', __( 'The member account is no longer eligible for a reset email.', 'mms-membership' ) );
		}

		if ( self::get_active_job( (int) $job['user_id'] ) ) {
			return new WP_Error( 'mms_reset_already_queued', __( 'Another reset email is already active for this account.', 'mms-membership' ) );
		}

		$table = self::table();
		$now   = self::now();
		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'queued', active_user_id = %d, source = 'retry', requested_by = %d, attempts = 0, max_attempts = %d, available_at = %s, lease_until = NULL, cooldown_until = NULL, last_error_code = '', last_error_message = NULL, token_expires_at = NULL, sent_at = NULL, finished_at = NULL, updated_at = %s WHERE id = %d AND status IN ('dead', 'cancelled')",
				(int) $job['user_id'],
				get_current_user_id(),
				self::MAX_ATTEMPTS,
				$now,
				$now,
				(int) $job_id
			)
		);

		if ( ! $changed ) {
			return new WP_Error( 'mms_reset_retry_invalid', __( 'The reset email could not be retried.', 'mms-membership' ) );
		}

		self::log(
			(int) $job['application_id'],
			(int) $job_id,
			'password_reset_queued',
			__( 'Failed password reset email queued again.', 'mms-membership' ),
			get_current_user_id()
		);

		return (int) $job_id;
	}

	public static function status_label( $status ) {
		$labels = array(
			'queued'     => __( 'Queued', 'mms-membership' ),
			'processing' => __( 'Processing', 'mms-membership' ),
			'retry_wait' => __( 'Retry scheduled', 'mms-membership' ),
			'sent'       => __( 'Sent', 'mms-membership' ),
			'dead'       => __( 'Failed', 'mms-membership' ),
			'cancelled'  => __( 'Cancelled', 'mms-membership' ),
		);

		return isset( $labels[ $status ] ) ? $labels[ $status ] : ucwords( str_replace( '_', ' ', (string) $status ) );
	}

	public static function is_active_status( $status ) {
		return in_array( $status, array( 'queued', 'processing', 'retry_wait' ), true );
	}

	private static function claim_next( $now ) {
		global $wpdb;

		$table = self::table();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status IN ('queued', 'retry_wait') AND available_at <= %s AND (cooldown_until IS NULL OR cooldown_until <= %s) ORDER BY available_at ASC, id ASC LIMIT 1",
				$now,
				$now
			),
			ARRAY_A
		);

		if ( ! $row ) {
			return null;
		}

		$lease_until = self::mysql_timestamp( time() + self::LEASE_TTL );
		$changed     = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'processing', attempts = attempts + 1, lease_until = %s, updated_at = %s WHERE id = %d AND status = %s AND available_at <= %s",
				$lease_until,
				$now,
				(int) $row['id'],
				$row['status'],
				$now
			)
		);

		return $changed ? self::get( (int) $row['id'] ) : null;
	}

	private static function process_job( $job ) {
		$user = get_userdata( (int) $job['user_id'] );
		if ( ! $user || MMS_Members::is_staff_account( $user ) || ! is_email( $user->user_email ) ) {
			self::mark_dead( $job, 'account_invalid', __( 'The registered member account is no longer eligible for email.', 'mms-membership' ) );
			return false;
		}

		$last_sent = self::last_sent_job( (int) $user->ID );
		if ( $last_sent && (int) $last_sent['id'] !== (int) $job['id'] ) {
			$cooldown = (int) strtotime( $last_sent['sent_at'] ) + self::RECIPIENT_COOLDOWN;
			if ( $cooldown > time() ) {
				self::release_for_cooldown( $job, $cooldown );
				return false;
			}
		}

		update_option( self::NEXT_SEND_OPTION, time() + self::SEND_INTERVAL, false );

		try {
			$token = MMS_Members::issue_set_password_token( (int) $user->ID, (int) $job['id'] );
			$fresh = self::get( (int) $job['id'] );

			if ( '' === $token || ! $fresh || 'processing' !== $fresh['status'] ) {
				MMS_Members::clear_token( (int) $user->ID, (int) $job['id'] );
				return false;
			}

			global $wpdb;
			$wpdb->update(
				self::table(),
				array( 'token_expires_at' => self::mysql_timestamp( time() + MMS_Members::SETPW_TTL ), 'updated_at' => self::now() ),
				array( 'id' => (int) $job['id'] )
			);

			$reset_url = MMS_Members::set_password_url( (int) $user->ID, $token );
			$meta      = MMS_Applications::get_meta( (int) $job['application_id'] );
			$name      = ! empty( $meta['pic_name'] ) ? $meta['pic_name'] : ( ! empty( $meta['company_name'] ) ? $meta['company_name'] : $user->display_name );
			$reference = '';
			$application = MMS_Applications::get( (int) $job['application_id'] );
			if ( $application && ! empty( $application['reference'] ) ) {
				$reference = (string) $application['reference'];
			} elseif ( $job['application_id'] ) {
				$reference = '#' . (int) $job['application_id'];
			}

			$context = array(
				'name'         => $name,
				'company_name' => isset( $meta['company_name'] ) ? $meta['company_name'] : '',
				'reference'    => $reference,
				'username'     => $user->user_login,
				'reset_url'    => $reset_url,
				'expires_at'   => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), time() + MMS_Members::SETPW_TTL ),
			);

			$subject = MMS_Emails::subject( 'reset_link', $context );
			$message = MMS_Emails::body( 'reset_link', $context );
			$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
			$body    = '<!DOCTYPE html><html><body style="margin:0;padding:0;background:#f0f0f1;font-family:Arial,Helvetica,sans-serif;color:#1d2327;">'
				. '<div style="max-width:600px;margin:0 auto;padding:24px 12px;">'
				. '<div style="background:#ffffff;border-radius:6px;padding:32px;">'
				. '<div style="margin:0 0 16px;font-size:15px;line-height:1.55;">' . $message . '</div>'
				. '<p style="margin:0 0 20px;"><a href="' . esc_url( $reset_url ) . '" style="display:inline-block;padding:12px 22px;background:#0f4c5c;color:#ffffff;text-decoration:none;border-radius:4px;font-weight:600;">' . esc_html__( 'Choose a new password', 'mms-membership' ) . '</a></p>'
				. '<p style="margin:0 0 20px;font-size:13px;color:#646970;">' . esc_html__( 'This link can be used once and expires 72 hours after this email was prepared. If you did not request it, contact MACM.', 'mms-membership' ) . '</p>'
				. '<p style="margin:24px 0 0;font-size:13px;color:#646970;">' . esc_html( $site ) . '</p>'
				. '</div></div></body></html>';

			$sent = MMS_Emails::deliver( $user->user_email, $subject, $body );
		} catch ( Throwable $exception ) {
			$sent = false;
		}

		if ( $sent ) {
			self::mark_sent( $job );
			return true;
		}

		self::mark_failed( $job, 'mail_failed', __( 'The mail server did not accept the reset email.', 'mms-membership' ) );
		return false;
	}

	private static function mark_sent( $job ) {
		global $wpdb;

		$table   = self::table();
		$now     = self::now();
		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'sent', active_user_id = NULL, lease_until = NULL, cooldown_until = %s, sent_at = %s, finished_at = %s, updated_at = %s WHERE id = %d AND status = 'processing'",
				self::mysql_timestamp( time() + self::RECIPIENT_COOLDOWN ),
				$now,
				$now,
				$now,
				(int) $job['id']
			)
		);

		if ( $changed ) {
			self::log(
				(int) $job['application_id'],
				(int) $job['id'],
				'password_reset_sent',
				__( 'Password reset email accepted by the mail server.', 'mms-membership' ),
				0
			);
		}
	}

	private static function mark_failed( $job, $code, $message ) {
		global $wpdb;

		$attempts = (int) $job['attempts'];
		if ( $attempts >= (int) $job['max_attempts'] ) {
			self::mark_dead( $job, $code, $message );
			return;
		}

		$table = self::table();
		$now   = self::now();
		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'retry_wait', available_at = %s, lease_until = NULL, last_error_code = %s, last_error_message = %s, token_expires_at = NULL, updated_at = %s WHERE id = %d AND status = 'processing'",
				self::mysql_timestamp( time() + self::backoff( $attempts ) ),
				substr( sanitize_key( $code ), 0, 50 ),
				substr( sanitize_text_field( $message ), 0, 500 ),
				$now,
				(int) $job['id']
			)
		);

		if ( $changed ) {
			MMS_Members::clear_token( (int) $job['user_id'], (int) $job['id'] );
			self::log(
				(int) $job['application_id'],
				(int) $job['id'],
				'password_reset_retry',
				sprintf(
					/* translators: 1: attempt number, 2: maximum attempts */
					__( 'Password reset email attempt %1$d of %2$d failed; a retry was scheduled.', 'mms-membership' ),
					$attempts,
					(int) $job['max_attempts']
				),
				0
			);
		}
	}

	private static function mark_dead( $job, $code, $message ) {
		global $wpdb;

		$table = self::table();
		$now   = self::now();
		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'dead', active_user_id = NULL, lease_until = NULL, last_error_code = %s, last_error_message = %s, token_expires_at = NULL, finished_at = %s, updated_at = %s WHERE id = %d AND status = 'processing'",
				substr( sanitize_key( $code ), 0, 50 ),
				substr( sanitize_text_field( $message ), 0, 500 ),
				$now,
				$now,
				(int) $job['id']
			)
		);

		if ( $changed ) {
			MMS_Members::clear_token( (int) $job['user_id'], (int) $job['id'] );
			self::log(
				(int) $job['application_id'],
				(int) $job['id'],
				'password_reset_dead',
				sprintf( __( 'Password reset email failed permanently: %s', 'mms-membership' ), sanitize_text_field( $message ) ),
				0
			);
		}
	}

	private static function release_for_cooldown( $job, $cooldown ) {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table() . " SET status = 'queued', attempts = GREATEST(attempts - 1, 0), available_at = %s, cooldown_until = %s, lease_until = NULL, updated_at = %s WHERE id = %d AND status = 'processing'",
				self::mysql_timestamp( $cooldown ),
				self::mysql_timestamp( $cooldown ),
				self::now(),
				(int) $job['id']
			)
		);
	}

	private static function recover_expired_leases( $now ) {
		global $wpdb;

		$table = self::table();
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE status = 'processing' AND lease_until IS NOT NULL AND lease_until < %s ORDER BY id ASC LIMIT 100", $now ),
			ARRAY_A
		);

		foreach ( (array) $rows as $job ) {
			$dead = (int) $job['attempts'] >= (int) $job['max_attempts'];
			$status = $dead ? 'dead' : 'retry_wait';
			$changed = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET status = %s, available_at = %s, lease_until = NULL, last_error_code = 'lease_expired', last_error_message = %s, finished_at = %s, updated_at = %s WHERE id = %d AND status = 'processing' AND lease_until = %s",
					$status,
					self::mysql_timestamp( time() + ( $dead ? 0 : self::backoff( (int) $job['attempts'] ) ) ),
					__( 'A previous queue worker stopped before completing this email.', 'mms-membership' ),
					$dead ? $now : null,
					$now,
					(int) $job['id'],
					$job['lease_until']
				)
			);

			if ( $changed ) {
				MMS_Members::clear_token( (int) $job['user_id'], (int) $job['id'] );
				self::log(
					(int) $job['application_id'],
					(int) $job['id'],
					$dead ? 'password_reset_dead' : 'password_reset_retry',
					$dead ? __( 'Password reset email failed after an interrupted worker.', 'mms-membership' ) : __( 'Interrupted password reset email scheduled for retry.', 'mms-membership' ),
					0
				);
			}
		}
	}

	private static function backoff( $attempts ) {
		$minutes = array( 1, 5, 15, 60, 360 );
		$index   = min( max( 0, (int) $attempts - 1 ), count( $minutes ) - 1 );

		return ( $minutes[ $index ] * MINUTE_IN_SECONDS ) + random_int( 0, 30 );
	}

	private static function log( $application_id, $job_id, $action, $details, $user_id ) {
		if ( $application_id && class_exists( 'MMS_Applications' ) ) {
			MMS_Applications::log( (int) $application_id, $action, $details . ' [Queue #' . (int) $job_id . ']', (int) $user_id );
		}
	}

	private static function table() {
		return MMS_DB::table( self::TABLE_KEY );
	}

	private static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	private static function mysql_timestamp( $timestamp ) {
		return gmdate( 'Y-m-d H:i:s', (int) $timestamp );
	}
}
