<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MMS_Bulk_Email {

	const OPTION       = 'mms_settings';
	const CAPABILITY   = 'mms_manage_bulk_email';
	const TEST_THROTTLE = 'mms_bulk_email_test_';

	public static function settings() {
		$settings = get_option( self::OPTION, array() );
		$stored   = is_array( $settings ) && isset( $settings['bulk_email'] ) && is_array( $settings['bulk_email'] ) ? $settings['bulk_email'] : array();

		return array(
			'sender_email'  => ! empty( $stored['sender_email'] ) && is_email( $stored['sender_email'] ) ? sanitize_email( $stored['sender_email'] ) : 'webadmin@macm.my',
			'reply_to_email' => ! empty( $stored['reply_to_email'] ) && is_email( $stored['reply_to_email'] ) ? sanitize_email( $stored['reply_to_email'] ) : 'admin@macm.my',
		);
	}

	public static function save_settings( $sender_email, $reply_to_email ) {
		$sender_email  = sanitize_email( $sender_email );
		$reply_to_email = sanitize_email( $reply_to_email );

		if ( ! is_email( $sender_email ) || ! is_email( $reply_to_email ) ) {
			return new WP_Error( 'mms_bulk_invalid_sender', __( 'Enter a valid sender and reply-to email address.', 'mms-membership' ) );
		}

		$settings = get_option( self::OPTION, array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		$settings['bulk_email'] = array(
			'sender_email'  => $sender_email,
			'reply_to_email' => $reply_to_email,
		);

		update_option( self::OPTION, $settings, false );
		return true;
	}

	public static function save_draft( $data, $campaign_id = 0 ) {
		$subject = self::clean_subject( isset( $data['subject'] ) ? $data['subject'] : '' );
		$body    = self::clean_body( isset( $data['body'] ) ? $data['body'] : '' );

		if ( '' === $subject || '' === $body ) {
			return new WP_Error( 'mms_bulk_invalid_message', __( 'A subject and message are required.', 'mms-membership' ) );
		}

		$defaults = self::settings();
		$sender   = isset( $data['sender_email'] ) && '' !== trim( (string) $data['sender_email'] ) ? sanitize_email( $data['sender_email'] ) : $defaults['sender_email'];
		$reply_to = isset( $data['reply_to_email'] ) && '' !== trim( (string) $data['reply_to_email'] ) ? sanitize_email( $data['reply_to_email'] ) : $defaults['reply_to_email'];

		if ( ! is_email( $sender ) || ! is_email( $reply_to ) ) {
			return new WP_Error( 'mms_bulk_invalid_sender', __( 'Enter a valid sender and reply-to email address.', 'mms-membership' ) );
		}

		$audience = self::sanitize_audience( isset( $data['audience'] ) ? $data['audience'] : array() );
		$now      = self::now();
		$user_id  = get_current_user_id();

		global $wpdb;
		$table = self::campaign_table();

		if ( $campaign_id ) {
			$campaign = self::get_campaign( (int) $campaign_id );

			if ( ! $campaign || 'draft' !== $campaign['status'] ) {
				return new WP_Error( 'mms_bulk_draft_invalid', __( 'Only an unsent draft can be edited.', 'mms-membership' ) );
			}

			$wpdb->update(
				$table,
				array(
					'subject'       => $subject,
					'body'          => $body,
					'sender_email'  => $sender,
					'reply_to_email' => $reply_to,
					'audience'      => wp_json_encode( $audience ),
					'updated_by'    => $user_id,
					'updated_at'    => $now,
				),
				array( 'id' => (int) $campaign_id )
			);

			return (int) $campaign_id;
		}

		$key = isset( $data['campaign_key'] ) ? sanitize_text_field( $data['campaign_key'] ) : '';
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $key ) ) {
			$key = bin2hex( random_bytes( 32 ) );
		}

		$existing = self::get_campaign_by_key( $key );
		if ( $existing ) {
			return (int) $existing['id'];
		}

		$inserted = $wpdb->insert(
			$table,
			array(
				'campaign_key'  => $key,
				'subject'       => $subject,
				'body'          => $body,
				'sender_email'  => $sender,
				'reply_to_email' => $reply_to,
				'audience'      => wp_json_encode( $audience ),
				'status'        => 'draft',
				'created_by'    => $user_id,
				'updated_by'    => $user_id,
				'created_at'    => $now,
				'updated_at'    => $now,
			)
		);

		return $inserted ? (int) $wpdb->insert_id : new WP_Error( 'mms_bulk_draft_failed', __( 'The draft could not be saved.', 'mms-membership' ) );
	}

	public static function queue_campaign( $campaign_id ) {
		global $wpdb;

		$lock = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', 'mms_bulk_email_queue' ) );
		if ( ! $lock ) {
			return new WP_Error( 'mms_bulk_campaign_active', __( 'Another bulk email campaign is being queued. Try again.', 'mms-membership' ) );
		}

		try {
		$campaign = self::get_campaign( (int) $campaign_id );

		if ( ! $campaign || 'draft' !== $campaign['status'] ) {
			return new WP_Error( 'mms_bulk_queue_invalid', __( 'Only an unsent draft can be queued.', 'mms-membership' ) );
		}

		$active = $wpdb->get_var( "SELECT id FROM " . self::campaign_table() . " WHERE status IN ('queued', 'sending') ORDER BY id ASC LIMIT 1" );
		if ( $active ) {
			return new WP_Error( 'mms_bulk_campaign_active', __( 'Another bulk email campaign is already queued or sending.', 'mms-membership' ) );
		}

		$settings = self::settings();
		$sender   = ! empty( $campaign['sender_email'] ) && is_email( $campaign['sender_email'] ) ? sanitize_email( $campaign['sender_email'] ) : $settings['sender_email'];
		$reply_to = ! empty( $campaign['reply_to_email'] ) && is_email( $campaign['reply_to_email'] ) ? sanitize_email( $campaign['reply_to_email'] ) : $settings['reply_to_email'];
		$report   = self::recipient_report( self::decode_json( $campaign['audience'] ) );

		if ( empty( $report['recipients'] ) ) {
			return new WP_Error( 'mms_bulk_no_recipients', __( 'No eligible recipients match this audience.', 'mms-membership' ) );
		}

		$now      = self::now();
		$audience = self::decode_json( $campaign['audience'] );
		$audience['excluded'] = $report['excluded'];
		$audience['snapshot_at'] = $now;

		$wpdb->query( 'START TRANSACTION' );

		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::campaign_table() . " SET status = 'queued', sender_email = %s, reply_to_email = %s, audience = %s, total_recipients = %d, queued_at = %s, updated_by = %d, updated_at = %s WHERE id = %d AND status = 'draft'",
				$sender,
				$reply_to,
				wp_json_encode( $audience ),
				count( $report['recipients'] ),
				$now,
				get_current_user_id(),
				$now,
				(int) $campaign_id
			)
		);

		if ( ! $updated ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'mms_bulk_queue_failed', __( 'The campaign could not be queued.', 'mms-membership' ) );
		}

		$rows = array();
		foreach ( $report['recipients'] as $index => $recipient ) {
			$rows[] = array(
				'campaign_id'      => (int) $campaign_id,
				'job_key'          => bin2hex( random_bytes( 32 ) ),
				'is_test'          => 0,
				'user_id'          => (int) $recipient['user_id'],
				'email'            => $recipient['email'],
				'name'             => $recipient['name'],
				'company_name'     => $recipient['company_name'],
				'reference'        => $recipient['reference'],
				'context'          => wp_json_encode( $recipient['context'] ),
				'status'           => 'queued',
				'attempts'         => 0,
				'max_attempts'     => MMS_Bulk_Email_Queue::MAX_ATTEMPTS,
				'available_at'     => self::mysql_timestamp( time() + ( $index * 12 ) ),
				'created_at'       => $now,
				'updated_at'       => $now,
			);

			if ( count( $rows ) >= 200 ) {
				if ( ! self::insert_recipients( $rows ) ) {
					$wpdb->query( 'ROLLBACK' );
					return new WP_Error( 'mms_bulk_queue_failed', __( 'The recipient queue could not be created.', 'mms-membership' ) );
				}
				$rows = array();
			}
		}

		if ( $rows && ! self::insert_recipients( $rows ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'mms_bulk_queue_failed', __( 'The recipient queue could not be created.', 'mms-membership' ) );
		}

		$wpdb->query( 'COMMIT' );
		self::log( 'bulk_email_queued', sprintf( 'Bulk email campaign #%d queued for %d recipients.', (int) $campaign_id, count( $report['recipients'] ) ) );

		return array(
			'campaign_id' => (int) $campaign_id,
			'count'       => count( $report['recipients'] ),
			'excluded'    => $report['excluded'],
		);
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'mms_bulk_email_queue' ) );
		}
	}

	public static function recipient_report( $audience ) {
		$audience  = self::sanitize_audience( $audience );
		$ids       = self::candidate_ids( $audience );
		$recipients = array();
		$seen      = array();
		$excluded  = array(
			'staff'      => 0,
			'invalid'    => 0,
			'duplicates' => 0,
		);
		$users_by_id = array();
		$details     = array();

		if ( ! empty( $ids ) ) {
			$users = get_users(
				array(
					'include' => $ids,
					'orderby' => 'display_name',
					'order'   => 'ASC',
					'number'  => count( $ids ),
				)
			);
			foreach ( $users as $user ) {
				$users_by_id[ (int) $user->ID ] = $user;
			}
			$details = self::member_details( $ids );
		}

		foreach ( $ids as $user_id ) {
			$user = isset( $users_by_id[ $user_id ] ) ? $users_by_id[ $user_id ] : null;

			if ( ! $user ) {
				$excluded['invalid']++;
				continue;
			}
			if ( MMS_Members::is_staff_account( $user ) ) {
				$excluded['staff']++;
				continue;
			}
			if ( ! is_email( $user->user_email ) ) {
				$excluded['invalid']++;
				continue;
			}

			$email_key = strtolower( $user->user_email );
			if ( isset( $seen[ $email_key ] ) ) {
				$excluded['duplicates']++;
				continue;
			}
			$seen[ $email_key ] = true;

			$detail = isset( $details[ $user_id ] ) ? $details[ $user_id ] : array();
			$name   = ! empty( $detail['pic_name'] ) ? $detail['pic_name'] : $user->display_name;
			$expiry = ! empty( $detail['expires_at'] ) ? mysql2date( get_option( 'date_format' ), $detail['expires_at'] ) : '';
			$status = isset( $detail['status'] ) ? $detail['status'] : '';

			if ( in_array( $audience['mode'], array( 'active', 'non_active' ), true ) ) {
				$status = 'active' === $audience['mode'] ? MMS_Status::ACTIVE : $status;
			}

			$recipients[] = array(
				'user_id'      => (int) $user_id,
				'email'        => $user->user_email,
				'name'         => $name,
				'company_name' => isset( $detail['company_name'] ) ? $detail['company_name'] : '',
				'reference'    => isset( $detail['reference'] ) ? $detail['reference'] : '',
				'status'       => $status,
				'is_manual'    => false,
				'context'      => array(
					'pic_name'        => $name,
					'company_name'    => isset( $detail['company_name'] ) ? $detail['company_name'] : '',
					'reference'       => isset( $detail['reference'] ) ? $detail['reference'] : '',
					'membership_type' => isset( $detail['membership_type'] ) ? $detail['membership_type'] : '',
					'expiry_date'     => $expiry,
				),
			);
		}

		foreach ( $audience['manual_emails'] as $manual_email ) {
			$email = sanitize_email( $manual_email );

			if ( ! is_email( $email ) ) {
				$excluded['invalid']++;
				continue;
			}

			$email_key = strtolower( $email );
			if ( isset( $seen[ $email_key ] ) ) {
				$excluded['duplicates']++;
				continue;
			}

			$account = get_user_by( 'email', $email );
			if ( $account instanceof WP_User && MMS_Members::is_staff_account( $account ) ) {
				$excluded['staff']++;
				continue;
			}

			$seen[ $email_key ] = true;
			$recipients[]    = array(
				'user_id'      => 0,
				'email'        => $email,
				'name'         => __( 'Manual recipient', 'mms-membership' ),
				'company_name' => __( 'Manual email', 'mms-membership' ),
				'reference'    => 'MANUAL',
				'status'       => 'manual',
				'is_manual'    => true,
				'context'      => array(
					'pic_name'        => __( 'Member', 'mms-membership' ),
					'company_name'    => '',
					'reference'       => 'MANUAL',
					'membership_type' => '',
					'expiry_date'     => '',
				),
			);
		}

		return array( 'recipients' => $recipients, 'excluded' => $excluded );
	}

	public static function sanitize_audience( $audience ) {
		$audience = is_array( $audience ) ? $audience : array();
		$mode     = isset( $audience['mode'] ) ? sanitize_key( $audience['mode'] ) : 'active';
		$allowed  = array( 'all', 'active', 'non_active', 'selected' );

		if ( ! in_array( $mode, $allowed, true ) ) {
			$mode = 'active';
		}

		$statuses = isset( $audience['statuses'] ) && is_array( $audience['statuses'] ) ? array_map( 'sanitize_key', $audience['statuses'] ) : array();
		$known    = array_keys( MMS_Status::all() );
		$statuses = array_values( array_intersect( $statuses, $known ) );
		$user_ids = isset( $audience['user_ids'] ) ? $audience['user_ids'] : array();
		if ( is_string( $user_ids ) ) {
			$user_ids = explode( ',', $user_ids );
		}
		$user_ids = is_array( $user_ids ) ? array_map( 'absint', $user_ids ) : array();
		$user_ids = array_values( array_unique( array_filter( $user_ids ) ) );

		$manual_emails = array();
		$manual_input  = isset( $audience['manual_emails'] ) ? $audience['manual_emails'] : array();
		foreach ( (array) $manual_input as $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$parts = preg_split( '/[\s,;]+/', (string) $value );
			foreach ( (array) $parts as $email ) {
				$email = trim( (string) $email );
				if ( '' === $email ) {
					continue;
				}
				$clean = sanitize_email( $email );
				$manual_emails[] = '' !== $clean ? $clean : sanitize_text_field( $email );
			}
		}
		$manual_emails = array_slice( $manual_emails, 0, 1000 );

		return array(
			'mode'          => $mode,
			'statuses'      => $statuses,
			'user_ids'      => $user_ids,
			'search'        => isset( $audience['search'] ) ? sanitize_text_field( $audience['search'] ) : '',
			'manual_emails' => $manual_emails,
		);
	}

	public static function build_message( $campaign, $recipient ) {
		$context = self::decode_json( isset( $recipient['context'] ) ? $recipient['context'] : array() );
		$values  = array_merge(
			$context,
			array(
				'portal_url' => MMS_Members::portal_url(),
				'site_name'  => get_bloginfo( 'name' ),
			)
		);

		$subject = self::render_text( $campaign['subject'], $values, false );
		$message = self::render_text( $campaign['body'], $values, true );
		$text    = html_entity_decode( wp_strip_all_tags( $message ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		if ( ! preg_match( '/\S/u', $text ) && ! preg_match( '/<(?:img|table|iframe|video|audio)\b/i', $message ) ) {
			return new WP_Error( 'mms_bulk_empty_message', __( 'The email message is empty.', 'mms-membership' ) );
		}

		if ( ! empty( $recipient['is_test'] ) ) {
			$subject = '[TEST] ' . $subject;
			$message = '<p style="margin:0 0 16px;padding:12px;background:#fff3cd;color:#664d03;"><strong>Test email</strong> — this message is not part of a member campaign.</p>' . $message;
		}

		$site      = esc_html( get_bloginfo( 'name' ) );
		$sender    = sanitize_email( $campaign['sender_email'] );
		$reply_to  = sanitize_email( $campaign['reply_to_email'] );
		$footer    = '<p style="margin:24px 0 0;font-size:12px;line-height:1.5;color:#646970;">' . $site . '</p>';

		$body = '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>'
			. '<body style="margin:0;padding:0;background:#f0f0f1;font-family:Arial,Helvetica,sans-serif;color:#1d2327;">'
			. '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f0f0f1;"><tr><td align="center" style="padding:24px 12px;">'
			. '<table role="presentation" width="640" cellspacing="0" cellpadding="0" style="width:100%;max-width:640px;background:#ffffff;border-radius:6px;"><tr><td style="padding:32px;">'
			. wpautop( $message )
			. $footer
			. '</td></tr></table></td></tr></table></body></html>';

		$headers = array(
			'From: MACM <' . $sender . '>',
			'Reply-To: MACM Admin <' . $reply_to . '>',
		);

		return array(
			'subject' => $subject,
			'body'    => $body,
			'headers' => $headers,
		);
	}

	public static function test_send( $subject, $body, $recipient_email, $sender_email = '', $reply_to_email = '' ) {
		$user_id         = get_current_user_id();
		$recipient_email = sanitize_email( $recipient_email );

		if ( ! is_email( $recipient_email ) ) {
			return new WP_Error( 'mms_bulk_test_invalid', __( 'Enter a valid test recipient email.', 'mms-membership' ) );
		}
		if ( get_transient( self::TEST_THROTTLE . $user_id ) ) {
			return new WP_Error( 'mms_bulk_test_throttled', __( 'Please wait 30 seconds before sending another test email.', 'mms-membership' ) );
		}

		$subject  = self::clean_subject( $subject );
		$body     = self::clean_body( $body );
		$settings = self::settings();
		$sender   = '' !== trim( (string) $sender_email ) ? sanitize_email( $sender_email ) : $settings['sender_email'];
		$reply_to = '' !== trim( (string) $reply_to_email ) ? sanitize_email( $reply_to_email ) : $settings['reply_to_email'];

		if ( ! is_email( $sender ) || ! is_email( $reply_to ) ) {
			return new WP_Error( 'mms_bulk_invalid_sender', __( 'Enter a valid sender and reply-to email address.', 'mms-membership' ) );
		}

		if ( '' === $subject || '' === $body ) {
			return new WP_Error( 'mms_bulk_test_invalid', __( 'A subject and message are required before sending a test.', 'mms-membership' ) );
		}

		set_transient( self::TEST_THROTTLE . $user_id, 1, 30 );
		$now = self::now();
		$job = array(
			'campaign_id' => 0,
			'user_id'     => $user_id,
			'email'       => $recipient_email,
			'name'        => 'Test Recipient',
			'company_name' => 'Sample Company',
			'reference'   => 'TEST-0001',
			'is_test'     => 1,
			'context'     => wp_json_encode(
				array(
					'pic_name'        => 'Test Recipient',
					'company_name'    => 'Sample Company',
					'reference'       => 'TEST-0001',
					'membership_type' => 'Sample Membership',
					'expiry_date'     => '31 December 2026',
					'test_subject'    => $subject,
				)
			),
		);

		global $wpdb;
		$inserted = $wpdb->insert(
			self::recipient_table(),
			array(
				'campaign_id' => 0,
				'job_key'     => bin2hex( random_bytes( 32 ) ),
				'is_test'     => 1,
				'user_id'     => $user_id,
				'email'       => $recipient_email,
				'name'        => 'Test Recipient',
				'company_name' => 'Sample Company',
				'reference'   => 'TEST-0001',
				'context'     => $job['context'],
				'status'      => 'processing',
				'attempts'    => 1,
				'max_attempts' => 1,
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);
		if ( false === $inserted ) {
			delete_transient( self::TEST_THROTTLE . $user_id );
			return new WP_Error( 'mms_bulk_test_log_failed', __( 'The test email could not be recorded.', 'mms-membership' ) );
		}
		$job['id'] = (int) $wpdb->insert_id;

		$campaign = array(
			'subject'       => $subject,
			'body'          => $body,
			'sender_email'  => $sender,
			'reply_to_email' => $reply_to,
		);
		$message = self::build_message( $campaign, $job );

		if ( is_wp_error( $message ) ) {
			self::update_test_status( $job['id'], 'dead', $message->get_error_code(), $message->get_error_message(), $now );
			return $message;
		}

		try {
			$sent = MMS_Emails::deliver( $recipient_email, $message['subject'], $message['body'], $message['headers'] );
		} catch ( Throwable $exception ) {
			$sent = false;
		}

		if ( ! $sent ) {
			$error = new WP_Error( 'mms_bulk_test_failed', __( 'The mail server did not accept the test email.', 'mms-membership' ) );
			self::update_test_status( $job['id'], 'dead', $error->get_error_code(), $error->get_error_message(), self::now() );
			return $error;
		}

		self::update_test_status( $job['id'], 'sent', '', '', self::now() );
		self::log( 'bulk_email_tested', sprintf( 'Bulk email test sent to %s.', $recipient_email ) );
		return $job['id'];
	}

	public static function get_campaign( $campaign_id ) {
		global $wpdb;

		$table = self::campaign_table();

		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $campaign_id ),
			ARRAY_A
		);
	}

	public static function get_campaign_by_key( $campaign_key ) {
		global $wpdb;

		$table = self::campaign_table();

		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE campaign_key = %s", sanitize_text_field( $campaign_key ) ),
			ARRAY_A
		);
	}

	public static function list_campaigns( $filters ) {
		global $wpdb;

		$table   = self::campaign_table();
		$where   = array( '1=1' );
		$params  = array();
		$status  = isset( $filters['status'] ) ? sanitize_key( $filters['status'] ) : '';
		$search  = isset( $filters['search'] ) ? sanitize_text_field( $filters['search'] ) : '';
		$per     = 30;
		$paged   = max( 1, (int) $filters['paged'] );
		$allowed = array( 'draft', 'queued', 'sending', 'completed', 'partial', 'failed', 'cancelled' );

		if ( in_array( $status, $allowed, true ) ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		}
		if ( '' !== $search ) {
			$where[]  = 'subject LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $search ) . '%';
		}

		$sql_where = implode( ' AND ', $where );
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$sql_where}";
		$total     = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) );
		$offset    = ( $paged - 1 ) * $per;
		$list_sql  = "SELECT * FROM {$table} WHERE {$sql_where} ORDER BY id DESC LIMIT {$offset}, {$per}";
		$rows      = $params ? $wpdb->get_results( $wpdb->prepare( $list_sql, $params ), ARRAY_A ) : $wpdb->get_results( $list_sql, ARRAY_A );

		return array( 'rows' => $rows, 'total' => $total, 'pages' => max( 1, (int) ceil( $total / $per ) ) );
	}

	public static function campaign_recipients( $campaign_id, $filters ) {
		global $wpdb;

		$table   = self::recipient_table();
		$where   = array( 'campaign_id = %d' );
		$params  = array( (int) $campaign_id );
		$status  = isset( $filters['status'] ) ? sanitize_key( $filters['status'] ) : '';
		$search  = isset( $filters['search'] ) ? sanitize_text_field( $filters['search'] ) : '';
		$per     = 50;
		$paged   = max( 1, (int) $filters['paged'] );
		$allowed = array( 'queued', 'processing', 'retry_wait', 'sent', 'dead', 'cancelled' );

		if ( in_array( $status, $allowed, true ) ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		}
		if ( '' !== $search ) {
			$where[]  = '(email LIKE %s OR name LIKE %s OR company_name LIKE %s)';
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$sql_where = implode( ' AND ', $where );
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$sql_where}";
		$total     = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) );
		$offset    = ( $paged - 1 ) * $per;
		$list_sql  = "SELECT * FROM {$table} WHERE {$sql_where} ORDER BY id ASC LIMIT {$offset}, {$per}";
		$rows      = $wpdb->get_results( $wpdb->prepare( $list_sql, $params ), ARRAY_A );

		return array( 'rows' => $rows, 'total' => $total, 'pages' => max( 1, (int) ceil( $total / $per ) ) );
	}

	public static function test_history( $limit = 20 ) {
		global $wpdb;

		$table = self::recipient_table();
		$limit = max( 1, min( 100, (int) $limit ) );

		return $wpdb->get_results(
			"SELECT * FROM {$table} WHERE is_test = 1 ORDER BY id DESC LIMIT {$limit}",
			ARRAY_A
		);
	}

	public static function log( $action, $details ) {
		global $wpdb;

		$wpdb->insert(
			MMS_DB::table( MMS_DB::ACTIVITY_LOG ),
			array(
				'application_id' => 0,
				'user_id'        => get_current_user_id(),
				'action'         => sanitize_key( $action ),
				'details'        => sanitize_text_field( $details ),
				'ip_address'     => isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '',
				'created_at'     => self::now(),
			)
		);
	}

	private static function candidate_ids( $audience ) {
		global $wpdb;

		if ( 'selected' === $audience['mode'] && empty( $audience['user_ids'] ) ) {
			return array();
		}

		$apps      = MMS_DB::table( MMS_DB::APPLICATION );
		$meta      = MMS_DB::table( MMS_DB::APPLICATION_META );
		$users     = $wpdb->users;
		$where     = array( 'EXISTS (SELECT 1 FROM ' . $apps . ' a WHERE a.member_user_id = u.ID' );
		$params    = array();
		$search    = $audience['search'];
		$searchlike = '%' . $wpdb->esc_like( $search ) . '%';

		if ( 'active' === $audience['mode'] ) {
			$where[]  = 'AND a.status = %s AND (a.expires_at IS NULL OR a.expires_at > %s)';
			$params[] = MMS_Status::ACTIVE;
			$params[] = self::now();
		} elseif ( 'non_active' === $audience['mode'] ) {
			$where[]  = 'AND NOT EXISTS (SELECT 1 FROM ' . $apps . ' active_app WHERE active_app.member_user_id = u.ID AND active_app.status = %s AND (active_app.expires_at IS NULL OR active_app.expires_at > %s))';
			$params[] = MMS_Status::ACTIVE;
			$params[] = self::now();

			if ( ! empty( $audience['statuses'] ) ) {
				$placeholders = implode( ',', array_fill( 0, count( $audience['statuses'] ), '%s' ) );
				$conditions   = array( 'filtered_app.status IN (' . $placeholders . ')' );
				$params       = array_merge( $params, $audience['statuses'] );

				if ( in_array( 'expired', $audience['statuses'], true ) ) {
					$conditions[] = '(filtered_app.status = %s AND filtered_app.expires_at IS NOT NULL AND filtered_app.expires_at <= %s)';
					$params[]     = MMS_Status::ACTIVE;
					$params[]     = self::now();
				}

				$where[] = 'AND EXISTS (SELECT 1 FROM ' . $apps . ' filtered_app WHERE filtered_app.member_user_id = u.ID AND (' . implode( ' OR ', $conditions ) . '))';
			}
		} elseif ( 'selected' === $audience['mode'] ) {
			$placeholders = implode( ',', array_fill( 0, count( $audience['user_ids'] ), '%d' ) );
			$where[]      = 'AND u.ID IN (' . $placeholders . ')';
			$params       = array_merge( $params, $audience['user_ids'] );
		}

		if ( '' !== $search ) {
			$where[] = 'AND (u.display_name LIKE %s OR u.user_login LIKE %s OR u.user_email LIKE %s OR a.reference LIKE %s OR EXISTS (SELECT 1 FROM ' . $meta . ' search_meta WHERE search_meta.application_id = a.id AND (search_meta.company_name LIKE %s OR search_meta.pic_name LIKE %s)))';
			$params  = array_merge( $params, array( $searchlike, $searchlike, $searchlike, $searchlike, $searchlike, $searchlike ) );
		}

		$where[] = ')';
		$sql     = 'SELECT u.ID FROM ' . $users . ' u WHERE ' . implode( ' ', $where ) . ' ORDER BY u.display_name ASC, u.ID ASC';

		return array_map( 'absint', $wpdb->get_col( $wpdb->prepare( $sql, $params ) ) );
	}

	private static function member_details( $user_ids ) {
		global $wpdb;

		$apps         = MMS_DB::table( MMS_DB::APPLICATION );
		$meta         = MMS_DB::table( MMS_DB::APPLICATION_META );
		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		$sql          = "SELECT a.member_user_id, a.reference, a.membership_type, a.status, a.expires_at, m.company_name, m.pic_name
			FROM {$apps} a
			LEFT JOIN {$meta} m ON m.application_id = a.id
			WHERE a.member_user_id IN ({$placeholders})
			AND a.id = (SELECT MIN(primary_app.id) FROM {$apps} primary_app WHERE primary_app.member_user_id = a.member_user_id)";
		$rows         = $wpdb->get_results( $wpdb->prepare( $sql, $user_ids ), ARRAY_A );
		$details      = array();

		foreach ( $rows as $row ) {
			$details[ (int) $row['member_user_id'] ] = $row;
		}

		return $details;
	}

	private static function render_text( $text, $values, $is_html ) {
		$replace = array();
		$url_keys = array( 'portal_url' );

		foreach ( $values as $name => $value ) {
			$value = is_scalar( $value ) ? (string) $value : '';

			if ( $is_html ) {
				$value = in_array( $name, $url_keys, true ) ? esc_url( $value ) : esc_html( $value );
			} else {
				$value = wp_strip_all_tags( $value );
			}

			$replace[ '{' . $name . '}' ] = $value;
		}

		return strtr( $text, $replace );
	}

	private static function update_test_status( $job_id, $status, $code, $message, $now ) {
		global $wpdb;

		$wpdb->update(
			self::recipient_table(),
			array(
				'status'              => $status,
				'lease_until'         => null,
				'last_error_code'     => substr( sanitize_key( $code ), 0, 50 ),
				'last_error_message'  => substr( sanitize_text_field( $message ), 0, 500 ),
				'sent_at'             => 'sent' === $status ? $now : null,
				'finished_at'         => $now,
				'updated_at'          => $now,
			),
			array( 'id' => (int) $job_id )
		);
	}

	private static function clean_subject( $subject ) {
		return substr( sanitize_text_field( wp_unslash( $subject ) ), 0, 255 );
	}

	private static function clean_body( $body ) {
		$body = wp_kses_post( wp_unslash( $body ) );
		return strlen( $body ) > 1000000 ? '' : $body;
	}

	private static function decode_json( $value ) {
		if ( is_array( $value ) ) {
			return $value;
		}

		$decoded = json_decode( (string) $value, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	private static function campaign_table() {
		return MMS_DB::table( MMS_DB::BULK_EMAIL_CAMPAIGNS );
	}

	private static function insert_recipients( $rows ) {
		global $wpdb;

		if ( empty( $rows ) ) {
			return true;
		}

		$fields       = array_keys( $rows[0] );
		$placeholders = '(' . implode( ',', array_fill( 0, count( $fields ), '%s' ) ) . ')';
		$values       = array();

		foreach ( $rows as $row ) {
			foreach ( $fields as $field ) {
				$values[] = $row[ $field ];
			}
		}

		$sql = 'INSERT INTO ' . self::recipient_table() . ' (`' . implode( '`, `', $fields ) . '`) VALUES '
			. implode( ',', array_fill( 0, count( $rows ), $placeholders ) );

		return false !== $wpdb->query( $wpdb->prepare( $sql, $values ) );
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
