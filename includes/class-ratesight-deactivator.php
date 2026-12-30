<?php
/**
 * Fired during plugin deactivation.
 *
 * @package    Ratesight
 * @subpackage Ratesight/includes
 */

defined( 'ABSPATH' ) || die;

class Ratesight_Deactivator {

	public static function deactivate() {
		foreach ( array( 'ratesight_prune_logs', 'ratesight_sync_gsc', 'ratesight_prune_auth_nonces' ) as $event ) {
			$ts = wp_next_scheduled( $event );
			if ( $ts ) {
				wp_unschedule_event( $ts, $event );
			}
		}
		// The existing-images run: no further step while the plugin is off (its state is kept).
		wp_clear_scheduled_hook( 'ratesight_img_existing_step' );
		// Collected CRM pages: the run lock goes; claims stay so nothing is created twice later.
		if ( class_exists( 'Ratesight_CRM_Page_Queue' ) ) {
			Ratesight_CRM_Page_Queue::on_deactivate();
		}
		if ( class_exists( 'Ratesight_Enrollment' ) ) {
			Ratesight_Enrollment::unschedule();
		}
		delete_transient( Ratesight_License::TRANSIENT_KEY );
	}
}
