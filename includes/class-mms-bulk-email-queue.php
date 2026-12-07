<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MMS_Bulk_Email_Queue {

	const CRON_HOOK     = 'mms_process_bulk_email_queue';
	const CRON_SCHEDULE = 'mms_every_minute';
	const RUN_LOCK      = 'mms_bulk_email_runner';
	const BATCH_LIMIT   = 5;
	const MAX_ATTEMPTS  = 5;
	const LEASE_TTL     = 600;

	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'add_schedule' ) );
		self::schedule();
	}

	public static function add_schedule( $schedules ) {
		if ( ! isset( $schedules[ self::CRON_SCHEDULE ] ) ) {
			$schedules[ self::CRON_SCHEDULE ] = array(
				'interval' => 60,
				'display'  => __( 'Every minute (MMS email queues)', 'mms-membership' ),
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

	public static function run( $limit = self::BATCH_LIMIT ) {
		global $wpdb;

		$lock = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::RUN_LOCK ) );
		if ( ! $lock ) {
			return 0;
		}

		$sent = 0;

		try {
			$now      = self::now();
			$campaign = self::active_campaign();

			if ( ! $campaign ) {
				return 0;
			}

			self::recover_expired_leases( $now );
			$limit = max( 1, min( 20, (int) $limit ) );

			$wpdb->query(
				$wpdb->prepare(
					'UPDATE ' . self::campaign_table() . " SET status = 'sending', updated_at = %s WHERE id = %d AND status = 'queued'",
					$now,
					(int) $campaign['id']
				)
			);

			for ( $i = 0; $i < $limit; $i++ ) {
				$job = self::claim_next( (int) $campaign['id'], self::now() );

				if ( ! $job ) {
					break;
				}

				if ( self::process_job( $job ) ) {
					$sent++;
				}
			}

			self::finalize_campaign( (int) $campaign['id'] );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::RUN_LOCK ) );
		}

		return $sent;
	}

	private static function active_campaign() {
		global $wpdb;

		$table = self::campaign_table();

		return $wpdb->get_row(
			"SELECT * FROM {$table} WHERE status IN ('queued', 'sending') ORDER BY id ASC LIMIT 1",
			ARRAY_A
		);
	}

	private static function recover_expired_leases( $now ) {
		global $wpdb;

		$table = self::recipient_table();
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'retry_wait', lease_until = NULL, available_at = %s, last_error_code = 'lease_expired', last_error_message = %s, updated_at = %s WHERE status = 'processing' AND lease_until IS NOT NULL AND lease_until < %s",
				$now,
				__( 'The previous mail attempt was interrupted.', 'mms-membership' ),
				$now,
				$now
			)
		);
	}

	private static function claim_next( $campaign_id, $now ) {
		global $wpdb;

		$table = self::recipient_table();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE campaign_id = %d AND is_test = 0 AND status IN ('queued', 'retry_wait') AND available_at <= %s ORDER BY available_at ASC, id ASC LIMIT 1",
				$campaign_id,
				$now
			),
			ARRAY_A
		);

		if ( ! $row ) {
			return null;
		}

		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'processing', attempts = attempts + 1, lease_until = %s, updated_at = %s WHERE id = %d AND status = %s AND available_at <= %s",
				self::mysql_timestamp( time() + self::LEASE_TTL ),
				$now,
				(int) $row['id'],
				$row['status'],
				$now
			)
		);

		return $changed ? self::get_recipient( (int) $row['id'] ) : null;
	}

	private static function process_job( $job ) {
		$campaign = MMS_Bulk_Email::get_campaign( (int) $job['campaign_id'] );

		if ( ! $campaign || ! in_array( $campaign['status'], array( 'queued', 'sending' ), true ) ) {
			self::mark_dead( $job, 'campaign_inactive', __( 'The campaign is no longer active.', 'mms-membership' ) );
			return false;
		}

		if ( ! is_email( $job['email'] ) ) {
			self::mark_dead( $job, 'invalid_email', __( 'The recipient email is not valid.', 'mms-membership' ) );
			return false;
		}

		if ( (int) $job['user_id'] > 0 ) {
			$user = get_userdata( (int) $job['user_id'] );

			if ( ! $user || MMS_Members::is_staff_account( $user ) ) {
				self::mark_dead( $job, 'account_invalid', __( 'The member account is no longer eligible for email.', 'mms-membership' ) );
				return false;
			}

			if ( strtolower( $user->user_email ) !== strtolower( $job['email'] ) ) {
				self::mark_dead( $job, 'email_changed', __( 'The registered account email has changed.', 'mms-membership' ) );
				return false;
			}
		}

		$message = MMS_Bulk_Email::build_message( $campaign, $job );

		if ( is_wp_error( $message ) ) {
			self::mark_dead( $job, $message->get_error_code(), $message->get_error_message() );
			return false;
		}

		try {
			$sent = MMS_Emails::deliver( $job['email'], $message['subject'], $message['body'], $message['headers'] );
		} catch ( Throwable $exception ) {
			$sent = false;
		}

		if ( $sent ) {
			self::mark_sent( $job );
			return true;
		}

		self::mark_failed( $job, 'mail_failed', __( 'The mail server did not accept the email.', 'mms-membership' ) );
		return false;
	}

	private static function mark_sent( $job ) {
		global $wpdb;

		$table = self::recipient_table();
		$now   = self::now();
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'sent', lease_until = NULL, sent_at = %s, finished_at = %s, updated_at = %s WHERE id = %d AND status = 'processing'",
				$now,
				$now,
				$now,
				(int) $job['id']
			)
		);
	}

	private static function mark_failed( $job, $code, $message ) {
		if ( (int) $job['attempts'] >= (int) $job['max_attempts'] ) {
			self::mark_dead( $job, $code, $message );
			return;
		}

		global $wpdb;

		$table = self::recipient_table();
		$now   = self::now();
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'retry_wait', lease_until = NULL, available_at = %s, last_error_code = %s, last_error_message = %s, updated_at = %s WHERE id = %d AND status = 'processing'",
				self::mysql_timestamp( time() + self::backoff( (int) $job['attempts'] ) ),
				substr( sanitize_key( $code ), 0, 50 ),
				substr( sanitize_text_field( $message ), 0, 500 ),
				$now,
				(int) $job['id']
			)
		);
	}

	private static function mark_dead( $job, $code, $message ) {
		global $wpdb;

		$table = self::recipient_table();
		$now   = self::now();
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'dead', lease_until = NULL, last_error_code = %s, last_error_message = %s, finished_at = %s, updated_at = %s WHERE id = %d AND status = 'processing'",
				substr( sanitize_key( $code ), 0, 50 ),
				substr( sanitize_text_field( $message ), 0, 500 ),
				$now,
				$now,
				(int) $job['id']
			)
		);
	}

	private static function finalize_campaign( $campaign_id ) {
		$counts = self::recipient_counts( $campaign_id );
		$active = $counts['queued'] + $counts['processing'] + $counts['retry_wait'];

		if ( $active > 0 ) {
			return;
		}

		$status = 'completed';
		if ( $counts['dead'] > 0 ) {
			$status = $counts['sent'] > 0 ? 'partial' : 'failed';
		}

		global $wpdb;
		$now = self::now();
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::campaign_table() . " SET status = %s, finished_at = %s, updated_at = %s WHERE id = %d AND status IN ('queued', 'sending')",
				$status,
				$now,
				$now,
				$campaign_id
			)
		);

		if ( 'cancelled' !== $status ) {
			MMS_Bulk_Email::log( 'bulk_email_finished', sprintf( 'Bulk email campaign #%d finished with status %s.', $campaign_id, $status ) );
		}
	}

	public static function cancel_campaign( $campaign_id ) {
		global $wpdb;

		$campaign = MMS_Bulk_Email::get_campaign( (int) $campaign_id );

		if ( ! $campaign || ! in_array( $campaign['status'], array( 'queued', 'sending' ), true ) ) {
			return false;
		}

		$now = self::now();
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::campaign_table() . " SET status = 'cancelled', finished_at = %s, updated_at = %s WHERE id = %d AND status IN ('queued', 'sending')",
				$now,
				$now,
				(int) $campaign_id
			)
		);
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::recipient_table() . " SET status = 'cancelled', lease_until = NULL, last_error_code = 'campaign_cancelled', finished_at = %s, updated_at = %s WHERE campaign_id = %d AND status IN ('queued', 'processing', 'retry_wait')",
				$now,
				$now,
				(int) $campaign_id
			)
		);

		MMS_Bulk_Email::log( 'bulk_email_cancelled', sprintf( 'Bulk email campaign #%d cancelled.', (int) $campaign_id ) );
		return true;
	}

	public static function retry_failed( $campaign_id ) {
		global $wpdb;

		$lock = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', 'mms_bulk_email_queue' ) );
		if ( ! $lock ) {
			return new WP_Error( 'mms_bulk_retry_busy', __( 'Another campaign is being queued. Try again.', 'mms-membership' ) );
		}

		try {
		$campaign = MMS_Bulk_Email::get_campaign( (int) $campaign_id );

		if ( ! $campaign || ! in_array( $campaign['status'], array( 'partial', 'failed' ), true ) ) {
			return new WP_Error( 'mms_bulk_retry_invalid', __( 'Only failed recipients from a finished campaign can be retried.', 'mms-membership' ) );
		}

		$active_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::campaign_table() . " WHERE status IN ('queued', 'sending') ORDER BY id ASC LIMIT 1" ) );
		if ( $active_id && $active_id !== (int) $campaign_id ) {
			return new WP_Error( 'mms_bulk_retry_busy', __( 'Finish or cancel the active campaign before retrying another campaign.', 'mms-membership' ) );
		}

		$dead = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::recipient_table() . " WHERE campaign_id = %d AND status = 'dead'", (int) $campaign_id ) );
		if ( ! $dead ) {
			return new WP_Error( 'mms_bulk_retry_empty', __( 'This campaign has no failed recipients to retry.', 'mms-membership' ) );
		}

		$now = self::now();
		$wpdb->query( 'START TRANSACTION' );
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::recipient_table() . " SET status = 'queued', attempts = 0, lease_until = NULL, available_at = %s, last_error_code = '', last_error_message = NULL, finished_at = NULL, updated_at = %s WHERE campaign_id = %d AND status = 'dead'",
				$now,
				$now,
				(int) $campaign_id
			)
		);
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::campaign_table() . " SET status = 'queued', finished_at = NULL, updated_at = %s WHERE id = %d AND status IN ('partial', 'failed')",
				$now,
				(int) $campaign_id
			)
		);

		if ( ! $updated ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'mms_bulk_retry_invalid', __( 'The campaign changed before the retry could be queued.', 'mms-membership' ) );
		}

		$wpdb->query( 'COMMIT' );
		return true;
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'mms_bulk_email_queue' ) );
		}
	}

	public static function recipient_counts( $campaign_id ) {
		global $wpdb;

		$table = self::recipient_table();
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT status, COUNT(*) AS total FROM {$table} WHERE campaign_id = %d GROUP BY status", (int) $campaign_id ),
			ARRAY_A
		);
		$counts = array_fill_keys( array( 'queued', 'processing', 'retry_wait', 'sent', 'dead', 'cancelled' ), 0 );

		foreach ( $rows as $row ) {
			if ( isset( $counts[ $row['status'] ] ) ) {
				$counts[ $row['status'] ] = (int) $row['total'];
			}
		}

		return $counts;
	}

	public static function status_label( $status ) {
		$labels = array(
			'draft'     => __( 'Draft', 'mms-membership' ),
			'queued'    => __( 'Queued', 'mms-membership' ),
			'sending'   => __( 'Sending', 'mms-membership' ),
			'completed' => __( 'Completed', 'mms-membership' ),
			'partial'   => __( 'Partially failed', 'mms-membership' ),
			'failed'    => __( 'Failed', 'mms-membership' ),
			'cancelled' => __( 'Cancelled', 'mms-membership' ),
		);

		return isset( $labels[ $status ] ) ? $labels[ $status ] : ucwords( str_replace( '_', ' ', (string) $status ) );
	}

	public static function recipient_status_label( $status ) {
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

	private static function get_recipient( $recipient_id ) {
		global $wpdb;

		$table = self::recipient_table();

		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $recipient_id ),
			ARRAY_A
		);
	}

	private static function backoff( $attempt ) {
		$delays = array( 1, 5, 15, 60, 360 );
		$index  = max( 0, min( count( $delays ) - 1, $attempt - 1 ) );

		return ( $delays[ $index ] * MINUTE_IN_SECONDS ) + wp_rand( 0, 30 );
	}

	private static function campaign_table() {
		return MMS_DB::table( MMS_DB::BULK_EMAIL_CAMPAIGNS );
	}

	private static function recipient_table() {
		return MMS_DB::table( MMS_DB::BULK_EMAIL_RECIPIENTS );
	}

	private static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	private static function mysql_timestamp( $timestamp ) {
		return gmdate( 'Y-m-d H:i:s', (int) $timestamp );
	}
}
