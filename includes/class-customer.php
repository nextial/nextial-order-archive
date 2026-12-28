<?php
/**
 * What WooCommerce knows about a customer, archived orders included.
 *
 * WooCommerce reads "total spent", "number of orders" and "has this customer
 * bought this product?" from the live order tables. Without this class a
 * customer whose orders are all archived would look like someone who never
 * bought: no "verified owner" badge, and no review form on shops that accept
 * reviews from verified owners only.
 *
 * @package NextialOrderArchive
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table names come from $wpdb->prefix and a fixed list; every value goes through $wpdb->prepare() or esc_sql().

class Nextial_OA_Customer {

	const OPT_REFRESHED = 'nextial_oa_customer_refresh';

	public static function init() {
		add_filter( 'woocommerce_pre_customer_bought_product', array( __CLASS__, 'bought' ), 20, 4 );
		add_filter( 'woocommerce_customer_get_total_spent_query', array( __CLASS__, 'spent_query' ), 999, 2 );
		add_filter( 'woocommerce_customer_get_order_count', array( __CLASS__, 'order_count' ), 999, 2 );
		add_action( 'nextial_oa_moved', array( __CLASS__, 'moved' ) );
		add_action( 'nextial_oa_anonymised', array( __CLASS__, 'moved' ) );
		add_action( 'init', array( __CLASS__, 'refresh_once' ), 30 );
	}

	/** Archive tables in the current storage, or null if nothing was ever archived. */
	private static function store() {
		static $cache = array();
		global $wpdb;
		$legacy = Nextial_OA_Archiver::is_legacy();
		$key    = get_current_blog_id() . ( $legacy ? 'c' : 'h' );
		if ( ! empty( $cache[ $key ] ) ) {
			return $cache[ $key ];
		}
		$orders = Nextial_OA_Archiver::archive_table( $legacy ? $wpdb->posts : $wpdb->prefix . 'wc_orders' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $orders ) ) !== $orders ) {
			return null;
		}
		$cache[ $key ] = array(
			'legacy'   => $legacy,
			'orders'   => $orders,
			'meta'     => Nextial_OA_Archiver::archive_table( $legacy ? $wpdb->postmeta : $wpdb->prefix . 'wc_orders_meta' ),
			'items'    => Nextial_OA_Archiver::archive_table( $wpdb->prefix . 'woocommerce_order_items' ),
			'itemmeta' => Nextial_OA_Archiver::archive_table( $wpdb->prefix . 'woocommerce_order_itemmeta' ),
		);
		return $cache[ $key ];
	}

	/** 'wc-completed','wc-processing' … ready for an IN (). */
	private static function statuses( array $statuses ) {
		return "'" . implode( "','", array_map( 'esc_sql', $statuses ) ) . "'";
	}

	private static function paid() {
		return self::statuses( array_map( static fn( $s ) => 'wc-' . $s, wc_get_is_paid_statuses() ) );
	}

	/**
	 * Classic archive: orders with this value in their metadata. Asked before
	 * anything else about them: in one joined query some databases read the
	 * whole archive.
	 *
	 * @return int[]
	 */
	private static function classic_ids( array $s, $meta_key, $value ) {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM `{$s['meta']}` WHERE meta_key = %s AND meta_value = %s", $meta_key, $value ) ) );
	}

	/**
	 * "Has this customer bought this product?": yes if an archived order says
	 * so, otherwise WooCommerce goes on and looks at the live orders.
	 */
	public static function bought( $result, $email, $user_id, $product_id ) {
		if ( null !== $result || ! $product_id ) {
			return $result;
		}
		return in_array( (int) $product_id, self::archived_products( (string) $email, (int) $user_id ), true ) ? true : $result;
	}

	/** Products and variations in the paid archived orders of a customer. */
	private static function archived_products( $email, $user_id ) {
		global $wpdb;
		$email = is_email( $email ) ? $email : '';
		if ( ! $user_id && $email ) {
			$user    = get_user_by( 'email', $email );
			$user_id = $user ? (int) $user->ID : 0;
		}
		if ( ! $user_id && ! $email ) {
			return array();
		}
		$s = self::store();
		if ( ! $s ) {
			return array();
		}
		$key     = 'nxoa_bought_' . md5( $user_id . '|' . strtolower( $email ) . '|' . ( $s['legacy'] ? 'c' : 'h' ) );
		$version = (string) get_option( 'nextial_oa_moved_at', '' );
		$cached  = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['v'], $cached['p'] ) && $cached['v'] === $version ) {
			return $cached['p'];
		}
		$who = array();
		if ( $s['legacy'] ) {
			$mine = array_merge(
				$user_id ? self::classic_ids( $s, '_customer_user', (string) $user_id ) : array(),
				$email ? self::classic_ids( $s, '_billing_email', $email ) : array()
			);
			$from = "`{$s['orders']}` o INNER JOIN `{$s['items']}` i ON i.order_id = o.ID";
			$cond = "o.post_type = 'shop_order' AND o.post_status IN (" . self::paid() . ')' . Nextial_OA_Archiver::in_sql( 'o.ID', array_unique( $mine ), true );
		} else {
			$mine = true;
			if ( $user_id ) {
				$who[] = $wpdb->prepare( 'o.customer_id = %d', $user_id );
			}
			if ( $email ) {
				$who[] = $wpdb->prepare( 'o.billing_email = %s', $email );
			}
			$from = "`{$s['orders']}` o INNER JOIN `{$s['items']}` i ON i.order_id = o.id";
			$cond = "o.type = 'shop_order' AND o.status IN (" . self::paid() . ') AND ( ' . implode( ' OR ', $who ) . ' )';
		}
		// No orders at all: no condition on the IDs either, so do not ask.
		$ids = $mine ? array_map( 'intval', $wpdb->get_col( "SELECT DISTINCT m.meta_value FROM {$from} INNER JOIN `{$s['itemmeta']}` m ON m.order_item_id = i.order_item_id AND m.meta_key IN ('_product_id','_variation_id') AND m.meta_value <> '0' WHERE {$cond}" ) ) : array();
		set_transient( $key, array( 'v' => $version, 'p' => $ids ), DAY_IN_SECONDS );
		return $ids;
	}

	/** Add the archived orders to WooCommerce's own "total spent" query. */
	public static function spent_query( $sql, $customer ) {
		global $wpdb;
		$s  = self::store();
		$id = is_object( $customer ) ? (int) $customer->get_id() : 0;
		if ( ! $s || ! $id ) {
			return $sql;
		}
		if ( $s['legacy'] ) {
			$mine = self::classic_ids( $s, '_customer_user', (string) $id );
			if ( ! $mine ) {
				return $sql;
			}
			$archived = "SELECT SUM(t.meta_value) FROM `{$s['orders']}` o INNER JOIN `{$s['meta']}` t ON t.post_id = o.ID AND t.meta_key = '_order_total' WHERE o.post_type = 'shop_order' AND o.post_status IN (" . self::paid() . ')' . Nextial_OA_Archiver::in_sql( 'o.ID', $mine, true );
		} else {
			$archived = $wpdb->prepare( "SELECT SUM(total_amount) FROM `{$s['orders']}` WHERE type = 'shop_order' AND customer_id = %d AND status IN (" . self::paid() . ')', $id );
		}
		$sum = (float) $wpdb->get_var( $archived );
		if ( ! $sum ) {
			return $sql;
		}
		return 'SELECT COALESCE( ( ' . rtrim( trim( $sql ), ';' ) . ' ), 0 ) + ' . wc_format_decimal( $sum, 8 );
	}

	/**
	 * Number of orders, live and archived. Only when WooCommerce has no saved
	 * number and there is something in the archive for this customer.
	 */
	public static function order_count( $count, $customer ) {
		global $wpdb;
		$s  = '' === $count ? self::store() : null;
		$id = is_object( $customer ) ? (int) $customer->get_id() : 0;
		if ( ! $s || ! $id ) {
			return $count;
		}
		$in    = self::statuses( array_keys( wc_get_order_statuses() ) );
		$query = $s['legacy']
			? "SELECT COUNT(*) FROM `%1\$s` o INNER JOIN `%2\$s` w ON w.post_id = o.ID AND w.meta_key = '_customer_user' AND w.meta_value = '{$id}' WHERE o.post_type = 'shop_order' AND o.post_status IN ({$in})"
			: "SELECT COUNT(*) FROM `%1\$s` WHERE type = 'shop_order' AND customer_id = {$id} AND status IN ({$in})";
		$old   = (int) $wpdb->get_var( sprintf( $query, $s['orders'], $s['meta'] ) );
		if ( ! $old ) {
			return $count; // Nothing archived: WooCommerce counts and saves as usual.
		}
		$total = $old + (int) $wpdb->get_var( sprintf( $query, $s['legacy'] ? $wpdb->posts : $wpdb->prefix . 'wc_orders', $wpdb->postmeta ) );
		// Saved where this WooCommerce version keeps its own number.
		$users = '\Automattic\WooCommerce\Internal\Utilities\Users';
		$site  = method_exists( $users, 'update_site_user_meta' ) ? 'wc_order_count_' . rtrim( $wpdb->get_blog_prefix( get_current_blog_id() ), '_' ) : '_order_count';
		update_user_meta( $id, $site, $total );
		return $total;
	}

	/** The archive changed: saved lists of bought products are read again. */
	public static function moved() {
		update_option( 'nextial_oa_moved_at', uniqid( '', true ), false );
	}

	/**
	 * Once, after the update that added this class: forget the saved totals,
	 * which may have been counted without the archived orders. WooCommerce
	 * works them out again when it needs them.
	 */
	public static function refresh_once() {
		global $wpdb;
		if ( '1' === (string) get_option( self::OPT_REFRESHED, '' ) ) {
			return;
		}
		update_option( self::OPT_REFRESHED, '1', true );
		if ( Nextial_OA_Archiver::archived_count() < 1 ) {
			return;
		}
		$site = rtrim( $wpdb->get_blog_prefix( get_current_blog_id() ), '_' );
		foreach ( array( 'wc_money_spent_' . $site, 'wc_order_count_' . $site, '_money_spent', '_order_count' ) as $key ) {
			delete_metadata( 'user', 0, $key, '', true );
		}
	}
}
