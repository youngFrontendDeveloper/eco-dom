<?php
/**
 * Состояние согласия: cookie, журнал, серверные проверки.
 *
 * @package WP_Consent_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Текущее согласие пользователя и запись решений в журнал.
 */
class WCM_Consent {

	const COOKIE = 'wcm_consent';

	/**
	 * Загружено ли состояние.
	 *
	 * @var bool
	 */
	private static bool $loaded = false;

	/**
	 * Текущее состояние.
	 *
	 * @var array|null
	 */
	private static ?array $current = null;

	/**
	 * Категории cookies.
	 */
	public static function categories(): array {
		return array(
			'technical' => __( 'Технические (строго необходимые)', 'wp-consent-manager' ),
			'analytics' => __( 'Аналитические', 'wp-consent-manager' ),
			'marketing' => __( 'Рекламные', 'wp-consent-manager' ),
		);
	}

	/**
	 * Категории, которые нельзя отключить.
	 */
	public static function locked_categories(): array {
		return array( 'technical' );
	}

	/**
	 * Решение по умолчанию: только технические.
	 */
	public static function default_choices(): array {
		return array(
			'technical' => true,
			'analytics' => false,
			'marketing' => false,
		);
	}

	/**
	 * Приведение произвольного входа к трём булевым значениям.
	 *
	 * @param mixed $raw JSON-строка, массив или одиночное значение.
	 */
	public static function normalize_choices( $raw ): array {
		$out = self::default_choices();

		if ( is_string( $raw ) ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : array();
		}

		if ( ! is_array( $raw ) ) {
			return $out;
		}

		foreach ( array( 'analytics', 'marketing' ) as $key ) {
			if ( ! array_key_exists( $key, $raw ) ) {
				continue;
			}

			$value = $raw[ $key ];

			if ( is_string( $value ) ) {
				$value = in_array( strtolower( $value ), array( '1', 'true', 'yes', 'on' ), true );
			}

			$out[ $key ] = (bool) $value;
		}

		return $out;
	}

	/**
	 * Допустимые предыдущие версии cookies.
	 */
	public static function allowed_versions(): array {
		$raw = (string) WCM_Legal_Data::get( 'allowed_versions', '' );

		return array_values( array_filter( array_map( 'trim', explode( ',', $raw ) ) ) );
	}

	/**
	 * Валидна ли cookie согласия.
	 *
	 * @param array $data Разобранная cookie.
	 */
	public static function is_valid( array $data ): bool {
		if ( empty( $data['v'] ) || ! isset( $data['t'] ) || ! is_numeric( $data['t'] ) ) {
			return false;
		}

		$timestamp = (int) $data['t'];

		if ( $timestamp <= 0 || $timestamp > time() + 300 ) {
			return false;
		}

		$current = (string) WCM_Legal_Data::get( 'cookie_version', '' );

		if ( $data['v'] !== $current && ! in_array( (string) $data['v'], self::allowed_versions(), true ) ) {
			return false;
		}

		$days = (int) WCM_Legal_Data::get( 'cookie_retention_days', 0 );
		$days = $days > 0 ? $days : 3650;

		if ( ( time() - $timestamp ) > $days * DAY_IN_SECONDS ) {
			return false;
		}

		return true;
	}

	/**
	 * Текущее согласие из cookie или null.
	 */
	public static function current(): ?array {
		if ( self::$loaded ) {
			return self::$current;
		}

		self::$loaded = true;

		$raw = isset( $_COOKIE[ self::COOKIE ] ) ? wp_unslash( $_COOKIE[ self::COOKIE ] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( '' === $raw ) {
			self::$current = null;

			return null;
		}

		$data = json_decode( rawurldecode( (string) $raw ), true );

		if ( ! is_array( $data ) || ! self::is_valid( $data ) ) {
			self::$current = null;

			return null;
		}

		self::$current = $data;

		return self::$current;
	}

	/**
	 * Разрешена ли категория.
	 *
	 * @param string $category technical|analytics|marketing.
	 */
	public static function allowed( string $category ): bool {
		if ( 'technical' === $category ) {
			return true;
		}

		$data = self::current();

		if ( ! $data || empty( $data['c'] ) || ! is_array( $data['c'] ) ) {
			return false;
		}

		return ! empty( $data['c'][ $category ] );
	}

	/**
	 * Значение cookie согласия.
	 *
	 * @param string   $uid     Идентификатор согласия.
	 * @param array    $choices Решения.
	 * @param int|null $time    Метка времени.
	 */
	public static function cookie_payload( string $uid, array $choices, ?int $time = null ): string {
		return (string) wp_json_encode(
			array(
				'v' => (string) WCM_Legal_Data::get( 'cookie_version', '' ),
				'u' => $uid,
				'c' => $choices,
				't' => $time ?? time(),
			)
		);
	}

	/**
	 * Отправить cookie согласия.
	 *
	 * @param string $value Значение.
	 */
	public static function send_cookie( string $value ): void {
		$days = (int) WCM_Legal_Data::get( 'cookie_retention_days', 180 );
		$days = $days > 0 ? $days : 3650;

		if ( headers_sent() ) {
			return;
		}

		setcookie(
			self::COOKIE,
			rawurlencode( $value ),
			array(
				'expires'  => time() + $days * DAY_IN_SECONDS,
				'path'     => '/',
				'secure'   => (bool) is_ssl(),
				'httponly' => false, // Значение читается фронтендом; HttpOnly сломал бы сохранение выбора в браузере.
				'samesite' => self::samesite(),
			)
		);
	}

	/**
	 * SameSite из настроек с валидацией.
	 */
	public static function samesite(): string {
		$value = (string) WCM_Legal_Data::get( 'samesite', 'Lax' );

		return in_array( $value, array( 'Lax', 'Strict', 'None' ), true ) ? $value : 'Lax';
	}

	/**
	 * Запись решения в журнал согласий.
	 *
	 * @param array $args Данные решения.
	 * @return int ID записи.
	 */
	public static function record( array $args ): int {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'consent_uid'                   => '',
				'user_id'                       => get_current_user_id(),
				'choices'                       => self::default_choices(),
				'action'                        => 'custom',
				'cookies_version'               => (string) WCM_Legal_Data::get( 'cookie_version', '' ),
				'policy_version'                => (string) WCM_Legal_Data::get( 'policy_version', '' ),
				'consent_to_processing_version' => (string) WCM_Legal_Data::get( 'consent_version', '' ),
				'offer_version'                 => (string) WCM_Legal_Data::get( 'offer_version', '' ),
			)
		);

		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			WCM_DB::table( 'cookie_consents' ),
			array(
				'consent_uid'                   => $args['consent_uid'],
				'user_id'                       => (int) $args['user_id'],
				'choices_json'                  => (string) wp_json_encode( self::normalize_choices( $args['choices'] ) ),
				'action'                        => substr( (string) $args['action'], 0, 32 ),
				'cookies_version'               => (string) $args['cookies_version'],
				'policy_version'                => (string) $args['policy_version'],
				'consent_to_processing_version' => (string) $args['consent_to_processing_version'],
				'offer_version'                 => (string) $args['offer_version'],
				'created_at'                    => WCM_DB::now(),
				'ip'                            => WCM_Request::ip(),
				'user_agent'                    => WCM_Request::user_agent(),
				'page_url'                      => WCM_Request::page_url(),
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( false === $inserted || (int) $wpdb->insert_id < 1 ) {
			return 0;
		}

		return (int) $wpdb->insert_id;
	}
}
