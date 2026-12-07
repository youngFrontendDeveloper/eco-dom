<?php
/**
 * Трекеры: интерфейс, реестр, пресеты (Яндекс и др.).
 *
 * @package WP_Consent_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Трекер, который подключается только при наличии согласия.
 */
interface WCM_Tracker {

	/**
	 * Машинный id.
	 */
	public function id(): string;

	/**
	 * Человеческое название.
	 */
	public function label(): string;

	/**
	 * Категория по умолчанию: analytics|marketing|verification.
	 */
	public function default_category(): string;

	/**
	 * Описание настроек трекера (для админки).
	 */
	public function fields(): array;

	/**
	 * Разметка подключения.
	 *
	 * @param array $config Конфигурация.
	 */
	public function render( array $config ): string;

	/**
	 * Достаточно ли данных для подключения.
	 *
	 * @param array $config Конфигурация.
	 */
	public function is_configured( array $config ): bool;
}

/**
 * Реестр трекеров и их вывод.
 */
class WCM_Trackers {

	/**
	 * Зарегистрированные трекеры.
	 *
	 * @var array<string,WCM_Tracker>
	 */
	private static array $registered = array();

	/**
	 * Хуки.
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register_defaults' ), 5 );
		add_action( 'wp_head', array( __CLASS__, 'render_head' ), 20 );
		add_action( 'wp_footer', array( __CLASS__, 'render_footer' ), 5 );
	}

	/**
	 * Регистрация встроенных трекеров.
	 */
	public static function register_defaults(): void {
		$trackers = apply_filters(
			'wcm_trackers',
			array(
				new WCM_Tracker_Yandex_Metrika(),
				new WCM_Tracker_Yandex_Appmetrica(),
				new WCM_Tracker_Yandex_Ads(),
				new WCM_Tracker_Generic(),
			)
		);

		foreach ( $trackers as $tracker ) {
			if ( $tracker instanceof WCM_Tracker ) {
				self::$registered[ $tracker->id() ] = $tracker;
			}
		}
	}

	/**
	 * Все зарегистрированные трекеры.
	 */
	public static function registered(): array {
		return self::$registered;
	}

	/**
	 * Трекер по id.
	 *
	 * @param string $id Идентификатор.
	 */
	public static function get( string $id ): ?WCM_Tracker {
		return self::$registered[ $id ] ?? null;
	}

	/**
	 * Настройки трекеров из опции.
	 */
	public static function entries(): array {
		$raw = WCM_Legal_Data::get( 'trackers', array() );

		return is_array( $raw ) ? $raw : array();
	}

