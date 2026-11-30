<?php

/**
 * WooCommerce: store overview, products and variations, stock, orders and refunds,
 * customers, coupons and sales reports.
 *
 * Loaded only when WooCommerce is active. Customer details (names, addresses, emails) need
 * the woocommerce:customers scope; without it they are left out of every answer.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

use Concierge\Abilities\Schema;
use Concierge\Audit\ChangeSet;
use Concierge\Integrations\WooCommerce as Woo;
use Concierge\Policy\Guard;

$product_or_error = static function (int $id, bool $write = false): WC_Product|WP_Error {
    $product = wc_get_product($id);
    if (!$product instanceof WC_Product) {
        return new WP_Error('not_found', sprintf('No product with id %d.', $id), ['status' => 404]);
    }
    if ($write) {
        if (!current_user_can('edit_product', $id)) {
            return new WP_Error('forbidden', 'Your account cannot edit this product.', ['status' => 403]);
        }
        $post_id = $product->get_parent_id() > 0 ? $product->get_parent_id() : $id;
        if (Guard::is_protected($post_id)) {
            return new WP_Error('concierge_protected', sprintf('"%s" is protected: the site owner does not allow AI to change it.', $product->get_name()), ['status' => 403]);
        }
    }
    return $product;
};

$order_or_error = static function (int $id): WC_Order|WP_Error {
    $order = wc_get_order($id);
    if (!$order instanceof WC_Order) {
        return new WP_Error('not_found', sprintf('No order with id %d.', $id), ['status' => 404]);
    }
    return $order;
};

/** The product fields create and update share. */
$product_fields = [
    'name' => ['type' => 'string', 'minLength' => 1],
    'status' => ['type' => 'string', 'enum' => ['draft', 'pending', 'private', 'publish']],
    'description' => ['type' => 'string', 'description' => 'Long description, Markdown or HTML.'],
    'short_description' => ['type' => 'string', 'description' => 'Shown next to the price, Markdown or HTML.'],
    'sku' => ['type' => 'string', 'description' => 'Must be unique in the shop.'],
    'regular_price' => ['type' => ['string', 'number'], 'description' => 'In the shop currency, e.g. "19.90". Empty to clear.'],
    'sale_price' => ['type' => ['string', 'number'], 'description' => 'Empty string removes the sale.'],
    'date_on_sale_from' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD, or null.'],
    'date_on_sale_to' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD, or null.'],
    'featured' => ['type' => 'boolean'],
    'catalog_visibility' => ['type' => 'string', 'enum' => ['visible', 'catalog', 'search', 'hidden']],
    'categories' => ['type' => 'array', 'items' => ['type' => ['integer', 'string']], 'description' => 'Category ids or names (missing names are created). Replaces the list.'],
    'tags' => ['type' => 'array', 'items' => ['type' => ['integer', 'string']], 'description' => 'Tag ids or names. Replaces the list.'],
    'image' => ['type' => ['integer', 'string', 'null'], 'description' => 'Main image: a media id or an image URL to download. null removes it.'],
    'gallery' => ['type' => 'array', 'items' => ['type' => ['integer', 'string']], 'description' => 'Gallery images: media ids or URLs. Replaces the gallery.'],
    'manage_stock' => ['type' => 'boolean'],
    'stock_quantity' => ['type' => ['integer', 'null']],
    'stock_status' => ['type' => 'string', 'enum' => ['instock', 'outofstock', 'onbackorder']],
    'backorders' => ['type' => 'string', 'enum' => ['no', 'notify', 'yes']],
    'low_stock_amount' => ['type' => ['integer', 'null']],
    'sold_individually' => ['type' => 'boolean'],
    'tax_status' => ['type' => 'string', 'enum' => ['taxable', 'shipping', 'none']],
    'tax_class' => ['type' => 'string', 'description' => 'Empty for the standard rate, or a tax class slug (reduced-rate, zero-rate…).'],
    'weight' => ['type' => ['string', 'number']],
    'dimensions' => ['type' => 'object', 'properties' => ['length' => ['type' => ['string', 'number']], 'width' => ['type' => ['string', 'number']], 'height' => ['type' => ['string', 'number']]]],
    'shipping_class' => ['type' => 'string', 'description' => 'Shipping class slug, empty for none.'],
    'virtual' => ['type' => 'boolean'],
    'downloadable' => ['type' => 'boolean'],
    'attributes' => [
        'type' => 'array',
        'description' => 'Replaces the attributes. A name matching a global attribute (e.g. "Color") uses it; options become its terms. Set variation: true for attributes that make variations.',
        'items' => ['type' => 'object', 'properties' => [
            'name' => ['type' => 'string'],
            'options' => ['type' => 'array', 'items' => ['type' => 'string']],
            'visible' => ['type' => 'boolean', 'default' => true],
            'variation' => ['type' => 'boolean', 'default' => false],
        ], 'required' => ['name', 'options']],
    ],
    'default_attributes' => ['type' => 'object', 'description' => 'Variable products: preselected options, e.g. {"pa_color": "blue"}.'],
    'upsell_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
    'cross_sell_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
    'external_url' => ['type' => 'string', 'format' => 'uri', 'description' => 'External products only.'],
    'button_text' => ['type' => 'string', 'description' => 'External products only.'],
    'grouped_products' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Grouped products only: the products in the group.'],
    'purchase_note' => ['type' => 'string'],
    'menu_order' => ['type' => 'integer'],
    'reviews_allowed' => ['type' => 'boolean'],
];

$variation_fields = [
    'attributes' => ['type' => 'object', 'description' => 'Which options this variation is, e.g. {"Color": "Blue", "Size": "M"}. An empty value means any.'],
    'regular_price' => ['type' => ['string', 'number']],
    'sale_price' => ['type' => ['string', 'number']],
    'sku' => ['type' => 'string'],
    'manage_stock' => ['type' => 'boolean'],
    'stock_quantity' => ['type' => ['integer', 'null']],
    'stock_status' => ['type' => 'string', 'enum' => ['instock', 'outofstock', 'onbackorder']],
    'image' => ['type' => ['integer', 'string', 'null']],
    'weight' => ['type' => ['string', 'number']],
    'dimensions' => ['type' => 'object'],
    'description' => ['type' => 'string'],
    'status' => ['type' => 'string', 'enum' => ['publish', 'private'], 'description' => 'private disables the variation.'],
    'virtual' => ['type' => 'boolean'],
    'downloadable' => ['type' => 'boolean'],
];

