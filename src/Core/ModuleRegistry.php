<?php
/**
 * Loads the core modules and any module added through the wps_ai_modules filter.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Module registry: each module plugs in without editing Plugin.php.
 *
 * @since 0.1.0
 */
final class ModuleRegistry {

	/**
	 * Ids of the modules registered in this request.
	 *
	 * @since 0.1.0
	 * @var string[]
	 */
	private static $loaded = array();

	/**
	 * Core module classes. Each module ticket adds its one line here; nothing else edits this method.
	 *
	 * @since 0.1.0
	 * @return string[] Fully qualified class names.
	 */
	public static function core_modules(): array {
		return array(
			\WPSwings\AIConnect\Mcp\McpModule::class,
			\WPSwings\AIConnect\Abilities\AbilitiesModule::class,
			\WPSwings\AIConnect\Safety\SafetyModule::class,
			\WPSwings\AIConnect\Jobs\JobsModule::class,
			\WPSwings\AIConnect\Woo\WooModule::class,
			\WPSwings\AIConnect\Auth\AuthModule::class,
			\WPSwings\AIConnect\Admin\AdminModule::class,
			\WPSwings\AIConnect\Health\HealthModule::class,
			\WPSwings\AIConnect\Privacy\PrivacyModule::class,
			\WPSwings\AIConnect\Admin\PermissionsModule::class,
			\WPSwings\AIConnect\Admin\ApprovalNotices::class,
		);
	}

	/**
	 * Instantiate every module, skip the ones that should not load, register the rest.
	 *
	 * @since 0.1.0
	 */
	public static function boot(): void {
		/**
		 * Filters the module classes to load. Add-ons append their Module class names here.
		 *
		 * @since 0.1.0
		 * @param string[] $modules Fully qualified class names implementing Core\Module.
		 */
		$filtered = apply_filters( 'wps_ai_modules', self::core_modules() );
		$classes  = is_array( $filtered ) ? $filtered : self::core_modules();

		$seen = array();
		foreach ( $classes as $class_name ) {
			if ( ! is_string( $class_name ) ) {
				continue;
			}
			$class_name = ltrim( $class_name, '\\' );
			if ( isset( $seen[ $class_name ] ) ) {
				continue;
			}
			$seen[ $class_name ] = true;

			if ( ! class_exists( $class_name ) || ! is_subclass_of( $class_name, Module::class ) ) {
				continue;
			}
			$module = new $class_name();
			if ( ! $module->should_load() ) {
				continue;
			}
			$module->register();
			self::$loaded[] = $module->id();
		}
	}

	/**
	 * Ids of the modules registered in this request.
	 *
	 * @since 0.1.0
	 * @return string[]
	 */
	public static function loaded(): array {
		return self::$loaded;
	}

	/**
	 * Forget loaded modules. Tests only.
	 *
	 * @since 0.1.0
	 */
	public static function reset(): void {
		self::$loaded = array();
	}
}
