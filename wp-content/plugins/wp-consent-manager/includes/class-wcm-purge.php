<?php
/**
 * Уничтожение ПДн: реестр драйверов и пайплайн.
 *
 * @package WP_Consent_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Точка хранения ПДн, которую можно очистить (или пометить как ручную).
 */
interface WCM_Purge_Driver {

	/**
	 * Машинный id.
	 */
	public function id(): string;

	/**
	 * Название.
	 */
	public function label(): string;

	/**
	 * Можно ли очистить автоматически.
	 */
	public function is_available(): bool;

	/**
	 * Что делает драйвер.
	 */
	public function describe(): string;

	/**
	 * Очистка данных субъекта.
	 *
	 * @param array $subject Данные субъекта.
	 * @throws RuntimeException Если удаление строк из БД завершилось ошибкой.
	 * @return array{status:string,message:string}
	 */
	public function purge_for_subject( array $subject ): array;
}

/**
 * Реестр драйверов и полный пайплайн уничтожения.
 */
class WCM_Purge {

	/**
	 * Драйверы.
	 *
	 * @var array<string,WCM_Purge_Driver>
	 */
	private static array $drivers = array();

	/**
	 * Хуки.
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register_drivers' ), 25 );
	}

	/**
	 * Регистрация драйверов.
	 */
	public static function register_drivers(): void {
		$list = apply_filters(
			'wcm_purge_drivers',
			array(
				new WCM_Purge_Driver_DB(),
				new WCM_Purge_Driver_Leads(),
				new WCM_Purge_Driver_Cache(),
				new WCM_Purge_Driver_Logs(),
				new WCM_Purge_Driver_Manual( 'backups', __( 'Резервные копии', 'wp-consent-manager' ) ),
				new WCM_Purge_Driver_Manual( 'third_parties', __( 'Третьи лица (CRM, рассылки, аналитика)', 'wp-consent-manager' ) ),
				new WCM_Purge_Driver_Manual( 'replicas', __( 'Реплики БД и теневые копии', 'wp-consent-manager' ) ),
			)
		);

		foreach ( $list as $driver ) {
			if ( $driver instanceof WCM_Purge_Driver ) {
				self::$drivers[ $driver->id() ] = $driver;
			}
		}
	}

	/**
	 * Драйверы.
	 */
	public static function drivers(): array {
		return self::$drivers;
	}

	/**
	 * Поиск субъекта по email/телефону/логину/UUID/ID заказа.
	 *
	 * @param string $query Запрос.
	 * @throws RuntimeException Если чтение связанных данных из БД завершилось ошибкой.
	 */
	public static function find_subject( string $query ): array {
		global $wpdb;

		$query = trim( $query );
		$data  = array(
			'key'          => $query,
			'user_id'      => 0,
			'username'     => '',
			'email'        => '',
			'phone'        => '',
			'display_name' => '',
			'consent_uid'  => '',
			'consent_uids' => array(),
			'consent_record_ids' => array(),
			'order_ids'    => array(),
			'records'      => array(),
			'extra_tables' => array(),
			'lead_ids'     => array(),
			'lead_matches' => array(),
			'lead_fingerprints' => array(),
			'data_fields'  => array(),
			'related_tables' => array(),
		);

		if ( WCM_Request::is_uuid( $query ) ) {
			$data['consent_uid'] = $query;
			$data['consent_uids'][] = $query;
		}

		if ( is_email( $query ) ) {
			$data['email'] = $query;
		}

		$user = get_user_by( 'email', $query );

		if ( ! $user ) {
			$user = get_user_by( 'login', $query );
		}

		if ( $user ) {
			$data['user_id']  = (int) $user->ID;
			$data['username'] = $user->user_login;
			$data['email']    = $user->user_email;
			$data['display_name'] = sanitize_text_field( $user->display_name );
			$stored_uid = (string) get_user_meta( $data['user_id'], 'wcm_consent_uid', true );

			if ( WCM_Request::is_uuid( $stored_uid ) ) {
				$data['consent_uids'][] = $stored_uid;

				if ( '' === $data['consent_uid'] ) {
					$data['consent_uid'] = $stored_uid;
				}
			}
		}

		$table = WCM_DB::table( 'form_consents' );
		$where  = array();
		$params = array();

		if ( '' !== $data['consent_uid'] ) {
			$where[]  = 'consent_uid = %s';
			$params[] = $data['consent_uid'];
		}

		if ( '' !== $query ) {
			$where[]  = 'order_id = %s';
			$params[] = $query;
		}

		if ( '' !== $data['username'] ) {
			$where[]  = 'username = %s';
			$params[] = $data['username'];
		}

		if ( $data['user_id'] > 0 ) {
			$where[]  = 'user_id = %d';
			$params[] = $data['user_id'];
		}

		$rows = array();

		if ( ! empty( $where ) ) {
			$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE " . implode( ' OR ', $where ) . ' ORDER BY id DESC', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$params
				)
			);

