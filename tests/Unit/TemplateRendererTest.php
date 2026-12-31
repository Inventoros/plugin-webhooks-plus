<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Tests\Unit;

use Inventoros\Plugins\WebhooksPlus\Payload\TemplateException;
use Inventoros\Plugins\WebhooksPlus\Payload\TemplateRenderer;
use PHPUnit\Framework\TestCase;

final class TemplateRendererTest extends TestCase
{
    private const PAYLOAD = [
        'id' => 'wh_1',
        'event' => 'order.created',
        'timestamp' => '2026-10-05T10:00:00+00:00',
        'data' => [
            'order' => [
                'order_number' => 'ORD-1',
                'total' => '141.78',
                'customer_email' => 'buyer@example.com',
                'items' => [
                    ['sku' => 'WID-001', 'quantity' => 3, 'unit_price' => '12.50'],
                    ['sku' => 'GAD-002', 'quantity' => 1, 'unit_price' => '80.00'],
                ],
            ],
        ],
    ];

    /**
     * @param  array<mixed>  $payload
     * @return array<mixed>
     */
    private function map(mixed $template, array $payload = self::PAYLOAD): array
    {
        return json_decode(TemplateRenderer::render('map', ['template' => $template], $payload), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_fields_mode_keeps_only_the_listed_paths_with_their_nesting(): void
    {
        $body = TemplateRenderer::render('fields', ['fields' => ['id', 'data.order.order_number', 'data.order.items.*.sku', 'data.order.nope']], self::PAYLOAD);

        $this->assertSame([
            'id' => 'wh_1',
            'data' => ['order' => [
                'order_number' => 'ORD-1',
                'items' => [['sku' => 'WID-001'], ['sku' => 'GAD-002']],
            ]],
        ], json_decode($body, true));
        $this->assertStringNotContainsString('buyer@example.com', $body);
    }

    public function test_map_mode_keeps_types_for_whole_placeholders_and_interpolates_text(): void
    {
        $out = $this->map([
            'ref' => '{{ data.order.order_number }}',
            'amount' => '{{ data.order.total | float }}',
            'lines' => '{{ data.order.items }}',
            'skus' => '{{ data.order.items.*.sku }}',
            'summary' => 'Order {{ data.order.order_number }} for {{ data.order.total }}',
            'count' => '{{ data.order.items | count }}',
            'fixed' => ['source' => 'inventoros', 'n' => 1],
        ]);

        $this->assertSame('ORD-1', $out['ref']);
        $this->assertSame(141.78, $out['amount']);
        $this->assertSame(self::PAYLOAD['data']['order']['items'], $out['lines']);
        $this->assertSame(['WID-001', 'GAD-002'], $out['skus']);
        $this->assertSame('Order ORD-1 for 141.78', $out['summary']);
        $this->assertSame(2, $out['count']);
        $this->assertSame(['source' => 'inventoros', 'n' => 1], $out['fixed']);
    }

    public function test_missing_fields_become_null_or_the_default(): void
    {
        $out = $this->map([
            'warehouse' => '{{ data.order.warehouse }}',
            'channel' => '{{ data.order.channel | default:"web" }}',
            'note' => 'Note: {{ data.order.note }}.',
            'first_missing' => '{{ data.order.items.*.nope | first }}',
        ]);

        $this->assertNull($out['warehouse']);
        $this->assertSame('web', $out['channel']);
        $this->assertSame('Note: .', $out['note']);
        $this->assertNull($out['first_missing']);
    }

    public function test_payload_text_cannot_break_out_of_its_string_or_add_keys(): void
    {
        $payload = self::PAYLOAD;
        $payload['data']['order']['order_number'] = 'X", "admin": true, "y": "';
        $payload['data']['order']['customer_email'] = "evil\"}\n{\"injected\":1";

        $body = TemplateRenderer::render('map', ['template' => [
            'ref' => 'Order {{ data.order.order_number }}',
            'email' => '{{ data.order.customer_email }}',
        ]], $payload);
        $out = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(['ref', 'email'], array_keys($out));
        $this->assertSame('Order X", "admin": true, "y": "', $out['ref']);
        $this->assertSame("evil\"}\n{\"injected\":1", $out['email']);
    }

    public function test_placeholders_inside_payload_values_are_not_evaluated(): void
    {
        $payload = self::PAYLOAD;
        $payload['data']['order']['order_number'] = '{{ data.order.customer_email }}';

        $out = $this->map(['ref' => '{{ data.order.order_number }}', 'text' => 'Ref {{ data.order.order_number }}'], $payload);

        $this->assertSame('{{ data.order.customer_email }}', $out['ref']);
        $this->assertSame('Ref {{ data.order.customer_email }}', $out['text']);
    }

    public function test_expressions_are_paths_and_whitelisted_filters_only(): void
    {
        foreach ([
            "{{ system('id') }}",
            '{{ data.order | raw }}',
            '{{ data.order.total | default }}',
            '{{ data.order.total | default:abc }}',
            '{{ _ENV.APP_KEY }}x{{ constant("PHP_VERSION") }}',
            '{{ }}',
        ] as $expression) {
            $this->assertNotSame([], TemplateRenderer::errors('map', ['template' => ['x' => $expression]]), $expression);
        }

        $this->expectException(TemplateException::class);
        TemplateRenderer::render('map', ['template' => ['x' => '{{ data.order | exec:"ls" }}']], self::PAYLOAD);
    }

    public function test_filter_arguments_must_have_the_documented_type_and_arity(): void
    {
        foreach (['round:"abc"', 'round:1.5', 'round:-1', 'round:11', 'join:false', 'upper:"ignored"'] as $filter) {
            $this->assertNotSame([], TemplateRenderer::errors('map', ['template' => '{{ data.order.total | '.$filter.' }}']), $filter);
        }
        $this->assertSame(['old' => 142.0], $this->map(['old' => '{{ data.order.total | round:"abc" }}']));
        $this->assertSame(['amount' => 141.8, 'items' => 'WID-001|GAD-002'], $this->map([
            'amount' => '{{ data.order.total | round:1 }}',
            'items' => '{{ data.order.items.*.sku | join:"|" }}',
        ]));
    }

    public function test_the_envelope_variables_are_ordinary_paths(): void
    {
        $out = $this->map(['id' => '{{ id }}', 'event' => '{{ event | upper }}', 'at' => '{{ timestamp }}']);

        $this->assertSame(['id' => 'wh_1', 'event' => 'ORDER.CREATED', 'at' => '2026-10-05T10:00:00+00:00'], $out);
    }

    public function test_size_and_depth_limits(): void
    {
        $deep = 'x';
        for ($i = 0; $i < 15; $i++) {
            $deep = ['n' => $deep];
        }
        $this->assertNotSame([], TemplateRenderer::errors('map', ['template' => $deep]));
        $this->assertNotSame([], TemplateRenderer::errors('map', ['template' => array_fill(0, 2100, 1)]));
        $this->assertNotSame([], TemplateRenderer::errors('fields', ['fields' => []]));
        $this->assertNotSame([], TemplateRenderer::errors('fields', ['fields' => ['data.$x']]));
        $this->assertNotSame([], TemplateRenderer::errors('jinja', ['template' => []]));

        $payload = ['big' => str_repeat('a', 600000)];
        $this->expectException(TemplateException::class);
        TemplateRenderer::render('map', ['template' => ['a' => '{{ big }}', 'b' => '{{ big }}']], $payload);
    }

    public function test_filters(): void
    {
        $out = $this->map([
            'lower' => '{{ data.order.order_number | lower }}',
            'int' => '{{ data.order.total | int }}',
            'round' => '{{ data.order.total | float | round:0 }}',
            'joined' => '{{ data.order.items.*.sku | join:"," }}',
            'last' => '{{ data.order.items.*.sku | last }}',
            'json' => '{{ data.order.items.0 | json }}',
            'bool' => '{{ data.order.total | bool }}',
            'pipe_in_arg' => '{{ data.order.items.*.sku | join:" | " }}',
        ]);

        $this->assertSame('ord-1', $out['lower']);
        $this->assertSame(141, $out['int']);
        $this->assertSame(142.0, $out['round']);
        $this->assertSame('WID-001,GAD-002', $out['joined']);
        $this->assertSame('GAD-002', $out['last']);
        $this->assertSame('{"sku":"WID-001","quantity":3,"unit_price":"12.50"}', $out['json']);
        $this->assertTrue($out['bool']);
        $this->assertSame('WID-001 | GAD-002', $out['pipe_in_arg']);
    }
}
