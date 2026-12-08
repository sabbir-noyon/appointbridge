<?php
/**
 * AppointBridge role capabilities.
 */

namespace SabbirTechLabs\AppointBridge;

final class Capabilities {
	public const MANAGE_BOOKINGS           = 'appointbridge_manage_bookings';
	public const MANAGE_SERVICES           = 'appointbridge_manage_services';
	public const MANAGE_SETTINGS           = 'appointbridge_manage_settings';
	public const VIEW_CUSTOMERS            = 'appointbridge_view_customers';
	public const EDIT_CUSTOMERS            = 'appointbridge_edit_customers';
	public const RECONCILE_NOTIFICATIONS   = 'appointbridge_reconcile_notifications';
	public const OPERATIONS_VERSION_OPTION = 'appointbridge_operations_capability_version';

	private const ALL = array(
		self::MANAGE_BOOKINGS,
		self::MANAGE_SERVICES,
		self::MANAGE_SETTINGS,
		self::VIEW_CUSTOMERS,
		self::EDIT_CUSTOMERS,
		self::RECONCILE_NOTIFICATIONS,
	);

	public static function grantToAdministrator(): void {
		$role = get_role( 'administrator' );
		if ( null === $role ) {
			return;
		}

		foreach ( self::ALL as $capability ) {
			if ( empty( $role->capabilities[ $capability ] ) ) {
				$role->add_cap( $capability );
			}
		}
	}

	public static function upgradeIfNeeded(): void {
		if ( 1 !== (int) get_option( self::OPERATIONS_VERSION_OPTION, 0 ) ) {
			self::grantToAdministrator();
			update_option( self::OPERATIONS_VERSION_OPTION, 1, false );
		}
	}

	public static function revokeFromRoles(): void {
		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( self::ALL as $capability ) {
				if ( array_key_exists( $capability, $role->capabilities ) ) {
					$role->remove_cap( $capability );
				}
			}
		}
	}
}
