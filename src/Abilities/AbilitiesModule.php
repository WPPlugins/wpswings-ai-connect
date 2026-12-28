<?php
/**
 * Abilities module: categories and abilities.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities;

use WPSwings\AIConnect\Core\Module;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the wps-ai-* categories and every ability class in abilities().
 *
 * @since 0.1.0
 */
final class AbilitiesModule implements Module {

	/**
	 * {@inheritdoc}
	 */
	public function id(): string {
		return 'abilities';
	}

	/**
	 * {@inheritdoc}
	 *
	 * Needs the Abilities API (WordPress 6.9+).
	 */
	public function should_load(): bool {
		return function_exists( 'wp_register_ability' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function register(): void {
		add_action( 'wp_abilities_api_categories_init', array( self::class, 'register_categories' ) );
		add_action( 'wp_abilities_api_init', array( self::class, 'register_abilities' ) );
	}

	/**
	 * Ability classes; each tool ticket adds one line.
	 *
	 * @since 0.1.0
	 * @return array<int, class-string<AbstractAbility>>
	 */
	public static function abilities(): array {
		return array(
			Site\Info::class,
			Site\ApprovalStatus::class,
			Site\Undo::class,
			Site\JobStatus::class,
			Content\Search::class,
			Content\Get::class,
			Content\Save::class,
			Content\Publish::class,
			Content\Trash::class,
			Content\BulkUpdate::class,
			Media\Import::class,
			Media\Update::class,
			Taxonomy\ListTerms::class,
			Taxonomy\SaveTerm::class,
			Comments\ListComments::class,
			Comments\Moderate::class,
			Comments\Reply::class,
			Users\ListUsers::class,
			Extensions\ListExtensions::class,
			Menus\ListMenus::class,
			Menus\SaveMenu::class,
			Menus\SaveMenuItem::class,
		);
	}

	/**
	 * Category slug => label and description (section 10.4, M0 groups).
	 *
	 * @since 0.1.0
	 * @return array<string, array{label: string, description: string}>
	 */
	public static function categories(): array {
		return array(
			'wps-ai-site'       => array(
				'label'       => __( 'Site', 'wpswings-ai-connect' ),
				'description' => __( 'Information about this WordPress site.', 'wpswings-ai-connect' ),
			),
			'wps-ai-content'    => array(
				'label'       => __( 'Content', 'wpswings-ai-connect' ),
				'description' => __( 'Posts, pages and other content.', 'wpswings-ai-connect' ),
			),
			'wps-ai-media'      => array(
				'label'       => __( 'Media', 'wpswings-ai-connect' ),
				'description' => __( 'Images and other files in the media library.', 'wpswings-ai-connect' ),
			),
			'wps-ai-taxonomy'   => array(
				'label'       => __( 'Taxonomy', 'wpswings-ai-connect' ),
				'description' => __( 'Categories, tags and other terms.', 'wpswings-ai-connect' ),
			),
			'wps-ai-comments'   => array(
				'label'       => __( 'Comments', 'wpswings-ai-connect' ),
				'description' => __( 'Comments on content.', 'wpswings-ai-connect' ),
			),
			'wps-ai-users'      => array(
				'label'       => __( 'Users', 'wpswings-ai-connect' ),
				'description' => __( 'User accounts and roles.', 'wpswings-ai-connect' ),
			),
			'wps-ai-extensions' => array(
				'label'       => __( 'Extensions', 'wpswings-ai-connect' ),
				'description' => __( 'Installed plugins and themes.', 'wpswings-ai-connect' ),
			),
			'wps-ai-settings'   => array(
				'label'       => __( 'Menus', 'wpswings-ai-connect' ),
				'description' => __( 'Navigation menus.', 'wpswings-ai-connect' ),
			),
		);
	}

	/**
	 * Register the categories. Runs on wp_abilities_api_categories_init.
	 *
	 * @since 0.1.0
	 */
	public static function register_categories(): void {
		foreach ( self::categories() as $slug => $args ) {
			if ( ! wp_has_ability_category( $slug ) ) {
				wp_register_ability_category( $slug, $args );
			}
		}
	}

	/**
	 * Register the abilities. Runs on wp_abilities_api_init.
	 *
	 * @since 0.1.0
	 */
	public static function register_abilities(): void {
		foreach ( self::abilities() as $class ) {
			( new $class() )->register();
		}
	}
}
