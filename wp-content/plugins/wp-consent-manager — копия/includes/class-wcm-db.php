<?php
/**
 * Слой БД: таблицы, транзакции, журнал аудита, данные запроса.
 *
 * @package WP_Consent_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Работа с таблицами плагина.
 */
class WCM_DB {

	/**
	 * Полное имя таблицы плагина.
	 *
	 * @param string $name Короткое имя (без префикса cm_).
	 * @return string
	 */
	public static function table( string $name ): string {
		global $wpdb;

		return $wpdb->prefix . 'cm_' . $name;
	}

	/**
	 * Транзакция InnoDB. Любое исключение внутри — полный откат.
	 *
	 * @param callable $fn Тело транзакции.
	 * @return mixed Результат $fn.
	 * @throws Throwable Пробрасывает исключение после ROLLBACK.
	 */
	public static function transaction( callable $fn ) {
		global $wpdb;

		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		try {
			$result = $fn();
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			return $result;
		} catch ( Throwable $e ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			throw $e;
		}
	}

	/**
	 * Текущее время в UTC в формате MySQL.
	 */
	public static function now(): string {
		return current_time( 'mysql', true );
	}
}

/**
 * Журнал действий плагина. ПДн не пишутся в открытом виде — только хеши.
 */
class WCM_Audit {

	/**
	 * Запись в журнал.
	 *
	 * @param string $action    Код действия.
	 * @param array  $data      Данные (проходят через scrub()).
	 * @param int    $object_id Связанный объект.
	 */
	public static function log( string $action, array $data = array(), int $object_id = 0 ): void {
		global $wpdb;

		if ( ! WCM_Install::tables_exist() ) {
			return;
		}

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			WCM_DB::table( 'audit_log' ),
			array(
				'action'     => substr( $action, 0, 64 ),
				'object_id'  => $object_id,
				'user_id'    => get_current_user_id(),
				'data_json'  => (string) wp_json_encode( self::scrub( $data ), JSON_UNESCAPED_UNICODE ),
				'created_at' => WCM_DB::now(),
			),
			array( '%s', '%d', '%d', '%s', '%s' )
		);
	}

	/**
	 * Замена ПДн на хеши перед записью в журнал.
	 *
	 * @param array $data Данные.
	 * @return array
	 */
	private static function scrub( array $data ): array {
		$sensitive = array( 'email', 'phone', 'fio', 'name', 'username', 'ip', 'user_agent', 'org_email', 'org_phone' );

		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$data[ $key ] = self::scrub( $value );
				continue;
			}

			if ( in_array( strtolower( (string) $key ), $sensitive, true ) && is_scalar( $value ) && '' !== (string) $value ) {
				$data[ $key ] = 'sha256:' . substr( hash( 'sha256', (string) $value ), 0, 16 );
			}
		}

		return $data;
	}

	/**
	 * Последние записи журнала.
	 *
	 * @param int $limit Количество.
	 * @return array
	 */
	public static function recent( int $limit = 200 ): array {
		global $wpdb;

		$table = WCM_DB::table( 'audit_log' );

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}
}

/**
 * Данные HTTP-запроса, которые сервер добавляет сам и не доверяет клиенту.
 */
class WCM_Request {

	/**
	 * IP с учётом доверенных прокси.
	 */
	public static function ip(): string {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		$trusted = array_filter(
			array_map( 'trim', explode( ',', (string) WCM_Legal_Data::get( 'trusted_proxies', '' ) ) )
		);

		if ( empty( $trusted ) || ! in_array( $remote, $trusted, true ) ) {
			return $remote;
		}

		foreach ( array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR' ) as $header ) {
			if ( empty( $_SERVER[ $header ] ) ) {
				continue;
			}

			$value = sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) );
			$first = trim( explode( ',', $value )[0] );

			if ( filter_var( $first, FILTER_VALIDATE_IP ) ) {
				return $first;
			}
		}

		return $remote;
	}

	/**
	 * User-Agent (обрезанный).
	 */
	public static function user_agent(): string {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

		return mb_substr( $ua, 0, 255 );
	}

	/**
	 * URL страницы, с которой пришёл запрос. Чужие хосты отбрасываются.
	 */
	public static function page_url(): string {
		$referer = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';

		if ( '' === $referer ) {
			$referer = esc_url_raw( home_url( '/' ) );
		}

		$home = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$host = (string) wp_parse_url( $referer, PHP_URL_HOST );

		if ( $host && $home && strtolower( $host ) !== strtolower( $home ) ) {
			return esc_url_raw( home_url( '/' ) );
		}

		return mb_substr( $referer, 0, 512 );
	}

	/**
	 * UUID v4.
	 */
	public static function uuid(): string {
		$data    = random_bytes( 16 );
		$data[6] = chr( ord( $data[6] ) & 0x0f | 0x40 );
		$data[8] = chr( ord( $data[8] ) & 0x3f | 0x80 );
		$hex     = bin2hex( $data );

		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 )
			. '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20, 12 );
	}

	/**
	 * Проверка формата UUID v4.
	 *
	 * @param string $value Строка.
	 */
	public static function is_uuid( string $value ): bool {
		return (bool) preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', $value );
	}
}
