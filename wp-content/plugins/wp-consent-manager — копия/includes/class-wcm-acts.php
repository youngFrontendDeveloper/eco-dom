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
	 * Создать Акт и сохранить его вместе со снимком подставленных значений.
	 *
	 * @param array  $subject Данные субъекта.
	 * @param array  $report  Отчёт по драйверам.
	 * @param string $reason  Основание.
	 * @param array  $context Контекст.
	 * @return int ID акта.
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

		$ctx = array(
			'act_number'         => esc_html( $number ),
			'act_date'           => esc_html( $date ),
			'subject_fio'        => esc_html( (string) ( $subject['username'] ?? '' ) ? $subject['username'] : (string) ( $subject['key'] ?? '' ) ),
			'subject_identifier' => esc_html( (string) ( $subject['key'] ?? '' ) ),
			'deleted_data_list'  => self::report_to_list( $report ),
		);

		$html = wpautop( WCM_Placeholders::render( $template, $ctx ) );

		$snapshot = array(
			'subject'  => array(
				'key'      => (string) ( $subject['key'] ?? '' ),
				'username' => (string) ( $subject['username'] ?? '' ),
				'uid'      => (string) ( $subject['consent_uid'] ?? '' ),
			),
			'legal'    => self::legal_snapshot(),
			'context'  => $context,
			'rendered' => array_map( 'wp_strip_all_tags', $ctx ),
		);

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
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
				'status'                  => 'completed',
			),
			array( '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
		);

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
			'done'    => __( 'уничтожено', 'wp-consent-manager' ),
			'manual'  => __( 'требует ручного уничтожения', 'wp-consent-manager' ),
			'pending' => __( 'в очереди', 'wp-consent-manager' ),
		);

		$driver_labels = array();

		foreach ( WCM_Purge::drivers() as $driver ) {
			$driver_labels[ $driver->id() ] = $driver->label();
		}

		$items = array();

		foreach ( $report as $driver_id => $result ) {
			$status  = (string) ( $result['status'] ?? 'pending' );
			$message = (string) ( $result['message'] ?? '' );
			$label   = $driver_labels[ $driver_id ] ?? $driver_id;

			$items[] = sprintf(
				'<li><strong>%s</strong> — %s. %s</li>',
				esc_html( $label ),
				esc_html( $labels[ $status ] ?? $status ),
				esc_html( $message )
			);
		}

		return '<ul>' . implode( '', $items ) . '</ul>';
	}

	/**
	 * Шаблон Акта по умолчанию, если страница не выбрана.
	 */
	public static function fallback_template(): string {
		return '<h2>АКТ № {{act_number}} об уничтожении персональных данных</h2>'
			. '<p>Дата составления: {{act_date}}</p>'
			. '<p>Оператор: {{org_name}}, адрес: {{org_address}}, e-mail: {{org_email}}, телефон: {{org_phone}}.</p>'
			. '<p>Субъект персональных данных: {{subject_fio}} (идентификатор: {{subject_identifier}}).</p>'
			. '<p>В результате уничтожения персональных данных выполнены следующие действия:</p>'
			. '{{deleted_data_list}}'
			. '<p>Ответственный за организацию обработки персональных данных: {{dpo_name}}.</p>';
	}
}
