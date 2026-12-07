<?php
/**
 * Bulk member import from CSV / XLSX.
 *
 * Import only creates application + company/PIC records. It never sends email,
 * creates member accounts or generates invoices. The screen offers a default
 * status (expired / pending review) and can pause all outbound email so the
 * daily expiry cron cannot notify imported members.
 *
 * @package MMS_Membership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MMS_Admin_Import
 */
class MMS_Admin_Import {

	const PAGE           = 'mms-import';
	const CAPABILITY     = 'mms_review_application';
	const NONCE_UPLOAD   = 'mms_import_upload';
	const NONCE_CONFIRM  = 'mms_import_confirm';
	const TRANSIENT_KEY  = 'mms_import_';
	const MAX_BYTES      = 2097152;
	const MAX_ROWS       = 1000;
	const PREVIEW_LIMIT  = 300;

	/**
	 * Supported template columns.
	 *
	 * @var array<int,string>
	 */
	private static $headers = array(
		'company_name',
		'company_email',
		'membership_type',
		'company_state',
		'membership_no',
		'certificate_no',
		'started_at',
		'expires_at',
		'status',
		'pic_name',
		'pic_email',
		'pic_phone',
		'pic_position',
		'company_reg_no',
		'company_phone',
		'company_address',
		'company_website',
	);

	/**
	 * Register handlers.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_mms_import_preview', array( __CLASS__, 'handle_upload' ) );
		add_action( 'admin_post_mms_import_confirm', array( __CLASS__, 'handle_confirm' ) );
	}

	/**
	 * Selectable default statuses.
	 *
	 * @return array<string,string>
	 */
	public static function status_options() {
		return array(
			MMS_Status::EXPIRED         => __( 'Expired', 'mms-membership' ),
			MMS_Status::SUBMITTED       => __( 'Pending review', 'mms-membership' ),
			MMS_Status::APPROVED_UNPAID => __( 'Approved — payment pending', 'mms-membership' ),
			MMS_Status::ACTIVE          => __( 'Active (may trigger reminders)', 'mms-membership' ),
		);
	}

	/* ---------------------------------------------------------------------
	 * Upload + confirm handlers
	 * ------------------------------------------------------------------ */

