<?php
/**
 * Pemasangan plugin: jadual DB, role, capability dan option default.
 *
 * @package MMS_Membership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MMS_Install
 */
class MMS_Install {

	const DB_VERSION_OPTION = 'mms_db_version';
	const UPGRADE_LOCK       = 'mms_upgrade_lock';

	/**
	 * Jalankan semasa pengaktifan plugin.
	 *
	 * @return void
	 */
	public static function activate() {
		self::install_tables();
		self::normalize_draft_references();
		self::install_roles();
		self::install_default_options();
		self::migrate_default_labels();
		self::migrate_certificate_settings();

		if ( class_exists( 'MMS_Renewals' ) ) {
			MMS_Renewals::schedule();
		}

		if ( class_exists( 'MMS_Password_Reset_Queue' ) ) {
			MMS_Password_Reset_Queue::schedule();
		}

		if ( class_exists( 'MMS_Bulk_Email_Queue' ) ) {
			MMS_Bulk_Email_Queue::schedule();
		}

		update_option( self::DB_VERSION_OPTION, MMS_DB_VERSION, false );
	}

	/**
	 * Jalankan semasa penyahaktifan plugin. Data tidak dipadam.
	 *
	 * @return void
	 */
	public static function deactivate() {
		if ( class_exists( 'MMS_Renewals' ) ) {
			MMS_Renewals::unschedule();
		}

		if ( class_exists( 'MMS_Password_Reset_Queue' ) ) {
			MMS_Password_Reset_Queue::unschedule();
		}

		if ( class_exists( 'MMS_Bulk_Email_Queue' ) ) {
			MMS_Bulk_Email_Queue::unschedule();
		}

		flush_rewrite_rules();
	}

	/**
	 * Semak versi DB dan jalankan migrasi jika perlu.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::DB_VERSION_OPTION ) !== MMS_DB_VERSION ) {
			self::activate();
		}
	}

	/**
	 * Upgrade on the first request after a plugin update, with a lock.
	 *
	 * Runs on plugins_loaded so schema changes finish before business logic;
	 * admin_init stays as a fallback.
	 *
	 * @return void
	 */
	public static function maybe_upgrade_locked() {
		if ( get_option( self::DB_VERSION_OPTION ) === MMS_DB_VERSION ) {
			return;
		}

		if ( get_transient( self::UPGRADE_LOCK ) ) {
			return;
		}

		set_transient( self::UPGRADE_LOCK, 1, 5 * MINUTE_IN_SECONDS );

		self::maybe_upgrade();

		delete_transient( self::UPGRADE_LOCK );
	}

