<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MMS_Admin_Bulk_Email {

	const PAGE            = 'mms-bulk-email';
	const ACTION_COMPOSE  = 'mms_bulk_compose';
	const ACTION_SETTINGS = 'mms_bulk_settings';
	const ACTION_CANCEL   = 'mms_bulk_cancel';
	const ACTION_RETRY    = 'mms_bulk_retry';
	const NONCE_COMPOSE   = 'mms_admin_bulk_compose';
	const NONCE_SETTINGS  = 'mms_admin_bulk_settings';
	const NONCE_CANCEL    = 'mms_admin_bulk_cancel';
	const NONCE_RETRY     = 'mms_admin_bulk_retry';
	const AJAX_NONCE      = 'mms_bulk_email_ajax';
	const CAPABILITY      = 'mms_manage_bulk_email';

	public static function init() {
		add_action( 'admin_post_' . self::ACTION_COMPOSE, array( __CLASS__, 'handle_compose' ) );
		add_action( 'admin_post_' . self::ACTION_SETTINGS, array( __CLASS__, 'handle_settings' ) );
		add_action( 'admin_post_' . self::ACTION_CANCEL, array( __CLASS__, 'handle_cancel' ) );
		add_action( 'admin_post_' . self::ACTION_RETRY, array( __CLASS__, 'handle_retry' ) );
		add_action( 'wp_ajax_mms_bulk_audience', array( __CLASS__, 'ajax_audience' ) );
		add_action( 'wp_ajax_mms_bulk_preview', array( __CLASS__, 'ajax_preview' ) );
		add_action( 'wp_ajax_mms_bulk_test', array( __CLASS__, 'ajax_test' ) );
		add_filter( 'mce_external_plugins', array( __CLASS__, 'register_editor_plugins' ) );
	}

	public static function register_editor_plugins( $plugins ) {
		$plugins['table'] = MMS_MEMBERSHIP_URL . 'assets/js/tinymce/table.plugin.min.js';
		return $plugins;
	}

	public static function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage bulk email.', 'mms-membership' ), 403 );
		}

		$view     = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'compose';
		$campaign = MMS_Bulk_Email::get_campaign( isset( $_GET['campaign'] ) ? absint( wp_unslash( $_GET['campaign'] ) ) : 0 );
		$message  = isset( $_GET['mms_msg'] ) ? sanitize_key( wp_unslash( $_GET['mms_msg'] ) ) : '';

		if ( ! in_array( $view, array( 'compose', 'drafts', 'history' ), true ) ) {
			$view = 'compose';
		}

		$draft = null;
		if ( 'compose' === $view && isset( $_GET['draft'] ) ) {
			$draft = MMS_Bulk_Email::get_campaign( absint( wp_unslash( $_GET['draft'] ) ) );
			if ( ! $draft || 'draft' !== $draft['status'] ) {
				$draft = null;
			}
		}

		?>
		<div class="wrap mms-wrap mms-admin-ui">
			<div class="mms-hero mms-hero-compact">
				<div>
					<p class="mms-hero-eyebrow"><?php esc_html_e( 'MACM Membership', 'mms-membership' ); ?></p>
					<h1><?php esc_html_e( 'Bulk Email', 'mms-membership' ); ?></h1>
					<p class="mms-hero-sub"><?php esc_html_e( 'Compose member announcements, send a test email and monitor queued delivery.', 'mms-membership' ); ?></p>
				</div>
				<div class="mms-hero-actions">
					<a class="mms-btn mms-btn-ghost" href="<?php echo esc_url( self::url( 'drafts' ) ); ?>"><span class="dashicons dashicons-edit" aria-hidden="true"></span><?php esc_html_e( 'Drafts', 'mms-membership' ); ?></a>
					<a class="mms-btn mms-btn-ghost" href="<?php echo esc_url( self::url( 'history' ) ); ?>"><span class="dashicons dashicons-backup" aria-hidden="true"></span><?php esc_html_e( 'History', 'mms-membership' ); ?></a>
					<a class="mms-btn mms-btn-ghost" href="<?php echo esc_url( admin_url( 'admin.php?page=mms-membership' ) ); ?>"><span class="dashicons dashicons-dashboard" aria-hidden="true"></span><?php esc_html_e( 'Dashboard', 'mms-membership' ); ?></a>
				</div>
			</div>

			<?php self::render_notice( $message ); ?>

			<?php
			if ( 'compose' === $view ) {
				self::render_compose( $draft );
			} elseif ( 'drafts' === $view ) {
				self::render_drafts();
			} elseif ( $campaign ) {
				self::render_campaign( $campaign );
			} else {
				self::render_history();
			}
			?>
		</div>
		<?php
	}

	public static function handle_compose() {
		self::authorize( self::NONCE_COMPOSE );

		$intent     = isset( $_POST['intent'] ) ? sanitize_key( wp_unslash( $_POST['intent'] ) ) : 'draft';
		$campaign_id = isset( $_POST['campaign_id'] ) ? absint( wp_unslash( $_POST['campaign_id'] ) ) : 0;
		$data        = array(
			'subject'       => isset( $_POST['subject'] ) ? wp_unslash( $_POST['subject'] ) : '',
			'body'          => isset( $_POST['body'] ) ? wp_unslash( $_POST['body'] ) : '',
			'campaign_key'  => isset( $_POST['campaign_key'] ) ? wp_unslash( $_POST['campaign_key'] ) : '',
			'sender_email'  => isset( $_POST['sender_email'] ) ? wp_unslash( $_POST['sender_email'] ) : '',
			'reply_to_email' => isset( $_POST['reply_to_email'] ) ? wp_unslash( $_POST['reply_to_email'] ) : '',
			'audience'      => isset( $_POST['audience'] ) ? wp_unslash( $_POST['audience'] ) : array(),
		);

		$result = MMS_Bulk_Email::save_draft( $data, $campaign_id );
		if ( is_wp_error( $result ) ) {
			$message = 'mms_bulk_invalid_sender' === $result->get_error_code() ? 'settings_error' : 'error';
			self::redirect( 'compose', $message, array( 'draft' => $campaign_id ) );
		}

		if ( 'queue' === $intent ) {
			$queued = MMS_Bulk_Email::queue_campaign( $result );
			self::redirect( 'history', is_wp_error( $queued ) ? 'queue_error' : 'queued', array( 'campaign' => $result ) );
		}

		self::redirect( 'drafts', 'draft_saved', array( 'draft' => $result ) );
	}

	public static function handle_settings() {
		self::authorize( self::NONCE_SETTINGS );

		$result = MMS_Bulk_Email::save_settings(
			isset( $_POST['sender_email'] ) ? wp_unslash( $_POST['sender_email'] ) : '',
			isset( $_POST['reply_to_email'] ) ? wp_unslash( $_POST['reply_to_email'] ) : ''
		);

		self::redirect( 'compose', is_wp_error( $result ) ? 'settings_error' : 'settings_saved' );
	}

	public static function handle_cancel() {
		self::authorize( self::NONCE_CANCEL );
		$campaign_id = isset( $_POST['campaign_id'] ) ? absint( wp_unslash( $_POST['campaign_id'] ) ) : 0;
		$cancelled   = MMS_Bulk_Email_Queue::cancel_campaign( $campaign_id );
		self::redirect( 'history', $cancelled ? 'cancelled' : 'cancel_invalid', array( 'campaign' => $campaign_id ) );
	}

	public static function handle_retry() {
		self::authorize( self::NONCE_RETRY );
		$campaign_id = isset( $_POST['campaign_id'] ) ? absint( wp_unslash( $_POST['campaign_id'] ) ) : 0;
		$result      = MMS_Bulk_Email_Queue::retry_failed( $campaign_id );
		self::redirect( 'history', is_wp_error( $result ) ? 'retry_invalid' : 'retry_queued', array( 'campaign' => $campaign_id ) );
	}

	public static function ajax_audience() {
		self::authorize_ajax();

		$audience = MMS_Bulk_Email::sanitize_audience( isset( $_POST['audience'] ) ? wp_unslash( $_POST['audience'] ) : array() );
		$report   = MMS_Bulk_Email::recipient_report( $audience );
		$members  = array();
		$matches  = array( 'recipients' => array() );

		if ( 'selected' === $audience['mode'] ) {
			$search_audience = array( 'mode' => 'all', 'search' => $audience['search'] );
			$matches         = MMS_Bulk_Email::recipient_report( $search_audience );

			foreach ( array_slice( $matches['recipients'], 0, 100 ) as $recipient ) {
				$members[] = array(
					'id'        => $recipient['user_id'],
					'name'      => $recipient['name'],
					'email'     => $recipient['email'],
					'company'   => $recipient['company_name'],
					'reference' => $recipient['reference'],
					'status'    => $recipient['status'],
				);
			}
		}

		wp_send_json_success(
			array(
				'count'       => count( $report['recipients'] ),
				'excluded'    => $report['excluded'],
				'recipients'  => $report['recipients'],
				'members'     => $members,
				'truncated'   => 'selected' === $audience['mode'] && count( $matches['recipients'] ) > 100,
			)
		);
	}

	public static function ajax_preview() {
		self::authorize_ajax();

		$subject = isset( $_POST['subject'] ) ? wp_unslash( $_POST['subject'] ) : '';
		$body    = isset( $_POST['body'] ) ? wp_unslash( $_POST['body'] ) : '';
		$settings = self::requested_delivery_settings();

		if ( is_wp_error( $settings ) ) {
			wp_send_json_error( array( 'message' => $settings->get_error_message() ), 400 );
		}

		$campaign = array(
			'subject'       => $subject,
			'body'          => $body,
			'sender_email'  => $settings['sender_email'],
			'reply_to_email' => $settings['reply_to_email'],
		);
		$recipient = array(
			'user_id'      => 0,
			'email'        => 'preview@example.com',
			'is_test'      => 1,
			'context'      => wp_json_encode(
				array(
					'pic_name'        => 'Ahmad bin Abdullah',
					'company_name'    => 'Syarikat Contoh Sdn Bhd',
					'reference'       => 'MMS-0001',
					'membership_type' => 'Corporate Member',
					'expiry_date'     => '31 December 2027',
				)
			),
		);
		$message = MMS_Bulk_Email::build_message( $campaign, $recipient );

		if ( is_wp_error( $message ) ) {
			wp_send_json_error( array( 'message' => $message->get_error_message() ), 400 );
		}

		wp_send_json_success( $message );
	}

	public static function ajax_test() {
		self::authorize_ajax();

		$settings = self::requested_delivery_settings();

		if ( is_wp_error( $settings ) ) {
			wp_send_json_error( array( 'message' => $settings->get_error_message() ), 400 );
		}

		$result = MMS_Bulk_Email::test_send(
			isset( $_POST['subject'] ) ? wp_unslash( $_POST['subject'] ) : '',
			isset( $_POST['body'] ) ? wp_unslash( $_POST['body'] ) : '',
			isset( $_POST['recipient'] ) ? wp_unslash( $_POST['recipient'] ) : '',
			$settings['sender_email'],
			$settings['reply_to_email']
		);

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		wp_send_json_success( array( 'message' => __( 'Test email accepted by the mail server.', 'mms-membership' ) ) );
	}

	private static function render_compose( $draft ) {
		$settings = MMS_Bulk_Email::settings();
		$audience = array(
			'mode'          => 'active',
			'statuses'      => array( 'expired', 'rejected', 'submitted', 'under_review', 'need_info', 'approved_unpaid' ),
			'user_ids'      => array(),
			'search'        => '',
			'manual_emails' => array(),
		);

		if ( $draft ) {
			$audience = MMS_Bulk_Email::sanitize_audience( self::decode_audience( $draft['audience'] ) );
		}

		$subject  = $draft ? $draft['subject'] : '';
		$body     = $draft ? $draft['body'] : '<p>Dear {pic_name},</p><p></p><p>Regards,<br>MACM</p>';
		$sender   = $draft && ! empty( $draft['sender_email'] ) ? $draft['sender_email'] : $settings['sender_email'];
		$reply_to = $draft && ! empty( $draft['reply_to_email'] ) ? $draft['reply_to_email'] : $settings['reply_to_email'];
		$key      = $draft ? $draft['campaign_key'] : bin2hex( random_bytes( 32 ) );
		$statuses = MMS_Status::all();
		unset( $statuses[ MMS_Status::ACTIVE ] );
		$steps = array(
			1 => array( __( 'Set recipients', 'mms-membership' ), __( 'Choose your audience', 'mms-membership' ) ),
			2 => array( __( 'Compose message', 'mms-membership' ), __( 'Write and personalise', 'mms-membership' ) ),
			3 => array( __( 'Settings', 'mms-membership' ), __( 'Sender and delivery', 'mms-membership' ) ),
			4 => array( __( 'Preview & send', 'mms-membership' ), __( 'Review, save or queue', 'mms-membership' ) ),
		);
		?>
		<form class="mms-form-card mms-bulk-compose mms-bulk-wizard" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-mms-wizard data-mms-current-step="1">
			<?php wp_nonce_field( self::NONCE_COMPOSE ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_COMPOSE ); ?>" />
			<input type="hidden" name="campaign_id" value="<?php echo esc_attr( $draft ? (int) $draft['id'] : 0 ); ?>" />
			<input type="hidden" name="campaign_key" value="<?php echo esc_attr( $key ); ?>" />

			<div class="mms-bulk-wizard-top">
				<div>
					<p class="mms-bulk-kicker"><?php esc_html_e( 'Campaign workflow', 'mms-membership' ); ?></p>
					<h2><?php echo $draft ? esc_html( sprintf( __( 'Edit draft #%d', 'mms-membership' ), (int) $draft['id'] ) ) : esc_html__( 'Create a new campaign', 'mms-membership' ); ?></h2>
				</div>
				<span class="mms-bulk-autosave-note"><span class="dashicons dashicons-lock" aria-hidden="true"></span><?php esc_html_e( 'Nothing is sent until you queue it', 'mms-membership' ); ?></span>
			</div>

			<ol class="mms-bulk-steps" aria-label="<?php esc_attr_e( 'Campaign steps', 'mms-membership' ); ?>">
				<?php foreach ( $steps as $number => $step ) : ?>
					<li class="<?php echo 1 === $number ? 'is-active' : ''; ?>">
						<button type="button" data-mms-step="<?php echo esc_attr( $number ); ?>" <?php disabled( 1 !== $number ); ?> <?php echo 1 === $number ? 'aria-current="step"' : ''; ?>>
							<span class="mms-bulk-step-number"><?php echo esc_html( sprintf( '%02d', $number ) ); ?></span>
							<span class="mms-bulk-step-copy"><strong><?php echo esc_html( $step[0] ); ?></strong><small><?php echo esc_html( $step[1] ); ?></small></span>
						</button>
					</li>
				<?php endforeach; ?>
			</ol>

			<div class="mms-bulk-wizard-message" data-mms-wizard-message aria-live="polite" hidden></div>

			<section class="mms-bulk-panel" data-mms-step-panel="1">
				<div class="mms-bulk-panel-head">
					<div>
						<p class="mms-bulk-kicker"><?php esc_html_e( 'Step 1 of 4', 'mms-membership' ); ?></p>
						<h3><?php esc_html_e( 'Who should receive this email?', 'mms-membership' ); ?></h3>
						<p><?php esc_html_e( 'Start with a shortcut, choose individual members, or add external email addresses.', 'mms-membership' ); ?></p>
					</div>
				</div>

				<div class="mms-bulk-recipient-layout">
					<div class="mms-bulk-audience-controls">
						<fieldset class="mms-bulk-fieldset">
							<legend><?php esc_html_e( 'Audience shortcut', 'mms-membership' ); ?></legend>
							<div class="mms-audience-options">
								<?php
								$modes = array(
									'all'        => array( __( 'All members', 'mms-membership' ), 'groups' ),
									'active'     => array( __( 'Active members', 'mms-membership' ), 'star-filled' ),
									'non_active' => array( __( 'Non-active members', 'mms-membership' ), 'clock' ),
									'selected'   => array( __( 'Select members', 'mms-membership' ), 'admin-users' ),
								);
								foreach ( $modes as $value => $mode ) :
									?>
									<label class="mms-audience-option">
										<input type="radio" name="audience[mode]" value="<?php echo esc_attr( $value ); ?>" <?php checked( $audience['mode'], $value ); ?> />
										<span class="mms-audience-icon dashicons dashicons-<?php echo esc_attr( $mode[1] ); ?>" aria-hidden="true"></span>
										<span><?php echo esc_html( $mode[0] ); ?></span>
										<span class="mms-audience-check dashicons dashicons-yes" aria-hidden="true"></span>
									</label>
								<?php endforeach; ?>
							</div>
						</fieldset>

						<div class="mms-bulk-statuses" data-audience-panel="non_active"<?php echo 'non_active' !== $audience['mode'] ? ' hidden' : ''; ?>>
							<strong><?php esc_html_e( 'Include non-active statuses', 'mms-membership' ); ?></strong>
							<div class="mms-check-grid">
								<?php foreach ( $statuses as $status => $label ) : ?>
									<label><input type="checkbox" name="audience[statuses][]" value="<?php echo esc_attr( $status ); ?>" <?php checked( in_array( $status, $audience['statuses'], true ) ); ?> /> <?php echo esc_html( $label ); ?></label>
								<?php endforeach; ?>
							</div>
						</div>

						<div class="mms-bulk-selected" data-audience-panel="selected"<?php echo 'selected' !== $audience['mode'] ? ' hidden' : ''; ?>>
							<label for="mms-bulk-member-search"><?php esc_html_e( 'Find member accounts', 'mms-membership' ); ?></label>
							<div class="mms-bulk-search-row">
								<input type="search" id="mms-bulk-member-search" class="regular-text" placeholder="<?php esc_attr_e( 'Name, company, email or reference', 'mms-membership' ); ?>" />
								<button type="button" class="mms-btn mms-btn-outline" data-mms-select-matches><?php esc_html_e( 'Select shown', 'mms-membership' ); ?></button>
							</div>
							<div class="mms-bulk-member-results" data-mms-member-results>
								<p class="mms-muted"><?php esc_html_e( 'Search to choose individual member accounts.', 'mms-membership' ); ?></p>
							</div>
							<input type="hidden" name="audience[user_ids]" value="<?php echo esc_attr( implode( ',', $audience['user_ids'] ) ); ?>" data-mms-selected-ids />
						</div>

						<div class="mms-bulk-manual">
							<div class="mms-bulk-mini-head">
								<span class="dashicons dashicons-email-alt" aria-hidden="true"></span>
								<div><strong><?php esc_html_e( 'Add email manually', 'mms-membership' ); ?></strong><p><?php esc_html_e( 'Paste one address or separate multiple addresses with commas.', 'mms-membership' ); ?></p></div>
							</div>
							<div class="mms-bulk-manual-entry">
								<input type="email" id="mms-bulk-manual-email" class="regular-text" placeholder="name@example.com" autocomplete="off" />
								<button type="button" class="mms-btn mms-btn-outline" data-mms-add-manual><?php esc_html_e( 'Add address', 'mms-membership' ); ?></button>
							</div>
							<div class="mms-bulk-manual-chips" data-mms-manual-chips>
								<?php foreach ( $audience['manual_emails'] as $manual_email ) : ?>
									<span class="mms-bulk-manual-chip"><span><?php echo esc_html( $manual_email ); ?></span><button type="button" data-mms-remove-manual="<?php echo esc_attr( $manual_email ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Remove %s', 'mms-membership' ), $manual_email ) ); ?>">&times;</button></span>
								<?php endforeach; ?>
							</div>
							<input type="hidden" name="audience[manual_emails]" value="<?php echo esc_attr( wp_json_encode( $audience['manual_emails'] ) ); ?>" data-mms-manual-emails />
						</div>
					</div>

					<aside class="mms-bulk-recipient-preview">
						<div class="mms-bulk-recipient-head">
							<div><h4><?php esc_html_e( 'Recipients ready to send', 'mms-membership' ); ?></h4><p><?php esc_html_e( 'Every unique, eligible email address is listed below.', 'mms-membership' ); ?></p></div>
							<span class="mms-bulk-count-badge" data-mms-audience-count>—</span>
						</div>
						<div class="mms-bulk-audience-summary">
							<strong data-mms-audience-label><?php esc_html_e( 'Calculating eligible recipients…', 'mms-membership' ); ?></strong>
							<span class="mms-muted" data-mms-audience-excluded></span>
						</div>
						<label class="mms-bulk-recipient-filter" for="mms-bulk-recipient-filter"><span class="dashicons dashicons-search" aria-hidden="true"></span><input type="search" id="mms-bulk-recipient-filter" placeholder="<?php esc_attr_e( 'Filter this recipient list', 'mms-membership' ); ?>" /></label>
						<div class="mms-bulk-recipient-list" data-mms-recipient-list aria-live="polite">
							<div class="mms-bulk-recipient-loading"><span class="dashicons dashicons-update spin" aria-hidden="true"></span><?php esc_html_e( 'Building recipient list…', 'mms-membership' ); ?></div>
						</div>
						<p class="mms-bulk-list-note" data-mms-list-note></p>
					</aside>
				</div>

				<div class="mms-bulk-panel-actions is-end">
					<button type="button" class="mms-btn mms-btn-primary" data-mms-next="2"><?php esc_html_e( 'Continue to message', 'mms-membership' ); ?><span class="dashicons dashicons-arrow-right-alt" aria-hidden="true"></span></button>
				</div>
			</section>

			<section class="mms-bulk-panel" data-mms-step-panel="2" hidden>
				<div class="mms-bulk-panel-head">
					<div>
						<p class="mms-bulk-kicker"><?php esc_html_e( 'Step 2 of 4', 'mms-membership' ); ?></p>
						<h3><?php esc_html_e( 'Craft your message', 'mms-membership' ); ?></h3>
						<p><?php esc_html_e( 'Use the full editor to add formatting, links, tables and Media Library images.', 'mms-membership' ); ?></p>
					</div>
				</div>
				<div class="mms-bulk-message-card">
					<p class="mms-bulk-field-label"><label for="mms-bulk-subject"><?php esc_html_e( 'Email subject', 'mms-membership' ); ?></label></p>
					<input type="text" id="mms-bulk-subject" name="subject" class="large-text" maxlength="255" required value="<?php echo esc_attr( $subject ); ?>" placeholder="<?php esc_attr_e( 'Write a clear subject line', 'mms-membership' ); ?>" />
					<div class="mms-placeholder-bar">
						<span><?php esc_html_e( 'Personalise with', 'mms-membership' ); ?></span>
						<?php foreach ( array( 'pic_name', 'company_name', 'reference', 'membership_type', 'expiry_date', 'portal_url' ) as $placeholder ) : ?>
							<button type="button" class="mms-btn mms-btn-ghost" data-mms-placeholder="<?php echo esc_attr( '{' . $placeholder . '}' ); ?>"><?php echo esc_html( '{' . $placeholder . '}' ); ?></button>
						<?php endforeach; ?>
					</div>
					<?php
					wp_editor(
						$body,
						'mmsbulkbody',
						array(
							'textarea_name' => 'body',
							'editor_class'  => 'mms-bulk-editor',
							'editor_height' => 360,
							'media_buttons' => true,
							'quicktags'     => true,
							'tinymce'       => array(
								'plugins'  => 'lists,link,image,table,textcolor,colorpicker,fullscreen,paste,wordpress,media',
								'toolbar1' => 'undo redo | formatselect fontsizeselect | bold italic underline | forecolor backcolor | alignleft aligncenter alignright | bullist numlist | link unlink | image table | removeformat fullscreen',
							),
						)
					);
					?>
				</div>
				<div class="mms-bulk-editor-note"><span class="dashicons dashicons-lightbulb" aria-hidden="true"></span><p><?php esc_html_e( 'Placeholders are replaced separately for each recipient. Manual addresses use a generic member greeting.', 'mms-membership' ); ?></p></div>
				<div class="mms-bulk-panel-actions">
					<button type="button" class="mms-btn mms-btn-outline" data-mms-prev="1"><span class="dashicons dashicons-arrow-left-alt" aria-hidden="true"></span><?php esc_html_e( 'Back', 'mms-membership' ); ?></button>
					<button type="button" class="mms-btn mms-btn-primary" data-mms-next="3"><?php esc_html_e( 'Continue to settings', 'mms-membership' ); ?><span class="dashicons dashicons-arrow-right-alt" aria-hidden="true"></span></button>
				</div>
			</section>

			<section class="mms-bulk-panel" data-mms-step-panel="3" hidden>
				<div class="mms-bulk-panel-head">
					<div>
						<p class="mms-bulk-kicker"><?php esc_html_e( 'Step 3 of 4', 'mms-membership' ); ?></p>
						<h3><?php esc_html_e( 'Delivery settings', 'mms-membership' ); ?></h3>
						<p><?php esc_html_e( 'These addresses are stored with this campaign and used for every queued email.', 'mms-membership' ); ?></p>
					</div>
				</div>
				<div class="mms-bulk-settings-grid">
					<div class="mms-bulk-setting-field">
						<label for="mms-bulk-sender"><?php esc_html_e( 'From email', 'mms-membership' ); ?></label>
						<input type="email" id="mms-bulk-sender" name="sender_email" required value="<?php echo esc_attr( $sender ); ?>" />
						<p><?php esc_html_e( 'Displayed as MACM in the recipient inbox.', 'mms-membership' ); ?></p>
					</div>
					<div class="mms-bulk-setting-field">
						<label for="mms-bulk-reply-to"><?php esc_html_e( 'Reply-To email', 'mms-membership' ); ?></label>
						<input type="email" id="mms-bulk-reply-to" name="reply_to_email" required value="<?php echo esc_attr( $reply_to ); ?>" />
						<p><?php esc_html_e( 'Member replies are directed to this address.', 'mms-membership' ); ?></p>
					</div>
				</div>
				<div class="mms-bulk-delivery-facts">
					<div><span class="dashicons dashicons-cloud" aria-hidden="true"></span><strong><?php esc_html_e( 'FluentSMTP', 'mms-membership' ); ?></strong><p><?php esc_html_e( 'API credentials stay in FluentSMTP.', 'mms-membership' ); ?></p></div>
					<div><span class="dashicons dashicons-clock" aria-hidden="true"></span><strong><?php esc_html_e( '5 per minute', 'mms-membership' ); ?></strong><p><?php esc_html_e( 'Paced delivery through WP-Cron.', 'mms-membership' ); ?></p></div>
					<div><span class="dashicons dashicons-update" aria-hidden="true"></span><strong><?php esc_html_e( 'Automatic retry', 'mms-membership' ); ?></strong><p><?php esc_html_e( 'Up to five attempts with backoff.', 'mms-membership' ); ?></p></div>
				</div>
				<div class="mms-bulk-panel-actions">
					<button type="button" class="mms-btn mms-btn-outline" data-mms-prev="2"><span class="dashicons dashicons-arrow-left-alt" aria-hidden="true"></span><?php esc_html_e( 'Back', 'mms-membership' ); ?></button>
					<button type="button" class="mms-btn mms-btn-primary" data-mms-next="4"><?php esc_html_e( 'Review campaign', 'mms-membership' ); ?><span class="dashicons dashicons-arrow-right-alt" aria-hidden="true"></span></button>
				</div>
			</section>

			<section class="mms-bulk-panel" data-mms-step-panel="4" hidden>
				<div class="mms-bulk-panel-head">
					<div>
						<p class="mms-bulk-kicker"><?php esc_html_e( 'Step 4 of 4', 'mms-membership' ); ?></p>
						<h3><?php esc_html_e( 'Review before delivery', 'mms-membership' ); ?></h3>
						<p><?php esc_html_e( 'Preview the final email, send a test, save a draft or add the campaign to the queue.', 'mms-membership' ); ?></p>
					</div>
				</div>
				<div class="mms-bulk-review-layout">
					<div class="mms-bulk-review-card">
						<h4><?php esc_html_e( 'Campaign summary', 'mms-membership' ); ?></h4>
						<dl class="mms-kv">
							<dt><?php esc_html_e( 'Recipients', 'mms-membership' ); ?></dt><dd data-mms-review-recipients>—</dd>
							<dt><?php esc_html_e( 'Subject', 'mms-membership' ); ?></dt><dd data-mms-review-subject>—</dd>
							<dt><?php esc_html_e( 'From', 'mms-membership' ); ?></dt><dd data-mms-review-sender><?php echo esc_html( $sender ); ?></dd>
							<dt><?php esc_html_e( 'Reply-To', 'mms-membership' ); ?></dt><dd data-mms-review-reply-to><?php echo esc_html( $reply_to ); ?></dd>
						</dl>
						<button type="button" class="mms-btn mms-btn-outline" data-mms-preview><span class="dashicons dashicons-visibility" aria-hidden="true"></span><?php esc_html_e( 'Preview email', 'mms-membership' ); ?></button>
						<p class="mms-muted"><?php esc_html_e( 'Preview uses sample member data and does not send email.', 'mms-membership' ); ?></p>
					</div>
					<div class="mms-bulk-test-card">
						<h4><?php esc_html_e( 'Send a test first', 'mms-membership' ); ?></h4>
						<p><?php esc_html_e( 'The test uses the same subject, message and delivery settings with a visible test banner.', 'mms-membership' ); ?></p>
						<label for="mms-bulk-test-email"><?php esc_html_e( 'Test recipient', 'mms-membership' ); ?></label>
						<input type="email" id="mms-bulk-test-email" class="regular-text" placeholder="name@example.com" />
						<button type="button" class="mms-btn mms-btn-ghost" data-mms-test-send><span class="dashicons dashicons-email" aria-hidden="true"></span><?php esc_html_e( 'Send test email', 'mms-membership' ); ?></button>
					</div>
				</div>
				<div class="mms-bulk-final-note"><span class="dashicons dashicons-shield" aria-hidden="true"></span><p><?php esc_html_e( 'Only one campaign can be queued or sending at a time. “Sent” means the mail server accepted the message, not confirmed inbox delivery.', 'mms-membership' ); ?></p></div>
				<div class="mms-bulk-action-message" data-mms-action-message aria-live="polite"></div>
				<div class="mms-bulk-panel-actions is-final">
					<button type="button" class="mms-btn mms-btn-outline" data-mms-prev="3"><span class="dashicons dashicons-arrow-left-alt" aria-hidden="true"></span><?php esc_html_e( 'Back', 'mms-membership' ); ?></button>
					<div class="mms-bulk-final-buttons">
						<button type="submit" class="mms-btn mms-btn-outline" name="intent" value="draft"><?php esc_html_e( 'Save draft', 'mms-membership' ); ?></button>
						<button type="submit" class="mms-btn mms-btn-primary" name="intent" value="queue" data-mms-queue-campaign><?php esc_html_e( 'Queue campaign', 'mms-membership' ); ?><span class="dashicons dashicons-arrow-right-alt" aria-hidden="true"></span></button>
					</div>
				</div>
			</section>
		</form>

		<div class="mms-bulk-modal" data-mms-preview-modal hidden>
			<div class="mms-bulk-modal-card">
				<div class="mms-bulk-modal-head">
					<strong><?php esc_html_e( 'Email preview', 'mms-membership' ); ?></strong>
					<button type="button" class="mms-btn mms-btn-ghost" data-mms-close-preview><?php esc_html_e( 'Close', 'mms-membership' ); ?></button>
				</div>
				<iframe title="<?php esc_attr_e( 'Bulk email preview', 'mms-membership' ); ?>" data-mms-preview-frame sandbox=""></iframe>
			</div>
		</div>
		<?php
	}

	private static function render_drafts() {
		$filters = array( 'status' => 'draft', 'search' => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '', 'paged' => isset( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 1 );
		$result  = MMS_Bulk_Email::list_campaigns( $filters );
		?>
		<div class="mms-table-card">
			<table class="widefat striped mms-table">
				<thead><tr><th><?php esc_html_e( 'Draft', 'mms-membership' ); ?></th><th><?php esc_html_e( 'Subject', 'mms-membership' ); ?></th><th><?php esc_html_e( 'Updated', 'mms-membership' ); ?></th><th><?php esc_html_e( 'Actions', 'mms-membership' ); ?></th></tr></thead>
				<tbody>
					<?php if ( empty( $result['rows'] ) ) : ?>
						<tr><td colspan="4" class="mms-table-empty"><?php esc_html_e( 'No drafts yet.', 'mms-membership' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $result['rows'] as $draft ) : ?>
							<tr>
								<td class="mms-mono">#<?php echo esc_html( (int) $draft['id'] ); ?></td>
								<td><?php echo esc_html( $draft['subject'] ); ?></td>
								<td><?php echo esc_html( self::format_date( $draft['updated_at'] ) ); ?></td>
								<td><a class="mms-btn mms-btn-outline" href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE, 'view' => 'compose', 'draft' => (int) $draft['id'] ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Edit draft', 'mms-membership' ); ?></a></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	private static function render_history() {
		$filters = array(
			'status' => isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '',
			'search' => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
			'paged'  => isset( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 1,
		);
		$result = MMS_Bulk_Email::list_campaigns( $filters );
		$tests  = MMS_Bulk_Email::test_history();
		?>
		<div class="mms-toolbar">
			<form method="get" class="mms-filters">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>" />
				<input type="hidden" name="view" value="history" />
				<select name="status">
					<option value=""><?php esc_html_e( 'All statuses', 'mms-membership' ); ?></option>
					<?php foreach ( array( 'draft', 'queued', 'sending', 'completed', 'partial', 'failed', 'cancelled' ) as $status ) : ?>
						<option value="<?php echo esc_attr( $status ); ?>" <?php selected( $filters['status'], $status ); ?>><?php echo esc_html( MMS_Bulk_Email_Queue::status_label( $status ) ); ?></option>
					<?php endforeach; ?>
				</select>
				<input type="search" name="s" value="<?php echo esc_attr( $filters['search'] ); ?>" placeholder="<?php esc_attr_e( 'Search subject', 'mms-membership' ); ?>" />
				<?php submit_button( __( 'Filter', 'mms-membership' ), 'secondary', '', false ); ?>
			</form>
		</div>

		<div class="mms-table-card">
			<table class="widefat striped mms-table">
				<thead><tr><th><?php esc_html_e( 'Campaign', 'mms-membership' ); ?></th><th><?php esc_html_e( 'Subject', 'mms-membership' ); ?></th><th><?php esc_html_e( 'Status', 'mms-membership' ); ?></th><th><?php esc_html_e( 'Recipients', 'mms-membership' ); ?></th><th><?php esc_html_e( 'Queued', 'mms-membership' ); ?></th></tr></thead>
				<tbody>
					<?php if ( empty( $result['rows'] ) ) : ?>
						<tr><td colspan="5" class="mms-table-empty"><?php esc_html_e( 'No campaigns match these filters.', 'mms-membership' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $result['rows'] as $campaign ) : ?>
							<tr>
								<td class="mms-mono">#<?php echo esc_html( (int) $campaign['id'] ); ?></td>
								<td><a href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE, 'view' => 'history', 'campaign' => (int) $campaign['id'] ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html( $campaign['subject'] ); ?></a></td>
								<td><span class="mms-pill <?php echo esc_attr( self::tone( $campaign['status'] ) ); ?>"><?php echo esc_html( MMS_Bulk_Email_Queue::status_label( $campaign['status'] ) ); ?></span></td>
								<td><?php echo esc_html( number_format_i18n( (int) $campaign['total_recipients'] ) ); ?></td>
								<td><?php echo esc_html( self::format_date( $campaign['queued_at'] ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>

		<div class="mms-table-card mms-bulk-test-history">
			<h2><?php esc_html_e( 'Test email history', 'mms-membership' ); ?></h2>
			<table class="widefat striped mms-table">
				<thead><tr><th><?php esc_html_e( 'Recipient', 'mms-membership' ); ?></th><th><?php esc_html_e( 'Subject', 'mms-membership' ); ?></th><th><?php esc_html_e( 'Status', 'mms-membership' ); ?></th><th><?php esc_html_e( 'Sent', 'mms-membership' ); ?></th></tr></thead>
				<tbody>
					<?php if ( empty( $tests ) ) : ?>
						<tr><td colspan="4" class="mms-table-empty"><?php esc_html_e( 'No test emails have been sent.', 'mms-membership' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $tests as $test ) : ?>
							<?php $context = json_decode( (string) $test['context'], true ); ?>
							<tr>
								<td><?php echo esc_html( $test['email'] ); ?></td>
								<td><?php echo esc_html( isset( $context['test_subject'] ) ? $context['test_subject'] : __( 'Test email', 'mms-membership' ) ); ?></td>
								<td><span class="mms-pill <?php echo esc_attr( self::tone( $test['status'] ) ); ?>"><?php echo esc_html( MMS_Bulk_Email_Queue::recipient_status_label( $test['status'] ) ); ?></span></td>
								<td><?php echo esc_html( self::format_date( $test['sent_at'] ? $test['sent_at'] : $test['created_at'] ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	private static function render_campaign( $campaign ) {
		$campaign_id = (int) $campaign['id'];
		$counts      = MMS_Bulk_Email_Queue::recipient_counts( $campaign_id );
		$filters     = array(
			'status' => isset( $_GET['recipient_status'] ) ? sanitize_key( wp_unslash( $_GET['recipient_status'] ) ) : '',
			'search' => isset( $_GET['recipient_search'] ) ? sanitize_text_field( wp_unslash( $_GET['recipient_search'] ) ) : '',
			'paged'  => isset( $_GET['recipient_page'] ) ? absint( wp_unslash( $_GET['recipient_page'] ) ) : 1,
		);
		$result      = 'draft' === $campaign['status'] ? array( 'rows' => array(), 'total' => 0, 'pages' => 1 ) : MMS_Bulk_Email::campaign_recipients( $campaign_id, $filters );
		$audience    = self::decode_audience( $campaign['audience'] );
		?>
		<p><a href="<?php echo esc_url( self::url( 'history' ) ); ?>">&larr; <?php esc_html_e( 'Back to campaign history', 'mms-membership' ); ?></a></p>
		<div class="mms-detail-grid">
			<div class="mms-card">
				<h2><?php echo esc_html( $campaign['subject'] ); ?></h2>
				<table class="mms-kv">
					<tbody>
						<tr><th><?php esc_html_e( 'Status', 'mms-membership' ); ?></th><td><span class="mms-pill <?php echo esc_attr( self::tone( $campaign['status'] ) ); ?>"><?php echo esc_html( MMS_Bulk_Email_Queue::status_label( $campaign['status'] ) ); ?></span></td></tr>
						<tr><th><?php esc_html_e( 'Audience', 'mms-membership' ); ?></th><td><?php echo esc_html( self::audience_label( $audience ) ); ?></td></tr>
						<tr><th><?php esc_html_e( 'From', 'mms-membership' ); ?></th><td><?php echo esc_html( $campaign['sender_email'] ); ?></td></tr>
						<tr><th><?php esc_html_e( 'Reply-To', 'mms-membership' ); ?></th><td><?php echo esc_html( $campaign['reply_to_email'] ); ?></td></tr>
						<tr><th><?php esc_html_e( 'Queued', 'mms-membership' ); ?></th><td><?php echo esc_html( self::format_date( $campaign['queued_at'] ) ); ?></td></tr>
					</tbody>
				</table>
			</div>
			<div class="mms-card">
				<h2><?php esc_html_e( 'Delivery summary', 'mms-membership' ); ?></h2>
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
				<div class="mms-row-actions">
					<?php if ( in_array( $campaign['status'], array( 'queued', 'sending' ), true ) ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-mms-confirm="<?php esc_attr_e( 'Cancel all recipients that have not been sent?', 'mms-membership' ); ?>">
							<?php wp_nonce_field( self::NONCE_CANCEL ); ?>
							<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_CANCEL ); ?>" />
							<input type="hidden" name="campaign_id" value="<?php echo esc_attr( $campaign_id ); ?>" />
							<button type="submit" class="mms-btn mms-btn-ghost"><?php esc_html_e( 'Cancel unsent recipients', 'mms-membership' ); ?></button>
						</form>
					<?php endif; ?>
					<?php if ( in_array( $campaign['status'], array( 'partial', 'failed' ), true ) && $counts['dead'] > 0 ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php wp_nonce_field( self::NONCE_RETRY ); ?>
							<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_RETRY ); ?>" />
							<input type="hidden" name="campaign_id" value="<?php echo esc_attr( $campaign_id ); ?>" />
							<button type="submit" class="mms-btn mms-btn-outline"><?php esc_html_e( 'Retry failed recipients', 'mms-membership' ); ?></button>
						</form>
					<?php endif; ?>
				</div>
			</div>
		</div>

		<?php if ( 'draft' !== $campaign['status'] ) : ?>
			<div class="mms-toolbar">
				<form method="get" class="mms-filters">
					<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>" />
					<input type="hidden" name="view" value="history" />
					<input type="hidden" name="campaign" value="<?php echo esc_attr( $campaign_id ); ?>" />
					<select name="recipient_status">
						<option value=""><?php esc_html_e( 'All recipient statuses', 'mms-membership' ); ?></option>
						<?php foreach ( array( 'queued', 'processing', 'retry_wait', 'sent', 'dead', 'cancelled' ) as $status ) : ?>
							<option value="<?php echo esc_attr( $status ); ?>" <?php selected( $filters['status'], $status ); ?>><?php echo esc_html( MMS_Bulk_Email_Queue::recipient_status_label( $status ) ); ?></option>
						<?php endforeach; ?>
					</select>
					<input type="search" name="recipient_search" value="<?php echo esc_attr( $filters['search'] ); ?>" placeholder="<?php esc_attr_e( 'Search recipient', 'mms-membership' ); ?>" />
					<?php submit_button( __( 'Filter', 'mms-membership' ), 'secondary', '', false ); ?>
				</form>
			</div>
			<div class="mms-table-card">
				<table class="widefat striped mms-table">
					<thead><tr><th><?php esc_html_e( 'Recipient', 'mms-membership' ); ?></th><th><?php esc_html_e( 'Company', 'mms-membership' ); ?></th><th><?php esc_html_e( 'Status', 'mms-membership' ); ?></th><th><?php esc_html_e( 'Attempts', 'mms-membership' ); ?></th><th><?php esc_html_e( 'Sent / error', 'mms-membership' ); ?></th></tr></thead>
					<tbody>
						<?php if ( empty( $result['rows'] ) ) : ?>
							<tr><td colspan="5" class="mms-table-empty"><?php esc_html_e( 'No recipients match these filters.', 'mms-membership' ); ?></td></tr>
						<?php else : ?>
							<?php foreach ( $result['rows'] as $recipient ) : ?>
								<tr>
									<td><?php echo esc_html( $recipient['name'] ); ?><br /><span class="mms-muted mms-mono"><?php echo esc_html( $recipient['email'] ); ?></span></td>
									<td><?php echo esc_html( $recipient['company_name'] ); ?><br /><span class="mms-muted mms-mono"><?php echo esc_html( $recipient['reference'] ); ?></span></td>
									<td><span class="mms-pill <?php echo esc_attr( self::tone( $recipient['status'] ) ); ?>"><?php echo esc_html( MMS_Bulk_Email_Queue::recipient_status_label( $recipient['status'] ) ); ?></span></td>
									<td><?php echo esc_html( (int) $recipient['attempts'] . ' / ' . (int) $recipient['max_attempts'] ); ?></td>
									<td><?php echo esc_html( self::format_date( $recipient['sent_at'] ? $recipient['sent_at'] : $recipient['available_at'] ) ); ?><?php if ( ! empty( $recipient['last_error_message'] ) ) : ?><br /><span class="mms-muted"><?php echo esc_html( $recipient['last_error_message'] ); ?></span><?php endif; ?></td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
		<?php
	}

	private static function render_notice( $message ) {
		$messages = array(
			'draft_saved'    => __( 'Draft saved.', 'mms-membership' ),
			'queued'         => __( 'Campaign queued. Delivery will continue through WP-Cron.', 'mms-membership' ),
			'settings_saved' => __( 'Sender settings saved.', 'mms-membership' ),
			'cancelled'      => __( 'Unsent recipients were cancelled.', 'mms-membership' ),
			'retry_queued'   => __( 'Failed recipients were queued again.', 'mms-membership' ),
			'error'          => __( 'The draft could not be saved. Check the subject and message.', 'mms-membership' ),
			'queue_error'    => __( 'The campaign could not be queued. Check the audience and whether another campaign is active.', 'mms-membership' ),
			'settings_error' => __( 'Enter valid sender and reply-to email addresses.', 'mms-membership' ),
			'cancel_invalid' => __( 'This campaign can no longer be cancelled.', 'mms-membership' ),
			'retry_invalid'  => __( 'There are no failed recipients eligible for retry.', 'mms-membership' ),
		);

		if ( ! isset( $messages[ $message ] ) ) {
			return;
		}
		$is_error = in_array( $message, array( 'error', 'queue_error', 'settings_error', 'cancel_invalid', 'retry_invalid' ), true );
		?>
		<div class="notice <?php echo $is_error ? 'notice-error' : 'notice-success'; ?> is-dismissible"><p><?php echo esc_html( $messages[ $message ] ); ?></p></div>
		<?php
	}

	private static function requested_delivery_settings() {
		$defaults = MMS_Bulk_Email::settings();
		$sender   = isset( $_POST['sender_email'] ) && '' !== trim( (string) wp_unslash( $_POST['sender_email'] ) ) ? sanitize_email( wp_unslash( $_POST['sender_email'] ) ) : $defaults['sender_email'];
		$reply_to = isset( $_POST['reply_to_email'] ) && '' !== trim( (string) wp_unslash( $_POST['reply_to_email'] ) ) ? sanitize_email( wp_unslash( $_POST['reply_to_email'] ) ) : $defaults['reply_to_email'];

		if ( ! is_email( $sender ) || ! is_email( $reply_to ) ) {
			return new WP_Error( 'mms_bulk_invalid_sender', __( 'Enter a valid sender and reply-to email address.', 'mms-membership' ) );
		}

		return array(
			'sender_email'  => $sender,
			'reply_to_email' => $reply_to,
		);
	}

	private static function authorize( $nonce ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage bulk email.', 'mms-membership' ), 403 );
		}
		check_admin_referer( $nonce );
	}

	private static function authorize_ajax() {
		if ( ! current_user_can( self::CAPABILITY ) || ! check_ajax_referer( self::AJAX_NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session has expired. Refresh the page and try again.', 'mms-membership' ) ), 403 );
		}
	}

	private static function redirect( $view, $message, $args = array() ) {
		$args = array_merge(
			array( 'page' => self::PAGE, 'view' => $view, 'mms_msg' => $message ),
			$args
		);
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function url( $view ) {
		return add_query_arg( array( 'page' => self::PAGE, 'view' => $view ), admin_url( 'admin.php' ) );
	}

	private static function decode_audience( $value ) {
		$audience = json_decode( (string) $value, true );
		return is_array( $audience ) ? $audience : array();
	}

	private static function tone( $status ) {
		if ( in_array( $status, array( 'completed', 'sent' ), true ) ) {
			return 'is-active';
		}
		if ( in_array( $status, array( 'failed', 'dead', 'partial' ), true ) ) {
			return 'is-rejected';
		}
		if ( in_array( $status, array( 'cancelled' ), true ) ) {
			return 'is-expired';
		}
		return 'is-under_review';
	}

	private static function format_date( $date ) {
		return $date ? get_date_from_gmt( $date, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) : '—';
	}

	private static function audience_label( $audience ) {
		$mode = isset( $audience['mode'] ) ? $audience['mode'] : 'active';
		$labels = array(
			'all'        => __( 'All members', 'mms-membership' ),
			'active'     => __( 'Active members', 'mms-membership' ),
			'non_active' => __( 'Non-active members', 'mms-membership' ),
			'selected'   => __( 'Selected members', 'mms-membership' ),
		);
		$label = isset( $labels[ $mode ] ) ? $labels[ $mode ] : $mode;

		if ( 'selected' === $mode && ! empty( $audience['user_ids'] ) ) {
			$label .= ' (' . count( $audience['user_ids'] ) . ')';
		}
		if ( ! empty( $audience['manual_emails'] ) ) {
			$label .= ' + ' . sprintf( _n( '%d manual address', '%d manual addresses', count( $audience['manual_emails'] ), 'mms-membership' ), count( $audience['manual_emails'] ) );
		}

		return $label;
	}
}
