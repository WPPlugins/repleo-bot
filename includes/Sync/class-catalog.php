<?php
/**
 * Product catalogue sync to the Repleo knowledge base.
 *
 * Ported from the standalone "Repleo WooCommerce Smart Sync" plugin (2.0.2,
 * Iran build) line for line: the same CSV row, the same fingerprints, the
 * same delta/full protocol (protocol version 2.0.0), the same option, post
 * meta and cron hook names. Keeping every name identical is what lets a shop
 * switch from that plugin to this one without a full re-sync — the stored
 * hashes, the list of products already on the server and the scheduled
 * events all carry straight over.
 *
 * Only the wrapping changed: functions became static methods and the
 * constants became class constants, so this file can never collide with the
 * old plugin if both happen to be installed (Repleo_Bot_Sync_Module keeps this one
 * idle while the old one is active).
 *
 * @package RepleoBot
 */

defined( 'ABSPATH' ) || exit;

class Repleo_Bot_Sync_Catalog {

	/**
	 * Sync protocol version sent to the server: the same value the old
	 * international plugin (2.1.0) sends. The Iran build sends 2.0.0, as its
	 * old plugin did.
	 */
	const PROTOCOL_VERSION = '2.1.0';

	/** Hash of the CSV row + images. */
	const META_HASH = '_repleo_sync_hash';

	/** Quick fingerprint (from the database, without building the row). */
	const META_FP = '_repleo_sync_fp';

	/** Most products sent. */
	const MAX_PRODUCTS = 1000;

	/** Products per delta request. */
	const CHUNK_SIZE = 150;

	/** Knowledge-base CSV header. */
	const CSV_HEADER = 'Product ID, Product Name, Price, Attributes, Stock Status, Description, Link';

	/** Server paths. */
	const PATH_SYNC   = '/repleo-woo-sync-v4/woo_sync_v4.php';
	const PATH_ORDERS = '/repleo/woo_sync_orders.php';

	/* ---------------------------------------------------------------------
	 * Cron hooks (names kept from the old plugin)
	 * ------------------------------------------------------------------ */

	const HOOK_AUTO    = 'repleo_auto_sync_event';
	const HOOK_INSTANT = 'repleo_instant_sync_event';
	const HOOK_FULL    = 'repleo_full_sync_event';

