<?php
/**
 * Плейсхолдеры в документах на «Страницах».
 *
 * @package WP_Consent_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Подстановка {{...}} в текстах документов и шорткоды плагина.
 */
class WCM_Placeholders {

	/**
	 * Хуки.
	 */
	public static function init(): void {
		add_filter( 'the_content', array( __CLASS__, 'filter_content' ), 5 );
		add_shortcode( 'wcm_legal', array( __CLASS__, 'shortcode_legal' ) );
		add_shortcode( 'wcm_cookie_settings_link', array( __CLASS__, 'shortcode_settings_link' ) );
		add_shortcode( 'wcm_consent_fields', array( 'WCM_Forms', 'shortcode_fields' ) );
		add_shortcode( 'wcm_consent_checkbox', array( 'WCM_Forms', 'shortcode_checkbox' ) );
	}

	/**
	 * Фильтр контента страниц.
	 *
	 * @param string $content Контент.
	 * @return string
	 */
	public static function filter_content( $content ) {
		if ( ! is_string( $content ) || false === strpos( $content, '{{' ) ) {
			return $content;
		}

		return self::render( $content );
	}

	/**
	 * Карта плейсхолдеров. Значения уже экранированы.
	 *
	 * @param array $context Дополнительный контекст (Акт и т. п.).
	 */
	public static function map( array $context = array() ): array {
		$is_act = array_key_exists( 'act_number', $context );
		$map = array(
			'{{cookie_version}}'       => esc_html( (string) WCM_Legal_Data::get( 'cookie_version' ) ),
			'{{cookie_version_date}}'  => esc_html( WCM_Legal_Data::date( 'cookie_version_date' ) ),
			'{{policy_version}}'       => esc_html( (string) WCM_Legal_Data::get( 'policy_version' ) ),
			'{{policy_version_date}}'  => esc_html( WCM_Legal_Data::date( 'policy_version_date' ) ),
			'{{consent_version}}'      => esc_html( (string) WCM_Legal_Data::get( 'consent_version' ) ),
			'{{consent_version_date}}' => esc_html( WCM_Legal_Data::date( 'consent_version_date' ) ),
			'{{offer_version}}'        => esc_html( (string) WCM_Legal_Data::get( 'offer_version' ) ),
			'{{offer_version_date}}'   => esc_html( WCM_Legal_Data::date( 'offer_version_date' ) ),
			'{{site_name}}'            => esc_html( (string) WCM_Legal_Data::get( 'site_name' ) ),
			'{{org_name}}'             => esc_html( WCM_Legal_Data::display( 'org_name' ) ),
			'{{director}}'             => esc_html( WCM_Legal_Data::display( 'director' ) ),
			'{{org_requisites}}'       => esc_html( WCM_Legal_Data::display( 'org_requisites' ) ),
			'{{org_phone}}'            => esc_html( WCM_Legal_Data::display( 'org_phone' ) ),
			'{{org_email}}'            => esc_html( WCM_Legal_Data::display( 'org_email' ) ),
			'{{org_address}}'          => esc_html( WCM_Legal_Data::display( 'org_address' ) ),
			'{{dpo_name}}'             => esc_html( WCM_Legal_Data::display( 'dpo_name' ) ),
			'{{rkn_number}}'           => esc_html( WCM_Legal_Data::display( 'rkn_number' ) ),
			'{{retention_days}}'       => esc_html( (string) (int) WCM_Legal_Data::get( 'retention_days' ) ),
			'{{cookie_policy_link}}'   => self::policy_link_html(),
		);

		$context = wp_parse_args(
			$context,
			array(
				'act_number'         => '',
				'act_date'           => '',
				'subject_fio'        => '',
				'subject_identifier' => '',
				'act_reason'         => '',
				'request_reference'  => '',
				'subject_category'   => '',
				'destruction_method' => '',
				'data_system'        => '',
				'deleted_data_list'  => '',
				'purge_results'      => '',
			)
		);

		foreach ( array( 'act_number', 'act_date', 'subject_fio', 'subject_identifier', 'act_reason', 'request_reference', 'subject_category', 'destruction_method', 'data_system', 'deleted_data_list', 'purge_results' ) as $key ) {
			$map[ '{{' . $key . '}}' ] = (string) $context[ $key ];
		}

		if ( $is_act ) {
			foreach ( array( 'site_name', 'org_name', 'director', 'org_requisites', 'org_phone', 'org_email', 'org_address', 'dpo_name', 'rkn_number' ) as $key ) {
				$placeholder = '{{' . $key . '}}';

				if ( '' === trim( wp_strip_all_tags( (string) $map[ $placeholder ] ) ) ) {
					$map[ $placeholder ] = '____________________________';
				}
			}
		}

		return $map;
	}

	/**
	 * Подстановка значений в текст.
	 *
	 * @param string $text    Текст.
	 * @param array  $context Контекст.
	 */
	public static function render( string $text, array $context = array() ): string {
		$map = self::map( $context );

		if ( preg_match_all( '/\{\{[a-z0-9_]+\}\}/i', $text, $matches ) ) {
			foreach ( array_unique( $matches[0] ) as $placeholder ) {
				if ( isset( $map[ $placeholder ] ) ) {
					continue;
				}

				$text = str_replace( $placeholder, '', $text );
				self::log_unknown( $placeholder );
			}
		}

		return str_replace( array_keys( $map ), array_values( $map ), $text );
	}

	/**
	 * Запись неизвестного плейсхолдера в журнал (однократно на запрос).
	 *
	 * @param string $placeholder Плейсхолдер.
	 */
	private static function log_unknown( string $placeholder ): void {
		static $logged = array();

		if ( isset( $logged[ $placeholder ] ) ) {
			return;
		}

		$logged[ $placeholder ] = true;

		WCM_Audit::log( 'unknown_placeholder', array( 'placeholder' => $placeholder ) );
	}

	/**
	 * HTML ссылки на политику cookies.
	 */
	public static function policy_link_html(): string {
		$url = WCM_Legal_Data::cookie_policy_url();

		if ( '' === $url ) {
			return esc_html__( 'Политика использования cookies', 'wp-consent-manager' );
		}

		return sprintf(
			'<a href="%s" target="_blank" rel="noopener">%s</a>',
			esc_url( $url ),
			esc_html__( 'Политика использования cookies', 'wp-consent-manager' )
		);
	}

	/**
	 * Шорткод вывода одного юридического значения.
	 *
	 * @param array $atts Атрибуты.
	 */
	public static function shortcode_legal( $atts ): string {
		$atts = shortcode_atts( array( 'key' => '' ), $atts, 'wcm_legal' );
		$key  = sanitize_key( (string) $atts['key'] );

		return '' === $key ? '' : esc_html( WCM_Legal_Data::display( $key ) );
	}

	/**
	 * Шорткод ссылки «Настройки cookies».
	 *
	 * @param array $atts Атрибуты.
	 */
	public static function shortcode_settings_link( $atts ): string {
		$atts = shortcode_atts(
			array( 'text' => __( 'Настройки cookies', 'wp-consent-manager' ) ),
			$atts,
			'wcm_cookie_settings_link'
		);

		return sprintf(
			'<a href="#wcm-settings" class="wcm-open-settings" data-wcm-action="open_settings">%s</a>',
			esc_html( (string) $atts['text'] )
		);
	}

	/**
	 * Список плейсхолдеров для справки в админке.
	 */
	public static function reference(): array {
		return array_keys( self::map() );
	}
}
