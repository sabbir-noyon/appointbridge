<?php

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Tests\Unit\Database;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;

final class TableNamesTest extends TestCase {
	public function testLongestIdentifierFitsBothEngines(): void {
		$tables = new TableNames(str_repeat('a', 37));
		self::assertSame(64, strlen($tables->raw('notification_outbox')));
		self::assertSame('`wp_stlabab_services`', (new TableNames('wp_'))->sql('services'));
	}

	public function testTooLongPrefixIsRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		new TableNames(str_repeat('a', 38));
	}

	public function testNonIdentifierPrefixIsRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		new TableNames("bad`prefix");
	}

	public function testRejectsUnregisteredSuffix(): void {
		$this->expectException(InvalidArgumentException::class);
		(new TableNames('wp_'))->raw('unrelated');
	}
}
