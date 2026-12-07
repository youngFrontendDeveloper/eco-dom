<?php
/**
 * WP-CLI команды.
 *
 * @package WP_Consent_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * wcm cron | find | purge
 */
class WCM_CLI {

	/**
	 * Регистрация команд.
	 */
	public static function init(): void {
		WP_CLI::add_command( 'wcm', __CLASS__ );
	}

	/**
	 * Запустить ежедневную задачу уничтожения по сроку хранения.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wcm cron
	 */
	public function cron(): void {
		WCM_Cron::run();
		WP_CLI::success( 'Задача выполнена.' );
	}

	/**
	 * Найти субъекта и показать найденные данные.
	 *
	 * ## OPTIONS
	 *
	 * --query=<query>
	 *
	 * ## EXAMPLES
	 *
	 *     wp wcm find --query=user@example.com
	 *
	 * @param array $args       Позиционные аргументы.
	 * @param array $assoc_args Флаги.
	 */
	public function find( $args, $assoc_args ): void {
		$query = (string) ( $assoc_args['query'] ?? '' );

		if ( '' === $query ) {
			WP_CLI::error( 'Укажите --query.' );
		}

		WP_CLI::line( (string) wp_json_encode( WCM_Purge::find_subject( $query ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * Уничтожить ПДн субъекта и создать Акт.
	 *
	 * ## OPTIONS
	 *
	 * --query=<query>
	 * [--reason=<reason>]
	 *
	 * ## EXAMPLES
	 *
	 *     wp wcm purge --query=user@example.com --reason=subject_request
	 *
	 * @param array $args       Позиционные аргументы.
	 * @param array $assoc_args Флаги.
	 */
	public function purge( $args, $assoc_args ): void {
		$query  = (string) ( $assoc_args['query'] ?? '' );
		$reason = (string) ( $assoc_args['reason'] ?? 'subject_request' );

		if ( '' === $query ) {
			WP_CLI::error( 'Укажите --query.' );
		}

		$subject = WCM_Purge::find_subject( $query );
		$result  = WCM_Purge::destroy( $subject, $reason );

		WP_CLI::success( 'Акт создан, ID: ' . $result['act_id'] );
	}
}
