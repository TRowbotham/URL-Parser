<?php

declare(strict_types=1);

namespace Rowbot\URL\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Rowbot\URL\Exception\TypeError;
use Rowbot\URL\URL;
use stdClass;
use Stringable;
use TypeError as NativeTypeError;

class URLTest extends TestCase
{
    public function testCloningUrl(): void
    {
        $url1 = new URL('http://127.0.0.1');
        $url2 = clone $url1;
        $url2->href = 'https://foo:bar@foo.com/foo/bar/?foo=bar#foo';

        self::assertSame('http:', $url1->protocol);
        self::assertEmpty($url1->username);
        self::assertEmpty($url1->password);
        self::assertSame('127.0.0.1', $url1->host);
        self::assertSame('127.0.0.1', $url1->hostname);
        self::assertEmpty($url1->port);
        self::assertSame('/', $url1->pathname);
        self::assertEmpty($url1->search);
        self::assertEmpty($url1->hash);
    }

    /**
     * Test variations of percent encoded dot path segements not covered by the WHATWG tests.
     */
    public function testPercentEncodedDotPathSegments(): void
    {
        $url = new URL('http://example.com/foo/bar/%2e%2E/%2E%2e');
        self::assertSame('http://example.com/', $url->href);
        self::assertSame('/', $url->pathname);
    }

    public function testInvalidGetterPropertyName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $url = new URL('http://example.com');
        $url->nonExistantProperty;
    }

    public function testInvalidSetterPropertyName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $url = new URL('http://example.com');
        $url->nonExistantProperty = 'foo';
    }

    public function testHrefSetterFailure(): void
    {
        $this->expectException(TypeError::class);
        $url = new URL('http://example.com');
        $url->href = 'foo';
    }

    public function testCastingURLObjectToString(): void
    {
        $url = new URL('http://example.com');
        self::assertSame('http://example.com/', (string) $url);
        self::assertSame('http://example.com/', $url->toString());
    }

    public function testHrefSetterWithNoQueryString(): void
    {
        $url = new URL('http://example.com');
        $url->href = 'ssh://example.org';
        self::assertSame('ssh://example.org', $url->href);
    }

    public function testValidLoggerDoesNotThrow(): void
    {
        $url = 'https://example.com';
        self::assertInstanceOf(URL::class, new URL($url, null, []));
        self::assertInstanceOf(URL::class, new URL($url, null, ['logger' => null]));
        self::assertInstanceOf(URL::class, new URL($url, null, ['logger' => new ValidationErrorLogger()]));
    }

    #[TestWith(['foo'])]
    #[TestWith([true])]
    #[TestWith([2])]
    #[TestWith([new stdClass()])]
    public function testInvalidLoggerThrows($value): void
    {
        $this->expectException(TypeError::class);
        new URL('https://example.com', null, ['logger' => $value]);
    }

    public function testURLConstructorAcceptsStringable(): void
    {
        $foo = new class implements Stringable {
            public function __toString(): string
            {
                return 'https://foo.com';
            }
        };
        $bar = new class implements Stringable {
            public function __toString(): string
            {
                return 'https://bar.com';
            }
        };

        self::assertInstanceOf(URL::class, new URL($foo));
        self::assertInstanceOf(URL::class, new URL($foo, $bar));
    }

    #[TestWith([new stdClass(), null])]
    #[TestWith(['https://example.com', new stdClass()])]
    public function testURLConstructorWithNonStringableObject(null|object|string $url, null|object|string $base): void
    {
        $this->expectException(NativeTypeError::class);
        new URL($url, $base);
    }

    public function testChangingProtocolWithCredentials(): void
    {
        $url = new URL('https://user:pass@example.com/path');
        $url->protocol = 'http';
        self::assertSame('http:', $url->protocol);
    }

    #[TestWith(['http://caf%E9.com/'])]
    #[TestWith(['http://%FF.com/'])]
    #[TestWith(['http://%AD.com/'])]
    #[TestWith(['http://%C0%AE.com/'])]
    public function testParsingHostsWithInvalidEscapeSequences(string $url): void
    {
        self::assertNull(URL::parse($url));
    }
}