	/**
	 * Вывод трекеров в head — только для разрешённых категорий.
	 */
	public static function render_head(): void {
		foreach ( self::entries() as $entry ) {
			if ( empty( $entry['enabled'] ) ) {
				continue;
			}

			$tracker = self::get( (string) ( $entry['id'] ?? '' ) );

			if ( ! $tracker ) {
				continue;
			}

			$category = (string) ( $entry['category'] ?? $tracker->default_category() );
			$allowed_categories = array( 'analytics', 'marketing', 'verification' );

			if ( ! in_array( $category, $allowed_categories, true ) ) {
				$category = $tracker->default_category();
			}

			if ( ! in_array( $category, $allowed_categories, true ) ) {
				continue;
			}

			$config = is_array( $entry['config'] ?? null ) ? $entry['config'] : array();

			if ( ! $tracker->is_configured( $config ) ) {
				continue;
			}

			// verification — не трекинг: согласия не требует.
			if ( 'verification' !== $category && ! WCM_Consent::allowed( $category ) ) {
				continue;
			}

			echo $tracker->render( $config ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	/**
	 * Consent Mode / событие об изменении согласия.
	 */
	public static function render_footer(): void {
		if ( ! WCM_Legal_Data::get( 'consent_mode', 0 ) ) {
			return;
		}

		$state = array(
			'analytics_storage'  => WCM_Consent::allowed( 'analytics' ) ? 'granted' : 'denied',
			'ad_storage'         => WCM_Consent::allowed( 'marketing' ) ? 'granted' : 'denied',
			'ad_user_data'       => WCM_Consent::allowed( 'marketing' ) ? 'granted' : 'denied',
			'ad_personalization' => WCM_Consent::allowed( 'marketing' ) ? 'granted' : 'denied',
		);

		$detail = array(
			'choices' => array(
				'technical' => true,
				'analytics' => WCM_Consent::allowed( 'analytics' ),
				'marketing' => WCM_Consent::allowed( 'marketing' ),
			),
		);

		printf(
			'<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag("consent","update",%1$s);document.dispatchEvent(new CustomEvent("wcm:consent_changed",{detail:%2$s}));</script>',
			wp_json_encode( $state ),
			wp_json_encode( $detail )
		);
	}
}

/**
 * Базовый предок трекеров: общие поля.
 */
abstract class WCM_Tracker_Base implements WCM_Tracker {

	/**
	 * Значение настройки с приведением к строке.
	 *
	 * @param array  $config Конфигурация.
	 * @param string $key    Ключ.
	 */
	protected function str( array $config, string $key ): string {
		return isset( $config[ $key ] ) ? trim( (string) $config[ $key ] ) : '';
	}

	/**
	 * Флаг настройки.
	 *
	 * @param array  $config Конфигурация.
	 * @param string $key    Ключ.
	 */
	protected function flag( array $config, string $key ): bool {
		return ! empty( $config[ $key ] );
	}
}

/**
 * Яндекс.Метрика.
 */
class WCM_Tracker_Yandex_Metrika extends WCM_Tracker_Base {

	/**
	 * Идентификатор.
	 */
	public function id(): string {
		return 'yandex_metrika';
	}

	/**
	 * Название.
	 */
	public function label(): string {
		return 'Яндекс.Метрика';
	}

	/**
	 * Категория по умолчанию.
	 */
	public function default_category(): string {
		return 'analytics';
	}

	/**
	 * Поля настроек.
	 */
	public function fields(): array {
		return array(
			'counter_id'      => 'Номер счётчика',
			'webvisor'        => 'Вебвизор (1/0)',
			'clickmap'        => 'Карта кликов (1/0)',
			'track_links'     => 'Внешние ссылки (1/0)',
			'accurate_bounce' => 'Точный показатель отказов (1/0)',
			'track_hash'      => 'Отслеживание хеша (1/0)',
			'ecommerce'       => 'Ecommerce (контейнер/строка)',
			'params'          => 'Доп. параметры (JSON)',
		);
	}

	/**
	 * Готов ли трекер.
	 *
	 * @param array $config Конфигурация.
	 */
	public function is_configured( array $config ): bool {
		return '' !== preg_replace( '/\D/', '', $this->str( $config, 'counter_id' ) );
	}

	/**
	 * Код счётчика.
	 *
	 * @param array $config Конфигурация.
	 */
	public function render( array $config ): string {
		$counter = preg_replace( '/\D/', '', $this->str( $config, 'counter_id' ) );

		if ( '' === $counter ) {
			return '';
		}

		$params = array(
			'clickmap'             => $this->flag( $config, 'clickmap' ),
			'trackLinks'           => $this->flag( $config, 'track_links' ),
			'accurateTrackBounce'  => $this->flag( $config, 'accurate_bounce' ),
			'webvisor'             => $this->flag( $config, 'webvisor' ),
			'trackHash'            => $this->flag( $config, 'track_hash' ),
		);

		$ecommerce = $this->str( $config, 'ecommerce' );

		if ( '' !== $ecommerce ) {
			$params['ecommerce'] = $ecommerce;
		}

		$extra = $this->str( $config, 'params' );

		if ( '' !== $extra ) {
			$decoded = json_decode( $extra, true );

			if ( is_array( $decoded ) ) {
				$params = array_merge( $params, $decoded );
			}
		}

		$snippet = '(function(m,e,t,r,i,k,a){m[i]=m[i]||function(){(m[i].a=m[i].a||[]).push(arguments)};'
			. 'm[i].l=1*new Date();for(var j=0;j<document.scripts.length;j++){if(document.scripts[j].src===r){return;}}'
			. 'k=e.createElement(t),a=e.getElementsByTagName(t)[0],k.async=1,k.src=r,a.parentNode.insertBefore(k,a)})'
			. "(window,document,'script','https://mc.yandex.ru/metrika/tag.js','ym');"
			. 'ym(' . $counter . ",'init'," . wp_json_encode( $params ) . ');';

		return '<!-- Yandex.Metrika counter -->'
			. '<script>' . $snippet . '</script>'
			. '<noscript><div><img src="https://mc.yandex.ru/watch/' . esc_attr( $counter )
			. '" style="position:absolute;left:-9999px" alt="" /></div></noscript>'
			. '<!-- /Yandex.Metrika counter -->';
	}
}

/**
 * Яндекс AppMetrica (аналитика).
 */
class WCM_Tracker_Yandex_Appmetrica extends WCM_Tracker_Base {

	/**
	 * Идентификатор.
	 */
	public function id(): string {
		return 'yandex_appmetrica';
	}

	/**
	 * Название.
	 */
	public function label(): string {
		return 'Яндекс AppMetrica';
	}

	/**
	 * Категория.
	 */
	public function default_category(): string {
		return 'analytics';
	}

	/**
	 * Поля.
	 */
	public function fields(): array {
		return array(
			'api_key'         => 'API-ключ счётчика',
			'application_id'  => 'Application ID',
			'init_params'     => 'Параметры инициализации (JSON)',
		);
	}

	/**
	 * Готов ли трекер.
	 *
	 * @param array $config Конфигурация.
	 */
	public function is_configured( array $config ): bool {
		return '' !== $this->str( $config, 'api_key' );
	}

	/**
	 * Код.
	 *
	 * @param array $config Конфигурация.
	 */
	public function render( array $config ): string {
		$api_key = $this->str( $config, 'api_key' );

		if ( '' === $api_key ) {
			return '';
		}

		$params = array(
			'accurateTrackBounce' => true,
			'trackCLicks'         => true,
		);

		$init = $this->str( $config, 'init_params' );

		if ( '' !== $init ) {
			$decoded = json_decode( $init, true );

			if ( is_array( $decoded ) ) {
				$params = array_merge( $params, $decoded );
			}
		}

		$snippet = '(function(m,e,t,r,i,k,a){m[i]=m[i]||function(){(m[i].a=m[i].a||[]).push(arguments)};'
			. 'm[i].l=1*new Date();for(var j=0;j<document.scripts.length;j++){if(document.scripts[j].src===r){return;}}'
			. 'k=e.createElement(t),a=e.getElementsByTagName(t)[0],k.async=1,k.src=r,a.parentNode.insertBefore(k,a)})'
			. "(window,document,'script','https://mc.yandex.ru/metrika/tag.js','ym');"
			. "ym(" . wp_json_encode( $api_key ) . ",'init'," . wp_json_encode( $params ) . ');';

		return '<!-- Yandex.AppMetrica --><script>' . $snippet . '</script><!-- /Yandex.AppMetrica -->';
	}
}

/**
 * Яндекс Реклама / ретаргетинг (рекламная категория).
 */
class WCM_Tracker_Yandex_Ads extends WCM_Tracker_Base {

	/**
	 * Идентификатор.
	 */
	public function id(): string {
		return 'yandex_ads';
	}

	/**
	 * Название.
	 */
	public function label(): string {
		return 'Яндекс Реклама (пиксель)';
	}

	/**
	 * Категория.
	 */
	public function default_category(): string {
		return 'marketing';
	}

	/**
	 * Поля.
	 */
	public function fields(): array {
		return array(
			'counter_id' => 'Номер счётчика ретаргетинга',
			'goal'       => 'Цель (строка)',
		);
	}

	/**
	 * Готов ли трекер.
	 *
	 * @param array $config Конфигурация.
	 */
	public function is_configured( array $config ): bool {
		return '' !== preg_replace( '/\D/', '', $this->str( $config, 'counter_id' ) );
	}

	/**
	 * Код.
	 *
	 * @param array $config Конфигурация.
	 */
	public function render( array $config ): string {
		$counter = preg_replace( '/\D/', '', $this->str( $config, 'counter_id' ) );

		if ( '' === $counter ) {
			return '';
		}

		$goal = $this->str( $config, 'goal' );

		$code = '(function(w,d,n,c){w[n]=w[n]||function(){(w[n].a=w[n].a||[]).push(arguments)};'
			. 'var s=d.createElement("script");s.async=true;s.src="https://yastatic.net/ads/pixel.js";'
			. 'd.head.appendChild(s);})(window,document,"yaCounter' . $counter . '");';

		if ( '' !== $goal ) {
			$code .= 'yaCounter' . $counter . '.reachGoal(' . wp_json_encode( $goal ) . ');';
		}

		return '<!-- Yandex.Ads pixel --><script>' . $code . '</script><!-- /Yandex.Ads pixel -->';
	}
}

/**
 * Произвольный код: верификационные метки, кастомные пиксели.
 */
class WCM_Tracker_Generic extends WCM_Tracker_Base {

	/**
	 * Идентификатор.
	 */
	public function id(): string {
		return 'generic';
	}

	/**
	 * Название.
	 */
	public function label(): string {
		return 'Произвольный код / метка подтверждения';
	}

	/**
	 * Категория.
	 */
	public function default_category(): string {
		return 'verification';
	}

	/**
	 * Поля.
	 */
	public function fields(): array {
		return array(
			'code' => 'HTML-код',
			'note' => 'Комментарий',
		);
	}

	/**
	 * Готов ли трекер.
	 *
	 * @param array $config Конфигурация.
	 */
	public function is_configured( array $config ): bool {
		return '' !== $this->str( $config, 'code' );
	}

	/**
	 * Код выводится как есть — заполняется администратором сайта.
	 *
	 * @param array $config Конфигурация.
	 */
	public function render( array $config ): string {
		return $this->str( $config, 'code' );
	}
}
