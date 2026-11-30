<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Tests\Unit;

use Inventoros\Plugins\WebhooksPlus\Delivery\HeaderPolicy;
use Inventoros\Plugins\WebhooksPlus\Delivery\SignatureV2;
use PHPUnit\Framework\TestCase;

final class SignatureAndHeaderPolicyTest extends TestCase
{
    private const SECRET = 'whsec_test';

    private const BODY = '{"id":"wh_1","event":"order.created"}';

    public function test_the_core_format_verifies_with_its_timestamp_header(): void
    {
        $signature = hash_hmac('sha256', '1800000000.'.self::BODY, self::SECRET);

        $this->assertTrue(SignatureV2::verify(self::BODY, $signature, self::SECRET, 1_800_000_299, timestampHeader: '1800000000'));
        $this->assertFalse(SignatureV2::verify(self::BODY, $signature, self::SECRET, 1_800_000_301, timestampHeader: '1800000000'), 'too old');
        $this->assertFalse(SignatureV2::verify(self::BODY, $signature, self::SECRET, 1_800_000_000, timestampHeader: '1800000001'), 'another timestamp');
        $this->assertFalse(SignatureV2::verify(self::BODY, $signature, self::SECRET, 1_800_000_000), 'no timestamp');
        $this->assertFalse(SignatureV2::verify(self::BODY, $signature, self::SECRET, 1_800_000_000, timestampHeader: 'soon'));
        $this->assertFalse(SignatureV2::verify(self::BODY.' ', $signature, self::SECRET, 1_800_000_000, timestampHeader: '1800000000'));
        $this->assertFalse(SignatureV2::verify(self::BODY, $signature, 'other', 1_800_000_000, timestampHeader: '1800000000'));
        $this->assertFalse(SignatureV2::verify(self::BODY, '', self::SECRET, 1_800_000_000, timestampHeader: '1800000000'));
    }

    public function test_the_documented_php_check_accepts_both_formats(): void
    {
        preg_match('/```php\n(.+?)```/s', str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2).'/docs/signatures.md')), $sample);
        if (! function_exists('verify_inventoros')) {
            eval($sample[1]);
        }

        $now = time();
        $core = hash_hmac('sha256', $now.'.'.self::BODY, self::SECRET);
        $this->assertTrue(verify_inventoros(self::BODY, $core, (string) $now, self::SECRET));
        $this->assertFalse(verify_inventoros(self::BODY, $core, (string) ($now - 1), self::SECRET));
        $this->assertFalse(verify_inventoros(self::BODY.' ', $core, (string) $now, self::SECRET));
        $this->assertFalse(verify_inventoros(self::BODY, '', (string) $now, self::SECRET));
        $old = $now - 301;
        $this->assertFalse(verify_inventoros(self::BODY, hash_hmac('sha256', $old.'.'.self::BODY, self::SECRET), (string) $old, self::SECRET));

        $plugin = SignatureV2::sign(self::BODY, self::SECRET, $now);
        $this->assertTrue(verify_inventoros(self::BODY, $plugin, (string) $now, self::SECRET));
        $this->assertTrue(verify_inventoros(self::BODY, $plugin, '', self::SECRET), 'the older format carries its own timestamp');
        $this->assertFalse(verify_inventoros(self::BODY, SignatureV2::sign(self::BODY, self::SECRET, $old), (string) $now, self::SECRET));
    }

    public function test_a_v2_signature_verifies_within_the_tolerance(): void
    {
        $header = SignatureV2::sign(self::BODY, self::SECRET, 1_800_000_000);

        $this->assertMatchesRegularExpression('/^t=1800000000,v1=[0-9a-f]{64}$/', $header);
        $this->assertTrue(SignatureV2::verify(self::BODY, $header, self::SECRET, 1_800_000_000));
        $this->assertTrue(SignatureV2::verify(self::BODY, $header, self::SECRET, 1_800_000_299));
    }

    public function test_a_replayed_request_is_rejected_once_the_timestamp_is_old(): void
    {
        $header = SignatureV2::sign(self::BODY, self::SECRET, 1_800_000_000);

        $this->assertFalse(SignatureV2::verify(self::BODY, $header, self::SECRET, 1_800_000_301));
        $this->assertFalse(SignatureV2::verify(self::BODY, $header, self::SECRET, 1_799_999_000));
    }

    public function test_tampering_with_the_body_timestamp_or_secret_fails(): void
    {
        $header = SignatureV2::sign(self::BODY, self::SECRET, 1_800_000_000);
        $forgedTime = str_replace('t=1800000000', 't=1800000100', $header);

        $this->assertFalse(SignatureV2::verify(self::BODY.' ', $header, self::SECRET, 1_800_000_000));
        $this->assertFalse(SignatureV2::verify(self::BODY, $forgedTime, self::SECRET, 1_800_000_100));
        $this->assertFalse(SignatureV2::verify(self::BODY, $header, 'other', 1_800_000_000));
        $this->assertFalse(SignatureV2::verify(self::BODY, 'v1=abc', self::SECRET, 1_800_000_000));
        $this->assertFalse(SignatureV2::verify(self::BODY, '', self::SECRET, 1_800_000_000));
    }

    public function test_the_signed_string_is_timestamp_dot_body(): void
    {
        $expected = hash_hmac('sha256', '1800000000.'.self::BODY, self::SECRET);

        $this->assertSame('t=1800000000,v1='.$expected, SignatureV2::sign(self::BODY, self::SECRET, 1_800_000_000));
        // A rotated secret can be verified next to the old one: several v1 entries.
        $this->assertTrue(SignatureV2::verify(self::BODY, 't=1800000000,v1=deadbeef,v1='.$expected, self::SECRET, 1_800_000_000));
    }

    public function test_custom_headers_cannot_imitate_inventoros_or_transport_headers(): void
    {
        $this->assertSame([], HeaderPolicy::errors(['Authorization' => 'Bearer abc', 'X-Api-Key' => 'k']));

        foreach (['X-Webhook-Signature', 'x-webhook-id', 'X-Webhook-Signature-V2', 'Host', 'Content-Type', 'Cookie', 'Transfer-Encoding'] as $name) {
            $this->assertNotSame([], HeaderPolicy::errors([$name => 'x']), $name);
        }

        $this->assertNotSame([], HeaderPolicy::errors(['X-Ok' => "a\r\nX-Injected: 1"]));
        $this->assertNotSame([], HeaderPolicy::errors(['Bad Name' => 'x']));
        $this->assertNotSame([], HeaderPolicy::errors(['X-Ok' => '']));
        $this->assertNotSame([], HeaderPolicy::errors(['X-A' => 'x', 'x-a' => 'y']));
        $this->assertNotSame([], HeaderPolicy::errors(array_combine(array_map(fn ($i) => "X-H{$i}", range(1, 11)), array_fill(0, 11, 'v'))));
    }
}
