<?php

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Tests\Unit\Database;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\DatabaseException;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Endpoint;

final class EndpointTest extends TestCase
{
    #[DataProvider('tcpEndpoints')]
    public function testParsesVerifiedTcpEndpoints(string $host, string $normalizedHost, int $port, string $ca): void
    {
        $endpoint = Endpoint::parse($host, $ca);

        self::assertSame($normalizedHost, $endpoint->host);
        self::assertSame($port, $endpoint->port);
        self::assertSame($ca, $endpoint->caFile);
        self::assertNull($endpoint->socket);
    }

    public static function tcpEndpoints(): array
    {
        return [
            'DNS with default port' => ['db.internal', 'db.internal', 3306, '/certs/ca.pem'],
            'fixture IPv4' => ['127.0.0.1:18431', '127.0.0.1', 18431, 'F:\\project\\tls\\ca.pem'],
            'bracketed IPv6' => ['[2001:db8::5]:3333', '[2001:db8::5]', 3333, 'F:/project/tls/ca.pem'],
            'bare IPv6 with default port' => ['::1', '[::1]', 3306, '/certs/ca.pem'],
        ];
    }

    public function testParsesExplicitUnixSocket(): void
    {
        $endpoint = Endpoint::parse('localhost:/run/mysqld/mysqld.sock');

        self::assertSame('localhost', $endpoint->host);
        self::assertSame(0, $endpoint->port);
        self::assertSame('/run/mysqld/mysqld.sock', $endpoint->socket);
        self::assertNull($endpoint->caFile);
    }

    #[DataProvider('invalidEndpoints')]
    public function testRejectsAmbiguousHostsAndUntrustedCaPaths(string $host, ?string $ca): void
    {
        $this->expectException(DatabaseException::class);
        Endpoint::parse($host, $ca);
    }

    public static function invalidEndpoints(): array
    {
        return [
            'bare localhost' => ['localhost', '/certs/ca.pem'],
            'ambiguous localhost and port' => ['localhost:3306', '/certs/ca.pem'],
            'remote socket' => ['server:/run/db.sock', '/certs/ca.pem'],
            'relative socket' => ['localhost:run/db.sock', null],
            'network socket path' => ['localhost://server/db.sock', null],
            'persistent connection' => ['p:server', '/certs/ca.pem'],
            'IPv4 shorthand' => ['127.1', '/certs/ca.pem'],
            'numeric shorthand' => ['0x7f000001', '/certs/ca.pem'],
            'overflow port' => ['db.internal:65536', '/certs/ca.pem'],
            'zero port' => ['db.internal:0', '/certs/ca.pem'],
            'bracketed DNS' => ['[db.internal]:3306', '/certs/ca.pem'],
            'invalid IPv6' => ['[::z]:3306', '/certs/ca.pem'],
            'missing CA' => ['db.internal', null],
            'relative CA' => ['db.internal', 'certs/ca.pem'],
            'network CA' => ['db.internal', '//server/ca.pem'],
            'CA stream wrapper' => ['db.internal', 'https://server/ca.pem'],
        ];
    }
}
