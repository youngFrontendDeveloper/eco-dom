<?php
/**
 * Установка, схема БД, миграции.
 *
 * @package WP_Consent_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Активация, деактивация и обновление схемы.
 */
class WCM_Install {

	const DB_VERSION = '1.0.0';

	/**
	 * Значения настроек по умолчанию.
	 */
	public static function defaults(): array {
		$today = gmdate( 'Y-m-d' );

		return array(
			// Общие.
			'https_redirect'           => 0,
			// 'https_redirect'           => 1,
			'hsts'                     => 0,
			'samesite'                 => 'Lax',
			'trusted_proxies'          => '',
			'consent_mode'             => 0,
			'floating_icon'            => 0,
			'footer_link'              => 1,
			'hide_for_admins'          => 1,
			'delete_data_on_uninstall' => 0,
			'admin_email'              => (string) get_option( 'admin_email' ),
			'rate_limit'               => 30,
			'banner_position'          => 'bottom',

			// Cookies.
			'cookie_version'        => $today . '.1',
			'cookie_version_date'   => $today,
			'cookie_retention_days' => 180,
			'banner_title'          => __( 'Мы используем cookies', 'wp-consent-manager' ),
			'banner_text'           => __( 'Мы используем cookies, чтобы сайт работал корректно, и — только с вашего согласия — для аналитики и рекламы. Подробнее: {{cookie_policy_link}}.', 'wp-consent-manager' ),
			'cookie_policy_page_id' => 0,
			'cookie_policy_url'     => '',
			'allowed_versions'      => '',
			'trackers'              => array(),

			// Юридические данные — единый источник истины.
			'policy_version'       => $today . '.1',
			'policy_version_date'  => $today,
			'consent_version'      => $today . '.1',
			'consent_version_date' => $today,
			'offer_version'        => $today . '.1',
			'offer_version_date'   => $today,
			'retention_days'       => 365,

			'site_name'      => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'org_name'       => '',
			'director'       => '',
			'org_requisites' => '',
			'org_phone'      => '',
			'org_email'      => '',
			'org_address'    => '',
			'dpo_name'       => '',
			'rkn_number'     => '',

			'act_page_id'       => 0,
			'act_number_prefix' => 'АКТ-УНИЧТ-',
			'act_counter'       => 0,
		);
	}

	/**
	 * Активация плагина.
	 */
	public static function activate(): void {
		self::create_tables();

		if ( false === get_option( WCM_OPTION ) ) {
			add_option( WCM_OPTION, self::defaults() );
		}

		if ( false === get_option( WCM_INVENTORY_OPTION ) ) {
			add_option(
				WCM_INVENTORY_OPTION,
				array(
					'revision_date'      => '',
					'revision_author'    => '',
					'order_tables'       => array(),
					'log_paths'          => array(),
					'backup_notes'       => '',
					'third_parties_text' => '',
				)
			);
		}

		update_option( 'wcm_db_version', self::DB_VERSION );

		if ( ! wp_next_scheduled( 'wcm_daily_purge' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'wcm_daily_purge' );
		}
	}

	/**
	 * Деактивация: снимаем крон.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'wcm_daily_purge' );
	}

	/**
	 * Обновление схемы при смене версии.
	 */
	public static function maybe_upgrade(): void {
		if ( get_option( 'wcm_db_version' ) === self::DB_VERSION ) {
			return;
		}

		self::create_tables();
		update_option( 'wcm_db_version', self::DB_VERSION );

		$stored = get_option( WCM_OPTION, array() );

		if ( is_array( $stored ) ) {
			update_option( WCM_OPTION, wp_parse_args( $stored, self::defaults() ) );
		}
	}

