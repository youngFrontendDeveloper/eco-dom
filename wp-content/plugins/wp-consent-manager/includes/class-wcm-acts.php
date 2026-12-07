<?php
/**
 * Акты об уничтожении персональных данных.
 *
 * @package WP_Consent_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Формирование и хранение Актов.
 */
class WCM_Acts {

	/**
	 * Допустимые основания уничтожения.
	 */
	public static function reason_options(): array {
		return array(
			'subject_request'     => __( 'Требование субъекта персональных данных', 'wp-consent-manager' ),
			'authority_request'   => __( 'Требование уполномоченного органа или суда', 'wp-consent-manager' ),
			'retention_expired'   => __( 'Истечение срока хранения', 'wp-consent-manager' ),
			'purpose_achieved'    => __( 'Достижение цели обработки', 'wp-consent-manager' ),
			'employment_ended'    => __( 'Увольнение сотрудника или завершение работы с клиентом', 'wp-consent-manager' ),
			'consent_withdrawn'   => __( 'Отзыв согласия субъекта персональных данных', 'wp-consent-manager' ),
			'unlawful_processing' => __( 'Выявление неправомерной обработки', 'wp-consent-manager' ),
			'other'               => __( 'Иное основание', 'wp-consent-manager' ),
		);
	}

	/**
	 * Категории субъектов для формы уничтожения.
	 */
	public static function subject_category_options(): array {
		return array(
			'clients'         => __( 'Клиенты и потенциальные клиенты', 'wp-consent-manager' ),
			'site_applicants' => __( 'Лица, направившие заявку через сайт', 'wp-consent-manager' ),
			'employees'       => __( 'Работники', 'wp-consent-manager' ),
			'counterparties'  => __( 'Представители контрагентов', 'wp-consent-manager' ),
			'other'           => __( 'Иная категория', 'wp-consent-manager' ),
		);
	}

	/**
	 * Допустимые способы уничтожения.
	 */
	public static function destruction_method_options(): array {
		return array(
			'database_delete'  => __( 'Удаление записей из базы данных и связанных метаданных', 'wp-consent-manager' ),
			'software_erase'   => __( 'Программное стирание', 'wp-consent-manager' ),
			'shredder'         => __( 'Измельчение в шредере', 'wp-consent-manager' ),
			'burning'          => __( 'Сжигание', 'wp-consent-manager' ),
			'physical_destroy' => __( 'Физическое уничтожение носителя', 'wp-consent-manager' ),
			'other'            => __( 'Иной способ', 'wp-consent-manager' ),
		);
	}

