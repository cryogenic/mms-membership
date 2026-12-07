<?php
/**
 * Member account directory and company profile editing.
 *
 * @package MMS_Membership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MMS_Admin_Members
 */
class MMS_Admin_Members {

	const PAGE          = 'mms-members';
	const ACTION        = 'mms_member_profile_save';
	const NONCE         = 'mms_admin_member_profile';
	const PER_PAGE      = 25;
	const CAPABILITY    = 'mms_manage_members';

	const ACTION_BACKFILL = 'mms_backfill_member_accounts';
	const NONCE_BACKFILL  = 'mms_backfill_member_accounts';
	const BACKFILL_BATCH  = 50;
	const BACKFILL_STATUSES = array( 'active', 'expired', 'approved_unpaid', 'submitted', 'under_review', 'need_info' );

	const ACTION_EMAILS = 'mms_backfill_member_emails';
	const NONCE_EMAILS  = 'mms_backfill_member_emails';
	const EMAILS_LIMIT  = 100;

	/**
	 * Register admin-post handlers.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_profile_save' ) );
		add_action( 'admin_post_' . self::ACTION_BACKFILL, array( __CLASS__, 'handle_backfill_accounts' ) );
		add_action( 'admin_post_' . self::ACTION_EMAILS, array( __CLASS__, 'handle_backfill_emails' ) );
	}

	/**
	 * Companies without an account that have no usable email address.
	 *
	 * @param int $limit Maximum rows to return.
	 * @return array<int,array<string,mixed>>
	 */
	public static function fetch_missing_email_companies( $limit = self::EMAILS_LIMIT ) {
		global $wpdb;

		$apps     = MMS_DB::table( MMS_DB::APPLICATION );
		$meta     = MMS_DB::table( MMS_DB::APPLICATION_META );
		$statuses = self::BACKFILL_STATUSES;
		$in       = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$rows     = $wpdb->get_results( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare(
				"SELECT a.id, a.reference, a.status, a.membership_no, m.company_name, m.pic_name, m.pic_email, m.company_email
				 FROM {$apps} a
				 LEFT JOIN {$meta} m ON m.application_id = a.id
				 WHERE a.member_user_id = 0 AND a.archived_at IS NULL AND a.status IN ({$in})
				 ORDER BY m.company_name ASC, a.id ASC",
				$statuses
			),
			ARRAY_A
		);

		$missing = array();
		foreach ( (array) $rows as $row ) {
			if ( '' === self::account_email( $row ) ) {
				$missing[] = $row;
			}
		}

		return array_slice( $missing, 0, max( 1, (int) $limit ) );
	}

	/**
	 * Persist admin-entered emails and create/link accounts for those companies.
	 *
	 * @param array<int|string,string> $emails Application ID => email.
	 * @return array{saved:int,created:int,linked:int,skipped:int,invalid:int,failed:int}
	 */
	public static function save_emails_and_create( $emails ) {
		global $wpdb;

		$meta_table = MMS_DB::table( MMS_DB::APPLICATION_META );
		$result     = array(
			'saved'   => 0,
			'created' => 0,
			'linked'  => 0,
			'skipped' => 0,
			'invalid' => 0,
			'failed'  => 0,
		);

		$count = 0;
		foreach ( (array) $emails as $app_id => $raw ) {
			if ( ++$count > self::EMAILS_LIMIT ) {
				break;
			}

			$app_id = absint( $app_id );
			$raw    = is_string( $raw ) ? trim( $raw ) : '';
			if ( '' === $raw || ! $app_id ) {
				continue;
			}

			$email = sanitize_email( $raw );
			if ( '' === $email || ! is_email( $email ) ) {
				$result['invalid']++;
				continue;
			}

			$application = MMS_Applications::get( $app_id );
			if (
				! $application
				|| ! empty( $application['member_user_id'] )
				|| MMS_Applications::is_archived( $application )
				|| ! in_array( $application['status'], self::BACKFILL_STATUSES, true )
			) {
				$result['skipped']++;
				continue;
			}

			$meta = MMS_Applications::get_meta( $app_id );
			if ( empty( $meta ) ) {
				$result['failed']++;
				continue;
			}

			$update = array(
				'pic_email'  => $email,
				'updated_at' => current_time( 'mysql' ),
			);
			if ( '' === trim( (string) ( $meta['company_email'] ?? '' ) ) ) {
				$update['company_email'] = $email;
			}

			$formats = array( '%s', '%s' );
			if ( isset( $update['company_email'] ) ) {
				$formats[] = '%s';
			}

			if ( false === $wpdb->update( $meta_table, $update, array( 'application_id' => $app_id ), $formats, array( '%d' ) ) ) {
				$result['failed']++;
				continue;
			}
			$result['saved']++;

			$existing = get_user_by( 'email', $email );
			if ( $existing instanceof WP_User && MMS_Members::is_staff_account( $existing ) ) {
				$result['skipped']++;
				continue;
			}

			$account_meta              = $meta;
			$account_meta['pic_email'] = $email;
			$member                    = MMS_Members::create_from_application( array( 'id' => $app_id ), $account_meta );

			if ( is_wp_error( $member ) ) {
				$result['failed']++;
				continue;
			}

			$created = ! empty( $member['created'] );
			if ( $created ) {
				$result['created']++;
			} else {
				$result['linked']++;
			}

			MMS_Applications::log(
				$app_id,
				$created ? 'member_account_created' : 'member_account_linked',
				sprintf(
					/* translators: 1: user ID, 2: email, 3: created or linked */
					__( 'Member account #%1$d (%2$s) %3$s from an email entered on Member Accounts; no email sent.', 'mms-membership' ),
					(int) $member['user_id'],
					$email,
					$created ? __( 'created', 'mms-membership' ) : __( 'linked', 'mms-membership' )
				),
				get_current_user_id()
			);
		}

		return $result;
	}