			if ( '' !== $wpdb->last_error ) {
				throw new RuntimeException( $wpdb->last_error );
			}
		}

		foreach ( $rows as $row ) {
			if ( isset( $row->id ) && (int) $row->id > 0 ) {
				$data['consent_record_ids'][] = (int) $row->id;
			}

			if ( $row->consent_uid && ! $data['consent_uid'] ) {
				$data['consent_uid'] = $row->consent_uid;
			}

			if ( $row->consent_uid ) {
				$data['consent_uids'][] = (string) $row->consent_uid;
			}

			if ( $row->order_id ) {
				$data['order_ids'][] = $row->order_id;
			}
		}

		$data['records'] = $rows;
		$data['consent_record_ids'] = array_values( array_unique( $data['consent_record_ids'] ) );
		$data['consent_uids']        = array_values( array_unique( array_filter( $data['consent_uids'] ) ) );

		if ( ! empty( $rows ) ) {
			$data['data_fields'][] = __( 'Сведения о согласии на обработку персональных данных', 'wp-consent-manager' );

			foreach ( $rows as $row ) {
				if ( ! empty( $row->ip ) || ! empty( $row->user_agent ) || ! empty( $row->page_url ) ) {
					$data['data_fields'][] = __( 'IP-адрес, сведения о браузере и URL страницы', 'wp-consent-manager' );
					break;
				}
			}
		}

		$lead_posts = self::find_lead_posts( $query );

		foreach ( $lead_posts as $lead ) {
			$id = (int) $lead->ID;
			$data['lead_ids'][] = $id;
			$data['lead_matches'][] = array(
				'id'     => $id,
				'status' => (string) $lead->post_status,
				'name'   => self::lead_name( $lead ),
			);
			$data['lead_fingerprints'][ (string) $id ] = hash( 'sha256', (string) $lead->post_title . "\0" . (string) $lead->post_content );
			$data['data_fields'] = array_merge( $data['data_fields'], self::lead_data_fields( $lead ) );

			if ( 1 === count( $lead_posts ) ) {
				$data['display_name'] = self::lead_name( $lead );
				$data['phone']        = self::lead_phone( $lead );
			}
		}

		$data['lead_ids'] = array_values( array_unique( $data['lead_ids'] ) );

		if ( ! empty( $data['lead_ids'] ) ) {
			$placeholders = implode( ', ', array_fill( 0, count( $data['lead_ids'] ), '%s' ) );
			$order_ids    = array_map( 'strval', $data['lead_ids'] );
			$linked_rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE order_id IN ({$placeholders}) ORDER BY id DESC",
					$order_ids
				)
			);

			if ( '' !== $wpdb->last_error ) {
				throw new RuntimeException( $wpdb->last_error );
			}

			$known_ids = array_flip( $data['consent_record_ids'] );
			$new_rows  = array();

			foreach ( $linked_rows as $row ) {
				if ( isset( $row->id ) && isset( $known_ids[ (int) $row->id ] ) ) {
					continue;
				}

				$new_rows[] = $row;

				if ( isset( $row->id ) && (int) $row->id > 0 ) {
					$data['consent_record_ids'][] = (int) $row->id;
					$known_ids[ (int) $row->id ] = true;
				}

				if ( ! empty( $row->consent_uid ) ) {
					$data['consent_uids'][] = (string) $row->consent_uid;

					if ( '' === $data['consent_uid'] ) {
						$data['consent_uid'] = (string) $row->consent_uid;
					}
				}

				if ( ! empty( $row->order_id ) ) {
					$data['order_ids'][] = (string) $row->order_id;
				}
			}

			if ( ! empty( $new_rows ) ) {
				$data['records'] = array_merge( $data['records'], $new_rows );
				$data['data_fields'][] = __( 'Сведения о согласии на обработку персональных данных', 'wp-consent-manager' );

				foreach ( $new_rows as $row ) {
					if ( ! empty( $row->ip ) || ! empty( $row->user_agent ) || ! empty( $row->page_url ) ) {
						$data['data_fields'][] = __( 'IP-адрес, сведения о браузере и URL страницы', 'wp-consent-manager' );
						break;
					}
				}
			}
		}

		$data['consent_record_ids'] = array_values( array_unique( $data['consent_record_ids'] ) );
		$data['consent_uids']        = array_values( array_unique( array_filter( $data['consent_uids'] ) ) );

		foreach ( array( 'cookie_consents', 'analytics_data' ) as $short ) {
			$count = self::count_related_rows( $short, $data['consent_uids'], $data['user_id'] );

			if ( $count > 0 ) {
				$data['related_tables'][] = array(
					'table' => WCM_DB::table( $short ),
					'rows'  => $count,
				);
				$data['data_fields'][] = 'cookie_consents' === $short
					? __( 'Настройки cookies и технические сведения о согласии', 'wp-consent-manager' )
					: __( 'Сведения аналитики, связанные с субъектом', 'wp-consent-manager' );
			}
		}

		// Таблицы заявок из инвентаризации.
		$inventory = get_option( WCM_INVENTORY_OPTION, array() );

		foreach ( (array) ( $inventory['order_tables'] ?? array() ) as $spec ) {
			$table_name = (string) ( $spec['table'] ?? '' );
			$columns    = array_filter( (array) ( $spec['columns'] ?? array() ) );

			if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $table_name ) || empty( $columns ) ) {
				continue;
			}

			$where  = array();
			$params = array();

			foreach ( $columns as $column ) {
				if ( ! preg_match( '/^[A-Za-z0-9_]+$/', (string) $column ) ) {
					continue;
				}

				$where[]  = "`{$column}` = %s";
				$params[] = $query;
			}

			if ( empty( $where ) ) {
				continue;
			}

			$sql   = "SELECT COUNT(*) FROM `{$table_name}` WHERE " . implode( ' OR ', $where );
			$count = (int) $wpdb->get_var( $wpdb->prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery

			if ( '' !== $wpdb->last_error ) {
				throw new RuntimeException( $wpdb->last_error );
			}

			if ( $count > 0 ) {
				$data['extra_tables'][] = array(
					'table' => $table_name,
					'rows'  => $count,
				);
				$data['data_fields'][] = sprintf(
					/* translators: %s: table name */
					__( 'Данные из таблицы %s', 'wp-consent-manager' ),
					$table_name
				);
			}
		}

		$data['data_fields'] = array_values( array_unique( array_filter( $data['data_fields'] ) ) );

		return $data;
	}

	/**
	 * Проверить, найден ли хотя бы один источник данных субъекта.
	 *
	 * @param array $subject Данные субъекта.
	 */
	public static function has_subject( array $subject ): bool {
		return ! empty( $subject['user_id'] )
			|| ! empty( $subject['consent_uid'] )
			|| ! empty( $subject['records'] )
			|| ! empty( $subject['lead_ids'] )
			|| ! empty( $subject['extra_tables'] )
			|| ! empty( $subject['related_tables'] );
	}

	/**
	 * Найти заявки CPT lead по ID, телефону, email или тексту имени.
	 *
	 * @param string $query Запрос поиска.
	 * @return array<int,object>
	 * @throws RuntimeException Если поиск заявки завершился ошибкой.
	 */
	private static function find_lead_posts( string $query ): array {
		global $wpdb;

		$query = trim( $query );

		if ( '' === $query || ! post_type_exists( 'lead' ) ) {
			return array();
		}

		$select = "SELECT ID, post_title, post_content, post_status FROM {$wpdb->posts} WHERE post_type = 'lead'";
		$rows   = array();

		if ( preg_match( '/^lead:(\d+)$/i', $query, $matches ) ) {
			$id  = (int) $matches[1];
			$row = $wpdb->get_row( $wpdb->prepare( $select . ' AND ID = %d', $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			if ( '' !== $wpdb->last_error ) {
				throw new RuntimeException( $wpdb->last_error );
			}

			return $row ? array( $row ) : array();
		}

		$digits = preg_replace( '/\D+/', '', $query );

		if ( strlen( $digits ) >= 10 ) {
			$suffix  = substr( $digits, -6 );
			$pattern = '%' . implode( '%', str_split( $suffix ) ) . '%';
			$rows   = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( $select . ' AND post_title LIKE %s ORDER BY ID DESC LIMIT 200', $pattern ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);

			if ( '' !== $wpdb->last_error ) {
				throw new RuntimeException( $wpdb->last_error );
			}

			return array_values(
				array_filter(
					$rows,
					static function ( $row ) use ( $digits ) {
						$stored = preg_replace( '/\D+/', '', (string) $row->post_title );

						return strlen( $stored ) >= 10
							&& substr( $stored, -10 ) === substr( $digits, -10 );
					}
				)
			);
		}

		$like = '%' . $wpdb->esc_like( $query ) . '%';
		$sql  = $select . ' AND (post_title LIKE %s OR post_content LIKE %s) ORDER BY ID DESC LIMIT 200';

		if ( is_email( $query ) ) {
			$sql = $select . ' AND post_content LIKE %s ORDER BY ID DESC LIMIT 200';

			$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( $sql, $like ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);

			if ( '' !== $wpdb->last_error ) {
				throw new RuntimeException( $wpdb->last_error );
			}

			return $rows;
		}

		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( $sql, $like, $like ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		if ( '' !== $wpdb->last_error ) {
			throw new RuntimeException( $wpdb->last_error );
		}

		return $rows;
	}

	/**
	 * Выделить виды данных из содержания заявки, не сохраняя их значения в Акте.
	 *
	 * @param object $lead Запись заявки.
	 * @return string[]
	 */
	private static function lead_data_fields( object $lead ): array {
		$content = (string) $lead->post_content;
		$fields  = array(
			__( 'ФИО', 'wp-consent-manager' ),
			__( 'номер телефона', 'wp-consent-manager' ),
		);

		if ( preg_match( '/^E-mail\s*:/mi', $content ) ) {
			$fields[] = __( 'адрес электронной почты', 'wp-consent-manager' );
		}

		if ( preg_match( '/^Куда выслать расчёт\s*:/mi', $content ) ) {
			$fields[] = __( 'контакт в мессенджере', 'wp-consent-manager' );
		}

		$marker = '— Ответы калькулятора —';

		if ( false !== strpos( $content, $marker ) && '' !== trim( substr( $content, strpos( $content, $marker ) + strlen( $marker ) ) ) ) {
			$fields[] = __( 'ответы и сведения из анкеты калькулятора', 'wp-consent-manager' );
		}

		if ( preg_match( '/^Согласие на обработку/mi', $content ) ) {
			$fields[] = __( 'отметка о согласии на обработку ПДн', 'wp-consent-manager' );
		}

		return $fields;
	}

	/**
	 * Извлечь отображаемое имя субъекта из заявки.
	 *
	 * @param object $lead Запись заявки.
	 */
	private static function lead_name( object $lead ): string {
		if ( preg_match( '/^Имя\s*:\s*(.+)$/mi', (string) $lead->post_content, $matches ) ) {
			return sanitize_text_field( trim( $matches[1] ) );
		}

		$parts = explode( ',', (string) $lead->post_title, 2 );

		return sanitize_text_field( trim( $parts[0] ) );
	}

	/**
	 * Извлечь телефон из заявки.
	 *
	 * @param object $lead Запись заявки.
	 */
	private static function lead_phone( object $lead ): string {
		if ( preg_match( '/^Телефон\s*:\s*(.+)$/mi', (string) $lead->post_content, $matches ) ) {
			return sanitize_text_field( trim( $matches[1] ) );
		}

		$parts = explode( ',', (string) $lead->post_title, 2 );

		return isset( $parts[1] ) ? sanitize_text_field( trim( $parts[1] ) ) : '';
	}

	/**
	 * Подсчитать связанные строки плагина по UUID согласия и ID пользователя.
	 *
	 * @param string $short   Краткое имя таблицы.
	 * @param array  $uids    UUID согласий.
	 * @param int    $user_id ID пользователя.
	 * @throws RuntimeException Если подсчёт строк завершился ошибкой.
	 */
	private static function count_related_rows( string $short, array $uids, int $user_id ): int {
		global $wpdb;

		$where  = array();
		$params = array();

		foreach ( array_unique( array_filter( $uids ) ) as $uid ) {
			$where[]  = 'consent_uid = %s';
			$params[] = $uid;
		}

		if ( $user_id > 0 ) {
			$where[]  = 'user_id = %d';
			$params[] = $user_id;
		}

		if ( empty( $where ) ) {
			return 0;
		}

		$table = WCM_DB::table( $short );

		$count = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE " . implode( ' OR ', $where ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$params
			)
		);

		if ( '' !== $wpdb->last_error ) {
			throw new RuntimeException( $wpdb->last_error );
		}

		return $count;
	}

	/**
	 * Полный пайплайн уничтожения с формированием Акта.
	 *
	 * @param array  $subject Данные субъекта.
	 * @param string $reason  Основание.
	 * @param array  $context Дополнительный контекст.
	 * @throws RuntimeException Если Акт не удалось сохранить.
	 */
	public static function destroy( array $subject, string $reason, array $context = array() ): array {
		$report = array();

		foreach ( self::$drivers as $driver ) {
			if ( ! $driver->is_available() ) {
				$report[ $driver->id() ] = array(
					'status'  => 'manual',
					'message' => $driver->describe(),
				);
				continue;
			}

			try {
				$report[ $driver->id() ] = $driver->purge_for_subject( $subject );
			} catch ( Throwable $e ) {
				$report[ $driver->id() ] = array(
					'status'  => 'pending',
					'message' => $e->getMessage(),
				);
			}

			WCM_Audit::log(
				'purge_step',
				array(
					'subject_hash' => hash( 'sha256', (string) ( $subject['key'] ?? '' ) ),
					'driver'  => $driver->id(),
					'status'  => $report[ $driver->id() ]['status'] ?? 'unknown',
				)
			);
		}

		$act_id = WCM_Acts::create( $subject, $report, $reason, $context );

		WCM_Audit::log(
			'purge_complete',
			array(
				'subject_hash' => hash( 'sha256', (string) ( $subject['key'] ?? '' ) ),
				'reason'  => $reason,
			),
			$act_id
		);

		return array(
			'report' => $report,
			'act_id' => $act_id,
		);
	}
}

