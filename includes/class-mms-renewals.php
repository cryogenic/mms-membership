<?php
/**
 * Daily expiry checks and renewal reminders.
 *
 * @package MMS_Membership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MMS_Renewals
 */
class MMS_Renewals {

	const CRON_HOOK = 'mms_daily_expiry_check';
	const LOCK_KEY  = 'mms_expiry_lock';

	const REMINDER_DAYS     = array( 0, 7, 14, 30 );
	const MANUAL_COOLDOWN   = 3600;
	const MANUAL_TRANSIENT  = 'mms_manual_reminder_';

	/**
	 * Send one reminder on demand from the admin Renewals screen.
	 *
	 * Returns a status slug: sent, failed, paused, no_email, cooldown,
	 * not_due or invalid. The global email guardrail always wins.
	 *
	 * @param int $application_id Application ID.
	 * @return array{status:string,days:int,expired:bool}
	 */
	public static function send_manual( $application_id ) {
		$application = MMS_Applications::get( (int) $application_id );
		$result      = array(
			'status'  => 'invalid',
			'days'    => 0,
			'expired' => false,
		);

		if ( ! $application ) {
			return $result;
		}

		$status = (string) $application['status'];
		if ( ! in_array( $status, array( MMS_Status::ACTIVE, MMS_Status::EXPIRED ), true ) || ! empty( $application['archived_at'] ) ) {
			return $result;
		}

		if ( MMS_Emails::is_paused() ) {
			$result['status'] = 'paused';
			return $result;
		}

		$meta = MMS_Applications::get_meta( $application['id'] );
		if ( ! self::contact_email( $meta ) ) {
			$result['status'] = 'no_email';
			return $result;
		}

		$cooldown_key = self::MANUAL_TRANSIENT . (int) $application['id'];
		if ( get_transient( $cooldown_key ) ) {
			$result['status'] = 'cooldown';
			return $result;
		}

		$days    = self::days_left( $application['expires_at'] );
		$expired = MMS_Status::EXPIRED === $status || ( null !== $days && $days < 0 );

		if ( $expired ) {
			$result['days']    = 0;
			$result['expired'] = true;
		} else {
			if ( null === $days || $days > 30 ) {
				$result['status'] = 'not_due';
				return $result;
			}

			$result['days'] = (int) $days;
		}

		$threshold = $expired ? 0 : self::threshold_for( $result['days'] );
		$sent      = self::send_notice( $application, $result['days'], (int) $threshold, $expired, 'manual' );

		if ( $sent ) {
			set_transient( $cooldown_key, 1, self::MANUAL_COOLDOWN );
			$result['status'] = 'sent';
		} else {
			$result['status'] = 'failed';
		}

		return $result;
	}

