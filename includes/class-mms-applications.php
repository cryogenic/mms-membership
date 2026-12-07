<?php
/**
 * Application records: create, update, meta, documents and activity log.
 *
 * @package MMS_Membership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MMS_Applications
 */
class MMS_Applications {

	/**
	 * Meta columns that may be written / queried.
	 *
	 * @var array<int,string>
	 */
	private static $meta_columns = array(
		'company_name',
		'company_reg_no',
		'company_address',
		'company_phone',
		'company_email',
		'company_website',
		'company_state',
		'pic_name',
		'pic_ic',
		'pic_position',
		'pic_email',
		'pic_phone',
	);

	/**
	 * Company / PIC row for an application.
	 *
	 * @param int $application_id Application ID.
	 * @return array<string,mixed>
	 */
	public static function get_meta( $application_id ) {
		global $wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare( 'SELECT * FROM ' . MMS_DB::table( MMS_DB::APPLICATION_META ) . ' WHERE application_id = %d', (int) $application_id ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : array();
	}

	/**
	 * Uploaded documents for an application.
	 *
	 * @param int $application_id Application ID.
	 * @return array<int,array<string,mixed>>
	 */
	public static function get_documents( $application_id ) {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare( 'SELECT * FROM ' . MMS_DB::table( MMS_DB::DOCUMENT ) . ' WHERE application_id = %d ORDER BY id ASC', (int) $application_id ),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Return the application's resume token, creating one when missing.
	 *
	 * @param int $application_id Application ID.
	 * @return string
	 */
	public static function ensure_token( $application_id ) {
		global $wpdb;

		$application = self::get( $application_id );
		if ( ! $application ) {
			return '';
		}

		if ( ! empty( $application['resume_token'] ) ) {
			return $application['resume_token'];
		}

		$token = wp_generate_password( 32, false, false );

		$wpdb->update(
			MMS_DB::table( MMS_DB::APPLICATION ),
			array( 'resume_token' => $token ),
			array( 'id' => (int) $application_id ),
			array( '%s' ),
			array( '%d' )
		);

		return $token;
	}

	/**
	 * Find an application by its resume token.
	 *
	 * @param string $token Resume token.
	 * @return array<string,mixed>|null
	 */
	public static function get_by_token( $token ) {
		global $wpdb;

		$token = preg_replace( '/[^A-Za-z0-9]/', '', (string) $token );
		if ( strlen( $token ) < 20 ) {
			return null;
		}

		$table = MMS_DB::table( MMS_DB::APPLICATION );
		$row   = $wpdb->get_row( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare( "SELECT * FROM {$table} WHERE resume_token = %s LIMIT 1", $token ),
			ARRAY_A
		);

		if ( ! is_array( $row ) || empty( $row['resume_token'] ) || ! hash_equals( $row['resume_token'], $token ) ) {
			return null;
		}

		return $row;
	}

	/**
	 * Remove the resume token (link stops working).
	 *
	 * @param int $application_id Application ID.
	 * @return void
	 */
	public static function clear_token( $application_id ) {
		global $wpdb;

		$wpdb->update(
			MMS_DB::table( MMS_DB::APPLICATION ),
			array( 'resume_token' => '' ),
			array( 'id' => (int) $application_id ),
			array( '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Resume-upload page URL for a token.
	 *
	 * @param string $token Resume token.
	 * @return string
	 */
	public static function resume_url( $token ) {
		$page = get_page_by_path( 'membership-application-documents' );

		if ( ! $page || 'publish' !== $page->post_status ) {
			$page = get_page_by_path( 'membership-registration' );
		}

		$base = ( $page && 'publish' === $page->post_status ) ? get_permalink( $page ) : home_url( '/' );

		return add_query_arg( 'mms_resume', rawurlencode( (string) $token ), $base );
	}

	/**
	 * Insert a new draft application.
	 *
	 * @param string $membership_type Membership type slug.
	 * @return int Application ID (0 on failure).
	 */
	public static function create( $membership_type ) {
		global $wpdb;

		$now = current_time( 'mysql' );

		$inserted = $wpdb->insert(
			MMS_DB::table( MMS_DB::APPLICATION ),
			array(
				'reference'       => null,
				'membership_type' => $membership_type,
				'status'          => MMS_Status::DRAFT,
				'created_at'      => $now,
				'updated_at'      => $now,
			),
			array( '%s', '%s', '%s', '%s', '%s' )
		);

		return $inserted ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Reference number for an application, e.g. MMS-2026-0001.
	 *
	 * @param int $id Application ID.
	 * @return string
	 */
	public static function build_reference( $id ) {
		return sprintf( 'MMS-%s-%04d', gmdate( 'Y' ), (int) $id );
	}

	/**
	 * Mark an application as submitted (assigns the reference number).
	 *
	 * @param int $id Application ID.
	 * @return string Reference number (empty on failure).
	 */
	public static function mark_submitted( $id ) {
		global $wpdb;

		$reference = self::build_reference( $id );
		$now       = current_time( 'mysql' );

		$updated = $wpdb->update(
			MMS_DB::table( MMS_DB::APPLICATION ),
			array(
				'reference'    => $reference,
				'status'       => MMS_Status::SUBMITTED,
				'submitted_at' => $now,
				'updated_at'   => $now,
			),
			array( 'id' => (int) $id ),
			array( '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);

		return false === $updated ? '' : $reference;
	}

	/**
	 * Save (insert or update) the company / PIC meta row.
	 *
	 * @param int   $application_id Application ID.
	 * @param array $data Sanitised meta values.
	 * @return void
	 */
	public static function save_meta( $application_id, $data ) {
		global $wpdb;

		$application_id = (int) $application_id;
		if ( ! $application_id ) {
			return;
		}

		$row = array( 'application_id' => $application_id );
		foreach ( self::$meta_columns as $column ) {
			$row[ $column ] = isset( $data[ $column ] ) ? $data[ $column ] : '';
		}

		$row['extra']      = isset( $data['extra'] ) ? wp_json_encode( $data['extra'] ) : '';
		$row['created_at'] = current_time( 'mysql' );
		$row['updated_at'] = $row['created_at'];

		$table    = MMS_DB::table( MMS_DB::APPLICATION_META );
		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT application_id FROM {$table} WHERE application_id = %d", $application_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( $existing ) {
			unset( $row['created_at'] );
			$wpdb->update( $table, $row, array( 'application_id' => $application_id ) );
			return;
		}

		$wpdb->insert( $table, $row );
	}

	/**
	 * Store one uploaded document record.
	 *
	 * @param int   $application_id Application ID.
	 * @param array $document Document data (doc_type, original_name, stored_path, mime_type, file_size).
	 * @return int Document ID.
	 */
	public static function add_document( $application_id, $document ) {
		global $wpdb;

		$wpdb->insert(
			MMS_DB::table( MMS_DB::DOCUMENT ),
			array(
				'application_id' => (int) $application_id,
				'doc_type'       => $document['doc_type'],
				'original_name'  => $document['original_name'],
				'stored_path'    => $document['stored_path'],
				'mime_type'      => $document['mime_type'],
				'file_size'      => (int) $document['file_size'],
				'review_status'  => 'pending',
				'uploaded_at'    => current_time( 'mysql' ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Append an activity log entry.
	 *
	 * @param int    $application_id Application ID.
	 * @param string $action Action slug.
	 * @param string $details Human readable details.
	 * @param int    $user_id Acting user (0 for public submissions).
	 * @return void
	 */
	public static function log( $application_id, $action, $details = '', $user_id = 0 ) {
		global $wpdb;

		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		$wpdb->insert(
			MMS_DB::table( MMS_DB::ACTIVITY_LOG ),
			array(
				'application_id' => (int) $application_id,
				'user_id'        => (int) $user_id,
				'action'         => $action,
				'details'        => $details,
				'ip_address'     => substr( $ip, 0, 45 ),
				'created_at'     => current_time( 'mysql' ),
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Check whether a meta value is already registered on another application.
	 *
	 * @param string $column Meta column name.
	 * @param string $value Value to look for.
	 * @param int    $exclude_application_id Application to exclude from the check.
	 * @return bool
	 */
	public static function meta_exists( $column, $value, $exclude_application_id = 0 ) {
		global $wpdb;

		$value = trim( (string) $value );
		if ( '' === $value || ! in_array( $column, self::$meta_columns, true ) ) {
			return false;
		}

		$table  = MMS_DB::table( MMS_DB::APPLICATION_META );
		$sql    = "SELECT application_id FROM {$table} WHERE {$column} = %s";
		$params = array( $value );

		if ( $exclude_application_id ) {
			$sql     .= ' AND application_id != %d';
			$params[] = (int) $exclude_application_id;
		}

		$sql .= ' LIMIT 1';

		$found = $wpdb->get_var( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare( $sql, $params )
		);

		return ! empty( $found );
	}

	/**
	 * Link an application to a WordPress member account.
	 *
	 * @param int $application_id Application ID.
	 * @param int $user_id User ID.
	 * @return void
	 */
	public static function link_member( $application_id, $user_id ) {
		global $wpdb;

		$wpdb->update(
			MMS_DB::table( MMS_DB::APPLICATION ),
			array( 'member_user_id' => (int) $user_id ),
			array( 'id' => (int) $application_id ),
			array( '%d' ),
			array( '%d' )
		);
	}

	/**
	 * Applications linked to a member account, newest first.
	 *
	 * @param int   $user_id User ID.
	 * @param array $args {
	 *     Optional. Query arguments.
	 *
	 *     @type array<int,string> $statuses Only return these statuses.
	 *     @type int               $limit    Maximum rows (0 = no limit).
	 *     @type int               $offset   Rows to skip.
	 * }
	 * @return array<int,array<string,mixed>>
	 */
	public static function for_member( $user_id, $args = array() ) {
		global $wpdb;

		$user_id = (int) $user_id;
		if ( ! $user_id ) {
			return array();
		}

		$args = wp_parse_args(
			$args,
			array(
				'statuses' => array(),
				'limit'    => 0,
				'offset'   => 0,
			)
		);

		$table  = MMS_DB::table( MMS_DB::APPLICATION );
		$sql    = "SELECT * FROM {$table} WHERE member_user_id = %d";
		$params = array( $user_id );

		$statuses = array_filter( array_map( 'sanitize_key', (array) $args['statuses'] ) );
		if ( $statuses ) {
			$sql     .= ' AND status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
			$params   = array_merge( $params, array_values( $statuses ) );
		}

		$sql .= ' ORDER BY id DESC';

		$limit = max( 0, (int) $args['limit'] );
		if ( $limit ) {
			$sql     .= ' LIMIT %d OFFSET %d';
			$params[] = $limit;
			$params[] = max( 0, (int) $args['offset'] );
		}

		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Latest application linked to a member account.
	 *
	 * @param int $user_id User ID.
	 * @return array<string,mixed>|null
	 */
	public static function get_by_member( $user_id ) {
		$rows = self::for_member( $user_id, array( 'limit' => 1 ) );

		return $rows ? $rows[0] : null;
	}

	/**
	 * Fetch a single application row.
	 *
	 * @param int $id Application ID.
	 * @return array<string,mixed>|null
	 */
	public static function get( $id ) {
		global $wpdb;

		$table = MMS_DB::table( MMS_DB::APPLICATION );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $row ? $row : null;
	}

	/**
	 * Whether an application may be deleted from the admin.
	 *
	 * Only drafts or expired companies without payments, invoices or a linked
	 * member account qualify; anything with financial or member history must be
	 * kept (archive it instead).
	 *
	 * @param int|array<string,mixed> $application Application ID or row.
	 * @return bool
	 */
	public static function can_delete( $application ) {
		global $wpdb;

		if ( ! is_array( $application ) ) {
			$application = self::get( (int) $application );
		}

		if ( ! $application ) {
			return false;
		}

		if ( ! in_array( (string) $application['status'], array( MMS_Status::DRAFT, MMS_Status::EXPIRED ), true ) || ! empty( $application['member_user_id'] ) ) {
			return false;
		}

		$payments = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare(
				'SELECT COUNT(*) FROM ' . MMS_DB::table( MMS_DB::PAYMENT ) . ' WHERE application_id = %d',
				(int) $application['id']
			)
		);

		return 0 === $payments;
	}

	/**
	 * Permanently delete a draft application, its documents and its history.
	 *
	 * @param int $id Application ID.
	 * @return true|WP_Error
	 */
	public static function delete( $id ) {
		global $wpdb;

		$application = self::get( (int) $id );

		if ( ! $application ) {
			return new WP_Error( 'mms_delete_missing', __( 'The application no longer exists.', 'mms-membership' ) );
		}

		if ( ! self::can_delete( $application ) ) {
			return new WP_Error( 'mms_delete_blocked', __( 'Only drafts or expired companies without payments or a member account can be deleted.', 'mms-membership' ) );
		}

		$id   = (int) $application['id'];
		$meta = self::get_meta( $id );

		foreach ( self::get_documents( $id ) as $document ) {
			MMS_Files::delete( $document['stored_path'] );
		}

		$wpdb->delete( MMS_DB::table( MMS_DB::DOCUMENT ), array( 'application_id' => $id ), array( '%d' ) );
		$wpdb->delete( MMS_DB::table( MMS_DB::APPLICATION_META ), array( 'application_id' => $id ), array( '%d' ) );
		$wpdb->delete( MMS_DB::table( MMS_DB::ACTIVITY_LOG ), array( 'application_id' => $id ), array( '%d' ) );
		$wpdb->delete( MMS_DB::table( MMS_DB::PASSWORD_RESET_QUEUE ), array( 'application_id' => $id ), array( '%d' ) );

		$deleted = $wpdb->delete( MMS_DB::table( MMS_DB::APPLICATION ), array( 'id' => $id ), array( '%d' ) );

		if ( ! $deleted ) {
			return new WP_Error( 'mms_delete_failed', __( 'The application could not be deleted.', 'mms-membership' ) );
		}

		$reference = '' !== (string) $application['reference'] ? (string) $application['reference'] : '#' . $id;
		$company   = isset( $meta['company_name'] ) && '' !== trim( (string) $meta['company_name'] ) ? trim( (string) $meta['company_name'] ) : '';

		self::log(
			0,
			'application_deleted',
			sprintf(
				/* translators: 1: application reference, 2: company name */
				__( 'Application %1$s (%2$s) deleted permanently.', 'mms-membership' ),
				$reference,
				$company
			),
			get_current_user_id()
		);

		return true;
	}

	/**
	 * Whether an application is archived (hidden from public and member views).
	 *
	 * @param array<string,mixed> $application Application row.
	 * @return bool
	 */
	public static function is_archived( $application ) {
		return ! empty( $application['archived_at'] ) && '0000-00-00 00:00:00' !== $application['archived_at'];
	}

	/**
	 * Whether an expired company may be archived.
	 *
	 * Archiving is blocked while a gateway bill is still pending.
	 *
	 * @param int|array<string,mixed> $application Application ID or row.
	 * @return bool
	 */
	public static function can_archive( $application ) {
		if ( ! is_array( $application ) ) {
			$application = self::get( (int) $application );
		}

		if ( ! $application || self::is_archived( $application ) ) {
			return false;
		}

		if ( MMS_Status::EXPIRED !== (string) $application['status'] ) {
			return false;
		}

		return ! self::has_open_bill( (int) $application['id'] );
	}

	/**
	 * Archive an expired application, keeping its records for finance and audit.
	 *
	 * @param int $id Application ID.
	 * @return true|WP_Error
	 */
	public static function archive( $id ) {
		global $wpdb;

		$application = self::get( (int) $id );

		if ( ! $application ) {
			return new WP_Error( 'mms_archive_missing', __( 'The application no longer exists.', 'mms-membership' ) );
		}

		if ( ! self::can_archive( $application ) ) {
			return new WP_Error( 'mms_archive_blocked', __( 'Only expired companies without a pending bill can be archived.', 'mms-membership' ) );
		}

		$id  = (int) $application['id'];
		$now = current_time( 'mysql' );
		$by  = get_current_user_id();

		$updated = $wpdb->update(
			MMS_DB::table( MMS_DB::APPLICATION ),
			array(
				'archived_at' => $now,
				'archived_by' => $by,
				'updated_at'  => $now,
			),
			array( 'id' => $id ),
			array( '%s', '%d', '%s' ),
			array( '%d' )
		);

		if ( false === $updated ) {
			return new WP_Error( 'mms_archive_failed', __( 'The application could not be archived.', 'mms-membership' ) );
		}

		self::log(
			$id,
			'company_archived',
			__( 'Expired company archived. It is hidden from the directory, member portal and renewals, but its records are kept.', 'mms-membership' ),
			$by
		);

		return true;
	}

	/**
	 * Restore an archived application to the normal expired view.
	 *
	 * @param int $id Application ID.
	 * @return true|WP_Error
	 */
	public static function restore( $id ) {
		global $wpdb;

		$application = self::get( (int) $id );

		if ( ! $application ) {
			return new WP_Error( 'mms_restore_missing', __( 'The application no longer exists.', 'mms-membership' ) );
		}

		if ( ! self::is_archived( $application ) ) {
			return new WP_Error( 'mms_restore_invalid', __( 'This application is not archived.', 'mms-membership' ) );
		}

		$id  = (int) $application['id'];
		$now = current_time( 'mysql' );
		$by  = get_current_user_id();

		$updated = $wpdb->update(
			MMS_DB::table( MMS_DB::APPLICATION ),
			array(
				'archived_at' => null,
				'archived_by' => 0,
				'updated_at'  => $now,
			),
			array( 'id' => $id ),
			array( '%s', '%d', '%s' ),
			array( '%d' )
		);

		if ( false === $updated ) {
			return new WP_Error( 'mms_restore_failed', __( 'The application could not be restored.', 'mms-membership' ) );
		}

		self::log(
			$id,
			'company_restored',
			__( 'Company restored from the archive.', 'mms-membership' ),
			$by
		);

		return true;
	}

	/**
	 * Whether a company may start a change of membership type.
	 *
	 * @param int|array<string,mixed> $application Application ID or row.
	 * @return bool
	 */
	public static function can_upgrade( $application ) {
		if ( ! is_array( $application ) ) {
			$application = self::get( (int) $application );
		}

		if ( ! $application || self::is_archived( $application ) ) {
			return false;
		}

		if ( ! in_array( (string) $application['status'], array( MMS_Status::ACTIVE, MMS_Status::EXPIRED ), true ) ) {
			return false;
		}

		return ! self::has_open_bill( (int) $application['id'] );
	}

	/**
	 * Create a linked application for a membership type change.
	 *
	 * The new record copies the company profile and documents, starts
	 * approved-unpaid with a full-fee invoice, and links back to the old record
	 * with `previous_application_id`. The old record is superseded when the
	 * payment completes.
	 *
	 * @param int|array<string,mixed> $application Old application ID or row.
	 * @param string                  $new_type    New membership type slug.
	 * @return int|WP_Error New application ID.
	 */
	public static function upgrade( $application, $new_type ) {
		global $wpdb;

		if ( ! is_array( $application ) ) {
			$application = self::get( (int) $application );
		}

		if ( ! $application || ! self::can_upgrade( $application ) ) {
			return new WP_Error( 'mms_upgrade_blocked', __( 'This company cannot change its membership type right now. Resolve any pending bill first.', 'mms-membership' ) );
		}

		$new_type = sanitize_key( $new_type );
		$type     = MMS_Membership_Types::get_type( $new_type );

		if ( ! $type ) {
			return new WP_Error( 'mms_upgrade_invalid', __( 'Choose a valid membership type.', 'mms-membership' ) );
		}

		if ( $new_type === (string) $application['membership_type'] ) {
			return new WP_Error( 'mms_upgrade_invalid', __( 'Choose a different membership type.', 'mms-membership' ) );
		}

		$new_id = self::create( $new_type );

		if ( ! $new_id ) {
			return new WP_Error( 'mms_upgrade_failed', __( 'The new application could not be created.', 'mms-membership' ) );
		}

		$now = current_time( 'mysql');
		$by  = get_current_user_id();

		$wpdb->update(
			MMS_DB::table( MMS_DB::APPLICATION ),
			array(
				'reference'               => self::build_reference( $new_id ),
				'status'                  => MMS_Status::APPROVED_UNPAID,
				'applicant_user_id'       => (int) $application['applicant_user_id'],
				'member_user_id'          => (int) $application['member_user_id'],
				'submitted_at'            => $now,
				'reviewed_by'             => $by,
				'reviewed_at'             => $now,
				'previous_application_id' => (int) $application['id'],
				'updated_at'              => $now,
			),
			array( 'id' => $new_id ),
			array( '%s', '%s', '%d', '%d', '%s', '%d', '%s', '%d', '%s' ),
			array( '%d' )
		);

		$meta = self::get_meta( (int) $application['id'] );

		if ( ! empty( $meta ) ) {
			$copy = $meta;

			unset( $copy['application_id'], $copy['created_at'], $copy['updated_at'] );

			$extra = isset( $copy['extra'] ) ? json_decode( (string) $copy['extra'], true ) : array();
			$copy['extra'] = is_array( $extra ) ? $extra : array();

			self::save_meta( $new_id, $copy );
		}

		foreach ( self::get_documents( (int) $application['id'] ) as $document ) {
			$stored_path = MMS_Files::copy( $document['stored_path'], $new_id, $document['doc_type'] );

			if ( '' === $stored_path ) {
				continue;
			}

			$wpdb->insert(
				MMS_DB::table( MMS_DB::DOCUMENT ),
				array(
					'application_id' => $new_id,
					'doc_type'       => $document['doc_type'],
					'original_name'  => $document['original_name'],
					'stored_path'    => $stored_path,
					'mime_type'      => $document['mime_type'],
					'file_size'      => (int) $document['file_size'],
					'review_status'  => $document['review_status'],
					'admin_note'     => $document['admin_note'],
					'uploaded_at'    => $now,
				),
				array( '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
			);
		}

		$new_application = self::get( $new_id );
		$new_meta        = self::get_meta( $new_id );
		$old_type        = MMS_Membership_Types::get_type( (string) $application['membership_type'] );
		$old_label       = $old_type ? $old_type['label'] : (string) $application['membership_type'];

		self::log(
			$new_id,
			'membership_upgrade_started',
			sprintf(
				/* translators: 1: previous reference, 2: old type, 3: new type */
				__( 'Membership type change started from application %1$s (%2$s → %3$s). Full fee applies and the new term starts on payment.', 'mms-membership' ),
				'' !== (string) $application['reference'] ? $application['reference'] : '#' . (int) $application['id'],
				$old_label,
				$type['label']
			),
			$by
		);

		self::log(
			(int) $application['id'],
			'membership_upgrade_started',
			sprintf(
				/* translators: 1: new reference, 2: new type */
				__( 'Membership type change started. New application %1$s (%2$s) is awaiting payment.', 'mms-membership' ),
				self::build_reference( $new_id ),
				$type['label']
			),
			$by
		);

		if ( class_exists( 'MMS_Payments' ) && $new_application ) {
			MMS_Payments::ensure_invoice( $new_application, $new_meta, $type, MMS_Payments::KIND_UPGRADE );
		}

		return $new_id;
	}

	/**
	 * Whether an application has a gateway bill awaiting payment.
	 *
	 * @param int $application_id Application ID.
	 * @return bool
	 */
	private static function has_open_bill( $application_id ) {
		global $wpdb;

		$table = MMS_DB::table( MMS_DB::PAYMENT );

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE application_id = %d AND status = 'pending' AND provider_ref <> ''", (int) $application_id )
		) > 0;
	}
}
