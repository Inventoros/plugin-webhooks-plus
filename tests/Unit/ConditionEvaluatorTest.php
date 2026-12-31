<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Tests\Unit;

use Inventoros\Plugins\WebhooksPlus\Payload\ConditionEvaluator;
use Inventoros\Plugins\WebhooksPlus\Payload\PayloadPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConditionEvaluatorTest extends TestCase
{
    private const PAYLOAD = [
        'id' => 'wh_1',
        'event' => 'order.created',
        'data' => [
            'order' => [
                'status' => 'processing',
                'total' => '141.78',
                'source' => null,
                'paid' => true,
                'tags' => ['rush', 'b2b'],
                'items' => [
                    ['sku' => 'WID-001', 'quantity' => 3, 'warehouse_id' => 1],
                    ['sku' => 'GAD-002', 'quantity' => 1, 'warehouse_id' => 2],
                ],
            ],
        ],
    ];

    /**
     * @return array<string, array{0: array<string, mixed>, 1: bool}>
     */
    public static function conditions(): array
    {
        return [
            'eq string' => [['path' => 'data.order.status', 'operator' => 'eq', 'value' => 'processing'], true],
            'eq is case sensitive' => [['path' => 'data.order.status', 'operator' => 'eq', 'value' => 'Processing'], false],
            'eq money string as number' => [['path' => 'data.order.total', 'operator' => 'eq', 'value' => 141.78], true],
            'neq' => [['path' => 'data.order.status', 'operator' => 'neq', 'value' => 'cancelled'], true],
            'gt money' => [['path' => 'data.order.total', 'operator' => 'gt', 'value' => 100], true],
            'gt fails' => [['path' => 'data.order.total', 'operator' => 'gt', 'value' => 500], false],
            'lte' => [['path' => 'data.order.total', 'operator' => 'lte', 'value' => '141.78'], true],
            'gt on text never matches' => [['path' => 'data.order.status', 'operator' => 'gt', 'value' => 1], false],
            'in' => [['path' => 'data.order.status', 'operator' => 'in', 'value' => ['pending', 'processing']], true],
            'not_in' => [['path' => 'data.order.status', 'operator' => 'not_in', 'value' => ['pending', 'processing']], false],
            'wildcard any item matches' => [['path' => 'data.order.items.*.warehouse_id', 'operator' => 'eq', 'value' => 2], true],
            'wildcard no item matches' => [['path' => 'data.order.items.*.warehouse_id', 'operator' => 'eq', 'value' => 3], false],
            'wildcard neq means none equal' => [['path' => 'data.order.items.*.warehouse_id', 'operator' => 'neq', 'value' => 2], false],
            'wildcard gt any' => [['path' => 'data.order.items.*.quantity', 'operator' => 'gt', 'value' => 2], true],
            'contains in list' => [['path' => 'data.order.tags', 'operator' => 'contains', 'value' => 'rush'], true],
            'contains in text' => [['path' => 'data.order.items.0.sku', 'operator' => 'contains', 'value' => 'WID'], true],
            'not_contains' => [['path' => 'data.order.tags', 'operator' => 'not_contains', 'value' => 'retail'], true],
            'starts_with' => [['path' => 'data.order.items.1.sku', 'operator' => 'starts_with', 'value' => 'GAD-'], true],
            'bool eq' => [['path' => 'data.order.paid', 'operator' => 'eq', 'value' => true], true],
            'bool is not the number 1' => [['path' => 'data.order.paid', 'operator' => 'gt', 'value' => 0], false],
            'exists' => [['path' => 'data.order.status', 'operator' => 'exists'], true],
            'null does not exist' => [['path' => 'data.order.source', 'operator' => 'exists'], false],
            'missing field is missing' => [['path' => 'data.order.warehouse', 'operator' => 'missing'], true],
            'eq null' => [['path' => 'data.order.source', 'operator' => 'eq', 'value' => null], true],
            'missing field never equals' => [['path' => 'data.order.nope', 'operator' => 'eq', 'value' => ''], false],
            'missing field is neq anything' => [['path' => 'data.order.nope', 'operator' => 'neq', 'value' => 'x'], true],
            'unknown operator fails closed' => [['path' => 'data.order.status', 'operator' => 'regex', 'value' => '.*'], false],
            'invalid path fails closed' => [['path' => 'data..order', 'operator' => 'exists'], false],
        ];
    }

    #[DataProvider('conditions')]
    public function test_condition(array $condition, bool $expected): void
    {
        $this->assertSame($expected, ConditionEvaluator::holds($condition, self::PAYLOAD));
    }

    public function test_large_integer_identifiers_remain_distinct_in_numeric_conditions(): void
    {
        $payload = ['id' => '9007199254740993'];
        $condition = ['path' => 'id', 'value' => '9007199254740992'];
        $this->assertFalse(ConditionEvaluator::holds($condition + ['operator' => 'eq'], $payload));
        $this->assertTrue(ConditionEvaluator::holds($condition + ['operator' => 'gt'], $payload));
        $this->assertFalse(ConditionEvaluator::holds(['path' => 'id', 'operator' => 'in', 'value' => [9007199254740992]], $payload));
    }

    public function test_all_needs_every_condition_and_any_needs_one(): void
    {
        $conditions = [
            ['path' => 'data.order.status', 'operator' => 'eq', 'value' => 'processing'],
            ['path' => 'data.order.total', 'operator' => 'gt', 'value' => 1000],
        ];

        $this->assertFalse(ConditionEvaluator::passes($conditions, 'all', self::PAYLOAD));
        $this->assertTrue(ConditionEvaluator::passes($conditions, 'any', self::PAYLOAD));
        $this->assertTrue(ConditionEvaluator::passes([], 'all', self::PAYLOAD));
    }

    public function test_validation_rejects_bad_conditions(): void
    {
        $this->assertSame([], ConditionEvaluator::errors([
            ['path' => 'data.order.items.*.sku', 'operator' => 'in', 'value' => ['A', 'B']],
            ['path' => 'event', 'operator' => 'exists'],
        ]));

        $this->assertArrayHasKey('conditions.0.path', ConditionEvaluator::errors([['path' => 'data.$where', 'operator' => 'eq', 'value' => 1]]));
        $this->assertArrayHasKey('conditions.0.operator', ConditionEvaluator::errors([['path' => 'data', 'operator' => 'eval', 'value' => 1]]));
        $this->assertArrayHasKey('conditions.0.value', ConditionEvaluator::errors([['path' => 'data', 'operator' => 'gt', 'value' => 'ten']]));
        $this->assertArrayHasKey('conditions.0.value', ConditionEvaluator::errors([['path' => 'data', 'operator' => 'in', 'value' => 'x']]));
        $this->assertArrayHasKey('conditions.0.value', ConditionEvaluator::errors([['path' => 'data', 'operator' => 'eq', 'value' => ['nested' => 1]]]));
        $this->assertArrayHasKey('conditions', ConditionEvaluator::errors(array_fill(0, 21, ['path' => 'event', 'operator' => 'exists'])));
        $this->assertArrayHasKey('conditions', ConditionEvaluator::errors('not a list'));
    }

    public function test_paths_are_plain_keys_only(): void
    {
        $this->assertTrue(PayloadPath::isValid('data.order.items.*.sku'));
        $this->assertFalse(PayloadPath::isValid('data.order[0]'));
        $this->assertFalse(PayloadPath::isValid('data.order.sku()'));
        $this->assertFalse(PayloadPath::isValid(str_repeat('a.', 13).'b'));
        $this->assertSame([1, 2], PayloadPath::values(self::PAYLOAD, 'data.order.items.*.warehouse_id'));
        $this->assertSame([], PayloadPath::values(self::PAYLOAD, 'data.order.missing.*'));
    }
}