	/**
	 * Drafts keep reference NULL until submitted, so the UNIQUE index allows
	 * more than one draft.
	 *
	 * @return void
	 */
	private static function normalize_draft_references() {
		global $wpdb;

		$table = MMS_DB::table( MMS_DB::APPLICATION );
		$field = $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE 'reference'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( $field && 'NO' === $field->Null ) {
			$wpdb->query( "ALTER TABLE {$table} MODIFY reference varchar(32) DEFAULT NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		$wpdb->query( "UPDATE {$table} SET reference = NULL WHERE reference = ''" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Cipta / kemas kini jadual MMS menggunakan dbDelta().
	 *
	 * @return void
	 */
	public static function install_tables() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$application     = MMS_DB::table( MMS_DB::APPLICATION );
		$meta            = MMS_DB::table( MMS_DB::APPLICATION_META );
		$document        = MMS_DB::table( MMS_DB::DOCUMENT );
		$payment         = MMS_DB::table( MMS_DB::PAYMENT );
		$activity        = MMS_DB::table( MMS_DB::ACTIVITY_LOG );
		$reset_queue     = MMS_DB::table( MMS_DB::PASSWORD_RESET_QUEUE );
		$bulk_campaigns  = MMS_DB::table( MMS_DB::BULK_EMAIL_CAMPAIGNS );
		$bulk_recipients = MMS_DB::table( MMS_DB::BULK_EMAIL_RECIPIENTS );

		$sql = array();

		$sql[] = "CREATE TABLE {$application} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			reference varchar(32) DEFAULT NULL,
			membership_type varchar(50) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'draft',
			applicant_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			submitted_at datetime DEFAULT NULL,
			reviewed_by bigint(20) unsigned NOT NULL DEFAULT 0,
			reviewed_at datetime DEFAULT NULL,
			notes longtext NULL,
			resume_token varchar(64) NOT NULL DEFAULT '',
			member_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			membership_no varchar(50) DEFAULT NULL,
			certificate_no varchar(50) NOT NULL DEFAULT '',
			started_at datetime DEFAULT NULL,
			expires_at datetime DEFAULT NULL,
			archived_at datetime DEFAULT NULL,
			archived_by bigint(20) unsigned NOT NULL DEFAULT 0,
			previous_application_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime DEFAULT NULL,
			updated_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY reference (reference),
			UNIQUE KEY membership_no (membership_no),
			KEY certificate_no (certificate_no),
			KEY status (status),
			KEY resume_token (resume_token),
			KEY member_user_id (member_user_id),
			KEY membership_type (membership_type),
			KEY expires_at (expires_at),
			KEY archived_at (archived_at),
			KEY previous_application_id (previous_application_id),
			KEY created_at (created_at)
		) {$charset_collate};";

		$sql[] = "CREATE TABLE {$meta} (
			application_id bigint(20) unsigned NOT NULL,
			company_name varchar(255) NOT NULL DEFAULT '',
			company_reg_no varchar(100) NOT NULL DEFAULT '',
			company_address text NULL,
			company_phone varchar(40) NOT NULL DEFAULT '',
			company_email varchar(190) NOT NULL DEFAULT '',
			company_website varchar(190) NOT NULL DEFAULT '',
			company_state varchar(100) NOT NULL DEFAULT '',
			pic_name varchar(190) NOT NULL DEFAULT '',
			pic_ic varchar(30) NOT NULL DEFAULT '',
			pic_position varchar(120) NOT NULL DEFAULT '',
			pic_email varchar(190) NOT NULL DEFAULT '',
			pic_phone varchar(40) NOT NULL DEFAULT '',
			extra longtext NULL,
			directory_views bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime DEFAULT NULL,
			updated_at datetime DEFAULT NULL,
			PRIMARY KEY  (application_id),
			KEY company_reg_no (company_reg_no),
			KEY company_email (company_email),
			KEY company_state (company_state),
			KEY pic_email (pic_email)
		) {$charset_collate};";

		$sql[] = "CREATE TABLE {$document} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			application_id bigint(20) unsigned NOT NULL DEFAULT 0,
			doc_type varchar(50) NOT NULL DEFAULT '',
			original_name varchar(255) NOT NULL DEFAULT '',
			stored_path varchar(255) NOT NULL DEFAULT '',
			mime_type varchar(100) NOT NULL DEFAULT '',
			file_size bigint(20) unsigned NOT NULL DEFAULT 0,
			review_status varchar(20) NOT NULL DEFAULT 'pending',
			admin_note text NULL,
			uploaded_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY application_id (application_id),
			KEY doc_type (doc_type),
			KEY review_status (review_status)
		) {$charset_collate};";

