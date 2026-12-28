<?php
/**
 * Personal data exporter and eraser, and the opt-in anonymous stats (docs/ARCHITECTURE.md, section 14).
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Privacy;

use WPSwings\AIConnect\Core\Module;
use WPSwings\AIConnect\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the plugin with Tools › Export Personal Data and Tools › Erase Personal Data.
 *
 * @since 0.1.0
 */
final class PrivacyModule implements Module {

	/**
	 * Key of our exporter and eraser.
	 *
	 * @since 0.1.0
	 */
	const KEY = 'wpswings-ai-connect';

	/**
	 * Module id.
	 *
	 * @since 0.1.0
	 */
	public function id(): string {
		return 'privacy';
	}

	/**
	 * Privacy requests run in wp-admin through admin-ajax; the filters are cheap, so always load.
	 *
	 * @since 0.1.0
	 */
	public function should_load(): bool {
		return true;
	}

	/**
	 * Add hooks only.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'add_eraser' ) );

		// Opt-in anonymous stats: the weekly event follows the setting, and is checked again on
		// each admin page so it comes back if a migration dropped the cron list.
		add_action( Telemetry::HOOK, array( Telemetry::class, 'cron' ) );
		add_action( 'set_transient_wps_ai_health', array( Telemetry::class, 'remember_health' ) );
		add_action( 'add_option_' . Settings::OPTION, array( Telemetry::class, 'sync' ) );
		add_action( 'update_option_' . Settings::OPTION, array( Telemetry::class, 'sync' ) );
		add_action( 'admin_init', array( Telemetry::class, 'sync' ) );
		add_action( 'deactivate_' . plugin_basename( WPS_AI_FILE ), array( Telemetry::class, 'unschedule' ) );
	}

	/**
	 * Add our exporter.
	 *
	 * @since 0.1.0
	 * @param mixed $exporters Registered exporters.
	 * @return array<string, mixed>
	 */
	public function add_exporter( $exporters ): array {
		$exporters                           = is_array( $exporters ) ? $exporters : array();
		$exporters[ self::KEY ]              = array(
			'exporter_friendly_name' => __( 'AI assistant activity and connections', 'wpswings-ai-connect' ),
			'callback'               => array( Exporter::class, 'export' ),
		);
		$exporters[ self::KEY . '-journal' ] = array(
			'exporter_friendly_name' => __( 'Changes AI assistants made (undo history)', 'wpswings-ai-connect' ),
			'callback'               => array( Exporter::class, 'export_journal' ),
		);
		return $exporters;
	}

	/**
	 * Add our eraser.
	 *
	 * @since 0.1.0
	 * @param mixed $erasers Registered erasers.
	 * @return array<string, mixed>
	 */
	public function add_eraser( $erasers ): array {
		$erasers              = is_array( $erasers ) ? $erasers : array();
		$erasers[ self::KEY ] = array(
			'eraser_friendly_name' => __( 'AI assistant activity and connections', 'wpswings-ai-connect' ),
			'callback'             => array( Eraser::class, 'erase' ),
		);
		return $erasers;
	}
}
