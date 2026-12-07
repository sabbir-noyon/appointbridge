<?php
/**
 * Version one of the AppointBridge storage schema.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Infrastructure\Database;

final class SchemaDefinition {
	public const VERSION   = 2;
	public const OWNER     = 'sabbirtechlabs/appointbridge';
	public const COLLATION = 'utf8mb4_unicode_ci';

	/**
	 * Build definitions for both InnoDB engines. Column order is part of the
	 * initial schema contract. The gate and its ownership marker are stable.
	 *
	 * @return array<string, array{columns:array<string,string>, keys:array<string,string>}>
	 */
	public static function tables(): array {
		$id      = 'BIGINT UNSIGNED NOT NULL';
		$pk      = $id . ' AUTO_INCREMENT';
		$int     = 'INT UNSIGNED NOT NULL';
		$tiny    = 'TINYINT UNSIGNED NOT NULL';
		$minutes = 'SMALLINT UNSIGNED NOT NULL';
		$utc     = 'DATETIME NOT NULL';
		$name    = 'VARCHAR(120) NOT NULL';
		$audit   = array(
			'created_utc' => $utc,
			'updated_utc' => $utc,
		);

		return array(
			'schema_gate'         => self::table(
				array(
					'id'             => $tiny,
					'owner'          => 'VARCHAR(64) NOT NULL',
					'schema_version' => $int,
					'maintenance'    => $tiny,
					'target_version' => $int,
					'migration_step' => $int,
				),
				array( 'PRIMARY' => 'id' )
			),
			'mutation_guard'      => self::table(
				array(
					'id'                     => $tiny,
					'zone'                   => 'VARCHAR(64) NOT NULL',
					'horizon_days'           => $minutes,
					'notice_minutes'         => $minutes,
					'retention_days'         => $minutes,
					'mail_template_mask'     => $tiny,
					'privacy_notice_version' => $int,
					'hmac_version'           => $int,
					'hmac_key'               => 'BINARY(32) NOT NULL',
					'read_ip_limit'          => $int,
					'create_ip_limit'        => $int,
					'create_site_limit'      => $int,
					'create_email_limit'     => $int,
					'replay_ip_limit'        => $int,
					'read_site_limit'        => $int,
					'pending_day_limit'      => $int,
					'pending_site_limit'     => $int,
				),
				array( 'PRIMARY' => 'id' )
			),
			'services'            => self::table(
				array(
					'id'               => $pk,
					'name'             => $name,
					'description'      => 'TEXT NOT NULL',
					'display_price'    => 'VARCHAR(32) NULL',
					'duration_minutes' => $minutes,
					'active'           => $tiny,
				) + $audit,
				array(
					'PRIMARY'   => 'id',
					'active_id' => 'active,id',
				)
			),
			'staff'               => self::table(
				array(
					'id'     => $pk,
					'name'   => $name,
					'active' => $tiny,
				) + $audit,
				array(
					'PRIMARY'   => 'id',
					'active_id' => 'active,id',
				)
			),
			'staff_services'      => self::table(
				array(
					'staff_id'   => $id,
					'service_id' => $id,
				),
				array(
					'PRIMARY'       => 'staff_id,service_id',
					'service_staff' => 'service_id,staff_id',
				)
			),
			'working_hours'       => self::table(
				array(
					'staff_id'     => $id,
					'weekday'      => $tiny,
					'start_minute' => $minutes,
					'end_minute'   => $minutes,
				),
				array( 'PRIMARY' => 'staff_id,weekday,start_minute' )
			),
			'schedule_overrides'  => self::table(
				array(
					'staff_id'   => $id,
					'local_date' => 'DATE NOT NULL',
					'mode'       => $tiny,
				),
				array( 'PRIMARY' => 'staff_id,local_date' )
			),
			'override_windows'    => self::table(
				array(
					'staff_id'     => $id,
					'local_date'   => 'DATE NOT NULL',
					'start_minute' => $minutes,
					'end_minute'   => $minutes,
				),
				array( 'PRIMARY' => 'staff_id,local_date,start_minute' )
			),
			'customers'           => self::table(
				array(
					'id'         => $pk,
					'name'       => 'VARCHAR(120) NULL',
					'email'      => 'VARCHAR(254) NULL',
					'email_key'  => 'VARBINARY(254) NULL',
					'phone'      => 'VARCHAR(32) NULL',
					'version'    => $int,
					'erased_utc' => 'DATETIME NULL',
				) + $audit,
				array(
					'PRIMARY'  => 'id',
					'UQ_email' => 'email_key',
					'name_id'  => 'name,id',
				)
			),
			'bookings'            => self::table(
				array(
					'id'                     => $pk,
					'public_ref'             => 'BINARY(16) NULL',
					'customer_id'            => 'BIGINT UNSIGNED NULL',
					'service_id'             => $id,
					'staff_id'               => $id,
					'start_utc'              => $utc,
					'end_utc'                => $utc,
					'zone'                   => 'VARCHAR(64) NOT NULL',
					'offset_seconds'         => 'INT NOT NULL',
					'service_name'           => $name,
					'staff_name'             => $name,
					'duration_minutes'       => $minutes,
					'status'                 => $tiny,
					'version'                => $int,
					'contact_revision'       => $int,
					'contact_name'           => 'VARCHAR(120) NULL',
					'contact_email'          => 'VARCHAR(254) NULL',
					'contact_email_key'      => 'VARBINARY(254) NULL',
					'contact_phone'          => 'VARCHAR(32) NULL',
					'privacy_notice_version' => $int,
					'acknowledged_utc'       => $utc,
					'terminal_utc'           => 'DATETIME NULL',
					'erased_utc'             => 'DATETIME NULL',
				) + $audit,
				array(
					'PRIMARY'             => 'id',
					'UQ_public_ref'       => 'public_ref',
					'start_id'            => 'start_utc,id',
					'status_date'         => 'status,start_utc,id',
					'staff_status_date'   => 'staff_id,status,start_utc,id',
					'service_status_date' => 'service_id,status,start_utc,id',
					'customer_id'         => 'customer_id,id',
					'contact_email_id'    => 'contact_email_key,id',
					'terminal_id'         => 'terminal_utc,id',
					'retention_due'       => 'erased_utc,terminal_utc,id',
				)
			),
			'booking_slots'       => self::table(
				array(
					'staff_id'       => $id,
					'slot_start_utc' => $utc,
					'booking_id'     => $id,
				),
				array(
					'PRIMARY'      => 'staff_id,slot_start_utc',
					'booking_slot' => 'booking_id,slot_start_utc',
				)
			),
			'booking_requests'    => self::table(
				array(
					'scope_digest'        => 'BINARY(32) NOT NULL',
					'key_hash'            => 'BINARY(32) NOT NULL',
					'fingerprint'         => 'BINARY(32) NULL',
					'booking_id'          => 'BIGINT UNSIGNED NULL',
					'receipt_ref'         => 'BINARY(16) NULL',
					'receipt_created_utc' => 'DATETIME NULL',
					'created_utc'         => $utc,
					'expires_utc'         => $utc,
					'tombstone'           => $tiny,
				),
				array(
					'PRIMARY'         => 'scope_digest,key_hash',
					'booking_id'      => 'booking_id',
					'requests_expire' => 'expires_utc,scope_digest,key_hash',
				)
			),
			'booking_events'      => self::table(
				array(
					'id'              => $pk,
					'booking_id'      => $id,
					'booking_version' => $int,
					'event_code'      => $tiny,
					'actor_type'      => $tiny,
					'actor_id'        => 'BIGINT UNSIGNED NULL',
					'old_status'      => 'TINYINT UNSIGNED NULL',
					'new_status'      => 'TINYINT UNSIGNED NULL',
					'reason_code'     => 'TINYINT UNSIGNED NULL',
					'created_utc'     => $utc,
				),
				array(
					'PRIMARY'                  => 'id',
					'UQ_booking_version_event' => 'booking_id,booking_version,event_code',
				)
			),
			'notification_outbox' => self::table(
				array(
					'id'                => $pk,
					'booking_id'        => $id,
					'booking_version'   => $int,
					'event_code'        => $tiny,
					'contact_revision'  => $int,
					'revision'          => $int,
					'state'             => $tiny,
					'attempts'          => $minutes,
					'next_attempt_utc'  => 'DATETIME NULL',
					'lease_token'       => 'BINARY(16) NULL',
					'lease_expires_utc' => 'DATETIME NULL',
					'last_error_code'   => 'TINYINT UNSIGNED NULL',
					'resolved_utc'      => 'DATETIME NULL',
				) + $audit,
				array(
					'PRIMARY'                  => 'id',
					'UQ_booking_version_event' => 'booking_id,booking_version,event_code',
					'outbox_due'               => 'state,next_attempt_utc,id',
					'outbox_leases'            => 'state,lease_expires_utc,id',
				)
			),
			'outbox_resolutions'  => self::table(
				array(
					'id'          => $pk,
					'outbox_id'   => $id,
					'revision'    => $int,
					'actor_id'    => $id,
					'outcome'     => $tiny,
					'created_utc' => $utc,
				),
				array(
					'PRIMARY'       => 'id',
					'outbox_action' => 'outbox_id,id',
				)
			),
			'rate_counters'       => self::table(
				array(
					'bucket_kind'      => $tiny,
					'window_start_utc' => $utc,
					'subject_digest'   => 'BINARY(32) NOT NULL',
					'count'            => $int,
					'expires_utc'      => $utc,
				),
				array(
					'PRIMARY'         => 'bucket_kind,window_start_utc,subject_digest',
					'counters_expire' => 'expires_utc,bucket_kind,window_start_utc,subject_digest',
				)
			),
		);
	}

	private static function table( array $columns, array $keys ): array {
		return array(
			'columns' => $columns,
			'keys'    => $keys,
		);
	}
}
