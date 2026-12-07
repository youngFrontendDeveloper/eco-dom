<?php
/**
 * Баннер согласия: рендер, ассеты, HTTPS.
 *
 * @package WP_Consent_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Серверный рендер баннера и подключение ассетов.
 */
class WCM_Banner {

	/**
	 * Хуки.
	 */
	public static function init(): void {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_footer', array( __CLASS__, 'render' ), 100 );
		// add_action( 'wp_footer', array( __CLASS__, 'render' ), 100 );
		add_action( 'wp_footer', array( __CLASS__, 'footer_link' ), 101 );
		add_filter( 'wp_headers', array( __CLASS__, 'headers' ) );
		add_action( 'template_redirect', array( __CLASS__, 'force_https' ), 1 );
	}

	/**
	 * Стили и скрипт баннера.
	 */
	public static function assets(): void {
		if ( is_admin() ) {
			return;
		}

		wp_enqueue_style( 'wcm-banner', WCM_URL . 'assets/banner.css', array(), WCM_VERSION );
		wp_enqueue_script( 'wcm-banner', WCM_URL . 'assets/banner.js', array(), WCM_VERSION, true );

		wp_localize_script(
			'wcm-banner',
			'WCM_CFG',
			array(
				'restUrl'         => esc_url_raw( rest_url( 'wcm/v1/consent' ) ),
				'nonce'           => wp_create_nonce( 'wp_rest' ),
				'cookieName'      => WCM_Consent::COOKIE,
				'version'         => (string) WCM_Legal_Data::get( 'cookie_version' ),
				'allowedVersions' => WCM_Consent::allowed_versions(),
				'retentionDays'   => (int) WCM_Legal_Data::get( 'cookie_retention_days' ),
				'locked'          => WCM_Consent::locked_categories(),
				'policyVersion'   => (string) WCM_Legal_Data::get( 'policy_version' ),
				'consentVersion'  => (string) WCM_Legal_Data::get( 'consent_version' ),
				'offerVersion'    => (string) WCM_Legal_Data::get( 'offer_version' ),
				'i18n'            => array(
					'checkbox' => __( 'Отметьте согласие на обработку персональных данных.', 'wp-consent-manager' ),
					'error'    => __( 'Не удалось сохранить выбор. Попробуйте ещё раз.', 'wp-consent-manager' ),
				),
			)
		);
	}

	/**
	 * Редирект на HTTPS, если включено.
	 */
	public static function force_https(): void {
		if ( is_ssl() || ! WCM_Legal_Data::get( 'https_redirect', 0 ) ) {
			return;
		}

		if ( is_admin() || wp_doing_ajax() ) {
			return;
		}

		$host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';

		wp_safe_redirect( esc_url_raw( 'https://' . $host . $uri ), 301 );
		exit;
	}

	/**
	 * HSTS.
	 *
	 * @param array $headers Заголовки.
	 * @return array
	 */
	public static function headers( array $headers ): array {
		if ( WCM_Legal_Data::get( 'hsts', 0 ) && is_ssl() ) {
			$headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
		}

		return $headers;
	}

