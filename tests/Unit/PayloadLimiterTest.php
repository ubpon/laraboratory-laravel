<?php

namespace Laboratory\Monitoring\Tests\Unit;

use Laboratory\Monitoring\Support\Breadcrumbs;
use Laboratory\Monitoring\Support\EventBuffer;
use Laboratory\Monitoring\Support\PayloadLimiter;
use PHPUnit\Framework\TestCase;

class PayloadLimiterTest extends TestCase
{
    public function test_truncates_messages_and_frames(): void
    {
        $limiter = new PayloadLimiter;
        $frames = array_fill(0, 250, ['file' => 'a.php', 'line' => 1, 'function' => 'f', 'args' => ['secret']]);

        $event = $limiter->limit([
            'message' => str_repeat('x', 10000),
            'exception' => ['class' => 'E', 'message' => str_repeat('y', 9000), 'stack_trace' => $frames],
        ]);

        $this->assertSame(4000, mb_strlen($event['message']));
        $this->assertSame(4000, mb_strlen($event['exception']['message']));
        $this->assertCount(100, $event['exception']['stack_trace']);
        $this->assertArrayNotHasKey('args', $event['exception']['stack_trace'][0]);
    }

    public function test_enforces_total_payload_size(): void
    {
        $limiter = new PayloadLimiter(payloadBytes: 20000);
        $event = $limiter->limit([
            'message' => 'm',
            'context' => array_fill(0, 100, str_repeat('z', 900)),
            'breadcrumbs' => array_fill(0, 100, ['message' => str_repeat('b', 400)]),
        ]);

        $this->assertLessThanOrEqual(20000, strlen(json_encode($event)));
    }

    public function test_normalises_objects_and_depth(): void
    {
        $limiter = new PayloadLimiter(depth: 2);
        $out = $limiter->normalise(['a' => ['b' => ['c' => 1]], 'o' => new \stdClass, 'f' => fn () => 1], 0);

        $this->assertSame('[array]', $out['a']['b']);
        $this->assertSame('[object stdClass]', $out['o']);
        $this->assertSame('[closure]', $out['f']);
    }

    public function test_buffer_drops_when_full_and_breadcrumbs_are_bounded(): void
    {
        $buffer = new EventBuffer(2);
        $this->assertTrue($buffer->push(['a']));
        $this->assertTrue($buffer->push(['b']));
        $this->assertFalse($buffer->push(['c']));
        $this->assertSame(1, $buffer->dropped());
        $this->assertCount(2, $buffer->drain());
        $this->assertTrue($buffer->isEmpty());

        $crumbs = new Breadcrumbs(3);
        foreach (range(1, 10) as $i) {
            $crumbs->add('t', "m{$i}");
        }
        $this->assertCount(3, $crumbs->all());
        $this->assertSame('m10', $crumbs->all()[2]['message']);
    }
}
