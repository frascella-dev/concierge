<?php

declare(strict_types=1);

namespace Concierge\Tests;

/**
 * @group integrations
 */
final class WooCommerceTest extends TestCase
{
    public function set_up(): void
    {
        parent::set_up();
        if (!class_exists('WooCommerce')) {
            $this->markTestSkipped('WooCommerce is not loaded (bin/test-integrations).');
        }
    }

    private function order(int $product_id, int $qty = 2, string $status = 'processing'): \WC_Order
    {
        $order = wc_create_order(['customer_id' => self::$admin]);
        $order->add_product(wc_get_product($product_id), $qty);
        $order->set_billing_first_name('Ada');
        $order->set_billing_last_name('Lovelace');
        $order->set_billing_email('ada@example.org');
        $order->calculate_totals();
        $order->set_status($status);
        $order->save();
        return $order;
    }

    public function test_store_info(): void
    {
        $info = $this->ok('wc_store_info');
        $this->assertSame(get_woocommerce_currency(), $info['currency']);
        $this->assertArrayHasKey('order_storage', $info);
    }

    public function test_product_create_update_and_undo(): void
    {
        $created = $this->ok('wc_product_create', [
            'name' => 'Linen shirt',
            'regular_price' => '49.90',
            'sale_price' => 39.9,
            'sku' => 'LIN-1',
            'description' => "Soft **linen**.\n\n- breathable\n- washable",
            'categories' => ['Shirts'],
            'manage_stock' => true,
            'stock_quantity' => 12,
        ]);
        $this->assertSame('draft', $created['status']);
        $this->assertSame('39.9', $created['sale_price']);
        $this->assertSame(['Shirts'], $created['categories']);
        $this->assertStringContainsString('<strong>linen</strong>', wc_get_product($created['id'])->get_description());
        $this->assertStringContainsString('**linen**', $created['description']);

        $outcome = $this->call('wc_product_update', ['id' => $created['id'], 'regular_price' => '59', 'sale_price' => '', 'tags' => ['summer']]);
        $this->assertTrue($outcome->ok());
        $this->assertSame('59', wc_get_product($created['id'])->get_regular_price());
        $this->assertSame('', wc_get_product($created['id'])->get_sale_price());

        $this->ok('change_revert', ['log_id' => $outcome->log_id]);
        $product = wc_get_product($created['id']);
        $this->assertSame('49.90', $product->get_regular_price());
        $this->assertSame('39.9', $product->get_sale_price());
        $this->assertSame([], $product->get_tag_ids());

        $this->assertSame('product_invalid_sku', $this->error_code('wc_product_create', ['name' => 'Dup', 'sku' => 'LIN-1']));
    }

    public function test_variable_product_and_variations(): void
    {
        $product = $this->ok('wc_product_create', [
            'name' => 'Tee',
            'type' => 'variable',
            'attributes' => [['name' => 'Size', 'options' => ['S', 'M', 'L'], 'variation' => true]],
        ]);
        $saved = $this->ok('wc_variations_save', ['product_id' => $product['id'], 'variations' => [
            ['attributes' => ['Size' => 'S'], 'regular_price' => '10', 'sku' => 'TEE-S'],
            ['attributes' => ['size' => 'm'], 'regular_price' => '12'],
        ]]);
        $this->assertCount(2, $saved['created']);
        $this->assertSame('invalid_attribute', $this->error_code('wc_variations_save', ['product_id' => $product['id'], 'variations' => [['attributes' => ['Size' => 'XXL']]]]));

        $generated = $this->ok('wc_variations_save', ['product_id' => $product['id'], 'generate' => true]);
        $this->assertSame(3, $generated['variations']);

        $list = $this->ok('wc_variations_list', ['product_id' => $product['id']]);
        $this->assertCount(3, $list['items']);
        $this->assertSame('Size', $list['variation_attributes'][0]['name']);
        $parent = wc_get_product($product['id']);
        $this->assertEquals(10, (float) $parent->get_variation_price('min'));
    }

    public function test_stock_update_by_sku_and_adjust(): void
    {
        $id = $this->ok('wc_product_create', ['name' => 'Mug', 'sku' => 'MUG', 'regular_price' => '8', 'status' => 'publish'])['id'];
        $result = $this->ok('wc_stock_update', ['items' => [['sku' => 'MUG', 'quantity' => 5], ['sku' => 'NOPE', 'quantity' => 1]]]);
        $this->assertTrue($result['results'][0]['ok']);
        $this->assertFalse($result['results'][1]['ok']);
        $this->ok('wc_stock_update', ['items' => [['id' => $id, 'adjust' => -2]]]);
        $this->assertSame(3, wc_get_product($id)->get_stock_quantity());
    }