/**
 * Удаление строк из таблиц плагина и таблиц заявок из инвентаризации.
 */
class WCM_Purge_Driver_DB implements WCM_Purge_Driver {

	/**
	 * Идентификатор.
	 */
	public function id(): string {
		return 'database';
	}

	/**
	 * Название.
	 */
	public function label(): string {
		return __( 'Таблицы БД: согласия, аналитика и инвентаризированные таблицы', 'wp-consent-manager' );
	}

	/**
	 * Всегда доступен.
	 */
	public function is_available(): bool {
		return true;
	}

	/**
	 * Описание.
	 */
	public function describe(): string {
		return __( 'Удаление строк из таблиц cm_* и таблиц заявок, перечисленных в инвентаризации.', 'wp-consent-manager' );
	}

	/**
	 * Очистка.
	 *
	 * @param array $subject Данные субъекта.
	 */
	public function purge_for_subject( array $subject ): array {
		global $wpdb;

		$deleted = 0;

		$uid  = (string) ( $subject['consent_uid'] ?? '' );
		$uids = array_filter( array_unique( array_merge( (array) ( $subject['consent_uids'] ?? array() ), $uid ? array( $uid ) : array() ) ) );
		$user = (int) ( $subject['user_id'] ?? 0 );
		$name = (string) ( $subject['username'] ?? '' );

		if ( ! WCM_Install::tables_exist() ) {
			throw new RuntimeException( 'WP Consent Manager tables are not installed.' );
		}

		$form_table = WCM_DB::table( 'form_consents' );

		$record_ids = array_values( array_filter( array_map( 'absint', (array) ( $subject['consent_record_ids'] ?? array() ) ) ) );

		if ( ! empty( $record_ids ) ) {
			$placeholders = implode( ', ', array_fill( 0, count( $record_ids ), '%d' ) );
			$deleted     += $this->delete_rows(
				"DELETE FROM {$form_table} WHERE id IN ({$placeholders})",
				$record_ids
			);
		}

		foreach ( $uids as $consent_uid ) {
			$deleted += $this->delete_rows(
				"DELETE FROM {$form_table} WHERE consent_uid = %s",
				array( (string) $consent_uid )
			);
		}

		if ( $user > 0 ) {
			$deleted += $this->delete_rows( "DELETE FROM {$form_table} WHERE user_id = %d", array( $user ) );
		}

		if ( '' !== $name ) {
			$deleted += $this->delete_rows( "DELETE FROM {$form_table} WHERE username = %s", array( $name ) );
		}

		foreach ( array( 'cookie_consents', 'analytics_data' ) as $short ) {
			$table = WCM_DB::table( $short );

			foreach ( $uids as $consent_uid ) {
				$deleted += $this->delete_rows(
					"DELETE FROM {$table} WHERE consent_uid = %s",
					array( (string) $consent_uid )
				);
			}

			if ( $user > 0 ) {
				$deleted += $this->delete_rows( "DELETE FROM {$table} WHERE user_id = %d", array( $user ) );
			}
		}

		$inventory = get_option( WCM_INVENTORY_OPTION, array() );

		$table_specs = '' !== (string) ( $subject['key'] ?? '' ) ? (array) ( $inventory['order_tables'] ?? array() ) : array();

		foreach ( $table_specs as $spec ) {
			$table_name = (string) ( $spec['table'] ?? '' );
			$columns    = array_filter( (array) ( $spec['columns'] ?? array() ) );

			if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $table_name ) || empty( $columns ) ) {
				continue;
			}