	/**
	 * Создать Акт и сохранить его вместе со снимком подставленных значений.
	 *
	 * @param array  $subject Данные субъекта.
	 * @param array  $report  Отчёт по драйверам.
	 * @param string $reason  Основание.
	 * @param array  $context Контекст.
	 * @return int ID акта.
	 * @throws RuntimeException Если не удалось сохранить Акт.
	 */
	public static function create( array $subject, array $report, string $reason, array $context = array() ): int {
		global $wpdb;

		$counter = (int) WCM_Legal_Data::get( 'act_counter', 0 ) + 1;

		WCM_Legal_Data::set( array( 'act_counter' => $counter ) );

		$prefix = (string) WCM_Legal_Data::get( 'act_number_prefix', 'АКТ-УНИЧТ-' );
		$number = $prefix . str_pad( (string) $counter, 4, '0', STR_PAD_LEFT );
		$date   = date_i18n( 'd.m.Y' );

		$page_id  = (int) WCM_Legal_Data::get( 'act_page_id', 0 );
		$template = $page_id ? (string) get_post_field( 'post_content', $page_id ) : self::fallback_template();

		if ( '' === trim( $template ) ) {
			$template = self::fallback_template();
		}

		$reason_options   = self::reason_options();
		$category_options = self::subject_category_options();
		$method_options   = self::destruction_method_options();
		$reference        = trim( (string) ( $context['request_reference'] ?? '' ) );
		$reason_label     = (string) ( $context['reason_label'] ?? ( $reason_options[ $reason ] ?? '' ) );
		$category_label   = (string) ( $context['subject_category_label'] ?? ( $category_options[ (string) ( $context['subject_category'] ?? '' ) ] ?? '' ) );
		$method_label     = (string) ( $context['destruction_method_label'] ?? ( $method_options[ (string) ( $context['destruction_method'] ?? '' ) ] ?? '' ) );
		$subject_name     = (string) ( $subject['display_name'] ?? '' );
		$subject_id       = trim( (string) ( $subject['key'] ?? '' ) );
		$category_value   = $category_label;
		$method_value     = $method_label;
		$site_name        = (string) WCM_Legal_Data::get( 'site_name' );

		if ( '' === $subject_name ) {
			$subject_name = '____________________________';
		}

		if ( '' === $subject_id ) {
			$subject_id = '____________________________';
		}

		if ( '' === $reason_label ) {
			$reason_label = '____________________________';
		}

		if ( '' === $reference ) {
			$reference = '____________________________';
		}

		if ( 'other' === (string) ( $context['subject_category'] ?? '' ) && '' !== trim( (string) ( $context['subject_category_other'] ?? '' ) ) ) {
			$category_value = (string) $context['subject_category_other'];
		}

		if ( '' === $category_value ) {
			$category_value = '____________________________';
		}

		if ( 'other' === (string) ( $context['destruction_method'] ?? '' ) && '' !== trim( (string) ( $context['destruction_method_other'] ?? '' ) ) ) {
			$method_value = (string) $context['destruction_method_other'];
		}

		if ( '' === $method_value ) {
			$method_value = '____________________________';
		}

		if ( '' === $site_name ) {
			$site_name = '____________________________';
		}

		/* translators: %s: site name. */
		$data_system = sprintf( __( 'База данных сайта %s', 'wp-consent-manager' ), $site_name );

		$ctx = array(
			'act_number'         => esc_html( $number ),
			'act_date'           => esc_html( $date ),
			'subject_fio'        => esc_html( $subject_name ),
			'subject_identifier' => esc_html( $subject_id ),
			'act_reason'         => esc_html( $reason_label ),
			'request_reference'  => esc_html( $reference ),
			'subject_category'   => esc_html( $category_value ),
			'destruction_method' => esc_html( $method_value ),
			'data_system'        => esc_html( $data_system ),
			'deleted_data_list'  => self::data_fields_to_list( (array) ( $subject['data_fields'] ?? array() ) ),
			'purge_results'      => self::report_to_list( $report ),
		);

		$html = wpautop( WCM_Placeholders::render( $template, $ctx ) );

		$snapshot = array(
			'subject'  => array(
				'key_hash' => hash( 'sha256', (string) ( $subject['key'] ?? '' ) ),
				'uid_hash' => hash( 'sha256', (string) ( $subject['consent_uid'] ?? '' ) ),
			),
			'legal'    => self::legal_snapshot(),
			'context'  => $context,
			'rendered' => array_map( 'wp_strip_all_tags', $ctx ),
		);

		$statuses = wp_list_pluck( $report, 'status' );
		$status   = count( array_diff( $statuses, array( 'done', 'not_found' ) ) ) > 0 ? 'partial' : 'completed';

		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			WCM_DB::table( 'deletion_acts' ),
			array(
				'act_number'              => $number,
				'subject_user_id'         => (int) ( $subject['user_id'] ?? 0 ),
				'subject_identifier_hash' => hash( 'sha256', (string) ( $subject['key'] ?? '' ) ),
				'subject_snapshot_json'   => (string) wp_json_encode( $snapshot, JSON_UNESCAPED_UNICODE ),
				'reason'                  => substr( $reason, 0, 32 ),
				'requested_by'            => get_current_user_id(),
				'purge_report_json'       => (string) wp_json_encode( $report, JSON_UNESCAPED_UNICODE ),
				'act_html'                => $html,
				'created_at'              => WCM_DB::now(),
				'status'                  => $status,
			),
			array( '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
		);

		if ( false === $inserted || (int) $wpdb->insert_id < 1 ) {
			$error = $wpdb->last_error;

			if ( '' === $error ) {
				$error = __( 'Не удалось сохранить Акт об уничтожении.', 'wp-consent-manager' );
			}

			throw new RuntimeException( $error );
		}

		$act_id = (int) $wpdb->insert_id;

		WCM_Audit::log(
			'act_created',
			array(
				'number' => $number,
				'reason' => $reason,
			),
			$act_id
		);

		return $act_id;
	}

