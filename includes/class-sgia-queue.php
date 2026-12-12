<?php
/**
 * Send queue: import a list of URLs (XLSX / CSV / TXT / pasted text), store it in
 * a table, and send a capped batch every day after Google's quota resets.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SGIA_Queue {

	const TABLE        = 'sgia_queue';
	// '2' was used by both the gscii-integration branch (source column) and this
	// version's columns; '3' guarantees dbDelta runs and adds whatever is missing.
	const DB_VERSION   = '6';
	const OPT_DB       = 'sgia_queue_db';
	const OPT_SETTINGS = 'sgia_queue_settings';
	const OPT_DAY      = 'sgia_queue_day';
	const OPT_HALT     = 'sgia_queue_halt';
	const CRON         = 'sgia_queue_tick';
	const SCHEDULE     = 'sgia_quarter_hour';
	const LOCK         = 'sgia_queue_lock';
	const BATCH        = 15;   // max URLs sent per run (15 × 96 runs/day ≫ the 200/day quota)
	const RECHECK      = 15;   // max index re-checks per run
	const OPT_LAST     = 'sgia_queue_last';
	const MAX_ATTEMPTS = 3;    // network / 5xx retries before marking failed
	const MAX_CHECKS   = 3;    // index re-checks after sending
	const MAX_IMPORT   = 20000;
	const MAX_FILE     = 10485760; // 10 MB

	// Priority tiers (higher is sent first). Products use 0 … 1,999,999 (new / best-selling first).
	const P_TOP          = 2000000000; // imported with «جلوی صف»
	const P_CONTENT      = 1500000000; // posts, pages, service pages … (anything but products)
	const P_TERM_CHANGED = 1300000000; // category whose text or link just changed
	const P_TERM         = 1200000000; // other category pages: + number of products, so full categories go first
	const P_OTHER        = 1000000000; // home page and unknown URLs

	public static function init() {
		self::maybe_install();
		add_filter( 'cron_schedules', [ __CLASS__, 'schedules' ] ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( self::CRON, [ __CLASS__, 'cron' ] );
		add_action( 'init', [ __CLASS__, 'ensure_scheduled' ] );
		add_action( 'sgia_published', [ __CLASS__, 'on_published' ], 10, 5 );
	}

	/**
	 * Manual and automatic sends are tracked in the queue table too, so their
	 * index status is re-checked and they count in the per-type report.
	 */
	public static function on_published( $url, $type, $ok, $code, $source ) {
		if ( $ok && 'URL_UPDATED' === $type && in_array( $source, [ 'manual', 'auto', 'post', 'bulk' ], true ) ) {
			self::track_sent( [ $url ], $source );
		}
	}

	/** Record URLs as sent now (insert or update), with an index re-check scheduled. @return int rows */
	public static function track_sent( array $urls, $source = 'manual' ) {
		global $wpdb;
		self::maybe_install();
		$t     = self::table();
		$now   = current_time( 'mysql', true );
		$days  = SGIA_API::settings()['recheck_days'];
		$check = $days ? gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS ) : null;
		$n     = 0;
		foreach ( $urls as $u ) {
			$u = esc_url_raw( trim( (string) $u ) );
			if ( ! SGIA_API::valid_url( $u ) ) {
				continue;
			}
			$n += (int) $wpdb->query( $wpdb->prepare( // phpcs:ignore
				"INSERT INTO {$t} (url, url_hash, status, attempts, added_at, sent_at, last_code, last_error, source, enriched, recheck_at, checks)
				 VALUES (%s, %s, 'sent', 1, %s, %s, 200, '', %s, 0, %s, 0)
				 ON DUPLICATE KEY UPDATE status = 'sent', sent_at = VALUES(sent_at), last_code = 200, last_error = '',
				 recheck_at = VALUES(recheck_at), checks = 0, index_state = '', coverage = ''",
				$u, self::key( $u ), $now, $now, substr( sanitize_key( $source ), 0, 20 ), $check
			) ) ? 1 : 0;
		}
		return $n;
	}

	public static function schedules( $s ) {
		$s[ self::SCHEDULE ] = [ 'interval' => 15 * MINUTE_IN_SECONDS, 'display' => 'Every 15 minutes (Indexing API queue)' ];
		return $s;
	}

	public static function ensure_scheduled() {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::SCHEDULE, self::CRON );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON );
		delete_option( self::LOCK );
	}

	/* ------------------------------------------------------------------ *
	 * Table
	 * ------------------------------------------------------------------ */

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	public static function maybe_install() {
		if ( get_option( self::OPT_DB ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$t       = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta( "CREATE TABLE {$t} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			url text NOT NULL,
			url_hash char(32) NOT NULL,
			status varchar(10) NOT NULL DEFAULT 'pending',
			attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			added_at datetime NOT NULL,
			sent_at datetime NULL DEFAULT NULL,
			last_code smallint(5) unsigned NOT NULL DEFAULT 0,
			last_error varchar(255) NOT NULL DEFAULT '',
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			priority int(11) NOT NULL DEFAULT 0,
			enriched tinyint(1) NOT NULL DEFAULT 0,
			index_state varchar(12) NOT NULL DEFAULT '',
			coverage varchar(120) NOT NULL DEFAULT '',
			checked_at datetime NULL DEFAULT NULL,
			recheck_at datetime NULL DEFAULT NULL,
			checks smallint(5) unsigned NOT NULL DEFAULT 0,
			source varchar(20) NOT NULL DEFAULT '',
			kind varchar(40) NOT NULL DEFAULT '',
			term_id bigint(20) unsigned NOT NULL DEFAULT 0,
			gsc_impr int(11) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY url_hash (url_hash),
			KEY status (status),
			KEY pick (status, enriched, priority),
			KEY recheck_at (recheck_at),
			KEY kind (kind)
		) {$charset};" );

		// Atomic counters (e.g. today's Indexing API quota). Parallel sends from several
		// requests used to overwrite each other's read-modify-write of an option.
		dbDelta( "CREATE TABLE {$wpdb->prefix}sgia_counters (
			k varchar(64) NOT NULL,
			n int(11) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (k)
		) {$charset};" );

		$from = (string) get_option( self::OPT_DB );
		if ( $from && version_compare( $from, '4', '<' ) ) {
			// v4: page kind for the per-type report and priority tiers.
			// Posts are classified in one query; the rest (categories, home…) by enrich() in the cron.
			$wpdb->query( "UPDATE {$t} q JOIN {$wpdb->posts} p ON p.ID = q.post_id SET q.kind = p.post_type WHERE q.post_id > 0 AND q.kind = ''" ); // phpcs:ignore
			$wpdb->query( "UPDATE {$t} SET enriched = 0 WHERE post_id = 0" ); // phpcs:ignore
			// Non-product pending rows jump ahead of products.
			$wpdb->query( "UPDATE {$t} SET priority = " . self::P_CONTENT . " WHERE status = 'pending' AND post_id > 0 AND kind <> '' AND kind <> 'product'" ); // phpcs:ignore
		}

		if ( $from && version_compare( $from, '5', '<' ) ) {
			self::rank_terms();
		}

		update_option( self::OPT_DB, self::DB_VERSION, false );
	}

	/* ------------------------------------------------------------------ *
	 * Settings
	 * ------------------------------------------------------------------ */

	public static function settings() {
		$s     = get_option( self::OPT_SETTINGS, [] );
		$limit = SGIA_API::settings()['daily_limit'];
		$s     = wp_parse_args( is_array( $s ) ? $s : [], [
			'active'  => 1,
			'per_day' => max( 1, min( 180, $limit - 20 ) ),
		] );

		$s['active']  = empty( $s['active'] ) ? 0 : 1;
		$s['per_day'] = max( 1, (int) $s['per_day'] );
		$s['cap']     = min( $s['per_day'], $limit ); // effective, never above the global daily limit
		return $s;
	}

	public static function update_settings( $active, $per_day ) {
		update_option( self::OPT_SETTINGS, [
			'active'  => $active ? 1 : 0,
			'per_day' => max( 1, (int) $per_day ),
		] );
	}

	/* ------------------------------------------------------------------ *
	 * Import
	 * ------------------------------------------------------------------ */

	private static function allowed_hosts() {
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$bare = preg_replace( '/^www\./', '', $host );
		return array_unique( [ $host, $bare, 'www.' . $bare ] );
	}

	public static function site_host() {
		return preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
	}

	/** Dedupe key: percent-encoded and decoded forms of the same URL are one entry. */
	private static function key( $url ) {
		return md5( rawurldecode( $url ) );
	}

	/** Pull every http(s) URL out of arbitrary text. */
	public static function extract_urls( $text ) {
		$text = html_entity_decode( (string) $text, ENT_QUOTES | ENT_XML1, 'UTF-8' );
		if ( ! preg_match_all( '~https?://[^\s<>"\'`{}|\\\\^\[\]]+~iu', $text, $m ) ) {
			return [];
		}
		return array_map( function ( $u ) {
			return rtrim( $u, '.,;:!?)' );
		}, $m[0] );
	}

	/**
	 * Read URLs from an uploaded file. Every sheet of an XLSX is scanned, so a
	 * Search Console "Not indexed" export works as-is.
	 *
	 * @return string[]|WP_Error
	 */
	public static function read_file( $path, $name ) {
		$ext = strtolower( pathinfo( (string) $name, PATHINFO_EXTENSION ) );

		if ( filesize( $path ) > self::MAX_FILE ) {
			return new WP_Error( 'sgia_file', 'حجم فایل بیشتر از ۱۰ مگابایت است.' );
		}

		if ( 'xls' === $ext ) {
			return new WP_Error( 'sgia_file', 'فرمت قدیمی xls پشتیبانی نمی‌شود. فایل را در اکسل با فرمت xlsx یا CSV ذخیره کنید.' );
		}

		if ( 'xlsx' === $ext ) {
			$text = self::xlsx_text( $path );
			if ( is_wp_error( $text ) ) {
				return $text;
			}
		} elseif ( in_array( $ext, [ 'csv', 'txt', 'tsv' ], true ) ) {
			$text = self::to_utf8( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		} else {
			return new WP_Error( 'sgia_file', 'فقط فایل‌های xlsx، csv و txt پذیرفته می‌شوند.' );
		}

		return self::extract_urls( $text );
	}

	/** Excel "Unicode text" is UTF-16, Persian Windows CSV is often Windows-1256. */
	private static function to_utf8( $s ) {
		if ( 0 === strpos( $s, "\xFF\xFE" ) ) {
			return mb_convert_encoding( substr( $s, 2 ), 'UTF-8', 'UTF-16LE' );
		}
		if ( 0 === strpos( $s, "\xFE\xFF" ) ) {
			return mb_convert_encoding( substr( $s, 2 ), 'UTF-8', 'UTF-16BE' );
		}
		if ( 0 === strpos( $s, "\xEF\xBB\xBF" ) ) {
			$s = substr( $s, 3 );
		}
		if ( ! mb_check_encoding( $s, 'UTF-8' ) && in_array( 'Windows-1256', mb_list_encodings(), true ) ) {
			$s = mb_convert_encoding( $s, 'UTF-8', 'Windows-1256' );
		}
		return $s;
	}

	/** Text of all shared strings and worksheets, tags stripped. No external library. */
	private static function xlsx_text( $path ) {
		$pattern = '~^xl/(sharedStrings\.xml|worksheets/sheet\d+\.xml)$~';
		$xml     = '';

		if ( class_exists( 'ZipArchive' ) ) {
			$zip = new ZipArchive();
			if ( true !== $zip->open( $path ) ) {
				return new WP_Error( 'sgia_file', 'فایل اکسل باز نشد؛ ممکن است خراب باشد.' );
			}
			for ( $i = 0; $i < $zip->numFiles; $i++ ) {
				if ( preg_match( $pattern, (string) $zip->getNameIndex( $i ) ) ) {
					$xml .= ' ' . $zip->getFromIndex( $i );
				}
			}
			$zip->close();
		} else {
			require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
			$zip  = new PclZip( $path );
			$list = $zip->extract( PCLZIP_OPT_EXTRACT_AS_STRING, PCLZIP_OPT_BY_PREG, $pattern );
			if ( ! is_array( $list ) ) {
				return new WP_Error( 'sgia_file', 'فایل اکسل باز نشد؛ ممکن است خراب باشد.' );
			}
			foreach ( $list as $f ) {
				$xml .= ' ' . $f['content'];
			}
		}

		if ( '' === trim( $xml ) ) {
			return new WP_Error( 'sgia_file', 'داده‌ای در فایل اکسل پیدا نشد.' );
		}
		// Strip tags (and their xmlns schema URLs); keep cell text separated.
		return preg_replace( '/<[^>]+>/', ' ', $xml );
	}

	/**
	 * @param string[] $urls
	 * @return array{added:int,duplicate:int,foreign:int,invalid:int,foreign_host:string,truncated:bool}
	 */
	/**
	 * @param bool $top Put these URLs at the front of the queue. URLs already in the
	 *                  queue (even sent or skipped ones) go back to pending, first in line.
	 */
	public static function import( array $urls, $source = '', $top = false ) {
		global $wpdb;
		self::maybe_install();
		$source = substr( sanitize_key( (string) $source ), 0, 20 );

		$out   = [ 'added' => 0, 'duplicate' => 0, 'foreign' => 0, 'invalid' => 0, 'excluded' => 0, 'requeued' => 0, 'foreign_host' => '', 'truncated' => false ];
		$hosts = self::allowed_hosts();
		$fresh = [];

		if ( count( $urls ) > self::MAX_IMPORT ) {
			$urls             = array_slice( $urls, 0, self::MAX_IMPORT );
			$out['truncated'] = true;
		}

		foreach ( $urls as $u ) {
			$u = esc_url_raw( trim( (string) $u ) );
			if ( ! SGIA_API::valid_url( $u ) || strlen( $u ) > 2000 ) {
				$out['invalid']++;
				continue;
			}
			$host = strtolower( (string) wp_parse_url( $u, PHP_URL_HOST ) );
			if ( ! in_array( $host, $hosts, true ) ) {
				$out['foreign']++;
				if ( ! $out['foreign_host'] ) {
					$out['foreign_host'] = $host;
				}
				continue;
			}
			if ( SGIA_API::excluded_reason( $u ) ) {
				$out['excluded']++;
				continue;
			}
			$k = self::key( $u );
			if ( isset( $fresh[ $k ] ) ) {
				$out['duplicate']++;
				continue;
			}
			$fresh[ $k ] = $u;
		}

		$t = self::table();
		foreach ( array_chunk( array_keys( $fresh ), 500 ) as $chunk ) {
			$in       = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$existing = $wpdb->get_col( $wpdb->prepare( "SELECT url_hash FROM {$t} WHERE url_hash IN ({$in})", $chunk ) ); // phpcs:ignore
			foreach ( (array) $existing as $h ) {
				if ( isset( $fresh[ $h ] ) ) {
					unset( $fresh[ $h ] );
					$out['duplicate']++;
				}
			}
			if ( $top && $existing ) {
				$in2 = implode( ',', array_fill( 0, count( $existing ), '%s' ) );
				$out['requeued'] += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'pending', priority = %d, attempts = 0, last_error = '', last_code = 0 WHERE url_hash IN ({$in2})", array_merge( [ self::P_TOP ], $existing ) ) ); // phpcs:ignore
			}
		}

		$now = current_time( 'mysql', true );
		foreach ( array_chunk( $fresh, 100, true ) as $chunk ) {
			$rows = [];
			$args = [];
			foreach ( $chunk as $hash => $url ) {
				$rows[] = "(%s, %s, 'pending', 0, %s, 0, '', %s, %d)";
				array_push( $args, $url, $hash, $now, $source, $top ? self::P_TOP : 0 );
			}
			// IGNORE: a URL inserted meanwhile (e.g. by another plugin) must not drop the whole chunk.
			$sql = "INSERT IGNORE INTO {$t} (url, url_hash, status, attempts, added_at, last_code, last_error, source, priority) VALUES " . implode( ',', $rows );
			$ok  = $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore
			if ( false !== $ok ) {
				$out['added']     += (int) $ok;
				$out['duplicate'] += count( $chunk ) - (int) $ok;
			}
		}

		if ( $out['added'] ) {
			// Resolve posts / priorities now while we have time; the cron finishes the rest.
			self::enrich( 2000, 3 );

			$s = SGIA_API::settings();
			if ( $s['indexnow_queue'] && SGIA_IndexNow::enabled() ) {
				$r                = SGIA_IndexNow::submit( array_values( $fresh ), 'queue' );
				$out['indexnow']  = $r['ok'] ? $r['sent'] : 0;
			}
		}

		return $out;
	}

	/* ------------------------------------------------------------------ *
	 * Enrich: post ID, WooCommerce priority, out-of-stock skip
	 * ------------------------------------------------------------------ */

	public static function woo_active() {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * What a URL is: [ post_id, kind, term_id ]. kind = post type ('product', 'post',
	 * 'page', a service type …), 'tax:<taxonomy>' for category pages, 'home' or 'other'.
	 */
	public static function classify( $url ) {
		$post_id = (int) url_to_postid( $url );
		if ( $post_id && get_post( $post_id ) ) {
			return [ $post_id, (string) get_post_type( $post_id ), 0 ];
		}
		$path = trim( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ), '/' );
		$home = trim( rawurldecode( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ), '/' );
		if ( '' !== $home && 0 === strpos( $path, $home ) ) {
			$path = trim( substr( $path, strlen( $home ) ), '/' );
		}
		if ( '' === $path ) {
			return [ 0, 'home', 0 ];
		}
		$term = self::term_for_path( $path );
		if ( $term ) {
			return [ 0, 'tax:' . $term->taxonomy, (int) $term->term_id ];
		}
		return [ 0, 'other', 0 ];
	}

	/** Term archive behind a decoded path like «product-category/parent/child». */
	public static function term_for_path( $path ) {
		$parts = array_values( array_filter( explode( '/', $path ), 'strlen' ) );
		if ( count( $parts ) < 2 ) {
			return null;
		}
		foreach ( get_taxonomies( [ 'public' => true ], 'objects' ) as $tax ) {
			$base = ( ! empty( $tax->rewrite['slug'] ) ) ? trim( $tax->rewrite['slug'], '/' ) : '';
			if ( '' === $base ) {
				continue;
			}
			$bp = explode( '/', $base );
			if ( array_slice( $parts, 0, count( $bp ) ) !== $bp || count( $parts ) <= count( $bp ) ) {
				continue;
			}
			$term = get_term_by( 'slug', end( $parts ), $tax->name );
			if ( $term && ! is_wp_error( $term ) ) {
				return $term;
			}
		}
		return null;
	}

	/** Products in a category, children included (WooCommerce's own count when it has one). */
	public static function term_products( $term_id ) {
		$n = get_term_meta( (int) $term_id, 'product_count_product_cat', true );
		if ( '' !== $n && null !== $n && false !== $n ) {
			return (int) $n;
		}
		$t = get_term( (int) $term_id );
		return ( $t && ! is_wp_error( $t ) ) ? (int) $t->count : 0;
	}

	/** Category priority: fuller categories first (changed ones stay above all of them). */
	public static function term_priority( $term_id ) {
		return self::P_TERM + min( 99999999, self::term_products( $term_id ) );
	}

	/**
	 * Product priority: products of the fullest category first, grouped by category;
	 * inside a category the best-selling first. Always below every category.
	 */
	public static function product_priority( $post_id ) {
		$best = 0;
		foreach ( (array) wp_get_post_terms( (int) $post_id, 'product_cat', [ 'fields' => 'ids' ] ) as $tid ) {
			$best = max( $best, self::term_products( $tid ) );
		}
		return min( 999999, $best ) * 1000 + min( 999, (int) get_post_meta( (int) $post_id, 'total_sales', true ) );
	}

	/** Re-rank pending categories by product count (one query). */
	public static function rank_terms() {
		global $wpdb;
		$t = self::table();
		return (int) $wpdb->query( $wpdb->prepare( // phpcs:ignore
			"UPDATE {$t} q
			 JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = q.term_id AND tt.taxonomy = 'product_cat'
			 LEFT JOIN {$wpdb->termmeta} m ON m.term_id = q.term_id AND m.meta_key = 'product_count_product_cat'
			 SET q.priority = %d + LEAST(99999999, COALESCE(CAST(m.meta_value AS UNSIGNED), tt.count))
			 WHERE q.status = 'pending' AND q.kind = 'tax:product_cat' AND q.priority < %d",
			self::P_TERM, self::P_TERM_CHANGED
		) );
	}

	/**
	 * Bulk classification of «/product-category/…/slug/» rows: one term lookup for
	 * thousands of rows instead of url_to_postid() per row (which takes ~0.1 s on
	 * a site with tens of thousands of categories).
	 *
	 * @return int rows classified
	 */
	public static function classify_terms_fast( $limit = 4000 ) {
		global $wpdb;
		$tax = get_taxonomy( 'product_cat' );
		if ( ! $tax || empty( $tax->rewrite['slug'] ) ) {
			return 0;
		}
		$t    = self::table();
		$base = '/' . trim( $tax->rewrite['slug'], '/' ) . '/';
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, url, status FROM {$t} WHERE enriched = 0 AND url LIKE %s ORDER BY (status = 'pending') DESC, id ASC LIMIT %d", '%' . $wpdb->esc_like( $base ) . '%', $limit ) ); // phpcs:ignore
		if ( ! $rows ) {
			return 0;
		}

		$slug_of = [];
		foreach ( $rows as $r ) {
			$path = rawurldecode( (string) wp_parse_url( $r->url, PHP_URL_PATH ) );
			$pos  = strpos( $path, $base );
			$rest = false === $pos ? '' : trim( substr( $path, $pos + strlen( $base ) ), '/' );
			$segs = '' === $rest ? [] : explode( '/', $rest );
			$slug_of[ (int) $r->id ] = $segs ? sanitize_title( end( $segs ) ) : '';
		}
		$slugs = array_values( array_unique( array_filter( $slug_of ) ) );
		$term  = [];
		foreach ( array_chunk( $slugs, 500 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT t.term_id, t.slug FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id AND tt.taxonomy = 'product_cat' WHERE t.slug IN ({$in})", $chunk ) ) as $x ) { // phpcs:ignore
				$term[ $x->slug ] = (int) $x->term_id;
			}
		}

		$found = [];
		$other = [];
		foreach ( $slug_of as $id => $slug ) {
			if ( $slug && isset( $term[ $slug ] ) ) {
				$found[ $id ] = $term[ $slug ];
			} else {
				$other[] = $id; // deleted / unknown category: the pre-check will see the 404
			}
		}
		foreach ( array_chunk( $found, 500, true ) as $chunk ) {
			$case = '';
			$args = [];
			foreach ( $chunk as $id => $tid ) {
				$case  .= ' WHEN %d THEN %d';
				$args[] = $id;
				$args[] = $tid;
			}
			$in   = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$args = array_merge( $args, array_keys( $chunk ) );
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET enriched = 1, post_id = 0, kind = 'tax:product_cat', term_id = CASE id{$case} END WHERE id IN ({$in})", $args ) ); // phpcs:ignore
		}
		foreach ( array_chunk( $other, 500 ) as $chunk ) {
			$in = implode( ',', array_map( 'intval', $chunk ) );
			$wpdb->query( "UPDATE {$t} SET enriched = 1, post_id = 0, kind = 'other', term_id = 0, priority = GREATEST(priority, " . self::P_OTHER . ") WHERE id IN ({$in})" ); // phpcs:ignore
		}

		// Pagination / filter URLs never go out.
		foreach ( $rows as $r ) {
			if ( 'pending' === $r->status ) {
				$why = SGIA_API::excluded_reason( $r->url );
				if ( $why ) {
					$wpdb->update( $t, [ 'status' => 'skipped', 'last_error' => $why ], [ 'id' => $r->id ] );
				}
			}
		}
		self::rank_terms();
		return count( $rows );
	}

	/** Base priority for a kind (products are handled separately). */
	public static function kind_priority( $kind ) {
		if ( 0 === strpos( $kind, 'tax:' ) ) {
			return self::P_TERM;
		}
		if ( 'home' === $kind || 'other' === $kind || '' === $kind ) {
			return self::P_OTHER;
		}
		return self::P_CONTENT;
	}

	/**
	 * Classify new rows, set priorities and skip what shouldn't be sent:
	 * content first, then categories, then products (new / best-selling first).
	 */
	public static function enrich( $limit = 300, $budget = 5 ) {
		global $wpdb;
		$t     = self::table();
		$s     = SGIA_API::settings();
		$woo   = self::woo_active();
		$start = microtime( true );
		// Category URLs in bulk first (thousands per second); the slow per-URL path handles the rest.
		self::classify_terms_fast( 4000 );
		// Pending rows first: they block sending until classified.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, url, status, priority FROM {$t} WHERE enriched = 0 ORDER BY (status = 'pending') DESC, id ASC LIMIT %d", $limit ) ); // phpcs:ignore
		$done  = 0;
		$gate  = self::gate_ready();

		foreach ( (array) $rows as $r ) {
			if ( microtime( true ) - $start > $budget ) {
				break;
			}
			list( $post_id, $kind, $term_id ) = self::classify( $r->url );
			$wpdb->update( $t, [ 'enriched' => 1, 'post_id' => $post_id, 'kind' => substr( $kind, 0, 40 ), 'term_id' => $term_id ], [ 'id' => $r->id ] );
			$done++;
			if ( 'pending' !== $r->status ) {
				continue;
			}

			$data = [];
			$why  = SGIA_API::excluded_reason( $r->url );
			if ( $why ) {
				$data = [ 'status' => 'skipped', 'last_error' => $why ];
				SGIA_Stats::bump( 'skipped' );
			} elseif ( 'product' === $kind ) {
				$priority = $s['woo_priority'] ? self::product_priority( $post_id ) : 0;
				$data['priority'] = max( $priority, (int) $r->priority >= self::P_TOP ? (int) $r->priority : 0 );
				if ( $woo && $s['woo_skip_oos'] && 'outofstock' === get_post_meta( $post_id, '_stock_status', true ) ) {
					$data['status']     = 'skipped';
					$data['last_error'] = 'محصول ناموجود';
					SGIA_Stats::bump( 'skipped' );
				} elseif ( $gate && (int) $r->priority < self::P_TOP && ! self::product_wanted( $r->id, $post_id ) ) {
					$data['status']     = 'held';
					$data['last_error'] = self::held_reason();
				}
			} elseif ( 'tax:product_cat' === $kind && $term_id ) {
				$data['priority'] = max( (int) $r->priority, self::term_priority( $term_id ) );
			} else {
				$data['priority'] = max( (int) $r->priority, self::kind_priority( $kind ) );
			}
			$wpdb->update( $t, $data, [ 'id' => $r->id, 'status' => 'pending' ] );
		}
		return $done;
	}

	/* ------------------------------------------------------------------ *
	 * Product filter: spend quota only on products Google already shows
	 * ------------------------------------------------------------------ */

	/** The filter works only once Search Console impressions have been loaded. */
	public static function gate_ready() {
		return SGIA_API::settings()['product_gate'] && SGIA_GSC::synced();
	}

	public static function held_reason() {
		$d = SGIA_API::settings()['product_fresh'];
		return 'کالا بدون نمایش در سرچ کنسول (۹۰ روز)' . ( $d ? ' و بدون ویرایش در ' . $d . ' روز اخیر' : '' );
	}

	private static function product_wanted( $id, $post_id ) {
		global $wpdb;
		$impr = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT gsc_impr FROM ' . self::table() . ' WHERE id = %d', $id ) ); // phpcs:ignore
		if ( $impr > 0 ) {
			return true;
		}
		$days = SGIA_API::settings()['product_fresh'];
		return $days && $post_id && ( time() - (int) get_post_modified_time( 'U', true, $post_id ) ) < $days * DAY_IN_SECONDS;
	}

	/**
	 * Re-apply the product filter to the whole queue (after an impressions sync or a
	 * settings change). Never deletes anything: held rows come back when wanted again.
	 *
	 * @return array{held:int,released:int}
	 */
	public static function apply_gate() {
		global $wpdb;
		$t    = self::table();
		$s    = SGIA_API::settings();
		$out  = [ 'held' => 0, 'released' => 0 ];
		$days = $s['product_fresh'];

		if ( ! self::gate_ready() ) {
			$out['released'] = (int) $wpdb->query( "UPDATE {$t} SET status = 'pending', last_error = '' WHERE status = 'held'" ); // phpcs:ignore
			return $out;
		}
		$cut  = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$want = $days
			? $wpdb->prepare( '(q.gsc_impr > 0 OR q.priority >= %d OR p.post_modified_gmt >= %s)', self::P_TOP, $cut )
			: $wpdb->prepare( '(q.gsc_impr > 0 OR q.priority >= %d)', self::P_TOP );

		$out['released'] = (int) $wpdb->query( "UPDATE {$t} q LEFT JOIN {$wpdb->posts} p ON p.ID = q.post_id SET q.status = 'pending', q.last_error = '' WHERE q.status = 'held' AND {$want}" ); // phpcs:ignore
		$out['held']     = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} q LEFT JOIN {$wpdb->posts} p ON p.ID = q.post_id SET q.status = 'held', q.last_error = %s WHERE q.status = 'pending' AND q.enriched = 1 AND q.kind = 'product' AND NOT {$want}", self::held_reason() ) ); // phpcs:ignore
		return $out;
	}

	/** Store Search Console impressions (url => impressions) on the matching rows. @return int rows matched */
	public static function store_impressions( array $impr ) {
		global $wpdb;
		$t = self::table();
		$wpdb->query( "UPDATE {$t} SET gsc_impr = 0 WHERE gsc_impr > 0" ); // phpcs:ignore
		$by = [];
		foreach ( $impr as $url => $n ) {
			$k        = self::key( (string) $url );
			$by[ $k ] = ( isset( $by[ $k ] ) ? $by[ $k ] : 0 ) + (int) $n;
		}
		$matched = 0;
		foreach ( array_chunk( $by, 500, true ) as $chunk ) {
			$case = '';
			$args = [];
			foreach ( $chunk as $h => $n ) {
				$case  .= ' WHEN %s THEN %d';
				$args[] = $h;
				$args[] = min( 4000000000, $n );
			}
			$in       = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$args     = array_merge( $args, array_keys( $chunk ) );
			$matched += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET gsc_impr = CASE url_hash{$case} END WHERE url_hash IN ({$in})", $args ) ); // phpcs:ignore
		}
		return $matched;
	}

	/**
	 * A category's text or link changed: (re)queue it right behind new content.
	 */
	public static function requeue_changed( $url, $term_id, $taxonomy ) {
		global $wpdb;
		self::maybe_install();
		if ( SGIA_API::excluded_reason( $url ) ) {
			return;
		}
		$t = self::table();
		$wpdb->query( $wpdb->prepare( // phpcs:ignore
			"INSERT INTO {$t} (url, url_hash, status, attempts, added_at, last_code, last_error, source, priority, enriched, kind, term_id)
			 VALUES (%s, %s, 'pending', 0, %s, 0, '', 'term', %d, 1, %s, %d)
			 ON DUPLICATE KEY UPDATE status = 'pending', attempts = 0, last_error = '', last_code = 0, enriched = 1,
			 priority = GREATEST(priority, VALUES(priority)), kind = VALUES(kind), term_id = VALUES(term_id)",
			$url, self::key( $url ), current_time( 'mysql', true ), self::P_TERM_CHANGED, substr( 'tax:' . $taxonomy, 0, 40 ), (int) $term_id
		) );
	}

	/**
	 * Indexed-after-send by page kind: [ kind => [ label, sent, checked, indexed ] ].
	 */
	public static function by_kind() {
		global $wpdb;
		$t    = self::table();
		$rows = $wpdb->get_results( "SELECT kind, COUNT(*) AS sent, SUM(checks > 0) AS checked, SUM(checks > 0 AND index_state = 'indexed') AS indexed FROM {$t} WHERE status = 'sent' GROUP BY kind ORDER BY sent DESC" ); // phpcs:ignore
		$out  = [];
		foreach ( (array) $rows as $r ) {
			$out[ $r->kind ] = [
				'label'   => self::kind_label( $r->kind ),
				'sent'    => (int) $r->sent,
				'checked' => (int) $r->checked,
				'indexed' => (int) $r->indexed,
			];
		}
		return $out;
	}

	public static function kind_label( $kind ) {
		if ( 0 === strpos( $kind, 'tax:' ) ) {
			$tx = get_taxonomy( substr( $kind, 4 ) );
			return 'product_cat' === substr( $kind, 4 ) ? 'دسته کالا' : ( $tx ? $tx->labels->name : $kind );
		}
		$map = [ 'product' => 'کالا', 'post' => 'نوشته', 'page' => 'برگه', 'home' => 'صفحه اصلی', 'other' => 'سایر', '' => 'نامشخص (در حال دسته‌بندی)' ];
		if ( isset( $map[ $kind ] ) ) {
			return $map[ $kind ];
		}
		$pt = get_post_type_object( $kind );
		return $pt ? $pt->labels->name : $kind;
	}

	/* ------------------------------------------------------------------ *
	 * Daily counters & halt
	 * ------------------------------------------------------------------ */

	public static function sent_today() {
		$d = get_option( self::OPT_DAY, [] );
		return ( is_array( $d ) && isset( $d['day'] ) && SGIA_API::pacific_day() === $d['day'] ) ? (int) $d['count'] : 0;
	}

	private static function bump_today() {
		update_option( self::OPT_DAY, [ 'day' => SGIA_API::pacific_day(), 'count' => self::sent_today() + 1 ], false );
	}

	/** Reason sending stopped for today (Google 429, auth problem), or ''. */
	public static function halted() {
		$h = get_option( self::OPT_HALT, [] );
		return ( is_array( $h ) && isset( $h['day'] ) && SGIA_API::pacific_day() === $h['day'] ) ? (string) $h['reason'] : '';
	}

	private static function halt( $reason ) {
		update_option( self::OPT_HALT, [ 'day' => SGIA_API::pacific_day(), 'reason' => $reason ], false );
	}

	/* ------------------------------------------------------------------ *
	 * Sending
	 * ------------------------------------------------------------------ */

	public static function cron() {
		SGIA_Report::seen();
		self::run( false );
	}

	/** Atomic run lock (add_option fails if it exists); a stale lock expires after 5 minutes. */
	private static function lock() {
		if ( add_option( self::LOCK, time(), '', 'no' ) ) {
			return true;
		}
		$since = (int) get_option( self::LOCK );
		if ( $since && time() - $since > 5 * MINUTE_IN_SECONDS ) {
			delete_option( self::LOCK );
			return add_option( self::LOCK, time(), '', 'no' );
		}
		return false;
	}

	/** Seconds this run may use: under the host's max_execution_time, at most 40. */
	private static function budget() {
		if ( function_exists( 'set_time_limit' ) && false === strpos( (string) ini_get( 'disable_functions' ), 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$max = (int) ini_get( 'max_execution_time' );
		return $max > 0 ? max( 12, min( 40, $max - 8 ) ) : 40;
	}

	/**
	 * One run. Network steps are done in parallel for the whole batch:
	 *   enrich → pre-check (own site) → inspect (Search Console) → publish (Indexing API)
	 * and then index re-checks of URLs sent N days ago — every run, even when sending
	 * is paused, halted or the daily cap is reached (they use the inspection quota only).
	 * Automatic runs respect the on/off switch and today's halt; a manual run ignores both.
	 *
	 * @return array{ok:bool,sent:int,failed:int,skipped:int,rechecked:int,msg:string}
	 */
	public static function run( $manual = false ) {
		global $wpdb;
		self::maybe_install();

		$s   = self::settings();
		$g   = SGIA_API::settings();
		$res = [ 'ok' => false, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'rechecked' => 0, 'msg' => '' ];

		if ( ! SGIA_API::has_key() ) {
			$res['msg'] = 'کلید سرویس اکانت تنظیم نشده است.';
			return $res;
		}
		if ( ! self::lock() ) {
			$res['msg'] = 'یک ارسال دیگر در حال اجراست؛ کمی بعد دوباره تلاش کنید.';
			return $res;
		}
		// If PHP dies mid-run (fatal error, host time limit), free the lock right away
		// instead of blocking the queue for 5 minutes.
		$locked = true;
		register_shutdown_function( function () use ( &$locked ) {
			if ( $locked ) {
				delete_option( self::LOCK );
			}
		} );
		if ( $manual ) {
			delete_option( self::OPT_HALT );
		}

		$start  = microtime( true );
		$budget = self::budget();
		$left   = function () use ( $start, $budget ) {
			return $budget - ( microtime( true ) - $start );
		};
		$t      = self::table();
		$stop   = '';
		$local  = false;
		$note   = '';

		self::enrich( 800, 6 );

		$allowed = min( $s['cap'] - self::sent_today(), SGIA_API::quota()['remaining'] );
		if ( ! $manual && ! $s['active'] ) {
			$note = 'ارسال خودکار صف متوقف است.';
		} elseif ( ! $manual && self::halted() ) {
			$note = 'ارسال امروز متوقف شده: ' . self::halted();
		} elseif ( $allowed <= 0 ) {
			$note = 'سهمیه امروز صف تمام شده؛ ادامه بعد از ریست سهمیه گوگل.';
		} else {
			$allowed = min( $allowed, self::BATCH );
			// Product filter on but impressions not loaded yet: don't spend quota on products meanwhile.
			$wait    = ( $g['product_gate'] && ! SGIA_GSC::synced() ) ? " AND kind <> 'product'" : '';
			$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT id, url, attempts, post_id, term_id FROM {$t} WHERE status = 'pending' AND enriched = 1{$wait} ORDER BY priority DESC, id ASC LIMIT %d", $allowed ) ); // phpcs:ignore

			// Parallel hosts handle the whole batch at once. Without curl_multi every request
			// waits for the previous one, so go one URL at a time and stop when time runs short.
			$parallel = SGIA_Http::parallel();
			foreach ( array_chunk( (array) $rows, $parallel ? self::BATCH : 1 ) as $part ) {
				if ( $stop || $left() < ( $parallel ? 8 : 15 ) ) {
					break;
				}
				$cand = [];
				foreach ( $part as $r ) {
					$cand[ (int) $r->id ] = $r;
				}

				// 1. Pre-check, in parallel: don't spend quota on pages Google won't index.
				if ( $cand ) {
					$in = [];
					foreach ( $cand as $id => $r ) {
						$in[ $id ] = [ $r->url, (int) $r->post_id, (int) $r->term_id ];
					}
					foreach ( SGIA_Check::run_many( $in ) as $id => $chk ) {
						if ( ! $chk['ok'] ) {
							self::skip( $cand[ $id ], $chk['reason'], $chk['code'] );
							unset( $cand[ $id ] );
							$res['skipped']++;
						}
					}
				}

				// 2. Already indexed? Skip it and keep the Indexing API quota.
				if ( $cand && $g['inspect_before'] && SGIA_Inspect::available() && $left() > 8 ) {
					$urls = [];
					foreach ( $cand as $id => $r ) {
						$urls[ $id ] = $r->url;
					}
					$now = current_time( 'mysql', true );
					foreach ( SGIA_Inspect::inspect_many( $urls ) as $id => $ins ) {
						if ( is_wp_error( $ins ) ) {
							continue; // inspection trouble never blocks sending
						}
						$wpdb->update( $t, [ 'index_state' => $ins['state'], 'coverage' => $ins['coverage_fa'], 'checked_at' => $now ], [ 'id' => $id ] );
						if ( $ins['indexed'] ) {
							self::skip( $cand[ $id ], 'از قبل ایندکس شده', 0 );
							unset( $cand[ $id ] );
							$res['skipped']++;
						}
					}
				}

				// 3. Send, in parallel. Rows left over when time runs short stay pending.
				if ( $cand && $left() > 5 ) {
					$items = [];
					foreach ( $cand as $id => $r ) {
						$items[ $id ] = [ 'url' => $r->url, 'type' => 'URL_UPDATED', 'post_id' => (int) $r->post_id ];
					}
					$now = current_time( 'mysql', true );
					foreach ( SGIA_API::publish_many( $items, 'queue' ) as $id => $r ) {
						$row  = $cand[ $id ];
						$code = is_wp_error( $r ) ? 0 : (int) $r['code'];
						$err  = is_wp_error( $r ) ? $r->get_error_code() : '';

						if ( SGIA_API::is_ok( $r ) ) {
							$wpdb->update( $t, [
								'status'     => 'sent',
								'sent_at'    => $now,
								'attempts'   => $row->attempts + 1,
								'last_code'  => $code,
								'last_error' => '',
								'recheck_at' => $g['recheck_days'] ? gmdate( 'Y-m-d H:i:s', time() + $g['recheck_days'] * DAY_IN_SECONDS ) : null,
								'checks'     => 0,
							], [ 'id' => $id ] );
							self::bump_today();
							SGIA_Stats::bump( 'q_sent' );
							self::remember_permalink( (int) $row->post_id );
							$res['sent']++;
							continue;
						}

						$msg = mb_substr( SGIA_API::error_text( $r ), 0, 250 );

						// Account-wide problems: stop for today, keep the row pending (no attempt counted).
						$why = '';
						if ( 'sgia_quota' === $err ) {
							$why   = 'سقف روزانه تعیین‌شده در تنظیمات پر شده است.';
							$local = true;
						} elseif ( 429 === $code ) {
							$why = 'سهمیه گوگل پر شده است.';
						} elseif ( in_array( $code, [ 401, 403 ], true ) || in_array( $err, [ 'sgia_no_key', 'sgia_token', 'sgia_key', 'sgia_sign', 'sgia_openssl', 'sgia_auth' ], true ) ) {
							$hint = SGIA_API::hint( $r );
							$why  = $msg . ( $hint ? ' — ' . $hint : '' );
						}
						if ( $why ) {
							$stop = $stop ? $stop : $why;
							$wpdb->update( $t, [ 'last_code' => $code, 'last_error' => $msg ], [ 'id' => $id ] );
							continue;
						}

						// URL-specific rejection: no point retrying. Network/5xx: retry a few times.
						$attempts = $row->attempts + 1;
						$final    = ( $code >= 400 && $code < 500 ) || $attempts >= self::MAX_ATTEMPTS;
						$wpdb->update( $t, [ 'status' => $final ? 'failed' : 'pending', 'attempts' => $attempts, 'last_code' => $code, 'last_error' => $msg ], [ 'id' => $id ] );
						$res['failed']++;
					}
				}
			}
		}

		// 4. Did URLs sent a few days ago get indexed? Runs every time, in parallel.
		if ( $g['recheck_days'] && $left() > 5 ) {
			// One-by-one hosts: only as many as fit in the remaining time (~5s each).
			$n = SGIA_Http::parallel() ? self::RECHECK : min( self::RECHECK, (int) floor( ( $left() - 5 ) / 5 ) );
			if ( $n > 0 ) {
				$res['rechecked'] = self::recheck( $n );
			}
		}

		delete_option( self::LOCK );
		$locked = false;

		if ( $stop ) {
			self::halt( $stop );
			if ( ! $local ) {
				SGIA_Report::alert( $stop );
			}
		}

		$secs = round( microtime( true ) - $start, 1 );
		update_option( self::OPT_LAST, [
			'time'      => time(),
			'sent'      => $res['sent'],
			'failed'    => $res['failed'],
			'skipped'   => $res['skipped'],
			'rechecked' => $res['rechecked'],
			'secs'      => $secs,
		], false );

		$parts = [];
		if ( $res['sent'] || $res['failed'] || ! $note ) {
			$parts[] = sprintf( '%d ارسال شد، %d ناموفق.', $res['sent'], $res['failed'] );
		}
		if ( $res['skipped'] ) {
			$parts[] = sprintf( '%d آدرس پیش از ارسال رد شد.', $res['skipped'] );
		}
		if ( $res['rechecked'] ) {
			$parts[] = sprintf( 'وضعیت ایندکس %d آدرس ارسال‌شده بررسی شد.', $res['rechecked'] );
		}
		if ( $note ) {
			$parts[] = $note;
		}
		if ( $stop ) {
			$parts[] = 'ارسال امروز متوقف شد: ' . $stop;
		}
		if ( ! (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE status = 'pending'" ) ) { // phpcs:ignore
			$parts[] = 'آدرسی در صف نمانده است.';
		}

		$res['ok']  = ! $stop;
		$res['msg'] = implode( ' ', $parts );
		return $res;
	}

	/** Remember the URL WordPress itself generates, so a later save never mistakes encoding for a slug change. */
	private static function remember_permalink( $post_id ) {
		if ( $post_id ) {
			$link = get_permalink( $post_id );
			if ( $link ) {
				update_post_meta( $post_id, SGIA_API::META_URL, $link );
			}
		}
	}

	private static function skip( $row, $reason, $code ) {
		global $wpdb;
		$wpdb->update( self::table(), [ 'status' => 'skipped', 'last_error' => mb_substr( $reason, 0, 250 ), 'last_code' => (int) $code ], [ 'id' => $row->id ] );
		SGIA_Stats::bump( 'skipped' );
		SGIA_API::log_entry( [ 'url' => $row->url, 'type' => 'SKIP', 'source' => 'queue', 'code' => (int) $code, 'msg' => $reason ] );
	}

	/** Inspect, in parallel, URLs whose re-check date has come. @return int checked */
	public static function recheck( $limit ) {
		global $wpdb;
		if ( ! SGIA_Inspect::available() ) {
			return 0;
		}
		$t     = self::table();
		$days  = SGIA_API::settings()['recheck_days'];
		$limit = min( (int) $limit, SGIA_Inspect::remaining() );
		if ( $limit <= 0 ) {
			return 0;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, url, checks FROM {$t} WHERE status = 'sent' AND recheck_at IS NOT NULL AND recheck_at <= %s ORDER BY recheck_at ASC LIMIT %d", current_time( 'mysql', true ), $limit ) ); // phpcs:ignore
		if ( ! $rows ) {
			return 0;
		}
		$urls = [];
		$byid = [];
		foreach ( $rows as $r ) {
			$urls[ (int) $r->id ] = $r->url;
			$byid[ (int) $r->id ] = $r;
		}
		$n = 0;
		foreach ( SGIA_Inspect::inspect_many( $urls ) as $id => $ins ) {
			if ( is_wp_error( $ins ) ) {
				continue;
			}
			$checks = (int) $byid[ $id ]->checks + 1;
			$again  = ! $ins['indexed'] && $checks < self::MAX_CHECKS && $days;
			$wpdb->update( $t, [
				'index_state' => $ins['state'],
				'coverage'    => $ins['coverage_fa'],
				'checked_at'  => current_time( 'mysql', true ),
				'checks'      => $checks,
				'recheck_at'  => $again ? gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS ) : null,
			], [ 'id' => $id ] );
			if ( $ins['indexed'] ) {
				SGIA_Stats::bump( 'found_indexed' );
			}
			$n++;
		}
		return $n;
	}

	/** Last run summary for the queue screen: [time, sent, failed, skipped, rechecked, secs] or null. */
	public static function last_run() {
		$l = get_option( self::OPT_LAST );
		return is_array( $l ) ? $l : null;
	}

	/* ------------------------------------------------------------------ *
	 * Integration API (used by other plugins, e.g. GSC Index Inspector)
	 * ------------------------------------------------------------------ */

	/**
	 * Queue status of the given URLs (percent-encoded or decoded forms both match).
	 *
	 * @param string[] $urls
	 * @return array url => [ status, sent_at (GMT timestamp|0), added_at, last_code, last_error, source,
	 *                        index_state, coverage, checked_at (GMT timestamp|0) ]
	 */
	public static function lookup( array $urls ) {
		global $wpdb;
		self::maybe_install();
		$by_hash = [];
		foreach ( $urls as $u ) {
			$by_hash[ self::key( (string) $u ) ][] = (string) $u;
		}
		$out = [];
		$t   = self::table();
		foreach ( array_chunk( array_keys( $by_hash ), 500 ) as $chunk ) {
			$in   = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT url_hash, status, sent_at, added_at, last_code, last_error, source, index_state, coverage, checked_at FROM {$t} WHERE url_hash IN ({$in})", $chunk ) ); // phpcs:ignore
			foreach ( (array) $rows as $r ) {
				foreach ( $by_hash[ $r->url_hash ] as $u ) {
					$out[ $u ] = [
						'status'      => $r->status,
						'sent_at'     => $r->sent_at ? (int) strtotime( $r->sent_at . ' UTC' ) : 0,
						'added_at'    => (int) strtotime( $r->added_at . ' UTC' ),
						'last_code'   => (int) $r->last_code,
						'last_error'  => $r->last_error,
						'source'      => $r->source,
						'index_state' => $r->index_state,
						'coverage'    => $r->coverage,
						'checked_at'  => $r->checked_at ? (int) strtotime( $r->checked_at . ' UTC' ) : 0,
					];
				}
			}
		}
		return $out;
	}

	/** Sends the queue will still make today: 0 while paused or halted, else min(daily cap left, global quota left). */
	public static function capacity_today() {
		$s = self::settings();
		if ( ! $s['active'] || self::halted() || ! SGIA_API::has_key() ) {
			return 0;
		}
		return max( 0, min( $s['cap'] - self::sent_today(), SGIA_API::quota()['remaining'] ) );
	}

	/* ------------------------------------------------------------------ *
	 * Reading & maintenance
	 * ------------------------------------------------------------------ */

	public static function counts() {
		global $wpdb;
		self::maybe_install();
		$t   = self::table();
		$out = [ 'pending' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'held' => 0 ];
		foreach ( (array) $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$t} GROUP BY status" ) as $r ) { // phpcs:ignore
			if ( isset( $out[ $r->status ] ) ) {
				$out[ $r->status ] = (int) $r->n;
			}
		}
		$out['total']   = $out['pending'] + $out['sent'] + $out['failed'] + $out['skipped'] + $out['held'];
		// Sent URLs whose index status was checked afterwards, and how many are indexed.
		$out['checked'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE status = 'sent' AND checks > 0" ); // phpcs:ignore
		$out['indexed'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE status = 'sent' AND checks > 0 AND index_state = 'indexed'" ); // phpcs:ignore
		$out['already'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE status = 'skipped' AND index_state = 'indexed'" ); // phpcs:ignore
		$out['idx_any'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE index_state = 'indexed'" ); // phpcs:ignore — same rule as the 'indexed' filter
		return $out;
	}

	/** @return array{rows:object[],total:int} */
	public static function rows( $status = '', $search = '', $page = 1, $per = 50 ) {
		global $wpdb;
		$t     = self::table();
		$where = '1=1';
		$args  = [];

		if ( in_array( $status, [ 'pending', 'sent', 'failed', 'skipped', 'held' ], true ) ) {
			$where .= ' AND status = %s';
			$args[] = $status;
		} elseif ( 'indexed' === $status ) {
			$where .= " AND index_state = 'indexed'";
		}
		if ( '' !== $search ) {
			$where .= ' AND url LIKE %s';
			$args[] = '%' . $wpdb->esc_like( $search ) . '%';
		}

		$count_sql = "SELECT COUNT(*) FROM {$t} WHERE {$where}";
		$total     = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( $count_sql, $args ) ) : $wpdb->get_var( $count_sql ) ); // phpcs:ignore

		$order = 'sent' === $status ? 'sent_at DESC, id DESC' : ( 'pending' === $status ? 'priority DESC, id ASC' : 'id ASC' );
		$sql   = "SELECT * FROM {$t} WHERE {$where} ORDER BY {$order} LIMIT %d OFFSET %d";
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $args, [ $per, max( 0, ( $page - 1 ) * $per ) ] ) ) ); // phpcs:ignore

		return [ 'rows' => (array) $rows, 'total' => $total ];
	}

	public static function retry_failed() {
		global $wpdb;
		return (int) $wpdb->query( "UPDATE " . self::table() . " SET status = 'pending', attempts = 0 WHERE status = 'failed'" ); // phpcs:ignore
	}

	/** Put skipped URLs back (e.g. after removing noindex); they are re-checked when sent. */
	public static function retry_skipped() {
		global $wpdb;
		return (int) $wpdb->query( "UPDATE " . self::table() . " SET status = 'pending', last_error = '', last_code = 0, enriched = 0, index_state = '', coverage = '', checked_at = NULL WHERE status = 'skipped'" ); // phpcs:ignore
	}

	public static function clear( $status = '' ) {
		global $wpdb;
		$t = self::table();
		if ( in_array( $status, [ 'pending', 'sent', 'failed', 'skipped', 'held' ], true ) ) {
			return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE status = %s", $status ) ); // phpcs:ignore
		}
		return (int) $wpdb->query( "DELETE FROM {$t}" ); // phpcs:ignore
	}

	public static function delete_row( $id ) {
		global $wpdb;
		return (int) $wpdb->delete( self::table(), [ 'id' => (int) $id ] );
	}
}