			$where = array();
			$args  = array();

			foreach ( $columns as $column ) {
				if ( ! preg_match( '/^[A-Za-z0-9_]+$/', (string) $column ) ) {
					continue;
				}

				$where[] = "`{$column}` = %s";
				$args[]  = $subject['key'] ?? '';
			}

			if ( empty( $where ) ) {
				continue;
			}

			$sql = "DELETE FROM `{$table_name}` WHERE " . implode( ' OR ', $where );
			$deleted += $this->delete_rows( $sql, $args );
		}

		if ( $user > 0 ) {
			$user_meta_before = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s",
					$user,
					'wcm_consent_uid'
				)
			); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

			if ( '' !== $wpdb->last_error ) {
				throw new RuntimeException( $wpdb->last_error );
			}

			delete_user_meta( $user, 'wcm_consent_uid' );

			$user_meta_remaining = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s",
					$user,
					'wcm_consent_uid'
				)
			); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

			if ( '' !== $wpdb->last_error || $user_meta_remaining > 0 ) {
				$error = $wpdb->last_error;

				if ( '' === $error ) {
					$error = 'Could not verify removal of consent user metadata.';
				}

				throw new RuntimeException( $error );
			}

			$deleted += $user_meta_before;
		}

		return array(
			'status'  => $deleted > 0 ? 'done' : 'not_found',
			'message' => sprintf(
				/* translators: %d: количество удалённых строк */
				__( 'Удалено строк: %d', 'wp-consent-manager' ),
				$deleted
			),
			'rows'    => $deleted,
		);
	}

	/**
	 * Выполнить DELETE и не скрывать ошибки БД.
	 *
	 * @param string $sql  SQL с плейсхолдерами.
	 * @param array  $args Значения.
	 * @throws RuntimeException Если DELETE завершился ошибкой.
	 */
	private function delete_rows( string $sql, array $args ): int {
		global $wpdb;

		$deleted = $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery

		if ( false === $deleted ) {
			$error = $wpdb->last_error;

			if ( '' === $error ) {
				$error = 'Database delete failed.';
			}

			throw new RuntimeException( $error );
		}

		return (int) $deleted;
	}
}

