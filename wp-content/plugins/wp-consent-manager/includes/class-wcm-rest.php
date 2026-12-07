<?php
/**
 * REST-эндпоинты плагина.
 *
 * @package WP_Consent_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Приём согласий с фронтенда.
 */
class WCM_Rest {

	/**
	 * Хуки.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Маршруты.
	 */
	public static function routes(): void {
		register_rest_route(
			'wcm/v1',
			'/consent',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_consent' ),
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'post_consent' ),
					'permission_callback' => array( __CLASS__, 'check_permission' ),
				),
			)
		);

		register_rest_route(
			'wcm/v1',
			'/form-consent',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'post_form_consent' ),
				'permission_callback' => array( __CLASS__, 'check_permission' ),
			)
		);
	}

	/**
	 * Nonce + простой rate limit по IP.
	 *
	 * @param WP_REST_Request $request Запрос.
	 * @return true|WP_Error
	 */
	public static function check_permission( WP_REST_Request $request ) {
		$nonce = (string) $request->get_header( 'X-WP-Nonce' );

		if ( '' === $nonce ) {
			$nonce = (string) $request->get_param( '_wpnonce' );
		}

		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new WP_Error( 'wcm_bad_nonce', __( 'Сессия устарела, обновите страницу.', 'wp-consent-manager' ), array( 'status' => 403 ) );
		}

		$limit  = max( 5, (int) WCM_Legal_Data::get( 'rate_limit', 30 ) );
		$key    = 'wcm_rl_' . md5( WCM_Request::ip() );
		$bucket = get_transient( $key );

		if ( false === $bucket ) {
			set_transient( $key, 1, MINUTE_IN_SECONDS );
		} elseif ( (int) $bucket >= $limit ) {
			return new WP_Error( 'wcm_rate_limited', __( 'Слишком много запросов. Попробуйте позже.', 'wp-consent-manager' ), array( 'status' => 429 ) );
		} else {
			set_transient( $key, (int) $bucket + 1, MINUTE_IN_SECONDS );
		}

		return true;
	}

	/**
	 * Текущее состояние согласия.
	 */
	public static function get_consent(): WP_REST_Response {
		$data = WCM_Consent::current();

		return new WP_REST_Response(
			array(
				'consent'  => $data,
				'version'  => (string) WCM_Legal_Data::get( 'cookie_version' ),
				'required' => null === $data,
			),
			200
		);
	}

	/**
	 * Сохранить решение по cookies.
	 *
	 * @param WP_REST_Request $request Запрос.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function post_consent( WP_REST_Request $request ) {
		if ( ! WCM_Install::tables_exist() ) {
			return new WP_Error( 'wcm_no_tables', __( 'Схема БД не готова.', 'wp-consent-manager' ), array( 'status' => 500 ) );
		}

		$action  = sanitize_key( (string) $request->get_param( 'action' ) );
		$allowed = array( 'accept_all', 'reject_all', 'custom', 'withdraw', 'reject_implicit' );

		if ( ! in_array( $action, $allowed, true ) ) {
			$action = 'custom';
		}

		$uid = (string) $request->get_param( 'uid' );
		$uid = WCM_Request::is_uuid( $uid ) ? $uid : WCM_Request::uuid();

		if ( 'accept_all' === $action ) {
			$choices = array(
				'technical' => true,
				'analytics' => true,
				'marketing' => true,
			);
		} elseif ( in_array( $action, array( 'reject_all', 'withdraw', 'reject_implicit' ), true ) ) {
			$choices = WCM_Consent::default_choices();
		} else {
			$choices = WCM_Consent::normalize_choices( $request->get_param( 'choices' ) );
		}

		$record_id = WCM_Consent::record(
			array(
				'consent_uid' => $uid,
				'choices'     => $choices,
				'action'      => $action,
			)
		);

		if ( $record_id < 1 ) {
			return new WP_Error( 'wcm_consent_save_failed', __( 'Не удалось сохранить выбор согласия. Попробуйте позже.', 'wp-consent-manager' ), array( 'status' => 500 ) );
		}

		$payload = WCM_Consent::cookie_payload( $uid, $choices );
		WCM_Consent::send_cookie( $payload );

		return new WP_REST_Response(
			array(
				'ok'      => true,
				'uid'     => $uid,
				'choices' => $choices,
				'version' => (string) WCM_Legal_Data::get( 'cookie_version' ),
				'cookie'  => $payload,
				'action'  => $action,
			),
			200
		);
	}

	/**
	 * Сохранить согласие, привязанное к форме (уровень A — AJAX-формы без наших полей).
	 *
	 * @param WP_REST_Request $request Запрос.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function post_form_consent( WP_REST_Request $request ) {
		$payload = WCM_Forms::payload_from_params( (array) $request->get_params() );

		if ( null === $payload ) {
			return new WP_Error( 'wcm_bad_payload', __( 'Некорректные данные формы.', 'wp-consent-manager' ), array( 'status' => 400 ) );
		}

		$check = WCM_Forms::validate( $payload );

		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$id = WCM_Forms::store( $payload, array( 'form_source' => 'rest' ) );

		if ( $id < 1 ) {
			return new WP_Error( 'wcm_form_consent_save_failed', __( 'Не удалось сохранить согласие формы. Попробуйте позже.', 'wp-consent-manager' ), array( 'status' => 500 ) );
		}

		return new WP_REST_Response(
			array(
				'ok'        => true,
				'record_id' => $id,
			),
			200
		);
	}
}
