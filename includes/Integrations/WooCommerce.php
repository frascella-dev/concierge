<?php

/**
 * WooCommerce for the tools in modules/integrations/woocommerce.php: products in and out,
 * orders (customer details only with the woocommerce:customers scope), and undo.
 *
 * Everything goes through WooCommerce's CRUD classes, so it works with orders stored in
 * posts or in the order tables (HPOS), and lookup tables and caches stay in step.
 */

declare(strict_types=1);

namespace Concierge\Integrations;

use Concierge\Audit\ChangeSet;
use Concierge\Audit\Handlers;
use Concierge\Connection;
use Concierge\Content\Markdown;
use Concierge\Content\Media;
use Concierge\Content\MarkdownWriter;
use WP_Error;

final class WooCommerce
{
    /** Meta that changes on its own (sales, reviews, locks): left out of undo. */
    private const VOLATILE_META = ['_edit_lock', '_edit_last', 'total_sales', '_wc_average_rating', '_wc_rating_count', '_wc_review_count', '_product_version'];

    public static function boot(): void
    {
        Handlers::extend('wc_post', [self::class, 'snapshot'], [self::class, 'restore']);
        Handlers::extend('wc_order', static function (string $id): ?array {
            $order = function_exists('wc_get_order') ? wc_get_order((int) $id) : false;
            return $order instanceof \WC_Order ? ['status' => $order->get_status(), 'customer_note' => $order->get_customer_note()] : null;
        }, static function (string $id, mixed $before): bool|WP_Error {
            $order = function_exists('wc_get_order') ? wc_get_order((int) $id) : false;
            if (!$order instanceof \WC_Order || !is_array($before)) {
                return new WP_Error('not_found', 'The order no longer exists.');
            }
            if (!current_user_can('edit_shop_orders')) {
                return new WP_Error('forbidden', 'Your account cannot edit orders.');
            }
            $order->set_customer_note((string) ($before['customer_note'] ?? ''));
            $order->set_status((string) $before['status'], __('Status restored by Concierge (undo).', 'concierge'));
            $order->save();
            return true;
        });
    }

    public static function available(): bool
    {
        return class_exists('WooCommerce') && function_exists('wc_get_product');
    }

    /** Whether the connection may see customers' personal data (names, addresses, emails). */
    public static function can_see_customers(): bool
    {
        $connection = Connection::current();
        return $connection === null || $connection->allows('woocommerce:customers');
    }

    // ── Undo: products, variations and coupons are posts with meta and terms ────────────

    /** @return array<string,mixed>|null */
    public static function snapshot(string $id): ?array
    {
        $post = get_post((int) $id);
        if (!$post) {
            return null;
        }
        $meta = [];
        foreach (get_post_meta($post->ID) as $key => $values) {
            if (!in_array($key, self::VOLATILE_META, true)) {
                $meta[$key] = maybe_unserialize($values[0] ?? '');
            }
        }
        ksort($meta);
        $terms = [];
        foreach (get_object_taxonomies($post->post_type) as $taxonomy) {
            $ids = wp_get_object_terms($post->ID, $taxonomy, ['fields' => 'ids']);
            if (!is_wp_error($ids)) {
                sort($ids);
                $terms[$taxonomy] = array_map('intval', $ids);
            }
        }
        return [
            'fields' => [
                'post_title' => $post->post_title,
                'post_content' => $post->post_content,
                'post_excerpt' => $post->post_excerpt,
                'post_status' => $post->post_status,
                'post_name' => $post->post_name,
                'post_parent' => (int) $post->post_parent,
                'menu_order' => (int) $post->menu_order,
            ],
            'meta' => $meta,
            'terms' => $terms,
        ];
    }