/**
 * Удаление заявок сайта, хранящихся как WordPress CPT lead.
 */
class WCM_Purge_Driver_Leads implements WCM_Purge_Driver {

	/**
	 * Идентификатор драйвера.
	 */
	public function id(): string {
		return 'leads';
	}

	/**
	 * Название источника.
	 */
	public function label(): string {
		return __( 'Заявки сайта (lead)', 'wp-consent-manager' );
	}

	/**
	 * Проверить регистрацию типа записей.
	 */
	public function is_available(): bool {
		return post_type_exists( 'lead' );
	}

	/**
	 * Описание способа удаления.
	 */
	public function describe(): string {
		return __( 'Удаление заявок lead средствами WordPress с очисткой метаданных и связанных комментариев.', 'wp-consent-manager' );
	}

	/**
	 * Безвозвратно удалить найденную заявку и проверить связанные записи.
	 *
	 * @param array $subject Данные субъекта.
	 * @throws RuntimeException Если проверка удаления завершилась ошибкой.
	 */
	public function purge_for_subject( array $subject ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $subject['lead_ids'] ?? array() ) ) ) ) );

		if ( empty( $ids ) ) {
			return array(
				'status'  => 'not_found',
				'message' => __( 'Связанные заявки lead не найдены.', 'wp-consent-manager' ),
				'rows'    => 0,
			);
		}

		if ( count( $ids ) > 1 ) {
			return array(
				'status'  => 'pending',
				'message' => __( 'Найдено несколько заявок; сузьте поиск до одной записи.', 'wp-consent-manager' ),
				'rows'    => 0,
			);
		}

		$deleted = 0;
		$meta    = 0;
		$failed  = array();

		foreach ( $ids as $id ) {
			$post = get_post( $id );

			if ( ! $post || 'lead' !== $post->post_type ) {
				$failed[] = $id;
				continue;
			}

			$expected = (string) ( $subject['lead_fingerprints'][ (string) $id ] ?? '' );
			$current  = hash( 'sha256', (string) $post->post_title . "\0" . (string) $post->post_content );

			if ( '' === $expected || ! hash_equals( $expected, $current ) ) {
				$failed[] = $id;
				continue;
			}

			$meta_before = $this->count_post_rows( $wpdb->postmeta, 'post_id', $id );

			if ( ! wp_delete_post( $id, true ) ) {
				$failed[] = $id;
				continue;
			}

			++$deleted;
			$meta += $meta_before;
			clean_post_cache( $id );

			$remaining_post     = $this->count_post_rows( $wpdb->posts, 'ID', $id );
			$remaining_meta     = $this->count_post_rows( $wpdb->postmeta, 'post_id', $id );
			$remaining_comments = $this->count_post_rows( $wpdb->comments, 'comment_post_ID', $id );

			if ( 0 !== $remaining_post || 0 !== $remaining_meta || 0 !== $remaining_comments ) {
				$failed[] = $id;
				continue;
			}
		}

		if ( ! empty( $failed ) ) {
			return array(
				'status'  => $deleted > 0 ? 'partial' : 'pending',
				'message' => __( 'Удаление не подтверждено для всех найденных заявок.', 'wp-consent-manager' ),
				'rows'    => $deleted,
				'meta'    => $meta,
			);
		}

		return array(
			'status'  => $deleted > 0 ? 'done' : 'not_found',
			'message' => sprintf(
				/* translators: 1: удалённые заявки, 2: удалённые метаданные */
				__( 'Удалено заявок: %1$d; метаданных: %2$d.', 'wp-consent-manager' ),
				$deleted,
				$meta
			),
			'rows'    => $deleted,
			'meta'    => $meta,
		);
	}

	/**
	 * Проверить остаточные записи после удаления заявки.
	 *
	 * @param string $table   Таблица WordPress.
	 * @param string $column  Столбец идентификатора.
	 * @param int    $post_id ID заявки.
	 * @throws RuntimeException Если проверка остаточных записей завершилась ошибкой.
	 */
	private function count_post_rows( string $table, string $column, int $post_id ): int {
		global $wpdb;

		$count = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$column} = %d", $post_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		);

		if ( '' !== $wpdb->last_error ) {
			throw new RuntimeException( $wpdb->last_error );
		}

		return $count;
	}
}

