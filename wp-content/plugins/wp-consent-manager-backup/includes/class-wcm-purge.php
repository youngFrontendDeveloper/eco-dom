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
			'consent_uid'  => '',
			'order_ids'    => array(),
			'records'      => array(),
			'extra_tables' => array(),
		);

		if ( WCM_Request::is_uuid( $query ) ) {
			$data['consent_uid'] = $query;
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
		}

		$table = WCM_DB::table( 'form_consents' );

		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE consent_uid = %s OR order_id = %s OR username = %s OR user_id = %d ORDER BY id DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$data['consent_uid'],
				$query,
				$data['username'],
				$data['user_id']
			)
		);

		foreach ( $rows as $row ) {
			if ( $row->consent_uid && ! $data['consent_uid'] ) {
				$data['consent_uid'] = $row->consent_uid;
			}

			if ( $row->order_id ) {
				$data['order_ids'][] = $row->order_id;
			}
		}

		$data['records'] = $rows;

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

			if ( $count > 0 ) {
				$data['extra_tables'][] = array(
					'table' => $table_name,
					'rows'  => $count,
				);
			}
		}

		return $data;
	}

	/**
	 * Полный пайплайн уничтожения с формированием Акта.
	 *
	 * @param array  $subject Данные субъекта.
	 * @param string $reason  Основание.
	 * @param array  $context Дополнительный контекст.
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
					'subject' => $subject['key'] ?? '',
					'driver'  => $driver->id(),
					'status'  => $report[ $driver->id() ]['status'] ?? 'unknown',
				)
			);
		}

		$act_id = WCM_Acts::create( $subject, $report, $reason, $context );

		WCM_Audit::log(
			'purge_complete',
			array(
				'subject' => $subject['key'] ?? '',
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
		return __( 'Таблицы БД: согласия, аналитика, заявки', 'wp-consent-manager' );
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
		$user = (int) ( $subject['user_id'] ?? 0 );
		$name = (string) ( $subject['username'] ?? '' );

		$form_table = WCM_DB::table( 'form_consents' );

		if ( $uid ) {
			$deleted += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$form_table} WHERE consent_uid = %s", $uid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		}

		if ( $user ) {
			$deleted += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$form_table} WHERE user_id = %d", $user ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		}

		if ( $name ) {
			$deleted += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$form_table} WHERE username = %s", $name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		}

		foreach ( array( 'cookie_consents', 'analytics_data' ) as $short ) {
			$table = WCM_DB::table( $short );

			if ( $uid ) {
				$deleted += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE consent_uid = %s", $uid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			}

			if ( $user ) {
				$deleted += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE user_id = %d", $user ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			}
		}

		$inventory = get_option( WCM_INVENTORY_OPTION, array() );

		foreach ( (array) ( $inventory['order_tables'] ?? array() ) as $spec ) {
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
			$deleted += (int) $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		}

		if ( $user ) {
			delete_user_meta( $user, 'wcm_consent_uid' );
		}

		return array(
			'status'  => 'done',
			'message' => sprintf(
				/* translators: %d: количество удалённых строк */
				__( 'Удалено строк: %d', 'wp-consent-manager' ),
				$deleted
			),
			'rows'    => $deleted,
		);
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
				$manual[] = $path;
				continue;
			}

			$count = 0;

			while ( ( $line = fgets( $handle ) ) !== false ) {
				$clean = $line;

				foreach ( $needles as $needle ) {
					$clean = str_ireplace( $needle, '[redacted]', $clean );
				}

				if ( $clean !== $line ) {
					$count++;
				}

				fwrite( $out, $clean ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			}

			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			if ( rename( $tmp, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
				$processed[] = array(
					'path'  => $path,
					'lines' => $count,
				);
			} else {
				unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				$manual[] = $path;
			}
		}

		return array(
			'status'  => empty( $manual ) ? 'done' : 'manual',
			'message' => sprintf(
				/* translators: 1: обработано файлов, 2: требуют ручной обработки */
				__( 'Обработано файлов: %1$d. Требуют ручной обработки: %2$d.', 'wp-consent-manager' ),
				count( $processed ),
				count( $manual )
			),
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