	/**
	 * Создание таблиц через dbDelta.
	 */
	public static function create_tables(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$p       = $wpdb->prefix;
		$sql     = array();

		$sql[] = "CREATE TABLE {$p}cm_cookie_consents (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			consent_uid char(36) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			choices_json text NOT NULL,
			action varchar(32) NOT NULL DEFAULT 'custom',
			cookies_version varchar(64) NOT NULL DEFAULT '',
			policy_version varchar(64) NOT NULL DEFAULT '',
			consent_to_processing_version varchar(64) NOT NULL DEFAULT '',
			offer_version varchar(64) NOT NULL DEFAULT '',
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			ip varchar(64) NOT NULL DEFAULT '',
			user_agent varchar(255) NOT NULL DEFAULT '',
			page_url varchar(512) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY consent_uid (consent_uid),
			KEY user_id (user_id),
			KEY created_at (created_at)
		) ENGINE=InnoDB {$charset};";

		$sql[] = "CREATE TABLE {$p}cm_form_consents (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id varchar(64) NOT NULL DEFAULT '',
			form_id varchar(64) NOT NULL DEFAULT '',
			form_source varchar(64) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			username varchar(191) NOT NULL DEFAULT '',
			consent_uid char(36) NOT NULL DEFAULT '',
			cookies_consent_value text NOT NULL,
			consent_checkbox tinyint(1) NOT NULL DEFAULT 0,
			cookies_version varchar(64) NOT NULL DEFAULT '',
			policy_version varchar(64) NOT NULL DEFAULT '',
			consent_to_processing_version varchar(64) NOT NULL DEFAULT '',
			offer_version varchar(64) NOT NULL DEFAULT '',
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			ip varchar(64) NOT NULL DEFAULT '',
			user_agent varchar(255) NOT NULL DEFAULT '',
			page_url varchar(512) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY order_id (order_id),
			KEY consent_uid (consent_uid),
			KEY user_id (user_id),
			KEY created_at (created_at)
		) ENGINE=InnoDB {$charset};";

		$sql[] = "CREATE TABLE {$p}cm_analytics_data (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			consent_uid char(36) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			source varchar(64) NOT NULL DEFAULT '',
			event varchar(128) NOT NULL DEFAULT '',
			payload_json longtext NOT NULL,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY consent_uid (consent_uid),
			KEY user_id (user_id),
			KEY created_at (created_at)
		) ENGINE=InnoDB {$charset};";

		$sql[] = "CREATE TABLE {$p}cm_deletion_acts (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			act_number varchar(64) NOT NULL DEFAULT '',
			subject_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			subject_identifier_hash char(64) NOT NULL DEFAULT '',
			subject_snapshot_json longtext NOT NULL,
			reason varchar(32) NOT NULL DEFAULT 'retention_expired',
			requested_by bigint(20) unsigned NOT NULL DEFAULT 0,
			purge_report_json longtext NOT NULL,
			act_html longtext NOT NULL,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			status varchar(32) NOT NULL DEFAULT 'completed',
			PRIMARY KEY  (id),
			KEY subject_user_id (subject_user_id),
			KEY created_at (created_at)
		) ENGINE=InnoDB {$charset};";

		$sql[] = "CREATE TABLE {$p}cm_audit_log (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			action varchar(64) NOT NULL DEFAULT '',
			object_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			data_json longtext NOT NULL,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY action (action),
			KEY created_at (created_at)
		) ENGINE=InnoDB {$charset};";

		$sql[] = "CREATE TABLE {$p}cm_inventory (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			revision_date date NOT NULL DEFAULT '0000-00-00',
			revision_author varchar(191) NOT NULL DEFAULT '',
			content_json longtext NOT NULL,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY revision_date (revision_date)
		) ENGINE=InnoDB {$charset};";

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}
	}

	/**
	 * Есть ли основная таблица плагина (safe-mode при её отсутствии).
	 */
	public static function tables_exist(): bool {
		global $wpdb;

		static $exists = null;

		if ( null !== $exists ) {
			return $exists;
		}

		$table  = $wpdb->prefix . 'cm_cookie_consents';
		$found  = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$exists = ( $found === $table );

		return $exists;
	}
}