/**
 * Кэш и транзиенты.
 */
class WCM_Purge_Driver_Cache implements WCM_Purge_Driver {

	/**
	 * Идентификатор.
	 */
	public function id(): string {
		return 'cache';
	}

	/**
	 * Название.
	 */
	public function label(): string {
		return __( 'Кэш (object cache, транзиенты)', 'wp-consent-manager' );
	}

	/**
	 * Доступен всегда.
	 */
	public function is_available(): bool {
		return true;
	}

	/**
	 * Описание.
	 */
	public function describe(): string {
		return __( 'Сброс объектного кэша и транзиентов плагина.', 'wp-consent-manager' );
	}

	/**
	 * Очистка.
	 *
	 * @param array $subject Данные субъекта.
	 */
	public function purge_for_subject( array $subject ): array {
		$flushed = false;

		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() && function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
			$flushed = true;
		}

		if ( ! empty( $subject['consent_uid'] ) ) {
			delete_transient( 'wcm_consent_' . md5( (string) $subject['consent_uid'] ) );
		}

		delete_transient( 'wcm_rl_' . md5( (string) ( $subject['key'] ?? '' ) ) );

		return array(
			'status'  => 'done',
			'message' => $flushed
				? __( 'Объектный кэш сброшен, транзиенты субъекта удалены.', 'wp-consent-manager' )
				: __( 'Внешний объектный кэш не используется; транзиенты субъекта удалены.', 'wp-consent-manager' ),
		);
	}
}