	/**
	 * Register every hook of the sync.
	 */
	public static function register() {
		add_action( self::HOOK_AUTO, array( __CLASS__, 'cron_delta_sync' ) );
		add_action( self::HOOK_FULL, array( __CLASS__, 'cron_full_sync' ) );
		add_action( self::HOOK_INSTANT, array( __CLASS__, 'run_instant_sync' ) );

		add_action( 'woocommerce_update_product', array( __CLASS__, 'mark_dirty' ), 10, 1 );
		add_action( 'woocommerce_new_product', array( __CLASS__, 'mark_dirty' ), 10, 1 );
		add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'mark_dirty' ), 10, 1 );
		add_action( 'woocommerce_new_product_variation', array( __CLASS__, 'mark_dirty' ), 10, 1 );
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'mark_dirty_from_object' ), 10, 1 );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'mark_dirty_from_object' ), 10, 1 );
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'mark_dirty' ), 10, 1 );
		add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'mark_dirty' ), 10, 1 );
		add_action( 'untrashed_post', array( __CLASS__, 'mark_dirty' ), 10, 1 );

		add_action( 'trashed_post', array( __CLASS__, 'mark_removed' ), 10, 1 );
		add_action( 'before_delete_post', array( __CLASS__, 'mark_removed' ), 10, 1 );

		add_action( 'transition_post_status', array( __CLASS__, 'handle_status_transition' ), 10, 3 );
	}

	/**
	 * Server endpoint for the catalogue (repleo.app), with the old plugin's timeout.
	 *
	 * @return array<int,array{url:string,timeout:int}>
	 */
	public static function sync_endpoints() {
		$endpoints = array();

		$endpoints[] = array(
			'url'     => Repleo_Bot_Support_Route::HOST_MAIN . self::PATH_SYNC,
			'timeout' => 50,
		);

		/**
		 * Filter the catalogue sync endpoints (developer use only).
		 *
		 * @param array $endpoints List of url/timeout pairs, tried in order.
		 */
		return apply_filters( 'repleo_bot_sync_endpoints', $endpoints );
	}

	/* ---------------------------------------------------------------------
	 * 2. One product as a CSV row (same structure as before) + its images
	 * ------------------------------------------------------------------ */

	/**
	 * Build the row and image list of one product.
	 *
	 * @param int $pid Product id.
	 * @return array|null
	 */
	public static function build_product_row( $pid ) {
		$pid     = (int) $pid;
		$product = wc_get_product( $pid );
		if ( ! $product ) {
			return null;
		}

		$images = array();

		// 1. Main image.
		$image_id = $product->get_image_id();
		if ( $image_id ) {
			$main_url = wp_get_attachment_url( $image_id );
			if ( $main_url ) {
				$images[] = array( 'product_id' => $pid, 'variation_name' => '', 'image_url' => $main_url );
			}
		}

		// 2. Gallery.
		$gallery_ids = $product->get_gallery_image_ids();
		if ( ! empty( $gallery_ids ) ) {
			foreach ( $gallery_ids as $g_id ) {
				$g_url = wp_get_attachment_url( $g_id );
				if ( $g_url ) {
					$images[] = array( 'product_id' => $pid, 'variation_name' => '', 'image_url' => $g_url );
				}
			}
		}

		$name = str_replace( ',', '،', $product->get_name() );

		if ( $product->is_type( 'variable' ) ) {
			$min_price  = $product->get_variation_price( 'min', true );
			$max_price  = $product->get_variation_price( 'max', true );
			$price_text = ( $min_price != $max_price ) // phpcs:ignore Universal.Operators.StrictComparisons -- same comparison as the original plugin.
				? number_format( (float) $min_price ) . ' تا ' . number_format( (float) $max_price )
				: ( $min_price ? number_format( (float) $min_price ) : '0' );
		} else {
			$price      = $product->get_price();
			$price_text = $price ? number_format( (float) $price ) : '0';
		}

		$attributes_str = '-';
		$attributes     = $product->get_attributes();
		$attr_list      = array();
		foreach ( $attributes as $attribute ) {
			if ( $attribute->is_taxonomy() ) {
				$terms = wc_get_product_terms( $product->get_id(), $attribute->get_name(), array( 'fields' => 'names' ) );
				if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
					$attr_list[] = wc_attribute_label( $attribute->get_name() ) . ': ' . implode( '، ', $terms );
				}
			} else {
				$attr_list[] = $attribute->get_name() . ': ' . implode( '، ', $attribute->get_options() );
			}
		}
		if ( ! empty( $attr_list ) ) {
			$attributes_str = str_replace( ',', '،', implode( ' | ', $attr_list ) );
		}

		// 3. Variation images (colours).
		if ( $product->is_type( 'variable' ) ) {
			$available_variations = $product->get_available_variations();
			foreach ( $available_variations as $var ) {
				$v_image_id = isset( $var['image_id'] ) ? $var['image_id'] : 0;

				$v_attrs = array();
				if ( ! empty( $var['attributes'] ) && is_array( $var['attributes'] ) ) {
					foreach ( $var['attributes'] as $attr_val ) {
						if ( ! empty( $attr_val ) ) {
							$v_attrs[] = urldecode( $attr_val );
						}
					}
				}
				$attr_name = implode( ' ', $v_attrs );

				if ( $v_image_id && $v_image_id != $image_id ) { // phpcs:ignore Universal.Operators.StrictComparisons -- same comparison as the original plugin.
					$v_url = wp_get_attachment_url( $v_image_id );
					if ( $v_url ) {
						$images[] = array( 'product_id' => $pid, 'variation_name' => $attr_name, 'image_url' => $v_url );
					}
				}
			}
		}

		$stock_status = $product->is_in_stock() ? 'In Stock' : 'Out of Stock';
		$link         = $product->get_permalink();
		$desc         = wp_trim_words( str_replace( array( "\r", "\n", "\t", ',' ), ' ', wp_strip_all_tags( $product->get_short_description() ?: $product->get_description() ) ), 40, '...' );

		$line = "{$pid}, {$name}, {$price_text}, {$attributes_str}, {$stock_status}, {$desc}, {$link}";
		// Keep the row on one line.
		$line = str_replace( array( "\r", "\n" ), ' ', $line );

		return array( 'id' => $pid, 'row' => $line, 'images' => $images );
	}

	/* ---------------------------------------------------------------------
	 * 3. Quick fingerprints (change detection in a few queries)
	 * ------------------------------------------------------------------ */

	/**
	 * Fingerprint every product in the list.
	 *
	 * @param int[] $ids Product ids.
	 * @return array<int,string>
	 */
	public static function get_fingerprints( $ids ) {
		global $wpdb;
		$fps = array();
		$ids = array_values( array_unique( array_map( 'intval', (array) $ids ) ) );
		if ( empty( $ids ) ) {
			return $fps;
		}


		// So GROUP_CONCAT is not cut short on large catalogues.
		$suppress = $wpdb->suppress_errors( true );
		$wpdb->query( 'SET SESSION group_concat_max_len = 4000000' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->suppress_errors( $suppress );

		// 1) Parents: modification date.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- live fingerprint of the products being synced; caching it would defeat its purpose.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_modified_gmt AS m
				 FROM {$wpdb->posts} p
				 WHERE p.ID IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ")",
				$ids
			)
		);
		if ( $rows ) {
			foreach ( $rows as $r ) {
				$fps[ (int) $r->ID ] = 'P:' . $r->m;
			}
		}

		// 2) Important parent meta (price/stock/image) in a fully fixed order.
		//    Variable products have several _price rows, hence no plain JOIN.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- live fingerprint of the products being synced; caching it would defeat its purpose.
		$meta_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, meta_key, COALESCE(meta_value,'') AS meta_value
				 FROM {$wpdb->postmeta}
				 WHERE post_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ")
				   AND meta_key IN ('_price','_stock','_stock_status','_thumbnail_id','_product_image_gallery','_sku')
				 ORDER BY post_id ASC, meta_key ASC, meta_id ASC",
				$ids
			)
		);
		if ( $meta_rows ) {
			foreach ( $meta_rows as $m ) {
				$mid = (int) $m->post_id;
				if ( isset( $fps[ $mid ] ) ) {
					$fps[ $mid ] .= '|' . $m->meta_key . '=' . $m->meta_value;
				}
			}
		}

		// 3) Variations: modification date of every variation (one query).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- live fingerprint of the products being synced; caching it would defeat its purpose.
		$vrows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.post_parent AS pid,
				        MD5(GROUP_CONCAT(CONCAT_WS(':', c.ID, c.post_modified_gmt, c.post_status) ORDER BY c.ID SEPARATOR '~')) AS fp
				 FROM {$wpdb->posts} c
				 WHERE c.post_type = 'product_variation' AND c.post_parent IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ")
				 GROUP BY c.post_parent",
				$ids
			)
		);
		if ( $vrows ) {
			foreach ( $vrows as $r ) {
				$vid = (int) $r->pid;
				if ( isset( $fps[ $vid ] ) ) {
					$fps[ $vid ] .= '|V' . $r->fp;
				}
			}
		}

		// 4) Variation meta (price/stock/image) — one query.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- live fingerprint of the products being synced; caching it would defeat its purpose.
		$vmeta = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.post_parent AS pid,
				        MD5(GROUP_CONCAT(CONCAT_WS(':', m.post_id, m.meta_key, COALESCE(m.meta_value,'')) ORDER BY m.post_id, m.meta_key, m.meta_id SEPARATOR '~')) AS fp
				 FROM {$wpdb->posts} c
				 INNER JOIN {$wpdb->postmeta} m ON m.post_id = c.ID
				 WHERE c.post_type = 'product_variation'
				   AND c.post_parent IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ")
				   AND m.meta_key IN ('_price','_stock','_stock_status','_thumbnail_id')
				 GROUP BY c.post_parent",
				$ids
			)
		);
		if ( $vmeta ) {
			foreach ( $vmeta as $r ) {
				$vid = (int) $r->pid;
				if ( isset( $fps[ $vid ] ) ) {
					$fps[ $vid ] .= '|M' . $r->fp;
				}
			}
		}

		foreach ( $fps as $k => $v ) {
			$fps[ $k ] = md5( $v );
		}
		return $fps;
	}

	/* ---------------------------------------------------------------------
	 * 4. Send one payload
	 * ------------------------------------------------------------------ */

	/**
	 * Post a payload, trying each endpoint in turn (any failure moves on —
	 * a catalogue upsert is safe to repeat).
	 *
	 * @param array $payload Payload.
	 * @return array|false Decoded answer on success.
	 */
	public static function push_payload( $payload ) {
		$body = wp_json_encode( $payload );

		foreach ( self::sync_endpoints() as $endpoint ) {
			$response = wp_remote_post(
				$endpoint['url'],
				array(
					'method'   => 'POST',
					'timeout'  => $endpoint['timeout'],
					'blocking' => true,
					'headers'  => array( 'Content-Type' => 'application/json; charset=utf-8' ),
					'body'     => $body,
				)
			);

			if ( ! is_wp_error( $response ) ) {
				$data = json_decode( wp_remote_retrieve_body( $response ), true );
				if ( isset( $data['success'] ) && true == $data['success'] ) { // phpcs:ignore Universal.Operators.StrictComparisons -- same comparison as the original plugin.
					if ( ! empty( $data['widget_token'] ) ) {
						update_option( 'repleo_widget_token', sanitize_text_field( $data['widget_token'] ) );
					}
					return $data;
				}
			}
		}
		return false;
	}

	/* ---------------------------------------------------------------------
	 * 5. The sync itself (delta / full)
	 * ------------------------------------------------------------------ */

	/**
	 * Sync products.
	 *
	 * @param string     $mode     'delta' (default) or 'full'.
	 * @param int[]|null $only_ids Product ids for an instant push.
	 * @return bool|string true, false, or 'nochange'.
	 */
	public static function sync( $mode = 'delta', $only_ids = null ) {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return false;
		}

		// Nothing leaves the site until the owner switches the product sync on.
		if ( ! Repleo_Bot_Sync_Module::catalog_enabled() ) {
			return false;
		}

		$api_token = get_option( 'repleo_api_token', '' );
		if ( empty( $api_token ) ) {
			return false;
		}

		if ( get_transient( 'repleo_sync_lock' ) ) {
			return false;
		}
		set_transient( 'repleo_sync_lock', 1, 5 * MINUTE_IN_SECONDS );

		$mode = ( 'full' === $mode ) ? 'full' : 'delta';

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- ids of the products to sync, read fresh on every run.
		$all_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' ORDER BY ID DESC LIMIT %d",
				(int) self::MAX_PRODUCTS
			)
		);
		$all_ids = array_map( 'intval', (array) $all_ids );

		if ( empty( $all_ids ) ) {
			delete_transient( 'repleo_sync_lock' );
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$total_published = (int) $wpdb->get_var( "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish'" );
		$prev_ids        = array_map( 'intval', (array) get_option( 'repleo_synced_ids', array() ) );

		// --- Deleted / unpublished products ---
		$deleted = array();
		if ( $total_published <= self::MAX_PRODUCTS ) {
			$deleted = array_values( array_diff( $prev_ids, $all_ids ) );
		}
		$removed_queue = array_map( 'intval', (array) get_option( 'repleo_removed_queue', array() ) );
		$deleted       = array_values( array_unique( array_merge( $deleted, $removed_queue ) ) );
		$deleted       = array_values( array_diff( $deleted, $all_ids ) ); // Never delete a published product.

		// --- Which products to look at ---
		$target = $all_ids;
		if ( 'delta' === $mode && is_array( $only_ids ) && ! empty( $only_ids ) ) {
			$target = array_values( array_intersect( $all_ids, array_map( 'intval', $only_ids ) ) );
		}

		$fps     = self::get_fingerprints( $target );
		$changed = array();

		foreach ( $target as $pid ) {
			$fp = isset( $fps[ $pid ] ) ? $fps[ $pid ] : '';

			if ( 'delta' === $mode ) {
				$stored_fp   = get_post_meta( $pid, self::META_FP, true );
				$stored_hash = get_post_meta( $pid, self::META_HASH, true );
				// Same fingerprint and already on the server: skip without loading the product.
				if ( '' !== $fp && $stored_fp === $fp && '' !== $stored_hash && in_array( $pid, $prev_ids, true ) ) {
					continue;
				}
			}

			$row = self::build_product_row( $pid );
			if ( ! $row ) {
				continue;
			}

			$hash = md5( $row['row'] . '#' . wp_json_encode( $row['images'] ) );

			if ( 'delta' === $mode ) {
				$stored_hash = get_post_meta( $pid, self::META_HASH, true );
				// Content did not really change: refresh the fingerprint only.
				if ( $stored_hash === $hash && in_array( $pid, $prev_ids, true ) ) {
					if ( '' !== $fp ) {
						update_post_meta( $pid, self::META_FP, $fp );
					}
					continue;
				}
			}

			$row['hash'] = $hash;
			$row['fp']   = $fp;
			$changed[]   = $row;
		}

		// --- Nothing to send ---
		if ( empty( $changed ) && empty( $deleted ) && 'delta' === $mode ) {
			update_option( 'repleo_last_check_time', current_time( 'mysql' ) );
			self::set_stats(
				array(
					'time'    => current_time( 'mysql' ),
					'mode'    => 'delta',
					'sent'    => 0,
					'deleted' => 0,
					'status'  => 'nochange',
				)
			);
			delete_transient( 'repleo_sync_lock' );
			return 'nochange';
		}

		// --- Build the payloads and send ---
		$ok            = true;
		$need_full     = false;
		$sent_products = 0;
		$sent_images   = 0;

		if ( 'full' === $mode ) {
			// Full: one request, carrying the old structure too (older servers).
			$csv    = self::CSV_HEADER . "\n";
			$rows   = array();
			$images = array();
			foreach ( $changed as $row ) {
				$csv    .= $row['row'] . "\n";
				$rows[]  = array( 'id' => $row['id'], 'row' => $row['row'] );
				$images  = array_merge( $images, $row['images'] );
			}

			$data = self::push_payload(
				array(
					'token'          => $api_token,
					'sync_mode'      => 'full',
					'plugin_version' => self::PROTOCOL_VERSION,
					'header'         => self::CSV_HEADER,
					'products'       => $rows,
					'products_data'  => $csv,
					'images_data'    => $images,
					'deleted_ids'    => $deleted,
					'expected_count' => count( $rows ),
				)
			);

			if ( false === $data ) {
				$ok = false;
			} else {
				$sent_products = count( $rows );
				$sent_images   = count( $images );
				foreach ( $changed as $row ) {
					update_post_meta( $row['id'], self::META_HASH, $row['hash'] );
					if ( '' !== $row['fp'] ) {
						update_post_meta( $row['id'], self::META_FP, $row['fp'] );
					}
				}
			}
		} else {
			$chunks     = array_chunk( $changed, self::CHUNK_SIZE );
			$chunk_last = count( $chunks ) - 1;

			if ( empty( $chunks ) ) {
				// Only deletions.
				$chunks     = array( array() );
				$chunk_last = 0;
			}

			foreach ( $chunks as $index => $chunk ) {
				$rows   = array();
				$images = array();
				foreach ( $chunk as $row ) {
					$rows[] = array( 'id' => $row['id'], 'row' => $row['row'] );
					$images = array_merge( $images, $row['images'] );
				}

				$payload = array(
					'token'          => $api_token,
					'sync_mode'      => 'delta',
					'plugin_version' => self::PROTOCOL_VERSION,
					'header'         => self::CSV_HEADER,
					'products'       => $rows,
					'images_data'    => $images,
					'deleted_ids'    => ( 0 === $index ) ? $deleted : array(),
				);

				// Count check only in the last payload, and only when the whole catalogue is known.
				if ( $index === $chunk_last && $total_published <= self::MAX_PRODUCTS && ! is_array( $only_ids ) ) {
					$payload['expected_count'] = count( $all_ids );
				}

				$data = self::push_payload( $payload );

				if ( false === $data ) {
					$ok = false;
					break;
				}

				if ( ! empty( $data['need_full_sync'] ) ) {
					$need_full = true;
				}

				$sent_products += count( $rows );
				$sent_images   += count( $images );

				foreach ( $chunk as $row ) {
					update_post_meta( $row['id'], self::META_HASH, $row['hash'] );
					if ( '' !== $row['fp'] ) {
						update_post_meta( $row['id'], self::META_FP, $row['fp'] );
					}
				}
			}
		}

		if ( $ok ) {
			update_option( 'repleo_last_sync_time', current_time( 'mysql' ) );
			update_option( 'repleo_last_check_time', current_time( 'mysql' ) );
			update_option( 'repleo_synced_ids', $all_ids, false );
			update_option( 'repleo_removed_queue', array(), false );

			foreach ( $deleted as $del_id ) {
				delete_post_meta( $del_id, self::META_HASH );
				delete_post_meta( $del_id, self::META_FP );
			}

			self::set_stats(
				array(
					'time'    => current_time( 'mysql' ),
					'mode'    => $mode,
					'sent'    => $sent_products,
					'images'  => $sent_images,
					'deleted' => count( $deleted ),
					'status'  => 'ok',
				)
			);

			// The server says the data drifted: one full sync.
			if ( $need_full && 'full' !== $mode && ! get_transient( 'repleo_full_retry' ) ) {
				set_transient( 'repleo_full_retry', 1, HOUR_IN_SECONDS );
				wp_schedule_single_event( time() + 60, self::HOOK_FULL );
			}
		} else {
			self::set_stats(
				array(
					'time'    => current_time( 'mysql' ),
					'mode'    => $mode,
					'sent'    => $sent_products,
					'deleted' => 0,
					'status'  => 'error',
				)
			);
		}

		delete_transient( 'repleo_sync_lock' );
		return $ok;
	}

	/**
	 * Store the last-run report.
	 *
	 * @param array $stats Report.
	 */
	public static function set_stats( $stats ) {
		update_option( 'repleo_last_stats', $stats, false );
	}

	/**
	 * Scheduled delta sync.
	 */
	public static function cron_delta_sync() {
		self::sync( 'delta' );
	}

	/**
	 * Scheduled full sync.
	 */
	public static function cron_full_sync() {
		self::sync( 'full' );
	}

	/* ---------------------------------------------------------------------
	 * 6. Instant push of product changes (queue + delayed run)
	 * ------------------------------------------------------------------ */

	/**
	 * Queue a product for the next instant push.
	 *
	 * @param int $product_id Product or variation id.
	 */
	public static function mark_dirty( $product_id ) {
		$product_id = (int) $product_id;
		if ( $product_id <= 0 ) {
			return;
		}
		if ( 'yes' !== get_option( 'repleo_enable_instant_sync', 'yes' ) || ! Repleo_Bot_Sync_Module::catalog_enabled() ) {
			return;
		}
		if ( '' === get_option( 'repleo_api_token', '' ) ) {
			return;
		}
		if ( wp_is_post_revision( $product_id ) || wp_is_post_autosave( $product_id ) ) {
			return;
		}

		$post_type = get_post_type( $product_id );
		if ( 'product_variation' === $post_type ) {
			$parent = wp_get_post_parent_id( $product_id );
			if ( $parent ) {
				$product_id = (int) $parent;
			} else {
				return;
			}
		} elseif ( 'product' !== $post_type ) {
			return;
		}

		$queue = array_map( 'intval', (array) get_option( 'repleo_dirty_queue', array() ) );
		if ( ! in_array( $product_id, $queue, true ) ) {
			$queue[] = $product_id;
			// Safe ceiling so a bulk import cannot grow the option without limit.
			if ( count( $queue ) > 500 ) {
				$queue = array_slice( $queue, -500 );
			}
			update_option( 'repleo_dirty_queue', $queue, false );
		}

		if ( ! wp_next_scheduled( self::HOOK_INSTANT ) ) {
			$delay = (int) get_option( 'repleo_instant_delay', 120 );
			if ( $delay < 30 ) {
				$delay = 30;
			}
			wp_schedule_single_event( time() + $delay, self::HOOK_INSTANT );
		}
	}

	/**
	 * Queue from a product object (stock hooks pass the object).
	 *
	 * @param WC_Product|mixed $product Product.
	 */
	public static function mark_dirty_from_object( $product ) {
		if ( is_object( $product ) && method_exists( $product, 'get_id' ) ) {
			$id = $product->get_id();
			if ( method_exists( $product, 'get_parent_id' ) && $product->get_parent_id() ) {
				$id = $product->get_parent_id();
			}
			self::mark_dirty( $id );
		}
	}

	/**
	 * Queue a product removal (trashed, deleted or unpublished).
	 *
	 * @param int $post_id Post id.
	 */
	public static function mark_removed( $post_id ) {
		$post_id = (int) $post_id;
		if ( 'product' !== get_post_type( $post_id ) ) {
			return;
		}
		if ( '' === get_option( 'repleo_api_token', '' ) || ! Repleo_Bot_Sync_Module::catalog_enabled() ) {
			return;
		}

		$queue = array_map( 'intval', (array) get_option( 'repleo_removed_queue', array() ) );
		if ( ! in_array( $post_id, $queue, true ) ) {
			$queue[] = $post_id;
			update_option( 'repleo_removed_queue', $queue, false );
		}

		if ( 'yes' === get_option( 'repleo_enable_instant_sync', 'yes' ) && ! wp_next_scheduled( self::HOOK_INSTANT ) ) {
			$delay = (int) get_option( 'repleo_instant_delay', 120 );
			if ( $delay < 30 ) {
				$delay = 30;
			}
			wp_schedule_single_event( time() + $delay, self::HOOK_INSTANT );
		}
	}

	/**
	 * Publish / unpublish.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post.
	 */
	public static function handle_status_transition( $new_status, $old_status, $post ) {
		if ( ! is_object( $post ) || 'product' !== $post->post_type ) {
			return;
		}
		if ( $new_status === $old_status ) {
			return;
		}

		if ( 'publish' === $new_status ) {
			self::mark_dirty( $post->ID );
		} elseif ( 'publish' === $old_status ) {
			self::mark_removed( $post->ID );
		}
	}

	/**
	 * Run the queued instant push.
	 */
	public static function run_instant_sync() {
		$queue = array_map( 'intval', (array) get_option( 'repleo_dirty_queue', array() ) );
		update_option( 'repleo_dirty_queue', array(), false );

		if ( empty( $queue ) ) {
			// Only removals are queued.
			$removed = (array) get_option( 'repleo_removed_queue', array() );
			if ( empty( $removed ) ) {
				return;
			}
			self::sync( 'delta', array( 0 ) ); // Nothing to send; only removals are processed.
			return;
		}

		self::sync( 'delta', $queue );
	}
}
