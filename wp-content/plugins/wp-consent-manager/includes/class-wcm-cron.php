<?php
/**
 * Ежедневное уничтожение ПДн по сроку хранения.
 *
 * @package WP_Consent_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Задача WP-Cron.
 */
class WCM_Cron {

	/**
	 * Основная задача.
	 */
	public static function run(): void {
		if ( ! WCM_Install::tables_exist() ) {
			return;
		}

		$days = (int) WCM_Legal_Data::get( 'retention_days', 0 );

		if ( $days <= 0 ) {
			WCM_Audit::log( 'cron_skipped', array( 'reason' => 'retention_days=0' ) );

			return;
		}

		global $wpdb;

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$table  = WCM_DB::table( 'form_consents' );

		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT user_id, username, consent_uid, COUNT(*) AS records, MAX(created_at) AS last_seen
				 FROM {$table} WHERE created_at < %s GROUP BY user_id, username, consent_uid", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$cutoff
			)
		);

		$processed = array();

		foreach ( $rows as $row ) {
			$subject = array(
				'key'         => $row->user_id ? 'user:' . $row->user_id : ( $row->consent_uid ? 'uid:' . $row->consent_uid : 'anon:' . md5( (string) $row->username ) ),
				'user_id'     => (int) $row->user_id,
				'username'    => (string) $row->username,
				'consent_uid' => (string) $row->consent_uid,
				'email'       => '',
				'phone'       => '',
			);

			$result = WCM_Purge::destroy( $subject, 'retention_expired' );

			$processed[] = array(
				'subject' => $subject['key'],
				'act_id'  => $result['act_id'],
			);
		}

		// IP и User-Agent старых согласий больше не нужны.
		$cookie_table = WCM_DB::table( 'cookie_consents' );

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"UPDATE {$cookie_table} SET ip = '', user_agent = '' WHERE created_at < %s AND ( ip <> '' OR user_agent <> '' )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$cutoff
			)
		);

		if ( ! empty( $processed ) ) {
			$email = (string) WCM_Legal_Data::get( 'admin_email', get_option( 'admin_email' ) );

			wp_mail(
				$email,
				sprintf(
					/* translators: %d: количество субъектов */
					__( 'Уничтожение ПДн по сроку хранения: %d', 'wp-consent-manager' ),
					count( $processed )
				),
				sprintf(
					/* translators: 1: дата, 2: количество, 3: список идентификаторов */
					__( "Дата: %1\$s\nУничтожено субъектов: %2\$d\n\nСписок идентификаторов (без ПДн):\n%3\$s", 'wp-consent-manager' ),
					WCM_DB::now(),
					count( $processed ),
					implode( "\n", wp_list_pluck( $processed, 'subject' ) )
				)
			);
		}

		WCM_Audit::log( 'cron_finished', array( 'subjects' => count( $processed ) ) );
	}
}
