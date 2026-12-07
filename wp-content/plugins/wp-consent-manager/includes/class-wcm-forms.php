<?php
/**
 * Формы: интерфейс адаптера, реестр, универсальная привязка согласий.
 *
 * @package WP_Consent_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Адаптер конкретного плагина форм.
 */
interface WCM_Form_Adapter {

	/**
	 * Машинный id.
	 */
	public function id(): string;

	/**
	 * Название.
	 */
	public function label(): string;

	/**
	 * Активен ли (установлен соответствующий плагин).
	 */
	public function is_active(): bool;

	/**
	 * Подписка на серверные хуки.
	 */
	public function hooks(): void;
}

/**
 * Реестр адаптеров и общая логика сохранения/валидации согласия.
 */
class WCM_Forms {

	/**
	 * Активные адаптеры.
	 *
	 * @var array<string,WCM_Form_Adapter>
	 */
	private static array $adapters = array();

	/**
	 * Хуки.
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register_adapters' ), 20 );
		add_action( 'wcm_attach_consent', array( __CLASS__, 'attach' ), 10, 2 );
	}

	/**
	 * Регистрация адаптеров (только если плагин установлен).
	 */
	public static function register_adapters(): void {
		$list = apply_filters(
			'wcm_form_adapters',
			array(
				new WCM_Form_Adapter_CF7(),
				new WCM_Form_Adapter_WPForms(),
				new WCM_Form_Adapter_Elementor(),
				new WCM_Form_Adapter_Fluent(),
				new WCM_Form_Adapter_Gravity(),
			)
		);

		foreach ( $list as $adapter ) {
			if ( ! $adapter instanceof WCM_Form_Adapter || ! $adapter->is_active() ) {
				continue;
			}

			self::$adapters[ $adapter->id() ] = $adapter;
			$adapter->hooks();
		}
	}

	/**
	 * Активные адаптеры.
	 */
	public static function adapters(): array {
		return self::$adapters;
	}

