<?php

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Tests\Unit\Scheduling;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SabbirTechLabs\AppointBridge\Domain\Scheduling\Calendar;

final class CalendarTest extends TestCase {
	public function testWindowsSortAndKeepTouchingWindowsSeparate(): void {
		$first = ['start_minute' => 540, 'end_minute' => 600];
		$next = ['start_minute' => 600, 'end_minute' => 660];
		self::assertSame([$first, $next], Calendar::windows([$next, $first]));
		self::assertNull(Calendar::interval('2026-04-05', '2026-04-05T09:45:00Z', 'UTC', [$first, $next], 30));
		self::assertSame('2026-04-05T10:00:00Z', Calendar::interval('2026-04-05', '2026-04-05T09:45:00Z', 'UTC', [$first, $next], 15)['end_utc']);
		self::assertSame('2026-04-05T10:00:00Z', Calendar::interval('2026-04-05', '2026-04-05T10:00:00Z', 'UTC', [$first, $next], 15)['start_utc']);
	}

	public function testSplitWindowsDoNotGenerateStartsAcrossBreaks(): void {
		$windows = [
			['start_minute' => 540, 'end_minute' => 570],
			['start_minute' => 615, 'end_minute' => 645],
		];
		$slots = Calendar::availability('2026-04-05', 'UTC', $windows, 30, new DateTimeImmutable('2026-04-05T08:00:00Z'), 0, 0);
		self::assertSame(['09:00', '10:15'], array_column($slots, 'local_label'));
		self::assertSame([], Calendar::availability('2026-04-05', 'UTC', [], 30, new DateTimeImmutable('2026-04-05T08:00:00Z'), 0, 0));
	}

	public function testNewYorkSpringGapAndTransitionEndpoint(): void {
		$windows = [['start_minute' => 60, 'end_minute' => 240]];
		$slots = Calendar::availability('2026-03-08', 'America/New_York', $windows, 15, new DateTimeImmutable('2026-03-08T04:00:00Z'), 0, 1);
		self::assertSame(['01:00', '01:15', '01:30', '03:00', '03:15', '03:30', '03:45'], array_column($slots, 'local_label'));
		self::assertNull(Calendar::interval('2026-03-08', '2026-03-08T06:45:00Z', 'America/New_York', $windows, 15));
		self::assertNull(Calendar::interval('2026-03-08', '2026-03-08T06:45:00Z', 'America/New_York', $windows, 30));
		self::assertSame($slots[3], Calendar::interval('2026-03-08', '2026-03-08T07:00:00Z', 'America/New_York', $windows, 15));
	}

	public function testNewYorkFoldKeepsBothOffsetsInUtcOrder(): void {
		$windows = [['start_minute' => 60, 'end_minute' => 120]];
		$slots = Calendar::availability('2026-11-01', 'America/New_York', $windows, 15, new DateTimeImmutable('2026-11-01T04:00:00Z'), 0, 0);
		self::assertSame(['01:00', '01:15', '01:30', '01:00', '01:15', '01:30', '01:45'], array_column($slots, 'local_label'));
		self::assertSame([-14400, -14400, -14400, -18000, -18000, -18000, -18000], array_column($slots, 'offset_seconds'));
		self::assertSame('2026-11-01T05:15:00Z', $slots[1]['start_utc']);
		self::assertSame('2026-11-01T06:15:00Z', $slots[4]['start_utc']);
		foreach ($slots as $slot) {
			self::assertSame($slot, Calendar::interval('2026-11-01', $slot['start_utc'], 'America/New_York', $windows, 15));
		}
	}

	public function testLordHoweHalfHourGapAndFold(): void {
		$windows = [['start_minute' => 90, 'end_minute' => 180]];
		$fold = Calendar::availability('2026-04-05', 'Australia/Lord_Howe', $windows, 15, new DateTimeImmutable('2026-04-04T13:00:00Z'), 0, 0);
		self::assertSame(['01:30', '01:30', '01:45', '02:00', '02:15', '02:30', '02:45'], array_column($fold, 'local_label'));
		self::assertSame([39600, 37800], array_column(array_slice($fold, 0, 2), 'offset_seconds'));
		self::assertSame(['2026-04-04T14:30:00Z', '2026-04-04T15:00:00Z'], array_column(array_slice($fold, 0, 2), 'start_utc'));
		$gap = Calendar::availability('2026-10-04', 'Australia/Lord_Howe', $windows, 15, new DateTimeImmutable('2026-10-03T13:30:00Z'), 0, 0);
		self::assertSame(['01:30', '02:30', '02:45'], array_column($gap, 'local_label'));
	}

	public function testKathmanduQuarterOffsetAndMidnightEndpoint(): void {
		$windows = [['start_minute' => 1410, 'end_minute' => 1440]];
		self::assertSame(
			[
				'start_utc' => '2026-04-05T17:45:00Z',
				'end_utc' => '2026-04-05T18:15:00Z',
				'offset_seconds' => 20700,
				'local_label' => '23:30',
				'local_date' => '2026-04-05',
			],
			Calendar::interval('2026-04-05', '2026-04-05T17:45:00Z', 'Asia/Kathmandu', $windows, 30)
		);
		self::assertNull(Calendar::interval('2026-04-05', '2026-04-05T18:00:00Z', 'Asia/Kathmandu', $windows, 30));
		self::assertNull(Calendar::interval('2026-04-05', '2026-04-05T18:15:00Z', 'Asia/Kathmandu', $windows, 15));
		self::assertNotNull(Calendar::interval('2000-01-01', '1999-12-31T18:15:00Z', 'Asia/Kathmandu', [['start_minute' => 0, 'end_minute' => 15]], 15));
	}

