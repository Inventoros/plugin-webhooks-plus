<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Delivery;

use Illuminate\Support\Str;

/**
 * Made-up payloads in the shape core sends, for test fires and template
 * previews. No organization data is read: every value is fictional.
 */
final class SamplePayloads
{
    /**
     * A full envelope, as core builds it, marked "test": true.
     *
     * @return array<string, mixed>
     */
    public static function envelope(string $event, int $organizationId): array
    {
        return [
            'id' => 'wh_test_'.Str::random(19),
            'event' => $event,
            'timestamp' => now()->toIso8601String(),
            'organization_id' => $organizationId,
            'test' => true,
            'data' => self::data($event),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function data(string $event): array
    {
        $resource = explode('.', $event)[0];
        $now = now()->toIso8601String();
        $user = ['id' => 1, 'name' => 'Sample User', 'email' => 'user@example.com'];

        $items = [
            ['id' => 501, 'product_id' => 101, 'product_name' => 'Sample Widget', 'sku' => 'WID-001', 'quantity' => 3, 'unit_price' => '12.50', 'subtotal' => '37.50', 'total' => '37.50', 'warehouse_id' => 1],
            ['id' => 502, 'product_id' => 102, 'product_name' => 'Sample Gadget', 'sku' => 'GAD-002', 'quantity' => 1, 'unit_price' => '80.00', 'subtotal' => '80.00', 'total' => '80.00', 'warehouse_id' => 2],
        ];

        return match ($resource) {
            'product' => ['product' => [
                'id' => 101, 'name' => 'Sample Widget', 'sku' => 'WID-001', 'price' => '12.50', 'purchase_price' => '6.00',
                'stock' => $event === 'product.out_of_stock' ? 0 : 4, 'min_stock' => 10, 'is_active' => true,
                'category_id' => 7, 'location_id' => 3, 'created_at' => $now, 'updated_at' => $now,
            ], 'user' => $user],
            'stock' => ['product' => ['id' => 101, 'name' => 'Sample Widget', 'sku' => 'WID-001', 'stock' => 14],
                'adjustment' => ['id' => 9001, 'type' => 'increase', 'quantity' => 10, 'quantity_before' => 4, 'quantity_after' => 14, 'reason' => 'Recount', 'warehouse_id' => 1],
                'user' => $user],
            'order' => ['order' => [
                'id' => 2001, 'order_number' => 'ORD-2001', 'status' => 'processing', 'approval_status' => 'approved', 'source' => 'manual',
                'customer_name' => 'Sample Customer', 'customer_email' => 'customer@example.com', 'customer_address' => '1 Example Street',
                'subtotal' => '117.50', 'tax' => '15.28', 'shipping' => '9.00', 'total' => '141.78', 'order_date' => now()->toDateString(),
                'shipped_at' => null, 'delivered_at' => null, 'created_at' => $now, 'updated_at' => $now, 'items' => $items,
            ], 'user' => $user] + ($event === 'order.status_changed' ? ['old_status' => 'pending', 'new_status' => 'processing'] : []),
            'payment' => ['payment' => ['id' => 3001, 'order_id' => 2001, 'type' => 'payment', 'method' => 'card', 'amount' => '141.78', 'currency' => 'USD', 'recorded_at' => $now],
                'order' => ['id' => 2001, 'order_number' => 'ORD-2001', 'total' => '141.78', 'balance' => '0.00'], 'user' => $user],
            'shipment' => ['shipment' => ['id' => 4001, 'order_id' => 2001, 'carrier' => 'UPS', 'service' => 'Ground', 'tracking_number' => '1Z999AA10123456784',
                'status' => $event === 'shipment.delivered' ? 'delivered' : 'created', 'created_at' => $now], 'user' => $user],
            'purchase_order' => ['purchase_order' => [
                'id' => 5001, 'po_number' => 'PO-5001', 'status' => $event === 'purchase_order.received' ? 'received' : 'ordered',
                'supplier' => ['id' => 21, 'name' => 'Sample Supplier'], 'order_date' => now()->toDateString(), 'expected_date' => now()->addWeek()->toDateString(),
                'received_date' => null, 'subtotal' => '600.00', 'tax' => '0.00', 'shipping' => '25.00', 'total' => '625.00', 'currency' => 'USD',
                'created_at' => $now, 'updated_at' => $now,
                'items' => [['id' => 601, 'product_id' => 101, 'product_name' => 'Sample Widget', 'sku' => 'WID-001', 'quantity_ordered' => 100, 'quantity_received' => 0, 'unit_cost' => '6.00', 'subtotal' => '600.00', 'total' => '600.00']],
            ], 'user' => $user],
            'customer' => ['customer' => ['id' => 301, 'name' => 'Sample Customer', 'code' => 'CUST-301', 'company_name' => 'Example Ltd', 'contact_name' => 'Alex Example',
                'email' => 'customer@example.com', 'phone' => '+1 555 0100', 'currency' => 'USD', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now, 'deleted_at' => null], 'user' => $user],
            'return' => ['return' => ['id' => 701, 'return_number' => 'RMA-701', 'order_id' => 2001, 'type' => 'refund', 'status' => $event === 'return.received' ? 'received' : 'requested',
                'reason' => 'Damaged in transit', 'refund_amount' => '12.50', 'created_at' => $now, 'updated_at' => $now,
                'items' => [['id' => 702, 'order_item_id' => 501, 'product_id' => 101, 'quantity' => 1, 'condition' => 'damaged', 'restock' => false]]], 'user' => $user],
            'transfer' => ['transfer' => ['id' => 801, 'transfer_number' => 'TR-801', 'status' => $event === 'transfer.completed' ? 'completed' : 'pending',
                'from_location_id' => 3, 'to_location_id' => 4, 'from_warehouse_id' => 1, 'to_warehouse_id' => 2, 'is_inter_warehouse' => true,
                'tracking_number' => null, 'shipped_at' => null, 'completed_at' => null, 'created_at' => $now,
                'items' => [['id' => 802, 'product_id' => 101, 'quantity' => 5]]], 'user' => $user],
            'work_order' => ['work_order' => ['id' => 901, 'work_order_number' => 'WO-901', 'status' => 'completed', 'product_id' => 103, 'quantity' => 10, 'completed_at' => $now], 'user' => $user],
            'stock_audit' => ['stock_audit' => ['id' => 951, 'audit_number' => 'AUD-951', 'status' => 'completed', 'warehouse_id' => 1, 'items_counted' => 42, 'discrepancies' => 2, 'completed_at' => $now], 'user' => $user],
            default => ['message' => 'Sample payload for '.$event, 'sample' => true],
        };
    }
}
