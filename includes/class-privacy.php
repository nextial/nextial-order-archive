<?php
/**
 * WordPress privacy tools (Tools → Export/Erase Personal Data) for orders
 * that live in the archive tables.
 *
 * WooCommerce only sees live orders, so without this an access or erasure
 * request would silently skip every archived order.
 *
 * @package NextialOrderArchive
 */

defined( 'ABSPATH' ) || exit;

class Nextial_OA_Privacy {

	/** Orders handled per page of a request. */
	const PER_PAGE = 10;

	/** One-time clean-up of orders anonymised by 0.3.2 or older. */
	const HOOK_CLEAN = 'nextial_oa_privacy_clean';
	const OPT_CLEAN  = 'nextial_oa_privacy_clean';
	const CLEAN_SIZE = 200;

	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ), 12 );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ), 12 );
		add_action( 'init', array( __CLASS__, 'schedule_clean' ), 30 );
		add_action( self::HOOK_CLEAN, array( __CLASS__, 'clean_old' ) );
	}

	public static function register_exporter( $exporters ) {
		$exporters['nextial-order-archive'] = array(
			'exporter_friendly_name' => __( 'Archived WooCommerce orders', 'nextial-order-archive' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	public static function register_eraser( $erasers ) {
		$erasers['nextial-order-archive'] = array(
			'eraser_friendly_name' => __( 'Archived WooCommerce orders', 'nextial-order-archive' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Archived orders of one person: matched by billing e-mail, and by user
	 * ID when the e-mail belongs to an account.
	 *
	 * @param string $email_address E-mail from the request.
	 * @param int    $page          1-based page.
	 * @param int[]  $ids           Orders to leave out, or (with $only) the only orders to look at.
	 * @param bool   $only          Use $ids as the only orders to look at.
	 * @return int[] Order IDs.
	 */
	private static function order_ids( $email_address, $page, array $ids = array(), $only = false ) {
		global $wpdb;
		if ( $only && ! $ids ) {
			return array();
		}
		if ( Nextial_OA_Archiver::is_legacy() ) {
			$user = get_user_by( 'email', $email_address );
			return Nextial_OA_Archiver::legacy_archived_ids_for( $user instanceof WP_User ? (int) $user->ID : 0, (string) $email_address, self::PER_PAGE, ( max( 1, (int) $page ) - 1 ) * self::PER_PAGE, $ids, $only );
		}
		$o = Nextial_OA_Archiver::archive_table( $wpdb->prefix . 'wc_orders' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $o ) ) !== $o ) {
			return array();
		}
		$a      = Nextial_OA_Archiver::archive_table( $wpdb->prefix . 'wc_order_addresses' );
		$user   = get_user_by( 'email', $email_address );
		$offset = ( max( 1, (int) $page ) - 1 ) * self::PER_PAGE;
		$uid    = $user instanceof WP_User ? (int) $user->ID : 0;
		$in     = Nextial_OA_Archiver::in_sql( 'o.id', $ids, $only );
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT o.id FROM `{$o}` o WHERE o.type = 'shop_order' AND ( o.billing_email = %s OR ( %d > 0 AND o.customer_id = %d ) OR EXISTS ( SELECT 1 FROM `{$a}` a WHERE a.order_id = o.id AND a.email = %s ) ){$in} ORDER BY o.id ASC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$email_address,
					$uid,
					$uid,
					$email_address,
					self::PER_PAGE,
					$offset
				)
			)
		);
	}

	/** One archived order as rows for the export file. */
	private static function order_rows( $id ) {
		global $wpdb;
		$o     = Nextial_OA_Archiver::archive_table( $wpdb->prefix . 'wc_orders' );
		$a     = Nextial_OA_Archiver::archive_table( $wpdb->prefix . 'wc_order_addresses' );
		$i     = Nextial_OA_Archiver::archive_table( $wpdb->prefix . 'woocommerce_order_items' );
		if ( Nextial_OA_Archiver::is_legacy() ) {
			$legacy    = Nextial_OA_Archiver::legacy_archived_order( $id );
			$order     = $legacy ? $legacy['order'] : null;
			$addresses = $legacy ? array_values( $legacy['addresses'] ) : array();
		} else {
			$order     = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$o}` WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$addresses = $order ? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$a}` WHERE order_id = %d", $id ), ARRAY_A ) : array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( ! $order ) {
			return array();
		}
		$items     = $wpdb->get_col( $wpdb->prepare( "SELECT order_item_name FROM `{$i}` WHERE order_id = %d AND order_item_type = 'line_item'", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$data = array(
			array(
				'name'  => __( 'Order number', 'nextial-order-archive' ),
				'value' => '#' . $id,
			),
			array(
				'name'  => __( 'Order date', 'nextial-order-archive' ),
				'value' => $order['date_created_gmt'] ? get_date_from_gmt( $order['date_created_gmt'] ) : '',
			),
			array(
				'name'  => __( 'Order status', 'nextial-order-archive' ),
				'value' => preg_replace( '/^wc-/', '', (string) $order['status'] ),
			),
			array(
				'name'  => __( 'Order total', 'nextial-order-archive' ),
				'value' => $order['total_amount'] . ' ' . $order['currency'],
			),
			array(
				'name'  => __( 'Items', 'nextial-order-archive' ),
				'value' => implode( ', ', array_map( 'strval', $items ) ),
			),
		);
		$fields = array(
			'first_name' => __( 'First name', 'nextial-order-archive' ),
			'last_name'  => __( 'Last name', 'nextial-order-archive' ),
			'company'    => __( 'Company', 'nextial-order-archive' ),
			'address_1'  => __( 'Address line 1', 'nextial-order-archive' ),
			'address_2'  => __( 'Address line 2', 'nextial-order-archive' ),
			'city'       => __( 'City', 'nextial-order-archive' ),
			'state'      => __( 'State', 'nextial-order-archive' ),
			'postcode'   => __( 'Postcode', 'nextial-order-archive' ),
			'country'    => __( 'Country', 'nextial-order-archive' ),
			'email'      => __( 'E-mail', 'nextial-order-archive' ),
			'phone'      => __( 'Phone', 'nextial-order-archive' ),
		);
		foreach ( (array) $addresses as $address ) {
			$billing = 'billing' === $address['address_type'];
			foreach ( $fields as $key => $label ) {
				if ( '' === (string) $address[ $key ] || null === $address[ $key ] ) {
					continue;
				}
				$data[] = array(
					'name'  => ( $billing
						/* translators: %s: field name, for example "City" */
						? sprintf( __( 'Billing %s', 'nextial-order-archive' ), $label )
						/* translators: %s: field name, for example "City" */
						: sprintf( __( 'Shipping %s', 'nextial-order-archive' ), $label ) ),
					'value' => $address[ $key ],
				);
			}
		}
		if ( ! empty( $order['billing_email'] ) ) {
			$data[] = array(
				'name'  => __( 'Order e-mail', 'nextial-order-archive' ),
				'value' => $order['billing_email'],
			);
		}
		if ( ! empty( $order['customer_note'] ) ) {
			$data[] = array(
				'name'  => __( 'Customer note', 'nextial-order-archive' ),
				'value' => $order['customer_note'],
			);
		}
		return $data;
	}

	/**
	 * Exporter callback: archived orders of this person.
	 *
	 * @param string $email_address E-mail from the request.
	 * @param int    $page          1-based page.
	 */
	public static function export( $email_address, $page = 1 ) {
		$ids   = self::order_ids( $email_address, $page );
		$items = array();
		foreach ( $ids as $id ) {
			$data = self::order_rows( $id );
			if ( $data ) {
				$items[] = array(
					'group_id'    => 'nextial-order-archive',
					'group_label' => __( 'Archived orders', 'nextial-order-archive' ),
					'item_id'     => 'archived-order-' . $id,
					'data'        => $data,
				);
			}
		}
		return array(
			'data' => $items,
			'done' => count( $ids ) < self::PER_PAGE,
		);
	}

	/**
	 * Eraser callback: anonymise archived orders of this person, with the
	 * same rule and the same fields WooCommerce uses for live orders.
	 * If WooCommerce is set to keep order data (the default), nothing is
	 * changed and the orders are reported as retained.
	 *
	 * @param string $email_address E-mail from the request.
	 * @param int    $page          1-based page.
	 */
	public static function erase( $email_address, $page = 1 ) {
		$enabled = function_exists( 'wc_string_to_bool' )
			? wc_string_to_bool( get_option( 'woocommerce_erasure_request_removes_order_data', 'no' ) )
			: false;
		// When data really is removed, an anonymised order no longer matches
		// the request, so every call takes the first page of what is left.
		// Skipping pages would leave the last orders untouched.
		$keep = array();
		if ( $enabled ) {
			/**
			 * Archived orders an erasure request must not change, for example
			 * because of a dispute. They are reported as retained.
			 *
			 * @since 0.3.3
			 * @param int[]  $keep          Order IDs.
			 * @param string $email_address E-mail from the request.
			 */
			$keep = array_values( array_unique( array_filter( array_map( 'intval', (array) apply_filters( 'nextial_oa_privacy_keep_orders', array(), $email_address ) ) ) ) );
		}
		$ids      = self::order_ids( $email_address, $enabled ? 1 : $page, $keep );
		$response = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => count( $ids ) < self::PER_PAGE,
		);
		if ( empty( $ids ) ) {
			return self::report_kept( $response, $email_address, $keep );
		}
		if ( ! $enabled ) {
			$response['items_retained'] = true;
			$response['messages'][]     = sprintf(
				/* translators: %d: number of orders */
				_n( '%d archived order was kept, like live orders: turn on "Remove personal data from orders on request" in WooCommerce → Settings → Accounts & Privacy.', '%d archived orders were kept, like live orders: turn on "Remove personal data from orders on request" in WooCommerce → Settings → Accounts & Privacy.', count( $ids ), 'nextial-order-archive' ),
				count( $ids )
			);
			return $response;
		}
		foreach ( $ids as $id ) {
			if ( self::anonymise( $id ) ) {
				$response['items_removed'] = true;
			}
		}
		if ( ! $response['items_removed'] ) {
			// Nothing changed: stop, so a request can never loop for ever.
			$response['done'] = true;
		}
		$response['messages'][] = sprintf(
			/* translators: %d: number of orders */
			_n( 'Personal data was removed from %d archived order.', 'Personal data was removed from %d archived orders.', count( $ids ), 'nextial-order-archive' ),
			count( $ids )
		);
		Nextial_OA_Log::add( 'anonymise', count( $ids ), '' );
		return self::report_kept( $response, $email_address, $keep );
	}

	/** On the last page of a request, say which of this person's orders were kept. */
	private static function report_kept( array $response, $email_address, array $keep ) {
		if ( ! $response['done'] ) {
			return $response;
		}
		$kept = array();
		for ( $page = 1; $page <= 100; $page++ ) {
			$ids  = self::order_ids( $email_address, $page, $keep, true );
			$kept = array_merge( $kept, $ids );
			if ( count( $ids ) < self::PER_PAGE ) {
				break;
			}
		}
		if ( $kept ) {
			$response['items_retained'] = true;
			$response['messages'][]     = sprintf(
				/* translators: %s: order numbers, for example "#12, #15" */
				__( 'Archived orders on legal hold, not changed: %s.', 'nextial-order-archive' ),
				'#' . implode( ', #', $kept )
			);
		}
		return $response;
	}

	/**
	 * Replace the personal data of one archived order (and its refunds) with
	 * anonymised values. Totals, items, dates and country stay, so reports
	 * and accounting still add up.
	 *
	 * @param int $order_id Archived order ID.
	 * @return bool True when something changed.
	 */
	public static function anonymise( $order_id ) {
		global $wpdb;
		$order_id = (int) $order_id;
		if ( Nextial_OA_Archiver::is_legacy() ) {
			$changed = self::anonymise_legacy( $order_id );
			if ( null === $changed ) {
				return false;
			}
			/** This action is documented below. */
			do_action( 'nextial_oa_anonymised', $order_id );
			return $changed;
		}
		$o        = Nextial_OA_Archiver::archive_table( $wpdb->prefix . 'wc_orders' );
		$a        = Nextial_OA_Archiver::archive_table( $wpdb->prefix . 'wc_order_addresses' );
		$ids      = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM `{$o}` WHERE id = %d OR parent_order_id = %d", $order_id, $order_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( empty( $ids ) ) {
			return false;
		}
		$changed = self::clear_rest( $ids, $order_id );
		foreach ( $ids as $id ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT billing_email, ip_address, user_agent, transaction_id, customer_id FROM `{$o}` WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $row ) {
				continue;
			}
			$update = array(
				'billing_email'  => self::anon( 'email', $row['billing_email'] ),
				'ip_address'     => self::anon( 'ip', $row['ip_address'] ),
				'user_agent'     => self::anon( 'text', $row['user_agent'] ),
				'transaction_id' => self::anon( 'numeric_id', $row['transaction_id'] ),
				'customer_id'    => 0,
				'customer_note'  => '',
			);
			$changed = (bool) $wpdb->update( $o, $update, array( 'id' => $id ) ) || $changed;

			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$a}` WHERE order_id = %d", $id ), ARRAY_A ) as $address ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$changed = (bool) $wpdb->update(
					$a,
					array(
						'first_name' => self::anon( 'text', $address['first_name'] ),
						'last_name'  => self::anon( 'text', $address['last_name'] ),
						'company'    => self::anon( 'text', $address['company'] ),
						'address_1'  => self::anon( 'text', $address['address_1'] ),
						'address_2'  => self::anon( 'text', $address['address_2'] ),
						'city'       => self::anon( 'text', $address['city'] ),
						'state'      => self::anon( 'address_state', $address['state'] ),
						'postcode'   => self::anon( 'text', $address['postcode'] ),
						'email'      => self::anon( 'email', $address['email'] ),
						'phone'      => self::anon( 'phone', $address['phone'] ),
					),
					array( 'id' => $address['id'] )
				) || $changed;
			}
			Nextial_OA_Archiver::flush_cache( $id );
		}
		/**
		 * Fires after an archived order was anonymised for a privacy request.
		 *
		 * @param int $order_id Archived order ID.
		 */
		do_action( 'nextial_oa_anonymised', $order_id );
		return $changed;
	}

	/**
	 * Classic archive: the same fields as anonymise(), in nxoa_postmeta
	 * (and the customer note in post_excerpt). Null if the order is not there.
	 *
	 * @param int $order_id Archived order ID.
	 * @return bool|null
	 */
	private static function anonymise_legacy( $order_id ) {
		global $wpdb;
		$p   = Nextial_OA_Archiver::archive_table( $wpdb->posts );
		$pm  = Nextial_OA_Archiver::archive_table( $wpdb->postmeta );
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM `{$p}` WHERE ( ID = %d AND post_type = 'shop_order' ) OR ( post_parent = %d AND post_type = 'shop_order_refund' )", $order_id, $order_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( empty( $ids ) ) {
			return null;
		}
		$types = array(
			'_billing_email'        => 'email',
			'_customer_ip_address'  => 'ip',
			'_customer_user_agent'  => 'text',
			'_transaction_id'       => 'numeric_id',
		);
		foreach ( array( 'billing', 'shipping' ) as $at ) {
			foreach ( Nextial_OA_Archiver::ADDRESS_FIELDS as $f ) {
				if ( 'country' === $f ) {
					continue; // Kept, like WooCommerce.
				}
				$types[ "_{$at}_{$f}" ] = 'email' === $f ? 'email' : ( 'phone' === $f ? 'phone' : ( 'state' === $f ? 'address_state' : 'text' ) );
			}
		}
		$changed = self::clear_rest( $ids, $order_id );
		foreach ( $ids as $id ) {
			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_key, meta_value FROM `{$pm}` WHERE post_id = %d", $id ), ARRAY_A ) as $m ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( '_customer_user' === $m['meta_key'] ) {
					$new = '0';
				} elseif ( isset( $types[ $m['meta_key'] ] ) ) {
					$new = self::anon( $types[ $m['meta_key'] ], $m['meta_value'] );
				} else {
					continue;
				}
				if ( (string) $new !== (string) $m['meta_value'] ) {
					$changed = (bool) $wpdb->update( $pm, array( 'meta_value' => $new ), array( 'meta_id' => (int) $m['meta_id'] ) ) || $changed; // phpcs:ignore WordPress.DB.SlowDBQuery
				}
			}
			$changed = (bool) $wpdb->update( $p, array( 'post_excerpt' => '' ), array( 'ID' => $id ) ) || $changed;
			Nextial_OA_Archiver::flush_cache( $id );
		}
		return $changed;
	}

	/**
	 * The other places where an order keeps personal data, treated as
	 * WooCommerce treats them on a live order: the address index (name,
	 * address and e-mail in one line, used by the order search), the payer
	 * details saved by payment plugins, the coupon usage list, the notes.
	 *
	 * @param int[] $ids      The order and its refunds.
	 * @param int   $order_id The order.
	 * @param bool  $live     Work on the live tables (orders already restored).
	 * @return bool True when something changed.
	 */
	private static function clear_rest( array $ids, $order_id, $live = false ) {
		global $wpdb;
		$t = array();
		foreach ( Nextial_OA_Archiver::tables() as $k => $def ) {
			$t[ $k ] = $live ? $def['table'] : Nextial_OA_Archiver::archive_table( $def['table'] );
		}
		$key  = Nextial_OA_Archiver::cols()['meta_key'];
		$pk   = Nextial_OA_Archiver::is_legacy() ? 'meta_id' : 'id';
		$in   = implode( ',', array_map( 'intval', $ids ) );
		$meta = array(
			'_billing_address_index'   => '',
			'_shipping_address_index'  => '',
			'_coupon_usage_identities' => '',
		);
		/** This filter is documented in WooCommerce (class-wc-privacy-erasers.php). */
		$payer = apply_filters( // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			'woocommerce_privacy_remove_order_personal_data_meta',
			array(
				'Payer first name'     => 'text',
				'Payer last name'      => 'text',
				'Payer PayPal address' => 'email',
				'Transaction ID'       => 'numeric_id',
			)
		);
		$meta += array_filter( is_array( $payer ) ? $payer : array() );
		$keys  = "'" . implode( "','", array_map( 'esc_sql', array_map( 'strval', array_keys( $meta ) ) ) ) . "'";
		$done  = false;
		foreach ( $wpdb->get_results( "SELECT {$pk} AS mid, meta_key, meta_value FROM `{$t['meta']}` WHERE {$key} IN ({$in}) AND meta_key IN ({$keys}) AND meta_value <> ''", ARRAY_A ) as $m ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$new = $meta[ $m['meta_key'] ] ? self::anon( $meta[ $m['meta_key'] ], $m['meta_value'] ) : '';
			if ( (string) $new !== (string) $m['meta_value'] ) {
				$done = (bool) $wpdb->update( $t['meta'], array( 'meta_value' => $new ), array( $pk => (int) $m['mid'] ) ) || $done; // phpcs:ignore WordPress.DB.SlowDBQuery
			}
		}
		$wpdb->query( "DELETE m FROM `{$t['notemeta']}` m INNER JOIN `{$t['notes']}` n ON n.comment_ID = m.comment_id WHERE n.comment_post_ID IN ({$in}) AND n.comment_type = 'order_note'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$done = (bool) $wpdb->query( "DELETE FROM `{$t['notes']}` WHERE comment_post_ID IN ({$in}) AND comment_type = 'order_note'" ) || $done; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// The mark WooCommerce leaves on an anonymised order.
		if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM `{$t['meta']}` WHERE {$key} = %d AND meta_key = '_anonymized' LIMIT 1", $order_id ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$mark = array( $key => (int) $order_id, 'meta_key' => '_anonymized', 'meta_value' => 'yes' ); // phpcs:ignore WordPress.DB.SlowDBQuery
			$wpdb->insert( Nextial_OA_Archiver::tables()['meta']['table'], $mark );
			$mid = (int) $wpdb->insert_id;
			if ( ! $live && $mid ) {
				// A row ID taken from the live table: an ID made up by the archive
				// table would sooner or later clash with the row of a live order.
				$wpdb->delete( Nextial_OA_Archiver::tables()['meta']['table'], array( $pk => $mid ) );
				$wpdb->insert( $t['meta'], array( $pk => $mid ) + $mark );
			}
		}
		foreach ( $ids as $id ) {
			Nextial_OA_Archiver::flush_cache( $id );
		}
		return $done;
	}

	/** Queue the clean-up, once, after the update to 0.3.3. */
	public static function schedule_clean() {
		if ( '1' === (string) get_option( self::OPT_CLEAN, '' ) || ! function_exists( 'as_next_scheduled_action' ) ) {
			return;
		}
		if ( ! as_next_scheduled_action( self::HOOK_CLEAN, array(), Nextial_OA_Runner::GROUP ) ) {
			as_enqueue_async_action( self::HOOK_CLEAN, array(), Nextial_OA_Runner::GROUP );
		}
	}

	/**
	 * Orders anonymised by 0.3.2 or older still had the address index and the
	 * notes: finish the job, in the archive and on orders restored since.
	 */
	public static function clean_old() {
		$left = 0;
		foreach ( array( false, true ) as $live ) {
			$ids = self::half_anonymised( $live );
			foreach ( $ids as $id ) {
				self::clear_rest( self::with_refunds( $id, $live ), $id, $live );
			}
			$left = max( $left, count( $ids ) );
		}
		if ( $left < self::CLEAN_SIZE ) {
			update_option( self::OPT_CLEAN, '1', true );
		} elseif ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK_CLEAN, array(), Nextial_OA_Runner::GROUP );
		}
	}

	/** Orders with anonymised addresses but without WooCommerce's mark. */
	private static function half_anonymised( $live ) {
		global $wpdb;
		$c      = Nextial_OA_Archiver::cols();
		$legacy = Nextial_OA_Archiver::is_legacy();
		$t      = array();
		foreach ( Nextial_OA_Archiver::tables() as $k => $def ) {
			$t[ $k ] = $live ? $def['table'] : Nextial_OA_Archiver::archive_table( $def['table'] );
		}
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t['orders'] ) ) !== $t['orders'] ) {
			return array();
		}
		$anon = "'" . implode( "','", array_map( 'esc_sql', array_unique( array( 'deleted@site.invalid', '[deleted]', self::anon( 'email', 'x@example.com' ), self::anon( 'text', 'x' ) ) ) ) ) . "'";
		$who  = $legacy
			? "EXISTS ( SELECT 1 FROM `{$t['meta']}` a WHERE a.post_id = o.ID AND a.meta_key IN ('_billing_email','_billing_first_name','_billing_last_name','_billing_address_1') AND a.meta_value IN ({$anon}) )"
			: "( o.billing_email IN ({$anon}) OR EXISTS ( SELECT 1 FROM `{$t['addresses']}` a WHERE a.order_id = o.id AND ( a.first_name IN ({$anon}) OR a.last_name IN ({$anon}) OR a.address_1 IN ({$anon}) ) ) )";
		if ( $live ) {
			$who .= " AND EXISTS ( SELECT 1 FROM `{$t['meta']}` r WHERE r.{$c['meta_key']} = o.{$c['id']} AND r.meta_key = '_nextial_oa_restored' )";
		}
		return array_map( 'intval', $wpdb->get_col( "SELECT o.{$c['id']} FROM `{$t['orders']}` o WHERE o.{$c['type']} = 'shop_order' AND {$who} AND NOT EXISTS ( SELECT 1 FROM `{$t['meta']}` m WHERE m.{$c['meta_key']} = o.{$c['id']} AND m.meta_key = '_anonymized' ) ORDER BY o.{$c['id']} ASC LIMIT " . (int) self::CLEAN_SIZE ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** An order and its refunds. */
	private static function with_refunds( $order_id, $live ) {
		global $wpdb;
		$c = Nextial_OA_Archiver::cols();
		$o = Nextial_OA_Archiver::tables()['orders']['table'];
		$o = $live ? $o : Nextial_OA_Archiver::archive_table( $o );
		return array_merge( array( (int) $order_id ), array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT {$c['id']} FROM `{$o}` WHERE {$c['parent']} = %d AND {$c['type']} = 'shop_order_refund'", $order_id ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** Anonymised value for one field; empty values stay empty. */
	private static function anon( $type, $value ) {
		if ( '' === (string) $value || null === $value ) {
			return '';
		}
		return function_exists( 'wp_privacy_anonymize_data' ) ? wp_privacy_anonymize_data( $type, $value ) : '';
	}
}