$period = static function (array $in): array|WP_Error {
    $tz = wp_timezone();
    $now = new DateTimeImmutable('now', $tz);
    $period = (string) ($in['period'] ?? '30d');
    [$from, $to] = match ($period) {
        'today' => [$now->setTime(0, 0), $now],
        '7d' => [$now->modify('-6 days')->setTime(0, 0), $now],
        '30d' => [$now->modify('-29 days')->setTime(0, 0), $now],
        'month' => [$now->modify('first day of this month')->setTime(0, 0), $now],
        'last_month' => [$now->modify('first day of last month')->setTime(0, 0), $now->modify('first day of this month')->setTime(0, 0)->modify('-1 second')],
        'year' => [$now->setDate((int) $now->format('Y'), 1, 1)->setTime(0, 0), $now],
        'custom' => [null, null],
        default => [null, null],
    };
    if ($period === 'custom') {
        try {
            $from = new DateTimeImmutable((string) ($in['from'] ?? ''), $tz);
            $to = (new DateTimeImmutable((string) ($in['to'] ?? 'now'), $tz))->setTime(23, 59, 59);
        } catch (Exception $e) {
            return new WP_Error('invalid_date', 'from and to must be dates (YYYY-MM-DD).', ['status' => 400]);
        }
    }
    if ($from === null || $to === null || $from > $to) {
        return new WP_Error('invalid_period', 'Unknown or empty period.', ['status' => 400]);
    }
    return [$from, $to];
};