	/**
	 * Нужно ли рендерить баннер на этой странице.
	 */
	public static function should_render(): bool {
		if ( is_admin() || wp_doing_ajax() || is_feed() || is_robots() ) {
			return false;
		}

		if ( WCM_Legal_Data::get( 'hide_for_admins', 0 ) && current_user_can( 'manage_options' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Разметка баннера.
	 */
	public static function render(): void {
		if ( ! self::should_render() ) {
			return;
		}

		$title = (string) WCM_Legal_Data::get( 'banner_title', '' );
		$text  = WCM_Placeholders::render( (string) WCM_Legal_Data::get( 'banner_text', '' ) );

		$current  = WCM_Consent::current();
		$choices  = is_array( $current['c'] ?? null ) ? $current['c'] : WCM_Consent::default_choices();
		$position = (string) WCM_Legal_Data::get( 'banner_position', 'bottom' );

		?>
		<div id="wcm-root"
			class="wcm wcm--<?php echo esc_attr( $position ); ?>"
			data-wcm-needs-consent="<?php echo $current ? '0' : '1'; ?>"
			data-wcm-version="<?php echo esc_attr( (string) WCM_Legal_Data::get( 'cookie_version' ) ); ?>"
			data-wcm-state="<?php echo esc_attr( (string) wp_json_encode( $choices ) ); ?>"
			data-wcm-uid="<?php echo esc_attr( (string) ( $current['u'] ?? '' ) ); ?>"<?php echo $current ? ' hidden' : ''; ?>>

			<div class="wcm__banner" role="dialog" aria-modal="false" aria-labelledby="wcm-title" aria-describedby="wcm-desc">
				<div class="wcm__text">
					<p class="wcm__title" id="wcm-title"><?php echo esc_html( $title ); ?></p>
					<div class="wcm__desc" id="wcm-desc"><?php echo wp_kses_post( $text ); ?></div>
				</div>

				<div class="wcm__actions">
					<button type="button" class="wcm__btn" data-wcm-action="accept_all"><?php esc_html_e( 'Принять все', 'wp-consent-manager' ); ?></button>
					<button type="button" class="wcm__btn" data-wcm-action="reject_all"><?php esc_html_e( 'Отклонить все', 'wp-consent-manager' ); ?></button>
					<button type="button" class="wcm__btn" data-wcm-action="open_settings"><?php esc_html_e( 'Настроить', 'wp-consent-manager' ); ?></button>
				</div>

				<div class="wcm__panel" hidden aria-label="<?php esc_attr_e( 'Настройки cookies', 'wp-consent-manager' ); ?>">
					<?php foreach ( WCM_Consent::categories() as $key => $label ) : ?>
						<?php $is_locked = in_array( $key, WCM_Consent::locked_categories(), true ); ?>
						<label class="wcm__opt">
							<input type="checkbox"
								name="wcm-cat-<?php echo esc_attr( $key ); ?>"
								value="1"
								data-wcm-category="<?php echo esc_attr( $key ); ?>"
								<?php checked( ! empty( $choices[ $key ] ) ); ?>
								<?php disabled( $is_locked ); ?>>
							<span class="wcm__opt-label"><?php echo esc_html( $label ); ?></span>
							<?php if ( $is_locked ) : ?>
								<span class="wcm__opt-note"><?php esc_html_e( 'всегда включены', 'wp-consent-manager' ); ?></span>
							<?php endif; ?>
						</label>
					<?php endforeach; ?>

					<div class="wcm__actions wcm__actions--panel">
						<button type="button" class="wcm__btn" data-wcm-action="save"><?php esc_html_e( 'Сохранить выбор', 'wp-consent-manager' ); ?></button>
						<button type="button" class="wcm__btn" data-wcm-action="reject_all"><?php esc_html_e( 'Отклонить все', 'wp-consent-manager' ); ?></button>
						<button type="button" class="wcm__btn" data-wcm-action="close"><?php esc_html_e( 'Закрыть', 'wp-consent-manager' ); ?></button>
					</div>
				</div>

				<button type="button" class="wcm__close" data-wcm-action="dismiss" aria-label="<?php esc_attr_e( 'Закрыть без выбора', 'wp-consent-manager' ); ?>">&times;</button>
			</div>
		</div>
		<?php
	}

	/**
	 * Постоянная ссылка «Настройки cookies».
	 */
	public static function footer_link(): void {
		if ( ! self::should_render() || ! WCM_Legal_Data::get( 'footer_link', 0 ) ) {
			return;
		}

		printf(
			'<div class="wcm-footer-link"><a href="#wcm-settings" class="wcm-open-settings" data-wcm-action="open_settings">%s</a></div>',
			esc_html__( 'Настройки cookies', 'wp-consent-manager' )
		);
	}
}