    public function test_orders_hide_customers_without_the_scope(): void
    {
        $product = $this->ok('wc_product_create', ['name' => 'Book', 'regular_price' => '20', 'status' => 'publish'])['id'];
        $order = $this->order($product);

        $full = $this->ok('wc_order_get', ['id' => $order->get_id()], 0, ['woocommerce:read', 'woocommerce:customers']);
        $this->assertSame('ada@example.org', $full['billing']['email']);
        $this->assertSame(2, $full['line_items'][0]['quantity']);

        $limited = $this->ok('wc_order_get', ['id' => $order->get_id()], 0, ['woocommerce:read']);
        $this->assertArrayNotHasKey('billing', $limited);
        $this->assertArrayNotHasKey('email', $limited);
        $this->assertStringNotContainsString('ada@example.org', (string) wp_json_encode($limited));

        $list = $this->ok('wc_orders_list', ['status' => ['processing']], 0, ['woocommerce:read']);
        $this->assertSame([$order->get_id()], array_column($list['items'], 'id'));
        $this->assertSame('insufficient_scope', $this->error_code('wc_customers_list', [], 0, ['woocommerce:read']));
    }

    public function test_order_status_change_and_undo(): void
    {
        $product = $this->ok('wc_product_create', ['name' => 'Pen', 'regular_price' => '3', 'status' => 'publish'])['id'];
        $order = $this->order($product, 1);
        $outcome = $this->call('wc_order_update', ['id' => $order->get_id(), 'status' => 'completed', 'note' => 'Shipped by courier']);
        $this->assertTrue($outcome->ok());
        $this->assertSame('completed', wc_get_order($order->get_id())->get_status());
        $this->ok('change_revert', ['log_id' => $outcome->log_id]);
        $this->assertSame('processing', wc_get_order($order->get_id())->get_status());
        $this->assertSame('invalid_status', $this->error_code('wc_order_update', ['id' => $order->get_id(), 'status' => 'teleported']));
    }

    public function test_refund_limits(): void
    {
        $product = $this->ok('wc_product_create', ['name' => 'Lamp', 'regular_price' => '30', 'status' => 'publish', 'manage_stock' => true, 'stock_quantity' => 10])['id'];
        $order = $this->order($product, 2);
        $this->assertSame('invalid_amount', $this->error_code('wc_order_refund', ['id' => $order->get_id(), 'amount' => 1000]));
        $item = array_key_first($order->get_items());
        $refund = $this->ok('wc_order_refund', ['id' => $order->get_id(), 'items' => [['item_id' => $item, 'quantity' => 1]], 'reason' => 'Broken']);
        $this->assertEquals(30, (float) $refund['amount']);
        $this->assertFalse($refund['payment_refunded']);
    }

    public function test_coupons(): void
    {
        $coupon = $this->ok('wc_coupon_save', ['code' => 'Spring10', 'discount_type' => 'percent', 'amount' => 10, 'date_expires' => '2030-01-01']);
        $this->assertSame('spring10', $coupon['code']);
        $this->assertSame('2030-01-01', $coupon['date_expires']);
        $this->assertSame('duplicate_code', $this->error_code('wc_coupon_save', ['code' => 'SPRING10']));
        $updated = $this->call('wc_coupon_save', ['id' => $coupon['id'], 'amount' => 15]);
        $this->assertSame('15', (new \WC_Coupon($coupon['id']))->get_amount());
        $this->ok('change_revert', ['log_id' => $updated->log_id]);
        $this->assertSame('10', (new \WC_Coupon($coupon['id']))->get_amount());
        $this->assertSame(['spring10'], array_column($this->ok('wc_coupons_list', ['search' => 'spring'])['items'], 'code'));
    }

    public function test_reports(): void
    {
        $product = $this->ok('wc_product_create', ['name' => 'Cap', 'regular_price' => '15', 'status' => 'publish', 'manage_stock' => true, 'stock_quantity' => 4])['id'];
        $this->order($product, 2, 'completed');
        $report = $this->ok('wc_reports', ['period' => '7d', 'low_stock_threshold' => 5]);
        $this->assertSame(1, $report['orders']);
        $this->assertSame(2, $report['items_sold']);
        $this->assertSame('Cap', $report['top_products'][0]['name']);
        $this->assertContains($product, array_column($report['low_stock'], 'id'));
    }

    public function test_draft_only_and_protection(): void
    {
        $live = $this->ok('wc_product_create', ['name' => 'Live', 'regular_price' => '5', 'status' => 'publish'])['id'];
        \Concierge\Settings::update(['draft_only' => true]);
        $this->assertSame('concierge_draft_only', $this->error_code('wc_product_update', ['id' => $live, 'name' => 'Changed']));
        $this->assertSame('draft', $this->ok('wc_product_create', ['name' => 'New', 'status' => 'publish'])['status']);
        \Concierge\Settings::update(['draft_only' => false, 'protected_posts' => [$live]]);
        $this->assertSame('concierge_protected', $this->error_code('wc_product_update', ['id' => $live, 'name' => 'Changed']));
    }
}