    public static function restore(string $id, mixed $before): bool|WP_Error
    {
        $post_id = (int) $id;
        $post = get_post($post_id);
        if (!current_user_can($post && $post->post_type === 'shop_coupon' ? 'edit_shop_coupons' : 'edit_products')) {
            return new WP_Error('forbidden', 'Your account cannot edit products.');
        }
        if ($before === null) {
            // It was created: undoing removes it (to the trash, recoverable).
            if ($post && $post->post_status !== 'trash') {
                wp_trash_post($post_id);
            }
            return true;
        }
        if (!$post || !is_array($before)) {
            return new WP_Error('not_found', 'The item was deleted permanently and cannot be restored.');
        }
        $updated = wp_update_post(wp_slash(['ID' => $post_id] + (array) $before['fields']), true);
        if (is_wp_error($updated)) {
            return $updated;
        }
        $old = (array) $before['meta'];
        foreach (array_keys(get_post_meta($post_id)) as $key) {
            if (!array_key_exists($key, $old) && !in_array($key, self::VOLATILE_META, true)) {
                delete_post_meta($post_id, $key);
            }
        }
        foreach ($old as $key => $value) {
            update_post_meta($post_id, $key, wp_slash($value));
        }
        foreach ((array) $before['terms'] as $taxonomy => $ids) {
            wp_set_object_terms($post_id, array_map('intval', (array) $ids), $taxonomy);
        }
        self::refresh($post_id);
        return true;
    }

    /** After changing a product's data directly: caches, lookup tables, parent prices. */
    public static function refresh(int $post_id): void
    {
        clean_post_cache($post_id);
        if (!self::available()) {
            return;
        }
        wc_delete_product_transients($post_id);
        if (class_exists('WC_Cache_Helper')) {
            \WC_Cache_Helper::invalidate_cache_group('product_' . $post_id);
        }
        $product = wc_get_product($post_id);
        if ($product instanceof \WC_Product) {
            $product->save();
            if ($product->get_parent_id() > 0 && $product->is_type('variation')) {
                \WC_Product_Variable::sync($product->get_parent_id());
            }
        }
    }

    /** Records a change to a product, variation or coupon (before: snapshot taken earlier). */
    public static function record(int $post_id, ?array $before, string $summary): void
    {
        ChangeSet::record('wc_post', $post_id, $before, self::snapshot((string) $post_id), $summary);
    }

    // ── Text in and out ────────────────────────────────────────────────────────────────

    /** Product descriptions are classic HTML: Markdown in, HTML stored. */
    public static function html_in(string $text): string
    {
        $looks_like_html = (bool) preg_match('/<\/?(p|div|ul|ol|li|h[1-6]|strong|em|a|br|table)\b/i', $text);
        $html = $looks_like_html ? $text : Markdown::to_html($text);
        return current_user_can('unfiltered_html') ? $html : wp_kses_post($html);
    }

    public static function text_out(string $html): string
    {
        return trim(MarkdownWriter::from_html(wpautop($html)));
    }

    // ── Products ───────────────────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    public static function product_summary(\WC_Product $p): array
    {
        $image = (int) $p->get_image_id();
        $out = [
            'id' => $p->get_id(),
            'name' => $p->get_name(),
            'type' => $p->get_type(),
            'status' => $p->get_status(),
            'sku' => $p->get_sku(),
            'price' => $p->get_price(),
            'regular_price' => $p->get_regular_price(),
            'sale_price' => $p->get_sale_price(),
            'stock_status' => $p->get_stock_status(),
            'stock_quantity' => $p->get_manage_stock() ? $p->get_stock_quantity() : null,
            'categories' => self::term_names($p->get_category_ids(), 'product_cat'),
            'image' => $image ? (wp_get_attachment_image_url($image, 'medium') ?: null) : null,
            'permalink' => get_permalink($p->get_id()),
        ];
        if ($p instanceof \WC_Product_Variable) {
            $out['variations'] = count($p->get_children());
            $out['price_range'] = [
                'min' => $p->get_variation_price('min'),
                'max' => $p->get_variation_price('max'),
            ];
        }
        if ($p->is_type('variation')) {
            $out['parent_id'] = $p->get_parent_id();
            $out['attributes'] = $p->get_attributes();
        }
        return $out;
    }