		$sql[] = "CREATE TABLE {$payment} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			application_id bigint(20) unsigned NOT NULL DEFAULT 0,
			invoice_no varchar(50) NOT NULL DEFAULT '',
			amount decimal(10,2) NOT NULL DEFAULT 0.00,
			base_amount decimal(10,2) DEFAULT NULL,
			transaction_fee decimal(10,2) NOT NULL DEFAULT 0.00,
			fee_bearer varchar(10) NOT NULL DEFAULT '',
			currency char(3) NOT NULL DEFAULT 'MYR',
			status varchar(20) NOT NULL DEFAULT 'pending',
			kind varchar(20) NOT NULL DEFAULT 'initial',
			provider varchar(30) NOT NULL DEFAULT 'toyyibpay',
			provider_ref varchar(100) NOT NULL DEFAULT '',
			transaction_ref varchar(100) NOT NULL DEFAULT '',
			channel varchar(40) NOT NULL DEFAULT '',
			raw_response longtext NULL,
			period_start datetime DEFAULT NULL,
			period_end datetime DEFAULT NULL,
			paid_at datetime DEFAULT NULL,
			created_at datetime DEFAULT NULL,
			updated_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY invoice_no (invoice_no),
			KEY application_id (application_id),
			KEY status (status),
			KEY kind (kind),
			KEY provider_ref (provider_ref),
			KEY paid_at (paid_at),
			KEY created_at (created_at)
		) {$charset_collate};";

		$sql[] = "CREATE TABLE {$activity} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			application_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			action varchar(50) NOT NULL DEFAULT '',
			details longtext NULL,
			ip_address varchar(45) NOT NULL DEFAULT '',
			created_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY application_id (application_id),
			KEY action (action),
			KEY created_at (created_at)
		) {$charset_collate};";

		$sql[] = "CREATE TABLE {$reset_queue} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			job_key varchar(64) NOT NULL,
			active_user_id bigint(20) unsigned DEFAULT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			application_id bigint(20) unsigned NOT NULL DEFAULT 0,
			requested_by bigint(20) unsigned NOT NULL DEFAULT 0,
			source varchar(20) NOT NULL DEFAULT 'admin',
			status varchar(20) NOT NULL DEFAULT 'queued',
			attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			max_attempts smallint(5) unsigned NOT NULL DEFAULT 5,
			available_at datetime DEFAULT NULL,
			lease_until datetime DEFAULT NULL,
			cooldown_until datetime DEFAULT NULL,
			last_error_code varchar(50) NOT NULL DEFAULT '',
			last_error_message text NULL,
			token_expires_at datetime DEFAULT NULL,
			sent_at datetime DEFAULT NULL,
			finished_at datetime DEFAULT NULL,
			created_at datetime DEFAULT NULL,
			updated_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY job_key (job_key),
			UNIQUE KEY active_user_id (active_user_id),
			KEY user_id (user_id),
			KEY application_id (application_id),
			KEY status_available (status, available_at),
			KEY lease_until (lease_until),
			KEY sent_at (sent_at)
		) {$charset_collate};";

		$sql[] = "CREATE TABLE {$bulk_campaigns} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			campaign_key varchar(64) NOT NULL,
			subject varchar(255) NOT NULL DEFAULT '',
			body longtext NULL,
			sender_email varchar(190) NOT NULL DEFAULT '',
			reply_to_email varchar(190) NOT NULL DEFAULT '',
			audience longtext NULL,
			status varchar(20) NOT NULL DEFAULT 'draft',
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
			total_recipients int(10) unsigned NOT NULL DEFAULT 0,
			queued_at datetime DEFAULT NULL,
			finished_at datetime DEFAULT NULL,
			created_at datetime DEFAULT NULL,
			updated_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY campaign_key (campaign_key),
			KEY status (status),
			KEY created_at (created_at)
		) {$charset_collate};";

		$sql[] = "CREATE TABLE {$bulk_recipients} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			campaign_id bigint(20) unsigned NOT NULL DEFAULT 0,
			job_key varchar(64) NOT NULL,
			is_test tinyint(1) unsigned NOT NULL DEFAULT 0,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			email varchar(190) NOT NULL DEFAULT '',
			name varchar(190) NOT NULL DEFAULT '',
			company_name varchar(255) NOT NULL DEFAULT '',
			reference varchar(32) NOT NULL DEFAULT '',
			context longtext NULL,
			status varchar(20) NOT NULL DEFAULT 'queued',
			attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			max_attempts smallint(5) unsigned NOT NULL DEFAULT 5,
			available_at datetime DEFAULT NULL,
			lease_until datetime DEFAULT NULL,
			last_error_code varchar(50) NOT NULL DEFAULT '',
			last_error_message text NULL,
			provider_message_id varchar(190) NOT NULL DEFAULT '',
			sent_at datetime DEFAULT NULL,
			finished_at datetime DEFAULT NULL,
			created_at datetime DEFAULT NULL,
			updated_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY job_key (job_key),
			KEY campaign_id (campaign_id),
			KEY campaign_status (campaign_id, status),
			KEY email (email),
			KEY status_available (status, available_at),
			KEY lease_until (lease_until),
			KEY sent_at (sent_at),
			KEY is_test (is_test)
		) {$charset_collate};";

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}

		$wpdb->query( "UPDATE {$payment} SET base_amount = amount WHERE base_amount IS NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Daftar role dan capability.
	 *
	 * @return void
	 */
	public static function install_roles() {
		// Member: front-end portal only, no wp-admin access.
		add_role(
			'mms_member',
			__( 'MMS Member', 'mms-membership' ),
			array( 'read' => true )
		);

		// Sub-admin: may review applications and manage members, cannot change settings.
		add_role(
			'mms_sub_admin',
			__( 'MMS Sub-Admin', 'mms-membership' ),
			array(
				'read'                   => true,
				'mms_review_application' => true,
				'mms_manage_members'     => true,
			)
		);

		self::update_role_labels();

		$admin = get_role( 'administrator' );
		if ( $admin ) {
			$admin->add_cap( 'mms_review_application' );
			$admin->add_cap( 'mms_manage_members' );
			$admin->add_cap( 'mms_manage_settings' );
			$admin->add_cap( 'mms_manage_bulk_email' );
		}
	}

	/**
	 * Ensure the MMS role display names are in English (add_role does not rename).
	 *
	 * @return void
	 */
	private static function update_role_labels() {
		$wp_roles = wp_roles();
		$labels   = array(
			'mms_member'    => __( 'MMS Member', 'mms-membership' ),
			'mms_sub_admin' => __( 'MMS Sub-Admin', 'mms-membership' ),
		);
		$changed  = false;

		foreach ( $labels as $role => $name ) {
			if ( isset( $wp_roles->roles[ $role ] ) && $wp_roles->roles[ $role ]['name'] !== $name ) {
				$wp_roles->roles[ $role ]['name'] = $name;
				$changed                          = true;
			}
		}

		if ( $changed ) {
			update_option( $wp_roles->role_key, $wp_roles->roles );
		}
	}

	/**
	 * Translate previously seeded Malay labels to English (one-time migration).
	 *
	 * @return void
	 */
	private static function migrate_default_labels() {
		$settings = get_option( 'mms_settings', array() );
		if ( ! is_array( $settings ) ) {
			return;
		}

		$map = array(
			'Ahli Biasa'                           => 'Ordinary Member',
			'Ahli Bersekutu'                       => 'Associate Member',
			'Ahli Korporat'                        => 'Corporate Member',
			'Sijil pendaftaran SSM / ROS'          => 'Company registration certificate (SSM / ROS)',
			'Salinan IC / Pasport Person In Charge' => 'Person In Charge IC / passport copy',
			'Surat lantikan Person In Charge'      => 'Person In Charge appointment letter',
			'Profil syarikat'                      => 'Company profile',
			'Penyata bank (3 bulan terkini)'       => 'Bank statement (latest 3 months)',
		);

		$changed = false;

		if ( isset( $settings['membership_types'] ) && is_array( $settings['membership_types'] ) ) {
			foreach ( $settings['membership_types'] as $slug => $type ) {
				if ( isset( $type['label'], $map[ $type['label'] ] ) ) {
					$settings['membership_types'][ $slug ]['label'] = $map[ $type['label'] ];
					$changed                                        = true;
				}
			}
		}

		if ( isset( $settings['document_types'] ) && is_array( $settings['document_types'] ) ) {
			foreach ( $settings['document_types'] as $key => $doc ) {
				if ( isset( $doc['label'], $map[ $doc['label'] ] ) ) {
					$settings['document_types'][ $key ]['label'] = $map[ $doc['label'] ];
					$changed                                     = true;
				}
			}
		}

		if ( $changed ) {
			update_option( 'mms_settings', $settings, false );
		}
	}

	/**
	 * One-time migration: add certificate codes to saved membership types and
	 * seed the state code catalogue.
	 *
	 * @return void
	 */
	private static function migrate_certificate_settings() {
		if ( get_option( 'mms_certificate_settings' ) ) {
			return;
		}

		$settings = get_option( 'mms_settings', array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		$codes = array(
			'ordinary'  => 'OMC',
			'associate' => 'AMC',
			'corporate' => 'CMC',
		);

		if ( isset( $settings['membership_types'] ) && is_array( $settings['membership_types'] ) ) {
			foreach ( $settings['membership_types'] as $slug => $type ) {
				if ( ! empty( $type['code'] ) ) {
					continue;
				}

				$fallback = strtoupper( substr( preg_replace( '/[^a-z0-9]/i', '', (string) $slug ), 0, 4 ) );
				$settings['membership_types'][ $slug ]['code'] = isset( $codes[ $slug ] ) ? $codes[ $slug ] : $fallback;
			}
		}

		if ( empty( $settings['state_codes'] ) ) {
			$settings['state_codes'] = MMS_Membership_Types::default_states();
		}

		update_option( 'mms_settings', $settings, false );
		update_option( 'mms_certificate_settings', 1, false );
	}

	/**
	 * Option default (jenis keahlian & dokumen).
	 *
	 * @return void
	 */
	public static function install_default_options() {
		$settings = get_option( 'mms_settings', array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		if ( empty( $settings['membership_types'] ) ) {
			$settings['membership_types'] = MMS_Membership_Types::defaults();
		}
		if ( empty( $settings['document_types'] ) ) {
			$settings['document_types'] = MMS_Membership_Types::document_types();
		}
		if ( empty( $settings['state_codes'] ) ) {
			$settings['state_codes'] = MMS_Membership_Types::default_states();
		}
		if ( empty( $settings['currency'] ) ) {
			$settings['currency'] = 'MYR';
		}
		if ( empty( $settings['payment'] ) ) {
			$settings['payment'] = array(
				'enabled'       => 0,
				'mode'          => 'sandbox',
				'category_code' => '',
				'secret_key'    => '',
				'fee_bearer'    => 'macm',
			);
		}
		if ( empty( $settings['bulk_email'] ) ) {
			$settings['bulk_email'] = array(
				'sender_email'  => 'webadmin@macm.my',
				'reply_to_email' => 'admin@macm.my',
			);
		}

		if ( ! isset( $settings['ai_chat'] ) || ! is_array( $settings['ai_chat'] ) ) {
			$settings['ai_chat'] = class_exists( 'MMS_AI_Chat' ) ? MMS_AI_Chat::defaults() : array();
		}

		update_option( 'mms_settings', $settings, false );
	}
}