	public function testSkippedLocalDateAndDateJumpAtEndAreUnavailable(): void {
		$windows = [['start_minute' => 0, 'end_minute' => 1440]];
		self::assertSame([], Calendar::availability('2011-12-30', 'Pacific/Apia', $windows, 15, new DateTimeImmutable('2011-12-29T12:00:00Z'), 0, 2));
		self::assertNull(Calendar::interval('2011-12-29', '2011-12-30T09:45:00Z', 'Pacific/Apia', $windows, 15));
	}

	public function testNoticeUsesElapsedTimeAndExactFutureBoundary(): void {
		$windows = [['start_minute' => 180, 'end_minute' => 240]];
		$exact = Calendar::availability('2026-03-08', 'America/New_York', $windows, 15, new DateTimeImmutable('2026-03-08T01:30:00-05:00'), 45, 0);
		self::assertSame(['03:15', '03:30', '03:45'], array_column($exact, 'local_label'));
		$later = Calendar::availability('2026-03-08', 'America/New_York', $windows, 15, new DateTimeImmutable('2026-03-08T06:30:00.000001Z'), 45, 0);
		self::assertSame(['03:30', '03:45'], array_column($later, 'local_label'));
		$strict = Calendar::availability('2026-03-08', 'America/New_York', $windows, 15, new DateTimeImmutable('2026-03-08T07:30:00Z'), 0, 0);
		self::assertSame(['03:45'], array_column($strict, 'local_label'));
	}

	public function testHorizonIsInclusiveAndCountsBusinessDates(): void {
		$windows = [['start_minute' => 0, 'end_minute' => 60]];
		$now = new DateTimeImmutable('2026-04-05T18:14:59Z');
		$next = Calendar::availability('2026-04-06', 'Asia/Kathmandu', $windows, 15, $now, 0, 1);
		self::assertSame('2026-04-05T18:15:00Z', $next[0]['start_utc']);
		self::assertSame([], Calendar::availability('2026-04-06', 'Asia/Kathmandu', $windows, 15, $now, 0, 0));
		self::assertSame([], Calendar::availability('2026-04-04', 'Asia/Kathmandu', $windows, 15, $now, 0, 90));
		$notice = Calendar::availability('2026-04-06', 'Asia/Kathmandu', $windows, 15, new DateTimeImmutable('2026-04-05T18:00:00Z'), 15, 1);
		self::assertSame('00:00', $notice[0]['local_label']);
	}

	#[DataProvider('invalidInputs')]
	public function testInvalidInputFailsBeforeGeneratingSlots(callable $operation): void {
		$this->expectException(InvalidArgumentException::class);
		$operation();
	}

	public static function invalidInputs(): iterable {
		$window = ['start_minute' => 0, 'end_minute' => 60];
		$now = new DateTimeImmutable('2026-04-05T00:00:00Z');
		yield 'invalid leap date' => [static fn() => Calendar::date('2026-02-29')];
		yield 'outside date domain' => [static fn() => Calendar::date('2100-01-01')];
		yield 'not canonical date' => [static fn() => Calendar::date('2026-4-05')];
		yield 'fixed offset' => [static fn() => Calendar::zone('+05:45')];
		yield 'bare abbreviation' => [static fn() => Calendar::zone('EST')];
		yield 'unknown IANA zone' => [static fn() => Calendar::zone('Area/Unknown')];
		yield 'non-list windows' => [static fn() => Calendar::windows([1 => $window])];
		yield 'duplicate windows' => [static fn() => Calendar::windows([$window, $window])];
		yield 'overlapping windows' => [static fn() => Calendar::windows([$window, ['start_minute' => 45, 'end_minute' => 90]])];
		yield 'off-grid window' => [static fn() => Calendar::windows([['start_minute' => 5, 'end_minute' => 60]])];
		yield 'overnight window' => [static fn() => Calendar::windows([['start_minute' => 1425, 'end_minute' => 1455]])];
		yield 'off-grid start' => [static fn() => Calendar::interval('2026-04-05', '2026-04-05T00:17:00Z', 'UTC', [$window], 15)];
		yield 'normalized hour' => [static fn() => Calendar::interval('2026-04-05', '2026-04-04T24:00:00Z', 'UTC', [$window], 15)];
		yield 'non-UTC suffix' => [static fn() => Calendar::interval('2026-04-05', '2026-04-05T00:00:00+00:00', 'UTC', [$window], 15)];
		yield 'off-grid duration' => [static fn() => Calendar::availability('2026-04-05', 'UTC', [$window], 16, $now, 0, 0)];
		yield 'notice exceeded' => [static fn() => Calendar::availability('2026-04-05', 'UTC', [$window], 15, $now, 1441, 0)];
		yield 'horizon exceeded' => [static fn() => Calendar::availability('2026-04-05', 'UTC', [$window], 15, $now, 0, 91)];
	}
}