	/**
	 * Handle saving emails and creating accounts from the missing-email panel.
	 *
	 * @return void
	 */
	public static function handle_backfill_emails() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage member accounts.', 'mms-membership' ) );
		}

		check_admin_referer( self::NONCE_EMAILS );

		$emails = isset( $_POST['emails'] ) && is_array( $_POST['emails'] )
			? wp_unslash( $_POST['emails'] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			: array();
		$result = self::save_emails_and_create( $emails );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'       => self::PAGE,
					'mms_msg'    => 'emails_saved',
					'es_saved'   => (int) $result['saved'],
					'es_created' => (int) $result['created'],
					'es_linked'  => (int) $result['linked'],
					'es_skipped' => (int) $result['skipped'],
					'es_invalid' => (int) $result['invalid'],
					'es_failed'  => (int) $result['failed'],
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Number of companies without a member account that have a usable email.
	 *
	 * @return int
	 */
	public static function count_backfill_candidates() {
		global $wpdb;

		$apps      = MMS_DB::table( MMS_DB::APPLICATION );
		$meta      = MMS_DB::table( MMS_DB::APPLICATION_META );
		$statuses  = self::BACKFILL_STATUSES;
		$in        = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$sql       = $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			"SELECT m.pic_email, m.company_email FROM {$apps} a
			 LEFT JOIN {$meta} m ON m.application_id = a.id
			 WHERE a.member_user_id = 0 AND a.archived_at IS NULL AND a.status IN ({$in})",
			$statuses
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		if ( ! is_array( $rows ) ) {
			return 0;
		}

		$count = 0;
		foreach ( $rows as $row ) {
			if ( '' !== self::account_email( $row ) ) {
				$count++;
			}
		}

		return $count;
	}

	/**
	 * Create or link member accounts for one batch of companies.
	 *
	 * Invalid or missing emails are skipped; no email is sent.
	 *
	 * @param int $last_id Last processed application ID.
	 * @param int $limit   Maximum rows to examine.
	 * @return array{created:int,linked:int,skipped:int,failed:int,last_id:int,done:bool}
	 */
	public static function backfill_batch( $last_id = 0, $limit = self::BACKFILL_BATCH ) {
		global $wpdb;

		$result = array(
			'created' => 0,
			'linked'  => 0,
			'skipped' => 0,
			'failed'  => 0,
			'last_id' => max( 0, (int) $last_id ),
			'done'    => true,
		);

		$limit    = max( 1, min( 200, (int) $limit ) );
		$apps     = MMS_DB::table( MMS_DB::APPLICATION );
		$meta     = MMS_DB::table( MMS_DB::APPLICATION_META );
		$statuses = self::BACKFILL_STATUSES;
		$in       = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$args     = array_merge( $statuses, array( $result['last_id'], $limit ) );
		$sql      = $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			"SELECT a.id, m.pic_email, m.company_email FROM {$apps} a
			 LEFT JOIN {$meta} m ON m.application_id = a.id
			 WHERE a.member_user_id = 0 AND a.archived_at IS NULL AND a.status IN ({$in}) AND a.id > %d
			 ORDER BY a.id ASC LIMIT %d",
			$args
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return $result;
		}

		$result['done'] = count( $rows ) < $limit;

		foreach ( $rows as $row ) {
			$app_id = (int) $row['id'];
			$result['last_id'] = $app_id;
			$email  = self::account_email( $row );

			if ( '' === $email ) {
				$result['skipped']++;
				continue;
			}

			$existing = get_user_by( 'email', $email );
			if ( $existing instanceof WP_User && MMS_Members::is_staff_account( $existing ) ) {
				$result['skipped']++;
				continue;
			}

			$account_meta               = MMS_Applications::get_meta( $app_id );
			$account_meta['pic_email']  = $email;
			$member                     = MMS_Members::create_from_application( array( 'id' => $app_id ), $account_meta );

			if ( is_wp_error( $member ) ) {
				$result['failed']++;
				continue;
			}

			$created = ! empty( $member['created'] );
			if ( $created ) {
				$result['created']++;
			} else {
				$result['linked']++;
			}

			MMS_Applications::log(
				$app_id,
				$created ? 'member_account_created' : 'member_account_linked',
				sprintf(
					/* translators: 1: user ID, 2: email, 3: created or linked */
					__( 'Member account #%1$d (%2$s) %3$s by account backfill; no email sent.', 'mms-membership' ),
					(int) $member['user_id'],
					$email,
					$created ? __( 'created', 'mms-membership' ) : __( 'linked', 'mms-membership' )
				),
				get_current_user_id()
			);
		}

		return $result;
	}

	/**
	 * Preferred valid account email from PIC then company.
	 *
	 * @param array $row Row with pic_email/company_email.
	 * @return string
	 */
	private static function account_email( $row ) {
		foreach ( array( 'pic_email', 'company_email' ) as $key ) {
			$email = isset( $row[ $key ] ) ? sanitize_email( (string) $row[ $key ] ) : '';
			if ( '' !== $email && is_email( $email ) ) {
				return $email;
			}
		}

		return '';
	}

	/**
	 * Handle the batched account backfill.
	 *
	 * @return void
	 */
	public static function handle_backfill_accounts() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage member accounts.', 'mms-membership' ) );
		}

		check_admin_referer( self::NONCE_BACKFILL );

		$last_id = isset( $_POST['last_id'] ) ? absint( wp_unslash( $_POST['last_id'] ) ) : 0;
		$batch   = self::backfill_batch( $last_id, self::BACKFILL_BATCH );

		$args = array(
			'page'       => self::PAGE,
			'mms_msg'    => 'backfill',
			'bf_created' => (int) $batch['created'],
			'bf_linked'  => (int) $batch['linked'],
			'bf_failed'  => (int) $batch['failed'],
			'bf_skipped' => (int) $batch['skipped'],
			'bf_last'    => (int) $batch['last_id'],
			'bf_done'    => $batch['done'] ? 1 : 0,
		);

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Render the account directory or one account.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage member accounts.', 'mms-membership' ) );
		}

		$user_id = isset( $_GET['user'] ) ? absint( wp_unslash( $_GET['user'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( $user_id ) {
			self::render_account_detail( $user_id );
			return;
		}

		self::render_list();
	}

	/**
	 * Read directory filters.
	 *
	 * @return array{search:string,paged:int}
	 */
	private static function current_filters() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$paged  = isset( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return array(
			'search' => $search,
			'paged'  => max( 1, $paged ),
		);
	}

	/**
	 * Fetch member accounts with their linked companies.
	 *
	 * @param array $filters Directory filters.
	 * @return array{rows:array<int,object>,total:int}
	 */
	private static function fetch_accounts( $filters ) {
		global $wpdb;

		$users     = $wpdb->users;
		$usermeta  = $wpdb->usermeta;
		$apps      = MMS_DB::table( MMS_DB::APPLICATION );
		$app_meta  = MMS_DB::table( MMS_DB::APPLICATION_META );
		$role_key  = $wpdb->prefix . 'capabilities';

		$where  = array(
			'('
				. 'EXISTS ('
					. "SELECT 1 FROM {$usermeta} um"
					. ' WHERE um.user_id = u.ID AND um.meta_key = %s AND um.meta_value LIKE %s'
				. ')'
				. ' OR EXISTS ('
					. "SELECT 1 FROM {$apps} la WHERE la.member_user_id = u.ID"
				. ')'
				. ')',
		);
		$params = array( $role_key, '%"mms_member"%' );

		if ( '' !== $filters['search'] ) {
			$like     = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
			$where[]  = '('
				. 'u.user_login LIKE %s'
				. ' OR u.user_email LIKE %s'
				. ' OR u.display_name LIKE %s'
				. ' OR EXISTS ('
					. "SELECT 1 FROM {$apps} sa"
					. " LEFT JOIN {$app_meta} sm ON sm.application_id = sa.id"
					. ' WHERE sa.member_user_id = u.ID'
					. ' AND (sa.reference LIKE %s OR sm.company_name LIKE %s OR sm.company_reg_no LIKE %s)'
				. ')'
				. ')';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$where_sql = implode( ' AND ', $where );
		$count_sql = "SELECT COUNT(DISTINCT u.ID) FROM {$users} u WHERE {$where_sql}";
		$total     = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$offset    = ( $filters['paged'] - 1 ) * self::PER_PAGE;

		$rows_sql = "SELECT u.* FROM {$users} u
			WHERE {$where_sql}
			ORDER BY u.display_name ASC, u.user_email ASC, u.ID ASC
			LIMIT %d OFFSET %d";

		$rows = $wpdb->get_results( $wpdb->prepare( $rows_sql, array_merge( $params, array( self::PER_PAGE, $offset ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$latest_jobs = MMS_Password_Reset_Queue::latest_for_users( wp_list_pluck( (array) $rows, 'ID' ) );

		foreach ( (array) $rows as $row ) {
			$user               = get_userdata( (int) $row->ID );
			$applications       = MMS_Members::applications_for_user( (int) $row->ID );
			$companies          = array();
			$latest_status      = '';

			foreach ( $applications as $application ) {
				$meta        = MMS_Applications::get_meta( (int) $application['id'] );
				$company     = isset( $meta['company_name'] ) ? trim( (string) $meta['company_name'] ) : '';
				$reference   = isset( $application['reference'] ) ? (string) $application['reference'] : '';
				$companies[] = array(
					'id'        => (int) $application['id'],
					'label'     => '' !== $company ? $company : ( '' !== $reference ? $reference : '#' . (int) $application['id'] ),
					'reference' => $reference,
					'status'    => $application['status'],
				);

				if ( '' === $latest_status ) {
					$latest_status = $application['status'];
				}
			}

			$row->companies     = $companies;
			$row->latest_status = $latest_status;
			$row->has_member    = $user && in_array( 'mms_member', (array) $user->roles, true );
			$row->is_staff      = $user && MMS_Members::is_staff_account( $user );
			$row->reset_eligible = $user && ! $row->is_staff && is_email( $row->user_email );
			$row->reset_job      = isset( $latest_jobs[ (int) $row->ID ] ) ? $latest_jobs[ (int) $row->ID ] : null;
			$row->reset_active   = $row->reset_job && MMS_Password_Reset_Queue::is_active_status( $row->reset_job['status'] );
			$row->reset_available = $row->reset_eligible && ! $row->reset_active;
		}

		return array(
			'rows'  => is_array( $rows ) ? $rows : array(),
			'total' => $total,
		);
	}

	/**
	 * Render the searchable account directory.
	 *
	 * @return void
	 */
	private static function render_list() {
		$filters = self::current_filters();
		$result  = self::fetch_accounts( $filters );
		$pages   = max( 1, (int) ceil( $result['total'] / self::PER_PAGE ) );
		$base    = admin_url( 'admin.php?page=' . self::PAGE );
		$message = isset( $_GET['mms_msg'] ) ? sanitize_key( wp_unslash( $_GET['mms_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		?>
		<div class="wrap mms-wrap mms-admin-ui">
			<div class="mms-hero mms-hero-compact">
				<div>
					<p class="mms-hero-eyebrow"><?php esc_html_e( 'MACM Membership', 'mms-membership' ); ?></p>
					<h1><?php esc_html_e( 'Member Accounts', 'mms-membership' ); ?></h1>
					<p class="mms-hero-sub"><?php esc_html_e( 'Find a member login, review linked companies and update company or Person In Charge details.', 'mms-membership' ); ?></p>
				</div>
				<div class="mms-hero-actions">
					<a class="mms-btn mms-btn-ghost" href="<?php echo esc_url( admin_url( 'admin.php?page=' . MMS_Admin_Applications::PAGE ) ); ?>"><span class="dashicons dashicons-list-view" aria-hidden="true"></span><?php esc_html_e( 'Company List', 'mms-membership' ); ?></a>
					<a class="mms-btn mms-btn-ghost" href="<?php echo esc_url( admin_url( 'admin.php?page=' . MMS_Admin_Password_Resets::PAGE ) ); ?>"><span class="dashicons dashicons-email-alt" aria-hidden="true"></span><?php esc_html_e( 'Reset Links', 'mms-membership' ); ?></a>
					<a class="mms-btn mms-btn-ghost" href="<?php echo esc_url( admin_url( 'admin.php?page=mms-membership' ) ); ?>"><span class="dashicons dashicons-dashboard" aria-hidden="true"></span><?php esc_html_e( 'Dashboard', 'mms-membership' ); ?></a>
				</div>
			</div>

			<?php if ( 'profile_saved' === $message ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Member company details updated.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'profile_invalid' === $message ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'The selected account or company registration is invalid.', 'mms-membership' ); ?></p></div>
			<?php endif; ?>

			<?php if ( 'reset_queued' === $message ) : ?>
				<?php $reset_count = isset( $_GET['reset_count'] ) ? absint( wp_unslash( $_GET['reset_count'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<?php $reset_skipped = isset( $_GET['reset_skipped'] ) ? absint( wp_unslash( $_GET['reset_skipped'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $reset_skipped ? sprintf( __( '%1$d reset emails queued; %2$d accounts skipped.', 'mms-membership' ), $reset_count, $reset_skipped ) : _n( 'Password reset email queued.', '%d password reset emails queued.', $reset_count, 'mms-membership' ) ); ?></p></div>
			<?php elseif ( 'reset_throttled' === $message ) : ?>
				<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'Please wait one minute before submitting another reset request.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'reset_already_queued' === $message ) : ?>
				<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'A reset email is already active for that account.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'reset_cooldown' === $message ) : ?>
				<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'A reset email was sent recently. Please wait five minutes.', 'mms-membership' ); ?></p></div>
			<?php elseif ( in_array( $message, array( 'reset_staff', 'reset_invalid_email', 'reset_account_invalid', 'reset_failed' ), true ) ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The reset email could not be queued. Check the account eligibility and registered email.', 'mms-membership' ); ?></p></div>
			<?php endif; ?>

			<?php
			$backfill_remaining = self::count_backfill_candidates();
			$missing_email_companies = self::fetch_missing_email_companies();
			$backfill_last_id   = isset( $_GET['bf_last'] ) ? absint( wp_unslash( $_GET['bf_last'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$backfill_done      = isset( $_GET['bf_done'] ) && '1' === (string) wp_unslash( $_GET['bf_done'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( $backfill_done ) {
				$backfill_last_id = 0;
			}
			?>
			<?php if ( 'backfill' === $message ) : ?>
				<?php
				$bf_created = isset( $_GET['bf_created'] ) ? absint( wp_unslash( $_GET['bf_created'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$bf_linked  = isset( $_GET['bf_linked'] ) ? absint( wp_unslash( $_GET['bf_linked'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$bf_skipped = isset( $_GET['bf_skipped'] ) ? absint( wp_unslash( $_GET['bf_skipped'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$bf_failed  = isset( $_GET['bf_failed'] ) ? absint( wp_unslash( $_GET['bf_failed'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				?>
				<div class="notice <?php echo $bf_failed ? 'notice-warning' : 'notice-success'; ?> is-dismissible">
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: created, 2: linked, 3: skipped, 4: failed */
								__( 'Account backfill batch: %1$d created, %2$d linked, %3$d skipped (no usable email or staff email), %4$d failed.', 'mms-membership' ),
								$bf_created,
								$bf_linked,
								$bf_skipped,
								$bf_failed
							)
						);
						?>
					</p>
					<?php if ( ! $backfill_done ) : ?>
						<p><?php esc_html_e( 'More companies remain. Continue to process the next batch.', 'mms-membership' ); ?></p>
					<?php elseif ( $backfill_remaining > 0 ) : ?>
						<p><?php echo esc_html( sprintf( /* translators: %d: companies */ __( '%d companies still have no account. Review their email details or failures above and try again.', 'mms-membership' ), $backfill_remaining ) ); ?></p>
					<?php else : ?>
						<p><?php esc_html_e( 'All companies with a usable email now have a member account. No emails were sent.', 'mms-membership' ); ?></p>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<?php if ( 'emails_saved' === $message ) : ?>
				<?php
				$es_saved   = isset( $_GET['es_saved'] ) ? absint( wp_unslash( $_GET['es_saved'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$es_created = isset( $_GET['es_created'] ) ? absint( wp_unslash( $_GET['es_created'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$es_linked  = isset( $_GET['es_linked'] ) ? absint( wp_unslash( $_GET['es_linked'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$es_skipped = isset( $_GET['es_skipped'] ) ? absint( wp_unslash( $_GET['es_skipped'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$es_invalid = isset( $_GET['es_invalid'] ) ? absint( wp_unslash( $_GET['es_invalid'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$es_failed  = isset( $_GET['es_failed'] ) ? absint( wp_unslash( $_GET['es_failed'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				?>
				<div class="notice <?php echo ( $es_invalid || $es_failed || $es_skipped ) ? 'notice-warning' : 'notice-success'; ?> is-dismissible">
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: saved, 2: created, 3: linked */
								__( 'Emails saved: %1$d. Accounts created: %2$d; linked: %3$d.', 'mms-membership' ),
								$es_saved,
								$es_created,
								$es_linked
							)
						);
						?>
					</p>
					<?php if ( $es_skipped || $es_invalid || $es_failed ) : ?>
						<p>
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: skipped, 2: invalid, 3: failed */
									__( 'Skipped: %1$d (staff email or no longer eligible); invalid emails: %2$d; failed: %3$d.', 'mms-membership' ),
									$es_skipped,
									$es_invalid,
									$es_failed
								)
							);
							?>
						</p>
					<?php endif; ?>
					<p><?php esc_html_e( 'No emails were sent. Remaining companies stay listed below.', 'mms-membership' ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $backfill_remaining > 0 ) : ?>
				<div class="mms-backfill-panel">
					<div>
						<strong><?php esc_html_e( 'Missing member accounts', 'mms-membership' ); ?></strong>
						<p class="mms-muted">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %d: number of companies */
									_n(
										'%d company has a member record but no login account. Create it in batches of %2$d; no emails are sent.',
										'%d companies have a member record but no login account. Create them in batches of %2$d; no emails are sent.',
										$backfill_remaining,
										'mms-membership'
									),
									$backfill_remaining,
									self::BACKFILL_BATCH
								)
							);
							?>
						</p>
					</div>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mms-backfill-form" onsubmit="return confirm('<?php echo esc_js( __( 'Create or link member accounts for these companies? No emails will be sent.', 'mms-membership' ) ); ?>');">
						<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_BACKFILL ); ?>" />
						<input type="hidden" name="last_id" value="<?php echo esc_attr( $backfill_last_id ); ?>" />
						<?php wp_nonce_field( self::NONCE_BACKFILL ); ?>
						<button type="submit" class="mms-btn mms-btn-primary">
							<?php echo esc_html( sprintf( /* translators: %d: pending companies */ __( 'Create accounts (%d)', 'mms-membership' ), $backfill_remaining ) ); ?>
						</button>
					</form>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $missing_email_companies ) ) : ?>
				<div class="mms-card mms-backfill-emails">
					<h2><?php esc_html_e( 'Companies without email', 'mms-membership' ); ?></h2>
					<p class="mms-muted"><?php esc_html_e( 'These companies have no valid PIC or company email, so no account can be created. Enter an email for each company — it is saved to the PIC details and an account is created or linked immediately. No emails are sent.', 'mms-membership' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Save these emails and create member accounts? No emails will be sent.', 'mms-membership' ) ); ?>');">
						<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_EMAILS ); ?>" />
						<?php wp_nonce_field( self::NONCE_EMAILS ); ?>
						<table class="widefat striped mms-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Company', 'mms-membership' ); ?></th>
									<th><?php esc_html_e( 'Reference', 'mms-membership' ); ?></th>
									<th><?php esc_html_e( 'Status', 'mms-membership' ); ?></th>
									<th><?php esc_html_e( 'Email', 'mms-membership' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $missing_email_companies as $company ) : ?>
									<?php
									$company_name = isset( $company['company_name'] ) ? trim( (string) $company['company_name'] ) : '';
									$reference    = isset( $company['reference'] ) ? trim( (string) $company['reference'] ) : '';
									$pic_name     = isset( $company['pic_name'] ) ? trim( (string) $company['pic_name'] ) : '';
									$app_id       = (int) $company['id'];
									?>
									<tr>
										<td>
											<strong><?php echo esc_html( '' !== $company_name ? $company_name : ( '' !== $reference ? $reference : '#' . $app_id ) ); ?></strong>
											<?php if ( '' !== $pic_name ) : ?>
												<br /><span class="mms-muted"><?php echo esc_html( $pic_name ); ?></span>
											<?php endif; ?>
										</td>
										<td><?php echo esc_html( '' !== $reference ? $reference : '—' ); ?></td>
										<td><span class="mms-pill mms-status mms-status-<?php echo esc_attr( $company['status'] ); ?>"><?php echo esc_html( MMS_Status::label( $company['status'] ) ); ?></span></td>
										<td>
											<input type="email" name="emails[<?php echo esc_attr( $app_id ); ?>]" value="" placeholder="<?php esc_attr_e( 'name@company.com', 'mms-membership' ); ?>" maxlength="190" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: company name */ __( 'Email for %s', 'mms-membership' ), '' !== $company_name ? $company_name : '#' . $app_id ) ); ?>" />
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
						<div class="mms-form-actions">
							<button type="submit" class="mms-btn mms-btn-primary"><?php esc_html_e( 'Save emails & create accounts', 'mms-membership' ); ?></button>
						</div>
					</form>
				</div>
			<?php endif; ?>

			<div class="mms-toolbar">
				<form method="get" class="mms-filters">
					<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>" />
					<label for="mms-member-search" class="screen-reader-text"><?php esc_html_e( 'Search member accounts', 'mms-membership' ); ?></label>
					<input type="search" id="mms-member-search" name="s" value="<?php echo esc_attr( $filters['search'] ); ?>" placeholder="<?php esc_attr_e( 'Name, username, email, company or SSM no.', 'mms-membership' ); ?>" />
					<?php submit_button( __( 'Search', 'mms-membership' ), 'secondary', '', false ); ?>
					<?php if ( '' !== $filters['search'] ) : ?>
						<a class="mms-filters-reset" href="<?php echo esc_url( $base ); ?>"><?php esc_html_e( 'Reset', 'mms-membership' ); ?></a>
					<?php endif; ?>
				</form>
				<p class="mms-toolbar-count">
					<?php
					printf(
						/* translators: %d: number of member accounts */
						esc_html( _n( '%d account found.', '%d accounts found.', $result['total'], 'mms-membership' ) ),
						(int) $result['total']
					);
					?>
				</p>
			</div>

			<?php $available_count = count( array_filter( $result['rows'], static function ( $row ) { return $row->reset_available; } ) ); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( MMS_Admin_Password_Resets::ACTION_BULK ); ?>" />
				<input type="hidden" name="return" value="members" />
				<input type="hidden" name="return_search" value="<?php echo esc_attr( $filters['search'] ); ?>" />
				<input type="hidden" name="return_paged" value="<?php echo esc_attr( $filters['paged'] ); ?>" />
				<?php wp_nonce_field( MMS_Admin_Password_Resets::NONCE_BULK ); ?>

				<div class="mms-bulk-bar">
					<input type="checkbox" id="mms-check-all" aria-label="<?php esc_attr_e( 'Select all eligible accounts', 'mms-membership' ); ?>" <?php disabled( 0, $available_count ); ?> />
					<button type="submit" class="mms-btn mms-btn-primary mms-bulk-apply" <?php disabled( 0, $available_count ); ?>><?php esc_html_e( 'Send selected reset links', 'mms-membership' ); ?></button>
					<span class="mms-bulk-count"><?php esc_html_e( '0 selected', 'mms-membership' ); ?></span>
					<span class="mms-bulk-hint"><?php esc_html_e( 'Maximum 100 accounts per request. Delivery is queued and throttled.', 'mms-membership' ); ?></span>
				</div>

				<div class="mms-table-card">
				<table class="widefat striped mms-table mms-member-accounts-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Account', 'mms-membership' ); ?></th>
							<th><?php esc_html_e( 'Email', 'mms-membership' ); ?></th>
							<th><?php esc_html_e( 'Linked companies', 'mms-membership' ); ?></th>
							<th><?php esc_html_e( 'Latest status', 'mms-membership' ); ?></th>
							<th><?php esc_html_e( 'Reset email', 'mms-membership' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'mms-membership' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $result['rows'] ) ) : ?>
							<tr><td colspan="6" class="mms-table-empty"><?php esc_html_e( 'No member accounts match this search.', 'mms-membership' ); ?></td></tr>
						<?php else : ?>
							<?php foreach ( $result['rows'] as $row ) : ?>
								<?php
								$account_url = add_query_arg(
									array(
										'page' => self::PAGE,
										'user' => (int) $row->ID,
									),
									admin_url( 'admin.php' )
								);
								?>
								<tr>
									<td>
										<input type="checkbox" class="mms-check-row" name="user_ids[]" value="<?php echo esc_attr( (int) $row->ID ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Select %s', 'mms-membership' ), $row->user_login ) ); ?>" <?php checked( $row->reset_available ); disabled( ! $row->reset_available ); ?> />
											<strong><a href="<?php echo esc_url( $account_url ); ?>"><?php echo esc_html( '' !== $row->display_name ? $row->display_name : $row->user_login ); ?></a></strong><br /><span class="mms-muted mms-mono">@<?php echo esc_html( $row->user_login ); ?></span>
										<?php if ( $row->is_staff ) : ?>
											<br /><span class="mms-muted"><?php esc_html_e( 'Also has staff access', 'mms-membership' ); ?></span>
										<?php endif; ?>
									</td>
									<td><?php echo esc_html( $row->user_email ); ?></td>
									<td>
										<?php if ( empty( $row->companies ) ) : ?>
											<span class="mms-muted"><?php esc_html_e( 'No linked company', 'mms-membership' ); ?></span>
										<?php else : ?>
											<?php foreach ( $row->companies as $company_index => $company ) : ?>
												<?php
												$company_url = add_query_arg(
													array(
														'page'        => self::PAGE,
														'user'        => (int) $row->ID,
														'application' => $company['id'],
													),
													admin_url( 'admin.php' )
												);
												?>
												<a href="<?php echo esc_url( $company_url ); ?>"><?php echo esc_html( $company['label'] ); ?></a>
												<?php if ( '' !== $company['reference'] ) : ?>
													<br /><span class="mms-muted mms-mono"><?php echo esc_html( $company['reference'] ); ?></span>
												<?php endif; ?>
												<?php if ( $company_index < count( $row->companies ) - 1 ) : ?>
													<hr />
												<?php endif; ?>
											<?php endforeach; ?>
										<?php endif; ?>
									</td>
									<td>
										<?php if ( '' !== $row->latest_status ) : ?>
											<span class="mms-pill mms-status mms-status-<?php echo esc_attr( $row->latest_status ); ?>"><?php echo esc_html( MMS_Status::label( $row->latest_status ) ); ?></span>
										<?php else : ?>
											<span class="mms-muted">—</span>
										<?php endif; ?>
									</td>
									<td>
										<?php if ( $row->reset_job ) : ?>
											<span class="mms-pill <?php echo esc_attr( MMS_Admin_Password_Resets::tone( $row->reset_job['status'] ) ); ?>"><?php echo esc_html( MMS_Password_Reset_Queue::status_label( $row->reset_job['status'] ) ); ?></span>
											<br /><span class="mms-muted">#<?php echo esc_html( (int) $row->reset_job['id'] ); ?></span>
										<?php else : ?>
											<span class="mms-muted"><?php esc_html_e( 'No reset email queued', 'mms-membership' ); ?></span>
										<?php endif; ?>
									</td>
									<td>
										<div class="mms-row-actions">
											<a class="mms-btn mms-btn-outline" href="<?php echo esc_url( $account_url ); ?>"><?php echo esc_html( $row->is_staff ? __( 'View details', 'mms-membership' ) : __( 'Manage details', 'mms-membership' ) ); ?></a>
											<button type="submit" class="mms-btn mms-btn-ghost" name="single_user_id" value="<?php echo esc_attr( (int) $row->ID ); ?>" <?php disabled( ! $row->reset_available ); ?>><?php esc_html_e( 'Send reset link', 'mms-membership' ); ?></button>
										</div>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>

				<?php if ( $pages > 1 ) : ?>
					<div class="mms-pagination">
						<?php
						echo wp_kses_post(
							paginate_links(
								array(
									'base'      => add_query_arg(
										array(
											'page'   => self::PAGE,
											's'      => $filters['search'],
											'paged'  => '%#%',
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
					</div>
				<?php endif; ?>
				</div>
			</form>
		</div>
		<?php
	}

	/**
	 * Render one member account and its company editor.
	 *
	 * @param int $user_id Member user ID.
	 * @return void
	 */
	private static function render_account_detail( $user_id ) {
		$user = get_userdata( $user_id );

		if ( ! $user || ( ! in_array( 'mms_member', (array) $user->roles, true ) && ! MMS_Members::applications_for_user( $user_id ) ) ) {
			self::render_not_found();
			return;
		}

		$applications   = MMS_Members::applications_for_user( $user_id );
		$requested_id   = isset( $_GET['application'] ) ? absint( wp_unslash( $_GET['application'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$requested_app  = null;
		$invalid_app    = false;

		foreach ( $applications as $application ) {
			if ( (int) $application['id'] === $requested_id ) {
				$requested_app = $application;
				break;
			}
		}

		if ( $requested_id && ! $requested_app ) {
			$invalid_app = true;
		}

		$application = $requested_app ? $requested_app : ( ! empty( $applications ) ? $applications[0] : null );
		$meta        = $application ? MMS_Applications::get_meta( (int) $application['id'] ) : array();
		$states      = MMS_Membership_Types::get_states();
		$message     = isset( $_GET['mms_msg'] ) ? sanitize_key( wp_unslash( $_GET['mms_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$transient = get_transient( 'mms_member_profile_' . get_current_user_id() );
		if ( is_array( $transient ) && (int) ( $transient['application_id'] ?? 0 ) !== (int) ( $application ? $application['id'] : 0 ) ) {
			$transient = false;
		}
		$errors      = is_array( $transient ) && ! empty( $transient['errors'] ) ? (array) $transient['errors'] : array();

		if ( is_array( $transient ) && ! empty( $transient['values'] ) ) {
			$meta = array_merge( $meta, (array) $transient['values'] );
		}

		delete_transient( 'mms_member_profile_' . get_current_user_id() );

		$value = static function ( $key ) use ( $meta ) {
			return isset( $meta[ $key ] ) ? (string) $meta[ $key ] : '';
		};

		$back_url = admin_url( 'admin.php?page=' . self::PAGE );
		$is_staff = MMS_Members::is_staff_account( $user );
		$reset_job = MMS_Password_Reset_Queue::latest_for_user( $user_id );
		$reset_active = $reset_job && MMS_Password_Reset_Queue::is_active_status( $reset_job['status'] );
		$reset_eligible = ! $is_staff && is_email( $user->user_email );

		?>
		<div class="wrap mms-wrap mms-admin-ui">
			<div class="mms-hero mms-hero-compact">
				<div>
					<p class="mms-hero-eyebrow"><?php esc_html_e( 'Member account', 'mms-membership' ); ?></p>
					<h1><?php echo esc_html( $user->display_name ? $user->display_name : $user->user_login ); ?></h1>
					<p class="mms-hero-sub"><?php echo esc_html( $user->user_email ); ?></p>
				</div>
				<div class="mms-hero-actions">
					<a class="mms-btn mms-btn-ghost" href="<?php echo esc_url( $back_url ); ?>"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span><?php esc_html_e( 'All accounts', 'mms-membership' ); ?></a>
					<a class="mms-btn mms-btn-ghost" href="<?php echo esc_url( admin_url( 'admin.php?page=' . MMS_Admin_Password_Resets::PAGE ) ); ?>"><span class="dashicons dashicons-email-alt" aria-hidden="true"></span><?php esc_html_e( 'Reset Links', 'mms-membership' ); ?></a>
				</div>
			</div>

			<?php if ( 'profile_saved' === $message ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Company and Person In Charge details updated.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'reset_queued' === $message ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Password reset email queued for the registered account email.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'reset_throttled' === $message ) : ?>
				<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'Please wait one minute before submitting another reset request.', 'mms-membership' ); ?></p></div>
			<?php elseif ( 'reset_already_queued' === $message || 'reset_cooldown' === $message ) : ?>
				<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'A reset email is already active or was sent recently for this account.', 'mms-membership' ); ?></p></div>
			<?php elseif ( in_array( $message, array( 'reset_staff', 'reset_invalid_email', 'reset_account_invalid', 'reset_application_invalid', 'reset_failed' ), true ) ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The reset email could not be queued. Check the account eligibility, company link and registered email.', 'mms-membership' ); ?></p></div>
			<?php endif; ?>

			<?php if ( $invalid_app ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'That company is not linked to this member account.', 'mms-membership' ); ?></p></div>
			<?php endif; ?>

			<?php if ( ! empty( $errors ) ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'Please correct the following details:', 'mms-membership' ); ?></p><ul><?php foreach ( $errors as $error ) : ?><li><?php echo esc_html( $error ); ?></li><?php endforeach; ?></ul></div>
			<?php endif; ?>

			<?php if ( $is_staff ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'This login also has staff access. Member company editing and password resets are blocked for staff accounts.', 'mms-membership' ); ?></p></div>
			<?php endif; ?>

			<div class="mms-detail-grid">
				<div class="mms-card">
					<h2><?php esc_html_e( 'Login account', 'mms-membership' ); ?></h2>
					<table class="mms-kv">
						<tr><th><?php esc_html_e( 'Username', 'mms-membership' ); ?></th><td class="mms-mono"><?php echo esc_html( $user->user_login ); ?></td></tr>
						<tr><th><?php esc_html_e( 'Email', 'mms-membership' ); ?></th><td><?php echo esc_html( $user->user_email ); ?></td></tr>
						<tr><th><?php esc_html_e( 'Role', 'mms-membership' ); ?></th><td><?php echo esc_html( implode( ', ', $user->roles ) ); ?></td></tr>
						<tr><th><?php esc_html_e( 'Registered', 'mms-membership' ); ?></th><td><?php echo esc_html( mysql2date( get_option( 'date_format' ), $user->user_registered ) ); ?></td></tr>
					</table>

					<h3><?php esc_html_e( 'Password reset', 'mms-membership' ); ?></h3>
					<?php if ( $reset_job ) : ?>
						<p><span class="mms-pill <?php echo esc_attr( MMS_Admin_Password_Resets::tone( $reset_job['status'] ) ); ?>"><?php echo esc_html( MMS_Password_Reset_Queue::status_label( $reset_job['status'] ) ); ?></span> <span class="mms-muted">#<?php echo esc_html( (int) $reset_job['id'] ); ?></span></p>
					<?php else : ?>
						<p class="mms-muted"><?php esc_html_e( 'No reset email has been queued for this account.', 'mms-membership' ); ?></p>
					<?php endif; ?>
					<p><?php esc_html_e( 'The one-time link is sent only to the registered account email above and expires 72 hours after it is generated.', 'mms-membership' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="<?php echo esc_attr( MMS_Admin_Password_Resets::ACTION_REQUEST ); ?>" />
						<input type="hidden" name="return" value="member" />
						<input type="hidden" name="user_id" value="<?php echo esc_attr( $user_id ); ?>" />
						<input type="hidden" name="application_id" value="<?php echo esc_attr( (int) ( $application ? $application['id'] : 0 ) ); ?>" />
						<?php wp_nonce_field( MMS_Admin_Password_Resets::NONCE_REQUEST ); ?>
						<button type="submit" class="mms-btn mms-btn-primary" <?php disabled( ! $reset_eligible || $reset_active ); ?>><?php esc_html_e( 'Send reset link', 'mms-membership' ); ?></button>
					</form>
				</div>

				<div class="mms-card">
					<h2><?php esc_html_e( 'Linked companies', 'mms-membership' ); ?></h2>
					<?php if ( empty( $applications ) ) : ?>
						<p class="mms-muted"><?php esc_html_e( 'No company registration is linked to this account.', 'mms-membership' ); ?></p>
					<?php else : ?>
						<table class="widefat striped mms-table">
							<tbody>
								<?php foreach ( $applications as $linked ) : ?>
									<?php
									$linked_meta = MMS_Applications::get_meta( (int) $linked['id'] );
									$linked_name = ! empty( $linked_meta['company_name'] ) ? $linked_meta['company_name'] : ( ! empty( $linked['reference'] ) ? $linked['reference'] : '#' . (int) $linked['id'] );
									$linked_url  = add_query_arg(
										array(
											'page'        => self::PAGE,
											'user'        => $user_id,
											'application' => (int) $linked['id'],
										),
										admin_url( 'admin.php' )
									);
									?>
									<tr>
										<td><a href="<?php echo esc_url( $linked_url ); ?>"><?php echo esc_html( $linked_name ); ?></a><br /><span class="mms-muted"><?php echo esc_html( MMS_Status::label( $linked['status'] ) ); ?></span></td>
										<td><a class="mms-btn mms-btn-outline" href="<?php echo esc_url( $linked_url ); ?>"><?php esc_html_e( 'Edit details', 'mms-membership' ); ?></a></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</div>
			</div>

			<?php if ( $application && ! $invalid_app && ! $is_staff ) : ?>
				<h2 class="mms-section-title"><?php esc_html_e( 'Company and Person In Charge details', 'mms-membership' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
					<input type="hidden" name="user_id" value="<?php echo esc_attr( $user_id ); ?>" />
					<input type="hidden" name="application_id" value="<?php echo esc_attr( (int) $application['id'] ); ?>" />
					<?php wp_nonce_field( self::NONCE ); ?>

					<div class="mms-form-card">
						<h2><?php esc_html_e( 'Company details', 'mms-membership' ); ?></h2>
						<p><?php esc_html_e( 'These values are shared with the member portal, certificates and administrative records.', 'mms-membership' ); ?></p>
						<div class="mms-form-grid">
							<div class="mms-form-field is-wide">
								<label for="mms-member-company-name"><?php esc_html_e( 'Company name', 'mms-membership' ); ?> <span class="mms-req">*</span></label>
								<input type="text" id="mms-member-company-name" name="company_name" value="<?php echo esc_attr( $value( 'company_name' ) ); ?>" required maxlength="255" />
							</div>
							<div class="mms-form-field">
								<label for="mms-member-company-reg"><?php esc_html_e( 'SSM / ROS number', 'mms-membership' ); ?></label>
								<input type="text" id="mms-member-company-reg" name="company_reg_no" value="<?php echo esc_attr( $value( 'company_reg_no' ) ); ?>" maxlength="100" />
							</div>
							<div class="mms-form-field">
								<label for="mms-member-company-state"><?php esc_html_e( 'State', 'mms-membership' ); ?> <span class="mms-req">*</span></label>
								<select id="mms-member-company-state" name="company_state" required>
									<option value=""><?php esc_html_e( 'Select state', 'mms-membership' ); ?></option>
									<?php foreach ( $states as $state ) : ?>
										<option value="<?php echo esc_attr( $state['name'] ); ?>" <?php selected( $value( 'company_state' ), $state['name'] ); ?>><?php echo esc_html( $state['name'] ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>
							<div class="mms-form-field">
								<label for="mms-member-company-phone"><?php esc_html_e( 'Phone', 'mms-membership' ); ?></label>
								<input type="tel" id="mms-member-company-phone" name="company_phone" value="<?php echo esc_attr( $value( 'company_phone' ) ); ?>" maxlength="40" />
							</div>
							<div class="mms-form-field">
								<label for="mms-member-company-email"><?php esc_html_e( 'Company email', 'mms-membership' ); ?></label>
								<input type="email" id="mms-member-company-email" name="company_email" value="<?php echo esc_attr( $value( 'company_email' ) ); ?>" maxlength="190" />
							</div>
							<div class="mms-form-field">
								<label for="mms-member-company-website"><?php esc_html_e( 'Website', 'mms-membership' ); ?></label>
								<input type="url" id="mms-member-company-website" name="company_website" value="<?php echo esc_attr( $value( 'company_website' ) ); ?>" maxlength="190" placeholder="https://" />
							</div>
							<div class="mms-form-field is-wide">
								<label for="mms-member-company-address"><?php esc_html_e( 'Address', 'mms-membership' ); ?></label>
								<textarea id="mms-member-company-address" name="company_address" rows="3"><?php echo esc_textarea( $value( 'company_address' ) ); ?></textarea>
							</div>
						</div>
					</div>

					<div class="mms-form-card">
						<h2><?php esc_html_e( 'Person In Charge', 'mms-membership' ); ?></h2>
						<p><?php esc_html_e( 'The primary contact for this company registration.', 'mms-membership' ); ?></p>
						<div class="mms-form-grid">
							<div class="mms-form-field">
								<label for="mms-member-pic-name"><?php esc_html_e( 'Name', 'mms-membership' ); ?> <span class="mms-req">*</span></label>
								<input type="text" id="mms-member-pic-name" name="pic_name" value="<?php echo esc_attr( $value( 'pic_name' ) ); ?>" required maxlength="190" />
							</div>
							<div class="mms-form-field">
								<label for="mms-member-pic-position"><?php esc_html_e( 'Position', 'mms-membership' ); ?></label>
								<input type="text" id="mms-member-pic-position" name="pic_position" value="<?php echo esc_attr( $value( 'pic_position' ) ); ?>" maxlength="120" />
							</div>
							<div class="mms-form-field">
								<label for="mms-member-pic-ic"><?php esc_html_e( 'IC / passport', 'mms-membership' ); ?></label>
								<input type="text" id="mms-member-pic-ic" name="pic_ic" value="<?php echo esc_attr( $value( 'pic_ic' ) ); ?>" maxlength="30" />
							</div>
							<div class="mms-form-field">
								<label for="mms-member-pic-phone"><?php esc_html_e( 'Phone', 'mms-membership' ); ?></label>
								<input type="tel" id="mms-member-pic-phone" name="pic_phone" value="<?php echo esc_attr( $value( 'pic_phone' ) ); ?>" maxlength="40" />
							</div>
							<div class="mms-form-field">
								<label for="mms-member-pic-email"><?php esc_html_e( 'Email', 'mms-membership' ); ?> <span class="mms-req">*</span></label>
								<input type="email" id="mms-member-pic-email" name="pic_email" value="<?php echo esc_attr( $value( 'pic_email' ) ); ?>" required maxlength="190" />
							</div>
						</div>
					</div>

					<div class="mms-form-actions">
						<button type="submit" class="mms-btn mms-btn-primary"><?php esc_html_e( 'Save member details', 'mms-membership' ); ?></button>
						<a class="mms-btn mms-btn-outline" href="<?php echo esc_url( $back_url ); ?>"><?php esc_html_e( 'Cancel', 'mms-membership' ); ?></a>
					</div>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Save sanitized company and PIC metadata.
	 *
	 * @return void
	 */
	public static function handle_profile_save() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage member accounts.', 'mms-membership' ) );
		}

		check_admin_referer( self::NONCE );

		$user_id        = isset( $_POST['user_id'] ) ? absint( wp_unslash( $_POST['user_id'] ) ) : 0;
		$application_id = isset( $_POST['application_id'] ) ? absint( wp_unslash( $_POST['application_id'] ) ) : 0;
		$list_url       = admin_url( 'admin.php?page=' . self::PAGE );
		$user           = $user_id ? get_userdata( $user_id ) : false;
		$application    = $application_id ? MMS_Applications::get( $application_id ) : null;

		if ( ! $user || ! $application || (int) $application['member_user_id'] !== $user_id || MMS_Members::is_staff_account( $user ) ) {
			wp_safe_redirect( add_query_arg( 'mms_msg', 'profile_invalid', $list_url ) );
			exit;
		}

		$existing = MMS_Applications::get_meta( $application_id );
		$data     = $existing;
		$data['extra'] = ! empty( $existing['extra'] ) ? json_decode( $existing['extra'], true ) : array();
		if ( ! is_array( $data['extra'] ) ) {
			$data['extra'] = array();
		}

		$data['company_name']    = mb_substr( sanitize_text_field( wp_unslash( $_POST['company_name'] ?? '' ) ), 0, 255 );
		$data['company_reg_no']  = mb_substr( sanitize_text_field( wp_unslash( $_POST['company_reg_no'] ?? '' ) ), 0, 100 );
		$data['company_address'] = sanitize_textarea_field( wp_unslash( $_POST['company_address'] ?? '' ) );
		$data['company_phone']   = mb_substr( sanitize_text_field( wp_unslash( $_POST['company_phone'] ?? '' ) ), 0, 40 );
		$data['company_state']   = mb_substr( sanitize_text_field( wp_unslash( $_POST['company_state'] ?? '' ) ), 0, 100 );
		$data['pic_name']        = mb_substr( sanitize_text_field( wp_unslash( $_POST['pic_name'] ?? '' ) ), 0, 190 );
		$data['pic_ic']          = mb_substr( sanitize_text_field( wp_unslash( $_POST['pic_ic'] ?? '' ) ), 0, 30 );
		$data['pic_position']    = mb_substr( sanitize_text_field( wp_unslash( $_POST['pic_position'] ?? '' ) ), 0, 120 );
		$data['pic_phone']       = mb_substr( sanitize_text_field( wp_unslash( $_POST['pic_phone'] ?? '' ) ), 0, 40 );

		$company_email_raw = sanitize_email( wp_unslash( $_POST['company_email'] ?? '' ) );
		$pic_email_raw     = sanitize_email( wp_unslash( $_POST['pic_email'] ?? '' ) );
		$website_raw       = sanitize_text_field( wp_unslash( $_POST['company_website'] ?? '' ) );

		$data['company_email'] = mb_substr( $company_email_raw, 0, 190 );
		$data['pic_email']     = mb_substr( $pic_email_raw, 0, 190 );
		$data['company_website'] = '' !== $website_raw ? mb_substr( esc_url_raw( $website_raw ), 0, 190 ) : '';

		$errors = array();

		if ( '' === $data['company_name'] ) {
			$errors[] = __( 'Company name is required.', 'mms-membership' );
		}

		if ( '' === $data['company_state'] || ! in_array( $data['company_state'], wp_list_pluck( MMS_Membership_Types::get_states(), 'name' ), true ) ) {
			$errors[] = __( 'Choose a valid state.', 'mms-membership' );
		}

		if ( '' === $data['pic_name'] ) {
			$errors[] = __( 'Person In Charge name is required.', 'mms-membership' );
		}

		if ( '' === $data['pic_email'] || ! is_email( $data['pic_email'] ) ) {
			$errors[] = __( 'Enter a valid Person In Charge email.', 'mms-membership' );
		}

		if ( '' !== trim( (string) ( $_POST['company_email'] ?? '' ) ) && ( '' === $data['company_email'] || ! is_email( $data['company_email'] ) ) ) {
			$errors[] = __( 'Enter a valid company email.', 'mms-membership' );
		}

		if ( '' !== $website_raw && ! preg_match( '#^https?://#i', $data['company_website'] ) ) {
			$errors[] = __( 'Website must use http or https.', 'mms-membership' );
		}

		if ( '' !== $data['company_reg_no'] && $data['company_reg_no'] !== (string) ( $existing['company_reg_no'] ?? '' ) && MMS_Applications::meta_exists( 'company_reg_no', $data['company_reg_no'], $application_id ) ) {
			$errors[] = __( 'This SSM / ROS number is already registered to another company.', 'mms-membership' );
		}

		if ( '' !== $data['pic_email'] && $data['pic_email'] !== (string) ( $existing['pic_email'] ?? '' ) && MMS_Applications::meta_exists( 'pic_email', $data['pic_email'], $application_id ) ) {
			$errors[] = __( 'This Person In Charge email is already used by another company.', 'mms-membership' );
		}

		$redirect_url = add_query_arg(
			array(
				'page'        => self::PAGE,
				'user'        => $user_id,
				'application' => $application_id,
			),
			admin_url( 'admin.php' )
		);

		if ( ! empty( $errors ) ) {
			set_transient(
				'mms_member_profile_' . get_current_user_id(),
				array(
					'application_id' => $application_id,
					'errors'         => $errors,
					'values'         => $data,
				),
				60
			);

			wp_safe_redirect( $redirect_url );
			exit;
		}

		MMS_Applications::save_meta( $application_id, $data );
		MMS_Applications::log(
			$application_id,
			'member_profile_updated',
			sprintf(
				/* translators: %s: staff display name */
				'Company and Person In Charge details updated by %s.',
				wp_get_current_user()->display_name
			),
			get_current_user_id()
		);

		delete_transient( 'mms_member_profile_' . get_current_user_id() );
		wp_safe_redirect( add_query_arg( 'mms_msg', 'profile_saved', $redirect_url ) );
		exit;
	}

	/**
	 * Render a missing account state.
	 *
	 * @return void
	 */
	private static function render_not_found() {
		?>
		<div class="wrap mms-wrap mms-admin-ui">
			<h1><?php esc_html_e( 'Member account not found', 'mms-membership' ); ?></h1>
			<p><a class="mms-btn mms-btn-outline" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ); ?>"><?php esc_html_e( 'Back to Member Accounts', 'mms-membership' ); ?></a></p>
		</div>
		<?php
	}
}