	/**
	 * Акт по ID.
	 *
	 * @param int $id ID.
	 */
	public static function get( int $id ): ?object {
		global $wpdb;

		$table = WCM_DB::table( 'deletion_acts' );

		return $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Последние Акты.
	 *
	 * @param int $limit Количество.
	 */
	public static function all( int $limit = 200 ): array {
		global $wpdb;

		$table = WCM_DB::table( 'deletion_acts' );

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Снимок реквизитов на момент составления Акта.
	 */
	public static function legal_snapshot(): array {
		$keys = array( 'org_name', 'director', 'org_requisites', 'org_phone', 'org_email', 'org_address', 'dpo_name', 'rkn_number', 'site_name' );
		$out  = array();

		foreach ( $keys as $key ) {
			$out[ $key ] = (string) WCM_Legal_Data::display( $key );
		}

		return $out;
	}

	/**
	 * HTML-список результатов по драйверам.
	 *
	 * @param array $report Отчёт.
	 */
	public static function report_to_list( array $report ): string {
		$labels = array(
			'done'      => __( 'уничтожено', 'wp-consent-manager' ),
			'not_found' => __( 'совпадений не найдено', 'wp-consent-manager' ),
			'manual'    => __( 'требуется ручная обработка', 'wp-consent-manager' ),
			'pending'   => __( 'не уничтожено', 'wp-consent-manager' ),
			'partial'   => __( 'уничтожено частично', 'wp-consent-manager' ),
		);

		$driver_labels = array();

		foreach ( WCM_Purge::drivers() as $driver ) {
			$driver_labels[ $driver->id() ] = $driver->label();
		}

		$items = array();

		foreach ( $report as $driver_id => $result ) {
			$status  = (string) ( $result['status'] ?? 'pending' );
			$label   = $driver_labels[ $driver_id ] ?? $driver_id;
			$status_text = $labels[ $status ] ?? __( 'не подтверждено', 'wp-consent-manager' );

			if ( 'cache' === $driver_id && 'done' === $status ) {
				$status_text = __( 'кэш очищен', 'wp-consent-manager' );
			}

			$items[] = sprintf(
				'<li><strong>%s</strong> — %s</li>',
				esc_html( $label ),
				esc_html( $status_text )
			);
		}

		return '<ul>' . implode( '', $items ) . '</ul>';
	}

	/**
	 * Сформировать список видов ПДн, найденных в записях субъекта.
	 *
	 * @param string[] $fields Список видов ПДн.
	 */
	private static function data_fields_to_list( array $fields ): string {
		$fields = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $fields ) ) ) );

		if ( empty( $fields ) ) {
			return '<p>____________________________</p>';
		}

		return '<ul><li>' . implode( '</li><li>', array_map( 'esc_html', $fields ) ) . '</li></ul>';
	}

	/**
	 * Шаблон Акта по умолчанию, если страница не выбрана.
	 */
	public static function fallback_template(): string {
		return '<h2 style="text-align:center">АКТ № {{act_number}}<br>об уничтожении персональных данных</h2>'
			. '<p>Место составления: ________________________________</p>'
			. '<p>Дата составления: {{act_date}}</p>'
			. '<p>Оператор: {{org_name}}. Реквизиты: {{org_requisites}}. Адрес: {{org_address}}. E-mail: {{org_email}}. Телефон: {{org_phone}}.</p>'
			. '<p>Руководитель: {{director}}. Ответственный за обработку ПДн: {{dpo_name}}. Номер в реестре операторов РКН: {{rkn_number}}.</p>'
			. '<p>Информационная система и место хранения: {{data_system}}.</p>'
			. '<p>Субъект персональных данных: {{subject_fio}}. Идентификатор: {{subject_identifier}}.</p>'
			. '<p>Категория субъектов: {{subject_category}}.</p>'
			. '<p>Основание уничтожения: {{act_reason}}.</p>'
			. '<p>Реквизиты приказа о создании комиссии: ________________________________.</p>'
			. '<p>Комиссия в составе председателя и двух членов: председатель — ________________________________; член комиссии — ________________________________; член комиссии — ________________________________.</p>'
			. '<p>Комиссия установила, что цель обработки персональных данных достигнута либо наступило иное указанное основание, и произвела уничтожение следующих персональных данных:</p>'
			. '{{deleted_data_list}}'
			. '<p>Результаты выполнения операций по источникам хранения:</p>'
			. '{{purge_results}}'
			. '<p>Способ уничтожения электронных данных: {{destruction_method}}.</p>'
			. '<p>Реквизиты требования или документа-основания: {{request_reference}}.</p>'
			. '<p>Председатель комиссии: ________________________________ / ________________________________</p>'
			. '<p>Член комиссии: _______________________________________ / ________________________________</p>'
			. '<p>Член комиссии: _______________________________________ / ________________________________</p>';
	}
}