    /** @return array<string,mixed> */
    public static function product_full(\WC_Product $p): array
    {
        $out = self::product_summary($p);
        $out += [
            'description' => self::text_out($p->get_description()),
            'short_description' => self::text_out($p->get_short_description()),
            'featured' => $p->get_featured(),
            'catalog_visibility' => $p->get_catalog_visibility(),
            'on_sale' => $p->is_on_sale(),
            'date_on_sale_from' => $p->get_date_on_sale_from()?->date('Y-m-d'),
            'date_on_sale_to' => $p->get_date_on_sale_to()?->date('Y-m-d'),
            'tax_status' => $p->get_tax_status(),
            'tax_class' => $p->get_tax_class(),
            'manage_stock' => $p->get_manage_stock(),
            'backorders' => $p->get_backorders(),
            'low_stock_amount' => $p->get_low_stock_amount(),
            'sold_individually' => $p->get_sold_individually(),
            'weight' => $p->get_weight(),
            'dimensions' => ['length' => $p->get_length(), 'width' => $p->get_width(), 'height' => $p->get_height()],
            'shipping_class' => $p->get_shipping_class(),
            'virtual' => $p->get_virtual(),
            'downloadable' => $p->get_downloadable(),
            'tags' => self::term_names($p->get_tag_ids(), 'product_tag'),
            'images' => array_values(array_filter(array_map(static fn ($id) => $id ? ['id' => (int) $id, 'url' => wp_get_attachment_image_url((int) $id, 'full') ?: '', 'alt' => (string) get_post_meta((int) $id, '_wp_attachment_image_alt', true)] : null, array_merge([(int) $p->get_image_id()], array_map('intval', $p->get_gallery_image_ids()))))),
            'attributes' => self::attributes_out($p),
            'default_attributes' => $p->get_default_attributes(),
            'upsell_ids' => $p->get_upsell_ids(),
            'cross_sell_ids' => $p->get_cross_sell_ids(),
            'purchase_note' => $p->get_purchase_note(),
            'reviews_allowed' => $p->get_reviews_allowed(),
            'menu_order' => $p->get_menu_order(),
            'total_sales' => $p->get_total_sales(),
            'average_rating' => $p->get_average_rating(),
            'review_count' => $p->get_review_count(),
            'date_created' => $p->get_date_created()?->date('c'),
            'date_modified' => $p->get_date_modified()?->date('c'),
            'edit_url' => get_edit_post_link($p->get_id(), 'raw'),
        ];
        if ($p instanceof \WC_Product_External) {
            $out['external_url'] = $p->get_product_url();
            $out['button_text'] = $p->get_button_text();
        }
        if ($p instanceof \WC_Product_Grouped) {
            $out['grouped_products'] = $p->get_children();
        }
        if ($p->is_type('variable')) {
            $out['variation_ids'] = $p->get_children();
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    public static function attributes_out(\WC_Product $p): array
    {
        $out = [];
        foreach ($p->get_attributes() as $attribute) {
            if (!$attribute instanceof \WC_Product_Attribute) {
                continue;
            }
            $options = $attribute->is_taxonomy()
                ? array_map(static fn ($t) => $t->name, $attribute->get_terms() ?: [])
                : $attribute->get_options();
            $out[] = [
                'name' => $attribute->is_taxonomy() ? wc_attribute_label($attribute->get_name()) : $attribute->get_name(),
                'slug' => $attribute->get_name(),
                'global' => $attribute->is_taxonomy(),
                'options' => array_values($options),
                'visible' => $attribute->get_visible(),
                'variation' => $attribute->get_variation(),
            ];
        }
        return $out;
    }

    /**
     * @param list<int> $ids
     * @return list<string>
     */
    private static function term_names(array $ids, string $taxonomy): array
    {
        $names = [];
        foreach ($ids as $id) {
            $term = get_term((int) $id, $taxonomy);
            if ($term instanceof \WP_Term) {
                $names[] = $term->name;
            }
        }
        return $names;
    }

    /**
     * Term ids from ids, names or slugs; names that do not exist are created.
     *
     * @param list<int|string> $values
     * @return list<int>|WP_Error
     */
    public static function term_ids(array $values, string $taxonomy): array|WP_Error
    {
        $ids = [];
        foreach ($values as $value) {
            if (is_int($value) || ctype_digit((string) $value)) {
                $term = get_term((int) $value, $taxonomy);
                if (!$term instanceof \WP_Term) {
                    return new WP_Error('invalid_term', sprintf('No %s with id %d.', $taxonomy, (int) $value), ['status' => 400]);
                }
                $ids[] = $term->term_id;
                continue;
            }
            $value = trim((string) $value);
            $term = get_term_by('name', $value, $taxonomy) ?: get_term_by('slug', sanitize_title($value), $taxonomy);
            if (!$term instanceof \WP_Term) {
                if (!current_user_can(get_taxonomy($taxonomy)->cap->edit_terms ?? 'manage_product_terms')) {
                    return new WP_Error('forbidden', sprintf('"%s" does not exist and your account cannot create it.', $value), ['status' => 403]);
                }
                $created = wp_insert_term($value, $taxonomy);
                if (is_wp_error($created)) {
                    return $created;
                }
                $ids[] = (int) $created['term_id'];
                continue;
            }
            $ids[] = $term->term_id;
        }
        return array_values(array_unique($ids));
    }

    /** An attachment id from an id or a URL (downloaded into the media library). */
    public static function image_id(int|string $value, int $parent): int|WP_Error
    {
        if (is_int($value) || ctype_digit((string) $value)) {
            $id = (int) $value;
            return wp_attachment_is_image($id) ? $id : new WP_Error('invalid_image', sprintf('Media %d is not an image.', $id), ['status' => 400]);
        }
        return Media::sideload((string) $value, $parent);
    }

    /**
     * Attributes from [{name, options, visible, variation}]. A name matching a global
     * attribute (Products → Attributes) uses it and its terms; other names stay local.
     *
     * @param list<array<string,mixed>> $input
     * @return list<\WC_Product_Attribute>|WP_Error
     */
    public static function attributes_in(array $input): array|WP_Error
    {
        $out = [];
        foreach ($input as $i => $row) {
            $name = trim((string) ($row['name'] ?? ''));
            $options = array_values(array_filter(array_map(static fn ($o) => trim((string) $o), (array) ($row['options'] ?? [])), static fn (string $o): bool => $o !== ''));
            if ($name === '' || $options === []) {
                return new WP_Error('invalid_attribute', sprintf('Attribute %d needs a name and at least one option.', $i + 1), ['status' => 400]);
            }
            $attribute = new \WC_Product_Attribute();
            $taxonomy_id = wc_attribute_taxonomy_id_by_name($name);
            if ($taxonomy_id) {
                $taxonomy = wc_attribute_taxonomy_name_by_id($taxonomy_id);
                $terms = self::term_ids($options, $taxonomy);
                if (is_wp_error($terms)) {
                    return $terms;
                }
                $attribute->set_id($taxonomy_id);
                $attribute->set_name($taxonomy);
                $attribute->set_options($terms);
            } else {
                $attribute->set_id(0);
                $attribute->set_name($name);
                $attribute->set_options($options);
            }
            $attribute->set_position($i);
            $attribute->set_visible((bool) ($row['visible'] ?? true));
            $attribute->set_variation((bool) ($row['variation'] ?? false));
            $out[] = $attribute;
        }
        return $out;
    }

    /**
     * Applies the writable fields of the product tools to a product (not saved).
     *
     * @param array<string,mixed> $in
     */
    public static function apply(\WC_Product $p, array $in): bool|WP_Error
    {
        try {
            $simple = [
                'name' => 'set_name', 'status' => 'set_status', 'featured' => 'set_featured',
                'catalog_visibility' => 'set_catalog_visibility', 'sku' => 'set_sku',
                'regular_price' => 'set_regular_price', 'sale_price' => 'set_sale_price',
                'date_on_sale_from' => 'set_date_on_sale_from', 'date_on_sale_to' => 'set_date_on_sale_to',
                'tax_status' => 'set_tax_status', 'tax_class' => 'set_tax_class',
                'manage_stock' => 'set_manage_stock', 'stock_quantity' => 'set_stock_quantity',
                'stock_status' => 'set_stock_status', 'backorders' => 'set_backorders',
                'low_stock_amount' => 'set_low_stock_amount', 'sold_individually' => 'set_sold_individually',
                'weight' => 'set_weight', 'virtual' => 'set_virtual', 'downloadable' => 'set_downloadable',
                'upsell_ids' => 'set_upsell_ids', 'cross_sell_ids' => 'set_cross_sell_ids',
                'purchase_note' => 'set_purchase_note', 'menu_order' => 'set_menu_order',
                'reviews_allowed' => 'set_reviews_allowed', 'default_attributes' => 'set_default_attributes',
            ];
            foreach ($simple as $key => $setter) {
                if (array_key_exists($key, $in)) {
                    $value = $in[$key];
                    if (in_array($key, ['regular_price', 'sale_price'], true)) {
                        $value = $value === null || $value === '' ? '' : wc_format_decimal((string) $value);
                    }
                    $p->{$setter}($value);
                }
            }
            if (isset($in['dimensions']) && is_array($in['dimensions'])) {
                foreach (['length', 'width', 'height'] as $d) {
                    if (array_key_exists($d, $in['dimensions'])) {
                        $p->{'set_' . $d}((string) $in['dimensions'][$d]);
                    }
                }
            }
            if (array_key_exists('description', $in)) {
                $p->set_description(self::html_in((string) $in['description']));
            }
            if (array_key_exists('short_description', $in)) {
                $p->set_short_description(self::html_in((string) $in['short_description']));
            }
            foreach (['categories' => ['product_cat', 'set_category_ids'], 'tags' => ['product_tag', 'set_tag_ids']] as $key => [$taxonomy, $setter]) {
                if (isset($in[$key])) {
                    $ids = self::term_ids((array) $in[$key], $taxonomy);
                    if (is_wp_error($ids)) {
                        return $ids;
                    }
                    $p->{$setter}($ids);
                }
            }
            if (array_key_exists('shipping_class', $in)) {
                $class = (string) $in['shipping_class'];
                $term = $class === '' ? null : get_term_by('slug', sanitize_title($class), 'product_shipping_class');
                if ($class !== '' && !$term instanceof \WP_Term) {
                    return new WP_Error('invalid_shipping_class', sprintf('No shipping class "%s".', $class), ['status' => 400]);
                }
                $p->set_shipping_class_id($term instanceof \WP_Term ? $term->term_id : 0);
            }
            if (array_key_exists('image', $in)) {
                $image = $in['image'] === null || $in['image'] === '' || $in['image'] === 0 ? 0 : self::image_id($in['image'], $p->get_id());
                if (is_wp_error($image)) {
                    return $image;
                }
                $p->set_image_id($image);
            }
            if (isset($in['gallery'])) {
                $gallery = [];
                foreach ((array) $in['gallery'] as $item) {
                    $image = self::image_id($item, $p->get_id());
                    if (is_wp_error($image)) {
                        return $image;
                    }
                    $gallery[] = $image;
                }
                $p->set_gallery_image_ids($gallery);
            }
            if (isset($in['attributes']) && !$p->is_type('variation')) {
                $attributes = self::attributes_in((array) $in['attributes']);
                if (is_wp_error($attributes)) {
                    return $attributes;
                }
                $p->set_attributes($attributes);
            }
            if ($p instanceof \WC_Product_External) {
                if (isset($in['external_url'])) {
                    $p->set_product_url(esc_url_raw((string) $in['external_url']));
                }
                if (isset($in['button_text'])) {
                    $p->set_button_text((string) $in['button_text']);
                }
            }
            if ($p instanceof \WC_Product_Grouped && isset($in['grouped_products'])) {
                $p->set_children(array_map('intval', (array) $in['grouped_products']));
            }
        } catch (\WC_Data_Exception $e) {
            return new WP_Error($e->getErrorCode(), $e->getMessage(), ['status' => 400]);
        }
        return true;
    }

    /**
     * Variation attributes: {"Color": "Blue"} → {"pa_color": "blue"} or {"color": "Blue"}.
     *
     * @param array<string,mixed> $values
     * @return array<string,string>|WP_Error
     */
    public static function variation_attributes(\WC_Product $parent, array $values): array|WP_Error
    {
        $out = [];
        $known = [];
        foreach ($parent->get_attributes() as $attribute) {
            if ($attribute instanceof \WC_Product_Attribute && $attribute->get_variation()) {
                $label = $attribute->is_taxonomy() ? wc_attribute_label($attribute->get_name()) : $attribute->get_name();
                $known[strtolower($label)] = $attribute;
                $known[strtolower($attribute->get_name())] = $attribute;
            }
        }
        foreach ($values as $name => $value) {
            $attribute = $known[strtolower((string) $name)] ?? null;
            if (!$attribute) {
                return new WP_Error('invalid_attribute', sprintf('"%s" is not a variation attribute of this product. Variation attributes: %s.', $name, implode(', ', array_unique(array_map(static fn ($a) => $a->get_name(), $known)))), ['status' => 400]);
            }
            $value = (string) $value;
            if ($value === '' || $value === '*') {
                $out[sanitize_title($attribute->get_name())] = ''; // "any"
                continue;
            }
            if ($attribute->is_taxonomy()) {
                $term = get_term_by('name', $value, $attribute->get_name()) ?: get_term_by('slug', sanitize_title($value), $attribute->get_name());
                if (!$term instanceof \WP_Term || !in_array($term->term_id, $attribute->get_options(), true)) {
                    return new WP_Error('invalid_attribute', sprintf('"%s" is not an option of %s.', $value, $name), ['status' => 400]);
                }
                $out[$attribute->get_name()] = $term->slug;
            } else {
                $match = null;
                foreach ($attribute->get_options() as $option) {
                    if (strcasecmp((string) $option, $value) === 0) {
                        $match = (string) $option;
                    }
                }
                if ($match === null) {
                    return new WP_Error('invalid_attribute', sprintf('"%s" is not an option of %s (%s).', $value, $name, implode(', ', $attribute->get_options())), ['status' => 400]);
                }
                $out[sanitize_title($attribute->get_name())] = $match;
            }
        }
        return $out;
    }

    // ── Orders ─────────────────────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    public static function order_summary(\WC_Order $o): array
    {
        $out = [
            'id' => $o->get_id(),
            'number' => $o->get_order_number(),
            'status' => $o->get_status(),
            'date_created' => $o->get_date_created()?->date('c'),
            'total' => $o->get_total(),
            'currency' => $o->get_currency(),
            'items' => $o->get_item_count(),
            'payment_method' => $o->get_payment_method_title(),
            'customer_id' => $o->get_customer_id(),
        ];
        if (self::can_see_customers()) {
            $out['customer'] = trim($o->get_formatted_billing_full_name()) ?: $o->get_billing_company();
            $out['email'] = $o->get_billing_email();
        }
        return $out;
    }

    /** @return array<string,mixed> */
    public static function order_full(\WC_Order $o): array
    {
        $out = self::order_summary($o);
        $items = [];
        foreach ($o->get_items() as $item) {
            if (!$item instanceof \WC_Order_Item_Product) {
                continue;
            }
            $product = $item->get_product();
            $meta = [];
            foreach ($item->get_formatted_meta_data() as $m) {
                $meta[wp_strip_all_tags((string) $m->display_key)] = wp_strip_all_tags((string) $m->display_value);
            }
            $items[] = [
                'item_id' => $item->get_id(),
                'name' => $item->get_name(),
                'product_id' => $item->get_product_id(),
                'variation_id' => $item->get_variation_id(),
                'sku' => $product ? $product->get_sku() : '',
                'quantity' => $item->get_quantity(),
                'subtotal' => $item->get_subtotal(),
                'total' => $item->get_total(),
                'tax' => $item->get_total_tax(),
                'meta' => $meta,
            ];
        }
        $out += [
            'date_paid' => $o->get_date_paid()?->date('c'),
            'date_completed' => $o->get_date_completed()?->date('c'),
            'line_items' => $items,
            'subtotal' => $o->get_subtotal(),
            'discount_total' => $o->get_discount_total(),
            'shipping_total' => $o->get_shipping_total(),
            'total_tax' => $o->get_total_tax(),
            'total_refunded' => $o->get_total_refunded(),
            'coupons' => $o->get_coupon_codes(),
            'shipping_methods' => array_values(array_map(static fn ($s) => $s->get_name(), $o->get_shipping_methods())),
            'fees' => array_values(array_map(static fn ($f) => ['name' => $f->get_name(), 'total' => $f->get_total()], $o->get_fees())),
            'created_via' => $o->get_created_via(),
            'edit_url' => $o->get_edit_order_url(),
        ];
        if (self::can_see_customers()) {
            $out['billing'] = $o->get_address('billing');
            $out['shipping'] = $o->get_address('shipping');
            $out['customer_note'] = $o->get_customer_note();
        } else {
            $out['customer_details'] = 'Hidden: names, addresses and emails need the woocommerce:customers permission.';
        }
        $notes = [];
        foreach (wc_get_order_notes(['order_id' => $o->get_id(), 'limit' => 30]) as $note) {
            $notes[] = [
                'date' => $note->date_created instanceof \WC_DateTime ? $note->date_created->date('c') : null,
                'content' => wp_strip_all_tags((string) $note->content),
                'to_customer' => (bool) $note->customer_note,
                'by' => (string) $note->added_by,
            ];
        }
        $out['notes'] = $notes;
        return $out;
    }

    // ── Coupons ────────────────────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    public static function coupon_out(\WC_Coupon $c): array
    {
        return [
            'id' => $c->get_id(),
            'code' => $c->get_code(),
            'status' => get_post_status($c->get_id()),
            'discount_type' => $c->get_discount_type(),
            'amount' => $c->get_amount(),
            'description' => $c->get_description(),
            'date_expires' => $c->get_date_expires()?->date('Y-m-d'),
            'usage_count' => $c->get_usage_count(),
            'usage_limit' => $c->get_usage_limit() ?: null,
            'usage_limit_per_user' => $c->get_usage_limit_per_user() ?: null,
            'individual_use' => $c->get_individual_use(),
            'free_shipping' => $c->get_free_shipping(),
            'exclude_sale_items' => $c->get_exclude_sale_items(),
            'minimum_amount' => $c->get_minimum_amount() ?: null,
            'maximum_amount' => $c->get_maximum_amount() ?: null,
            'product_ids' => $c->get_product_ids(),
            'excluded_product_ids' => $c->get_excluded_product_ids(),
            'product_categories' => $c->get_product_categories(),
            'excluded_product_categories' => $c->get_excluded_product_categories(),
            'email_restrictions' => self::can_see_customers() ? $c->get_email_restrictions() : (count($c->get_email_restrictions()) . ' (hidden)'),
        ];
    }
}
