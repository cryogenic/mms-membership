<?php
/**
 * Internal finance overview, transactions and exports.
 *
 * @package MMS_Membership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MMS_Admin_Finance {

	const PAGE = 'mms-finance';

	const NONCE_EXPORT = 'mms_export_finance';

	const PER_PAGE = 25;

	const EXPORT_LIMIT = 10000;

	public static function init() {
		add_action( 'admin_post_' . self::NONCE_EXPORT, array( __CLASS__, 'handle_export' ) );
	}

	public static function render() {
		if ( ! current_user_can( 'mms_review_application' ) ) {
			wp_die( esc_html__( 'You do not have permission to view finance records.', 'mms-membership' ), 403 );
		}

		global $wpdb;

		$filters = self::filters();
		$where   = self::where( $filters );
		$table   = MMS_DB::table( MMS_DB::PAYMENT );
		$app_table  = MMS_DB::table( MMS_DB::APPLICATION );
		$meta_table = MMS_DB::table( MMS_DB::APPLICATION_META );
		$summary = $wpdb->get_row(
			"SELECT
				COUNT(*) AS total_rows,
				COALESCE(SUM(CASE WHEN p.status = 'paid' THEN p.amount ELSE 0 END), 0) AS gross_collected,
				COALESCE(SUM(CASE WHEN p.status = 'paid' THEN COALESCE(p.base_amount, p.amount) ELSE 0 END), 0) AS membership_revenue,
				COALESCE(SUM(CASE WHEN p.status = 'paid' THEN p.transaction_fee ELSE 0 END), 0) AS member_fees,
				COALESCE(SUM(CASE WHEN p.status = 'pending' THEN p.amount ELSE 0 END), 0) AS outstanding,
				SUM(CASE WHEN p.status = 'paid' THEN 1 ELSE 0 END) AS paid_count,
				SUM(CASE WHEN p.status = 'pending' THEN 1 ELSE 0 END) AS pending_count,
				SUM(CASE WHEN p.status = 'failed' THEN 1 ELSE 0 END) AS failed_count
			FROM {$table} p
			LEFT JOIN {$app_table} a ON a.id = p.application_id
			LEFT JOIN {$meta_table} m ON m.application_id = p.application_id
			WHERE {$where}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		$summary = is_array( $summary ) ? $summary : array();
		foreach ( array( 'gross_collected', 'membership_revenue', 'member_fees', 'outstanding' ) as $key ) {
			$summary[ $key ] = (float) ( isset( $summary[ $key ] ) ? $summary[ $key ] : 0 );
		}

		$total_rows = isset( $summary['total_rows'] ) ? (int) $summary['total_rows'] : 0;
		$total_pages = max( 1, (int) ceil( $total_rows / self::PER_PAGE ) );
		$page = min( max( 1, (int) $filters['page'] ), $total_pages );
		$offset = ( $page - 1 ) * self::PER_PAGE;

		$transactions = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.*, a.reference, a.membership_no, m.company_name
				FROM {$table} p
				LEFT JOIN {$app_table} a ON a.id = p.application_id
				LEFT JOIN {$meta_table} m ON m.application_id = p.application_id
				WHERE {$where}
				ORDER BY COALESCE(p.paid_at, p.created_at) DESC, p.id DESC
				LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::PER_PAGE,
				$offset
			),
			ARRAY_A
		);
		$transactions = is_array( $transactions ) ? $transactions : array();

		$monthly = self::monthly_revenue( $filters, $where );
		$gross_chart = MMS_Admin::bar_chart( $monthly['gross'] );
		$membership_chart = MMS_Admin::bar_chart( $monthly['membership'] );
		$statuses = MMS_Payments::statuses();
		$kinds = MMS_Payments::kinds();
		$providers = array(
			'' => __( 'All sources', 'mms-membership' ),
			'toyyibpay' => __( 'ToyyibPay', 'mms-membership' ),
			'manual' => __( 'Manual entry', 'mms-membership' ),
			'invoice' => __( 'Unbilled invoice', 'mms-membership' ),
		);
		$pagination = paginate_links(
			array(
				'base' => add_query_arg( 'paged', '%#%', self::page_url( $filters ) ),
				'format' => '',
				'current' => $page,
				'total' => $total_pages,
				'prev_text' => '&larr;',
				'next_text' => '&rarr;',
			)
		);
		?>
		<div class="wrap mms-admin-ui">
			<div class="mms-page-head">
				<div>
					<p class="mms-eyebrow"><?php esc_html_e( 'MMS Finance', 'mms-membership' ); ?></p>
					<h1>Finance</h1>
					<p class="mms-page-subtitle"><?php esc_html_e( 'Collections and transactions recorded inside the membership system. This is not a bank or gateway reconciliation report.', 'mms-membership' ); ?></p>
				</div>
			</div>

			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="mms-toolbar mms-finance-filters">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>" />
				<div class="mms-filters">
					<label>
						<span><?php esc_html_e( 'From', 'mms-membership' ); ?></span>
						<input type="date" name="date_from" value="<?php echo esc_attr( $filters['date_from'] ); ?>" />
					</label>
					<label>
						<span><?php esc_html_e( 'To', 'mms-membership' ); ?></span>
						<input type="date" name="date_to" value="<?php echo esc_attr( $filters['date_to'] ); ?>" />
					</label>
					<label>
						<span><?php esc_html_e( 'Status', 'mms-membership' ); ?></span>
						<select name="status">
							<option value=""><?php esc_html_e( 'All statuses', 'mms-membership' ); ?></option>
							<?php foreach ( $statuses as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $filters['status'], $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<label>
						<span><?php esc_html_e( 'Payment type', 'mms-membership' ); ?></span>
						<select name="kind">
							<option value=""><?php esc_html_e( 'All types', 'mms-membership' ); ?></option>
							<?php foreach ( $kinds as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $filters['kind'], $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<label>
						<span><?php esc_html_e( 'Source', 'mms-membership' ); ?></span>
						<select name="provider">
							<?php foreach ( $providers as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $filters['provider'], $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<label class="mms-finance-search">
						<span><?php esc_html_e( 'Search', 'mms-membership' ); ?></span>
						<input type="search" name="s" value="<?php echo esc_attr( $filters['search'] ); ?>" placeholder="<?php esc_attr_e( 'Invoice, company or reference', 'mms-membership' ); ?>" />
					</label>
					<button type="submit" class="mms-btn mms-btn-primary"><?php esc_html_e( 'Apply filters', 'mms-membership' ); ?></button>
					<a class="mms-btn mms-btn-ghost" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ); ?>"><?php esc_html_e( 'Reset', 'mms-membership' ); ?></a>
				</div>
				<div class="mms-toolbar-meta">
					<p class="mms-toolbar-count"><?php echo esc_html( sprintf( /* translators: %s: record count */ __( '%s transactions', 'mms-membership' ), number_format_i18n( $total_rows ) ) ); ?></p>
					<div class="mms-export">
						<span class="mms-export-label"><?php esc_html_e( 'Export', 'mms-membership' ); ?></span>
						<?php foreach ( array( 'pdf' => 'PDF', 'xlsx' => 'XLSX', 'csv' => 'CSV' ) as $format => $label ) : ?>
							<a class="mms-export-link" href="<?php echo esc_url( self::export_url( $filters, $format ) ); ?>"><?php echo esc_html( $label ); ?></a>
						<?php endforeach; ?>
					</div>
				</div>
			</form>

			<section class="mms-section">
				<div class="mms-stat-grid">
					<?php
					$cards = array(
						array( __( 'Gross collected', 'mms-membership' ), MMS_Payments::format_amount( $summary['gross_collected'] ), sprintf( /* translators: %s: transaction count */ __( '%s paid transactions', 'mms-membership' ), number_format_i18n( (int) $summary['paid_count'] ) ), 'ok', 'chart-line' ),
						array( __( 'Membership revenue', 'mms-membership' ), MMS_Payments::format_amount( $summary['membership_revenue'] ), __( 'Excludes member-paid transaction fees', 'mms-membership' ), '', 'groups' ),
						array( __( 'Member-paid fees', 'mms-membership' ), MMS_Payments::format_amount( $summary['member_fees'] ), __( 'Transaction fees collected from members', 'mms-membership' ), 'info', 'money-alt' ),
						array( __( 'Outstanding', 'mms-membership' ), MMS_Payments::format_amount( $summary['outstanding'] ), sprintf( /* translators: %s: invoice count */ __( '%s pending payments', 'mms-membership' ), number_format_i18n( (int) $summary['pending_count'] ) ), 'warn', 'clock' ),
						array( __( 'Average membership payment', 'mms-membership' ), MMS_Payments::format_amount( $summary['paid_count'] ? $summary['membership_revenue'] / $summary['paid_count'] : 0 ), __( 'Per paid transaction in this period', 'mms-membership' ), '', 'tickets-alt' ),
						array( __( 'Failed payments', 'mms-membership' ), number_format_i18n( (int) $summary['failed_count'] ), __( 'No collection recorded', 'mms-membership' ), 'danger', 'warning' ),
					);
					foreach ( $cards as $card ) :
						?>
						<div class="mms-stat <?php echo esc_attr( $card[3] ); ?>">
							<div class="mms-stat-top">
								<span class="mms-stat-label"><?php echo esc_html( $card[0] ); ?></span>
								<span class="mms-stat-icon"><span class="dashicons dashicons-<?php echo esc_attr( $card[4] ); ?>" aria-hidden="true"></span></span>
							</div>
							<strong class="mms-stat-value mms-stat-value-sm"><?php echo esc_html( $card[1] ); ?></strong>
							<span class="mms-stat-note"><?php echo esc_html( $card[2] ); ?></span>
						</div>
					<?php endforeach; ?>
				</div>
			</section>

			<section class="mms-section">
				<div class="mms-section-head">
					<div>
						<h2><?php esc_html_e( 'Revenue charts', 'mms-membership' ); ?></h2>
						<p class="mms-section-note"><?php esc_html_e( 'Paid transactions only, grouped by payment date. Up to the latest 12 months in the selected period.', 'mms-membership' ); ?></p>
					</div>
				</div>
				<div class="mms-finance-charts">
					<?php foreach ( array( 'gross' => __( 'Gross collections', 'mms-membership' ), 'membership' => __( 'Membership revenue', 'mms-membership' ) ) as $series_key => $series_label ) : ?>
						<?php $chart = 'gross' === $series_key ? $gross_chart : $membership_chart; ?>
						<div class="mms-chart-card">
							<div class="mms-chart-head">
								<div>
									<span class="mms-chart-label"><?php echo esc_html( $series_label ); ?></span>
									<strong class="mms-chart-value"><?php echo esc_html( MMS_Payments::format_amount( array_sum( $monthly[ $series_key ] ) ) ); ?></strong>
								</div>
							</div>
							<?php if ( array_sum( $monthly[ $series_key ] ) <= 0 ) : ?>
								<p class="mms-chart-empty"><?php esc_html_e( 'No paid revenue was recorded in this period.', 'mms-membership' ); ?></p>
							<?php else : ?>
								<svg class="mms-chart-svg" viewBox="0 0 <?php echo esc_attr( $chart['width'] ); ?> <?php echo esc_attr( $chart['height'] ); ?>" role="img" aria-label="<?php echo esc_attr( $series_label ); ?>">
									<title><?php echo esc_html( $series_label ); ?></title>
									<?php foreach ( $chart['grid'] as $grid ) : ?>
										<line x1="<?php echo esc_attr( $chart['pad_left'] ); ?>" y1="<?php echo esc_attr( $grid['y'] ); ?>" x2="<?php echo esc_attr( $chart['width'] - $chart['pad_right'] ); ?>" y2="<?php echo esc_attr( $grid['y'] ); ?>" stroke="#e8edee" stroke-width="1" />
										<text x="<?php echo esc_attr( $chart['pad_left'] - 10 ); ?>" y="<?php echo esc_attr( $grid['y'] + 4 ); ?>" text-anchor="end" font-size="11" fill="#7b8a8f"><?php echo esc_html( $grid['label'] ); ?></text>
									<?php endforeach; ?>
									<?php foreach ( $chart['bars'] as $index => $bar ) : ?>
										<rect x="<?php echo esc_attr( $bar['x'] ); ?>" y="<?php echo esc_attr( $bar['y'] ); ?>" width="<?php echo esc_attr( $bar['w'] ); ?>" height="<?php echo esc_attr( $bar['h'] ); ?>" rx="5" fill="<?php echo 'gross' === $series_key ? '#0f4c5c' : '#146170'; ?>">
											<title><?php echo esc_html( sprintf( '%1$s: %2$s', $monthly['labels'][ $index ], MMS_Payments::format_amount( $bar['value'] ) ) ); ?></title>
										</rect>
										<text x="<?php echo esc_attr( $bar['x'] + ( $bar['w'] / 2 ) ); ?>" y="<?php echo esc_attr( $chart['height'] - 10 ); ?>" text-anchor="middle" font-size="10" fill="#7b8a8f"><?php echo esc_html( $monthly['short_labels'][ $index ] ); ?></text>
									<?php endforeach; ?>
								</svg>
							<?php endif; ?>
						</div>
					<?php endforeach; ?>
				</div>
			</section>

			<section class="mms-section">
				<div class="mms-section-head">
					<div>
						<h2><?php esc_html_e( 'Transactions', 'mms-membership' ); ?></h2>
						<p class="mms-section-note"><?php esc_html_e( 'Initial fees, renewals and manual receipts from the selected period.', 'mms-membership' ); ?></p>
					</div>
				</div>
				<div class="mms-table-card">
					<div class="mms-table-scroll">
						<table class="mms-company-table mms-finance-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Date', 'mms-membership' ); ?></th>
									<th><?php esc_html_e( 'Invoice', 'mms-membership' ); ?></th>
									<th><?php esc_html_e( 'Company', 'mms-membership' ); ?></th>
									<th><?php esc_html_e( 'Type', 'mms-membership' ); ?></th>
									<th><?php esc_html_e( 'Source', 'mms-membership' ); ?></th>
									<th class="mms-num"><?php esc_html_e( 'Membership fee', 'mms-membership' ); ?></th>
									<th class="mms-num"><?php esc_html_e( 'Transaction fee', 'mms-membership' ); ?></th>
									<th class="mms-num"><?php esc_html_e( 'Total', 'mms-membership' ); ?></th>
									<th><?php esc_html_e( 'Status', 'mms-membership' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php if ( empty( $transactions ) ) : ?>
									<tr><td colspan="9" class="mms-table-empty"><?php esc_html_e( 'No transactions match these filters.', 'mms-membership' ); ?></td></tr>
								<?php endif; ?>
								<?php foreach ( $transactions as $row ) : ?>
									<?php
									$pricing = MMS_Payments::payment_breakdown( $row );
									$company = '' !== (string) $row['company_name'] ? $row['company_name'] : ( '' !== (string) $row['reference'] ? $row['reference'] : '#' . (int) $row['application_id'] );
									$company_url = admin_url( 'admin.php?page=' . MMS_Admin_Applications::PAGE . '&application=' . (int) $row['application_id'] );
									$source = 'manual' === $row['provider'] ? __( 'Manual entry', 'mms-membership' ) : ( 'invoice' === $row['provider'] ? __( 'Invoice', 'mms-membership' ) : __( 'ToyyibPay', 'mms-membership' ) );
									?>
									<tr>
										<td data-label="<?php esc_attr_e( 'Date', 'mms-membership' ); ?>"><?php echo esc_html( mysql2date( get_option( 'date_format' ), $row['paid_at'] ? $row['paid_at'] : $row['created_at'] ) ); ?></td>
										<td data-label="<?php esc_attr_e( 'Invoice', 'mms-membership' ); ?>"><?php echo esc_html( $row['invoice_no'] ); ?></td>
										<td data-label="<?php esc_attr_e( 'Company', 'mms-membership' ); ?>"><a href="<?php echo esc_url( $company_url ); ?>"><?php echo esc_html( $company ); ?></a></td>
										<td data-label="<?php esc_attr_e( 'Type', 'mms-membership' ); ?>"><?php echo esc_html( MMS_Payments::kind_label( $row['kind'] ) ); ?></td>
										<td data-label="<?php esc_attr_e( 'Source', 'mms-membership' ); ?>"><?php echo esc_html( $source ); ?></td>
										<td class="mms-num" data-label="<?php esc_attr_e( 'Membership fee', 'mms-membership' ); ?>"><?php echo esc_html( MMS_Payments::format_amount( $pricing['base_amount'], $row['currency'] ) ); ?></td>
										<td class="mms-num" data-label="<?php esc_attr_e( 'Transaction fee', 'mms-membership' ); ?>"><?php echo esc_html( MMS_Payments::format_amount( $pricing['transaction_fee'], $row['currency'] ) ); ?></td>
										<td class="mms-num" data-label="<?php esc_attr_e( 'Total', 'mms-membership' ); ?>"><strong><?php echo esc_html( MMS_Payments::format_amount( $row['amount'], $row['currency'] ) ); ?></strong></td>
										<td data-label="<?php esc_attr_e( 'Status', 'mms-membership' ); ?>"><span class="mms-finance-status is-<?php echo esc_attr( $row['status'] ); ?>"><?php echo esc_html( isset( $statuses[ $row['status'] ] ) ? $statuses[ $row['status'] ] : $row['status'] ); ?></span></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				</div>
				<?php if ( $pagination ) : ?>
					<nav class="mms-pagination" aria-label="<?php esc_attr_e( 'Transaction pages', 'mms-membership' ); ?>"><?php echo wp_kses_post( $pagination ); ?></nav>
				<?php endif; ?>
			</section>

			<section class="mms-section">
				<div class="mms-form-card">
					<h2><?php esc_html_e( 'Reports & export', 'mms-membership' ); ?></h2>
					<p><?php esc_html_e( 'Export every transaction matching the current filters, not only this page. CSV and XLSX include both fee components, fee bearer and payment references. PDF provides a print-ready transaction report.', 'mms-membership' ); ?></p>
					<div class="mms-portal-actions">
						<?php foreach ( array( 'pdf' => __( 'Download PDF report', 'mms-membership' ), 'xlsx' => __( 'Download XLSX', 'mms-membership' ), 'csv' => __( 'Download CSV', 'mms-membership' ) ) as $format => $label ) : ?>
							<a class="mms-btn mms-btn-outline" href="<?php echo esc_url( self::export_url( $filters, $format ) ); ?>"><?php echo esc_html( $label ); ?></a>
						<?php endforeach; ?>
					</div>
				</div>
			</section>
		</div>
		<?php
	}

	public static function handle_export() {
		if ( ! current_user_can( 'mms_review_application' ) ) {
			wp_die( esc_html__( 'You do not have permission to export finance records.', 'mms-membership' ), 403 );
		}

		check_admin_referer( self::NONCE_EXPORT );

		$format = isset( $_GET['format'] ) ? sanitize_key( wp_unslash( $_GET['format'] ) ) : '';
		if ( ! in_array( $format, array( 'csv', 'xlsx', 'pdf' ), true ) ) {
			wp_die( esc_html__( 'Unsupported export format.', 'mms-membership' ), 400 );
		}

		$filters = self::filters();
		$where = self::where( $filters );
		global $wpdb;
		$table = MMS_DB::table( MMS_DB::PAYMENT );
		$app_table = MMS_DB::table( MMS_DB::APPLICATION );
		$meta_table = MMS_DB::table( MMS_DB::APPLICATION_META );
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} p LEFT JOIN {$app_table} a ON a.id = p.application_id LEFT JOIN {$meta_table} m ON m.application_id = p.application_id WHERE {$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $count > self::EXPORT_LIMIT ) {
			wp_die( esc_html__( 'This export is too large. Narrow the date range or other filters to 10,000 transactions or fewer.', 'mms-membership' ), 400 );
		}

		$rows = self::export_data( $filters, $where );
		$filename = 'mms-finance-' . $filters['date_from'] . '-to-' . $filters['date_to'];
		if ( 'csv' === $format ) {
			MMS_Admin_Applications::stream_csv( $filename . '.csv', self::export_headers(), $rows );
		}
		if ( 'xlsx' === $format ) {
			MMS_Admin_Applications::stream_xlsx( $filename . '.xlsx', self::export_headers(), $rows, 'Transactions' );
		}
		self::stream_pdf( $filename . '.pdf', $rows, $filters );
	}

	private static function filters() {
		$tz = wp_timezone();
		$default_from = current_datetime()->setDate( (int) current_time( 'Y' ), 1, 1 )->format( 'Y-m-d' );
		$default_to = current_time( 'Y-m-d' );
		$from = self::date_value( isset( $_GET['date_from'] ) ? wp_unslash( $_GET['date_from'] ) : '', $default_from ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$to = self::date_value( isset( $_GET['date_to'] ) ? wp_unslash( $_GET['date_to'] ) : '', $default_to ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $from > $to ) {
			$from = $default_from;
			$to = $default_to;
		}
		$statuses = MMS_Payments::statuses();
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$kind = isset( $_GET['kind'] ) ? sanitize_key( wp_unslash( $_GET['kind'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$provider = isset( $_GET['provider'] ) ? sanitize_key( wp_unslash( $_GET['provider'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		return array(
			'date_from' => $from,
			'date_to' => $to,
			'status' => isset( $statuses[ $status ] ) ? $status : '',
			'kind' => in_array( $kind, array( MMS_Payments::KIND_INITIAL, MMS_Payments::KIND_RENEWAL ), true ) ? $kind : '',
			'provider' => in_array( $provider, array( 'toyyibpay', 'manual', 'invoice' ), true ) ? $provider : '',
			'search' => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'page' => isset( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 1, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		);
	}

	private static function date_value( $value, $default ) {
		$value = sanitize_text_field( (string) $value );
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, wp_timezone() );
		return $date && $date->format( 'Y-m-d' ) === $value ? $value : $default;
	}

	private static function where( $filters ) {
		global $wpdb;
		$conditions = array(
			$wpdb->prepare( 'COALESCE(p.paid_at, p.created_at) >= %s', $filters['date_from'] . ' 00:00:00' ),
			$wpdb->prepare( 'COALESCE(p.paid_at, p.created_at) <= %s', $filters['date_to'] . ' 23:59:59' ),
		);
		if ( '' !== $filters['status'] ) {
			$conditions[] = $wpdb->prepare( 'p.status = %s', $filters['status'] );
		}
		if ( '' !== $filters['kind'] ) {
			$conditions[] = $wpdb->prepare( 'p.kind = %s', $filters['kind'] );
		}
		if ( '' !== $filters['provider'] ) {
			$conditions[] = $wpdb->prepare( 'p.provider = %s', $filters['provider'] );
		}
		if ( '' !== $filters['search'] ) {
			$like = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
			$conditions[] = $wpdb->prepare( '(p.invoice_no LIKE %s OR p.transaction_ref LIKE %s OR p.provider_ref LIKE %s OR a.reference LIKE %s OR a.membership_no LIKE %s OR m.company_name LIKE %s)', $like, $like, $like, $like, $like, $like );
		}
		return implode( ' AND ', $conditions );
	}

	private static function monthly_revenue( $filters, $where ) {
		global $wpdb;
		$table = MMS_DB::table( MMS_DB::PAYMENT );
		$rows = $wpdb->get_results(
			"SELECT DATE_FORMAT(COALESCE(p.paid_at, p.created_at), '%Y-%m') AS month,
				SUM(p.amount) AS gross,
				SUM(COALESCE(p.base_amount, p.amount)) AS membership
			FROM {$table} p
			LEFT JOIN " . MMS_DB::table( MMS_DB::APPLICATION ) . " a ON a.id = p.application_id
			LEFT JOIN " . MMS_DB::table( MMS_DB::APPLICATION_META ) . " m ON m.application_id = p.application_id
			WHERE {$where} AND p.status = 'paid'
			GROUP BY month ORDER BY month", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		$values = array();
		foreach ( (array) $rows as $row ) {
			$values[ $row['month'] ] = array( 'gross' => (float) $row['gross'], 'membership' => (float) $row['membership'] );
		}

		$start = new DateTimeImmutable( $filters['date_from'] . ' 00:00:00', wp_timezone() );
		$end = new DateTimeImmutable( $filters['date_to'] . ' 00:00:00', wp_timezone() );
		$first = $start->modify( 'first day of this month' );
		$last = $end->modify( 'first day of this month' )->modify( '-11 months' );
		if ( $last > $first ) {
			$first = $last;
		}

		$monthly = array( 'gross' => array(), 'membership' => array(), 'labels' => array(), 'short_labels' => array() );
		for ( $month = $first; $month <= $end->modify( 'first day of this month' ); $month = $month->modify( '+1 month' ) ) {
			$key = $month->format( 'Y-m' );
			$row = isset( $values[ $key ] ) ? $values[ $key ] : array( 'gross' => 0, 'membership' => 0 );
			$monthly['gross'][] = $row['gross'];
			$monthly['membership'][] = $row['membership'];
			$monthly['labels'][] = $month->format( 'F Y' );
			$monthly['short_labels'][] = $month->format( 'M' );
		}
		return $monthly;
	}

	private static function export_headers() {
		return array(
			__( 'Payment date', 'mms-membership' ),
			__( 'Invoice', 'mms-membership' ),
			__( 'Reference', 'mms-membership' ),
			__( 'Company', 'mms-membership' ),
			__( 'Membership no.', 'mms-membership' ),
			__( 'Payment type', 'mms-membership' ),
			__( 'Source', 'mms-membership' ),
			__( 'Status', 'mms-membership' ),
			__( 'Membership fee', 'mms-membership' ),
			__( 'Transaction fee', 'mms-membership' ),
			__( 'Fee bearer', 'mms-membership' ),
			__( 'Total', 'mms-membership' ),
			__( 'Currency', 'mms-membership' ),
			__( 'Payment reference', 'mms-membership' ),
			__( 'Gateway bill code', 'mms-membership' ),
		);
	}

	private static function export_data( $filters, $where ) {
		global $wpdb;
		$table = MMS_DB::table( MMS_DB::PAYMENT );
		$app_table = MMS_DB::table( MMS_DB::APPLICATION );
		$meta_table = MMS_DB::table( MMS_DB::APPLICATION_META );
		$records = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.*, a.reference, a.membership_no, m.company_name
				FROM {$table} p
				LEFT JOIN {$app_table} a ON a.id = p.application_id
				LEFT JOIN {$meta_table} m ON m.application_id = p.application_id
				WHERE {$where}
				ORDER BY COALESCE(p.paid_at, p.created_at) DESC, p.id DESC
				LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::EXPORT_LIMIT
			),
			ARRAY_A
		);
		$statuses = MMS_Payments::statuses();
		$bearers = array( 'member' => __( 'Member', 'mms-membership' ), 'macm' => __( 'MACM', 'mms-membership' ), 'none' => __( 'Not applicable', 'mms-membership' ), '' => __( 'Not recorded', 'mms-membership' ) );
		$rows = array();
		foreach ( (array) $records as $record ) {
			$pricing = MMS_Payments::payment_breakdown( $record );
			$rows[] = array(
				$record['paid_at'] ? $record['paid_at'] : $record['created_at'],
				$record['invoice_no'],
				$record['reference'],
				$record['company_name'],
				$record['membership_no'],
				MMS_Payments::kind_label( $record['kind'] ),
				'manual' === $record['provider'] ? __( 'Manual entry', 'mms-membership' ) : ( 'invoice' === $record['provider'] ? __( 'Invoice', 'mms-membership' ) : __( 'ToyyibPay', 'mms-membership' ) ),
				isset( $statuses[ $record['status'] ] ) ? $statuses[ $record['status'] ] : $record['status'],
				number_format_i18n( $pricing['base_amount'], 2 ),
				number_format_i18n( $pricing['transaction_fee'], 2 ),
				isset( $bearers[ $record['fee_bearer'] ] ) ? $bearers[ $record['fee_bearer'] ] : __( 'Not recorded', 'mms-membership' ),
				number_format_i18n( (float) $record['amount'], 2 ),
				$record['currency'],
				$record['transaction_ref'],
				$record['provider_ref'],
			);
		}
		return $rows;
	}

	private static function page_url( $filters ) {
		$args = array_filter(
			array(
				'date_from' => $filters['date_from'],
				'date_to' => $filters['date_to'],
				'status' => $filters['status'],
				'kind' => $filters['kind'],
				'provider' => $filters['provider'],
				's' => $filters['search'],
			),
			'strlen'
		);
		$args['page'] = self::PAGE;
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	private static function export_url( $filters, $format ) {
		$args = array_filter(
			array(
				'date_from' => $filters['date_from'],
				'date_to'   => $filters['date_to'],
				'status'    => $filters['status'],
				'kind'      => $filters['kind'],
				'provider'  => $filters['provider'],
				's'         => $filters['search'],
			),
			'strlen'
		);
		$args['action'] = self::NONCE_EXPORT;
		$args['format'] = $format;

		return wp_nonce_url(
			add_query_arg( $args, admin_url( 'admin-post.php' ) ),
			self::NONCE_EXPORT
		);
	}

	private static function stream_pdf( $filename, $rows, $filters ) {
		if ( ! class_exists( 'FPDF' ) ) {
			wp_die( esc_html__( 'PDF export requires the bundled PDF library.', 'mms-membership' ), 500 );
		}
		nocache_headers();
		$pdf = new \FPDF( 'L', 'mm', 'A4' );
		$pdf->SetAutoPageBreak( false );
		$pdf->SetMargins( 10, 10, 10 );
		$pdf->SetTitle( __( 'Finance transaction report', 'mms-membership' ) );
		$pdf->SetAuthor( MMS_Billing::ORG_NAME );
		$pdf->SetCreator( 'MACM Membership' );
		$pdf->AddPage();
		$page = 1;
		$y = self::pdf_header( $pdf, $rows, $filters );
		$columns = array(
			array( __( 'Date', 'mms-membership' ), 23 ),
			array( __( 'Invoice', 'mms-membership' ), 41 ),
			array( __( 'Company', 'mms-membership' ), 54 ),
			array( __( 'Type', 'mms-membership' ), 23 ),
			array( __( 'Source', 'mms-membership' ), 28 ),
			array( __( 'Status', 'mms-membership' ), 23 ),
			array( __( 'Membership', 'mms-membership' ), 27 ),
			array( __( 'Txn fee', 'mms-membership' ), 24 ),
			array( __( 'Total', 'mms-membership' ), 28 ),
		);
		$y = self::pdf_table_header( $pdf, $columns, $y );
		$indexes = array( 0, 1, 3, 5, 6, 7, 8, 9, 11 );
		foreach ( $rows as $row ) {
			if ( $y + 7 > 193 ) {
				self::pdf_footer( $pdf, $page );
				$pdf->AddPage();
				$page++;
				$y = self::pdf_header( $pdf, $rows, $filters );
				$y = self::pdf_table_header( $pdf, $columns, $y );
			}
			$pdf->SetFillColor( $page % 2 ? 249 : 255, 250, 250 );
			$pdf->Rect( 10, $y, 277, 7, 'F' );
			$pdf->SetTextColor( 45, 55, 65 );
			$pdf->SetFont( 'Helvetica', '', 7 );
			$x = 10;
			foreach ( $columns as $index => $column ) {
				$value = $row[ $indexes[ $index ] ];
				if ( in_array( $index, array( 6, 7, 8 ), true ) ) {
					$pdf->SetXY( $x, $y + 2 );
					$pdf->Cell( $column[1] - 2, 4, self::pdf_text( $value, $column[1] - 2 ), 0, 0, 'R' );
				} else {
					$pdf->SetXY( $x + 1, $y + 2 );
					$pdf->Cell( $column[1] - 2, 4, self::pdf_text( $value, $column[1] - 2 ), 0, 0, 'L' );
				}
				$x += $column[1];
			}
			$y += 7;
		}
		self::pdf_footer( $pdf, $page );
		$pdf->Output( 'D', sanitize_file_name( $filename ), true );
		exit;
	}

	private static function pdf_header( $pdf, $rows, $filters ) {
		$pdf->SetFillColor( 15, 76, 92 );
		$pdf->Rect( 0, 0, 297, 29, 'F' );
		$pdf->SetTextColor( 255, 255, 255 );
		$pdf->SetFont( 'Helvetica', 'B', 17 );
		$pdf->SetXY( 12, 9 );
		$pdf->Cell( 160, 8, 'MACM | FINANCE TRANSACTION REPORT', 0, 0, 'L' );
		$pdf->SetFont( 'Helvetica', '', 8 );
		$pdf->SetXY( 12, 20 );
		$pdf->Cell( 250, 5, sprintf( '%s to %s | %s transactions | Internal records only', $filters['date_from'], $filters['date_to'], number_format_i18n( count( $rows ) ) ), 0, 0, 'L' );
		return 37;
	}

	private static function pdf_table_header( $pdf, $columns, $y ) {
		$pdf->SetFillColor( 229, 238, 239 );
		$pdf->Rect( 10, $y, 277, 8, 'F' );
		$pdf->SetTextColor( 15, 76, 92 );
		$pdf->SetFont( 'Helvetica', 'B', 7 );
		$x = 10;
		foreach ( $columns as $index => $column ) {
			$pdf->SetXY( $x + 1, $y + 2.5 );
			$pdf->Cell( $column[1] - 2, 4, self::pdf_text( $column[0], $column[1] - 2 ), 0, 0, in_array( $index, array( 6, 7, 8 ), true ) ? 'R' : 'L' );
			$x += $column[1];
		}
		return $y + 8;
	}

	private static function pdf_footer( $pdf, $page ) {
		$pdf->SetDrawColor( 220, 228, 229 );
		$pdf->Line( 10, 202, 287, 202 );
		$pdf->SetTextColor( 110, 125, 130 );
		$pdf->SetFont( 'Helvetica', '', 7 );
		$pdf->SetXY( 10, 207 );
		$pdf->Cell( 200, 4, 'Generated from MMS internal payment records. Not a bank or gateway reconciliation.', 0, 0, 'L' );
		$pdf->SetXY( 265, 207 );
		$pdf->Cell( 22, 4, 'Page ' . $page, 0, 0, 'R' );
	}

	private static function pdf_text( $value, $width ) {
		$value = trim( preg_replace( '/\s+/u', ' ', (string) $value ) );
		$max = max( 4, (int) floor( $width / 1.35 ) );
		if ( strlen( $value ) <= $max ) {
			return $value;
		}
		return substr( $value, 0, max( 1, $max - 1 ) ) . '.';
	}
}
