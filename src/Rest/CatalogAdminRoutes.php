<?php
/**
 * Administrative catalog, scheduling and policy endpoints.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Rest;

use SabbirTechLabs\AppointBridge\Application\Catalog\Catalog;
use SabbirTechLabs\AppointBridge\Capabilities;
use SabbirTechLabs\AppointBridge\Domain\Scheduling\Calendar;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;
use SabbirTechLabs\AppointBridge\Plugin;

final class CatalogAdminRoutes {
	private const SERVICE_FIELDS = array( 'name', 'description', 'display_price', 'duration_minutes', 'active' );
	private const STAFF_FIELDS   = array( 'name', 'active', 'service_ids' );
	private const POLICY         = array(
		'zone',
		'horizon_days',
		'notice_minutes',
		'retention_days',
		'mail_template_mask',
		'privacy_notice_version',
		'read_ip_limit',
		'create_ip_limit',
		'create_site_limit',
		'create_email_limit',
		'replay_ip_limit',
		'read_site_limit',
		'pending_day_limit',
		'pending_site_limit',
	);

	public static function register(): void {
		$catalog = Capabilities::MANAGE_SERVICES;
		Route::register( '/admin/services', 'GET', $catalog, self::services( ... ) );
		Route::register( '/admin/services', 'POST', $catalog, self::createService( ... ) );
		Route::register( '/admin/services/(?P<id>[^/]+)', 'PATCH', $catalog, self::editService( ... ) );
		Route::register( '/admin/staff', 'GET', $catalog, self::staff( ... ) );
		Route::register( '/admin/staff', 'POST', $catalog, self::createStaff( ... ) );
		Route::register( '/admin/staff/(?P<id>[^/]+)', 'PATCH', $catalog, self::editStaff( ... ) );
		Route::register( '/admin/staff/(?P<id>[^/]+)/schedule', 'GET', $catalog, self::schedule( ... ) );
		Route::register( '/admin/staff/(?P<id>[^/]+)/schedule', 'PATCH', $catalog, self::editSchedule( ... ) );
		Route::register( '/admin/staff/(?P<id>[^/]+)/schedule/(?P<date>[^/]+)', 'DELETE', $catalog, self::deleteOverride( ... ) );
		Route::register( '/admin/settings', 'GET', Capabilities::MANAGE_SETTINGS, self::settings( ... ) );
		Route::register( '/admin/settings', 'PATCH', Capabilities::MANAGE_SETTINGS, self::editSettings( ... ) );
	}

	private static function services( Request $request ): array {
		return self::listCatalog( $request, 'services' );
	}

	private static function staff( Request $request ): array {
		return self::listCatalog( $request, 'staff' );
	}

	private static function listCatalog( Request $request, string $kind ): array {
		$query                  = $request->query( array( 'cursor', 'per_page', 'active' ) );
		list( $cursor, $limit ) = Request::page( $query );
		$active                 = $query['active'] ?? null;
		if ( null !== $active && ! in_array( $active, array( '0', '1' ), true ) ) {
			throw new HttpFailure( 'invalid_input' );
		}

		return Services::read(
			static function ( Connection $db, TableNames $tables ) use ( $kind, $cursor, $limit, $active ): array {
				$fields  = 'services' === $kind ? ', description, display_price, duration_minutes' : '';
				$params  = null === $active ? array( $cursor, $limit + 1 ) : array( $cursor, (int) $active, $limit + 1 );
				$rows    = $db->select(
					'SELECT CAST(c.id AS CHAR) AS id, name, active' . $fields . ' FROM ' . $tables->sql( $kind ) . ' c' .
					' WHERE c.id > CAST(? AS UNSIGNED)' . ( null === $active ? '' : ' AND active = ?' ) . ' ORDER BY c.id LIMIT ?',
					$params
				);
				$hasMore = count( $rows ) > $limit;
				if ( $hasMore ) {
					array_pop( $rows );
				}

				$assignments = array();
				if ( 'staff' === $kind && $rows ) {
					$ids          = array_column( $rows, 'id' );
					$placeholders = implode( ', ', array_fill( 0, count( $ids ), 'CAST(? AS UNSIGNED)' ) );
					$links        = $db->select(
						'SELECT CAST(link.staff_id AS CHAR) AS staff_id, CAST(link.service_id AS CHAR) AS service_id FROM ' .
						$tables->sql( 'staff_services' ) . ' link WHERE link.staff_id IN (' . $placeholders . ') ORDER BY link.staff_id, link.service_id',
						$ids
					);
					foreach ( $links as $link ) {
						$assignments[ $link['staff_id'] ][] = $link['service_id'];
					}
				}
				foreach ( $rows as &$row ) {
					$row['active'] = (bool) $row['active'];
					if ( 'staff' === $kind ) {
						$row['service_ids'] = $assignments[ $row['id'] ] ?? array();
					}
				}
				unset( $row );

				return array(
					'items'       => $rows,
					'next_cursor' => $hasMore ? $rows[ $limit - 1 ]['id'] : null,
				);
			}
		);
	}

	private static function createService( Request $request ): \WP_REST_Response {
		$payload = $request->body( array( 'name', 'duration_minutes' ), self::SERVICE_FIELDS );
		$id      = Services::catalog( static fn ( Catalog $catalog ): string => $catalog->createService( $payload ) );
		return new \WP_REST_Response( array( 'id' => $id ), 201 );
	}

	private static function editService( Request $request ): array {
		$id      = Request::id( $request->path( 'id' ) );
		$payload = $request->body( array(), self::SERVICE_FIELDS );
		Services::catalog( static fn ( Catalog $catalog ) => $catalog->updateService( $id, $payload ) );
		return array( 'id' => $id );
	}

	private static function createStaff( Request $request ): \WP_REST_Response {
		$payload = $request->body( array( 'name' ), self::STAFF_FIELDS );
		$request->listField( 'service_ids' );
		$id = Services::catalog( static fn ( Catalog $catalog ): string => $catalog->createStaff( $payload ) );
		return new \WP_REST_Response( array( 'id' => $id ), 201 );
	}

	private static function editStaff( Request $request ): array {
		$id      = Request::id( $request->path( 'id' ) );
		$payload = $request->body( array(), self::STAFF_FIELDS );
		$request->listField( 'service_ids' );
		Services::catalog( static fn ( Catalog $catalog ) => $catalog->updateStaff( $id, $payload ) );
		return array( 'id' => $id );
	}

	private static function schedule( Request $request ): array {
		$id                = Request::id( $request->path( 'id' ) );
		$query             = $request->query( array( 'from', 'to' ) );
		list( $from, $to ) = self::dateRange( $query );

		return Services::read(
			static function ( Connection $db, TableNames $tables ) use ( $id, $from, $to ): array {
				$staff = $db->select( 'SELECT id FROM ' . $tables->sql( 'staff' ) . ' WHERE id = CAST(? AS UNSIGNED)', array( $id ) );
				if ( ! $staff ) {
					throw new HttpFailure( 'not_found' );
				}
				$weekly = new \stdClass();
				$hours  = $db->select(
					'SELECT weekday, start_minute, end_minute FROM ' . $tables->sql( 'working_hours' ) .
					' WHERE staff_id = CAST(? AS UNSIGNED) ORDER BY weekday, start_minute',
					array( $id )
				);
				foreach ( $hours as $row ) {
					$weekday              = (string) $row['weekday'];
					$weekly->{$weekday}[] = array(
						'start_minute' => (int) $row['start_minute'],
						'end_minute'   => (int) $row['end_minute'],
					);
				}

				$overrides = array();
				$dated     = $db->select(
					'SELECT d.local_date, d.mode, w.start_minute, w.end_minute FROM ' . $tables->sql( 'schedule_overrides' ) .
					' d LEFT JOIN ' . $tables->sql( 'override_windows' ) . ' w ON d.staff_id = w.staff_id AND d.local_date = w.local_date' .
					' WHERE d.staff_id = CAST(? AS UNSIGNED) AND d.local_date BETWEEN ? AND ? ORDER BY d.local_date, w.start_minute',
					array( $id, $from, $to )
				);
				foreach ( $dated as $row ) {
					$date = $row['local_date'];
					if ( ! isset( $overrides[ $date ] ) ) {
						$overrides[ $date ] = array(
							'date'    => $date,
							'mode'    => 1 === (int) $row['mode'] ? 'closed' : 'replace',
							'windows' => array(),
						);
					}
					if ( null !== $row['start_minute'] ) {
						$overrides[ $date ]['windows'][] = array(
							'start_minute' => (int) $row['start_minute'],
							'end_minute'   => (int) $row['end_minute'],
						);
					}
				}
				return array(
					'staff_id'  => $id,
					'weekly'    => $weekly,
					'overrides' => array_values( $overrides ),
				);
			}
		);
	}

	private static function editSchedule( Request $request ): array {
		$id      = Request::id( $request->path( 'id' ) );
		$payload = $request->body( array(), array( 'weekly', 'date', 'windows' ) );
		if ( array_keys( $payload ) === array( 'weekly' ) && $request->object()->weekly instanceof \stdClass ) {
			foreach ( $request->object()->weekly as $windows ) {
				if ( ! is_array( $windows ) ) {
					throw new HttpFailure( 'invalid_input' );
				}
			}
			Services::catalog( static fn ( Catalog $catalog ) => $catalog->replaceWeekly( $id, $payload['weekly'] ) );
		} elseif ( 2 === count( $payload ) && is_string( $payload['date'] ?? null ) && array_key_exists( 'windows', $payload ) ) {
			$request->listField( 'windows' );
			Services::catalog( static fn ( Catalog $catalog ) => $catalog->replaceOverride( $id, $payload['date'], $payload['windows'] ) );
		} else {
			throw new HttpFailure( 'invalid_input' );
		}
		return array( 'staff_id' => $id );
	}

	private static function deleteOverride( Request $request ): array {
		$request->query();
		$id   = Request::id( $request->path( 'id' ) );
		$date = $request->path( 'date' );
		Services::catalog( static fn ( Catalog $catalog ) => $catalog->removeOverride( $id, $date ) );
		return array(
			'staff_id' => $id,
			'date'     => $date,
		);
	}

	private static function dateRange( array $query ): array {
		$from = $query['from'] ?? null;
		$to   = $query['to'] ?? null;
		if ( null === $from || null === $to ) {
			throw new HttpFailure( 'invalid_input' );
		}
		$begin = Calendar::date( $from );
		$end   = Calendar::date( $to );
		if ( $end < $begin || $end > $begin->modify( '+90 days' ) ) {
			throw new HttpFailure( 'invalid_input' );
		}
		return array( $from, $to );
	}

	private static function settings( Request $request ): array {
		$request->query();
		return self::readSettings();
	}

	private static function editSettings( Request $request ): array {
		$payload = $request->body( array(), array_merge( self::POLICY, array( 'business_name', 'purge_on_uninstall' ) ) );
		if ( ! $payload ) {
			throw new HttpFailure( 'invalid_input' );
		}
		if ( array_key_exists( 'business_name', $payload ) || array_key_exists( 'purge_on_uninstall', $payload ) ) {
			if ( 1 !== count( $payload ) ) {
				throw new HttpFailure( 'invalid_input' );
			}
			return self::readSettings( $payload );
		}

		Services::catalog( static fn ( Catalog $catalog ) => $catalog->updatePolicy( $payload ) );
		return self::readSettings();
	}

	private static function readSettings( ?array $metadata = null ): array {
		$policy = Services::read(
			static function ( Connection $db, TableNames $tables ) use ( $metadata ): array {
				$policy = $db->select( 'SELECT ' . implode( ', ', self::POLICY ) . ' FROM ' . $tables->sql( 'mutation_guard' ) . ' WHERE id = 1' );
				if ( ! $policy ) {
					throw new HttpFailure( 'maintenance' );
				}
				if ( null !== $metadata ) {
					self::saveMetadata( $metadata );
				}
				return $policy[0];
			}
		);
		return $policy + array(
			'business_name'      => (string) get_option( Plugin::BUSINESS_NAME_OPTION, get_bloginfo( 'name' ) ),
			'purge_on_uninstall' => '1' === (string) get_option( Plugin::PURGE_ON_UNINSTALL_OPTION, '0' ),
		);
	}

	private static function saveMetadata( array $payload ): void {
		if ( array_key_exists( 'business_name', $payload ) ) {
			$name = $payload['business_name'];
			if ( ! is_string( $name ) || strlen( $name ) > 480 || 1 !== preg_match( '/\A[^\p{Cc}]{1,120}\z/uD', trim( $name ) ) ) {
				throw new HttpFailure( 'invalid_input' );
			}
			$option = Plugin::BUSINESS_NAME_OPTION;
			$value  = trim( $name );
		} else {
			if ( ! is_bool( $payload['purge_on_uninstall'] ) ) {
				throw new HttpFailure( 'invalid_input' );
			}
			if ( ! current_user_can( 'delete_plugins' ) ) {
				throw new HttpFailure( 'forbidden' );
			}
			$option = Plugin::PURGE_ON_UNINSTALL_OPTION;
			$value  = $payload['purge_on_uninstall'] ? '1' : '0';
		}
		if ( ! update_option( $option, $value, false ) && ! hash_equals( $value, (string) get_option( $option ) ) ) {
			throw new HttpFailure( 'temporarily_unavailable' );
		}
	}
}