/**
 * Логи веб-сервера и приложения: построчная анонимизация.
 */
class WCM_Purge_Driver_Logs implements WCM_Purge_Driver {

	/**
	 * Идентификатор.
	 */
	public function id(): string {
		return 'logs';
	}

	/**
	 * Название.
	 */
	public function label(): string {
		return __( 'Логи (веб-сервер, приложение)', 'wp-consent-manager' );
	}

	/**
	 * Доступен, если в инвентаризации заданы пути.
	 */
	public function is_available(): bool {
		$inventory = get_option( WCM_INVENTORY_OPTION, array() );

		return ! empty( $inventory['log_paths'] );
	}

	/**
	 * Описание.
	 */
	public function describe(): string {
		return __( 'Анонимизация логов по идентификаторам субъекта. Требует прав на запись к файлам логов; остальное — вручную.', 'wp-consent-manager' );
	}

	/**
	 * Очистка.
	 *
	 * @param array $subject Данные субъекта.
	 */
	public function purge_for_subject( array $subject ): array {
		$inventory = get_option( WCM_INVENTORY_OPTION, array() );
		$paths     = array_filter( (array) ( $inventory['log_paths'] ?? array() ) );

		$needles = array_filter(
			array(
				(string) ( $subject['key'] ?? '' ),
				(string) ( $subject['email'] ?? '' ),
				(string) ( $subject['phone'] ?? '' ),
				(string) ( $subject['consent_uid'] ?? '' ),
				(string) ( $subject['username'] ?? '' ),
			)
		);

		$processed = array();
		$manual    = array();
		$redacted  = 0;

		if ( empty( $needles ) ) {
			return array(
				'status'  => 'not_found',
				'message' => __( 'Не удалось определить идентификаторы субъекта для поиска в логах.', 'wp-consent-manager' ),
				'rows'    => 0,
			);
		}

		foreach ( $paths as $path ) {
			$path = (string) $path;

			if ( '' === $path || ! is_file( $path ) || ! is_writable( $path ) ) {
				$manual[] = $path;
				continue;
			}

			$handle = fopen( $path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$tmp    = $path . '.wcm';
			$out    = fopen( $tmp, 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

			if ( ! $handle || ! $out ) {
				if ( is_resource( $handle ) ) {
					fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				}
				if ( is_resource( $out ) ) {
					fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				}
				if ( is_file( $tmp ) ) {
					unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				}
				$manual[] = $path;
				continue;
			}

			$count = 0;
			$write_failed = false;

			while ( ( $line = fgets( $handle ) ) !== false ) {
				$clean = $line;

				foreach ( $needles as $needle ) {
					$clean = str_ireplace( $needle, '[redacted]', $clean );
				}

				if ( $clean !== $line ) {
					$count++;
				}

				$written = 0;
				$length  = strlen( $clean );

				while ( $written < $length ) {
					$bytes = fwrite( $out, substr( $clean, $written ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

					if ( false === $bytes || 0 === $bytes ) {
						$write_failed = true;
						break 2;
					}

					$written += $bytes;
				}
			}

			$read_ok = feof( $handle );
			$read_closed = fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$out_closed = fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			if ( ! $write_failed && $read_ok && $read_closed && $out_closed && rename( $tmp, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
				$processed[] = array(
					'path'  => $path,
					'lines' => $count,
				);
				$redacted += $count;
			} else {
				if ( is_file( $tmp ) ) {
					unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				}
				$manual[] = $path;
			}
		}

		$status = ! empty( $manual )
			? ( $redacted > 0 ? 'partial' : 'manual' )
			: ( $redacted > 0 ? 'done' : 'not_found' );

		return array(
			'status'  => $status,
			'message' => sprintf(
				/* translators: 1: обработано файлов, 2: требуют ручной обработки */
				__( 'Обработано файлов: %1$d. Требуют ручной обработки: %2$d.', 'wp-consent-manager' ),
				count( $processed ),
				count( $manual )
			),
			'rows'    => $redacted,
			'details' => array(
				'processed' => $processed,
				'manual'    => $manual,
			),
		);
	}
}

/**
 * Драйвер для того, что нельзя удалить автоматически: бэкапы, подрядчики, реплики.
 */
class WCM_Purge_Driver_Manual implements WCM_Purge_Driver {

	/**
	 * Идентификатор.
	 *
	 * @var string
	 */
	private string $id;

	/**
	 * Название.
	 *
	 * @var string
	 */
	private string $label;

	/**
	 * Конструктор.
	 *
	 * @param string $id     Идентификатор.
	 * @param string $label  Название.
	 */
	public function __construct( string $id, string $label ) {
		$this->id    = $id;
		$this->label = $label;
	}

	/**
	 * Идентификатор.
	 */
	public function id(): string {
		return $this->id;
	}

	/**
	 * Название.
	 */
	public function label(): string {
		return $this->label;
	}

	/**
	 * Никогда не доступен автоматически.
	 */
	public function is_available(): bool {
		return false;
	}

	/**
	 * Описание.
	 */
	public function describe(): string {
		return __( 'Требуется ручное уничтожение. См. «Инструкцию по полному уничтожению» на экране инвентаризации.', 'wp-consent-manager' );
	}

	/**
	 * Очистка.
	 *
	 * @param array $subject Данные субъекта.
	 */
	public function purge_for_subject( array $subject ): array {
		return array(
			'status'  => 'manual',
			'message' => $this->describe(),
		);
	}
}
