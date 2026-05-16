<?php
/**
 * Registers class aliases so module references resolve to safe stubs.
 *
 * Free code calls GoogleCalendarModule::sync_booking() after booking status
 * changes. This alias resolves that reference to a lightweight stub that
 * returns safe defaults (null, empty arrays).
 *
 * @package LiteCal
 */

namespace LiteCal\Compatibility;

class ModuleCompat {

	/**
	 * Registers class aliases so module references resolve to safe stubs.
	 */
	public static function register_aliases() {
		$map = array(
			'\\LiteCal\\Modules\\Calendar\\GoogleCalendar\\GoogleCalendarModule' => '\\LiteCal\\Compatibility\\Fallbacks\\GoogleCalendarModule',
		);

		foreach ( $map as $target => $fallback ) {
			if ( ! class_exists( $target, true ) && class_exists( $fallback, true ) ) {
				class_alias( $fallback, $target );
			}
		}
	}
}
