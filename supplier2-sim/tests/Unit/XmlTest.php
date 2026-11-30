<?php

declare(strict_types=1);

namespace Supplier2Sim\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Supplier2Sim\Support\Xml;

final class XmlTest extends TestCase
{
    public function test_escape_neutralizes_xml_metacharacters(): void
    {
        self::assertSame('&lt;a&gt;&amp;&quot;b&quot;&apos;c&apos;', Xml::escape('<a>&"b"\'c\''));
    }

    public function test_escape_handles_null_as_empty(): void
    {
        self::assertSame('', Xml::escape(null));
        self::assertSame('', Xml::escape(''));
    }

    public function test_declaration_is_stable(): void
    {
        self::assertSame("<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n", Xml::declaration());
    }
}
