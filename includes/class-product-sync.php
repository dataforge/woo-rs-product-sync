<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WOO_RS_Product_Sync {

    /**
     * RS fields that map directly to WC product setters.
     */
    private static $field_map = array(
        'name'             => 'set_name',
        'description'      => 'set_description',
        'long_description' => 'set_short_description',
        'price_retail'     => 'set_regular_price',
        'quantity'         => 'set_stock_quantity',
        'sort_order'       => 'set_menu_order',
    );

    /**
     * RS fields stored as post meta.
     */
    private static $meta_fields = array(
        'price_cost'           => '_rs_price_cost',
        'price_wholesale'      => '_rs_price_wholesale',
        'product_category'     => '_rs_category',
        'category_path'        => '_rs_category_path',
        'upc_code'             => '_rs_upc_code',
        'condition'            => '_rs_condition',
        'physical_location'    => '_rs_physical_location',
        'serialized'           => '_rs_serialized',
        'notes'                => '_rs_notes',
        'reorder_at'           => '_rs_reorder_at',
        'desired_stock_level'  => '_rs_desired_stock_level',
        'discount_percent'     => '_rs_discount_percent',
        'warranty'             => '_rs_warranty',
        'warranty_template_id' => '_rs_warranty_template_id',
        'qb_item_id'          => '_rs_qb_item_id',
        'tax_rate_id'         => '_rs_tax_rate_id',
        'vendor_ids'          => '_rs_vendor_ids',
        'location_quantities'  => '_rs_location_quantities',
        // RepairShopr product objects expose `updated_at`; `since_updated_at`
        // is a listing query parameter, not a field. Map both to the same meta
        // key with `updated_at` last so it wins when a payload sends both.
        'since_updated_at'     => '_rs_last_updated',
        'updated_at'           => '_rs_last_updated',
    );

    /**
     * Sync a single RS product to WooCommerce.
     *
     * @param array  $rs_product RS product data array.
     * @param string $source     'webhook', 'cron', or 'manual'.
     * @return array Sync result with action and changes.
     */
    public static function sync_product( $rs_product, $source = 'webhook' ) {
        if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_product' ) ) {
            return array( 'action' => 'skipped', 'reason' => 'woocommerce_inactive' );
        }
        if ( empty( $rs_product['id'] ) ) {
            return array( 'action' => 'skipped', 'reason' => 'no_id' );
        }

        $rs_category = isset( $rs_product['product_category'] ) ? $rs_product['product_category'] : '';
        // Resolve the linked WC product once; the category gate and the sync
        // flow below reuse it instead of running a duplicate meta query.
        $linked_product_id = self::find_wc_product( $rs_product['id'] );
        // Category mapping gates NEW syncs. Products already linked to this
        // plugin are kept in sync even when their category is unmapped (or
        // absent from the payload) — otherwise webhook/cron updates silently
        // stall. Category reassignment itself stays gated inside update_product().
        if ( ! self::is_category_allowed( $rs_category ) && ! $linked_product_id ) {
            self::log_sync( $rs_product['id'], 0, 'skipped', $source, array( 'reason' => 'unmapped_category', 'category' => $rs_category ) );
            return array( 'action' => 'skipped', 'reason' => 'unmapped_category' );
        }

        // Per-product lock to serialize concurrent webhook/cron writes. The
        // read-modify-write of _rs_category and product terms must be atomic;
        // see WOO_RS_Locks for the underlying mechanism.
        $lock_key = 'product_' . (int) $rs_product['id'];
        $token    = WOO_RS_Locks::acquire_blocking( $lock_key, WOO_RS_Locks::DEFAULT_TTL );
        if ( false === $token ) {
            self::log_sync( $rs_product['id'], 0, 'skipped', $source, array( 'reason' => 'lock_busy' ) );
            return array( 'action' => 'skipped', 'reason' => 'lock_busy' );
        }

        try {
            $result = self::sync_product_locked( $rs_product, $source, $linked_product_id );
        } finally {
            WOO_RS_Locks::release( $lock_key, $token );
        }

        // Defer the (potentially slow) OpenAI rewrite until after the product
        // lock is released, so a webhook/cron worker waiting on the same
        // product is not blocked for minutes while the model runs. Logging
        // still reports the rewrite result. Rewrites are also retried when a
        // previous attempt failed or was throttled (see _rs_openai_rewrite_pending).
        $rewrite_id = ( is_array( $result ) && ! empty( $result['wc_product_id'] ) ) ? (int) $result['wc_product_id'] : 0;
        if ( $rewrite_id && ( ! empty( $result['openai_rewrite'] ) || ( WOO_RS_OpenAI::is_enabled() && metadata_exists( 'post', $rewrite_id, '_rs_openai_rewrite_pending' ) ) ) ) {
            self::maybe_openai_rewrite( $rewrite_id, $rs_product );
        }

        return $result;
    }

    /**
     * Inner sync flow — runs while the per-product lock is held.
     *
     * @param int|string $linked_product_id  WC product the category gate saw linked
     *                                       (0 for none). The link is re-read under
     *                                       the lock; this only guards against a link
     *                                       that disappeared in between.
     */
    private static function sync_product_locked( $rs_product, $source, $linked_product_id = 0 ) {
        $sku_product_ids = self::find_products_by_sku( $rs_product['id'] );
        if ( count( $sku_product_ids ) > 1 ) {
            $wc_products = array();
            foreach ( $sku_product_ids as $product_id ) {
                $product = wc_get_product( $product_id );
                $wc_products[] = array(
                    'id'       => $product_id,
                    'name'     => $product ? $product->get_name() : __( 'Unknown product', 'woo-rs-product-sync' ),
                    'sku'      => $product ? (string) $product->get_sku() : '',
                    'edit_url' => get_edit_post_link( $product_id, 'raw' ),
                );
            }

            $rs_name = ! empty( $rs_product['name'] ) ? (string) $rs_product['name'] : __( 'Unnamed RepairShopr product', 'woo-rs-product-sync' );
            $error   = new WP_Error( 'rs_duplicate_wc_sku', sprintf(
                __( 'The SKU "%s" is used by more than one WooCommerce product. Resolve the duplicates before syncing.', 'woo-rs-product-sync' ),
                (string) $rs_product['id']
            ), array(
                'rs_product_id'  => (int) $rs_product['id'],
                'rs_product_name' => $rs_name,
                'rs_product_url' => self::repairshopr_product_url( $rs_product['id'] ),
                'wc_products'    => $wc_products,
            ) );
            self::log_sync( $rs_product['id'], 0, 'error', $source, array(), $error->get_error_code(), $error->get_error_message() );
            return array( 'action' => 'error', 'wc_product_id' => 0, 'error' => $error );
        }

        // Re-read under the lock: another sync may have changed the link meanwhile.
        $wc_product_id = self::maybe_link_variation_by_sku( $rs_product, self::find_wc_product( $rs_product['id'] ), $source, $sku_product_ids );

        // Linked when the category gate ran but gone now: never fall through to
        // creating a product in a category this site does not sync.
        if ( ! $wc_product_id && $linked_product_id && ! self::is_category_allowed( isset( $rs_product['product_category'] ) ? $rs_product['product_category'] : '' ) ) {
            $error = new WP_Error(
                'wc_product_not_found',
                sprintf( __( 'WooCommerce product #%d no longer exists.', 'woo-rs-product-sync' ), (int) $linked_product_id )
            );
            self::log_sync( $rs_product['id'], (int) $linked_product_id, 'error', $source, array(), $error->get_error_code(), $error->get_error_message() );
            return array( 'action' => 'error', 'wc_product_id' => (int) $linked_product_id, 'error' => $error );
        }

        if ( $wc_product_id ) {
            $changes = self::update_product( $wc_product_id, $rs_product );

            if ( is_wp_error( $changes ) ) {
                self::log_sync(
                    $rs_product['id'], $wc_product_id, 'error', $source, array(),
                    $changes->get_error_code(), $changes->get_error_message()
                );
                return array( 'action' => 'error', 'wc_product_id' => $wc_product_id, 'error' => $changes );
            }

            $action = ! empty( $changes ) ? 'updated' : 'skipped';
            self::log_sync( $rs_product['id'], $wc_product_id, $action, $source, $changes );

            $result = array( 'action' => $action, 'wc_product_id' => $wc_product_id, 'changes' => $changes );
            if ( isset( $changes['description'] ) ) {
                // OpenAI rewrite is deferred to sync_product() so the slow
                // model call does not hold the per-product lock open.
                $result['openai_rewrite'] = true;
            }
            return $result;
        }

        // Do not attempt a create when an unrelated product already has this
        // SKU. WooCommerce would only return "Invalid or duplicated SKU",
        // which hides the product that needs an administrator's attention.
        $conflict_id = ! empty( $sku_product_ids ) ? (int) $sku_product_ids[0] : 0;
        if ( $conflict_id ) {
            $conflict_product = wc_get_product( $conflict_id );
            $conflict_name    = $conflict_product ? $conflict_product->get_name() : __( 'Unknown product', 'woo-rs-product-sync' );
            $rs_name          = ! empty( $rs_product['name'] ) ? (string) $rs_product['name'] : __( 'Unnamed RepairShopr product', 'woo-rs-product-sync' );
            $message          = __( 'A product with this SKU already exists in WooCommerce. Confirm whether these products are the same item.', 'woo-rs-product-sync' );
            $error = new WP_Error( 'rs_sku_conflict', $message, array(
                'rs_product_id' => (int) $rs_product['id'],
                'wc_product_id' => $conflict_id,
                'wc_product_name' => $conflict_name,
                'wc_product_sku'  => $conflict_product ? (string) $conflict_product->get_sku() : '',
                'rs_product_name' => $rs_name,
                'wc_edit_url'     => get_edit_post_link( $conflict_id, 'raw' ),
                'rs_product_url' => self::repairshopr_product_url( $rs_product['id'] ),
            ) );
            self::log_sync( $rs_product['id'], $conflict_id, 'error', $source, array(), $error->get_error_code(), $error->get_error_message() );
            return array( 'action' => 'error', 'wc_product_id' => $conflict_id, 'error' => $error );
        }

        // A linked product may exist only in the trash: the status-aware
        // lookups above exclude it. Never silently create a fresh published
        // duplicate — leave the trashed product as-is until an administrator
        // restores or unlinks it.
        $trashed_id = self::find_linked_product_any_status( $rs_product['id'] );
        if ( $trashed_id ) {
            $trashed_status = get_post_status( $trashed_id );
            self::log_sync( $rs_product['id'], $trashed_id, 'skipped', $source, array(
                'reason' => 'linked_product_trashed',
                'status' => $trashed_status,
            ) );
            return array( 'action' => 'skipped', 'wc_product_id' => $trashed_id, 'reason' => 'linked_product_trashed', 'status' => $trashed_status );
        }

        /**
         * Lets another plugin hold off creating a product for an RS item it is
         * setting up and linking itself (e.g. a variation it adds moments later).
         * Return true to skip creating it now; nothing else is skipped.
         *
         * @param bool   $skip       Default false.
         * @param array  $rs_product RS product payload.
         * @param string $source     'webhook', 'cron' or 'manual'.
         */
        if ( apply_filters( 'woo_rs_product_sync_skip_create', false, $rs_product, $source ) ) {
            self::log_sync( $rs_product['id'], 0, 'skipped', $source, array( 'reason' => 'create_deferred' ) );
            return array( 'action' => 'skipped', 'wc_product_id' => 0, 'reason' => 'create_deferred' );
        }

        $new_id = self::create_product( $rs_product );
        if ( is_wp_error( $new_id ) ) {
            self::log_sync(
                $rs_product['id'], 0, 'error', $source, array(),
                $new_id->get_error_code(), $new_id->get_error_message()
            );
            return array( 'action' => 'error', 'wc_product_id' => 0, 'error' => $new_id );
        }
        $changes = array( 'created' => true );

        self::log_sync( $rs_product['id'], $new_id, 'created', $source, $changes );
        return array(
            'action'         => 'created',
            'wc_product_id'  => $new_id,
            'changes'        => $changes,
            'openai_rewrite' => true,
        );
    }

    /**
     * Check whether a RS category is mapped (allowed for sync).
     */
    public static function is_category_allowed( $rs_category ) {
        if ( empty( $rs_category ) ) {
            return false;
        }
        $map = get_option( 'woo_rs_product_sync_category_map', array() );
        return isset( $map[ $rs_category ] ) && ! empty( $map[ $rs_category ] );
    }

    /**
     * Find a WC product previously claimed by this plugin for an RS product ID.
     * The SKU is only a candidate: matching it without verifying plugin-owned
     * meta could overwrite an unrelated WooCommerce product with the same SKU.
     */
    public static function find_wc_product( $rs_product_id ) {
        $sku_string = (string) $rs_product_id;

        $product_id = wc_get_product_id_by_sku( $sku_string );
        if ( $product_id && (string) get_post_meta( $product_id, '_rs_product_id', true ) === $sku_string ) {
            return $product_id;
        }

        // Fallback: meta query
        global $wpdb;
        $product_id = $wpdb->get_var( $wpdb->prepare(
            "SELECT postmeta.post_id
             FROM {$wpdb->postmeta} AS postmeta
             INNER JOIN {$wpdb->posts} AS posts ON posts.ID = postmeta.post_id
             WHERE postmeta.meta_key = '_rs_product_id'
               AND postmeta.meta_value = %s
               AND posts.post_type IN ('product', 'product_variation')
               AND posts.post_status NOT IN ('trash', 'auto-draft')
             ORDER BY posts.ID ASC
             LIMIT 1",
            $sku_string
        ) );

        return $product_id ? (int) $product_id : 0;
    }

    /**
     * Find a WC product linked to this RS product regardless of post status.
     * Used to detect linked products that were moved to the trash so the sync
     * can skip instead of creating a duplicate.
     */
    private static function find_linked_product_any_status( $rs_product_id ) {
        global $wpdb;
        $product_id = $wpdb->get_var( $wpdb->prepare(
            "SELECT postmeta.post_id
             FROM {$wpdb->postmeta} AS postmeta
             INNER JOIN {$wpdb->posts} AS posts ON posts.ID = postmeta.post_id
             WHERE postmeta.meta_key = '_rs_product_id'
               AND postmeta.meta_value = %s
               AND posts.post_type IN ('product', 'product_variation')
             ORDER BY posts.ID ASC
             LIMIT 1",
            (string) $rs_product_id
        ) );

        return $product_id ? (int) $product_id : 0;
    }

    /**
     * Link a product variation whose SKU is this RS product ID.
     *
     * Variable products are commonly built by hand from products this plugin
     * created: the first RS item's product becomes the parent (with its own SKU)
     * and each RS item becomes a variation whose SKU is the RS product ID. The
     * parent keeps the _rs_product_id it was created with, so without this the
     * RS item keeps updating the parent (name, price) and never the variation.
     *
     * Only variations are linked automatically, and only when:
     * - exactly one active product or variation has the SKU (duplicates still
     *   go to the admin), its parent is not trashed, and it is not linked to a
     *   different RS product; and
     * - the RS item is either linked to nothing active (then only when its RS
     *   category is one this site syncs, and the parent or a sibling variation is
     *   already linked to RS, or this plugin's product for the RS item is in the
     *   trash), or to that
     *   variation's own parent (the link then moves from the parent to the
     *   variation).
     * Must run under the product lock (see sync_product_locked()).
     * Simple products still need an admin's confirmation (link_wc_product_to_rs()).
     *
     * @return int The WC product the RS item is linked to now (0 for none).
     */
    private static function maybe_link_variation_by_sku( $rs_product, $linked_product_id, $source, $sku_ids ) {
        $rs_id = (string) $rs_product['id'];
        if ( 1 !== count( $sku_ids ) ) {
            return $linked_product_id;
        }
        $variation_id = (int) $sku_ids[0];
        if ( $variation_id === (int) $linked_product_id || 'product_variation' !== get_post_type( $variation_id ) ) {
            return $linked_product_id;
        }
        $parent_id = (int) wp_get_post_parent_id( $variation_id );
        if ( ! $parent_id || in_array( get_post_status( $parent_id ), array( false, 'trash', 'auto-draft' ), true ) ) {
            return $linked_product_id;
        }
        $variation_link = (string) get_post_meta( $variation_id, '_rs_product_id', true );
        if ( '' !== $variation_link && $rs_id !== $variation_link ) {
            return $linked_product_id;
        }
        if ( $linked_product_id && (int) $linked_product_id !== $parent_id ) {
            return $linked_product_id;
        }
        if ( ! $linked_product_id ) {
            if ( ! self::is_category_allowed( isset( $rs_product['product_category'] ) ? $rs_product['product_category'] : '' ) ) {
                return $linked_product_id;
            }
            // Require evidence of the hand-built workflow, so a variation that merely
            // shares its SKU with an RS ID (or one an admin unlinked) is not claimed:
            // its parent or a sibling variation is linked to RS, or this plugin's own
            // product for this RS item was trashed in favour of the variation.
            if ( ! self::product_family_is_linked( $parent_id ) && ! self::find_linked_product_any_status( $rs_id ) ) {
                return $linked_product_id;
            }
        }

        // Link the variation before unlinking the parent, so an interrupted request
        // never leaves the RS item linked to neither.
        if ( '' === $variation_link ) {
            update_post_meta( $variation_id, '_rs_newly_linked', '1' );
        }
        update_post_meta( $variation_id, '_rs_product_id', $rs_id );
        if ( $linked_product_id ) {
            delete_post_meta( $parent_id, '_rs_product_id', $rs_id );
        }
        self::log_sync( $rs_id, $variation_id, 'linked', $source, array(
            'reason'         => $linked_product_id ? 'moved_from_parent' : 'variation_sku',
            'parent_product' => $parent_id,
        ) );

        return $variation_id;
    }

    /** Whether a variable product or any of its variations is linked to RS. */
    private static function product_family_is_linked( $parent_id ) {
        global $wpdb;
        return (bool) $wpdb->get_var( $wpdb->prepare(
            "SELECT 1
             FROM {$wpdb->postmeta} AS postmeta
             INNER JOIN {$wpdb->posts} AS posts ON posts.ID = postmeta.post_id
             WHERE postmeta.meta_key = '_rs_product_id'
               AND postmeta.meta_value <> ''
               AND ( posts.ID = %d OR ( posts.post_parent = %d AND posts.post_type = 'product_variation' ) )
               AND posts.post_status NOT IN ('trash', 'auto-draft')
             LIMIT 1",
            (int) $parent_id,
            (int) $parent_id
        ) );
    }

    /** Return every active WooCommerce product that uses a SKU. */
    private static function find_products_by_sku( $sku ) {
        global $wpdb;

        $ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT posts.ID
             FROM {$wpdb->posts} AS posts
             INNER JOIN {$wpdb->postmeta} AS postmeta ON posts.ID = postmeta.post_id
             WHERE postmeta.meta_key = '_sku'
               AND postmeta.meta_value = %s
               AND posts.post_type IN ('product', 'product_variation')
               AND posts.post_status NOT IN ('trash', 'auto-draft')
             ORDER BY posts.ID ASC",
            (string) $sku
        ) );

        return array_map( 'intval', $ids );
    }

    /**
     * Claim a WooCommerce product for RepairShopr after an administrator has
     * explicitly confirmed an unlinked SKU match.
     *
     * @return true|WP_Error
     */
    public static function link_wc_product_to_rs( $wc_product_id, $rs_product_id ) {
        if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_product' ) ) {
            return new WP_Error( 'woocommerce_inactive', __( 'WooCommerce is not active.', 'woo-rs-product-sync' ) );
        }

        $wc_product_id = absint( $wc_product_id );
        $rs_product_id = absint( $rs_product_id );
        if ( ! $wc_product_id || ! $rs_product_id ) {
            return new WP_Error( 'invalid_product_match', __( 'Both product IDs are required to match products.', 'woo-rs-product-sync' ) );
        }

        $product = wc_get_product( $wc_product_id );
        if ( ! $product ) {
            return new WP_Error( 'woocommerce_product_not_found', __( 'The WooCommerce product could not be found.', 'woo-rs-product-sync' ) );
        }

        $expected_sku = (string) $rs_product_id;
        if ( $expected_sku !== (string) $product->get_sku() ) {
            return new WP_Error( 'sku_changed', __( 'The WooCommerce product SKU changed before this match was confirmed. Refresh and try again.', 'woo-rs-product-sync' ) );
        }

        $linked_rs_id = (string) get_post_meta( $wc_product_id, '_rs_product_id', true );
        if ( '' !== $linked_rs_id && $expected_sku !== $linked_rs_id ) {
            return new WP_Error( 'already_linked', __( 'This WooCommerce product is already linked to a different RepairShopr product.', 'woo-rs-product-sync' ) );
        }

        update_post_meta( $wc_product_id, '_rs_product_id', $expected_sku );
        return true;
    }

    /** Build the authenticated RepairShopr product page URL from the API base URL. */
    private static function repairshopr_product_url( $rs_product_id ) {
        $api_url = WOO_RS_API_Client::get_api_url();
        if ( '' === $api_url ) {
            return '';
        }
        $base_url = preg_replace( '#/api/v1/?$#', '', $api_url );
        return esc_url_raw( trailingslashit( $base_url ) . 'products/' . rawurlencode( (string) $rs_product_id ) );
    }

    /**
     * Create a new WC simple product from RS data.
     */
    private static function create_product( $rs_product ) {
        $product = new WC_Product_Simple();

        $product->set_sku( (string) $rs_product['id'] );
        self::apply_fields( $product, $rs_product, true );
        // WooCommerce may otherwise pass null for post_excerpt when the source
        // omits long_description. On strict MySQL schemas post_excerpt is
        // NOT NULL, which causes wpdb to print HTML into the AJAX response.
        if ( ! array_key_exists( 'long_description', $rs_product ) || null === $rs_product['long_description'] ) {
            $product->set_short_description( '' );
        }

        // Set manage_stock based on RS maintain_stock flag
        if ( isset( $rs_product['maintain_stock'] ) ) {
            $product->set_manage_stock( (bool) $rs_product['maintain_stock'] );
        } else {
            $product->set_manage_stock( true );
        }

        // Status based on disabled flag, or use the configured default
        if ( isset( $rs_product['disabled'] ) && $rs_product['disabled'] ) {
            $product->set_status( 'draft' );
        } else {
            $product->set_status( get_option( 'woo_rs_product_sync_new_product_status', 'publish' ) );
        }

        // Tax status
        if ( isset( $rs_product['taxable'] ) ) {
            $product->set_tax_status( $rs_product['taxable'] ? 'taxable' : 'none' );
        }

        try {
            $product_id = $product->save();
        } catch ( \Exception $e ) {
            return new WP_Error( 'wc_save_failed', $e->getMessage() );
        }
        if ( ! $product_id ) {
            return new WP_Error( 'wc_save_failed', 'WC_Product::save() returned 0 on create.' );
        }

        // Store RS product ID as meta for fallback lookups
        update_post_meta( $product_id, '_rs_product_id', (string) $rs_product['id'] );
        if ( ! empty( $rs_product['disabled'] ) ) {
            // A newly-created product has no prior status to restore; re-enable
            // it to the configured default, while still marking the draft as ours.
            update_post_meta( $product_id, '_rs_disabled_by_sync', '1' );
        }

        // Store the raw RS description so future syncs can detect real changes
        // (the WC description may be rewritten by OpenAI and will no longer match).
        if ( isset( $rs_product['description'] ) ) {
            update_post_meta( $product_id, '_rs_description_raw', $rs_product['description'] );
        }

        // Store all meta fields
        self::apply_meta( $product_id, $rs_product );

        // Assign WC categories from mapping (is_new=true skips merge to drop WC default category)
        self::assign_wc_categories( $product_id, $rs_product, true );

        return $product_id;
    }

    /**
     * Update an existing WC product (any type: simple, variation, etc.).
     */
    private static function update_product( $wc_product_id, $rs_product ) {
        $product = wc_get_product( $wc_product_id );
        if ( ! $product ) {
            // Product deleted/trashed between find_wc_product() and the write.
            // Surface as an error so the caller logs it instead of a healthy skip.
            return new WP_Error(
                'wc_product_not_found',
                sprintf( __( 'WooCommerce product #%d no longer exists.', 'woo-rs-product-sync' ), (int) $wc_product_id )
            );
        }

        $is_variation = $product->is_type( 'variation' );
        $changes      = array();

        // Skip description if the RS source hasn't changed — this preserves
        // OpenAI-rewritten descriptions in WooCommerce.
        $rs_desc_changed = false;
        if ( isset( $rs_product['description'] ) ) {
            $stored_raw = get_post_meta( $wc_product_id, '_rs_description_raw', true );
            if ( '' === $stored_raw && metadata_exists( 'post', $wc_product_id, '_rs_description_raw' ) === false ) {
                // First sync after upgrade — backfill the raw meta, skip description update.
                update_post_meta( $wc_product_id, '_rs_description_raw', $rs_product['description'] );
                unset( $rs_product['description'] );
            } elseif ( (string) $stored_raw === (string) $rs_product['description'] ) {
                unset( $rs_product['description'] );
            } else {
                $rs_desc_changed = true;
            }
        }

        // The first sync after a variation is linked by SKU also fills a blank price
        // with $0. Otherwise a blank price is left alone (see values_differ()).
        $newly_linked = (bool) get_post_meta( $wc_product_id, '_rs_newly_linked', true );

        // Apply mapped fields and track changes
        $changes = self::apply_fields( $product, $rs_product, false, $newly_linked );

        // Store the new raw RS description when it actually changed.
        if ( $rs_desc_changed ) {
            update_post_meta( $wc_product_id, '_rs_description_raw', $rs_product['description'] );
        }

        // manage_stock
        if ( isset( $rs_product['maintain_stock'] ) ) {
            $old_manage = $product->get_manage_stock();
            $new_manage = (bool) $rs_product['maintain_stock'];
            if ( $old_manage !== $new_manage ) {
                $product->set_manage_stock( $new_manage );
                $changes['manage_stock'] = array( 'old' => $old_manage, 'new' => $new_manage );
            }
        }

        // Status: draft when RS product is disabled, restore only a draft that
        // this plugin previously set. This preserves an admin's manual draft.
        $store_prior_status  = null;
        $mark_disabled_by_rs = false;
        $clear_disabled_mark = false;
        if ( ! $is_variation && isset( $rs_product['disabled'] ) ) {
            $old_status = $product->get_status();
            if ( ! empty( $rs_product['disabled'] ) && 'draft' !== $old_status ) {
                $store_prior_status  = $old_status;
                $mark_disabled_by_rs = true;
                $product->set_status( 'draft' );
                $changes['status'] = array( 'old' => $old_status, 'new' => 'draft' );
            } elseif ( ! empty( $rs_product['disabled'] ) && 'draft' === $old_status && ! get_post_meta( $wc_product_id, '_rs_disabled_by_sync', true ) ) {
                // It was already draft before RS disabled it; preserve that status
                // when RS later re-enables the product.
                $store_prior_status  = 'draft';
                $mark_disabled_by_rs = true;
            } elseif ( empty( $rs_product['disabled'] ) && 'draft' === $old_status && get_post_meta( $wc_product_id, '_rs_disabled_by_sync', true ) ) {
                $prior          = (string) get_post_meta( $wc_product_id, '_rs_prior_status', true );
                $default_status = get_option( 'woo_rs_product_sync_new_product_status', 'publish' );
                $restore_to     = ( '' !== $prior ) ? $prior : $default_status;
                $product->set_status( $restore_to );
                $clear_disabled_mark = true;
                $changes['status'] = array( 'old' => 'draft', 'new' => $restore_to );
            }
        }

        // Tax status. Variations always use their parent's tax status in
        // WooCommerce, so it is not written to them.
        if ( ! $is_variation && isset( $rs_product['taxable'] ) ) {
            $old_tax = $product->get_tax_status();
            $new_tax = $rs_product['taxable'] ? 'taxable' : 'none';
            if ( $old_tax !== $new_tax ) {
                $product->set_tax_status( $new_tax );
                $changes['tax_status'] = array( 'old' => $old_tax, 'new' => $new_tax );
            }
        }

        if ( ! empty( $changes ) ) {
            try {
                $saved_id = $product->save();
            } catch ( \Exception $e ) {
                return new WP_Error( 'wc_save_failed', $e->getMessage() );
            }
            if ( ! $saved_id ) {
                return new WP_Error( 'wc_save_failed', 'WC_Product::save() returned 0 on update.' );
            }

            // Reload to verify persistence
            $reloaded = wc_get_product( $wc_product_id );
            if ( $reloaded && isset( $changes['quantity'] ) ) {
                $verified_qty = $reloaded->get_stock_quantity();
                $changes['quantity']['verified'] = $verified_qty;
            }
        }

        if ( null !== $store_prior_status ) {
            update_post_meta( $wc_product_id, '_rs_prior_status', $store_prior_status );
        }
        if ( $mark_disabled_by_rs ) {
            update_post_meta( $wc_product_id, '_rs_disabled_by_sync', '1' );
        }
        if ( $clear_disabled_mark ) {
            delete_post_meta( $wc_product_id, '_rs_prior_status' );
            delete_post_meta( $wc_product_id, '_rs_disabled_by_sync' );
        }

        // Update WC categories only when the RS category changed (simple products only).
        // This preserves any extra WooCommerce categories added manually.
        // Must run BEFORE apply_meta() which overwrites the stored _rs_category.
        if ( ! $is_variation && isset( $rs_product['product_category'] ) ) {
            $old_rs_cat = get_post_meta( $wc_product_id, '_rs_category', true );
            if ( (string) $old_rs_cat !== (string) $rs_product['product_category'] ) {
                self::assign_wc_categories( $wc_product_id, $rs_product, false, (string) $old_rs_cat );
            }
        }

        // Update meta fields
        $meta_changes = self::apply_meta( $wc_product_id, $rs_product );
        if ( ! empty( $meta_changes ) ) {
            $changes['meta'] = $meta_changes;
        }

        // Update RS product ID meta for fallback lookups
        update_post_meta( $wc_product_id, '_rs_product_id', (string) $rs_product['id'] );
        if ( $newly_linked && array_key_exists( 'price_retail', $rs_product ) ) {
            delete_post_meta( $wc_product_id, '_rs_newly_linked' );
        }

        return $changes;
    }

    /**
     * Apply WC setter fields from RS data.
     *
     * @param WC_Product $product    WC product object.
     * @param array      $rs_product RS product data.
     * @param bool       $is_create  Whether this is a new product.
     * @return array Changes detected (empty array on create).
     */
    private static function apply_fields( $product, $rs_product, $is_create, $newly_linked = false ) {
        $changes      = array();
        $is_variation = $product->is_type( 'variation' );

        foreach ( self::$field_map as $rs_key => $setter ) {
            if ( ! array_key_exists( $rs_key, $rs_product ) ) {
                continue;
            }

            // Name: only set on create, or for simple products (not variations)
            if ( 'name' === $rs_key && ! $is_create && $is_variation ) {
                continue;
            }

            // Variation descriptions: gated by an explicit setting (default on,
            // matching pre-0.4.0 behavior). Admins who inherit descriptions from
            // the parent product can turn this off in settings.
            if ( 'description' === $rs_key && $is_variation ) {
                $sync_var_desc = (int) get_option( 'woo_rs_product_sync_sync_variation_descriptions', 1 );
                if ( ! $sync_var_desc ) {
                    continue;
                }
            }

            $new_value = $rs_product[ $rs_key ];

            // RS sends no sort order for most products: keep the WooCommerce order
            // instead of resetting it to 0 on every sync.
            if ( 'sort_order' === $rs_key && null === $new_value && ! $is_create ) {
                continue;
            }

            if ( $is_create ) {
                $product->$setter( $new_value );
                continue;
            }

            // Get current value for comparison
            $getter    = str_replace( 'set_', 'get_', $setter );
            $old_value = $product->$getter();

            if ( self::values_differ( $old_value, $new_value, $rs_key, $newly_linked ) ) {
                $product->$setter( $new_value );
                $changes[ $rs_key ] = array( 'old' => $old_value, 'new' => $new_value );
            }
        }

        return $changes;
    }

    /**
     * Apply meta fields from RS data.
     */
    private static function apply_meta( $product_id, $rs_product ) {
        $changes = array();

        foreach ( self::$meta_fields as $rs_key => $meta_key ) {
            if ( ! array_key_exists( $rs_key, $rs_product ) ) {
                continue;
            }

            $new_value = $rs_product[ $rs_key ];

            // Normalize arrays to a deterministic JSON string so change detection
            // is stable across PHP versions / serializer differences. (maybe_serialize
            // could vary on nested objects.)
            if ( is_array( $new_value ) ) {
                $new_value = self::stable_json( $new_value );
            }

            $old_value = get_post_meta( $product_id, $meta_key, true );

            if ( (string) $old_value !== (string) $new_value ) {
                update_post_meta( $product_id, $meta_key, $new_value );
                $changes[ $meta_key ] = array( 'old' => $old_value, 'new' => $new_value );
            }
        }

        return $changes;
    }

    /**
     * Assign WC categories to a product based on the category map.
     *
     * When an existing product moves to an unmapped or empty category, the
     * previously-mapped WC terms are removed (manual ones are preserved) so a
     * re-categorized product never keeps stale mapped categories forever.
     *
     * @param int   $product_id  WC product ID.
     * @param array $rs_product  RS product data.
     * @param bool  $is_new      True when called during product creation (skips merge to avoid
     *                           keeping WooCommerce's auto-assigned default "Uncategorized" category).
     */
    private static function assign_wc_categories( $product_id, $rs_product, $is_new = false, $prev_rs_category = null ) {
        $rs_category = isset( $rs_product['product_category'] ) ? $rs_product['product_category'] : '';
        $map         = get_option( 'woo_rs_product_sync_category_map', array() );

        $mapped_ids = array();
        if ( '' !== (string) $rs_category && isset( $map[ $rs_category ] ) && ! empty( $map[ $rs_category ] ) ) {
            $mapped_ids = array_map( 'intval', (array) $map[ $rs_category ] );
        }

        if ( $is_new ) {
            // New products in unmapped categories never reach here (the category
            // gate skips them). Keep WC's default "Uncategorized" assignment on
            // create — do not strip it for an unmapped category.
            if ( empty( $mapped_ids ) ) {
                return;
            }
            // On create, WC auto-assigns the default "Uncategorized" category before this runs.
            // Do not merge — just set the mapped IDs directly.
            $merged_ids = $mapped_ids;
        } else {
            // Merge with existing WC categories to preserve any manually assigned ones.
            // When the product moved to an unmapped/empty category, $mapped_ids is
            // empty, so the old mapped terms are dropped while manual ones stay.
            $existing_ids = wp_get_object_terms( $product_id, 'product_cat', array( 'fields' => 'ids' ) );
            if ( ! is_wp_error( $existing_ids ) && ! empty( $existing_ids ) ) {
                // wp_get_object_terms can return string IDs depending on WP version;
                // cast so array_diff against int $old_mapped works reliably.
                $existing_ids = array_map( 'intval', $existing_ids );

                // Caller passes the previous _rs_category so we don't re-read meta
                // (which could already have been touched by a concurrent sync).
                $old_rs_cat = ( null !== $prev_rs_category )
                    ? $prev_rs_category
                    : (string) get_post_meta( $product_id, '_rs_category', true );

                $old_mapped = array();
                if ( '' !== $old_rs_cat && isset( $map[ $old_rs_cat ] ) ) {
                    $old_mapped = array_map( 'intval', (array) $map[ $old_rs_cat ] );
                }
                $manual_ids = array_diff( $existing_ids, $old_mapped );
                $merged_ids = array_unique( array_merge( $manual_ids, $mapped_ids ) );
            } else {
                $merged_ids = $mapped_ids;
            }
        }

        wp_set_object_terms( $product_id, array_values( array_map( 'intval', $merged_ids ) ), 'product_cat' );
    }

    /**
     * Recursively ksort arrays and emit canonical JSON. Two payloads with the
     * same logical content always produce the same string.
     *
     * @param mixed $value
     * @return string
     */
    private static function stable_json( $value ) {
        if ( is_array( $value ) ) {
            // Recurse first so nested arrays normalize too.
            foreach ( $value as $k => $v ) {
                if ( is_array( $v ) ) {
                    $value[ $k ] = json_decode( self::stable_json( $v ), true );
                }
            }
            ksort( $value );
        }
        return (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    }

    /**
     * Type-safe comparison of old and new values.
     */
    private static function values_differ( $old, $new, $rs_key, $newly_linked = false ) {
        // Price fields: float comparison with epsilon
        if ( in_array( $rs_key, array( 'price_retail' ), true ) ) {
            // A blank price and $0 compare equal, so a variation just linked by SKU
            // (maybe_link_variation_by_sku()) would never get RS's $0. Only then:
            // elsewhere a blank price is an admin's choice (e.g. not for sale online).
            if ( $newly_linked && ( null === $old || '' === $old ) && is_numeric( $new ) ) {
                return true;
            }
            $old_f = is_null( $old ) ? 0.0 : (float) $old;
            $new_f = is_numeric( $new ) ? (float) $new : 0.0;
            return abs( $old_f - $new_f ) > 0.0001;
        }

        // Quantity and sort_order: integer comparison
        if ( in_array( $rs_key, array( 'quantity', 'sort_order' ), true ) ) {
            $old_i = is_null( $old ) ? 0 : (int) $old;
            $new_i = is_numeric( $new ) ? (int) $new : 0;
            return $old_i !== $new_i;
        }

        // Strings: normalize line endings, trim, then compare
        $old_s = str_replace( "\r\n", "\n", trim( (string) $old ) );
        $new_s = str_replace( "\r\n", "\n", trim( (string) $new ) );
        return $old_s !== $new_s;
    }

    /**
     * Optionally rewrite a product's description via OpenAI.
     * Logs its own sync log entry with source 'openai'.
     *
     * Runs after sync_product() releases the per-product lock so slow model
     * calls never block concurrent webhook/cron workers on the same product.
     *
     * Failure handling:
     *   - A thrown exception (network, WC save) is contained here so it can
     *     never abort the cron loop.
     *   - A failed or throttled rewrite leaves the product marked pending
     *     (_rs_openai_rewrite_pending) so sync_product() retries it on a later
     *     sync — otherwise the next run would see _rs_description_raw matching
     *     and silently skip the rewrite forever.
     */
    private static function maybe_openai_rewrite( $wc_product_id, $rs_product ) {
        if ( ! WOO_RS_OpenAI::is_enabled() ) {
            return;
        }

        $rs_description = isset( $rs_product['description'] ) ? $rs_product['description'] : '';
        $product_name   = isset( $rs_product['name'] ) ? $rs_product['name'] : '';
        $rs_product_id  = isset( $rs_product['id'] ) ? $rs_product['id'] : 0;

        try {
            $result = WOO_RS_OpenAI::maybe_rewrite_product_description( $wc_product_id, $rs_description, $product_name );
        } catch ( \Throwable $e ) {
            update_post_meta( $wc_product_id, '_rs_openai_rewrite_pending', '1' );
            self::log_sync( $rs_product_id, $wc_product_id, 'error', 'openai', array( 'exception' => $e->getMessage() ), 'openai_exception', $e->getMessage() );
            return;
        }

        if ( ! empty( $result['rewritten'] ) ) {
            delete_post_meta( $wc_product_id, '_rs_openai_rewrite_pending' );
            update_post_meta( $wc_product_id, '_rs_openai_rewritten_at', time() );
            self::log_sync( $rs_product_id, $wc_product_id, 'updated', 'openai', $result );
            return;
        }

        $reason = isset( $result['reason'] ) ? (string) $result['reason'] : 'unknown';

        // Throttled rewrites are logged as skips (silenced at 'changes_only'
        // level) and keep their pending marker so a later sync retries them.
        if ( 'throttled' === $reason ) {
            update_post_meta( $wc_product_id, '_rs_openai_rewrite_pending', '1' );
            self::log_sync( $rs_product_id, $wc_product_id, 'skipped', 'openai', $result );
            return;
        }

        // A failed rewrite must not look like a durable skip: mark it pending
        // and log an error row so it is retried on the next sync. A vanished
        // product is excluded — retrying it can't succeed, and the marker would
        // otherwise linger on orphaned postmeta.
        if ( in_array( $reason, array( 'api_error', 'save_failed', 'unknown' ), true ) ) {
            update_post_meta( $wc_product_id, '_rs_openai_rewrite_pending', '1' );
            self::log_sync( $rs_product_id, $wc_product_id, 'error', 'openai', array(), $reason, isset( $result['error'] ) ? (string) $result['error'] : '' );
            return;
        }

        // 'empty_description' / 'disabled' / 'product_not_found': nothing to
        // rewrite, no retry.
        self::log_sync( $rs_product_id, $wc_product_id, 'skipped', 'openai', $result );
    }

    /**
     * Log a sync action to the sync log table.
     */
    /**
     * Insert a row into the sync log.
     *
     * Errors are surfaced as first-class columns (error_code, error_message)
     * so the admin log viewer can highlight failures without parsing JSON.
     * Always logged regardless of logging_level when $action === 'error'.
     *
     * @param int    $rs_product_id
     * @param int    $wc_product_id
     * @param string $action  One of: created, updated, skipped, error.
     * @param string $source  One of: webhook, cron, manual, openai.
     * @param array  $changes
     * @param string $error_code
     * @param string $error_message
     */
    public static function log_sync( $rs_product_id, $wc_product_id, $action, $source, $changes = array(), $error_code = '', $error_message = '' ) {
        $logging_level = get_option( 'woo_rs_product_sync_logging_level', 'changes_only' );

        // Errors always log; user-set log level does not silence them.
        if ( 'error' !== $action ) {
            if ( 'none' === $logging_level ) {
                return;
            }
            if ( 'changes_only' === $logging_level && 'skipped' === $action ) {
                return;
            }
        }

        global $wpdb;
        $table = WOO_RS_DB::table( 'sync_log' );

        $wpdb->insert(
            $table,
            array(
                'synced_at'     => current_time( 'mysql', true ),
                'rs_product_id' => (int) $rs_product_id,
                'wc_product_id' => (int) $wc_product_id,
                'action'        => sanitize_text_field( $action ),
                'source'        => sanitize_text_field( $source ),
                'changes'       => wp_json_encode( $changes ),
                'error_code'    => '' === $error_code ? null : substr( sanitize_text_field( $error_code ), 0, 64 ),
                'error_message' => '' === $error_message ? null : (string) $error_message,
            ),
            array( '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s' )
        );
    }

    /**
     * Get sync log entries.
     */
    public static function get_sync_logs( $limit = 50, $offset = 0 ) {
        global $wpdb;
        $table = WOO_RS_DB::table( 'sync_log' );

        return $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$table} ORDER BY synced_at DESC LIMIT %d OFFSET %d",
            $limit,
            $offset
        ) );
    }

    /**
     * Count sync log entries.
     */
    public static function count_sync_logs() {
        return WOO_RS_DB::count_rows( 'sync_log' );
    }

    /**
     * Clear sync log entries.
     */
    public static function clear_sync_logs() {
        WOO_RS_DB::truncate( 'sync_log' );
    }

    /**
     * Get sync stats for the dashboard.
     */
    public static function get_sync_stats() {
        global $wpdb;
        $table = WOO_RS_DB::table( 'sync_log' );

        $last_sync = WOO_RS_DB::latest_value( 'sync_log', 'synced_at' );

        $today = gmdate( 'Y-m-d 00:00:00' );
        $today_stats = $wpdb->get_row( $wpdb->prepare(
            "SELECT
                COUNT(*) as total,
                SUM(CASE WHEN action = 'created' THEN 1 ELSE 0 END) as created,
                SUM(CASE WHEN action = 'updated' THEN 1 ELSE 0 END) as updated,
                SUM(CASE WHEN action = 'skipped' THEN 1 ELSE 0 END) as skipped
            FROM {$table}
            WHERE synced_at >= %s",
            $today
        ) );

        return array(
            'last_sync' => $last_sync,
            'today'     => $today_stats,
        );
    }
}
