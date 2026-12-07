<?php
/**
 * Админка: меню, настройки, журнал, уничтожение, акты, инвентаризация, профиль.
 *
 * @package WP_Consent_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Экраны администратора.
 */
class WCM_Admin {

	/**
	 * Хуки.
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_post' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_wcm_export', array( __CLASS__, 'export_consents' ) );
		add_action( 'admin_post_wcm_print_act', array( __CLASS__, 'print_act' ) );
	}

	/**
	 * Стили админки.
	 */
	public static function assets(): void {
		wp_enqueue_style( 'wcm-admin', WCM_URL . 'assets/admin.css', array(), WCM_VERSION );
	}

	/**
	 * Меню.
	 */
	public static function menu(): void {
		add_menu_page(
			__( 'Согласия', 'wp-consent-manager' ),
			__( 'Согласия', 'wp-consent-manager' ),
			'manage_options',
			'wcm-journal',
			array( __CLASS__, 'page_journal' ),
			'dashicons-privacy',
			58
		);

		$pages = array(
			'wcm-journal'   => array( __( 'Журнал согласий', 'wp-consent-manager' ), 'page_journal' ),
			'wcm-cookies'   => array( __( 'Cookies', 'wp-consent-manager' ), 'page_cookies' ),
			'wcm-legal'     => array( __( 'Юридические данные', 'wp-consent-manager' ), 'page_legal' ),
			'wcm-purge'     => array( __( 'Уничтожение ПДн', 'wp-consent-manager' ), 'page_purge' ),
			'wcm-acts'      => array( __( 'Акты', 'wp-consent-manager' ), 'page_acts' ),
			'wcm-inventory' => array( __( 'Инвентаризация ПДн', 'wp-consent-manager' ), 'page_inventory' ),
			'wcm-tools'     => array( __( 'Профиль и журнал', 'wp-consent-manager' ), 'page_tools' ),
		);

		foreach ( $pages as $slug => $config ) {
			add_submenu_page( 'wcm-journal', $config[0], $config[0], 'manage_options', $slug, array( __CLASS__, $config[1] ) );
		}
	}

