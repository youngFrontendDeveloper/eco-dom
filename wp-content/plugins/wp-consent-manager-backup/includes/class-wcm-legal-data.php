<?php
/**
 * Юридические данные: единственная точка чтения.
 *
 * @package WP_Consent_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Доступ к настройкам плагина. Все шаблоны читают значения только отсюда.
 */
class WCM_Legal_Data {

	/**
	 * Кэш настроек в пределах запроса.
	 *
	 * @var array|null
	 */
	private static ?array $cache = null;

	/**
	 * Все настройки.
	 */
	public static function all(): array {
		if ( null === self::$cache ) {
			self::$cache = wp_parse_args( (array) get_option( WCM_OPTION, array() ), WCM_Install::defaults() );
		}

		return self::$cache;
	}

	/**
	 * Одно значение.
	 *
	 * @param string $key     Ключ.
	 * @param mixed  $default Значение по умолчанию.
	 * @return mixed
	 */
	public static function get( string $key, $default = '' ) {
		$all = self::all();

		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Записать значения.
	 *
	 * @param array $values Пары ключ => значение.
	 */
	public static function set( array $values ): void {
		update_option( WCM_OPTION, array_merge( self::all(), $values ) );
		self::flush();
	}

	/**
	 * Сбросить кэш.
	 */
	public static function flush(): void {
		self::$cache = null;
	}

	/**
	 * Поля, которые не выводятся в документах, если пусты.
	 */
	public static function optional_fields(): array {
		return array(
			'director',
			'org_requisites',
			'org_phone',
			'org_email',
			'org_address',
			'dpo_name',
			'rkn_number',
		);
	}

	/**
	 * Значение для вывода в документе: пустая строка, если поле не заполнено.
	 *
	 * @param string $key Ключ.
	 */
	public static function display( string $key ): string {
		$value = trim( (string) self::get( $key, '' ) );

		if ( in_array( $key, self::optional_fields(), true ) && '' === $value ) {
			return '';
		}

		return $value;
	}

	/**
	 * Заполнено ли поле.
	 *
	 * @param string $key Ключ.
	 */
	public static function has( string $key ): bool {
		return '' !== self::display( $key );
	}

	/**
	 * Дата в формате сайта.
	 *
	 * @param string $key Ключ настройки с датой.
	 */
	public static function date( string $key ): string {
		$raw = (string) self::get( $key, '' );

		if ( '' === $raw ) {
			return '';
		}

		$time = strtotime( $raw );

		return $time ? date_i18n( 'd.m.Y', $time ) : $raw;
	}

	/**
	 * URL страницы политики cookies.
	 */
	public static function cookie_policy_url(): string {
		$page_id = (int) self::get( 'cookie_policy_page_id', 0 );

		if ( $page_id > 0 ) {
			$url = get_permalink( $page_id );

			if ( $url ) {
				return $url;
			}
		}

		return (string) self::get( 'cookie_policy_url', '' );
	}
}
