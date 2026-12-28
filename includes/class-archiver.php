<?php
/**
 * The archive engine.
 *
 * Moves whole orders (order row, addresses, operational data, meta, line
 * items and their meta, order notes, and child refunds) from the live HPOS
 * tables into mirror tables with the "nxoa_" prefix, and back.
 *
 * Every batch runs in one database transaction: rows are copied, the copies
 * are counted against the originals, and only then are the originals
 * deleted. Any difference rolls the whole batch back.
 *
 * Shops on the classic storage (HPOS off) have the same engine on wp_posts
 * and wp_postmeta (mirrors nxoa_posts / nxoa_postmeta). It can be turned
 * off with the "nextial_oa_legacy_storage" filter.
 *
 * Analytics tables (wc_order_stats and the lookup tables) are left alone,
 * so WooCommerce reports keep their history. The placeholder posts that HPOS
 * keeps in wp_posts are also left alone: they reserve the order IDs, so a
 * restored order gets its own ID back.
 *
 * @package NextialOrderArchive
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table names come from $wpdb->prefix and a fixed list; every value goes through $wpdb->prepare() or is cast to int.

class Nextial_OA_Archiver {

	const ARCHIVE_PREFIX = 'nxoa_';

	/** Orders read per query while counting for the preview. */
	const PREVIEW_PAGE = 20000;

	/** Statuses that may be archived (without the wc- prefix). */
	const ALLOWED_STATUSES = array( 'completed', 'refunded', 'cancelled', 'failed', 'pending', 'checkout-draft' );

	/**
	 * Live tables handled, keyed by short name, with the column that links a
	 * row to the order ("id" for the orders table itself).
	 */
	public static function tables() {
		global $wpdb;
		if ( self::is_legacy() ) {
			return array(
				'orders'   => array( 'table' => $wpdb->posts, 'key' => 'ID', 'where' => "post_type IN ('shop_order','shop_order_refund')" ),
				'meta'     => array( 'table' => $wpdb->postmeta, 'key' => 'post_id' ),
				'items'    => array( 'table' => $wpdb->prefix . 'woocommerce_order_items', 'key' => 'order_id' ),
				'itemmeta' => array( 'table' => $wpdb->prefix . 'woocommerce_order_itemmeta', 'key' => 'order_item_id', 'via' => 'items' ),
				'notes'    => array( 'table' => $wpdb->comments, 'key' => 'comment_post_ID', 'where' => "comment_type = 'order_note'" ),
				'notemeta' => array( 'table' => $wpdb->commentmeta, 'key' => 'comment_id', 'via' => 'notes' ),
			);
		}
		return array(
			'orders'      => array( 'table' => $wpdb->prefix . 'wc_orders', 'key' => 'id' ),
			'addresses'   => array( 'table' => $wpdb->prefix . 'wc_order_addresses', 'key' => 'order_id' ),
			'operational' => array( 'table' => $wpdb->prefix . 'wc_order_operational_data', 'key' => 'order_id' ),
			'meta'        => array( 'table' => $wpdb->prefix . 'wc_orders_meta', 'key' => 'order_id' ),
			'items'       => array( 'table' => $wpdb->prefix . 'woocommerce_order_items', 'key' => 'order_id' ),
			'itemmeta'    => array( 'table' => $wpdb->prefix . 'woocommerce_order_itemmeta', 'key' => 'order_item_id', 'via' => 'items' ),
			'notes'       => array( 'table' => $wpdb->comments, 'key' => 'comment_post_ID', 'where' => "comment_type = 'order_note'" ),
			'notemeta'    => array( 'table' => $wpdb->commentmeta, 'key' => 'comment_id', 'via' => 'notes' ),
		);
	}

	public static function archive_table( $live ) {
		global $wpdb;
		return $wpdb->prefix . self::ARCHIVE_PREFIX . substr( $live, strlen( $wpdb->prefix ) );
	}

	/**
	 * Does this shop keep its orders in the classic posts tables
	 * (wp_posts / wp_postmeta) instead of HPOS?
	 */
	public static function is_legacy() {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && ! \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Support for the classic posts storage (on since 0.2.0).
	 */
	public static function legacy_enabled() {
		/**
		 * Allow archiving on shops without HPOS (classic posts storage).
		 * Return false to keep the plugin idle on such shops.
		 *
		 * @param bool $enabled Default true.
		 */
		return (bool) apply_filters( 'nextial_oa_legacy_storage', true );
	}

	/**
	 * Column names of the orders table in the current storage.
	 *
	 * @return array{id:string, type:string, status:string, date:string, parent:string, meta_key:string}
	 */
	public static function cols() {
		if ( self::is_legacy() ) {
			return array( 'id' => 'ID', 'type' => 'post_type', 'status' => 'post_status', 'date' => 'post_date_gmt', 'parent' => 'post_parent', 'meta_key' => 'post_id' );
		}
		return array( 'id' => 'id', 'type' => 'type', 'status' => 'status', 'date' => 'date_created_gmt', 'parent' => 'parent_order_id', 'meta_key' => 'order_id' );
	}

	/**
	 * Archived orders kept in the other storage (HPOS vs classic), if any.
	 * Moving is refused then: they must go back with the storage they came from.
	 */
	public static function other_storage_count() {
		global $wpdb;
		$legacy = self::is_legacy();
		$tbl    = self::archive_table( $legacy ? $wpdb->prefix . 'wc_orders' : $wpdb->posts );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl ) ) !== $tbl ) {
			return 0;
		}
		return (int) $wpdb->get_var( $legacy ? "SELECT COUNT(*) FROM `{$tbl}` WHERE type = 'shop_order'" : "SELECT COUNT(*) FROM `{$tbl}` WHERE post_type = 'shop_order'" );
	}

	/* ------------------------------------------------------------------ */
	/* Preconditions                                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Can we run on this site? Returns true or an error message.
	 *
	 * @return true|string
	 */
	public static function check_environment() {
		global $wpdb;
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_container' ) ) {
			return __( 'WooCommerce is not active.', 'nextial-order-archive' );
		}
		if ( ! class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) || ( self::is_legacy() && ! self::legacy_enabled() ) ) {
			return __( 'Archiving on the classic order storage is switched off on this site (filter nextial_oa_legacy_storage). Remove that filter, or turn on High-Performance Order Storage (HPOS) in WooCommerce → Settings → Advanced → Features.', 'nextial-order-archive' );
		}
		if ( 'yes' === get_option( 'woocommerce_custom_orders_table_data_sync_enabled' ) ) {
			return __( 'Compatibility mode (order data sync with the posts table) is on. Turn it off in WooCommerce → Settings → Advanced → Features before archiving, so orders are stored in one place only.', 'nextial-order-archive' );
		}
		if ( self::other_storage_count() > 0 ) {
			return self::is_legacy()
				? __( 'Some orders were archived while High-Performance Order Storage (HPOS) was on. Turn HPOS back on and restore them before archiving with the classic storage.', 'nextial-order-archive' )
				: __( 'Some orders were archived while the shop used the classic posts storage. Switch back to it and restore them before archiving with HPOS.', 'nextial-order-archive' );
		}
		foreach ( self::tables() as $t ) {
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t['table'] ) ) !== $t['table'] ) {
				/* translators: %s: table name */
				return sprintf( __( 'Table %s is missing.', 'nextial-order-archive' ), $t['table'] );
			}
		}
		return true;
	}

	/**
	 * Create the archive tables (same structure as the live ones).
	 */
	public static function install_tables() {
		global $wpdb;
		foreach ( self::tables() as $t ) {
			$archive = self::archive_table( $t['table'] );
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $archive ) ) !== $archive ) {
				$wpdb->query( "CREATE TABLE `{$archive}` LIKE `{$t['table']}`" );
			}
		}
	}

	/**
	 * How much a column type can hold: array( family, size ), or null for
	 * types that are left alone.
	 */
	private static function capacity( $type ) {
		$type  = strtolower( (string) $type );
		$fixed = array(
			'tinyint'    => array( 'int', 1 ),
			'smallint'   => array( 'int', 2 ),
			'mediumint'  => array( 'int', 3 ),
			'int'        => array( 'int', 4 ),
			'bigint'     => array( 'int', 8 ),
			'tinytext'   => array( 'text', 255 ),
			'text'       => array( 'text', 65535 ),
			'mediumtext' => array( 'text', 16777215 ),
			'longtext'   => array( 'text', 4294967295 ),
		);
		if ( preg_match( '/^(?:var)?char\((\d+)\)/', $type, $m ) ) {
			return array( 'text', (int) $m[1] );
		}
		$name = preg_replace( '/[^a-z].*$/', '', $type );
		return $fixed[ $name ] ?? null;
	}

	/**
	 * Bring the archive tables up to date with the live ones before orders go
	 * in: columns added by a later WooCommerce, WordPress or plugin update are
	 * added, text and number columns made larger are made larger here too.
	 * Without this their values would be lost or cut when an order is archived.
	 *
	 * @return string '' or why orders must not be archived now.
	 */
	private static function sync_columns() {
		global $wpdb;
		foreach ( self::tables() as $t ) {
			$live    = $t['table'];
			$archive = self::archive_table( $live );
			$todo    = self::column_gaps( $live, $archive );
			if ( ! $todo ) {
				continue;
			}
			$create = (string) $wpdb->get_var( "SHOW CREATE TABLE `{$live}`", 1 );
			foreach ( $todo as $column => $verb ) {
				if ( preg_match( '/^\s*(`' . preg_quote( $column, '/' ) . '` .+?),?$/m', $create, $m ) ) {
					$def = str_ireplace( ' AUTO_INCREMENT', '', $m[1] );
					$wpdb->query( "ALTER TABLE `{$archive}` {$verb} COLUMN {$def}" );
				}
			}
			$left = self::column_gaps( $live, $archive );
			if ( $left ) {
				return sprintf( 'The archive table %1$s could not be updated to match %2$s (columns: %3$s); nothing was moved. %4$s', $archive, $live, implode( ', ', array_keys( $left ) ), $wpdb->last_error );
			}
		}
		return '';
	}

	/**
	 * Live columns the archive lacks ('ADD') or holds in a smaller type ('MODIFY').
	 *
	 * @return array<string,string>
	 */
	private static function column_gaps( $live, $archive ) {
		global $wpdb;
		$have = array();
		foreach ( (array) $wpdb->get_results( "SHOW COLUMNS FROM `{$archive}`", ARRAY_A ) as $c ) {
			$have[ $c['Field'] ] = $c['Type'];
		}
		$gaps = array();
		foreach ( (array) $wpdb->get_results( "SHOW COLUMNS FROM `{$live}`", ARRAY_A ) as $c ) {
			if ( ! isset( $have[ $c['Field'] ] ) ) {
				$gaps[ $c['Field'] ] = 'ADD';
				continue;
			}
			$a = self::capacity( $c['Type'] );
			$b = self::capacity( $have[ $c['Field'] ] );
			if ( $a && $b && $a[0] === $b[0] && $a[1] > $b[1] ) {
				$gaps[ $c['Field'] ] = 'MODIFY';
			}
		}
		return $gaps;
	}

	/**
	 * Columns present in both tables, so a WooCommerce schema change never
	 * breaks a copy (new columns get their default value on restore).
	 */
	private static function common_columns( $a, $b ) {
		global $wpdb;
		$ca = $wpdb->get_col( "SHOW COLUMNS FROM `{$a}`" );
		$cb = $wpdb->get_col( "SHOW COLUMNS FROM `{$b}`" );
		$common = array_values( array_intersect( $ca, $cb ) );
		return '`' . implode( '`,`', $common ) . '`';
	}

	/* ------------------------------------------------------------------ */
	/* Selection                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Orders matching a rule, oldest first, without the excluded ones.
	 *
	 * @param array $rule  statuses (string[]), older_than_days (int).
	 * @param int   $limit Max IDs.
	 * @return array{ids:int[], excluded:array<string,int>}
	 */
	public static function candidates( array $rule, $limit = 50 ) {
		global $wpdb;
		$orders   = self::tables()['orders']['table'];
		$c        = self::cols();
		$statuses = array_values( array_intersect( (array) ( $rule['statuses'] ?? array() ), self::ALLOWED_STATUSES ) );
		$days     = max( 0, (int) ( $rule['older_than_days'] ?? 365 ) );
		if ( empty( $statuses ) ) {
			return array(
				'ids'      => array(),
				'excluded' => array(),
			);
		}
		$wc_statuses = self::db_statuses( $statuses );
		$cutoff   = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$in       = implode( ',', array_fill( 0, count( $wc_statuses ), '%s' ) );
		$limit    = max( 1, (int) $limit );
		$excluded = array(
			'subscription' => 0,
			'downloads'    => 0,
			'restored'     => 0,
		);
		$keep     = array();
		$after    = ''; // Go on after the last order looked at (date, then ID).
		$chunk    = 500;
		$why_sql  = self::reason_sql();
		while ( count( $keep ) < $limit ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in holds one %s per status; $why_sql and $after are built from table names and prepared values.
					"SELECT o.{$c['id']} AS id, o.{$c['date']} AS created, {$why_sql['reason']} AS reason FROM {$orders} o {$why_sql['join']} WHERE o.{$c['type']} = 'shop_order' AND o.{$c['status']} IN ({$in}) AND o.{$c['date']} < %s{$after} ORDER BY o.{$c['date']} ASC, o.{$c['id']} ASC LIMIT %d",
					array_merge( $wc_statuses, array( $cutoff, $chunk ) )
				),
				ARRAY_A
			);
			if ( empty( $rows ) ) {
				break;
			}
			foreach ( $rows as $row ) {
				$why = self::final_reason( (int) $row['id'], (string) $row['reason'] );
				if ( $why ) {
					$excluded[ $why ] = ( $excluded[ $why ] ?? 0 ) + 1;
					continue;
				}
				$keep[] = (int) $row['id'];
				if ( count( $keep ) >= $limit ) {
					break;
				}
			}
			$last  = end( $rows );
			$after = $wpdb->prepare( " AND ( o.{$c['date']} > %s OR ( o.{$c['date']} = %s AND o.{$c['id']} > %d ) )", $last['created'], $last['created'], $last['id'] );
			$chunk = min( 5000, $chunk * 2 ); // Many orders kept live in a row: look further ahead.
		}
		return array(
			'ids'      => $keep,
			'excluded' => $excluded,
		);
	}

	/**
	 * Status values as stored in the orders table. Classic storage also
	 * keeps checkout drafts with the "wc-" prefix.
	 *
	 * @param string[] $statuses Statuses without prefix.
	 * @return string[]
	 */
	private static function db_statuses( array $statuses ) {
		$out = array();
		foreach ( $statuses as $s ) {
			if ( 'checkout-draft' === $s ) {
				$out[] = 'checkout-draft';
				if ( self::is_legacy() ) {
					$out[] = 'wc-checkout-draft';
				}
			} else {
				$out[] = 'wc-' . $s;
			}
		}
		return $out;
	}

	/**
	 * The built-in exclusion rules in SQL, for orders with alias `o` (same
	 * order as exclusion_reason()): 'subscription', 'restored', 'downloads'
	 * or ''. The few orders to keep are read once and joined, instead of
	 * looking up every order: seconds become milliseconds on a big shop.
	 *
	 * @return array{reason:string, join:string}
	 */
	private static function reason_sql() {
		global $wpdb;
		$t    = self::tables();
		$c    = self::cols();
		$o    = $t['orders']['table'];
		$m    = $t['meta']['table'];
		$k    = $c['meta_key'];
		$perm = $wpdb->prefix . 'woocommerce_downloadable_product_permissions';
		$when = "WHEN ks.id IS NOT NULL THEN 'subscription' WHEN kr.id IS NOT NULL THEN 'restored'";
		$join = "LEFT JOIN (SELECT {$k} AS id FROM `{$m}` WHERE meta_key IN ('_subscription_renewal','_subscription_resubscribe','_subscription_switch') UNION SELECT {$c['parent']} FROM `{$o}` WHERE {$c['type']} = 'shop_subscription') ks ON ks.id = o.{$c['id']}"
			. " LEFT JOIN (SELECT DISTINCT {$k} AS id FROM `{$m}` WHERE meta_key = '_nextial_oa_restored') kr ON kr.id = o.{$c['id']}";
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $perm ) ) === $perm ) {
			$when .= " WHEN kd.id IS NOT NULL THEN 'downloads'";
			$join .= $wpdb->prepare( " LEFT JOIN (SELECT DISTINCT order_id AS id FROM `{$perm}` WHERE access_expires IS NULL OR access_expires > %s) kd ON kd.id = o.{$c['id']}", gmdate( 'Y-m-d H:i:s' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return array(
			'reason' => "CASE {$when} ELSE '' END",
			'join'   => $join,
		);
	}

	/**
	 * Built-in reason from SQL, then the public filter for orders it allows.
	 */
	private static function final_reason( $order_id, $sql_reason ) {
		if ( '' !== $sql_reason ) {
			return $sql_reason;
		}
		/** This filter is documented in exclusion_reason(). */
		return (string) apply_filters( 'nextial_oa_exclusion_reason', '', (int) $order_id );
	}

	/**
	 * Why an order must stay live, or '' if it can be archived.
	 */
	public static function exclusion_reason( $order_id ) {
		global $wpdb;
		$order_id = (int) $order_id;
		$t        = self::tables();
		$c        = self::cols();
		$o        = $t['orders']['table'];
		$m        = $t['meta']['table'];
		// Orders linked to WooCommerce Subscriptions (parent or renewal of any subscription).
		$sub = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM `{$o}` WHERE {$c['type']} = 'shop_subscription' AND {$c['parent']} = %d",
				$order_id
			)
		);
		$renew = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM `{$m}` WHERE {$c['meta_key']} = %d AND meta_key IN ('_subscription_renewal','_subscription_resubscribe','_subscription_switch')",
				$order_id
			)
		);
		if ( (int) $sub > 0 || (int) $renew > 0 ) {
			return 'subscription';
		}
		// Restored by hand: the shop owner wants it live.
		$restored = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM `{$m}` WHERE {$c['meta_key']} = %d AND meta_key = '_nextial_oa_restored'",
				$order_id
			)
		);
		if ( (int) $restored > 0 ) {
			return 'restored';
		}
		// Orders with downloads the customer may still use.
		$perm_table = $wpdb->prefix . 'woocommerce_downloadable_product_permissions';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $perm_table ) ) === $perm_table ) {
			$live = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$perm_table} WHERE order_id = %d AND ( access_expires IS NULL OR access_expires > %s )",
					$order_id,
					gmdate( 'Y-m-d H:i:s' )
				)
			);
			if ( (int) $live > 0 ) {
				return 'downloads';
			}
		}
		/**
		 * Return a non-empty string to keep an order live.
		 *
		 * @param string $reason   '' to allow archiving.
		 * @param int    $order_id Order ID.
		 */
		return (string) apply_filters( 'nextial_oa_exclusion_reason', '', $order_id );
	}

	/**
	 * Count matching orders (dry run).
	 *
	 * @return array{total:int, archivable:int, excluded:array<string,int>, oldest:string|null, newest:string|null}
	 */
	public static function preview( array $rule ) {
		global $wpdb;
		$orders   = self::tables()['orders']['table'];
		$c        = self::cols();
		$statuses = array_values( array_intersect( (array) ( $rule['statuses'] ?? array() ), self::ALLOWED_STATUSES ) );
		$out      = array(
			'total'      => 0,
			'archivable' => 0,
			'excluded'   => array(
				'subscription' => 0,
				'downloads'    => 0,
			),
			'oldest'     => null,
			'newest'     => null,
		);
		if ( empty( $statuses ) ) {
			return $out;
		}
		$wc_statuses = self::db_statuses( $statuses );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 0, (int) ( $rule['older_than_days'] ?? 365 ) ) * DAY_IN_SECONDS );
		$in     = implode( ',', array_fill( 0, count( $wc_statuses ), '%s' ) );
		$why_sql = self::reason_sql();
		$last   = 0;
		do { // In pages, so a big shop is counted to the end.
			$rows = $wpdb->get_results(
				$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- see candidates().
					"SELECT o.{$c['id']} AS id, {$why_sql['reason']} AS reason FROM {$orders} o {$why_sql['join']} WHERE o.{$c['type']} = 'shop_order' AND o.{$c['status']} IN ({$in}) AND o.{$c['date']} < %s AND o.{$c['id']} > %d ORDER BY o.{$c['id']} ASC LIMIT %d",
					array_merge( $wc_statuses, array( $cutoff, $last, self::PREVIEW_PAGE ) )
				),
				ARRAY_A
			);
			$out['total'] += count( $rows );
			foreach ( $rows as $row ) {
				$last = (int) $row['id'];
				$why  = self::final_reason( $last, (string) $row['reason'] );
				if ( $why ) {
					$out['excluded'][ $why ] = ( $out['excluded'][ $why ] ?? 0 ) + 1;
				} else {
					++$out['archivable'];
				}
			}
		} while ( count( $rows ) === self::PREVIEW_PAGE );
		if ( $out['total'] ) {
			$range         = $wpdb->get_row(
				$wpdb->prepare( "SELECT MIN({$c['date']}) AS a, MAX({$c['date']}) AS b FROM {$orders} WHERE {$c['type']} = 'shop_order' AND {$c['status']} IN ({$in}) AND {$c['date']} < %s", array_merge( $wc_statuses, array( $cutoff ) ) ),
				ARRAY_A
			);
			$out['oldest'] = $range['a'];
			$out['newest'] = $range['b'];
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Move                                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Archive these orders (with their refunds). All or nothing.
	 *
	 * @param int[] $order_ids Order IDs.
	 * @return array{ok:bool, moved:int, error:string}
	 */
	public static function archive( array $order_ids ) {
		return self::move( $order_ids, 'archive' );
	}

	/**
	 * Restore archived orders (with their refunds). All or nothing.
	 *
	 * @param int[] $order_ids Order IDs.
	 * @return array{ok:bool, moved:int, error:string}
	 */
	public static function restore( array $order_ids ) {
		return self::move( $order_ids, 'restore' );
	}

	/**
	 * Name of the "one move at a time" lock. MySQL locks are server-wide, so the
	 * name is made for this site: another shop on the same server must not wait.
	 *
	 * @return string
	 */
	public static function lock_name() {
		global $wpdb;
		// Order Archive Pro before 0.7.6 asks for the old name: use the same one.
		if ( defined( 'NEXTIAL_OAP_VERSION' ) && version_compare( NEXTIAL_OAP_VERSION, '0.7.6', '<' ) ) {
			return 'nextial_oa_move';
		}
		return 'nextial_oa_' . md5( DB_NAME . '|' . $wpdb->prefix );
	}

	private static function move( array $order_ids, $direction ) {
		global $wpdb;
		// One move at a time on this site: counts, checks and the transaction
		// all happen under the lock (two runs could otherwise deadlock).
		$lock = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 15)', self::lock_name() ) );
		if ( 1 !== $lock ) {
			return array( 'ok' => false, 'moved' => 0, 'error' => 'Another archive or restore is running; try again in a moment.' );
		}
		try {
			return self::move_locked( $order_ids, $direction );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
		}
	}

	private static function move_locked( array $order_ids, $direction ) {
		global $wpdb;
		$env = self::check_environment();
		if ( true !== $env ) {
			return array( 'ok' => false, 'moved' => 0, 'error' => $env );
		}
		self::install_tables();
		$order_ids = array_values( array_unique( array_filter( array_map( 'intval', $order_ids ) ) ) );
		if ( empty( $order_ids ) ) {
			return array( 'ok' => true, 'moved' => 0, 'error' => '' );
		}
		if ( 'archive' === $direction ) {
			$gap = self::sync_columns();
			if ( '' !== $gap ) {
				Nextial_OA_Log::add( $direction, 0, $gap );
				return array( 'ok' => false, 'moved' => 0, 'error' => $gap );
			}
		}
		$t = self::tables();
		$c = self::cols();

		// Source and destination per table.
		$src = array();
		$dst = array();
		foreach ( $t as $k => $def ) {
			$live      = $def['table'];
			$arch      = self::archive_table( $live );
			$src[ $k ] = 'archive' === $direction ? $live : $arch;
			$dst[ $k ] = 'archive' === $direction ? $arch : $live;
		}

		// Add child refunds.
		$ids_sql = implode( ',', $order_ids );
		$refunds = array_map( 'intval', $wpdb->get_col( "SELECT {$c['id']} FROM `{$src['orders']}` WHERE {$c['type']} = 'shop_order_refund' AND {$c['parent']} IN ({$ids_sql})" ) );
		$all     = array_values( array_unique( array_merge( $order_ids, $refunds ) ) );
		$all_sql = implode( ',', $all );

		// Only orders that really are in the source.
		$found = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$src['orders']}` WHERE {$c['id']} IN ({$ids_sql}) AND {$c['type']} = 'shop_order'" );
		if ( $found !== count( $order_ids ) ) {
			return array( 'ok' => false, 'moved' => 0, 'error' => 'archive' === $direction ? 'Some orders are no longer in the live tables.' : 'Some orders are not in the archive.' );
		}
		// Never overwrite: none of these IDs may exist in the destination.
		$clash = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$dst['orders']}` WHERE {$c['id']} IN ({$all_sql})" );
		if ( $clash > 0 ) {
			return array( 'ok' => false, 'moved' => 0, 'error' => 'Some order IDs already exist in the destination tables; nothing was moved.' );
		}

		// Row selectors per table.
		$where = array();
		foreach ( $t as $k => $def ) {
			if ( 'itemmeta' === $k ) {
				$where[ $k ] = "`{$def['key']}` IN (SELECT order_item_id FROM `{$src['items']}` WHERE order_id IN ({$all_sql}))";
			} elseif ( 'notemeta' === $k ) {
				$where[ $k ] = "`{$def['key']}` IN (SELECT comment_ID FROM `{$src['notes']}` WHERE comment_type = 'order_note' AND comment_post_ID IN ({$all_sql}))";
			} else {
				$where[ $k ] = "`{$def['key']}` IN ({$all_sql})" . ( isset( $def['where'] ) ? ' AND ' . $def['where'] : '' );
			}
		}
		// Metadata first must be read before the parent rows are gone: count everything up front.
		$counts = array();
		foreach ( $t as $k => $def ) {
			$counts[ $k ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$src[ $k ]}` WHERE {$where[ $k ]}" );
		}

		$delete = array();
		foreach ( $t as $k => $def ) {
			$delete[ $k ] = "DELETE FROM `{$src[ $k ]}` WHERE {$where[ $k ]}";
		}
		// Joined, not "IN (SELECT …)": in a DELETE, MariaDB before 11.1 and MySQL
		// before 8.0.21 would read the whole live table for every batch.
		$delete['itemmeta'] = "DELETE m FROM `{$src['itemmeta']}` m INNER JOIN `{$src['items']}` i ON i.order_item_id = m.order_item_id WHERE i.order_id IN ({$all_sql})";
		$delete['notemeta'] = "DELETE m FROM `{$src['notemeta']}` m INNER JOIN `{$src['notes']}` n ON n.comment_ID = m.comment_id WHERE n.comment_type = 'order_note' AND n.comment_post_ID IN ({$all_sql})";

		$fail = '';
		for ( $attempt = 1; $attempt <= 3; $attempt++ ) {
			$fail = self::transaction( $t, $src, $dst, $where, $counts, $delete );
			if ( '' === $fail || ! preg_match( '/deadlock|lock wait timeout/i', $fail ) ) {
				break;
			}
			usleep( 300000 * $attempt ); // Retryable: wait and try the whole batch again.
		}
		if ( '' !== $fail ) {
			Nextial_OA_Log::add( $direction, 0, $fail );
			return array( 'ok' => false, 'moved' => 0, 'error' => $fail );
		}

		if ( 'restore' === $direction ) {
			// Remember the restore, so automatic runs do not archive it again.
			foreach ( $order_ids as $id ) {
				$wpdb->insert(
					$t['meta']['table'],
					array(
						$c['meta_key'] => $id,
						'meta_key'   => '_nextial_oa_restored', // phpcs:ignore WordPress.DB.SlowDBQuery
						'meta_value' => (string) time(), // phpcs:ignore WordPress.DB.SlowDBQuery
					)
				);
			}
		}
		foreach ( $all as $id ) {
			self::flush_cache( $id );
		}
		Nextial_OA_Log::add( $direction, count( $order_ids ), '' );
		/**
		 * Fires after orders were archived or restored.
		 *
		 * @param int[]  $order_ids Orders moved (refunds not included).
		 * @param string $direction 'archive' or 'restore'.
		 */
		do_action( 'nextial_oa_moved', $order_ids, $direction );
		return array( 'ok' => true, 'moved' => count( $order_ids ), 'error' => '' );
	}

	/**
	 * Copy, check, delete, inside one transaction. Returns '' on success
	 * (committed) or the reason it was rolled back.
	 */
	private static function transaction( array $t, array $src, array $dst, array $where, array $counts, array $delete ) {
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' );
		foreach ( $t as $k => $def ) {
			$cols = self::common_columns( $src[ $k ], $dst[ $k ] );
			$res  = $wpdb->query( "INSERT INTO `{$dst[ $k ]}` ({$cols}) SELECT {$cols} FROM `{$src[ $k ]}` WHERE {$where[ $k ]}" );
			if ( false === $res || (int) $res !== $counts[ $k ] ) {
				$err = sprintf( 'Copy check failed for %s (expected %d rows, copied %s). %s', $k, $counts[ $k ], var_export( $res, true ), $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
				$wpdb->query( 'ROLLBACK' );
				return $err;
			}
		}
		foreach ( array_intersect( array( 'itemmeta', 'notemeta', 'items', 'notes', 'meta', 'addresses', 'operational', 'orders' ), array_keys( $t ) ) as $k ) {
			$res = $wpdb->query( $delete[ $k ] );
			if ( false === $res || (int) $res !== $counts[ $k ] ) {
				$err = sprintf( 'Delete check failed for %s (expected %d rows, deleted %s). %s', $k, $counts[ $k ], var_export( $res, true ), $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
				$wpdb->query( 'ROLLBACK' );
				return $err;
			}
		}
		$wpdb->query( 'COMMIT' );
		return '';
	}

	public static function flush_cache( $id ) {
		wp_cache_delete( $id, 'orders' );
		wp_cache_delete( 'order-' . $id, 'orders' );
		if ( function_exists( 'wc_get_container' ) && class_exists( '\Automattic\WooCommerce\Caches\OrderCache' ) ) {
			try {
				wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $id );
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				// Cache not available: nothing to clear.
			}
		}
		clean_post_cache( $id );
	}

	/* ------------------------------------------------------------------ */
	/* Archived orders                                                     */
	/* ------------------------------------------------------------------ */

	public static function archived_count() {
		global $wpdb;
		$a = self::archive_table( self::tables()['orders']['table'] );
		$c = self::cols();
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $a ) ) !== $a ) {
			return 0;
		}
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$a}` WHERE {$c['type']} = 'shop_order'" );
	}

	/**
	 * Search archived orders by ID, e-mail or name.
	 *
	 * @return array[]
	 */
	public static function search_archived( $term, $limit = 50 ) {
		global $wpdb;
		$q = self::archived_query();
		if ( ! $q ) {
			return array();
		}
		$term  = trim( (string) $term );
		$limit = max( 1, min( 200, (int) $limit ) );
		$sql   = "SELECT {$q['fields']} FROM {$q['from']} WHERE {$q['type']}";
		if ( '' === $term ) {
			return $wpdb->get_results( $wpdb->prepare( $sql . " ORDER BY {$q['date']} DESC LIMIT %d", $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		return $wpdb->get_results( $sql . ' AND ' . self::match_sql( $term ) . " ORDER BY {$q['date']} DESC LIMIT " . (int) $limit, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * SQL pieces to list and search archived orders in the current storage,
	 * or null when there is no archive yet.
	 *
	 * @return array{fields:string, from:string, type:string, id:string, date:string}|null
	 */
	private static function archived_query() {
		global $wpdb;
		if ( self::is_legacy() ) {
			$p  = self::archive_table( $wpdb->posts );
			$pm = self::archive_table( $wpdb->postmeta );
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $p ) ) !== $p ) {
				return null;
			}
			$from = "`{$p}` o";
			foreach ( array( 'em' => '_billing_email', 'fn' => '_billing_first_name', 'ln' => '_billing_last_name', 'tot' => '_order_total', 'cur' => '_order_currency' ) as $alias => $key ) {
				$from .= " LEFT JOIN `{$pm}` {$alias} ON {$alias}.post_id = o.ID AND {$alias}.meta_key = '{$key}'";
			}
			return array(
				'fields' => 'o.ID AS id, o.post_status AS status, tot.meta_value AS total_amount, cur.meta_value AS currency, o.post_date_gmt AS date_created_gmt, em.meta_value AS billing_email, fn.meta_value AS first_name, ln.meta_value AS last_name',
				'from'   => $from,
				'type'   => "o.post_type = 'shop_order'",
				'id'     => 'o.ID',
				'date'   => 'o.post_date_gmt',
			);
		}
		$o = self::archive_table( $wpdb->prefix . 'wc_orders' );
		$a = self::archive_table( $wpdb->prefix . 'wc_order_addresses' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $o ) ) !== $o ) {
			return null;
		}
		return array(
			'fields' => 'o.id, o.status, o.total_amount, o.currency, o.date_created_gmt, o.billing_email, ba.first_name, ba.last_name',
			'from'   => "`{$o}` o LEFT JOIN `{$a}` ba ON ba.order_id = o.id AND ba.address_type = 'billing'",
			'type'   => "o.type = 'shop_order'",
			'id'     => 'o.id',
			'date'   => 'o.date_created_gmt',
		);
	}

	/**
	 * Condition for archived_query(): order number, or part of the e-mail, of
	 * the first or last name, or of "first last".
	 *
	 * @param string $term Search term, not empty and trimmed.
	 */
	private static function match_sql( $term ) {
		global $wpdb;
		$id   = ctype_digit( ltrim( $term, '#' ) ) ? (int) ltrim( $term, '#' ) : 0;
		$like = '%' . $wpdb->esc_like( $term ) . '%';
		if ( ! self::is_legacy() ) {
			return $wpdb->prepare( "( o.id = %d OR o.billing_email LIKE %s OR ba.first_name LIKE %s OR ba.last_name LIKE %s OR CONCAT(ba.first_name, ' ', ba.last_name) LIKE %s )", $id, $like, $like, $like, $like );
		}
		// Classic storage: find the metadata rows first. Reading them order by
		// order takes seconds on a big archive.
		$pm  = self::archive_table( $wpdb->postmeta );
		$sql = $wpdb->prepare( "o.ID = %d OR o.ID IN (SELECT post_id FROM `{$pm}` WHERE meta_key IN ('_billing_email','_billing_first_name','_billing_last_name') AND meta_value LIKE %s)", $id, $like );
		for ( $at = strpos( $term, ' ' ); false !== $at; $at = strpos( $term, ' ', $at + 1 ) ) {
			$sql .= $wpdb->prepare(
				" OR o.ID IN (SELECT f.post_id FROM `{$pm}` f INNER JOIN `{$pm}` l ON l.post_id = f.post_id AND l.meta_key = '_billing_last_name' AND l.meta_value LIKE %s WHERE f.meta_key = '_billing_first_name' AND f.meta_value LIKE %s)",
				$wpdb->esc_like( substr( $term, $at + 1 ) ) . '%',
				'%' . $wpdb->esc_like( substr( $term, 0, $at ) )
			);
		}
		return "( {$sql} )";
	}

	/**
	 * IDs of archived orders matching a search (same matching as
	 * search_archived()), newest first.
	 *
	 * @param string $term    Search term ('' = all).
	 * @param int    $limit   Max IDs.
	 * @param int[]  $exclude IDs to leave out.
	 * @return int[]
	 */
	public static function archived_ids( $term, $limit = 50, array $exclude = array() ) {
		global $wpdb;
		$q = self::archived_query();
		if ( ! $q ) {
			return array();
		}
		$term    = trim( (string) $term );
		$limit   = max( 1, min( 500, (int) $limit ) );
		$exclude = array_values( array_filter( array_map( 'intval', $exclude ) ) );
		$sql     = "SELECT {$q['id']} FROM {$q['from']} WHERE {$q['type']}";
		if ( $exclude ) {
			$sql .= " AND {$q['id']} NOT IN (" . implode( ',', $exclude ) . ')';
		}
		if ( '' === $term ) {
			return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $sql . " ORDER BY {$q['date']} DESC, {$q['id']} DESC LIMIT %d", $limit ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		return array_map( 'intval', $wpdb->get_col( $sql . ' AND ' . self::match_sql( $term ) . " ORDER BY {$q['date']} DESC, {$q['id']} DESC LIMIT " . (int) $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** Address fields kept per address type (same names as HPOS columns). */
	const ADDRESS_FIELDS = array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'email', 'phone' );

	/**
	 * Classic storage: postmeta key for each HPOS order column we read or
	 * anonymise. The customer note lives in post_excerpt.
	 */
	const LEGACY_META = array(
		'billing_email'        => '_billing_email',
		'customer_id'          => '_customer_user',
		'total_amount'         => '_order_total',
		'currency'             => '_order_currency',
		'payment_method_title' => '_payment_method_title',
		'ip_address'           => '_customer_ip_address',
		'user_agent'           => '_customer_user_agent',
		'transaction_id'       => '_transaction_id',
	);

	/**
	 * One archived order from the classic archive, shaped like the HPOS rows
	 * (order columns, addresses by type, refunded amount, discount), or null.
	 *
	 * @param int $order_id Order ID (an order or a refund).
	 * @return array{order:array, addresses:array, refunded:float, discount:float}|null
	 */
	public static function legacy_archived_order( $order_id ) {
		global $wpdb;
		$p  = self::archive_table( $wpdb->posts );
		$pm = self::archive_table( $wpdb->postmeta );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $p ) ) !== $p ) {
			return null;
		}
		$post = $wpdb->get_row( $wpdb->prepare( "SELECT ID, post_type, post_status, post_date_gmt, post_parent, post_excerpt FROM `{$p}` WHERE ID = %d AND post_type IN ('shop_order','shop_order_refund')", (int) $order_id ), ARRAY_A );
		if ( ! $post ) {
			return null;
		}
		$meta = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM `{$pm}` WHERE post_id = %d", (int) $order_id ), ARRAY_A ) as $m ) {
			if ( ! isset( $meta[ $m['meta_key'] ] ) ) {
				$meta[ $m['meta_key'] ] = $m['meta_value'];
			}
		}
		$order = array(
			'id'               => (int) $post['ID'],
			'type'             => $post['post_type'],
			'status'           => $post['post_status'],
			'date_created_gmt' => $post['post_date_gmt'],
			'parent_order_id'  => (int) $post['post_parent'],
			'customer_note'    => $post['post_excerpt'],
			'tax_amount'       => (string) ( (float) ( $meta['_order_tax'] ?? 0 ) + (float) ( $meta['_order_shipping_tax'] ?? 0 ) ),
		);
		foreach ( self::LEGACY_META as $col => $key ) {
			$order[ $col ] = $meta[ $key ] ?? '';
		}
		$order['customer_id'] = (int) $order['customer_id'];
		$addresses            = array();
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			$a   = array( 'address_type' => $type );
			$any = false;
			foreach ( self::ADDRESS_FIELDS as $f ) {
				$a[ $f ] = $meta[ "_{$type}_{$f}" ] ?? '';
				$any     = $any || '' !== (string) $a[ $f ];
			}
			if ( $any ) {
				$addresses[ $type ] = $a;
			}
		}
		$refunded = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(ABS(m.meta_value)),0) FROM `{$p}` r JOIN `{$pm}` m ON m.post_id = r.ID AND m.meta_key = '_order_total' WHERE r.post_type = 'shop_order_refund' AND r.post_parent = %d", (int) $order_id ) );
		return array(
			'order'     => $order,
			'addresses' => $addresses,
			'refunded'  => $refunded,
			'discount'  => (float) ( $meta['_cart_discount'] ?? 0 ),
		);
	}

	/** " AND column NOT IN (…)" for a list of IDs, " AND column IN (…)" with $only; '' for no IDs. */
	public static function in_sql( $column, array $ids, $only = false ) {
		return $ids ? " AND {$column} " . ( $only ? 'IN' : 'NOT IN' ) . ' (' . implode( ',', array_map( 'intval', $ids ) ) . ')' : '';
	}

	/**
	 * Classic archive: IDs of a person's archived orders, matched by
	 * customer ID or by billing/shipping e-mail. Oldest first. $ids and
	 * $only as in in_sql().
	 *
	 * @return int[]
	 */
	public static function legacy_archived_ids_for( $user_id, $email, $limit, $offset = 0, array $ids = array(), $only = false ) {
		global $wpdb;
		$p  = self::archive_table( $wpdb->posts );
		$pm = self::archive_table( $wpdb->postmeta );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $p ) ) !== $p ) {
			return array();
		}
		$user_id = (int) $user_id;
		$email   = (string) $email;
		$in      = self::in_sql( 'p.ID', $ids, $only );
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM `{$p}` p WHERE p.post_type = 'shop_order'{$in} AND EXISTS ( SELECT 1 FROM `{$pm}` m WHERE m.post_id = p.ID AND ( ( %d > 0 AND m.meta_key = '_customer_user' AND m.meta_value = %s ) OR ( %s <> '' AND m.meta_key IN ('_billing_email','_shipping_email') AND m.meta_value = %s ) ) ) ORDER BY p.ID ASC LIMIT %d OFFSET %d",
					$user_id,
					(string) $user_id,
					$email,
					$email,
					max( 1, (int) $limit ),
					max( 0, (int) $offset )
				)
			)
		);
	}

	/**
	 * Restore many orders: in batches of 50, all or nothing per batch. If a
	 * batch is refused (for example one order ID already exists in the live
	 * tables), its orders are tried one by one, so one conflict does not
	 * block the others. Nothing is ever overwritten.
	 *
	 * @param int[] $order_ids Order IDs.
	 * @return array{restored:int, failed:array<int,string>}
	 */
	public static function restore_many( array $order_ids ) {
		$order_ids = array_values( array_unique( array_filter( array_map( 'intval', $order_ids ) ) ) );
		$out       = array(
			'restored' => 0,
			'failed'   => array(),
		);
		foreach ( array_chunk( $order_ids, 50 ) as $chunk ) {
			$res = self::restore( $chunk );
			if ( $res['ok'] ) {
				$out['restored'] += $res['moved'];
				continue;
			}
			if ( false !== strpos( $res['error'], 'Another archive or restore is running' ) ) {
				foreach ( $chunk as $id ) {
					$out['failed'][ $id ] = $res['error'];
				}
				continue;
			}
			foreach ( $chunk as $id ) {
				$one = self::restore( array( $id ) );
				if ( $one['ok'] ) {
					$out['restored'] += $one['moved'];
				} else {
					$out['failed'][ $id ] = $one['error'];
				}
			}
		}
		return $out;
	}

	/**
	 * Fingerprint of an order's rows (for tests and the integrity check):
	 * row count and a checksum per table, wherever the order lives.
	 *
	 * @return array<string,string>
	 */
	public static function fingerprint( $order_id, $where_live = true ) {
		global $wpdb;
		$order_id = (int) $order_id;
		$out      = array();
		foreach ( self::tables() as $k => $def ) {
			$tbl   = $where_live ? $def['table'] : self::archive_table( $def['table'] );
			$items = $where_live ? $wpdb->prefix . 'woocommerce_order_items' : self::archive_table( $wpdb->prefix . 'woocommerce_order_items' );
			$notes = $where_live ? $wpdb->comments : self::archive_table( $wpdb->comments );
			if ( 'itemmeta' === $k ) {
				$w = "`order_item_id` IN (SELECT order_item_id FROM `{$items}` WHERE order_id = {$order_id})";
			} elseif ( 'notemeta' === $k ) {
				$w = "`comment_id` IN (SELECT comment_ID FROM `{$notes}` WHERE comment_type = 'order_note' AND comment_post_ID = {$order_id})";
			} elseif ( 'meta' === $k ) {
				$w = "`{$def['key']}` = {$order_id} AND meta_key <> '_nextial_oa_restored'";
			} else {
				$w = "`{$def['key']}` = {$order_id}" . ( isset( $def['where'] ) ? ' AND ' . $def['where'] : '' );
			}
			$rows      = $wpdb->get_results( "SELECT * FROM `{$tbl}` WHERE {$w}", ARRAY_A );
			$rows      = is_array( $rows ) ? $rows : array();
			$norm      = array_map( 'wp_json_encode', $rows );
			sort( $norm );
			$out[ $k ] = count( $rows ) . ':' . md5( implode( "\n", $norm ) );
		}
		return $out;
	}
}
