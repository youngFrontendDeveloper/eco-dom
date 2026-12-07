<?php
/**
 * Ядро плагина: сборка модулей.
 *
 * @package WP_Consent_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Точка входа модулей.
 */
final class WCM_Plugin {

	/**
	 * Запуск.
	 */
	public static function boot(): void {
		if ( ! self::dependencies_ok() ) {
			return;
		}

		WCM_Install::maybe_upgrade();

		WCM_Placeholders::init();
		WCM_Trackers::init();
		WCM_Forms::init();
		WCM_Purge::init();
		WCM_Banner::init();
		WCM_Rest::init();

		add_action( 'wcm_daily_purge', array( 'WCM_Cron', 'run' ) );

		if ( is_admin() ) {
			WCM_Admin::init();
		}

		add_filter( 'session_cookie_params', array( __CLASS__, 'session_cookie_params' ) );
	}

	/**
	 * Проверка окружения. При отсутствии таблиц плагин работает в safe-mode.
	 */
	public static function dependencies_ok(): bool {
		if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
			add_action(
				'admin_notices',
				static function (): void {
					echo '<div class="notice notice-error"><p>'
						. esc_html__( 'WP Consent Manager требует PHP 8.1 или новее.', 'wp-consent-manager' )
						. '</p></div>';
				}
			);

			return false;
		}

		return WCM_Install::tables_exist();
	}

	/**
	 * Флаги сессионной cookie.
	 *
	 * @param array $params Параметры cookie.
	 * @return array
	 */
	public static function session_cookie_params( array $params ): array {
		$params['secure']   = (bool) is_ssl();
		$params['httponly'] = true;
		$params['samesite'] = WCM_Consent::samesite();

		return $params;
	}
}