	/**
	 * Parse an uploaded file and show a preview.
	 *
	 * @return void
	 */
	public static function handle_upload() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to import members.', 'mms-membership' ), 403 );
		}

		check_admin_referer( self::NONCE_UPLOAD );

		$default_status = isset( $_POST['default_status'] ) ? sanitize_key( wp_unslash( $_POST['default_status'] ) ) : '';
		$options        = self::status_options();

		if ( ! isset( $options[ $default_status ] ) ) {
			$default_status = MMS_Status::EXPIRED;
		}

		$pause = ! empty( $_POST['pause_email'] );

		if ( empty( $_FILES['mms_import_file'] ) || UPLOAD_ERR_OK !== (int) $_FILES['mms_import_file']['error'] ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			self::redirect( array( 'mms_msg' => 'nofile' ) );
		}

		$file = $_FILES['mms_import_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$name = sanitize_file_name( $file['name'] );
		$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );

		if ( (int) $file['size'] > self::MAX_BYTES ) {
			self::redirect( array( 'mms_msg' => 'size' ) );
		}

		if ( ! in_array( $ext, array( 'csv', 'xlsx' ), true ) ) {
			self::redirect( array( 'mms_msg' => 'type' ) );
		}

		$rows = 'csv' === $ext
			? self::parse_csv( $file['tmp_name'] )
			: self::parse_xlsx( $file['tmp_name'] );

		if ( is_wp_error( $rows ) ) {
			self::redirect( array( 'mms_msg' => $rows->get_error_code() ) );
		}

		$validated = self::validate_rows( $rows, $default_status );
		$stats     = $validated['stats'];

		if ( 0 === $stats['total'] ) {
			self::redirect( array( 'mms_msg' => 'empty' ) );
		}

		$token = strtolower( wp_generate_password( 32, false, false ) );
		set_transient(
			self::TRANSIENT_KEY . 'preview_' . $token,
			array(
				'user_id'        => get_current_user_id(),
				'filename'       => $name,
				'default_status' => $default_status,
				'pause_email'    => $pause,
				'rows'           => $validated['rows'],
				'stats'          => $stats,
				'created'        => time(),
			),
			HOUR_IN_SECONDS
		);

		self::redirect( array( 'mms_import' => $token ) );
	}

	/**
	 * Import the rows held in the preview transient.
	 *
	 * @return void
	 */
	public static function handle_confirm() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to import members.', 'mms-membership' ), 403 );
		}

		$token = isset( $_POST['mms_import_token'] ) ? strtolower( sanitize_text_field( wp_unslash( $_POST['mms_import_token'] ) ) ) : '';

		if ( '' === $token ) {
			self::redirect( array( 'mms_msg' => 'expired' ) );
		}

		check_admin_referer( self::NONCE_CONFIRM . '_' . $token );

		$data = get_transient( self::TRANSIENT_KEY . 'preview_' . $token );

		if ( ! is_array( $data ) || (int) $data['user_id'] !== get_current_user_id() ) {
			self::redirect( array( 'mms_msg' => 'expired' ) );
		}

		$paused = ! empty( $data['pause_email'] );

		if ( $paused ) {
			self::set_email_paused();
		}

		$create_accounts = ! empty( $_POST['create_accounts'] );

		$result = self::import_rows( $data['rows'], $data['filename'], $create_accounts );

		delete_transient( self::TRANSIENT_KEY . 'preview_' . $token );

		set_transient(
			self::TRANSIENT_KEY . 'result_' . $token,
			array(
				'user_id'          => get_current_user_id(),
				'filename'         => $data['filename'],
				'imported'         => $result['imported'],
				'failed'           => $result['failed'],
				'skipped'          => (int) $data['stats']['skipped'] + (int) $data['stats']['errors'],
				'active'           => (int) $data['stats']['active'],
				'paused'           => $paused || MMS_Emails::is_paused(),
				'create_accounts'  => $create_accounts,
				'accounts_created' => $result['accounts_created'],
				'accounts_linked'  => $result['accounts_linked'],
				'account_failed'   => $result['account_failed'],
			),
			HOUR_IN_SECONDS
		);

		self::redirect( array( 'mms_import_done' => $token ) );
	}

	/* ---------------------------------------------------------------------
	 * Rendering
	 * ------------------------------------------------------------------ */

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'mms-membership' ) );
		}

		$done    = isset( $_GET['mms_import_done'] ) ? strtolower( sanitize_text_field( wp_unslash( $_GET['mms_import_done'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token   = isset( $_GET['mms_import'] ) ? strtolower( sanitize_text_field( wp_unslash( $_GET['mms_import'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$message = isset( $_GET['mms_msg'] ) ? sanitize_key( wp_unslash( $_GET['mms_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		echo '<div class="wrap mms-wrap mms-admin-ui">';
		echo '<div class="mms-hero mms-hero-compact"><div>';
		echo '<p class="mms-hero-eyebrow">' . esc_html__( 'MACM Membership', 'mms-membership' ) . '</p>';
		echo '<h1>' . esc_html__( 'Import members', 'mms-membership' ) . '</h1>';
		echo '<p class="mms-hero-sub">' . esc_html__( 'Upload a CSV or XLSX file using the import template. Records are created without sending any email, member account or invoice.', 'mms-membership' ) . '</p>';
		echo '</div></div>';

		self::render_notice( $message );

		if ( '' !== $done ) {
			$result = get_transient( self::TRANSIENT_KEY . 'result_' . $done );

			if ( is_array( $result ) && (int) $result['user_id'] === get_current_user_id() ) {
				delete_transient( self::TRANSIENT_KEY . 'result_' . $done );
				self::render_result( $result );
			} else {
				self::render_notice( 'expired' );
			}
		} elseif ( '' !== $token ) {
			$data = get_transient( self::TRANSIENT_KEY . 'preview_' . $token );

			if ( is_array( $data ) && (int) $data['user_id'] === get_current_user_id() ) {
				self::render_preview( $token, $data );
			} else {
				self::render_notice( 'expired' );
			}
		}

		self::render_form();

		echo '</div>';
	}

	/**
	 * Upload form.
	 *
	 * @return void
	 */
	private static function render_form() {
		?>
		<div class="mms-form-card">
			<h2><?php esc_html_e( 'Upload file', 'mms-membership' ); ?></h2>
			<p><?php esc_html_e( 'Accepted formats: CSV or XLSX. The first row must contain the template headers.', 'mms-membership' ); ?></p>
			<p class="description">
				<?php
				echo esc_html(
					implode(
						', ',
						array(
							'company_name',
							'company_email',
							'membership_type',
							'company_state',
							'membership_no',
							'certificate_no',
							'started_at',
							'expires_at',
							'status',
							'pic_name',
							'pic_email',
							'pic_phone',
							'pic_position',
							'company_reg_no',
							'company_phone',
							'company_address',
							'company_website',
						)
					)
				);
				?>
			</p>

			<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="mms_import_preview" />
				<?php wp_nonce_field( self::NONCE_UPLOAD ); ?>

				<div class="mms-form-field">
					<label for="mms-import-file"><?php esc_html_e( 'File', 'mms-membership' ); ?></label>
					<input type="file" id="mms-import-file" name="mms_import_file" accept=".csv,.xlsx" required />
				</div>

				<div class="mms-form-field">
					<label for="mms-import-status"><?php esc_html_e( 'Default status (used when the status column is blank)', 'mms-membership' ); ?></label>
					<select id="mms-import-status" name="default_status">
						<?php foreach ( self::status_options() as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $value, MMS_Status::EXPIRED ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Expired and pending rows are not touched by the renewal reminder cron. Active rows expiring within 30 days will be emailed at 02:00 unless email is paused.', 'mms-membership' ); ?></p>
				</div>

				<div class="mms-form-field">
					<label>
						<input type="checkbox" name="pause_email" value="1" checked="checked" />
						<?php esc_html_e( 'Pause all outbound email (recommended for imports)', 'mms-membership' ); ?>
					</label>
					<p class="description">
						<?php
						echo esc_html(
							MMS_Emails::is_paused()
								? __( 'Email is currently paused.', 'mms-membership' )
								: __( 'While paused, no email leaves the site. You can switch it off later in Settings → Emails.', 'mms-membership' )
						);
						?>
					</p>
				</div>

				<p class="mms-table-actions">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Upload and preview', 'mms-membership' ); ?></button>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * Preview parsed rows and offer confirmation.
	 *
	 * @param string $token Transient token.
	 * @param array  $data  Preview data.
	 * @return void
	 */
	private static function render_preview( $token, $data ) {
		$stats = $data['stats'];
		?>
		<div class="mms-stat-grid">
			<div class="mms-stat">
				<div class="mms-stat-top"><span class="mms-stat-label"><?php esc_html_e( 'Rows in file', 'mms-membership' ); ?></span></div>
				<span class="mms-stat-value"><?php echo esc_html( number_format_i18n( (int) $stats['total'] ) ); ?></span>
				<span class="mms-stat-note"><?php echo esc_html( $data['filename'] ); ?></span>
			</div>
			<div class="mms-stat is-ok">
				<div class="mms-stat-top"><span class="mms-stat-label"><?php esc_html_e( 'Ready to import', 'mms-membership' ); ?></span></div>
				<span class="mms-stat-value"><?php echo esc_html( number_format_i18n( (int) $stats['valid'] ) ); ?></span>
				<span class="mms-stat-note"><?php esc_html_e( 'Valid rows', 'mms-membership' ); ?></span>
			</div>
			<div class="mms-stat is-warn">
				<div class="mms-stat-top"><span class="mms-stat-label"><?php esc_html_e( 'Skipped', 'mms-membership' ); ?></span></div>
				<span class="mms-stat-value"><?php echo esc_html( number_format_i18n( (int) $stats['skipped'] ) ); ?></span>
				<span class="mms-stat-note"><?php esc_html_e( 'Duplicate numbers', 'mms-membership' ); ?></span>
			</div>
			<div class="mms-stat is-danger">
				<div class="mms-stat-top"><span class="mms-stat-label"><?php esc_html_e( 'Errors', 'mms-membership' ); ?></span></div>
				<span class="mms-stat-value"><?php echo esc_html( number_format_i18n( (int) $stats['errors'] ) ); ?></span>
				<span class="mms-stat-note"><?php esc_html_e( 'Fix and re-upload', 'mms-membership' ); ?></span>
			</div>
		</div>

		<?php if ( (int) $stats['active'] > 0 ) : ?>
			<div class="notice notice-warning">
				<p>
					<?php
					printf(
						/* translators: 1: active rows, 2: rows expiring within 30 days */
						esc_html__( '%1$d active row(s) will be imported; %2$d of them expire within 30 days. The daily expiry cron will email them unless email is paused.', 'mms-membership' ),
						(int) $stats['active'],
						(int) $stats['active_soon']
					);
					?>
				</p>
				<p>
					<?php
					echo esc_html(
						$data['pause_email']
							? __( 'Email will be paused when you confirm this import.', 'mms-membership' )
							: __( 'Email pause is OFF for this import. Tick it on the upload form if you do not want reminders to go out.', 'mms-membership' )
					);
					?>
				</p>
			</div>
		<?php endif; ?>

		<div class="mms-form-card">
			<h2><?php esc_html_e( 'Preview', 'mms-membership' ); ?></h2>
			<div class="mms-table-scroll">
				<table class="widefat mms-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Row', 'mms-membership' ); ?></th>
							<th><?php esc_html_e( 'Company', 'mms-membership' ); ?></th>
							<th><?php esc_html_e( 'Type', 'mms-membership' ); ?></th>
							<th><?php esc_html_e( 'Status', 'mms-membership' ); ?></th>
							<th><?php esc_html_e( 'Membership no.', 'mms-membership' ); ?></th>
							<th><?php esc_html_e( 'Validity', 'mms-membership' ); ?></th>
							<th><?php esc_html_e( 'Result', 'mms-membership' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php
					$shown = 0;
					foreach ( $data['rows'] as $row ) :
						if ( $shown >= self::PREVIEW_LIMIT ) {
							break;
						}
						$shown++;
						$d = $row['data'];
						?>
						<tr>
							<td><?php echo esc_html( (string) $row['line'] ); ?></td>
							<td><?php echo esc_html( $d['company_name'] ); ?></td>
							<td><?php echo esc_html( $d['membership_type'] ); ?></td>
							<td><?php echo esc_html( MMS_Status::label( $d['status'] ) ); ?></td>
							<td><?php echo esc_html( '' !== $d['membership_no'] ? $d['membership_no'] : '—' ); ?></td>
							<td>
								<?php
								echo esc_html(
									( '' !== $d['started_at'] || '' !== $d['expires_at'] )
										? ( '' !== $d['started_at'] ? mysql2date( 'd/m/Y', $d['started_at'] ) : '—' ) . ' – ' . ( '' !== $d['expires_at'] ? mysql2date( 'd/m/Y', $d['expires_at'] ) : '—' )
										: '—'
								);
								?>
							</td>
							<td>
								<?php self::render_row_state( $row ); ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php if ( (int) $stats['total'] > self::PREVIEW_LIMIT ) : ?>
				<p class="description">
					<?php
					printf(
						/* translators: %d: rows shown */
						esc_html__( 'Showing the first %d rows. All rows are validated and imported.', 'mms-membership' ),
						(int) self::PREVIEW_LIMIT
					);
					?>
				</p>
			<?php endif; ?>
		</div>

		<div class="mms-form-card">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="mms_import_confirm" />
				<input type="hidden" name="mms_import_token" value="<?php echo esc_attr( $token ); ?>" />
				<?php wp_nonce_field( self::NONCE_CONFIRM . '_' . $token ); ?>
				<div class="mms-form-field">
					<label>
						<input type="checkbox" name="create_accounts" value="1" <?php disabled( 0, (int) $stats['accountable'] ); ?> />
						<?php esc_html_e( 'Create member accounts for imported rows', 'mms-membership' ); ?>
					</label>
					<p class="description">
						<?php
						printf(
							/* translators: %d: rows with a usable email */
							esc_html__( '%d row(s) have a PIC or company email that can be used as the account login. Accounts are created with a random password and no email is sent — use Reset Links later to send set-password links.', 'mms-membership' ),
							(int) $stats['accountable']
						);
						?>
					</p>
				</div>
				<p>
					<button type="submit" class="button button-primary" <?php disabled( 0, (int) $stats['valid'] ); ?>>
						<?php
						printf(
							/* translators: %d: valid rows */
							esc_html__( 'Import %d row(s)', 'mms-membership' ),
							(int) $stats['valid']
						);
						?>
					</button>
					<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ); ?>"><?php esc_html_e( 'Cancel', 'mms-membership' ); ?></a>
				</p>
				<p class="description"><?php esc_html_e( 'Rows with errors or duplicate membership numbers are not imported. Fix them in the file and upload again.', 'mms-membership' ); ?></p>
			</form>
		</div>
		<?php
	}

	/**
	 * Result screen after import.
	 *
	 * @param array $result Result data.
	 * @return void
	 */
	private static function render_result( $result ) {
		?>
		<div class="notice notice-success">
			<p>
				<?php
				printf(
					/* translators: 1: imported rows, 2: skipped rows, 3: filename */
					esc_html__( '%1$d record(s) imported from %3$s. %2$d row(s) were skipped or failed.', 'mms-membership' ),
					(int) $result['imported'],
					(int) $result['skipped'],
					esc_html( $result['filename'] )
				);
				?>
			</p>
			<?php if ( $result['paused'] ) : ?>
				<p><?php esc_html_e( 'Outbound email is paused. Imported active members will not receive reminders until you switch it back on in Settings → Emails.', 'mms-membership' ); ?></p>
			<?php elseif ( (int) $result['active'] > 0 ) : ?>
				<p><?php esc_html_e( 'Warning: email pause is off and active rows were imported. Review Settings → Emails before the 02:00 expiry cron runs.', 'mms-membership' ); ?></p>
			<?php endif; ?>
		</div>

		<?php if ( ! empty( $result['create_accounts'] ) ) : ?>
			<div class="notice notice-info">
				<p>
					<?php
					printf(
						/* translators: 1: accounts created, 2: accounts linked to existing users */
						esc_html__( '%1$d member account(s) created and linked to their company. %2$d row(s) were linked to existing accounts. No password email was sent — use Reset Links to send set-password links when you are ready.', 'mms-membership' ),
						(int) ( $result['accounts_created'] ?? 0 ),
						(int) ( $result['accounts_linked'] ?? 0 )
					);
					?>
				</p>
			</div>
			<?php if ( ! empty( $result['account_failed'] ) ) : ?>
				<div class="mms-form-card">
					<h2><?php esc_html_e( 'Rows imported without a member account', 'mms-membership' ); ?></h2>
					<ul>
						<?php foreach ( $result['account_failed'] as $message ) : ?>
							<li><?php echo esc_html( $message ); ?></li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>
		<?php endif; ?>

		<?php if ( ! empty( $result['failed'] ) ) : ?>
			<div class="mms-form-card">
				<h2><?php esc_html_e( 'Rows that could not be imported', 'mms-membership' ); ?></h2>
				<ul>
					<?php foreach ( $result['failed'] as $message ) : ?>
						<li><?php echo esc_html( $message ); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * Render a row state badge with reasons.
	 *
	 * @param array $row Validated row.
	 * @return void
	 */
	private static function render_row_state( $row ) {
		$notes = array_merge( $row['problems'], $row['warnings'] );

		if ( 'valid' === $row['state'] ) {
			echo '<span class="mms-pill">' . esc_html__( 'Ready', 'mms-membership' ) . '</span>';
		} elseif ( 'skip' === $row['state'] ) {
			echo '<span class="mms-pill">' . esc_html__( 'Skip', 'mms-membership' ) . '</span>';
		} else {
			echo '<span class="mms-pill">' . esc_html__( 'Error', 'mms-membership' ) . '</span>';
		}

		if ( ! empty( $notes ) ) {
			echo '<br /><small>' . esc_html( implode( ' ', $notes ) ) . '</small>';
		}
	}

	/**
	 * Inline admin notice for upload errors.
	 *
	 * @param string $code Message code.
	 * @return void
	 */
	private static function render_notice( $code ) {
		$messages = array(
			'nofile'  => __( 'Choose a CSV or XLSX file to upload.', 'mms-membership' ),
			'size'    => __( 'The file is larger than 2 MB. Split it into smaller files.', 'mms-membership' ),
			'type'    => __( 'Only .csv and .xlsx files are supported. Save Excel .xls files as .xlsx first.', 'mms-membership' ),
			'empty'   => __( 'No data rows were found in the file.', 'mms-membership' ),
			'header'  => __( 'The header row is missing or does not match the import template. Include at least company_name and membership_type.', 'mms-membership' ),
			'max'     => __( 'The file has more than 1,000 rows. Split it into smaller files.', 'mms-membership' ),
			'read'    => __( 'The file could not be read. Re-save it as CSV or XLSX and try again.', 'mms-membership' ),
			'expired' => __( 'The import preview expired or belongs to another user. Upload the file again.', 'mms-membership' ),
		);

		if ( ! isset( $messages[ $code ] ) ) {
			return;
		}

		echo '<div class="notice notice-error"><p>' . esc_html( $messages[ $code ] ) . '</p></div>';
	}

	/* ---------------------------------------------------------------------
	 * CSV / XLSX parsing
	 * ------------------------------------------------------------------ */

	/**
	 * Parse a CSV file into template rows.
	 *
	 * @param string $path Uploaded file path.
	 * @return array|WP_Error
	 */
	public static function parse_csv( $path ) {
		$content = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( false === $content ) {
			return new WP_Error( 'read' );
		}

		if ( 0 === strpos( $content, "\xEF\xBB\xBF" ) ) {
			$content = substr( $content, 3 );
		}

		if ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $content, 'UTF-8' ) ) {
			$converted = @mb_convert_encoding( $content, 'UTF-8', 'Windows-1252' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( $converted ) {
				$content = $converted;
			}
		}

		$first_line = strtok( $content, "\r\n" );
		$delimiter  = ( substr_count( (string) $first_line, ';' ) > substr_count( (string) $first_line, ',' ) ) ? ';' : ',';

		$handle = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $handle, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		rewind( $handle );

		$map       = null;
		$rows      = array();
		$line_no   = 0;
		$data_rows = 0;

		while ( false !== ( $cells = fgetcsv( $handle, 0, $delimiter, '"', '' ) ) ) {
			$line_no++;

			if ( array( null ) === $cells ) {
				continue;
			}

			if ( null === $map ) {
				$map = self::header_map( $cells );

				if ( count( $map ) < 2 ) {
					fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					return new WP_Error( 'header' );
				}

				$fields = array_flip( $map );
				if ( ! isset( $fields['company_name'], $fields['membership_type'] ) ) {
					fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					return new WP_Error( 'header' );
				}

				continue;
			}

			$row         = self::row_from_cells( $map, $cells );
			$row['_line'] = $line_no;
			$rows[]      = $row;
			$data_rows++;

			if ( $data_rows > self::MAX_ROWS ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return new WP_Error( 'max' );
			}
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( null === $map ) {
			return new WP_Error( 'empty' );
		}

		return $rows;
	}

	/**
	 * Parse an XLSX file into template rows.
	 *
	 * @param string $path Uploaded file path.
	 * @return array|WP_Error
	 */
	public static function parse_xlsx( $path ) {
		$shared_xml = self::zip_read( $path, 'xl/sharedStrings.xml' );
		$sheet_path = self::xlsx_first_sheet( $path );
		$sheet_xml  = self::zip_read( $path, $sheet_path );

		if ( '' === $sheet_xml ) {
			return new WP_Error( 'read' );
		}

		$shared = self::xlsx_shared_strings( $shared_xml );
		$grid   = self::xlsx_sheet_rows( $sheet_xml, $shared );

		$map  = null;
		$rows = array();

		foreach ( $grid as $line_no => $cells ) {
			if ( null === $map ) {
				$map = self::header_map( $cells );

				if ( count( $map ) < 2 ) {
					continue;
				}

				$fields = array_flip( $map );
				if ( ! isset( $fields['company_name'], $fields['membership_type'] ) ) {
					return new WP_Error( 'header' );
				}

				continue;
			}

			$row          = self::row_from_cells( $map, $cells );
			$row['_line'] = $line_no;
			$rows[]       = $row;

			if ( count( $rows ) > self::MAX_ROWS ) {
				return new WP_Error( 'max' );
			}
		}

		if ( null === $map ) {
			return new WP_Error( 'empty' );
		}

		return $rows;
	}

	/**
	 * Map header cells to template field names.
	 *
	 * @param array $cells Header cells.
	 * @return array<int,string>
	 */
	private static function header_map( $cells ) {
		$map = array();

		foreach ( $cells as $index => $cell ) {
			$key = self::normalize_header( $cell );

			if ( in_array( $key, self::$headers, true ) ) {
				$map[ (int) $index ] = $key;
			}
		}

		return $map;
	}

	/**
	 * Normalise a header cell.
	 *
	 * @param string $cell Raw cell.
	 * @return string
	 */
	private static function normalize_header( $cell ) {
		$cell = trim( (string) $cell );
		$cell = preg_replace( '/^\xEF\xBB\xBF/', '', $cell );
		$cell = strtolower( $cell );
		$cell = preg_replace( '/[\s\-]+/', '_', $cell );

		return trim( preg_replace( '/_+/', '_', $cell ), '_' );
	}

	/**
	 * Build a template row from mapped cells.
	 *
	 * @param array $map   Index => field.
	 * @param array $cells Row cells.
	 * @return array<string,string>
	 */
	private static function row_from_cells( $map, $cells ) {
		$row = array_fill_keys( self::$headers, '' );

		foreach ( $map as $index => $field ) {
			$row[ $field ] = isset( $cells[ $index ] ) ? trim( (string) $cells[ $index ] ) : '';
		}

		return $row;
	}

	/**
	 * First worksheet path from the workbook.
	 *
	 * @param string $path XLSX file.
	 * @return string
	 */
	private static function xlsx_first_sheet( $path ) {
		$workbook = self::zip_read( $path, 'xl/workbook.xml' );
		$rels     = self::zip_read( $path, 'xl/_rels/workbook.xml.rels' );

		if ( '' !== $workbook && '' !== $rels ) {
			$wb = @simplexml_load_string( $workbook ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$rl = @simplexml_load_string( $rels ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			if ( $wb && $rl ) {
				$main_ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
				$doc_ns  = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
				$sheets  = $wb->children( $main_ns )->sheets->sheet;

				if ( isset( $sheets[0] ) ) {
					$rid = (string) $sheets[0]->attributes( $doc_ns )['id'];

					foreach ( $rl->children( 'http://schemas.openxmlformats.org/package/2006/relationships' )->Relationship as $rel ) {
						$attrs = $rel->attributes();

						if ( (string) $attrs['Id'] === $rid ) {
							$target = ltrim( (string) $attrs['Target'], '/' );
							if ( '' !== $target ) {
								return 0 === strpos( $target, 'xl/' ) ? $target : 'xl/' . $target;
							}
						}
					}
				}
			}
		}

		return 'xl/worksheets/sheet1.xml';
	}

	/**
	 * Shared strings from an XLSX workbook.
	 *
	 * @param string $xml sharedStrings.xml.
	 * @return array<int,string>
	 */
	private static function xlsx_shared_strings( $xml ) {
		$strings = array();

		if ( '' === $xml ) {
			return $strings;
		}

		$sx = @simplexml_load_string( $xml ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $sx ) {
			return $strings;
		}

		$ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

		foreach ( $sx->children( $ns )->si as $si ) {
			$text = '';
			$t    = $si->children( $ns )->t;

			if ( isset( $t[0] ) ) {
				$text .= (string) $t[0];
			}

			foreach ( $si->children( $ns )->r as $run ) {
				$rt = $run->children( $ns )->t;
				if ( isset( $rt[0] ) ) {
					$text .= (string) $rt[0];
				}
			}

			$strings[] = $text;
		}

		return $strings;
	}

	/**
	 * Sheet rows as numeric-index grids.
	 *
	 * @param string $xml    Sheet XML.
	 * @param array  $shared Shared strings.
	 * @return array<int,array<int,string>>
	 */
	private static function xlsx_sheet_rows( $xml, $shared ) {
		$rows = array();

		if ( '' === $xml ) {
			return $rows;
		}

		$sx = @simplexml_load_string( $xml ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $sx ) {
			return $rows;
		}

		$ns     = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
		$rows   = array();
		$offset = 0;

		foreach ( $sx->children( $ns )->sheetData->row as $row ) {
			$offset++;
			$row_attrs = $row->attributes();
			$number    = (string) $row_attrs['r'];
			$line      = '' !== $number ? (int) $number : $offset;
			$cells     = array();

			foreach ( $row->children( $ns )->c as $cell ) {
				$cell_attrs = $cell->attributes();
				$col        = self::cell_column( (string) $cell_attrs['r'] );
				if ( $col < 0 ) {
					continue;
				}

				$type  = (string) $cell_attrs['t'];
				$value = '';

				if ( 's' === $type ) {
					$index = (int) $cell->children( $ns )->v;
					$value = isset( $shared[ $index ] ) ? $shared[ $index ] : '';
				} elseif ( 'inlineStr' === $type ) {
					$value = (string) $cell->children( $ns )->is->t;
				} elseif ( 'b' === $type ) {
					$value = '1' === (string) $cell->children( $ns )->v ? '1' : '0';
				} else {
					$value = (string) $cell->children( $ns )->v;
				}

				$cells[ $col ] = $value;
			}

			if ( empty( $cells ) ) {
				continue;
			}

			$width = max( array_keys( $cells ) ) + 1;
			$line_cells = array_fill( 0, $width, '' );

			foreach ( $cells as $index => $value ) {
				$line_cells[ $index ] = $value;
			}

			$rows[ $line ] = $line_cells;
		}

		return $rows;
	}

	/**
	 * Zero-based column index from a cell reference (A1 => 0).
	 *
	 * @param string $ref Cell reference.
	 * @return int
	 */
	private static function cell_column( $ref ) {
		if ( ! preg_match( '/^([A-Z]+)/i', (string) $ref, $matches ) ) {
			return -1;
		}

		$letters = strtoupper( $matches[1] );
		$index   = 0;

		for ( $i = 0, $len = strlen( $letters ); $i < $len; $i++ ) {
			$index = ( $index * 26 ) + ( ord( $letters[ $i ] ) - 64 );
		}

		return $index - 1;
	}

	/**
	 * Read one entry from a ZIP archive (ZipArchive when available).
	 *
	 * @param string $path  ZIP file.
	 * @param string $entry Entry name.
	 * @return string
	 */
	private static function zip_read( $path, $entry ) {
		if ( class_exists( 'ZipArchive' ) ) {
			$zip = new ZipArchive();

			if ( true === $zip->open( $path ) ) {
				$data = $zip->getFromName( $entry );
				$zip->close();

				if ( false !== $data ) {
					return $data;
				}
			}
		}

		$data = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( false === $data ) {
			return '';
		}

		$eocd = strrpos( $data, "PK\x05\x06" );

		if ( false === $eocd ) {
			return '';
		}

		$count  = unpack( 'v', substr( $data, $eocd + 10, 2 ) );
		$offset = unpack( 'V', substr( $data, $eocd + 16, 4 ) );
		$pos    = (int) $offset[1];

		for ( $i = 0, $total = (int) $count[1]; $i < $total; $i++ ) {
			if ( "PK\x01\x02" !== substr( $data, $pos, 4 ) ) {
				break;
			}

			$method       = unpack( 'v', substr( $data, $pos + 10, 2 ) );
			$compressed   = unpack( 'V', substr( $data, $pos + 20, 4 ) );
			$name_len     = unpack( 'v', substr( $data, $pos + 28, 2 ) );
			$extra_len    = unpack( 'v', substr( $data, $pos + 30, 2 ) );
			$comment_len  = unpack( 'v', substr( $data, $pos + 32, 2 ) );
			$local_offset = unpack( 'V', substr( $data, $pos + 42, 4 ) );
			$name         = substr( $data, $pos + 46, (int) $name_len[1] );

			if ( $name === $entry ) {
				$local      = (int) $local_offset[1];
				$local_name = unpack( 'v', substr( $data, $local + 26, 2 ) );
				$local_ext  = unpack( 'v', substr( $data, $local + 28, 2 ) );
				$start      = $local + 30 + (int) $local_name[1] + (int) $local_ext[1];
				$raw        = substr( $data, $start, (int) $compressed[1] );

				if ( 0 === (int) $method[1] ) {
					return $raw;
				}

				if ( 8 === (int) $method[1] ) {
					$out = @gzinflate( $raw ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					return false === $out ? '' : $out;
				}

				return '';
			}

			$pos += 46 + (int) $name_len[1] + (int) $extra_len[1] + (int) $comment_len[1];
		}

		return '';
	}

	/* ---------------------------------------------------------------------
	 * Validation + import
	 * ------------------------------------------------------------------ */

	/**
	 * Validate parsed rows.
	 *
	 * @param array  $rows           Parsed rows.
	 * @param string $default_status Default status slug.
	 * @return array{rows:array<int,array>,stats:array<string,int>}
	 */
	public static function validate_rows( $rows, $default_status ) {
		global $wpdb;

		$application_table = MMS_DB::table( MMS_DB::APPLICATION );
		$existing_members  = array_flip(
			array_map(
				'strval',
				(array) $wpdb->get_col( "SELECT membership_no FROM {$application_table} WHERE membership_no IS NOT NULL AND membership_no <> ''" ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			)
		);
		$existing_certs    = array_flip(
			array_map(
				'strval',
				(array) $wpdb->get_col( "SELECT certificate_no FROM {$application_table} WHERE certificate_no <> ''" ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			)
		);

		$types       = MMS_Membership_Types::get_types();
		$states      = MMS_Membership_Types::get_states();
		$state_names = array();

		foreach ( $states as $state ) {
			if ( isset( $state['name'] ) ) {
				$state_names[ strtolower( trim( (string) $state['name'] ) ) ] = trim( (string) $state['name'] );
			}
		}

		$seen_membership = array();
		$seen_cert       = array();
		$validated       = array();
		$stats           = array(
			'total'       => 0,
			'valid'       => 0,
			'skipped'     => 0,
			'errors'      => 0,
			'active'      => 0,
			'active_soon' => 0,
			'accountable' => 0,
		);

		$today = new DateTimeImmutable( 'today', wp_timezone() );

		foreach ( $rows as $raw ) {
			$line = isset( $raw['_line'] ) ? (int) $raw['_line'] : 0;
			unset( $raw['_line'] );

			$data = self::normalize_row( $raw );

			if ( self::is_blank_row( $data ) ) {
				continue;
			}

			$stats['total']++;
			$problems = array();
			$warnings = array();
			$skip     = false;

			$data['company_name'] = self::limit( $data['company_name'], 255 );

			if ( '' === $data['company_name'] ) {
				$problems[] = __( 'Company name is required.', 'mms-membership' );
			}

			$type_raw = strtolower( trim( $data['membership_type'] ) );
			$type     = '';

			if ( '' === $type_raw ) {
				$problems[] = __( 'Membership type is required.', 'mms-membership' );
			} elseif ( isset( $types[ $type_raw ] ) ) {
				$type = $type_raw;
			} else {
				foreach ( $types as $slug => $type_row ) {
					if ( isset( $type_row['label'] ) && strtolower( trim( (string) $type_row['label'] ) ) === $type_raw ) {
						$type = $slug;
						break;
					}
				}

				if ( '' === $type ) {
					$problems[] = sprintf(
						/* translators: 1: entered type, 2: allowed slugs */
						__( 'Unknown membership type “%1$s”. Use: %2$s.', 'mms-membership' ),
						$data['membership_type'],
						implode( ', ', array_keys( $types ) )
					);
				}
			}

			$status_raw = strtolower( trim( $data['status'] ) );
			$status     = '';

			if ( '' === $status_raw ) {
				$status = $default_status;
			} elseif ( 'pending' === $status_raw ) {
				$status = MMS_Status::SUBMITTED;
			} elseif ( in_array( $status_raw, array( MMS_Status::ACTIVE, MMS_Status::EXPIRED, MMS_Status::SUBMITTED, MMS_Status::APPROVED_UNPAID ), true ) ) {
				$status = $status_raw;
			} else {
				$problems[] = sprintf(
					/* translators: %s: entered status */
					__( 'Unknown status “%s”. Use active, expired, pending or approved_unpaid.', 'mms-membership' ),
					$data['status']
				);
			}

			$started = self::parse_date( $data['started_at'] );
			if ( false === $started ) {
				$problems[] = __( 'The start date is not valid.', 'mms-membership' );
				$started    = '';
			}

			$expires = self::parse_date( $data['expires_at'] );
			if ( false === $expires ) {
				$problems[] = __( 'The expiry date is not valid.', 'mms-membership' );
				$expires    = '';
			}

			if ( MMS_Status::ACTIVE === $status && '' === $expires ) {
				$problems[] = __( 'Active rows need a valid expiry date.', 'mms-membership' );
			}

			$data['membership_no']  = self::limit( $data['membership_no'], 50 );
			$data['certificate_no'] = self::limit( $data['certificate_no'], 50 );

			if ( in_array( $status, array( MMS_Status::ACTIVE, MMS_Status::EXPIRED ), true ) && '' === $data['membership_no'] ) {
				$problems[] = __( 'Membership number is required for active or expired rows.', 'mms-membership' );
			}

			if ( '' !== $data['membership_no'] ) {
				if ( isset( $seen_membership[ $data['membership_no'] ] ) ) {
					$skip       = true;
					$problems[] = __( 'Duplicate membership number in this file.', 'mms-membership' );
				} elseif ( isset( $existing_members[ $data['membership_no'] ] ) ) {
					$skip       = true;
					$problems[] = __( 'Membership number already exists in MMS.', 'mms-membership' );
				}
			}

			if ( '' !== $data['certificate_no'] ) {
				if ( isset( $seen_cert[ $data['certificate_no'] ] ) ) {
					$warnings[] = __( 'Certificate number is repeated in this file.', 'mms-membership' );
				} elseif ( isset( $existing_certs[ $data['certificate_no'] ] ) ) {
					$warnings[] = __( 'Certificate number is already used by an existing record.', 'mms-membership' );
				}
			}

			$state = trim( $data['company_state'] );
			if ( '' !== $state ) {
				$key = strtolower( $state );
				if ( isset( $state_names[ $key ] ) ) {
					$data['company_state'] = $state_names[ $key ];
				} else {
					$warnings[] = sprintf(
						/* translators: %s: state value */
						__( 'State “%s” is not in the state list; saved as entered.', 'mms-membership' ),
						$state
					);
				}
			}

			$data['company_email'] = self::clean_email( $data['company_email'], $warnings, __( 'Company email', 'mms-membership' ) );
			$data['pic_email']     = self::clean_email( $data['pic_email'], $warnings, __( 'PIC email', 'mms-membership' ) );

			if ( '' === $data['company_email'] && '' === $data['pic_email'] ) {
				$warnings[] = __( 'No valid email — reminders cannot reach this record.', 'mms-membership' );
			}

			if ( '' === $data['pic_name'] ) {
				$data['pic_name'] = $data['company_name'];
			}

			$data['membership_type'] = '' !== $type ? $type : $data['membership_type'];
			$data['status']          = '' !== $status ? $status : MMS_Status::EXPIRED;
			$data['started_at']      = $started;
			$data['expires_at']      = $expires;

			$row_state = 'valid';

			if ( $skip ) {
				$row_state = 'skip';
			} elseif ( ! empty( $problems ) ) {
				$row_state = 'error';
			}

			if ( 'valid' === $row_state && '' !== $data['membership_no'] ) {
				$seen_membership[ $data['membership_no'] ] = true;
			}

			if ( 'valid' === $row_state && '' !== $data['certificate_no'] ) {
				$seen_cert[ $data['certificate_no'] ] = true;
			}

			if ( 'valid' === $row_state ) {
				$stats['valid']++;

				if ( '' !== $data['pic_email'] || '' !== $data['company_email'] ) {
					$stats['accountable']++;
				}

				if ( MMS_Status::ACTIVE === $status ) {
					$stats['active']++;

					$expiry = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $expires, wp_timezone() );
					if ( $expiry ) {
						$days = (int) $today->diff( $expiry->setTime( 0, 0, 0 ) )->format( '%r%a' );
						if ( $days >= 0 && $days <= 31 ) {
							$stats['active_soon']++;
						}
					}
				}
			} elseif ( 'skip' === $row_state ) {
				$stats['skipped']++;
			} else {
				$stats['errors']++;
			}

			$validated[] = array(
				'line'     => $line,
				'data'     => $data,
				'problems' => $problems,
				'warnings' => $warnings,
				'state'    => $row_state,
			);
		}

		return array(
			'rows'  => $validated,
			'stats' => $stats,
		);
	}

	/**
	 * Insert validated rows.
	 *
	 * @param array  $rows            Validated rows.
	 * @param string $filename        Source filename.
	 * @param bool   $create_accounts Create a member account for each imported row (no email is sent).
	 * @return array{imported:int,failed:array<int,string>,accounts_created:int,accounts_linked:int,account_failed:array<int,string>}
	 */
	public static function import_rows( $rows, $filename, $create_accounts = false ) {
		global $wpdb;

		$imported         = 0;
		$failed           = array();
		$accounts_created = 0;
		$accounts_linked  = 0;
		$account_failed   = array();

		foreach ( $rows as $row ) {
			if ( 'valid' !== $row['state'] ) {
				continue;
			}

			$data   = $row['data'];
			$app_id = MMS_Applications::create( $data['membership_type'] );

			if ( ! $app_id ) {
				$failed[] = sprintf(
					/* translators: %d: row number */
					__( 'Row %d: the record could not be created.', 'mms-membership' ),
					(int) $row['line']
				);
				continue;
			}

			$now = current_time( 'mysql' );

			$updated = $wpdb->update(
				MMS_DB::table( MMS_DB::APPLICATION ),
				array(
					'reference'      => MMS_Applications::build_reference( $app_id ),
					'status'         => $data['status'],
					'submitted_at'   => $now,
					'started_at'     => '' !== $data['started_at'] ? $data['started_at'] : null,
					'expires_at'     => '' !== $data['expires_at'] ? $data['expires_at'] : null,
					'membership_no'  => '' !== $data['membership_no'] ? $data['membership_no'] : null,
					'certificate_no' => $data['certificate_no'],
					'reviewed_by'    => get_current_user_id(),
					'reviewed_at'    => $now,
					'updated_at'     => $now,
				),
				array( 'id' => $app_id ),
				array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' ),
				array( '%d' )
			);

			if ( false === $updated ) {
				$wpdb->delete( MMS_DB::table( MMS_DB::APPLICATION ), array( 'id' => $app_id ), array( '%d' ) );
				$failed[] = sprintf(
					/* translators: %d: row number */
					__( 'Row %d: duplicate or invalid membership number — record not saved.', 'mms-membership' ),
					(int) $row['line']
				);
				continue;
			}

			MMS_Applications::save_meta(
				$app_id,
				array(
					'company_name'    => $data['company_name'],
					'company_reg_no'  => $data['company_reg_no'],
					'company_address' => $data['company_address'],
					'company_phone'   => $data['company_phone'],
					'company_email'   => $data['company_email'],
					'company_website' => $data['company_website'],
					'company_state'   => $data['company_state'],
					'pic_name'        => $data['pic_name'],
					'pic_position'    => $data['pic_position'],
					'pic_email'       => $data['pic_email'],
					'pic_phone'       => $data['pic_phone'],
				)
			);

			MMS_Applications::log(
				$app_id,
				'membership_imported',
				sprintf(
					/* translators: 1: filename, 2: row number */
					__( 'Imported from %1$s (row %2$d).', 'mms-membership' ),
					$filename,
					(int) $row['line']
				),
				get_current_user_id()
			);

			if ( $create_accounts ) {
				$account_meta = $data;

				if ( '' === $account_meta['pic_email'] ) {
					$account_meta['pic_email'] = $account_meta['company_email'];
				}

				$account_email = sanitize_email( $account_meta['pic_email'] );
				$existing      = '' !== $account_email ? get_user_by( 'email', $account_email ) : false;

				if ( '' === $account_email || ! is_email( $account_email ) ) {
					$account_failed[] = sprintf(
						/* translators: %d: row number */
						__( 'Row %d: imported without an account — no PIC or company email.', 'mms-membership' ),
						(int) $row['line']
					);
				} elseif ( $existing instanceof WP_User && MMS_Members::is_staff_account( $existing ) ) {
					$account_failed[] = sprintf(
						/* translators: 1: row number, 2: email */
						__( 'Row %1$d: imported without an account — %2$s belongs to a staff user.', 'mms-membership' ),
						(int) $row['line'],
						$account_email
					);
				} else {
					$member = MMS_Members::create_from_application( array( 'id' => $app_id ), $account_meta );

					if ( is_wp_error( $member ) ) {
						$account_failed[] = sprintf(
							/* translators: 1: row number, 2: error message */
							__( 'Row %1$d: member account not created — %2$s', 'mms-membership' ),
							(int) $row['line'],
							$member->get_error_message()
						);
					} else {
						if ( ! empty( $member['created'] ) ) {
							$accounts_created++;
						} else {
							$accounts_linked++;
						}

						MMS_Applications::log(
							$app_id,
							! empty( $member['created'] ) ? 'member_account_created' : 'member_account_linked',
							sprintf(
								/* translators: 1: user ID, 2: email, 3: filename, 4: row number */
								__( 'Member account #%1$d (%2$s) %5$s during import from %3$s (row %4$d); no email sent.', 'mms-membership' ),
								(int) $member['user_id'],
								$account_email,
								$filename,
								(int) $row['line'],
								! empty( $member['created'] ) ? __( 'created', 'mms-membership' ) : __( 'linked', 'mms-membership' )
							),
							get_current_user_id()
						);
					}
				}
			}

			$imported++;
		}

		return array(
			'imported'         => $imported,
			'failed'           => $failed,
			'accounts_created' => $accounts_created,
			'accounts_linked'  => $accounts_linked,
			'account_failed'   => $account_failed,
		);
	}

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Sanitise template fields.
	 *
	 * @param array $raw Raw row.
	 * @return array<string,string>
	 */
	private static function normalize_row( $raw ) {
		$clean = array();

		foreach ( self::$headers as $field ) {
			$value = isset( $raw[ $field ] ) ? trim( (string) $raw[ $field ] ) : '';

			if ( 'company_address' === $field ) {
				$clean[ $field ] = sanitize_textarea_field( $value );
			} elseif ( 'company_website' === $field ) {
				$clean[ $field ] = esc_url_raw( $value );
			} else {
				$clean[ $field ] = sanitize_text_field( $value );
			}
		}

		return $clean;
	}

	/**
	 * Whether every field is blank.
	 *
	 * @param array $data Row data.
	 * @return bool
	 */
	private static function is_blank_row( $data ) {
		foreach ( $data as $value ) {
			if ( '' !== $value ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Truncate a value to a database-safe length.
	 *
	 * @param string $value Value.
	 * @param int    $max   Maximum characters.
	 * @return string
	 */
	private static function limit( $value, $max ) {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
	}

	/**
	 * Parse a date value into MySQL datetime.
	 *
	 * @param string $value Raw value.
	 * @return string|false MySQL datetime or false when invalid.
	 */
	public static function parse_date( $value ) {
		$value = trim( (string) $value );

		if ( '' === $value ) {
			return '';
		}

		if ( is_numeric( $value ) ) {
			$serial = (float) $value;
			if ( $serial > 20000 && $serial < 80000 ) {
				$timestamp = (int) round( ( $serial - 25569 ) * 86400 );
				return gmdate( 'Y-m-d 00:00:00', $timestamp );
			}
		}

		$formats = array( 'Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y', 'Y/m/d', 'j/n/Y', 'j-n-Y', 'd M Y', 'j M Y', 'Ymd' );

		foreach ( $formats as $format ) {
			$date = DateTimeImmutable::createFromFormat( '!' . $format, $value, wp_timezone() );
			if ( ! $date instanceof DateTimeImmutable ) {
				continue;
			}

			$errors = DateTimeImmutable::getLastErrors();
			if ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) {
				continue;
			}

			$year = (int) $date->format( 'Y' );
			if ( $year < 1990 || $year > 2100 ) {
				continue;
			}

			return $date->format( 'Y-m-d 00:00:00' );
		}

		return false;
	}

	/**
	 * Validate and clean an email, adding a warning when it is dropped.
	 *
	 * @param string $email    Email.
	 * @param array  $warnings Warning list (by reference).
	 * @param string $label    Field label.
	 * @return string
	 */
	private static function clean_email( $email, &$warnings, $label ) {
		$email = trim( (string) $email );

		if ( '' === $email ) {
			return '';
		}

		if ( ! is_email( $email ) ) {
			$warnings[] = sprintf(
				/* translators: 1: field label, 2: email value */
				__( '%1$s “%2$s” is not valid and was not saved.', 'mms-membership' ),
				$label,
				$email
			);

			return '';
		}

		return sanitize_email( $email );
	}

	/**
	 * Enable the outbound email pause switch.
	 *
	 * @return void
	 */
	private static function set_email_paused() {
		$settings = get_option( MMS_Emails::OPTION, array() );

		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		$settings['email_paused'] = 1;
		update_option( MMS_Emails::OPTION, $settings, false );
	}

	/**
	 * Redirect back to the import screen.
	 *
	 * @param array $args Query args.
	 * @return void
	 */
	private static function redirect( $args ) {
		wp_safe_redirect(
			add_query_arg(
				array_merge( array( 'page' => self::PAGE ), $args ),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}