return [
    'wc-store-info' => [
        'label' => 'Shop overview',
        'description' => 'The WooCommerce shop at a glance: currency and price format, taxes, units, countries, enabled payment methods, shipping zones, how many products and orders by status, and whether orders use the order tables (HPOS). Call it before working on products or orders.',
        'readonly' => true,
        'scope' => 'woocommerce:read',
        'capability' => 'edit_products',
        'input' => [],
        'execute' => static function (): array {
            $gateways = [];
            foreach (WC()->payment_gateways()->payment_gateways() as $gateway) {
                if ($gateway->enabled === 'yes') {
                    $gateways[] = ['id' => $gateway->id, 'title' => $gateway->get_title()];
                }
            }
            $zones = [];
            foreach (WC_Shipping_Zones::get_zones() as $zone) {
                $zones[] = [
                    'name' => $zone['zone_name'],
                    'regions' => wp_strip_all_tags((string) $zone['formatted_zone_location']),
                    'methods' => array_values(array_map(static fn ($m) => $m->get_title(), array_filter($zone['shipping_methods'], static fn ($m) => $m->is_enabled()))),
                ];
            }
            $orders = [];
            foreach (array_keys(wc_get_order_statuses()) as $status) {
                $count = wc_orders_count(substr($status, 3));
                if ($count > 0) {
                    $orders[substr($status, 3)] = $count;
                }
            }
            $products = [];
            foreach ((array) wp_count_posts('product') as $status => $count) {
                if ((int) $count > 0 && $status !== 'auto-draft') {
                    $products[$status] = (int) $count;
                }
            }
            $hpos = class_exists(Automattic\WooCommerce\Utilities\OrderUtil::class) && Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
            return [
                'woocommerce_version' => WC()->version,
                'currency' => get_woocommerce_currency(),
                'currency_symbol' => html_entity_decode(get_woocommerce_currency_symbol(), ENT_QUOTES),
                'price_format' => ['decimals' => wc_get_price_decimals(), 'decimal_separator' => wc_get_price_decimal_separator(), 'thousand_separator' => wc_get_price_thousand_separator(), 'position' => get_option('woocommerce_currency_pos')],
                'taxes_enabled' => wc_tax_enabled(),
                'prices_include_tax' => wc_prices_include_tax(),
                'tax_classes' => array_merge(['' => 'Standard'], array_combine(WC_Tax::get_tax_class_slugs(), WC_Tax::get_tax_classes()) ?: []),
                'weight_unit' => get_option('woocommerce_weight_unit'),
                'dimension_unit' => get_option('woocommerce_dimension_unit'),
                'base_location' => wc_get_base_location(),
                'selling_to' => get_option('woocommerce_allowed_countries'),
                'manage_stock' => get_option('woocommerce_manage_stock') === 'yes',
                'low_stock_threshold' => (int) get_option('woocommerce_notify_low_stock_amount'),
                'payment_methods' => $gateways,
                'shipping_zones' => $zones,
                'shipping_classes' => array_map(static fn ($t) => ['slug' => $t->slug, 'name' => $t->name], WC()->shipping()->get_shipping_classes()),
                'products' => $products,
                'orders' => $orders,
                'order_storage' => $hpos ? 'order tables (HPOS)' : 'posts',
                'pages' => ['shop' => wc_get_page_permalink('shop'), 'cart' => wc_get_cart_url(), 'checkout' => wc_get_checkout_url()],
            ];
        },
    ],

    'wc-products-list' => [
        'label' => 'List products',
        'description' => 'Products with price, stock and categories. Filter by text, status, type, category, tag, SKU, stock status, featured or on sale. Variations are listed with wc_variations_list.',
        'readonly' => true,
        'scope' => 'woocommerce:read',
        'capability' => 'edit_products',
        'input' => [
            'search' => ['type' => 'string'],
            'status' => ['type' => 'string', 'enum' => ['any', 'publish', 'draft', 'pending', 'private', 'trash'], 'default' => 'any'],
            'type' => ['type' => 'string', 'enum' => ['simple', 'variable', 'grouped', 'external']],
            'category' => ['type' => 'string', 'description' => 'Category slug.'],
            'tag' => ['type' => 'string', 'description' => 'Tag slug.'],
            'sku' => ['type' => 'string', 'description' => 'Partial match.'],
            'stock_status' => ['type' => 'string', 'enum' => ['instock', 'outofstock', 'onbackorder']],
            'featured' => ['type' => 'boolean'],
            'on_sale' => ['type' => 'boolean'],
            'orderby' => ['type' => 'string', 'enum' => ['date', 'title', 'price', 'popularity', 'menu_order', 'id'], 'default' => 'date'],
            'order' => ['type' => 'string', 'enum' => ['asc', 'desc'], 'default' => 'desc'],
        ] + Schema::paging(20, 100),
        'execute' => static function (array $in): array {
            $args = [
                'status' => $in['status'] === 'any' ? ['publish', 'draft', 'pending', 'private'] : $in['status'],
                'limit' => $in['per_page'],
                'page' => $in['page'],
                'paginate' => true,
                'order' => strtoupper($in['order']),
                'orderby' => $in['orderby'],
            ];
            foreach (['type', 'sku', 'stock_status', 'featured'] as $key) {
                if (isset($in[$key]) && $in[$key] !== '') {
                    $args[$key] = $in[$key];
                }
            }
            if (!empty($in['category'])) {
                $args['category'] = [$in['category']];
            }
            if (!empty($in['tag'])) {
                $args['tag'] = [$in['tag']];
            }
            if (!empty($in['search'])) {
                $args['s'] = $in['search'];
            }
            if (!empty($in['on_sale'])) {
                $args['include'] = wc_get_product_ids_on_sale() ?: [0];
            }
            if ($in['orderby'] === 'popularity') {
                $args['orderby'] = 'meta_value_num';
                $args['meta_key'] = 'total_sales'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            }
            if ($in['orderby'] === 'price') {
                $args['orderby'] = 'meta_value_num';
                $args['meta_key'] = '_price'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            }
            $result = wc_get_products($args);
            return [
                'items' => array_map([Woo::class, 'product_summary'], $result->products),
                'total' => (int) $result->total,
                'pages' => (int) $result->max_num_pages,
            ];
        },
    ],

    'wc-product-get' => [
        'label' => 'Get a product',
        'description' => 'Everything about one product: descriptions (Markdown), prices and sale dates, stock, shipping, categories and tags, images, attributes, variation ids, linked products, sales and ratings.',
        'readonly' => true,
        'scope' => 'woocommerce:read',
        'capability' => 'edit_products',
        'input' => ['id' => Schema::id('product')],
        'required' => ['id'],
        'execute' => static function (array $in) use ($product_or_error): array|WP_Error {
            $product = $product_or_error((int) $in['id']);
            return is_wp_error($product) ? $product : Woo::product_full($product);
        },
    ],

    'wc-product-create' => [
        'label' => 'Create a product',
        'description' => 'Creates a product (a draft unless status says otherwise). For a variable product, set attributes with variation: true, then add variations with wc_variations_save.',
        'scope' => 'woocommerce:write',
        'capability' => 'publish_products',
        'input' => ['type' => ['type' => 'string', 'enum' => ['simple', 'variable', 'grouped', 'external'], 'default' => 'simple']] + $product_fields,
        'required' => ['name'],
        'execute' => static function (array $in): array|WP_Error {
            $product = match ($in['type']) {
                'variable' => new WC_Product_Variable(),
                'grouped' => new WC_Product_Grouped(),
                'external' => new WC_Product_External(),
                default => new WC_Product_Simple(),
            };
            $in['status'] ??= 'draft';
            $notices = [];
            if (!Guard::status_allowed($in['status'])) {
                $in['status'] = 'draft';
                $notices[] = 'This site only lets AI create drafts: saved as a draft for a person to publish.';
            }
            if ($in['status'] === 'publish' && !current_user_can('publish_products')) {
                $in['status'] = 'pending';
                $notices[] = 'Your account cannot publish products: saved as pending review.';
            }
            $applied = Woo::apply($product, $in);
            if (is_wp_error($applied)) {
                return $applied;
            }
            $id = $product->save();
            if (!$id) {
                return new WP_Error('save_failed', 'WooCommerce could not save the product.');
            }
            Woo::record($id, null, 'Created product "' . $product->get_name() . '"');
            return Woo::product_full(wc_get_product($id)) + ($notices ? ['notices' => $notices] : []);
        },
    ],

    'wc-product-update' => [
        'label' => 'Update a product',
        'description' => 'Changes only the fields you send. Lists (categories, tags, gallery, attributes) replace the current ones: read the product first to keep what should stay.',
        'scope' => 'woocommerce:write',
        'capability' => static fn (array $in): bool => get_post((int) ($in['id'] ?? 0)) ? current_user_can('edit_product', (int) $in['id']) : current_user_can('edit_products'),
        'idempotent' => true,
        'input' => ['id' => Schema::id('product')] + $product_fields,
        'required' => ['id'],
        'execute' => static function (array $in) use ($product_or_error): array|WP_Error {
            $product = $product_or_error((int) $in['id'], true);
            if (is_wp_error($product)) {
                return $product;
            }
            if (Guard::draft_only() && $product->get_status() === 'publish') {
                return new WP_Error('concierge_draft_only', 'This site only lets AI work on drafts: published products cannot be changed. Stock and orders can.', ['status' => 403]);
            }
            if (isset($in['status']) && !Guard::status_allowed($in['status'])) {
                return new WP_Error('concierge_draft_only', 'This site only lets AI work on drafts: it cannot publish.', ['status' => 403]);
            }
            if (($in['status'] ?? '') === 'publish' && !current_user_can('publish_products')) {
                return new WP_Error('forbidden', 'Your account cannot publish products.', ['status' => 403]);
            }
            $before = Woo::snapshot((string) $product->get_id());
            $applied = Woo::apply($product, $in);
            if (is_wp_error($applied)) {
                return $applied;
            }
            $product->save();
            Woo::record($product->get_id(), $before, 'Updated product "' . $product->get_name() . '"');
            return Woo::product_full(wc_get_product($product->get_id()));
        },
    ],

    'wc-product-delete' => [
        'label' => 'Delete a product',
        'description' => 'Moves a product (with its variations) to the trash, restorable from the activity log. force: true deletes it permanently, which cannot be undone.',
        'scope' => 'woocommerce:write',
        'destructive' => true,
        'capability' => static fn (array $in): bool => get_post((int) ($in['id'] ?? 0)) ? current_user_can('delete_product', (int) $in['id']) : current_user_can('delete_products'),
        'input' => ['id' => Schema::id('product'), 'force' => ['type' => 'boolean', 'default' => false]],
        'required' => ['id'],
        'execute' => static function (array $in) use ($product_or_error): array|WP_Error {
            $product = $product_or_error((int) $in['id'], true);
            if (is_wp_error($product)) {
                return $product;
            }
            if (Guard::draft_only()) {
                return new WP_Error('concierge_draft_only', 'This site does not let AI delete.', ['status' => 403]);
            }
            $name = $product->get_name();
            $before = Woo::snapshot((string) $product->get_id());
            $product->delete((bool) $in['force']);
            if (!$in['force']) {
                Woo::record($product->get_id(), $before, 'Trashed product "' . $name . '"');
            }
            return ['deleted' => (int) $in['id'], 'permanently' => (bool) $in['force']];
        },
    ],

    'wc-variations-list' => [
        'label' => 'List variations',
        'description' => 'The variations of a variable product: attributes, price, SKU, stock and image of each, and the attributes that can make variations.',
        'readonly' => true,
        'scope' => 'woocommerce:read',
        'capability' => 'edit_products',
        'input' => ['product_id' => Schema::id('product')],
        'required' => ['product_id'],
        'execute' => static function (array $in) use ($product_or_error): array|WP_Error {
            $product = $product_or_error((int) $in['product_id']);
            if (is_wp_error($product)) {
                return $product;
            }
            if (!$product->is_type('variable')) {
                return new WP_Error('not_variable', sprintf('"%s" is a %s product, not a variable one.', $product->get_name(), $product->get_type()), ['status' => 400]);
            }
            $items = [];
            foreach ($product->get_children() as $child) {
                $variation = wc_get_product($child);
                if ($variation instanceof WC_Product_Variation) {
                    $items[] = Woo::product_summary($variation) + [
                        'attributes' => $variation->get_attributes(),
                        'label' => wc_get_formatted_variation($variation, true, false),
                        'enabled' => $variation->get_status() === 'publish',
                    ];
                }
            }
            return [
                'product' => $product->get_name(),
                'variation_attributes' => array_values(array_filter(Woo::attributes_out($product), static fn ($a) => $a['variation'])),
                'items' => $items,
            ];
        },
    ],

    'wc-variations-save' => [
        'label' => 'Save variations',
        'description' => 'Creates or updates variations of a variable product in one call: items with an id are updated, items without one are created. generate: true first creates every missing combination of the variation attributes (at most 100). delete removes variations by id.',
        'scope' => 'woocommerce:write',
        'capability' => static fn (array $in): bool => get_post((int) ($in['product_id'] ?? 0)) ? current_user_can('edit_product', (int) $in['product_id']) : current_user_can('edit_products'),
        'input' => [
            'product_id' => Schema::id('product'),
            'variations' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']] + $variation_fields], 'default' => []],
            'generate' => ['type' => 'boolean', 'default' => false],
            'delete' => ['type' => 'array', 'items' => ['type' => 'integer'], 'default' => []],
        ],
        'required' => ['product_id'],
        'execute' => static function (array $in) use ($product_or_error): array|WP_Error {
            $product = $product_or_error((int) $in['product_id'], true);
            if (is_wp_error($product)) {
                return $product;
            }
            if (!$product instanceof WC_Product_Variable) {
                return new WP_Error('not_variable', 'Variations belong to variable products. Change the product type first.', ['status' => 400]);
            }
            if (count($in['variations']) + count($in['delete']) > Guard::bulk_limit()) {
                return new WP_Error('too_many', sprintf('This site allows %d items per call.', Guard::bulk_limit()), ['status' => 400]);
            }
            $created = [];
            $updated = [];
            if ($in['generate']) {
                $data_store = WC_Data_Store::load('product-variable');
                $before_ids = $product->get_children();
                $count = $data_store->create_all_product_variations($product, 100); // @phpstan-ignore method.notFound (WC_Data_Store forwards to the product data store)
                $product = wc_get_product($product->get_id());
                foreach (array_diff($product->get_children(), $before_ids) as $new_id) {
                    Woo::record((int) $new_id, null, 'Generated variation of "' . $product->get_name() . '"');
                    $created[] = (int) $new_id;
                }
                unset($count);
            }
            foreach ($in['variations'] as $i => $row) {
                $id = (int) ($row['id'] ?? 0);
                if ($id > 0) {
                    $variation = wc_get_product($id);
                    if (!$variation instanceof WC_Product_Variation || $variation->get_parent_id() !== $product->get_id()) {
                        return new WP_Error('not_found', sprintf('Item %d: %d is not a variation of this product.', $i + 1, $id), ['status' => 404]);
                    }
                    $before = Woo::snapshot((string) $id);
                } else {
                    $variation = new WC_Product_Variation();
                    $variation->set_parent_id($product->get_id());
                    $variation->set_status('publish');
                    $before = null;
                }
                if (isset($row['attributes'])) {
                    $attributes = Woo::variation_attributes($product, (array) $row['attributes']);
                    if (is_wp_error($attributes)) {
                        return new WP_Error($attributes->get_error_code(), sprintf('Item %d: %s', $i + 1, $attributes->get_error_message()), ['status' => 400]);
                    }
                    $variation->set_attributes($attributes);
                }
                $fields = array_diff_key($row, ['id' => 1, 'attributes' => 1, 'description' => 1]);
                $applied = Woo::apply($variation, $fields);
                if (is_wp_error($applied)) {
                    return new WP_Error($applied->get_error_code(), sprintf('Item %d: %s', $i + 1, $applied->get_error_message()), ['status' => 400]);
                }
                if (isset($row['description'])) {
                    $variation->set_description(Woo::html_in((string) $row['description']));
                }
                $saved = $variation->save();
                Woo::record($saved, $before, ($before ? 'Updated' : 'Created') . ' variation of "' . $product->get_name() . '"');
                $before ? $updated[] = $saved : $created[] = $saved;
            }
            $deleted = [];
            foreach ($in['delete'] as $id) {
                $variation = wc_get_product((int) $id);
                if ($variation instanceof WC_Product_Variation && $variation->get_parent_id() === $product->get_id()) {
                    $before = Woo::snapshot((string) $id);
                    $variation->delete(false);
                    Woo::record((int) $id, $before, 'Trashed a variation of "' . $product->get_name() . '"');
                    $deleted[] = (int) $id;
                }
            }
            WC_Product_Variable::sync($product->get_id());
            return ['product_id' => $product->get_id(), 'created' => $created, 'updated' => $updated, 'deleted' => $deleted, 'variations' => count(wc_get_product($product->get_id())->get_children())];
        },
    ],

    'wc-stock-update' => [
        'label' => 'Update stock',
        'description' => 'Sets or adjusts stock for many products or variations at once, by id or SKU. quantity sets the level (and turns stock management on); adjust adds or removes units (e.g. -3); stock_status alone marks items in or out of stock.',
        'scope' => 'woocommerce:write',
        'idempotent' => false,
        'capability' => 'edit_products',
        'input' => [
            'items' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'object', 'properties' => [
                'id' => ['type' => 'integer'],
                'sku' => ['type' => 'string'],
                'quantity' => ['type' => 'integer'],
                'adjust' => ['type' => 'integer'],
                'stock_status' => ['type' => 'string', 'enum' => ['instock', 'outofstock', 'onbackorder']],
            ]]],
        ],
        'required' => ['items'],
        'execute' => static function (array $in) use ($product_or_error): array|WP_Error {
            if (count($in['items']) > Guard::bulk_limit()) {
                return new WP_Error('too_many', sprintf('This site allows %d items per call; you sent %d.', Guard::bulk_limit(), count($in['items'])), ['status' => 400]);
            }
            $results = [];
            foreach ($in['items'] as $i => $row) {
                $id = (int) ($row['id'] ?? 0);
                if ($id === 0 && !empty($row['sku'])) {
                    $id = (int) wc_get_product_id_by_sku((string) $row['sku']);
                }
                $product = $id > 0 ? $product_or_error($id, true) : new WP_Error('not_found', 'No id, or no product with that SKU.');
                if (is_wp_error($product)) {
                    $results[] = ['item' => $i + 1, 'ok' => false, 'error' => $product->get_error_message()];
                    continue;
                }
                $before = Woo::snapshot((string) $product->get_id());
                if (isset($row['quantity'])) {
                    $product->set_manage_stock(true);
                    $product->set_stock_quantity((int) $row['quantity']);
                } elseif (isset($row['adjust'])) {
                    if (!$product->get_manage_stock()) {
                        $results[] = ['item' => $i + 1, 'id' => $product->get_id(), 'ok' => false, 'error' => 'Stock is not tracked for this product: send quantity instead of adjust.'];
                        continue;
                    }
                    $product->set_stock_quantity((int) $product->get_stock_quantity() + (int) $row['adjust']);
                }
                if (isset($row['stock_status']) && !$product->get_manage_stock()) {
                    $product->set_stock_status($row['stock_status']);
                }
                $product->save();
                Woo::record($product->get_id(), $before, 'Stock of "' . $product->get_name() . '"');
                $product = wc_get_product($product->get_id());
                $results[] = ['item' => $i + 1, 'id' => $product->get_id(), 'ok' => true, 'name' => $product->get_name(), 'stock_quantity' => $product->get_stock_quantity(), 'stock_status' => $product->get_stock_status()];
            }
            return ['results' => $results];
        },
    ],

    'wc-orders-list' => [
        'label' => 'List orders',
        'description' => 'Orders, newest first, with status, total and items count. Filter by status, customer id, dates or search (order number; customer name or email with the woocommerce:customers permission). Customer names and emails appear only with the woocommerce:customers permission.',
        'readonly' => true,
        'scope' => 'woocommerce:read',
        'capability' => 'edit_shop_orders',
        'input' => [
            'status' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'e.g. ["processing", "on-hold"]. Default: all.'],
            'customer_id' => ['type' => 'integer'],
            'after' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
            'before' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
            'search' => ['type' => 'string'],
        ] + Schema::paging(20, 100),
        'execute' => static function (array $in): array {
            $args = ['limit' => $in['per_page'], 'page' => $in['page'], 'paginate' => true, 'orderby' => 'date', 'order' => 'DESC', 'type' => 'shop_order'];
            if (!empty($in['status'])) {
                $args['status'] = array_map(static fn ($s) => 'wc-' . preg_replace('/^wc-/', '', (string) $s), (array) $in['status']);
            }
            if (!empty($in['customer_id'])) {
                $args['customer_id'] = (int) $in['customer_id'];
            }
            if (!empty($in['after']) || !empty($in['before'])) {
                $args['date_created'] = (!empty($in['after']) ? $in['after'] : '1970-01-01') . '...' . (!empty($in['before']) ? $in['before'] . ' 23:59:59' : gmdate('Y-m-d 23:59:59'));
            }
            if (!empty($in['search'])) {
                if (Woo::can_see_customers()) {
                    $ids = function_exists('wc_order_search') ? wc_order_search((string) $in['search']) : [];
                } else {
                    // Without the customers permission, searching names or emails would reveal
                    // who bought: only order numbers are searched.
                    $ids = ctype_digit(ltrim((string) $in['search'], '#')) ? [(int) ltrim((string) $in['search'], '#')] : [];
                }
                $args['post__in'] = $ids ?: [0];
            }
            $result = wc_get_orders($args);
            return [
                'items' => array_map([Woo::class, 'order_summary'], $result->orders),
                'total' => (int) $result->total,
                'pages' => (int) $result->max_num_pages,
            ];
        },
    ],

    'wc-order-get' => [
        'label' => 'Get an order',
        'description' => 'One order: line items with SKUs and options, totals, coupons, shipping, payment, refunds and notes. Billing and shipping details need the woocommerce:customers permission.',
        'readonly' => true,
        'scope' => 'woocommerce:read',
        'capability' => 'edit_shop_orders',
        'input' => ['id' => Schema::id('order')],
        'required' => ['id'],
        'execute' => static function (array $in) use ($order_or_error): array|WP_Error {
            $order = $order_or_error((int) $in['id']);
            return is_wp_error($order) ? $order : Woo::order_full($order);
        },
    ],

    'wc-order-update' => [
        'label' => 'Update an order',
        'description' => 'Changes an order\'s status (WooCommerce sends its usual emails, e.g. "completed" to the customer) and/or adds a note: private for the shop, or to_customer: true to email it to the customer.',
        'scope' => 'woocommerce:write',
        'capability' => 'edit_shop_orders',
        'input' => [
            'id' => Schema::id('order'),
            'status' => ['type' => 'string', 'description' => 'pending, processing, on-hold, completed, cancelled, refunded, failed, or a custom status.'],
            'note' => ['type' => 'string'],
            'to_customer' => ['type' => 'boolean', 'default' => false],
        ],
        'required' => ['id'],
        'execute' => static function (array $in) use ($order_or_error): array|WP_Error {
            $order = $order_or_error((int) $in['id']);
            if (is_wp_error($order)) {
                return $order;
            }
            $before = ['status' => $order->get_status(), 'customer_note' => $order->get_customer_note()];
            if (!empty($in['status'])) {
                $status = preg_replace('/^wc-/', '', (string) $in['status']);
                if (!array_key_exists('wc-' . $status, wc_get_order_statuses())) {
                    return new WP_Error('invalid_status', sprintf('Unknown status "%s". Statuses: %s.', $status, implode(', ', array_map(static fn ($s) => substr($s, 3), array_keys(wc_get_order_statuses())))), ['status' => 400]);
                }
                $order->set_status($status, __('Changed by an AI client through Concierge.', 'concierge') . ' ');
                $order->save();
            }
            if (!empty($in['note'])) {
                $order->add_order_note(wp_kses_post((string) $in['note']), $in['to_customer'] ? 1 : 0, true);
            }
            if ($before['status'] !== $order->get_status()) {
                ChangeSet::record('wc_order', $order->get_id(), $before, ['status' => $order->get_status(), 'customer_note' => $order->get_customer_note()], sprintf('Order #%s: %s → %s', $order->get_order_number(), $before['status'], $order->get_status()));
            }
            return Woo::order_summary(wc_get_order($order->get_id()));
        },
    ],

    'wc-order-refund' => [
        'label' => 'Refund an order',
        'description' => 'Records a refund: a total amount, or line items with quantities (their amounts are computed). refund_payment: true also asks the payment gateway to send the money back, when it supports it; otherwise refund the customer by hand. Money cannot be un-refunded: confirm with the person first.',
        'scope' => 'woocommerce:write',
        'destructive' => true,
        'capability' => 'edit_shop_orders',
        'input' => [
            'id' => Schema::id('order'),
            'amount' => ['type' => ['number', 'string'], 'description' => 'Total to refund. Omit to use the line items.'],
            'items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'item_id' => ['type' => 'integer'],
                'quantity' => ['type' => 'integer', 'minimum' => 1],
                'amount' => ['type' => ['number', 'string'], 'description' => 'Optional: refund this much for the line instead of its price × quantity.'],
            ], 'required' => ['item_id']]],
            'reason' => ['type' => 'string'],
            'restock' => ['type' => 'boolean', 'default' => true, 'description' => 'Put refunded items back in stock.'],
            'refund_payment' => ['type' => 'boolean', 'default' => false],
        ],
        'required' => ['id'],
        'execute' => static function (array $in) use ($order_or_error): array|WP_Error {
            $order = $order_or_error((int) $in['id']);
            if (is_wp_error($order)) {
                return $order;
            }
            $lines = [];
            $computed = 0.0;
            foreach ((array) ($in['items'] ?? []) as $row) {
                $item = $order->get_item((int) $row['item_id']);
                if (!$item instanceof WC_Order_Item_Product) {
                    return new WP_Error('invalid_item', sprintf('Order #%s has no product line %d.', $order->get_order_number(), (int) $row['item_id']), ['status' => 400]);
                }
                $qty = (int) ($row['quantity'] ?? $item->get_quantity());
                $unit = $item->get_quantity() > 0 ? ((float) $item->get_total() + (float) $item->get_total_tax()) / $item->get_quantity() : 0.0;
                $line_total = isset($row['amount']) ? (float) $row['amount'] : $unit * $qty;
                $computed += $line_total;
                $lines[$item->get_id()] = ['qty' => $qty, 'refund_total' => wc_format_decimal($line_total), 'refund_tax' => []];
            }
            $amount = isset($in['amount']) ? (float) $in['amount'] : $computed;
            $available = (float) $order->get_total() - (float) $order->get_total_refunded();
            if ($amount <= 0 || $amount > $available + 0.001) {
                return new WP_Error('invalid_amount', sprintf('The refund must be more than 0 and at most %s (what is left of the order).', wc_format_decimal($available, wc_get_price_decimals())), ['status' => 400]);
            }
            $refund = wc_create_refund([
                'order_id' => $order->get_id(),
                'amount' => wc_format_decimal($amount, wc_get_price_decimals()),
                'reason' => (string) ($in['reason'] ?? ''),
                'line_items' => $lines,
                'refund_payment' => (bool) $in['refund_payment'],
                'restock_items' => (bool) $in['restock'],
            ]);
            if (is_wp_error($refund)) {
                return $refund;
            }
            return [
                'refund_id' => $refund->get_id(),
                'amount' => $refund->get_amount(),
                'order_status' => wc_get_order($order->get_id())->get_status(),
                'payment_refunded' => (bool) $refund->get_refunded_payment(),
                'note' => $in['refund_payment'] ? null : 'Recorded in WooCommerce only: send the money back through the payment provider.',
            ];
        },
    ],

    'wc-customers-list' => [
        'label' => 'List customers',
        'description' => 'Registered customers with their order count, total spent and location. Search by name or email. Personal data: needs the woocommerce:customers permission.',
        'readonly' => true,
        'scope' => 'woocommerce:customers',
        'capability' => 'list_users',
        'input' => ['search' => ['type' => 'string']] + Schema::paging(20, 100),
        'execute' => static function (array $in): array {
            $args = ['role__in' => ['customer'], 'number' => $in['per_page'], 'paged' => $in['page'], 'orderby' => 'registered', 'order' => 'DESC', 'count_total' => true];
            if (!empty($in['search'])) {
                $args['search'] = '*' . $in['search'] . '*';
                $args['search_columns'] = ['user_login', 'user_email', 'display_name'];
            }
            $query = new WP_User_Query($args);
            $items = [];
            foreach ($query->get_results() as $user) {
                $customer = new WC_Customer($user->ID);
                $last = $customer->get_last_order();
                $items[] = [
                    'id' => $user->ID,
                    'name' => trim($customer->get_first_name() . ' ' . $customer->get_last_name()) ?: $user->display_name,
                    'email' => $customer->get_email(),
                    'registered' => mysql_to_rfc3339($user->user_registered),
                    'orders' => $customer->get_order_count(),
                    'total_spent' => $customer->get_total_spent(),
                    'last_order' => $last ? $last->get_date_created()?->date('c') : null,
                    'city' => $customer->get_billing_city(),
                    'country' => $customer->get_billing_country(),
                ];
            }
            return ['items' => $items, 'total' => (int) $query->get_total()];
        },
    ],

    'wc-customer-get' => [
        'label' => 'Get a customer',
        'description' => 'One customer: contact details, billing and shipping addresses, totals and recent orders. Personal data: needs the woocommerce:customers permission.',
        'readonly' => true,
        'scope' => 'woocommerce:customers',
        'capability' => 'list_users',
        'input' => ['id' => Schema::id('customer (user)')],
        'required' => ['id'],
        'execute' => static function (array $in): array|WP_Error {
            $user = get_userdata((int) $in['id']);
            if (!$user) {
                return new WP_Error('not_found', 'No customer with that id.', ['status' => 404]);
            }
            $customer = new WC_Customer($user->ID);
            $orders = wc_get_orders(['customer_id' => $user->ID, 'limit' => 10, 'orderby' => 'date', 'order' => 'DESC']);
            return [
                'id' => $user->ID,
                'name' => trim($customer->get_first_name() . ' ' . $customer->get_last_name()) ?: $user->display_name,
                'email' => $customer->get_email(),
                'registered' => mysql_to_rfc3339($user->user_registered),
                'billing' => $customer->get_billing(),
                'shipping' => $customer->get_shipping(),
                'orders' => $customer->get_order_count(),
                'total_spent' => $customer->get_total_spent(),
                'recent_orders' => array_map([Woo::class, 'order_summary'], is_array($orders) ? $orders : []),
            ];
        },
    ],

    'wc-coupons-list' => [
        'label' => 'List coupons',
        'description' => 'Coupons with their discount, limits, usage and expiry.',
        'readonly' => true,
        'scope' => 'woocommerce:read',
        'capability' => 'edit_shop_coupons',
        'input' => ['search' => ['type' => 'string'], 'status' => ['type' => 'string', 'enum' => ['any', 'publish', 'draft', 'trash'], 'default' => 'any']] + Schema::paging(20, 100),
        'execute' => static function (array $in): array {
            $query = new WP_Query([
                'post_type' => 'shop_coupon',
                'post_status' => $in['status'] === 'any' ? ['publish', 'draft', 'pending', 'private', 'future'] : $in['status'],
                's' => (string) ($in['search'] ?? ''),
                'posts_per_page' => $in['per_page'],
                'paged' => $in['page'],
                'fields' => 'ids',
            ]);
            return [
                'items' => array_map(static fn ($id) => Woo::coupon_out(new WC_Coupon((int) $id)), $query->posts),
                'total' => (int) $query->found_posts,
            ];
        },
    ],

    'wc-coupon-save' => [
        'label' => 'Create or update a coupon',
        'description' => 'Creates a coupon, or updates one when id is given (only the fields you send). Codes are unique and case-insensitive.',
        'scope' => 'woocommerce:write',
        'capability' => 'edit_shop_coupons',
        'input' => [
            'id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Omit to create.'],
            'code' => ['type' => 'string', 'minLength' => 1],
            'discount_type' => ['type' => 'string', 'enum' => ['percent', 'fixed_cart', 'fixed_product']],
            'amount' => ['type' => ['number', 'string']],
            'description' => ['type' => 'string'],
            'date_expires' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD, null for never.'],
            'usage_limit' => ['type' => ['integer', 'null']],
            'usage_limit_per_user' => ['type' => ['integer', 'null']],
            'individual_use' => ['type' => 'boolean'],
            'free_shipping' => ['type' => 'boolean'],
            'exclude_sale_items' => ['type' => 'boolean'],
            'minimum_amount' => ['type' => ['number', 'string']],
            'maximum_amount' => ['type' => ['number', 'string']],
            'product_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
            'excluded_product_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
            'product_categories' => ['type' => 'array', 'items' => ['type' => 'integer']],
            'excluded_product_categories' => ['type' => 'array', 'items' => ['type' => 'integer']],
            'email_restrictions' => ['type' => 'array', 'items' => ['type' => 'string']],
            'status' => ['type' => 'string', 'enum' => ['publish', 'draft'], 'description' => 'draft coupons cannot be used.'],
        ],
        'execute' => static function (array $in): array|WP_Error {
            $id = (int) ($in['id'] ?? 0);
            if ($id > 0 && get_post_type($id) !== 'shop_coupon') {
                return new WP_Error('not_found', 'No coupon with that id.', ['status' => 404]);
            }
            if ($id === 0 && empty($in['code'])) {
                return new WP_Error('invalid_arguments', 'A new coupon needs a code.', ['status' => 400]);
            }
            $coupon = new WC_Coupon($id);
            $before = $id > 0 ? Woo::snapshot((string) $id) : null;
            if (!empty($in['code'])) {
                $code = wc_format_coupon_code((string) $in['code']);
                if (wc_get_coupon_id_by_code($code, $id)) {
                    return new WP_Error('duplicate_code', sprintf('A coupon with code "%s" already exists.', $code), ['status' => 409]);
                }
                $coupon->set_code($code);
            }
            try {
                foreach (['discount_type', 'amount', 'description', 'date_expires', 'usage_limit', 'usage_limit_per_user', 'individual_use', 'free_shipping', 'exclude_sale_items', 'minimum_amount', 'maximum_amount', 'product_ids', 'excluded_product_ids', 'product_categories', 'excluded_product_categories', 'email_restrictions'] as $key) {
                    if (array_key_exists($key, $in)) {
                        $coupon->{'set_' . $key}($in[$key]);
                    }
                }
            } catch (WC_Data_Exception $e) {
                return new WP_Error($e->getErrorCode(), $e->getMessage(), ['status' => 400]);
            }
            $status = $in['status'] ?? ($id > 0 ? null : 'publish');
            if ($status === 'publish' && Guard::draft_only()) {
                $status = 'draft';
            }
            if ($status !== null) {
                $coupon->set_status($status);
            }
            $saved = $coupon->save();
            Woo::record($saved, $before, ($before ? 'Updated' : 'Created') . ' coupon ' . $coupon->get_code());
            return Woo::coupon_out(new WC_Coupon($saved));
        },
    ],

    'wc-coupon-delete' => [
        'label' => 'Delete a coupon',
        'description' => 'Moves a coupon to the trash (restorable from the activity log); force: true deletes it permanently.',
        'scope' => 'woocommerce:write',
        'destructive' => true,
        'capability' => 'delete_shop_coupons',
        'input' => ['id' => Schema::id('coupon'), 'force' => ['type' => 'boolean', 'default' => false]],
        'required' => ['id'],
        'execute' => static function (array $in): array|WP_Error {
            $id = (int) $in['id'];
            if (get_post_type($id) !== 'shop_coupon') {
                return new WP_Error('not_found', 'No coupon with that id.', ['status' => 404]);
            }
            $coupon = new WC_Coupon($id);
            $before = Woo::snapshot((string) $id);
            $coupon->delete((bool) $in['force']);
            if (!$in['force']) {
                Woo::record($id, $before, 'Trashed coupon ' . $coupon->get_code());
            }
            return ['deleted' => $id, 'permanently' => (bool) $in['force']];
        },
    ],

    'wc-reports' => [
        'label' => 'Sales report',
        'description' => 'Sales for a period: orders, gross and net sales, refunds, items sold, average order, sales per day, best-selling products and coupons used; plus products low on or out of stock. Counts paid orders (processing, completed, on-hold).',
        'readonly' => true,
        'scope' => 'woocommerce:read',
        'capability' => 'view_woocommerce_reports',
        'input' => [
            'period' => ['type' => 'string', 'enum' => ['today', '7d', '30d', 'month', 'last_month', 'year', 'custom'], 'default' => '30d'],
            'from' => ['type' => 'string', 'description' => 'custom only: YYYY-MM-DD'],
            'to' => ['type' => 'string', 'description' => 'custom only: YYYY-MM-DD'],
            'low_stock_threshold' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Default: the shop\'s low-stock setting.'],
        ],
        'execute' => static function (array $in) use ($period): array|WP_Error {
            $range = $period($in);
            if (is_wp_error($range)) {
                return $range;
            }
            [$from, $to] = $range;
            $cap = 3000;
            $orders = wc_get_orders([
                'type' => 'shop_order',
                'status' => ['wc-processing', 'wc-completed', 'wc-on-hold'],
                'date_created' => $from->getTimestamp() . '...' . $to->getTimestamp(),
                'limit' => $cap,
                'orderby' => 'date',
                'order' => 'ASC',
            ]);
            $orders = is_array($orders) ? $orders : [];
            $gross = $tax = $shipping = $refunds = 0.0;
            $items_sold = 0;
            $per_day = [];
            $products = [];
            $coupons = [];
            foreach ($orders as $order) {
                $gross += (float) $order->get_total();
                $tax += (float) $order->get_total_tax();
                $shipping += (float) $order->get_shipping_total();
                $refunds += (float) $order->get_total_refunded();
                $day = $order->get_date_created()?->date('Y-m-d') ?? '';
                $per_day[$day] = ($per_day[$day] ?? 0) + (float) $order->get_total();
                foreach ($order->get_items() as $item) {
                    if (!$item instanceof WC_Order_Item_Product) {
                        continue;
                    }
                    $items_sold += $item->get_quantity();
                    $key = $item->get_product_id();
                    $products[$key] ??= ['product_id' => $key, 'name' => $item->get_name(), 'quantity' => 0, 'revenue' => 0.0];
                    $products[$key]['quantity'] += $item->get_quantity();
                    $products[$key]['revenue'] += (float) $item->get_total();
                }
                foreach ($order->get_coupon_codes() as $code) {
                    $coupons[$code] = ($coupons[$code] ?? 0) + 1;
                }
            }
            usort($products, static fn ($a, $b) => $b['revenue'] <=> $a['revenue']);
            arsort($coupons);
            $threshold = (int) ($in['low_stock_threshold'] ?? get_option('woocommerce_notify_low_stock_amount', 2));
            $low = wc_get_products(['type' => ['simple', 'variation'], 'manage_stock' => true, 'stock_status' => 'instock', 'limit' => 200, 'status' => 'publish']);
            $low = array_values(array_filter(is_array($low) ? $low : [], static fn ($p) => (int) $p->get_stock_quantity() <= $threshold));
            $out_of_stock = wc_get_products(['stock_status' => 'outofstock', 'limit' => 50, 'status' => 'publish', 'type' => ['simple', 'variable', 'variation']]);
            $decimals = wc_get_price_decimals();
            $count = count($orders);
            return [
                'currency' => get_woocommerce_currency(),
                'from' => $from->format('Y-m-d'),
                'to' => $to->format('Y-m-d'),
                'orders' => $count,
                'gross_sales' => round($gross, $decimals),
                'net_sales' => round($gross - $tax - $shipping - $refunds, $decimals),
                'refunds' => round($refunds, $decimals),
                'taxes' => round($tax, $decimals),
                'shipping' => round($shipping, $decimals),
                'items_sold' => $items_sold,
                'average_order' => $count ? round($gross / $count, $decimals) : 0,
                'sales_per_day' => count($per_day) <= 93 ? array_map(static fn ($v) => round($v, $decimals), $per_day) : null,
                'top_products' => array_slice(array_map(static fn ($p) => ['revenue' => round($p['revenue'], $decimals)] + $p, $products), 0, 10),
                'coupons_used' => array_slice($coupons, 0, 10, true),
                'low_stock' => array_map(static fn ($p) => ['id' => $p->get_id(), 'name' => $p->get_name(), 'sku' => $p->get_sku(), 'stock' => $p->get_stock_quantity()], array_slice($low, 0, 50)),
                'out_of_stock' => array_map(static fn ($p) => ['id' => $p->get_id(), 'name' => $p->get_name(), 'sku' => $p->get_sku()], is_array($out_of_stock) ? $out_of_stock : []),
                'truncated' => $count >= $cap ? sprintf('Only the first %d orders were counted: use a shorter period.', $cap) : null,
            ];
        },
    ],
];
