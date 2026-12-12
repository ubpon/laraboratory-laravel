<?php

namespace Laboratory\Monitoring\Tests\Unit;

use Laboratory\Monitoring\Support\Redactor;
use PHPUnit\Framework\TestCase;

class RedactorTest extends TestCase
{
    private function redactor(): Redactor
    {
        return new Redactor(['password', 'token', 'secret', 'authorization', 'cookie', 'api_key', 'card']);
    }

    public function test_masks_sensitive_keys_recursively(): void
    {
        $out = $this->redactor()->redact([
            'email' => 'a@example.com',
            'password' => 'hunter2',
            'nested' => ['X-Api-Key' => 'abc', 'Authorization' => 'Bearer xyz', 'ok' => 1],
            'credit_card_number' => '4111111111111111',
            'csrf_token' => 'tok',
            'list' => [['refreshToken' => 'r']],
        ]);

        $this->assertSame('a@example.com', $out['email']);
        $this->assertSame(Redactor::MASK, $out['password']);
        $this->assertSame(Redactor::MASK, $out['nested']['X-Api-Key']);
        $this->assertSame(Redactor::MASK, $out['nested']['Authorization']);
        $this->assertSame(1, $out['nested']['ok']);
        $this->assertSame(Redactor::MASK, $out['credit_card_number']);
        $this->assertSame(Redactor::MASK, $out['csrf_token']);
        $this->assertSame(Redactor::MASK, $out['list'][0]['refreshToken']);
    }

    public function test_scrubs_secrets_from_free_text(): void
    {
        $r = $this->redactor();

        $this->assertStringNotContainsString('abc.def', $r->scrubString('Authorization: Bearer abc.def'));
        $this->assertStringNotContainsString('s3cr3t', $r->scrubString('GET /login?user=bob&password=s3cr3t&x=1'));
        $this->assertStringContainsString('user=bob', $r->scrubString('GET /login?user=bob&password=s3cr3t&x=1'));
        $this->assertStringNotContainsString('pw123', $r->scrubString('mysql://root:pw123@db:3306/app'));
        $this->assertStringNotContainsString('abcdef123', $r->scrubString('token lab_live_abcdef123 rejected'));
    }
}