	/**
	 * Whether a manual reminder was sent recently for an application.
	 *
	 * @param int $application_id Application ID.
	 * @return bool
	 */
	public static function manual_cooldown_active( $application_id ) {
		return (bool) get_transient( self::MANUAL_TRANSIENT . (int) $application_id );
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ), 20 );
	}

	/**
	 * Schedule the daily expiry check when it is not already scheduled.
	 *
	 * @return void
	 */
	public static function schedule() {
		if ( wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}

		$tz   = wp_timezone();
		$next = new DateTimeImmutable( 'today 02:00', $tz );

		if ( $next->getTimestamp() <= time() ) {
			$next = $next->modify( '+1 day' );
		}

		wp_schedule_event( $next->getTimestamp(), 'daily', self::CRON_HOOK );
	}

	/**
	 * Remove the scheduled event.
	 *
	 * @return void
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		delete_transient( self::LOCK_KEY );
	}

	/**
	 * Run reminders, then expire memberships whose end date has passed.
	 *
	 * @return void
	 */
	public static function run() {
		if ( get_transient( self::LOCK_KEY ) ) {
			return;
		}

		set_transient( self::LOCK_KEY, 1, 15 * MINUTE_IN_SECONDS );

		if ( class_exists( 'MMS_Install' ) ) {
			MMS_Install::maybe_upgrade();
		}

		self::send_reminders();
		self::expire_memberships();

		delete_transient( self::LOCK_KEY );
	}

	/**
	 * Send the 30/14/7/0-day reminders for active memberships.
	 *
	 * @return void
	 */
	private static function send_reminders() {
		global $wpdb;

		$now   = current_time( 'mysql' );
		$until = ( new DateTimeImmutable( 'now', wp_timezone() ) )->modify( '+31 days' )->format( 'Y-m-d H:i:s' );
		$table = MMS_DB::table( MMS_DB::APPLICATION );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = %s AND expires_at IS NOT NULL AND expires_at > %s AND expires_at <= %s ORDER BY expires_at ASC",
				MMS_Status::ACTIVE,
				$now,
				$until
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return;
		}

		foreach ( $rows as $application ) {
			$days = self::days_left( $application['expires_at'] );
			if ( null === $days || $days < 0 || $days > 30 ) {
				continue;
			}

			$threshold = self::threshold_for( $days );
			if ( null === $threshold ) {
				continue;
			}

			$action = 'expiry_reminder_' . $threshold;
			if ( self::reminder_logged( $application, $action ) ) {
				continue;
			}

			if ( self::has_open_renewal( $application['id'] ) ) {
				continue;
			}

			self::send_notice( $application, $days, $threshold, false );
		}
	}

	/**
	 * Mark active memberships as expired once their end date has passed.
	 *
	 * @return void
	 */
	private static function expire_memberships() {
		global $wpdb;

		$table = MMS_DB::table( MMS_DB::APPLICATION );
		$now   = current_time( 'mysql' );
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = %s AND expires_at IS NOT NULL AND expires_at <= %s ORDER BY expires_at ASC",
				MMS_Status::ACTIVE,
				$now
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return;
		}

		foreach ( $rows as $application ) {
			$updated = $wpdb->query( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->prepare(
					"UPDATE {$table} SET status = %s, updated_at = %s WHERE id = %d AND status = %s",
					MMS_Status::EXPIRED,
					$now,
					(int) $application['id'],
					MMS_Status::ACTIVE
				)
			);

			if ( ! $updated ) {
				continue;
			}

			MMS_Applications::log(
				$application['id'],
				'membership_expired',
				sprintf(
					/* translators: 1: membership number, 2: expiry date */
					__( 'Membership %1$s expired on %2$s.', 'mms-membership' ),
					! empty( $application['membership_no'] ) ? $application['membership_no'] : '—',
					mysql2date( get_option( 'date_format' ), $application['expires_at'] )
				)
			);

			if ( ! self::reminder_logged( $application, 'expiry_reminder_0' ) ) {
				self::send_notice( $application, 0, 0, true );
			}
		}
	}

	/**
	 * Calendar-day difference between today and an expiry date.
	 *
	 * @param string $expires_at MySQL datetime.
	 * @return int|null
	 */
	private static function days_left( $expires_at ) {
		$tz     = wp_timezone();
		$expiry = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', (string) $expires_at, $tz );

		if ( ! $expiry ) {
			return null;
		}

		$today = new DateTimeImmutable( 'today', $tz );

		return (int) $today->diff( $expiry->setTime( 0, 0, 0 ) )->format( '%r%a' );
	}

	/**
	 * Reminder bucket for a number of days left.
	 *
	 * @param int $days Days until expiry.
	 * @return int|null
	 */
	private static function threshold_for( $days ) {
		foreach ( self::REMINDER_DAYS as $threshold ) {
			if ( $days <= $threshold ) {
				return $threshold;
			}
		}

		return null;
	}

	/**
	 * Whether a reminder was already sent during the current membership term.
	 *
	 * @param array  $application Application row.
	 * @param string $action      Activity action.
	 * @return bool
	 */
	private static function reminder_logged( $application, $action ) {
		global $wpdb;

		$since = ! empty( $application['started_at'] ) ? $application['started_at'] : $application['created_at'];
		if ( ! $since ) {
			return false;
		}

		$table = MMS_DB::table( MMS_DB::ACTIVITY_LOG );
		$found = $wpdb->get_var( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare(
				"SELECT 1 FROM {$table} WHERE application_id = %d AND action = %s AND created_at >= %s LIMIT 1",
				(int) $application['id'],
				$action,
				$since
			)
		);

		return ! empty( $found );
	}

	/**
	 * Whether a renewal bill is still open.
	 *
	 * @param int $application_id Application ID.
	 * @return bool
	 */
	private static function has_open_renewal( $application_id ) {
		global $wpdb;

		$table  = MMS_DB::table( MMS_DB::PAYMENT );
		$cutoff = ( new DateTimeImmutable( 'now', wp_timezone() ) )->modify( '-7 days' )->format( 'Y-m-d H:i:s' );
		$found  = $wpdb->get_var( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare(
				"SELECT 1 FROM {$table} WHERE application_id = %d AND kind = 'renewal' AND status = 'pending' AND provider_ref <> '' AND created_at >= %s LIMIT 1",
				(int) $application_id,
				$cutoff
			)
		);

		return ! empty( $found );
	}

	/**
	 * Email a renewal reminder or an expiry notice.
	 *
	 * @param array  $application Application row.
	 * @param int    $days        Days until expiry (0 once expired).
	 * @param int    $threshold   Reminder bucket.
	 * @param bool   $expired     Whether the membership has just expired.
	 * @param string $context     'auto' (cron) or 'manual' (admin).
	 * @return bool
	 */
	private static function send_notice( $application, $days, $threshold, $expired, $context = 'auto' ) {
		$meta  = MMS_Applications::get_meta( $application['id'] );
		$email = self::contact_email( $meta );
		$no    = ! empty( $application['membership_no'] ) ? $application['membership_no'] : '';

		if ( ! $email ) {
			return false;
		}

		$company    = isset( $meta['company_name'] ) ? $meta['company_name'] : '';
		$expiry     = mysql2date( get_option( 'date_format' ), $application['expires_at'] );
		$portal     = MMS_Members::portal_url();
		$renew_link = '<a href="' . esc_url( $portal ) . '" style="display:inline-block;padding:10px 20px;background:#0f4c5c;color:#fff;text-decoration:none;border-radius:4px;">' . esc_html__( 'Renew membership', 'mms-membership' ) . '</a>';

		if ( $expired ) {
			$heading   = __( 'Your membership has expired', 'mms-membership' );
			$days_text = '';
		} elseif ( 0 === $days ) {
			$heading   = __( 'Your membership expires today', 'mms-membership' );
			$days_text = __( 'today', 'mms-membership' );
		} else {
			$heading = __( 'Membership renewal reminder', 'mms-membership' );
			/* translators: %d: days until expiry */
			$days_text = sprintf( __( 'in %d days', 'mms-membership' ), (int) $days );
		}

		$type       = MMS_Membership_Types::get_type( $application['membership_type'] );
		$type_label = $type ? $type['label'] : $application['membership_type'];

		$template = $expired ? 'renewal_expired' : 'renewal_reminder';
		$args     = array(
			'name'            => isset( $meta['pic_name'] ) && '' !== $meta['pic_name'] ? $meta['pic_name'] : $company,
			'company_name'    => $company,
			'reference'       => isset( $application['reference'] ) ? $application['reference'] : '',
			'membership_type' => $type_label,
			'membership_no'   => $no,
			'expiry_date'     => $expiry,
			'days_left'       => (string) (int) $days,
			'days_text'       => $days_text,
		);

		$subject = MMS_Emails::subject( $template, $args );

		$rows = array(
			__( 'Membership number', 'mms-membership' ) => $no,
			__( 'Membership type', 'mms-membership' )   => $type_label,
			__( 'Expiry date', 'mms-membership' )       => $expiry,
		);

		$table = '';
		foreach ( $rows as $label => $value ) {
			$table .= '<tr><td style="padding:8px 12px;border-bottom:1px solid #e5e5e5;color:#50575e;">' . esc_html( $label ) . '</td>'
				. '<td style="padding:8px 12px;border-bottom:1px solid #e5e5e5;font-weight:600;">' . esc_html( $value ) . '</td></tr>';
		}

		$body = '<div style="font-family:Arial,Helvetica,sans-serif;max-width:600px;margin:0 auto;color:#1d2327;">'
			. '<h2 style="color:#0f4c5c;">' . esc_html( $heading ) . '</h2>'
			. '<div style="margin:0 0 16px;font-size:15px;line-height:1.55;">' . MMS_Emails::body( $template, $args ) . '</div>'
			. '<table style="width:100%;border-collapse:collapse;font-size:14px;margin:16px 0;">' . $table . '</table>'
			. '<p>' . $renew_link . '</p>'
			. '<p style="font-size:13px;color:#646970;">' . esc_html__( 'You can renew from the member dashboard. If you have already renewed, please ignore this message.', 'mms-membership' ) . '</p>'
			. '</div>';

		$sent = wp_mail( $email, $subject, $body, array( 'Content-Type: text/html; charset=UTF-8' ) );
		$manual = 'manual' === $context;
		$log    = $manual ? 'renewal_reminder_manual' : 'expiry_reminder_' . (int) $threshold;

		if ( $sent ) {
			if ( $manual ) {
				$details = $expired
					? sprintf(
						/* translators: %s: recipient email */
						__( 'Manual expiry reminder sent to %s.', 'mms-membership' ),
						$email
					)
					: sprintf(
						/* translators: 1: days, 2: recipient email */
						__( 'Manual %1$d-day renewal reminder sent to %2$s.', 'mms-membership' ),
						(int) $days,
						$email
					);
			} else {
				$details = $expired
					? sprintf(
						/* translators: %s: recipient email */
						__( 'Expiry notice sent to %s.', 'mms-membership' ),
						$email
					)
					: sprintf(
						/* translators: 1: days, 2: recipient email */
						__( '%1$d-day renewal reminder sent to %2$s.', 'mms-membership' ),
						(int) $days,
						$email
					);
			}

			MMS_Applications::log( $application['id'], $log, $details );
		} else {
			MMS_Applications::log(
				$application['id'],
				'email_failed',
				__( 'A renewal reminder could not be sent — check the site mail configuration.', 'mms-membership' )
			);
		}

		return $sent;
	}

	/**
	 * Prefer the Person In Charge email, falling back to the company email.
	 *
	 * @param array $meta Application meta row.
	 * @return string
	 */
	private static function contact_email( $meta ) {
		foreach ( array( 'pic_email', 'company_email' ) as $key ) {
			$email = isset( $meta[ $key ] ) ? trim( (string) $meta[ $key ] ) : '';
			if ( '' !== $email && is_email( $email ) ) {
				return $email;
			}
		}

		return '';
	}
}