	/**
	 * Обработка POST-форм админки.
	 */
	public static function handle_post(): void {
		if ( empty( $_POST['wcm_action'] ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Недостаточно прав.', 'wp-consent-manager' ) );
		}

		check_admin_referer( 'wcm_admin' );

		$action = sanitize_key( (string) $_POST['wcm_action'] );
		$tab    = sanitize_key( (string) ( $_POST['wcm_tab'] ?? '' ) );

		switch ( $action ) {
			case 'save_settings':
				self::save_settings( $tab );
				break;
			case 'save_tracker':
				self::save_tracker();
				break;
			case 'delete_tracker':
				self::delete_tracker();
				break;
			case 'purge':
				self::do_purge();
				break;
			case 'import_profile':
				self::import_profile();
				break;
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => sanitize_key( (string) ( $_POST['wcm_page'] ?? 'wcm-cookies' ) ),
					'updated' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Сохранение настроек по вкладке.
	 *
	 * @param string $tab Вкладка.
	 */
	private static function save_settings( string $tab ): void {
		if ( 'inventory' === $tab ) {
			self::save_inventory();

			return;
		}

		$values = array();

		if ( 'cookies' === $tab ) {
			$values = array(
				'cookie_version'        => sanitize_text_field( wp_unslash( $_POST['cookie_version'] ?? '' ) ),
				'cookie_version_date'   => sanitize_text_field( wp_unslash( $_POST['cookie_version_date'] ?? '' ) ),
				'cookie_retention_days' => (int) ( $_POST['cookie_retention_days'] ?? 180 ),
				'banner_title'          => sanitize_text_field( wp_unslash( $_POST['banner_title'] ?? '' ) ),
				'banner_text'           => wp_kses_post( wp_unslash( $_POST['banner_text'] ?? '' ) ),
				'cookie_policy_page_id' => (int) ( $_POST['cookie_policy_page_id'] ?? 0 ),
				'cookie_policy_url'     => esc_url_raw( wp_unslash( $_POST['cookie_policy_url'] ?? '' ) ),
				'allowed_versions'      => sanitize_text_field( wp_unslash( $_POST['allowed_versions'] ?? '' ) ),
				'banner_position'       => sanitize_key( (string) ( $_POST['banner_position'] ?? 'bottom' ) ),
			);
		} elseif ( 'legal' === $tab ) {
			$fields = array( 'policy_version', 'policy_version_date', 'consent_version', 'consent_version_date', 'offer_version', 'offer_version_date', 'site_name', 'org_name', 'director', 'org_requisites', 'org_phone', 'org_email', 'org_address', 'dpo_name', 'rkn_number', 'act_number_prefix' );

			foreach ( $fields as $field ) {
				$values[ $field ] = sanitize_text_field( wp_unslash( $_POST[ $field ] ?? '' ) );
			}

			$values['retention_days'] = (int) ( $_POST['retention_days'] ?? 365 );
			$values['act_page_id']    = (int) ( $_POST['act_page_id'] ?? 0 );
		} elseif ( 'general' === $tab ) {
			$values = array(
				'https_redirect'           => empty( $_POST['https_redirect'] ) ? 0 : 1,
				'hsts'                     => empty( $_POST['hsts'] ) ? 0 : 1,
				'samesite'                 => sanitize_key( (string) ( $_POST['samesite'] ?? 'Lax' ) ),
				'trusted_proxies'          => sanitize_text_field( wp_unslash( $_POST['trusted_proxies'] ?? '' ) ),
				'consent_mode'             => empty( $_POST['consent_mode'] ) ? 0 : 1,
				'footer_link'              => empty( $_POST['footer_link'] ) ? 0 : 1,
				'hide_for_admins'          => empty( $_POST['hide_for_admins'] ) ? 0 : 1,
				'delete_data_on_uninstall' => empty( $_POST['delete_data_on_uninstall'] ) ? 0 : 1,
				'admin_email'              => sanitize_email( wp_unslash( $_POST['admin_email'] ?? '' ) ),
				'rate_limit'               => max( 5, (int) ( $_POST['rate_limit'] ?? 30 ) ),
			);
		}

		if ( ! empty( $values ) ) {
			WCM_Legal_Data::set( $values );
			WCM_Audit::log( 'settings_saved', array( 'tab' => $tab ) );
		}
	}

	/**
	 * Сохранение инвентаризации.
	 */
	private static function save_inventory(): void {
		$order_tables = array();

		foreach ( preg_split( '/\R/', (string) wp_unslash( $_POST['order_tables'] ?? '' ) ) as $line ) {
			$line = trim( (string) $line );

			if ( '' === $line ) {
				continue;
			}

			$parts = explode( ':', $line, 2 );

			$order_tables[] = array(
				'table'   => sanitize_text_field( $parts[0] ),
				'columns' => array_values( array_filter( array_map( 'sanitize_text_field', explode( ',', $parts[1] ?? '' ) ) ) ),
			);
		}

		$log_paths = array_values(
			array_filter(
				array_map( 'trim', preg_split( '/\R/', (string) wp_unslash( $_POST['log_paths'] ?? '' ) ) )
			)
		);

		update_option(
			WCM_INVENTORY_OPTION,
			array(
				'revision_date'      => sanitize_text_field( wp_unslash( $_POST['revision_date'] ?? '' ) ),
				'revision_author'    => sanitize_text_field( wp_unslash( $_POST['revision_author'] ?? '' ) ),
				'order_tables'       => $order_tables,
				'log_paths'          => $log_paths,
				'backup_notes'       => sanitize_textarea_field( wp_unslash( $_POST['backup_notes'] ?? '' ) ),
				'third_parties_text' => sanitize_textarea_field( wp_unslash( $_POST['third_parties'] ?? '' ) ),
			)
		);

		WCM_Audit::log( 'inventory_saved', array( 'tables' => count( $order_tables ) ) );
	}

	/**
	 * Сохранение трекера.
	 */
	private static function save_tracker(): void {
		$uid     = sanitize_text_field( wp_unslash( $_POST['tracker_id'] ?? '' ) );
		$type    = sanitize_key( (string) ( $_POST['tracker_type'] ?? '' ) );
		$tracker = WCM_Trackers::get( $type );

		if ( ! $tracker ) {
			return;
		}

		$category          = sanitize_key( (string) ( $_POST['category'] ?? $tracker->default_category() ) );
		$allowed_categories = array( 'analytics', 'marketing', 'verification' );

		if ( ! in_array( $category, $allowed_categories, true ) ) {
			$category = $tracker->default_category();
		}

		if ( ! in_array( $category, $allowed_categories, true ) ) {
			$category = 'analytics';
		}

		$config = array();

		foreach ( (array) ( $_POST['config'] ?? array() ) as $key => $value ) {
			$config[ sanitize_key( (string) $key ) ] = trim( wp_unslash( (string) $value ) );
		}

		$entry = array(
			'uid'      => $uid ? $uid : wp_generate_uuid4(),
			'id'       => $type,
			'enabled'  => empty( $_POST['enabled'] ) ? 0 : 1,
			'category' => $category,
			'config'   => $config,
		);

		$entries = WCM_Trackers::entries();
		$found   = false;

		foreach ( $entries as $index => $existing ) {
			if ( '' !== $uid && ( $existing['uid'] ?? '' ) === $uid ) {
				$entries[ $index ] = $entry;
				$found             = true;
				break;
			}
		}

		if ( ! $found ) {
			$entries[] = $entry;
		}

		WCM_Legal_Data::set( array( 'trackers' => array_values( $entries ) ) );
		WCM_Audit::log( 'tracker_saved', array( 'type' => $type, 'category' => $entry['category'] ) );
	}

	/**
	 * Удаление трекера.
	 */
	private static function delete_tracker(): void {
		$uid      = sanitize_text_field( wp_unslash( $_POST['tracker_id'] ?? '' ) );
		$filtered = array();

		foreach ( WCM_Trackers::entries() as $entry ) {
			if ( ( $entry['uid'] ?? '' ) === $uid ) {
				continue;
			}

			$filtered[] = $entry;
		}

		WCM_Legal_Data::set( array( 'trackers' => array_values( $filtered ) ) );
	}

	/**
	 * Уничтожение по требованию.
	 */
	private static function do_purge(): void {
		$query_raw   = wp_unslash( $_POST['purge_query'] ?? '' );
		$confirm_raw = wp_unslash( $_POST['purge_confirm'] ?? '' );
		$query       = is_string( $query_raw ) ? sanitize_text_field( $query_raw ) : '';
		$confirm     = is_string( $confirm_raw ) ? sanitize_text_field( $confirm_raw ) : '';

		if ( 'УНИЧТОЖИТЬ' !== $confirm ) {
			wp_die( esc_html__( 'Подтверждение не совпадает. Уничтожение не выполнено.', 'wp-consent-manager' ) );
		}

		$reason_options   = WCM_Acts::reason_options();
		$category_options = WCM_Acts::subject_category_options();
		$method_options   = WCM_Acts::destruction_method_options();
		$reason_raw     = wp_unslash( $_POST['purge_reason'] ?? '' );
		$category_raw   = wp_unslash( $_POST['purge_category'] ?? '' );
		$method_raw     = wp_unslash( $_POST['purge_method'] ?? '' );
		$reference_raw  = wp_unslash( $_POST['purge_reference'] ?? '' );
		$reason_other_raw   = wp_unslash( $_POST['purge_reason_other'] ?? '' );
		$category_other_raw = wp_unslash( $_POST['purge_category_other'] ?? '' );
		$method_other_raw   = wp_unslash( $_POST['purge_method_other'] ?? '' );
		$reason         = sanitize_key( is_string( $reason_raw ) ? $reason_raw : '' );
		$category       = sanitize_key( is_string( $category_raw ) ? $category_raw : '' );
		$method         = sanitize_key( is_string( $method_raw ) ? $method_raw : '' );
		$reference      = is_string( $reference_raw ) ? sanitize_text_field( $reference_raw ) : '';
		$reason_other   = is_string( $reason_other_raw ) ? sanitize_text_field( $reason_other_raw ) : '';
		$category_other = is_string( $category_other_raw ) ? sanitize_text_field( $category_other_raw ) : '';
		$method_other   = is_string( $method_other_raw ) ? sanitize_text_field( $method_other_raw ) : '';

		if ( ! isset( $reason_options[ $reason ], $category_options[ $category ], $method_options[ $method ] ) ) {
			wp_die( esc_html__( 'Выберите основание, категорию субъектов и способ уничтожения.', 'wp-consent-manager' ) );
		}

		if ( ( 'other' === $reason && '' === $reason_other )
			|| ( 'other' === $category && '' === $category_other )
			|| ( 'other' === $method && '' === $method_other ) ) {
			wp_die( esc_html__( 'Заполните уточнение для каждого выбранного варианта «Иное».', 'wp-consent-manager' ) );
		}

		if ( '' === $query ) {
			wp_die( esc_html__( 'Не указан идентификатор субъекта. Уничтожение не выполнено.', 'wp-consent-manager' ) );
		}

		$subject = WCM_Purge::find_subject( $query );

		if ( ! WCM_Purge::has_subject( $subject ) ) {
			wp_die( esc_html__( 'По указанному запросу данные не найдены. Уничтожение не выполнено.', 'wp-consent-manager' ) );
		}

		if ( count( (array) ( $subject['lead_ids'] ?? array() ) ) > 1 ) {
			wp_die( esc_html__( 'Найдено несколько заявок. Укажите точный ID в формате lead:123; уничтожение не выполнено.', 'wp-consent-manager' ) );
		}

		$reason_label = $reason_options[ $reason ];

		if ( 'other' === $reason ) {
			/* translators: %s: custom purge reason. */
			$reason_label = sprintf( __( 'Иное основание: %s', 'wp-consent-manager' ), $reason_other );
		}

		try {
			$result = WCM_Purge::destroy(
				$subject,
				$reason,
				array(
					'request_reference'         => $reference,
					'reason_label'              => $reason_label,
					'subject_category'          => $category,
					'subject_category_label'    => 'other' === $category ? $category_other : $category_options[ $category ],
					'subject_category_other'    => $category_other,
					'destruction_method'        => $method,
					'destruction_method_label'  => 'other' === $method ? $method_other : $method_options[ $method ],
					'destruction_method_other'  => $method_other,
				)
			);
		} catch ( Throwable $e ) {
			/* translators: %s: error description. */
			wp_die( esc_html( sprintf( __( 'Не удалось создать Акт: %s', 'wp-consent-manager' ), $e->getMessage() ) ) );
		}

		if ( empty( $result['act_id'] ) ) {
			wp_die( esc_html__( 'Уничтожение завершилось без сохранённого Акта. Проверьте журнал плагина.', 'wp-consent-manager' ) );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'   => 'wcm-purge',
					'act_id' => (int) $result['act_id'],
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Импорт профиля настроек.
	 */
	private static function import_profile(): void {
		$raw  = (string) wp_unslash( $_POST['profile_json'] ?? '' );
		$data = json_decode( $raw, true );

		if ( ! is_array( $data ) ) {
			return;
		}

		$allowed = array( 'cookie_version', 'cookie_version_date', 'cookie_retention_days', 'banner_title', 'banner_text', 'trackers', 'allowed_versions', 'policy_version', 'policy_version_date', 'consent_version', 'consent_version_date', 'offer_version', 'offer_version_date', 'retention_days', 'act_number_prefix' );

		$values = array();

		foreach ( $allowed as $key ) {
			if ( ! array_key_exists( $key, $data ) ) {
				continue;
			}

			$values[ $key ] = is_array( $data[ $key ] ) ? $data[ $key ] : sanitize_text_field( (string) $data[ $key ] );
		}

		if ( ! empty( $values ) ) {
			WCM_Legal_Data::set( $values );
			WCM_Audit::log( 'profile_imported' );
		}
	}

	/* ------------------------------- Экраны -------------------------------- */

	/**
	 * Журнал согласий на cookies.
	 */
	public static function page_journal(): void {
		global $wpdb;

		$table = WCM_DB::table( 'cookie_consents' );
		$rows  = (array) $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id DESC LIMIT 100" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

		echo '<div class="wrap wcm-admin"><h1>' . esc_html__( 'Журнал согласий на cookies', 'wp-consent-manager' ) . '</h1>';

		printf(
			'<p><a class="button" href="%s">%s</a></p>',
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wcm_export' ), 'wcm_export' ) ),
			esc_html__( 'Экспорт CSV', 'wp-consent-manager' )
		);

		echo '<table class="widefat striped"><thead><tr>';

		foreach ( array( 'ID', __( 'Дата', 'wp-consent-manager' ), 'UID', __( 'Действие', 'wp-consent-manager' ), __( 'Решения', 'wp-consent-manager' ), __( 'Версия cookies', 'wp-consent-manager' ), 'IP' ) as $column ) {
			echo '<th>' . esc_html( $column ) . '</th>';
		}

		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			echo '<tr>';
			echo '<td>' . (int) $row->id . '</td>';
			echo '<td>' . esc_html( $row->created_at ) . '</td>';
			echo '<td><code>' . esc_html( $row->consent_uid ) . '</code></td>';
			echo '<td>' . esc_html( $row->action ) . '</td>';
			echo '<td>' . esc_html( $row->choices_json ) . '</td>';
			echo '<td>' . esc_html( $row->cookies_version ) . '</td>';
			echo '<td>' . esc_html( $row->ip ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table></div>';
	}

	/**
	 * Настройки cookies и трекеры.
	 */
	public static function page_cookies(): void {
		self::settings_header();

		echo '<form method="post">';
		wp_nonce_field( 'wcm_admin' );
		echo '<input type="hidden" name="wcm_action" value="save_settings">';
		echo '<input type="hidden" name="wcm_tab" value="cookies">';
		echo '<input type="hidden" name="wcm_page" value="wcm-cookies">';

		echo '<table class="form-table">';
		self::field( 'cookie_version', __( 'Версия политики cookies', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'cookie_version' ) );
		self::field( 'cookie_version_date', __( 'Дата изменения версии', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'cookie_version_date' ), 'date' );
		self::field( 'cookie_retention_days', __( 'Срок хранения согласия (дней)', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'cookie_retention_days' ), 'number', __( '0 — бессрочно (не рекомендуется).', 'wp-consent-manager' ) );
		self::field( 'banner_title', __( 'Заголовок баннера', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'banner_title' ) );
		self::textarea( 'banner_text', __( 'Текст баннера', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'banner_text' ), __( 'Доступен плейсхолдер {{cookie_policy_link}}.', 'wp-consent-manager' ) );
		self::page_select( 'cookie_policy_page_id', __( 'Страница «Политика использования cookies»', 'wp-consent-manager' ), (int) WCM_Legal_Data::get( 'cookie_policy_page_id' ) );
		self::field( 'cookie_policy_url', __( '…или произвольный URL', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'cookie_policy_url' ), 'url' );
		self::field( 'allowed_versions', __( 'Допустимые предыдущие версии', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'allowed_versions' ), 'text', __( 'Через запятую. Согласия с этими версиями не считаются устаревшими.', 'wp-consent-manager' ) );
		self::select( 'banner_position', __( 'Положение баннера', 'wp-consent-manager' ), array( 'bottom' => __( 'Снизу', 'wp-consent-manager' ), 'top' => __( 'Сверху', 'wp-consent-manager' ) ), (string) WCM_Legal_Data::get( 'banner_position' ) );
		echo '</table>';

		submit_button();
		echo '</form>';

		self::trackers_section();
	}

	/**
	 * Юридические данные и общие настройки.
	 */
	public static function page_legal(): void {
		self::settings_header();

		echo '<form method="post">';
		wp_nonce_field( 'wcm_admin' );
		echo '<input type="hidden" name="wcm_action" value="save_settings">';
		echo '<input type="hidden" name="wcm_tab" value="legal">';
		echo '<input type="hidden" name="wcm_page" value="wcm-legal">';

		echo '<h2>' . esc_html__( 'Версии документов', 'wp-consent-manager' ) . '</h2><table class="form-table">';
		self::field( 'policy_version', __( 'Версия политики обработки ПДн', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'policy_version' ) );
		self::field( 'policy_version_date', __( 'Дата изменения политики', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'policy_version_date' ), 'date' );
		self::field( 'consent_version', __( 'Версия согласия на обработку ПДн', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'consent_version' ) );
		self::field( 'consent_version_date', __( 'Дата изменения согласия', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'consent_version_date' ), 'date' );
		self::field( 'offer_version', __( 'Версия оферты', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'offer_version' ) );
		self::field( 'offer_version_date', __( 'Дата изменения оферты', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'offer_version_date' ), 'date' );
		self::field( 'retention_days', __( 'Срок хранения ПДн (дней)', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'retention_days' ), 'number' );
		echo '</table>';

		echo '<h2>' . esc_html__( 'Реквизиты', 'wp-consent-manager' ) . '</h2><table class="form-table">';
		self::field( 'site_name', __( 'Название сайта', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'site_name' ) );
		self::field( 'org_name', __( 'Организация / ИП / самозанятый', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'org_name' ) );

		$optional_hint = __( 'Пусто — в документах не выводится.', 'wp-consent-manager' );

		self::field( 'director', __( 'Руководитель', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'director' ), 'text', $optional_hint );
		self::field( 'org_requisites', __( 'Реквизиты', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'org_requisites' ), 'text', $optional_hint );
		self::field( 'org_phone', __( 'Телефон', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'org_phone' ), 'text', $optional_hint );
		self::field( 'org_email', __( 'E-mail', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'org_email' ), 'text', $optional_hint );
		self::field( 'org_address', __( 'Адрес', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'org_address' ), 'text', $optional_hint );
		self::field( 'dpo_name', __( 'Ответственный за обработку ПДн', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'dpo_name' ), 'text', $optional_hint );
		self::field( 'rkn_number', __( 'Номер в реестре операторов РКН', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'rkn_number' ), 'text', $optional_hint );
		echo '</table>';

		echo '<h2>' . esc_html__( 'Акты об уничтожении', 'wp-consent-manager' ) . '</h2><table class="form-table">';
		self::page_select( 'act_page_id', __( 'Страница с шаблоном Акта', 'wp-consent-manager' ), (int) WCM_Legal_Data::get( 'act_page_id' ) );
		self::field( 'act_number_prefix', __( 'Префикс номера Акта', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'act_number_prefix' ) );
		echo '</table>';

		submit_button();
		echo '</form>';

		echo '<h2>' . esc_html__( 'Доступные плейсхолдеры', 'wp-consent-manager' ) . '</h2><p class="wcm-placeholders">';

		foreach ( WCM_Placeholders::reference() as $placeholder ) {
			echo '<code>' . esc_html( $placeholder ) . '</code> ';
		}

		echo '</p>';

		echo '<h2>' . esc_html__( 'Общие настройки', 'wp-consent-manager' ) . '</h2>';
		echo '<form method="post">';
		wp_nonce_field( 'wcm_admin' );
		echo '<input type="hidden" name="wcm_action" value="save_settings">';
		echo '<input type="hidden" name="wcm_tab" value="general">';
		echo '<input type="hidden" name="wcm_page" value="wcm-legal">';
		echo '<table class="form-table">';
		self::checkbox( 'https_redirect', __( 'Принудительный HTTPS', 'wp-consent-manager' ), (int) WCM_Legal_Data::get( 'https_redirect' ) );
		self::checkbox( 'hsts', __( 'Отправлять HSTS', 'wp-consent-manager' ), (int) WCM_Legal_Data::get( 'hsts' ) );
		self::checkbox( 'consent_mode', __( 'Google Consent Mode (dataLayer)', 'wp-consent-manager' ), (int) WCM_Legal_Data::get( 'consent_mode' ) );
		self::checkbox( 'footer_link', __( 'Ссылка «Настройки cookies» в футере', 'wp-consent-manager' ), (int) WCM_Legal_Data::get( 'footer_link' ) );
		self::checkbox( 'hide_for_admins', __( 'Не показывать баннер администраторам', 'wp-consent-manager' ), (int) WCM_Legal_Data::get( 'hide_for_admins' ) );
		self::checkbox( 'delete_data_on_uninstall', __( 'Удалять все данные при удалении плагина', 'wp-consent-manager' ), (int) WCM_Legal_Data::get( 'delete_data_on_uninstall' ) );
		self::field( 'trusted_proxies', __( 'Доверенные прокси (IP через запятую)', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'trusted_proxies' ) );
		self::field( 'rate_limit', __( 'Лимит запросов в минуту с одного IP', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'rate_limit' ), 'number' );
		self::field( 'admin_email', __( 'E-mail для уведомлений', 'wp-consent-manager' ), (string) WCM_Legal_Data::get( 'admin_email' ), 'email' );
		self::select( 'samesite', 'SameSite', array( 'Lax' => 'Lax', 'Strict' => 'Strict', 'None' => 'None' ), (string) WCM_Legal_Data::get( 'samesite' ) );
		echo '</table>';
		submit_button( __( 'Сохранить общие настройки', 'wp-consent-manager' ) );
		echo '</form>';
	}

	/**
	 * Экран уничтожения ПДн.
	 */
	public static function page_purge(): void {
		$query   = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$subject = '' !== $query ? WCM_Purge::find_subject( $query ) : null;

		echo '<div class="wrap wcm-admin"><h1>' . esc_html__( 'Уничтожение ПДн', 'wp-consent-manager' ) . '</h1>';

		echo '<form method="get"><input type="hidden" name="page" value="wcm-purge">';
		echo '<p><input type="search" class="regular-text" name="q" value="' . esc_attr( $query ) . '" placeholder="email / телефон / логин / UUID / lead:ID"> ';
		submit_button( __( 'Найти', 'wp-consent-manager' ), 'secondary', 'submit', false );
		echo '</p></form>';

		$act_id = isset( $_GET['act_id'] ) ? absint( $_GET['act_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( $act_id ) {
			$act = WCM_Acts::get( $act_id );

			if ( $act ) {
				printf(
					'<div class="notice notice-info"><p>%1$s <strong>%2$s</strong>. %3$s</p><p><a href="%4$s" target="_blank">%5$s</a></p></div>',
					esc_html__( 'Акт сохранён:', 'wp-consent-manager' ),
					esc_html( $act->act_number ),
					esc_html( 'completed' === $act->status ? __( 'Все доступные операции подтверждены.', 'wp-consent-manager' ) : __( 'Есть источники, требующие ручного действия или проверки.', 'wp-consent-manager' ) ),
					esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wcm_print_act&id=' . $act_id ), 'wcm_print_act' ) ),
					esc_html__( 'Открыть / печать Акта', 'wp-consent-manager' )
				);
			}
		}

		if ( null === $subject ) {
			echo '</div>';

			return;
		}

		echo '<h2>' . esc_html__( 'Карточка субъекта', 'wp-consent-manager' ) . '</h2><table class="widefat striped"><tbody>';
		printf( '<tr><th>%s</th><td><code>%s</code></td></tr>', esc_html__( 'Идентификатор', 'wp-consent-manager' ), esc_html( $subject['key'] ) );
		printf( '<tr><th>%s</th><td>%d</td></tr>', esc_html__( 'Пользователь WP', 'wp-consent-manager' ), (int) $subject['user_id'] );
		printf( '<tr><th>consent_uid</th><td><code>%s</code></td></tr>', esc_html( $subject['consent_uid'] ) );
		printf( '<tr><th>%s</th><td>%d</td></tr>', esc_html__( 'Записей согласий', 'wp-consent-manager' ), count( $subject['records'] ) );
		printf( '<tr><th>%s</th><td>%d</td></tr>', esc_html__( 'Заявок сайта', 'wp-consent-manager' ), count( $subject['lead_ids'] ) );
		echo '</tbody></table>';

		if ( ! empty( $subject['data_fields'] ) ) {
			echo '<p><strong>' . esc_html__( 'Найденные виды данных:', 'wp-consent-manager' ) . '</strong> ' . esc_html( implode( ', ', $subject['data_fields'] ) ) . '</p>';
		}

		if ( ! empty( $subject['lead_matches'] ) ) {
			echo '<h3>' . esc_html__( 'Заявки lead', 'wp-consent-manager' ) . '</h3><ul>';

			foreach ( $subject['lead_matches'] as $lead ) {
				printf(
					'<li>ID %1$d — %2$s — %3$s</li>',
					(int) $lead['id'],
					esc_html( (string) $lead['name'] ),
					esc_html( (string) $lead['status'] )
				);
			}

			echo '</ul>';
		}

		if ( ! empty( $subject['extra_tables'] ) ) {
			echo '<h3>' . esc_html__( 'Найдено в таблицах заявок', 'wp-consent-manager' ) . '</h3><ul>';

			foreach ( $subject['extra_tables'] as $row ) {
				printf( '<li><code>%s</code> — %d</li>', esc_html( (string) $row['table'] ), (int) $row['rows'] );
			}

			echo '</ul>';
		}

		if ( ! WCM_Purge::has_subject( $subject ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Совпадающие записи не найдены. Уничтожение не запускалось.', 'wp-consent-manager' ) . '</p></div></div>';

			return;
		}

		if ( count( (array) ( $subject['lead_ids'] ?? array() ) ) > 1 ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Найдено несколько заявок. Для исключения удаления чужой записи выполните поиск по точному ID заявки в формате lead:123.', 'wp-consent-manager' ) . '</p></div></div>';

			return;
		}

		echo '<h2>' . esc_html__( 'Уничтожить сейчас', 'wp-consent-manager' ) . '</h2><form method="post">';
		wp_nonce_field( 'wcm_admin' );
		echo '<input type="hidden" name="wcm_action" value="purge">';
		echo '<input type="hidden" name="wcm_page" value="wcm-purge">';
		echo '<input type="hidden" name="purge_query" value="' . esc_attr( $query ) . '">';
		echo '<table class="form-table">';
		self::select(
			'purge_reason',
			__( 'Основание', 'wp-consent-manager' ),
			array_merge( array( '' => __( '— выберите основание —', 'wp-consent-manager' ) ), WCM_Acts::reason_options() ),
			''
		);
		self::field( 'purge_reason_other', __( 'Иное основание', 'wp-consent-manager' ), '', 'text', __( 'Заполните, если выбрано «Иное основание».', 'wp-consent-manager' ) );
		self::field( 'purge_reference', __( 'Реквизиты приказа или обращения', 'wp-consent-manager' ), '', 'text', __( 'При наличии; если отсутствуют, в Акте останется строка для заполнения.', 'wp-consent-manager' ) );
		self::select(
			'purge_category',
			__( 'Категория субъектов', 'wp-consent-manager' ),
			array_merge( array( '' => __( '— выберите категорию —', 'wp-consent-manager' ) ), WCM_Acts::subject_category_options() ),
			''
		);
		self::field( 'purge_category_other', __( 'Иная категория субъектов', 'wp-consent-manager' ), '', 'text', __( 'Заполните, если выбрана «Иная категория».', 'wp-consent-manager' ) );
		self::select(
			'purge_method',
			__( 'Способ уничтожения', 'wp-consent-manager' ),
			array_merge( array( '' => __( '— выберите способ —', 'wp-consent-manager' ) ), WCM_Acts::destruction_method_options() ),
			''
		);
		self::field( 'purge_method_other', __( 'Иной способ уничтожения', 'wp-consent-manager' ), '', 'text', __( 'Заполните, если выбран «Иной способ».', 'wp-consent-manager' ) );
		self::field( 'purge_confirm', __( 'Подтверждение', 'wp-consent-manager' ), '', 'text', __( 'Введите слово УНИЧТОЖИТЬ.', 'wp-consent-manager' ) );
		echo '</table>';
		submit_button( __( 'Уничтожить', 'wp-consent-manager' ), 'delete' );
		echo '</form></div>';
	}

	/**
	 * Список Актов.
	 */
	public static function page_acts(): void {
		$acts = WCM_Acts::all();

		echo '<div class="wrap wcm-admin"><h1>' . esc_html__( 'Акты об уничтожении', 'wp-consent-manager' ) . '</h1>';
		echo '<table class="widefat striped"><thead><tr><th>ID</th><th>' . esc_html__( 'Номер', 'wp-consent-manager' ) . '</th><th>' . esc_html__( 'Дата', 'wp-consent-manager' ) . '</th><th>' . esc_html__( 'Основание', 'wp-consent-manager' ) . '</th><th>' . esc_html__( 'Статус', 'wp-consent-manager' ) . '</th><th>' . esc_html__( 'Действия', 'wp-consent-manager' ) . '</th></tr></thead><tbody>';

		foreach ( $acts as $act ) {
			$status_labels = array(
				'completed' => __( 'Завершён', 'wp-consent-manager' ),
				'partial'   => __( 'Требуется ручная обработка или проверка', 'wp-consent-manager' ),
				'pending'   => __( 'Не завершён', 'wp-consent-manager' ),
			);

			printf(
				'<tr><td>%d</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td><a class="button" target="_blank" href="%s">%s</a></td></tr>',
				(int) $act->id,
				esc_html( $act->act_number ),
				esc_html( $act->created_at ),
				esc_html( WCM_Acts::reason_options()[ $act->reason ] ?? $act->reason ),
				esc_html( $status_labels[ $act->status ] ?? (string) $act->status ),
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wcm_print_act&id=' . (int) $act->id ), 'wcm_print_act' ) ),
				esc_html__( 'Открыть / печать', 'wp-consent-manager' )
			);
		}

		echo '</tbody></table></div>';
	}

	/**
	 * Инвентаризация ПДн и инструкция.
	 */
	public static function page_inventory(): void {
		$inventory = get_option( WCM_INVENTORY_OPTION, array() );

		echo '<div class="wrap wcm-admin"><h1>' . esc_html__( 'Инвентаризация мест хранения ПДн', 'wp-consent-manager' ) . '</h1>';
		echo '<p>' . esc_html__( 'Заявки WordPress типа lead обнаруживаются и удаляются автоматически. Для других таблиц заявок укажите их в инвентаризации; логи, бэкапы и данные у подрядчиков требуют настройки или ручного подтверждения.', 'wp-consent-manager' ) . '</p>';

		echo '<form method="post">';
		wp_nonce_field( 'wcm_admin' );
		echo '<input type="hidden" name="wcm_action" value="save_settings">';
		echo '<input type="hidden" name="wcm_tab" value="inventory">';
		echo '<input type="hidden" name="wcm_page" value="wcm-inventory">';

		echo '<table class="form-table">';
		self::field( 'revision_date', __( 'Дата ревизии', 'wp-consent-manager' ), (string) ( $inventory['revision_date'] ?? '' ), 'date' );
		self::field( 'revision_author', __( 'Кто провёл ревизию', 'wp-consent-manager' ), (string) ( $inventory['revision_author'] ?? '' ) );
		echo '</table>';

		echo '<h3>' . esc_html__( 'Таблицы заявок (где лежат ПДн)', 'wp-consent-manager' ) . '</h3>';

		$lines = array();

		foreach ( (array) ( $inventory['order_tables'] ?? array() ) as $spec ) {
			$table = (string) ( $spec['table'] ?? '' );

			if ( '' !== $table ) {
				$lines[] = $table . ':' . implode( ',', (array) ( $spec['columns'] ?? array() ) );
			}
		}

		self::textarea( 'order_tables', __( 'По одной строке: имя_таблицы:колонка1,колонка2', 'wp-consent-manager' ), implode( "\n", $lines ), __( 'Например: wp_my_orders:name,email,phone', 'wp-consent-manager' ) );

		echo '<h3>' . esc_html__( 'Логи с ПДн', 'wp-consent-manager' ) . '</h3>';
		self::textarea( 'log_paths', __( 'Пути к файлам логов (по одному на строку)', 'wp-consent-manager' ), implode( "\n", (array) ( $inventory['log_paths'] ?? array() ) ) );

		echo '<h3>' . esc_html__( 'Бэкапы и третьи лица', 'wp-consent-manager' ) . '</h3>';
		self::textarea( 'backup_notes', __( 'Где бэкапы, срок ротации, как запросить удаление', 'wp-consent-manager' ), (string) ( $inventory['backup_notes'] ?? '' ) );
		self::textarea( 'third_parties', __( 'Подрядчики: название, реквизиты, договор, срок', 'wp-consent-manager' ), (string) ( $inventory['third_parties_text'] ?? '' ) );

		submit_button();
		echo '</form>';

		echo '<h2>' . esc_html__( 'Инструкция по полному уничтожению', 'wp-consent-manager' ) . '</h2>';
		echo '<div class="wcm-instruction">' . wp_kses_post( self::build_instruction() ) . '</div></div>';
	}

	/**
	 * Профиль и журнал действий.
	 */
	public static function page_tools(): void {
		$log     = WCM_Audit::recent( 100 );
		$profile = array();

		foreach ( array( 'cookie_version', 'cookie_version_date', 'cookie_retention_days', 'banner_title', 'banner_text', 'allowed_versions', 'policy_version', 'policy_version_date', 'consent_version', 'consent_version_date', 'offer_version', 'offer_version_date', 'retention_days', 'act_number_prefix' ) as $key ) {
			$profile[ $key ] = WCM_Legal_Data::get( $key );
		}

		$profile['trackers'] = WCM_Trackers::entries();

		echo '<div class="wrap wcm-admin"><h1>' . esc_html__( 'Профиль и журнал', 'wp-consent-manager' ) . '</h1>';

		echo '<h2>' . esc_html__( 'Экспорт профиля', 'wp-consent-manager' ) . '</h2>';
		echo '<textarea rows="12" class="large-text code" readonly>' . esc_textarea( (string) wp_json_encode( $profile, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) ) . '</textarea>';
		echo '<p><em>' . esc_html__( 'Реквизиты и персональные данные в профиль не попадают.', 'wp-consent-manager' ) . '</em></p>';

		echo '<h2>' . esc_html__( 'Импорт профиля', 'wp-consent-manager' ) . '</h2><form method="post">';
		wp_nonce_field( 'wcm_admin' );
		echo '<input type="hidden" name="wcm_action" value="import_profile">';
		echo '<input type="hidden" name="wcm_page" value="wcm-tools">';
		echo '<textarea name="profile_json" rows="8" class="large-text code"></textarea>';
		submit_button( __( 'Импортировать', 'wp-consent-manager' ) );
		echo '</form>';

		echo '<h2>' . esc_html__( 'Журнал действий', 'wp-consent-manager' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr><th>ID</th><th>' . esc_html__( 'Дата', 'wp-consent-manager' ) . '</th><th>' . esc_html__( 'Действие', 'wp-consent-manager' ) . '</th><th>' . esc_html__( 'Пользователь', 'wp-consent-manager' ) . '</th><th>' . esc_html__( 'Данные', 'wp-consent-manager' ) . '</th></tr></thead><tbody>';

		foreach ( $log as $row ) {
			printf(
				'<tr><td>%d</td><td>%s</td><td>%s</td><td>%d</td><td><code>%s</code></td></tr>',
				(int) $row->id,
				esc_html( $row->created_at ),
				esc_html( $row->action ),
				(int) $row->user_id,
				esc_html( $row->data_json )
			);
		}

		echo '</tbody></table></div>';
	}

	/**
	 * Экспорт журнала согласий в CSV.
	 */
	public static function export_consents(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Недостаточно прав.', 'wp-consent-manager' ) );
		}

		check_admin_referer( 'wcm_export' );

		global $wpdb;

		$table = WCM_DB::table( 'cookie_consents' );
		$rows  = (array) $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id DESC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=wcm-consents.csv' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

		if ( ! empty( $rows ) ) {
			fputcsv( $out, array_keys( $rows[0] ), ';' );

			foreach ( $rows as $row ) {
				fputcsv( $out, $row, ';' );
			}
		}

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Печатная версия Акта.
	 */
	public static function print_act(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Недостаточно прав.', 'wp-consent-manager' ) );
		}

		check_admin_referer( 'wcm_print_act' );

		$act = WCM_Acts::get( isset( $_GET['id'] ) ? (int) $_GET['id'] : 0 );

		if ( ! $act ) {
			wp_die( esc_html__( 'Акт не найден.', 'wp-consent-manager' ) );
		}

		echo '<!DOCTYPE html><html lang="ru"><head><meta charset="utf-8"><title>' . esc_html( $act->act_number ) . '</title>';
		echo '<style>body{font:16px/1.6 Georgia,serif;max-width:800px;margin:40px auto;padding:0 20px}@media print{body{margin:0;max-width:none}}</style>';
		echo '</head><body>';
		echo wp_kses_post( $act->act_html );
		echo '<script>if(location.search.indexOf("print=1")>-1){window.print();}</script>';
		echo '</body></html>';
		exit;
	}

	/* -------------------------------- Helpers ------------------------------- */

	/**
	 * Заголовок экрана настроек и уведомления.
	 */
	private static function settings_header(): void {
		echo '<div class="wrap wcm-admin"><h1>' . esc_html__( 'Настройки согласий', 'wp-consent-manager' ) . '</h1>';

		if ( isset( $_GET['updated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Сохранено.', 'wp-consent-manager' ) . '</p></div>';
		}

		if ( ! is_ssl() && WCM_Legal_Data::get( 'https_redirect', 0 ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Сайт работает без HTTPS. Приём согласий и форм ненадёжен.', 'wp-consent-manager' ) . '</p></div>';
		}
	}

	/**
	 * Текстовое поле.
	 *
	 * @param string $name  Имя.
	 * @param string $label Подпись.
	 * @param string $value Значение.
	 * @param string $type  Тип input.
	 * @param string $help  Подсказка.
	 */
	private static function field( string $name, string $label, string $value, string $type = 'text', string $help = '' ): void {
		printf(
			'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><input type="%3$s" id="%1$s" name="%1$s" value="%4$s" class="regular-text">%5$s</td></tr>',
			esc_attr( $name ),
			esc_html( $label ),
			esc_attr( $type ),
			esc_attr( $value ),
			'' !== $help ? '<p class="description">' . esc_html( $help ) . '</p>' : ''
		);
	}

	/**
	 * Многострочное поле.
	 *
	 * @param string $name  Имя.
	 * @param string $label Подпись.
	 * @param string $value Значение.
	 * @param string $help  Подсказка.
	 */
	private static function textarea( string $name, string $label, string $value, string $help = '' ): void {
		printf(
			'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><textarea id="%1$s" name="%1$s" rows="6" class="large-text">%3$s</textarea>%4$s</td></tr>',
			esc_attr( $name ),
			esc_html( $label ),
			esc_textarea( $value ),
			'' !== $help ? '<p class="description">' . esc_html( $help ) . '</p>' : ''
		);
	}

	/**
	 * Чекбокс.
	 *
	 * @param string $name  Имя.
	 * @param string $label Подпись.
	 * @param int    $value Значение.
	 */
	private static function checkbox( string $name, string $label, int $value ): void {
		printf(
			'<tr><th scope="row">%2$s</th><td><label><input type="checkbox" name="%1$s" value="1" %3$s> %4$s</label></td></tr>',
			esc_attr( $name ),
			esc_html( $label ),
			checked( 1, $value, false ),
			esc_html__( 'включено', 'wp-consent-manager' )
		);
	}

	/**
	 * Выпадающий список.
	 *
	 * @param string $name    Имя.
	 * @param string $label   Подпись.
	 * @param array  $options Варианты.
	 * @param string $value   Текущее значение.
	 */
	private static function select( string $name, string $label, array $options, string $value ): void {
		echo '<tr><th scope="row"><label for="' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td><select id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '">';

		foreach ( $options as $key => $option ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( (string) $key ), selected( (string) $key, $value, false ), esc_html( (string) $option ) );
		}

		echo '</select></td></tr>';
	}

	/**
	 * Выбор страницы WP.
	 *
	 * @param string $name  Имя.
	 * @param string $label Подпись.
	 * @param int    $value ID страницы.
	 */
	private static function page_select( string $name, string $label, int $value ): void {
		echo '<tr><th scope="row"><label for="' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td>';

		wp_dropdown_pages(
			array(
				'name'              => $name,
				'id'                => $name,
				'selected'          => $value,
				'show_option_none'  => __( '— не выбрано —', 'wp-consent-manager' ),
				'option_none_value' => 0,
			)
		);

		echo '</td></tr>';
	}

	/**
	 * Секция трекеров.
	 */
	private static function trackers_section(): void {
		$entries             = WCM_Trackers::entries();
		$registered_trackers = WCM_Trackers::registered();
		$default_tracker     = reset( $registered_trackers );
		$default_category    = $default_tracker ? $default_tracker->default_category() : 'analytics';

		echo '<h2>' . esc_html__( 'Трекеры', 'wp-consent-manager' ) . '</h2>';
		echo '<p>' . esc_html__( 'Трекер подключается только после согласия на его категорию. Метки подтверждения (Яндекс.Вебмастер и подобные) — категория verification и работают без согласия; используйте её только для меток подтверждения.', 'wp-consent-manager' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Тип', 'wp-consent-manager' ) . '</th><th>' . esc_html__( 'Категория', 'wp-consent-manager' ) . '</th><th>' . esc_html__( 'Включён', 'wp-consent-manager' ) . '</th><th></th></tr></thead><tbody>';

		foreach ( $entries as $entry ) {
			$tracker = WCM_Trackers::get( (string) ( $entry['id'] ?? '' ) );
			$category = (string) ( $entry['category'] ?? '' );

			if ( $tracker && ! in_array( $category, array( 'analytics', 'marketing', 'verification' ), true ) ) {
				$category = $tracker->default_category();
			}

			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td><form method="post" style="display:inline">%s<input type="hidden" name="wcm_action" value="delete_tracker"><input type="hidden" name="tracker_id" value="%s"><button class="button-link delete">%s</button></form></td></tr>',
				esc_html( $tracker ? $tracker->label() : (string) ( $entry['id'] ?? '' ) ),
				esc_html( $category ),
				empty( $entry['enabled'] ) ? '—' : '✔',
				wp_nonce_field( 'wcm_admin', '_wpnonce', true, false ),
				esc_attr( (string) ( $entry['uid'] ?? '' ) ),
				esc_html__( 'Удалить', 'wp-consent-manager' )
			);
		}

		echo '</tbody></table>';

		echo '<h3>' . esc_html__( 'Добавить трекер', 'wp-consent-manager' ) . '</h3><form method="post">';
		wp_nonce_field( 'wcm_admin' );
		echo '<input type="hidden" name="wcm_action" value="save_tracker">';
		echo '<table class="form-table">';

		echo '<tr><th><label for="tracker_type">' . esc_html__( 'Тип', 'wp-consent-manager' ) . '</label></th><td><select name="tracker_type" id="tracker_type">';

		foreach ( $registered_trackers as $tracker ) {
			printf(
				'<option value="%s" data-default-category="%s">%s</option>',
				esc_attr( $tracker->id() ),
				esc_attr( $tracker->default_category() ),
				esc_html( $tracker->label() )
			);
		}

		echo '</select></td></tr>';

		echo '<tr><th><label for="wcm_category">' . esc_html__( 'Категория', 'wp-consent-manager' ) . '</label></th><td><select name="category" id="wcm_category">';

		$categories = WCM_Consent::categories();
		unset( $categories['technical'] );
		$categories['verification'] = __( 'Verification (без согласия)', 'wp-consent-manager' );

		if ( ! array_key_exists( $default_category, $categories ) ) {
			$default_category = 'analytics';
		}

		foreach ( $categories as $key => $label ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $key ), selected( $key, $default_category, false ), esc_html( $label ) );
		}

		echo '</select><script>(function(){'
			. 'var type=document.getElementById("tracker_type");'
			. 'var category=document.getElementById("wcm_category");'
			. 'if(!type||!category){return;}'
			. 'type.addEventListener("change",function(){'
			. 'var option=type.options[type.selectedIndex];'
			. 'var value=option.getAttribute("data-default-category");'
			. 'if(value){for(var i=0;i<category.options.length;i++){'
			. 'if(category.options[i].value===value){category.value=value;break;}}}'
			. '});})();</script></td></tr>';

		echo '<tr><th>' . esc_html__( 'Включён', 'wp-consent-manager' ) . '</th><td><label><input type="checkbox" name="enabled" value="1" checked></label></td></tr>';
		echo '<tr><th>' . esc_html__( 'Настройки', 'wp-consent-manager' ) . '</th><td>';
		echo '<input type="text" name="config[counter_id]" class="regular-text" placeholder="counter_id / api_key"><br>';
		echo '<label><input type="checkbox" name="config[webvisor]" value="1"> webvisor</label> ';
		echo '<label><input type="checkbox" name="config[clickmap]" value="1"> clickmap</label> ';
		echo '<label><input type="checkbox" name="config[track_links]" value="1"> track_links</label> ';
		echo '<label><input type="checkbox" name="config[accurate_bounce]" value="1"> accurate_bounce</label><br>';
		echo '<textarea name="config[code]" rows="4" class="large-text code" placeholder="HTML-код (для типа generic)"></textarea>';
		echo '</td></tr>';

		echo '</table>';
		submit_button( __( 'Сохранить трекер', 'wp-consent-manager' ) );
		echo '</form>';
	}

	/**
	 * Печатная инструкция по полному уничтожению.
	 */
	public static function build_instruction(): string {
		$inventory = get_option( WCM_INVENTORY_OPTION, array() );
		$items     = array();

		$items[] = __( 'Удаление строк из БД: выполняется плагином (таблицы cm_* и таблицы заявок из инвентаризации).', 'wp-consent-manager' );
		$items[] = __( 'Кэш: сбросьте объектный кэш (Redis/Memcached) и кэш страниц. Плагин вызывает wp_cache_flush(), если внешний кэш подключён.', 'wp-consent-manager' );
		$items[] = empty( $inventory['log_paths'] )
			? __( 'Логи: пути не заданы в инвентаризации — обработайте вручную (nginx access.log, php error_log, MySQL general log).', 'wp-consent-manager' )
			: __( 'Логи: плагин анонимизирует строки по указанным путям; недоступные файлы помечены как manual.', 'wp-consent-manager' );
		$items[] = __( 'Бэкапы: удалить командой DELETE нельзя. Запросите у хостера удаление субъекта из всех снапшотов и дождитесь истечения ротации; сохраните ответ хостера.', 'wp-consent-manager' );
		$items[] = __( 'Реплики БД: выполните удаление на репликах отдельно либо пересоздайте реплику из мастера.', 'wp-consent-manager' );
		$items[] = __( 'Теневые копии на диске: после DELETE место не перезаписывается. Требуется перезапись свободного пространства (shred/sfill на уровне ФС) — силами хостера.', 'wp-consent-manager' );
		$items[] = __( 'Третьи лица: направьте требование об удалении в CRM, сервис рассылок и аналитики; подтверждения приложите к Акту.', 'wp-consent-manager' );
		$items[] = __( 'Поисковый индекс (Elasticsearch/Sphinx): переиндексируйте затронутые документы.', 'wp-consent-manager' );

		$html = '<ol>';

		foreach ( $items as $item ) {
			$html .= '<li>' . esc_html( $item ) . '</li>';
		}

		return $html . '</ol>';
	}
}
