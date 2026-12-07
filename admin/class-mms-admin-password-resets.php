<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MMS_Admin_Password_Resets {

	const PAGE       = 'mms-password-resets';
	const ACTION_REQUEST = 'mms_reset_request';
	const ACTION_BULK    = 'mms_reset_bulk';
	const ACTION_RETRY   = 'mms_reset_retry';
	const ACTION_CANCEL  = 'mms_reset_cancel';
	const NONCE_REQUEST  = 'mms_admin_reset_request';
	const NONCE_BULK     = 'mms_admin_reset_bulk';
	const NONCE_RETRY    = 'mms_admin_reset_retry';
	const NONCE_CANCEL   = 'mms_admin_reset_cancel';
	const PER_PAGE       = 30;
	const BULK_LIMIT     = 100;
	const CAPABILITY     = 'mms_manage_members';

	public static function init() {
		add_action( 'admin_post_' . self::ACTION_REQUEST, array( __CLASS__, 'handle_request' ) );
		add_action( 'admin_post_' . self::ACTION_BULK, array( __CLASS__, 'handle_bulk' ) );
		add_action( 'admin_post_' . self::ACTION_RETRY, array( __CLASS__, 'handle_retry' ) );
		add_action( 'admin_post_' . self::ACTION_CANCEL, array( __CLASS__, 'handle_cancel' ) );
	}

	public static function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage password reset links.', 'mms-membership' ) );
		}

		$filters = self::current_filters();
		$result  = self::fetch_jobs( $filters );
		$counts  = MMS_Password_Reset_Queue::status_counts();
		$pages   = max( 1, (int) ceil( $result['total'] / self::PER_PAGE ) );
		$base    = admin_url( 'admin.php?page=' . self::PAGE );
		$message = isset( $_GET['mms_msg'] ) ? sanitize_key( wp_unslash( $_GET['mms_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$next    = (int) get_option( MMS_Password_Reset_Queue::NEXT_SEND_OPTION, 0 );

		?>
		<div class="wrap mms-wrap mms-admin-ui">
			<div class="mms-hero mms-hero-compact">
				<div>
					<p class="mms-hero-eyebrow"><?php esc_html_e( 'MACM Membership', 'mms-membership' ); ?></p>
					<h1><?php esc_html_e( 'Password Reset Links', 'mms-membership' ); ?></h1>
					<p class="mms-hero-sub"><?php esc_html_e( 'Queue one-time reset emails for member accounts and monitor delivery attempts.', 'mms-membership' ); ?></p>
				</div>
				<div class="mms-hero-actions">
					<a class="mms-btn mms-btn-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . MMS_Admin_Members::PAGE ) ); ?>"><span class="dashicons dashicons-admin-users" aria-hidden="true"></span><?php esc_html_e( 'Choose member accounts', 'mms-membership' ); ?></a>
					<a class="mms-btn mms-btn-ghost" href="<?php echo esc_url( admin_url( 'admin.php?page=mms-membership' ) ); ?>"><span class="dashicons dashicons-dashboard" aria-hidden="true"></span><?php esc_html_e( 'Dashboard', 'mms-membership' ); ?></a>
				</div>
			</div>

			<?php self::render_notice( $message ); ?>

			<div class="mms-detail-grid">
				<div class="mms-card">
					<h2><?php esc_html_e( 'Queue overview', 'mms-membership' ); ?></h2>
					<table class="mms-kv">
						<tbody>
							<tr><th><?php esc_html_e( 'Queued', 'mms-membership' ); ?></th><td><?php echo esc_html( number_format_i18n( $counts['queued'] ) ); ?></td></tr>
							<tr><th><?php esc_html_e( 'Processing', 'mms-membership' ); ?></th><td><?php echo esc_html( number_format_i18n( $counts['processing'] ) ); ?></td></tr>
							<tr><th><?php esc_html_e( 'Retry scheduled', 'mms-membership' ); ?></th><td><?php echo esc_html( number_format_i18n( $counts['retry_wait'] ) ); ?></td></tr>
							<tr><th><?php esc_html_e( 'Sent', 'mms-membership' ); ?></th><td><?php echo esc_html( number_format_i18n( $counts['sent'] ) ); ?></td></tr>
							<tr><th><?php esc_html_e( 'Failed', 'mms-membership' ); ?></th><td><?php echo esc_html( number_format_i18n( $counts['dead'] ) ); ?></td></tr>
							<tr><th><?php esc_html_e( 'Cancelled', 'mms-membership' ); ?></th><td><?php echo esc_html( number_format_i18n( $counts['cancelled'] ) ); ?></td></tr>
						</tbody>
					</table>
				</div>
				<div class="mms-card">
					<h2><?php esc_html_e( 'Safe bulk delivery', 'mms-membership' ); ?></h2>
					<p><?php esc_html_e( 'The queue processes up to 10 emails per minute with at least 30 seconds between attempts. Each account receives no more than one reset email every five minutes.', 'mms-membership' ); ?></p>
					<p><?php esc_html_e( 'Failed deliveries are retried with increasing delays, up to five attempts. Use a reliable transactional mail service and keep WP-Cron running.', 'mms-membership' ); ?></p>
					<p class="mms-muted"><?php esc_html_e( '“Sent” means the WordPress mail transport accepted the message; it does not confirm inbox delivery. WP-Cron normally runs when the site receives traffic.', 'mms-membership' ); ?></p>
					<?php if ( $next > time() ) : ?>
						<p><span class="mms-pill is-under_review"><?php printf( esc_html__( 'Next send slot: %s', 'mms-membership' ), esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next ) ) ); ?></span></p>
					<?php endif; ?>
				</div>
			</div>

			<div class="mms-toolbar">
				<form method="get" class="mms-filters">
					<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>" />
					<label for="mms-reset-status" class="screen-reader-text"><?php esc_html_e( 'Queue status', 'mms-membership' ); ?></label>
					<select id="mms-reset-status" name="status">
						<option value=""><?php esc_html_e( 'All statuses', 'mms-membership' ); ?></option>
						<?php foreach ( array( 'queued', 'processing', 'retry_wait', 'sent', 'dead', 'cancelled' ) as $status ) : ?>
							<option value="<?php echo esc_attr( $status ); ?>" <?php selected( $filters['status'], $status ); ?>><?php echo esc_html( MMS_Password_Reset_Queue::status_label( $status ) ); ?></option>
						<?php endforeach; ?>
					</select>
					<label for="mms-reset-search" class="screen-reader-text"><?php esc_html_e( 'Search reset queue', 'mms-membership' ); ?></label>
					<input type="search" id="mms-reset-search" name="s" value="<?php echo esc_attr( $filters['search'] ); ?>" placeholder="<?php esc_attr_e( 'Account, email, company or reference', 'mms-membership' ); ?>" />
					<?php submit_button( __( 'Filter', 'mms-membership' ), 'secondary', '', false ); ?>
					<?php if ( '' !== $filters['status'] || '' !== $filters['search'] ) : ?>
						<a class="mms-filters-reset" href="<?php echo esc_url( $base ); ?>"><?php esc_html_e( 'Reset', 'mms-membership' ); ?></a>
					<?php endif; ?>
				</form>
				<p class="mms-toolbar-count"><?php printf( esc_html( _n( '%d reset job.', '%d reset jobs.', $result['total'], 'mms-membership' ) ), (int) $result['total'] ); ?></p>
			</div>

			<div class="mms-table-card">
				<table class="widefat striped mms-table mms-reset-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Job', 'mms-membership' ); ?></th>
							<th><?php esc_html_e( 'Account', 'mms-membership' ); ?></th>
							<th><?php esc_html_e( 'Company', 'mms-membership' ); ?></th>
							<th><?php esc_html_e( 'Status', 'mms-membership' ); ?></th>
							<th><?php esc_html_e( 'Attempts', 'mms-membership' ); ?></th>
							<th><?php esc_html_e( 'Requested', 'mms-membership' ); ?></th>
							<th><?php esc_html_e( 'Next / sent', 'mms-membership' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'mms-membership' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $result['rows'] ) ) : ?>
							<tr><td colspan="8" class="mms-table-empty"><?php esc_html_e( 'No password reset jobs match these filters.', 'mms-membership' ); ?></td></tr>
						<?php else : ?>
							<?php foreach ( $result['rows'] as $job ) : ?>
								<?php
								$job_id       = (int) $job['id'];
								$member_url   = add_query_arg( array( 'page' => MMS_Admin_Members::PAGE, 'user' => (int) $job['user_id'] ), admin_url( 'admin.php' ) );
								$account_name = '' !== (string) $job['user_name'] ? $job['user_name'] : '#' . (int) $job['user_id'];
								$next_time    = self::next_time( $job );
								?>
								<tr>
									<td class="mms-mono">#<?php echo esc_html( $job_id ); ?></td>
									<td>
										<?php if ( (int) $job['user_id'] > 0 ) : ?>
											<a href="<?php echo esc_url( $member_url ); ?>"><?php echo esc_html( $account_name ); ?></a><br />
										<?php else : ?>
											<strong><?php echo esc_html( $account_name ); ?></strong><br />
										<?php endif; ?>
										<span class="mms-muted mms-mono"><?php echo esc_html( '' !== (string) $job['user_login'] ? '@' . $job['user_login'] : 'Deleted account' ); ?></span>
									</td>
									<td>
										<?php echo esc_html( '' !== (string) $job['company_name'] ? $job['company_name'] : '—' ); ?>
										<?php if ( '' !== (string) $job['reference'] ) : ?><br /><span class="mms-muted mms-mono"><?php echo esc_html( $job['reference'] ); ?></span><?php endif; ?>
									</td>
									<td>
										<span class="mms-pill <?php echo esc_attr( self::tone( $job['status'] ) ); ?>"><?php echo esc_html( MMS_Password_Reset_Queue::status_label( $job['status'] ) ); ?></span>
										<?php if ( ! empty( $job['last_error_message'] ) ) : ?><br /><span class="mms-muted"><?php echo esc_html( $job['last_error_message'] ); ?></span><?php endif; ?>
									</td>
									<td><?php echo esc_html( (int) $job['attempts'] . ' / ' . (int) $job['max_attempts'] ); ?></td>
									<td><?php echo esc_html( self::format_date( $job['created_at'] ) ); ?><br /><span class="mms-muted"><?php echo esc_html( self::source_label( $job['source'] ) ); ?></span></td>
									<td><?php echo esc_html( $next_time ); ?></td>
									<td>
										<div class="mms-row-actions">
											<?php if ( in_array( $job['status'], array( 'dead', 'cancelled' ), true ) ) : ?>
												<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
													<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_RETRY ); ?>" />
													<input type="hidden" name="job_id" value="<?php echo esc_attr( $job_id ); ?>" />
													<input type="hidden" name="status" value="<?php echo esc_attr( $filters['status'] ); ?>" />
													<input type="hidden" name="s" value="<?php echo esc_attr( $filters['search'] ); ?>" />
													<input type="hidden" name="paged" value="<?php echo esc_attr( $filters['paged'] ); ?>" />
													<?php wp_nonce_field( self::NONCE_RETRY ); ?>
													<button type="submit" class="mms-btn mms-btn-outline"><?php esc_html_e( 'Retry', 'mms-membership' ); ?></button>
												</form>
											<?php endif; ?>
											<?php if ( MMS_Password_Reset_Queue::is_active_status( $job['status'] ) ) : ?>
												<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-mms-confirm="<?php esc_attr_e( 'Cancel this reset email? Any link already sent will stop working.', 'mms-membership' ); ?>">
													<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_CANCEL ); ?>" />
													<input type="hidden" name="job_id" value="<?php echo esc_attr( $job_id ); ?>" />
													<input type="hidden" name="status" value="<?php echo esc_attr( $filters['status'] ); ?>" />
													<input type="hidden" name="s" value="<?php echo esc_attr( $filters['search'] ); ?>" />
													<input type="hidden" name="paged" value="<?php echo esc_attr( $filters['paged'] ); ?>" />
													<?php wp_nonce_field( self::NONCE_CANCEL ); ?>
													<button type="submit" class="mms-btn mms-btn-ghost"><?php esc_html_e( 'Cancel', 'mms-membership' ); ?></button>
												</form>
											<?php endif; ?>
										</div>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>

				<?php if ( $pages > 1 ) : ?>
					<div class="mms-pagination">
						<?php echo wp_kses_post( paginate_links( array(
							'base'      => add_query_arg( array( 'page' => self::PAGE, 'status' => $filters['status'], 's' => $filters['search'], 'paged' => '%#%' ), admin_url( 'admin.php' ) ),
							'format'    => '',
							'current'   => $filters['paged'],
							'total'     => $pages,
							'prev_text' => '&laquo;',
							'next_text' => '&raquo;',
						) ) ); ?>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	public static function handle_request() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage password reset links.', 'mms-membership' ), 403 );
		}

		check_admin_referer( self::NONCE_REQUEST );

		$user_id        = isset( $_POST['user_id'] ) ? absint( wp_unslash( $_POST['user_id'] ) ) : 0;
		$application_id = isset( $_POST['application_id'] ) ? absint( wp_unslash( $_POST['application_id'] ) ) : 0;
		$requester_id   = get_current_user_id();

		if ( ! MMS_Password_Reset_Queue::request_allowed( $requester_id ) ) {
			self::redirect( $_POST, 'reset_throttled' );
		}

		MMS_Password_Reset_Queue::record_request( $requester_id );
		$result = MMS_Password_Reset_Queue::enqueue( $user_id, $application_id, $requester_id, $application_id ? 'company' : 'admin' );

		if ( is_wp_error( $result ) ) {
			self::redirect( $_POST, self::message_for_error( $result ) );
		}

		self::redirect( $_POST, 'reset_queued' );
	}

	public static function handle_bulk() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage password reset links.', 'mms-membership' ), 403 );
		}

		check_admin_referer( self::NONCE_BULK );

		$requester_id = get_current_user_id();
		if ( ! MMS_Password_Reset_Queue::request_allowed( $requester_id ) ) {
			self::redirect( $_POST, 'reset_throttled' );
		}

		MMS_Password_Reset_Queue::record_request( $requester_id );

		$single_user_id = isset( $_POST['single_user_id'] ) ? absint( wp_unslash( $_POST['single_user_id'] ) ) : 0;
		if ( $single_user_id ) {
			$application_id = isset( $_POST['single_application_id'] ) ? absint( wp_unslash( $_POST['single_application_id'] ) ) : 0;
			$result = MMS_Password_Reset_Queue::enqueue( $single_user_id, $application_id, $requester_id, 'member_list' );
			self::redirect( $_POST, is_wp_error( $result ) ? self::message_for_error( $result ) : 'reset_queued' );
		}

		$raw_ids = isset( $_POST['user_ids'] ) && is_array( $_POST['user_ids'] ) ? wp_unslash( $_POST['user_ids'] ) : array();
		$user_ids = array_values( array_unique( array_filter( array_map( 'absint', $raw_ids ) ) ) );
		$user_ids = array_slice( $user_ids, 0, self::BULK_LIMIT );

		if ( ! $user_ids ) {
			self::redirect( $_POST, 'reset_no_selection' );
		}

		$queued  = 0;
		$skipped = 0;
		foreach ( $user_ids as $user_id ) {
			$result = MMS_Password_Reset_Queue::enqueue( $user_id, 0, $requester_id, 'bulk' );
			if ( is_wp_error( $result ) ) {
				$skipped++;
			} else {
				$queued++;
			}
		}

		self::redirect( $_POST, 'reset_queued', array( 'reset_count' => $queued, 'reset_skipped' => $skipped ) );
	}

	public static function handle_retry() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage password reset links.', 'mms-membership' ), 403 );
		}

		check_admin_referer( self::NONCE_RETRY );
		$job_id = isset( $_POST['job_id'] ) ? absint( wp_unslash( $_POST['job_id'] ) ) : 0;
		$result = MMS_Password_Reset_Queue::retry( $job_id );
		self::redirect( $_POST, is_wp_error( $result ) ? self::message_for_error( $result ) : 'reset_retry_queued' );
	}

	public static function handle_cancel() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage password reset links.', 'mms-membership' ), 403 );
		}

		check_admin_referer( self::NONCE_CANCEL );
		$job_id  = isset( $_POST['job_id'] ) ? absint( wp_unslash( $_POST['job_id'] ) ) : 0;
		$cancelled = MMS_Password_Reset_Queue::cancel( $job_id, 'admin' );
		self::redirect( $_POST, $cancelled ? 'reset_cancelled' : 'reset_cancel_invalid' );
	}

	private static function current_filters() {
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		if ( ! in_array( $status, array( 'queued', 'processing', 'retry_wait', 'sent', 'dead', 'cancelled' ), true ) ) {
			$status = '';
		}

		return array(
			'status' => $status,
			'search' => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
			'paged'  => max( 1, isset( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 1 ),
		);
	}

	private static function fetch_jobs( $filters ) {
		global $wpdb;

		$queue = MMS_DB::table( MMS_DB::PASSWORD_RESET_QUEUE );
		$users = $wpdb->users;
		$apps  = MMS_DB::table( MMS_DB::APPLICATION );
		$meta  = MMS_DB::table( MMS_DB::APPLICATION_META );
		$from  = "FROM {$queue} q LEFT JOIN {$users} u ON u.ID = q.user_id LEFT JOIN {$apps} a ON a.id = q.application_id LEFT JOIN {$meta} m ON m.application_id = q.application_id";
		$where = array( '1=1' );
		$params = array();

		if ( '' !== $filters['status'] ) {
			$where[]  = 'q.status = %s';
			$params[] = $filters['status'];
		}

		if ( '' !== $filters['search'] ) {
			$like     = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
			$where[]  = '(u.user_login LIKE %s OR u.user_email LIKE %s OR u.display_name LIKE %s OR m.company_name LIKE %s OR a.reference LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$where_sql = implode( ' AND ', $where );
		$count_sql = "SELECT COUNT(*) {$from} WHERE {$where_sql}";
		$total     = $params ? (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : (int) $wpdb->get_var( $count_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$offset    = ( $filters['paged'] - 1 ) * self::PER_PAGE;
		$rows      = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT q.*, u.user_login, u.display_name AS user_name, a.reference, m.company_name {$from} WHERE {$where_sql} ORDER BY q.id DESC LIMIT %d OFFSET %d",
				array_merge( $params, array( self::PER_PAGE, $offset ) )
			),
			ARRAY_A
		);

		return array( 'rows' => is_array( $rows ) ? $rows : array(), 'total' => $total );
	}

	private static function render_notice( $message ) {
		$queued  = isset( $_GET['reset_count'] ) ? absint( wp_unslash( $_GET['reset_count'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$skipped = isset( $_GET['reset_skipped'] ) ? absint( wp_unslash( $_GET['reset_skipped'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notices = array(
			'reset_queued'          => array( 'success', _n( 'Password reset email queued.', '%d password reset emails queued.', $queued, 'mms-membership' ) ),
			'reset_retry_queued'    => array( 'success', __( 'The reset email was queued for another attempt.', 'mms-membership' ) ),
			'reset_cancelled'       => array( 'success', __( 'The reset email was cancelled.', 'mms-membership' ) ),
			'reset_throttled'       => array( 'warning', __( 'Please wait one minute before submitting another reset request.', 'mms-membership' ) ),
			'reset_no_selection'    => array( 'warning', __( 'Select at least one eligible member account.', 'mms-membership' ) ),
			'reset_already_queued'  => array( 'warning', __( 'A reset email is already active for that account.', 'mms-membership' ) ),
			'reset_cooldown'        => array( 'warning', __( 'A reset email was sent recently. Please wait five minutes.', 'mms-membership' ) ),
			'reset_staff'           => array( 'error', __( 'Staff accounts cannot receive member reset links.', 'mms-membership' ) ),
			'reset_invalid_email'   => array( 'error', __( 'The registered account email is not valid.', 'mms-membership' ) ),
			'reset_account_invalid' => array( 'error', __( 'The selected member account could not be found.', 'mms-membership' ) ),
			'reset_application_invalid' => array( 'error', __( 'The selected company is not linked to that account.', 'mms-membership' ) ),
			'reset_failed'          => array( 'error', __( 'The reset email could not be queued.', 'mms-membership' ) ),
			'reset_cancel_invalid'  => array( 'error', __( 'That reset job can no longer be cancelled.', 'mms-membership' ) ),
			'reset_retry_invalid'   => array( 'error', __( 'That reset job cannot be retried right now.', 'mms-membership' ) ),
		);

		if ( ! isset( $notices[ $message ] ) ) {
			return;
		}

		$notice = $notices[ $message ];
		$text   = $notice[1];
		if ( 'reset_queued' === $message && $skipped ) {
			$text = sprintf(
				/* translators: 1: queued count, 2: skipped count */
				__( '%1$d reset emails queued; %2$d accounts were skipped because they were ineligible, already queued or in cooldown.', 'mms-membership' ),
				$queued,
				$skipped
			);
		}

		printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $notice[0] ), esc_html( $text ) );
	}

	private static function message_for_error( $error ) {
		$map = array(
			'mms_reset_invalid_account'      => 'reset_account_invalid',
			'mms_reset_invalid_application'  => 'reset_application_invalid',
			'mms_reset_invalid_email'        => 'reset_invalid_email',
			'mms_reset_staff'                => 'reset_staff',
			'mms_reset_already_queued'       => 'reset_already_queued',
			'mms_reset_cooldown'             => 'reset_cooldown',
			'mms_reset_retry_invalid'        => 'reset_retry_invalid',
		);

		return isset( $map[ $error->get_error_code() ] ) ? $map[ $error->get_error_code() ] : 'reset_failed';
	}

	private static function redirect( $data, $message, $extra = array() ) {
		$return         = isset( $data['return'] ) ? sanitize_key( wp_unslash( $data['return'] ) ) : 'queue';
		$user_id        = isset( $data['user_id'] ) ? absint( wp_unslash( $data['user_id'] ) ) : 0;
		$application_id = isset( $data['application_id'] ) ? absint( wp_unslash( $data['application_id'] ) ) : 0;
		$args           = array_merge( array( 'mms_msg' => $message ), $extra );

		if ( 'member' === $return ) {
			$url = add_query_arg(
				array_merge( $args, array(
					'page'        => MMS_Admin_Members::PAGE,
					'user'        => $user_id,
					'application' => $application_id,
				) ),
				admin_url( 'admin.php' )
			);
		} elseif ( 'company' === $return && $application_id ) {
			$url = add_query_arg(
				array_merge( $args, array( 'page' => MMS_Admin_Applications::PAGE, 'application' => $application_id ) ),
				admin_url( 'admin.php' )
			);
		} elseif ( 'members' === $return ) {
			$url = add_query_arg(
				array_merge( $args, array(
					'page'   => MMS_Admin_Members::PAGE,
					's'      => isset( $data['return_search'] ) ? sanitize_text_field( wp_unslash( $data['return_search'] ) ) : '',
					'paged'  => max( 1, isset( $data['return_paged'] ) ? absint( wp_unslash( $data['return_paged'] ) ) : 1 ),
				) ),
				admin_url( 'admin.php' )
			);
		} else {
			$url = add_query_arg(
				array_merge( $args, array(
					'page'   => self::PAGE,
					'status' => isset( $data['status'] ) ? sanitize_key( wp_unslash( $data['status'] ) ) : '',
					's'      => isset( $data['s'] ) ? sanitize_text_field( wp_unslash( $data['s'] ) ) : '',
					'paged'  => max( 1, isset( $data['paged'] ) ? absint( wp_unslash( $data['paged'] ) ) : 1 ),
				) ),
				admin_url( 'admin.php' )
			);
		}

		wp_safe_redirect( $url );
		exit;
	}

	private static function next_time( $job ) {
		if ( 'sent' === $job['status'] ) {
			return self::format_date( $job['sent_at'] );
		}
		if ( 'processing' === $job['status'] ) {
			return __( 'Being processed', 'mms-membership' );
		}
		if ( 'dead' === $job['status'] || 'cancelled' === $job['status'] ) {
			return __( '—', 'mms-membership' );
		}

		return self::format_date( $job['available_at'] );
	}

	private static function format_date( $value ) {
		if ( ! $value || '0000-00-00 00:00:00' === $value ) {
			return '—';
		}

		return mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), get_date_from_gmt( $value ) );
	}

	private static function source_label( $source ) {
		$labels = array(
			'admin'       => __( 'Admin request', 'mms-membership' ),
			'bulk'        => __( 'Bulk request', 'mms-membership' ),
			'company'     => __( 'Company detail', 'mms-membership' ),
			'member_list' => __( 'Member Accounts', 'mms-membership' ),
			'retry'       => __( 'Manual retry', 'mms-membership' ),
		);

		return isset( $labels[ $source ] ) ? $labels[ $source ] : ucwords( str_replace( '_', ' ', (string) $source ) );
	}

	public static function tone( $status ) {
		$tones = array(
			'queued'     => 'is-under_review',
			'processing' => 'is-approved_unpaid',
			'retry_wait' => 'is-need_info',
			'sent'       => 'is-active',
			'dead'       => 'is-rejected',
			'cancelled'  => 'is-expired',
		);

		return isset( $tones[ $status ] ) ? $tones[ $status ] : 'is-expired';
	}
}