	/**
	 * Payload из POST (универсальный уровень A).
	 */
	public static function payload_from_request(): ?array {
		$raw = isset( $_POST['wcm_payload'] ) ? (string) wp_unslash( $_POST['wcm_payload'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( '' === $raw ) {
			return null;
		}

		$normalized = strtr( $raw, '-_', '+/' );
		$decoded    = base64_decode( $normalized, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		if ( false === $decoded ) {
			return null;
		}

		$data = json_decode( $decoded, true );

		return is_array( $data ) ? self::sanitize_payload( $data ) : null;
	}

	/**
	 * Payload из REST-параметров.
	 *
	 * @param array $params Параметры запроса.
	 */
	public static function payload_from_params( array $params ): ?array {
		if ( empty( $params['choices'] ) && empty( $params['checkbox'] ) ) {
			return null;
		}

		return self::sanitize_payload( $params );
	}

	/**
	 * Очистка входных данных.
	 *
	 * @param array $data Данные.
	 */
	public static function sanitize_payload( array $data ): array {
		$uid = isset( $data['uid'] ) ? (string) $data['uid'] : '';

		return array(
			'cookies_consent_value'         => WCM_Consent::normalize_choices( $data['choices'] ?? array() ),
			'consent_checkbox'              => ! empty( $data['checkbox'] ),
			'cookies_version'               => sanitize_text_field( (string) ( $data['cookie_version'] ?? '' ) ),
			'policy_version'                => sanitize_text_field( (string) ( $data['policy_version'] ?? '' ) ),
			'consent_to_processing_version' => sanitize_text_field( (string) ( $data['consent_to_processing_version'] ?? '' ) ),
			'offer_version'                 => sanitize_text_field( (string) ( $data['offer_version'] ?? '' ) ),
			'consent_uid'                   => WCM_Request::is_uuid( $uid ) ? $uid : '',
			'form_id'                       => sanitize_text_field( (string) ( $data['form_id'] ?? '' ) ),
		);
	}

	/**
	 * Валидация чекбокса и версий документов.
	 *
	 * @param array $payload Данные согласия.
	 * @return true|WP_Error
	 */
	public static function validate( array $payload ) {
		if ( empty( $payload['consent_checkbox'] ) ) {
			return new WP_Error(
				'wcm_checkbox_required',
				__( 'Отметьте согласие на обработку персональных данных.', 'wp-consent-manager' ),
				array( 'status' => 422 )
			);
		}

		$actual = array(
			'cookies_version'               => (string) WCM_Legal_Data::get( 'cookie_version', '' ),
			'policy_version'                => (string) WCM_Legal_Data::get( 'policy_version', '' ),
			'consent_to_processing_version' => (string) WCM_Legal_Data::get( 'consent_version', '' ),
			'offer_version'                 => (string) WCM_Legal_Data::get( 'offer_version', '' ),
		);

		$allowed = WCM_Consent::allowed_versions();
		$stale   = array();

		foreach ( $actual as $field => $current ) {
			$given = (string) $payload[ $field ];

			if ( '' === $given || $given === $current ) {
				continue;
			}

			if ( in_array( $given, $allowed, true ) ) {
				continue;
			}

			$stale[] = $field;
		}

		if ( ! empty( $stale ) ) {
			return new WP_Error(
				'consent_outdated',
				__( 'Документы обновились. Подтвердите согласие заново.', 'wp-consent-manager' ),
				array(
					'status'          => 409,
					'outdated_fields' => $stale,
				)
			);
		}

		return true;
	}

	/**
	 * Запись согласия, привязанного к заявке.
	 *
	 * @param array $payload Данные согласия.
	 * @param array $context Контекст: order_id, form_source.
	 * @return int ID записи.
	 */
	public static function store( array $payload, array $context = array() ): int {
		global $wpdb;

		$user = wp_get_current_user();

		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			WCM_DB::table( 'form_consents' ),
			array(
				'order_id'                      => (string) ( $context['order_id'] ?? '' ),
				'form_id'                       => (string) $payload['form_id'],
				'form_source'                   => (string) ( $context['form_source'] ?? 'unknown' ),
				'user_id'                       => $user->ID ? (int) $user->ID : 0,
				'username'                      => $user->ID ? (string) $user->user_login : '',
				'consent_uid'                   => (string) $payload['consent_uid'],
				'cookies_consent_value'         => (string) wp_json_encode( $payload['cookies_consent_value'] ),
				'consent_checkbox'              => $payload['consent_checkbox'] ? 1 : 0,
				'cookies_version'               => (string) $payload['cookies_version'],
				'policy_version'                => (string) $payload['policy_version'],
				'consent_to_processing_version' => (string) $payload['consent_to_processing_version'],
				'offer_version'                 => (string) $payload['offer_version'],
				'created_at'                    => WCM_DB::now(),
				'ip'                            => WCM_Request::ip(),
				'user_agent'                    => WCM_Request::user_agent(),
				'page_url'                      => WCM_Request::page_url(),
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( false === $inserted || (int) $wpdb->insert_id < 1 ) {
			return 0;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Запись согласия и заявки в одной транзакции.
	 *
	 * Используется адаптерами, когда заявку создаёт сам плагин,
	 * и интеграторами через хук wcm_store_order_with_consent.
	 *
	 * @param array    $payload Данные согласия.
	 * @param array    $context Контекст.
	 * @param callable $order_writer Функция, создающая заявку. Получает record_id.
	 * @return array{record_id:int,order_id:mixed}
	 * @throws Throwable При ошибке заявки или согласия — полный откат.
	 */
	public static function store_with_order( array $payload, array $context, callable $order_writer ): array {
		return WCM_DB::transaction(
			static function () use ( $payload, $context, $order_writer ) {
				$record_id = self::store( $payload, $context );

				if ( $record_id < 1 ) {
					throw new RuntimeException( 'Could not save form consent.' );
				}

				$order_id  = $order_writer( $record_id );

				if ( $order_id ) {
					global $wpdb;

					$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						WCM_DB::table( 'form_consents' ),
						array( 'order_id' => (string) $order_id ),
						array( 'id' => $record_id ),
						array( '%s' ),
						array( '%d' )
					);
				}

				return array(
					'record_id' => $record_id,
					'order_id'  => $order_id,
				);
			}
		);
	}

	/**
	 * Привязка записи согласия к заявке (когда id заказа появился).
	 *
	 * @param mixed $order_id  ID заявки.
	 * @param array $context   Контекст, может содержать record_id.
	 */
	public static function attach( $order_id, $context = array() ): void {
		global $wpdb;

		$record_id = 0;

		if ( is_array( $context ) && isset( $context['record_id'] ) ) {
			$record_id = (int) $context['record_id'];
		}

		if ( ! $record_id && isset( $_POST['wcm_consent_record_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$record_id = (int) $_POST['wcm_consent_record_id'];
		}

		if ( ! $record_id || ! $order_id ) {
			return;
		}

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			WCM_DB::table( 'form_consents' ),
			array( 'order_id' => (string) $order_id ),
			array( 'id' => $record_id ),
			array( '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Шорткод скрытых полей для ручных форм.
	 */
	public static function shortcode_fields(): string {
		return '<input type="hidden" name="wcm_payload" value="">'
			. wp_nonce_field( 'wcm_form', 'wcm_form_nonce', true, false );
	}

	/**
	 * Шорткод чекбокса согласия.
	 *
	 * @param array $atts Атрибуты.
	 */
	public static function shortcode_checkbox( $atts ): string {
		$atts = shortcode_atts(
			array(
				'label' => __( 'Я даю свое согласие на обработку моих персональных данных', 'wp-consent-manager' ),
				'name'  => 'consent_checkbox',
			),
			$atts,
			'wcm_consent_checkbox'
		);

		return sprintf(
			'<label class="wcm-consent-checkbox"><input type="checkbox" name="%s" value="1" required> <span>%s</span></label>',
			esc_attr( (string) $atts['name'] ),
			esc_html( (string) $atts['label'] )
		);
	}
}

/**
 * Contact Form 7.
 */
class WCM_Form_Adapter_CF7 implements WCM_Form_Adapter {

	/**
	 * Идентификатор.
	 */
	public function id(): string {
		return 'cf7';
	}

	/**
	 * Название.
	 */
	public function label(): string {
		return 'Contact Form 7';
	}

	/**
	 * Активен ли плагин.
	 */
	public function is_active(): bool {
		return class_exists( 'WPCF7_ContactForm' );
	}

	/**
	 * Хуки.
	 */
	public function hooks(): void {
		add_filter( 'wpcf7_validate', array( $this, 'validate' ), 20, 2 );
		add_action( 'wpcf7_submit', array( $this, 'after_submit' ), 10, 2 );
	}

	/**
	 * Серверная валидация.
	 *
	 * @param mixed $result Результат валидации.
	 * @param array $tags   Теги формы.
	 * @return mixed
	 */
	public function validate( $result, $tags ) {
		$payload = WCM_Forms::payload_from_request();

		if ( null === $payload ) {
			return $result;
		}

		$check = WCM_Forms::validate( $payload );

		if ( is_wp_error( $check ) ) {
			$tag = ! empty( $tags[0] ) ? $tags[0]->name : 'your-message';
			$result->invalidate( $tag, $check->get_error_message() );
		}

		return $result;
	}

	/**
	 * После успешной отправки.
	 *
	 * @param mixed $contact_form Форма.
	 * @param array $result       Результат.
	 */
	public function after_submit( $contact_form, $result ): void {
		$status = (string) ( $result['status'] ?? '' );

		if ( in_array( $status, array( 'validation_failed', 'spam', 'aborted' ), true ) ) {
			return;
		}

		$payload = WCM_Forms::payload_from_request();

		if ( null === $payload ) {
			return;
		}

		$id = WCM_Forms::store(
			$payload,
			array(
				'form_id'     => (string) $contact_form->id(),
				'form_source' => 'cf7',
			)
		);

		WCM_Audit::log( 'form_consent_stored', array( 'source' => 'cf7' ), $id );
	}
}

/**
 * WPForms.
 */
class WCM_Form_Adapter_WPForms implements WCM_Form_Adapter {

	/**
	 * Идентификатор.
	 */
	public function id(): string {
		return 'wpforms';
	}

	/**
	 * Название.
	 */
	public function label(): string {
		return 'WPForms';
	}

	/**
	 * Активен ли плагин.
	 */
	public function is_active(): bool {
		return function_exists( 'wpforms' );
	}

	/**
	 * Хуки.
	 */
	public function hooks(): void {
		add_action( 'wpforms_process', array( $this, 'validate' ), 5, 3 );
		add_action( 'wpforms_process_complete', array( $this, 'after' ), 10, 4 );
	}

	/**
	 * Валидация.
	 *
	 * @param array $fields    Поля.
	 * @param array $entry     Запись.
	 * @param array $form_data Данные формы.
	 */
	public function validate( $fields, $entry, $form_data ): void {
		$payload = WCM_Forms::payload_from_request();

		if ( null === $payload ) {
			return;
		}

		$check = WCM_Forms::validate( $payload );

		if ( is_wp_error( $check ) && function_exists( 'wpforms' ) && isset( wpforms()->process ) ) {
			$form_id = (int) ( $form_data['id'] ?? 0 );
			$errors  = wpforms()->process->errors;
			$errors[ $form_id ]['header']  = esc_html( $check->get_error_message() );
			wpforms()->process->errors = $errors;
		}
	}

	/**
	 * После отправки.
	 *
	 * @param array $fields    Поля.
	 * @param array $entry     Запись.
	 * @param array $form_data Данные формы.
	 * @param int   $entry_id  ID записи.
	 */
	public function after( $fields, $entry, $form_data, $entry_id ): void {
		$payload = WCM_Forms::payload_from_request();

		if ( null === $payload ) {
			return;
		}

		WCM_Forms::store(
			$payload,
			array(
				'form_id'     => (string) ( $form_data['id'] ?? '' ),
				'form_source' => 'wpforms',
				'order_id'    => (string) $entry_id,
			)
		);
	}
}

/**
 * Elementor Forms.
 */
class WCM_Form_Adapter_Elementor implements WCM_Form_Adapter {

	/**
	 * Идентификатор.
	 */
	public function id(): string {
		return 'elementor';
	}

	/**
	 * Название.
	 */
	public function label(): string {
		return 'Elementor Forms';
	}

	/**
	 * Активен ли плагин.
	 */
	public function is_active(): bool {
		return class_exists( '\ElementorPro\Plugin' );
	}

	/**
	 * Хуки.
	 */
	public function hooks(): void {
		add_action( 'elementor_pro/forms/validation', array( $this, 'validate' ), 10, 2 );
		add_action( 'elementor_pro/forms/new_record', array( $this, 'after' ), 10, 2 );
	}

	/**
	 * Валидация.
	 *
	 * @param mixed $record       Запись.
	 * @param mixed $ajax_handler Обработчик.
	 */
	public function validate( $record, $ajax_handler ): void {
		$payload = WCM_Forms::payload_from_request();

		if ( null === $payload ) {
			return;
		}

		$check = WCM_Forms::validate( $payload );

		if ( is_wp_error( $check ) && is_object( $ajax_handler ) && method_exists( $ajax_handler, 'add_error' ) ) {
			$ajax_handler->add_error( 'wcm-consent', $check->get_error_message() );
		}
	}

	/**
	 * После отправки.
	 *
	 * @param mixed $record  Запись.
	 * @param mixed $handler Обработчик.
	 */
	public function after( $record, $handler ): void {
		$payload = WCM_Forms::payload_from_request();

		if ( null === $payload ) {
			return;
		}

		$settings = method_exists( $record, 'get' ) ? $record->get( 'form_settings' ) : array();

		WCM_Forms::store(
			$payload,
			array(
				'form_id'     => (string) ( $settings['id'] ?? '' ),
				'form_source' => 'elementor',
				'order_id'    => (string) ( $settings['id'] ?? '' ),
			)
		);
	}
}

/**
 * Fluent Forms.
 */
class WCM_Form_Adapter_Fluent implements WCM_Form_Adapter {

	/**
	 * Идентификатор.
	 */
	public function id(): string {
		return 'fluent';
	}

	/**
	 * Название.
	 */
	public function label(): string {
		return 'Fluent Forms';
	}

	/**
	 * Активен ли плагин.
	 */
	public function is_active(): bool {
		return defined( 'FLUENTFORM' );
	}

	/**
	 * Хуки.
	 */
	public function hooks(): void {
		add_filter( 'fluentform/validation_errors', array( $this, 'validate' ), 10, 4 );
		add_action( 'fluentform/submission_inserted', array( $this, 'after' ), 10, 3 );
	}

	/**
	 * Валидация.
	 *
	 * @param array $errors    Ошибки.
	 * @param mixed $form_data Данные формы.
	 * @param mixed $form      Форма.
	 * @param array $fields    Поля.
	 * @return array
	 */
	public function validate( $errors, $form_data, $form, $fields ) {
		$payload = WCM_Forms::payload_from_request();

		if ( null === $payload ) {
			return $errors;
		}

		$check = WCM_Forms::validate( $payload );

		if ( is_wp_error( $check ) ) {
			$errors['wcm-consent'] = $check->get_error_message();
		}

		return $errors;
	}

	/**
	 * После отправки.
	 *
	 * @param int   $entry_id  ID записи.
	 * @param mixed $form_data Данные формы.
	 * @param mixed $form      Форма.
	 */
	public function after( $entry_id, $form_data, $form ): void {
		$payload = WCM_Forms::payload_from_request();

		if ( null === $payload ) {
			return;
		}

		WCM_Forms::store(
			$payload,
			array(
				'form_id'     => (string) ( $form->id ?? '' ),
				'form_source' => 'fluent',
				'order_id'    => (string) $entry_id,
			)
		);
	}
}

/**
 * Gravity Forms.
 */
class WCM_Form_Adapter_Gravity implements WCM_Form_Adapter {

	/**
	 * Идентификатор.
	 */
	public function id(): string {
		return 'gravity';
	}

	/**
	 * Название.
	 */
	public function label(): string {
		return 'Gravity Forms';
	}

	/**
	 * Активен ли плагин.
	 */
	public function is_active(): bool {
		return class_exists( 'GFForms' );
	}

	/**
	 * Хуки.
	 */
	public function hooks(): void {
		add_filter( 'gform_validation', array( $this, 'validate' ), 10, 2 );
		add_action( 'gform_after_submission', array( $this, 'after' ), 10, 2 );
	}

	/**
	 * Валидация.
	 *
	 * @param array $validation_result Результат.
	 * @param mixed $context           Контекст.
	 * @return array
	 */
	public function validate( $validation_result, $context ) {
		$payload = WCM_Forms::payload_from_request();

		if ( null === $payload ) {
			return $validation_result;
		}

		$check = WCM_Forms::validate( $payload );

		if ( is_wp_error( $check ) && ! empty( $validation_result['form']['fields'] ) ) {
			$validation_result['is_valid'] = false;
			$validation_result['form']['fields'][0]->failed_validation = true;
			$validation_result['form']['fields'][0]->validation_message = esc_html( $check->get_error_message() );
		}

		return $validation_result;
	}

	/**
	 * После отправки.
	 *
	 * @param array $entry Запись.
	 * @param array $form  Форма.
	 */
	public function after( $entry, $form ): void {
		$payload = WCM_Forms::payload_from_request();

		if ( null === $payload ) {
			return;
		}

		WCM_Forms::store(
			$payload,
			array(
				'form_id'     => (string) ( $form['id'] ?? '' ),
				'form_source' => 'gravity',
				'order_id'    => (string) ( $entry['id'] ?? '' ),
			)
		);
	}
}
