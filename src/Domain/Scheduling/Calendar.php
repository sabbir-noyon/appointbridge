<?php
/**
 * Business-local working windows and UTC booking intervals.
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Domain\Scheduling;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class Calendar {
	private const SLOT_MINUTES = 15;
	private const DAY_MINUTES  = 1440;
	private const DAY_SECONDS  = 86400;
	private const UTC_FORMAT   = 'Y-m-d\TH:i:s\Z';

	/** Validate and sort local-day windows. Touching windows remain separate. */
	public static function windows( array $windows ): array {
		if ( ! array_is_list( $windows ) ) {
			throw new InvalidArgumentException( 'Working windows must be a list.' );
		}

		$sorted = array();
		foreach ( $windows as $window ) {
			if ( ! is_array( $window ) || 2 !== count( $window ) || ! isset( $window['start_minute'], $window['end_minute'] ) ) {
				throw new InvalidArgumentException( 'A working window requires start and end minutes.' );
			}

			$start = $window['start_minute'];
			$end   = $window['end_minute'];
			if ( ! is_int( $start ) || ! is_int( $end ) || 0 > $start || self::DAY_MINUTES < $end || $start >= $end || 0 !== $start % self::SLOT_MINUTES || 0 !== $end % self::SLOT_MINUTES ) {
				throw new InvalidArgumentException( 'Invalid working window.' );
			}

			$sorted[] = array(
				'start_minute' => $start,
				'end_minute'   => $end,
			);
		}

		usort( $sorted, static fn( array $left, array $right ): int => $left['start_minute'] <=> $right['start_minute'] );
		$previousEnd = 0;
		foreach ( $sorted as $window ) {
			if ( $window['start_minute'] < $previousEnd ) {
				throw new InvalidArgumentException( 'Working windows must not overlap.' );
			}
			$previousEnd = $window['end_minute'];
		}

		return $sorted;
	}

	/** Interpret a Gregorian date without applying a business time zone. */
	public static function date( string $date ): DateTimeImmutable {
		if ( 1 !== preg_match( '/\A20[0-9]{2}-[0-9]{2}-[0-9]{2}\z/', $date ) ) {
			throw new InvalidArgumentException( 'Invalid business date.' );
		}

		$day = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new DateTimeZone( 'UTC' ) );
		if ( false === $day || $day->format( 'Y-m-d' ) !== $date ) {
			throw new InvalidArgumentException( 'Invalid business date.' );
		}

		return $day;
	}

	/** Accept IANA zones and named links, excluding bare abbreviations and offsets. */
	public static function zone( string $zone ): DateTimeZone {
		if ( ( 'UTC' !== $zone && ! str_contains( $zone, '/' ) ) || ! in_array( $zone, DateTimeZone::listIdentifiers( DateTimeZone::ALL_WITH_BC ), true ) ) {
			throw new InvalidArgumentException( 'Invalid business time zone.' );
		}

		return new DateTimeZone( $zone );
	}

	/** Determine whether a UTC start and duration fit one working window. */
	public static function interval( string $localDate, string $utcStart, string $zone, array $windows, int $duration ): ?array {
		$day      = self::date( $localDate );
		$timezone = self::zone( $zone );
		$windows  = self::windows( $windows );
		self::validateDuration( $duration );
		$start = self::utcStart( $utcStart );
		$local = $start->setTimezone( $timezone );
		if ( $local->format( 'Y-m-d' ) !== $localDate ) {
			return null;
		}

		$minute = (int) $local->format( 'G' ) * 60 + (int) $local->format( 'i' );
		foreach ( $windows as $window ) {
			if ( $minute >= $window['start_minute'] && $minute + $duration <= $window['end_minute'] ) {
				return self::projectInterval( $start, $timezone, $day->getTimestamp() + $minute * 60, $duration );
			}
		}

		return null;
	}

	/** Enumerate valid starts in UTC order, including both sides of a fold. */
	public static function availability( string $localDate, string $zone, array $windows, int $duration, DateTimeImmutable $now, int $notice, int $horizon ): array {
		$day      = self::date( $localDate );
		$timezone = self::zone( $zone );
		$windows  = self::windows( $windows );
		self::validateDuration( $duration );
		if ( 0 > $notice || 1440 < $notice || 0 > $horizon || 90 < $horizon ) {
			throw new InvalidArgumentException( 'Invalid notice or booking horizon.' );
		}

		$businessNow = $now->setTimezone( $timezone );
		$utcNow      = $now->setTimezone( new DateTimeZone( 'UTC' ) );
		$today       = $utcNow->setDate( (int) $businessNow->format( 'Y' ), (int) $businessNow->format( 'n' ), (int) $businessNow->format( 'j' ) )->setTime( 0, 0 );
		if ( $day < $today || $day > $today->add( new DateInterval( 'P' . $horizon . 'D' ) ) ) {
			return array();
		}

		$notBefore = $utcNow->add( new DateInterval( 'PT' . $notice . 'M' ) );
		$midnight  = $day->getTimestamp();
		$offsets   = self::dayOffsets( $timezone, $midnight );
		$intervals = array();

		foreach ( $windows as $window ) {
			for ( $minute = $window['start_minute']; $minute + $duration <= $window['end_minute']; $minute += self::SLOT_MINUTES ) {
				$wallStart = $midnight + $minute * 60;
				foreach ( $offsets as $offset ) {
					$start = new DateTimeImmutable( '@' . ( $wallStart - $offset ) );
					if ( $start <= $utcNow || $start < $notBefore ) {
						continue;
					}

					$interval = self::projectInterval( $start, $timezone, $wallStart, $duration );
					if ( null !== $interval ) {
						$intervals[] = $interval;
					}
				}
			}
		}

		usort( $intervals, static fn( array $left, array $right ): int => $left['start_utc'] <=> $right['start_utc'] );
		return $intervals;
	}

	private static function validateDuration( int $duration ): void {
		if ( self::SLOT_MINUTES > $duration || 240 < $duration || 0 !== $duration % self::SLOT_MINUTES ) {
			throw new InvalidArgumentException( 'Invalid service duration.' );
		}
	}

	private static function utcStart( string $start ): DateTimeImmutable {
		if ( 1 !== preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:(?:00|15|30|45):00Z\z/', $start ) ) {
			throw new InvalidArgumentException( 'Invalid UTC start.' );
		}

		$parsed = DateTimeImmutable::createFromFormat( '!' . self::UTC_FORMAT, $start, new DateTimeZone( 'UTC' ) );
		if ( false === $parsed || $parsed->format( self::UTC_FORMAT ) !== $start ) {
			throw new InvalidArgumentException( 'Invalid UTC start.' );
		}

		return $parsed;
	}

	private static function dayOffsets( DateTimeZone $zone, int $midnight ): array {
		// An extra day on each side covers every IANA offset around this wall date.
		$transitions = $zone->getTransitions( $midnight - self::DAY_SECONDS, $midnight + 2 * self::DAY_SECONDS );
		return array_unique( array_column( $transitions, 'offset' ) );
	}

	private static function projectInterval( DateTimeImmutable $start, DateTimeZone $zone, int $wallStart, int $duration ): ?array {
		$local     = $start->setTimezone( $zone );
		$offset    = $local->getOffset();
		$timestamp = $start->getTimestamp();
		if ( 0 !== $offset % ( self::SLOT_MINUTES * 60 ) || $timestamp + $offset !== $wallStart ) {
			return null;
		}

		$end = $start->add( new DateInterval( 'PT' . $duration . 'M' ) );
		// The transition at the displayed end matters even though capacity is half-open.
		foreach ( $zone->getTransitions( $timestamp, $end->getTimestamp() + 1 ) as $transition ) {
			if ( $transition['offset'] !== $offset ) {
				return null;
			}
		}

		return array(
			'start_utc'      => $start->format( self::UTC_FORMAT ),
			'end_utc'        => $end->format( self::UTC_FORMAT ),
			'offset_seconds' => $offset,
			'local_label'    => $local->format( 'H:i' ),
			'local_date'     => $local->format( 'Y-m-d' ),
		);
	}
}
