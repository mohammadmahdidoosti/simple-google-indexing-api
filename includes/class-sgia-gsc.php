<?php
/**
 * Search Console performance data: which pages Google showed in the last 90 days.
 *
 * Loaded once a day (Search Analytics API, same service account, read-only scope)
 * and stored on queue rows, so products nobody saw in search wait while the daily
 * Indexing API quota goes to pages that matter.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SGIA_GSC {

	const CRON     = 'sgia_gsc_sync';
	const OPT      = 'sgia_gsc_sync';
	const DAYS     = 90;
	const PER_CALL = 10000; // rows per API call (keeps each answer small enough for the relay)
	const MAX_ROWS = 200000;

	public static function init() {
		add_action( self::CRON, [ __CLASS__, 'cron' ] );
		add_action( 'init', [ __CLASS__, 'ensure_scheduled' ] );
	}

	public static function ensure_scheduled() {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			// First load soon after install / upgrade, then daily.
			wp_schedule_event( time() + 120, 'daily', self::CRON );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON );
	}

	/** Last sync: [ time, pages, matched, held, released, error ] or []. */
	public static function last() {
		$l = get_option( self::OPT, [] );
		return is_array( $l ) ? $l : [];
	}

	/** Has a sync succeeded in the last 3 days? */
	public static function synced() {
		$l = self::last();
		return ! empty( $l['ok'] ) && ( time() - (int) $l['time'] ) < 3 * DAY_IN_SECONDS;
	}

	public static function cron() {
		if ( SGIA_API::has_key() ) {
			self::sync();
		}
	}

	/**
	 * Download page impressions and re-apply the product filter.
	 *
	 * @return array{ok:bool,msg:string}
	 */
	public static function sync() {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$prop = SGIA_Inspect::property();
		if ( is_wp_error( $prop ) ) {
			return self::fail( $prop->get_error_message() );
		}

		$end   = gmdate( 'Y-m-d', time() - 2 * DAY_IN_SECONDS ); // last days are still incomplete
		$begin = gmdate( 'Y-m-d', time() - ( self::DAYS + 2 ) * DAY_IN_SECONDS );
		$url   = 'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode( $prop ) . '/searchAnalytics/query';
		$impr  = [];

		for ( $start = 0; $start < self::MAX_ROWS; $start += self::PER_CALL ) {
			$res = SGIA_API::request( 'POST', $url, [
				'startDate'  => $begin,
				'endDate'    => $end,
				'dimensions' => [ 'page' ],
				'type'       => 'web',
				'rowLimit'   => self::PER_CALL,
				'startRow'   => $start,
			], 60 );
			if ( ! SGIA_API::is_ok( $res ) ) {
				$hint = SGIA_Inspect::hint( $res );
				return self::fail( SGIA_API::error_text( $res ) . ( $hint ? ' — ' . $hint : '' ) );
			}
			$rows = isset( $res['body']['rows'] ) ? (array) $res['body']['rows'] : [];
			foreach ( $rows as $r ) {
				if ( ! empty( $r['keys'][0] ) && ! empty( $r['impressions'] ) ) {
					$impr[ (string) $r['keys'][0] ] = (int) $r['impressions'];
				}
			}
			if ( count( $rows ) < self::PER_CALL ) {
				break;
			}
		}

		$matched = SGIA_Queue::store_impressions( $impr );
		update_option( self::OPT, [ 'ok' => 1, 'time' => time(), 'pages' => count( $impr ), 'matched' => $matched, 'error' => '' ], false );
		$gate = SGIA_Queue::apply_gate();
		update_option( self::OPT, [ 'ok' => 1, 'time' => time(), 'pages' => count( $impr ), 'matched' => $matched, 'held' => $gate['held'], 'released' => $gate['released'], 'error' => '' ], false );

		return [
			'ok'  => true,
			'msg' => sprintf( 'نمایش %s صفحه از سرچ کنسول خوانده شد (%s آدرس صف).', number_format( count( $impr ) ), number_format( $matched ) ),
		];
	}

	private static function fail( $msg ) {
		$l          = self::last();
		$l['error'] = mb_substr( (string) $msg, 0, 250 );
		$l['tried'] = time();
		update_option( self::OPT, $l, false );
		return [ 'ok' => false, 'msg' => 'خواندن داده سرچ کنسول ناموفق بود: ' . $msg ];
	}
}
