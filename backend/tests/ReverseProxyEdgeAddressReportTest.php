<?php

declare(strict_types=1);

use App\Services\Servers\ReverseProxyEdge;
use PHPUnit\Framework\TestCase;

final class ReverseProxyEdgeAddressReportTest extends TestCase
{
    public function testForeignAaaaRecordIsReportedForAnOlderConnector(): void
    {
        $records = [
            DNS_A => [['type' => 'A', 'ip' => '203.0.113.10']],
            DNS_AAAA => [['type' => 'AAAA', 'ipv6' => '2001:db8:ffff:0::']],
        ];
        $result = ReverseProxyEdge::withAddressReport(
            ['verified' => false, 'address_verified' => false, 'ownership_verified' => true],
            'dash.example.test',
            ['203.0.113.10'],
            static fn (string $name, int $type): array => $records[$type],
        );

        self::assertSame(['203.0.113.10', '2001:db8:ffff::'], $result['resolved_ips']);
        self::assertSame(['2001:db8:ffff::'], $result['unexpected_ips']);
        self::assertTrue($result['ownership_verified']);
    }

    public function testConnectorReportIsKeptAndFailedLookupsAreEmpty(): void
    {
        $report = ['address_verified' => false, 'resolved_ips' => ['198.51.100.1'], 'unexpected_ips' => ['198.51.100.1']];
        self::assertSame($report, ReverseProxyEdge::withAddressReport(
            $report,
            'dash.example.test',
            ['203.0.113.10'],
            static fn (): never => throw new LogicException('The connector report must be used')
        ));

        $result = ReverseProxyEdge::withAddressReport(
            ['address_verified' => false],
            'dash.example.test',
            ['2001:db8::10'],
            static fn (): bool => false
        );
        self::assertSame([], $result['resolved_ips']);
        self::assertSame([], $result['unexpected_ips']);
    }
}
