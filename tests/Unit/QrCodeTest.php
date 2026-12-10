<?php

namespace Tests\Unit;

use App\Support\QrCode;
use PHPUnit\Framework\TestCase;

class QrCodeTest extends TestCase
{
    public function test_svg_is_inline_ready_and_depends_on_the_text(): void
    {
        $a = QrCode::svg('https://example.com/a.apk', 176);
        $b = QrCode::svg('https://example.com/b.apk', 176);

        $this->assertStringStartsWith('<svg', $a);
        $this->assertStringNotContainsString('<?xml', $a);
        $this->assertStringNotContainsString('example.com', $a);
        $this->assertStringContainsString('width="176"', $a);
        $this->assertNotSame($a, $b);
    }
}
