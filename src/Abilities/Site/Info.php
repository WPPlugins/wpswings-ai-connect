<?php
/**
 * Ability wps-ai/site-info.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Abilities\Site;

use WPSwings\AIConnect\Abilities\AbstractAbility;
use WPSwings\AIConnect\Abilities\Content\ContentItem;
use WPSwings\AIConnect\Safety\Untrusted;

defined( 'ABSPATH' ) || exit;

/**
 * What this site is: name, URLs, language, versions, content types and taxonomies.
 *
 * @since 0.1.0
 */
final class Info extends AbstractAbility {

	/**
	 * Keys of the settings section, the only options it reads (section 10.9).
	 */
	const SETTINGS = array( 'title', 'tagline', 'permalink_structure', 'show_on_front', 'page_on_front', 'page_for_posts', 'posts_per_page', 'date_format', 'time_format', 'start_of_week', 'default_category', 'search_engine_visibility' );

	/**
	 * {@inheritdoc}
	 */
	public function name(): string {
		return 'wps-ai/site-info';
	}

	/**
	 * {@inheritdoc}
	 */
	public function group(): string {
		return 'site';
	}

	/**
	 * {@inheritdoc}
	 */
	public function label(): string {
		return __( 'Site info', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function description(): string {
		return __( 'Describe this WordPress site: name, URLs, language, time zone, versions, and the content types and taxonomies it has. Call it first in a session to learn what the other tools can work with. It changes nothing.', 'wpswings-ai-connect' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'include' => array(
					'type'        => 'array',
					'description' => __( 'Extra sections. "settings" adds read-only site settings.', 'wpswings-ai-connect' ),
					'items'       => array(
						'type' => 'string',
						'enum' => array( 'settings' ),
					),
					'uniqueItems' => true,
				),
			),
			'additionalProperties' => false,
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function output_schema(): array {
		$named = array(
			'type'       => 'object',
			'properties' => array(
				'name'  => array( 'type' => 'string' ),
				'label' => array( 'type' => 'string' ),
			),
		);
		return array(
			'type'       => 'object',
			'properties' => array(
				'name'               => array( 'type' => 'string' ),
				'description'        => array( 'type' => 'string' ),
				'url'                => array( 'type' => 'string' ),
				'home_url'           => array( 'type' => 'string' ),
				'language'           => array( 'type' => 'string' ),
				'timezone'           => array( 'type' => 'string' ),
				'wordpress_version'  => array( 'type' => 'string' ),
				'plugin_version'     => array( 'type' => 'string' ),
				'woocommerce_active' => array( 'type' => 'boolean' ),
				'post_types'         => array(
					'type'  => 'array',
					'items' => $named,
				),
				'taxonomies'         => array(
					'type'  => 'array',
					'items' => $named,
				),
				'settings'           => array(
					'type'       => 'object',
					'properties' => array_fill_keys( self::SETTINGS, array( 'type' => array( 'string', 'integer', 'boolean' ) ) ),
				),
				'summary'            => array( 'type' => 'string' ),
			),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function scope(): string {
		return 'wps.read';
	}

	/**
	 * {@inheritdoc}
	 */
	public function capability(): string {
		return 'read';
	}

	/**
	 * {@inheritdoc}
	 */
	public function annotations(): array {
		return array(
			'readonly'    => true,
			'destructive' => false,
			'idempotent'  => true,
		);
	}

	/**
	 * {@inheritdoc}
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>
	 */
	public function execute( array $input ) {
		$post_types = array();
		foreach ( ContentItem::types() as $type ) {
			$object = get_post_type_object( $type );
			if ( null === $object ) {
				continue;
			}
			$counts       = wp_count_posts( $type );
			$post_types[] = array(
				'name'            => $type,
				'label'           => (string) $object->labels->name,
				'published_count' => isset( $counts->publish ) ? (int) $counts->publish : 0,
			);
		}

		$taxonomies = array();
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			$taxonomies[] = array(
				'name'         => $taxonomy->name,
				'label'        => (string) $taxonomy->labels->name,
				'object_types' => array_values( (array) $taxonomy->object_type ),
			);
		}

		$output = array(
			// Stored HTML-escaped; decoded so the AI reads "Tom & Jerry", inside the wrapper.
			'name'               => Untrusted::wrap( wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ), 'site:0/name' ),
			'description'        => Untrusted::wrap( wp_specialchars_decode( (string) get_option( 'blogdescription' ), ENT_QUOTES ), 'site:0/description' ),
			'url'                => site_url(),
			'home_url'           => home_url(),
			'language'           => (string) get_bloginfo( 'language' ),
			'timezone'           => wp_timezone_string(),
			'wordpress_version'  => (string) get_bloginfo( 'version' ),
			'plugin_version'     => (string) WPS_AI_VERSION,
			'woocommerce_active' => class_exists( 'WooCommerce' ),
			'post_types'         => $post_types,
			'taxonomies'         => $taxonomies,
			'summary'            => __( 'Read site info', 'wpswings-ai-connect' ),
		);
		if ( isset( $input['include'] ) && in_array( 'settings', (array) $input['include'], true ) ) {
			$output['settings'] = self::settings();
		}
		return $output;
	}

	/**
	 * The read-only settings: only the allow-listed options, nothing else from the options table (section 10.9).
	 *
	 * @since 0.1.0
	 * @return array<string, string|int|bool>
	 */
	public static function settings(): array {
		return array(
			'title'                    => Untrusted::wrap( wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ), 'site:0/title' ),
			'tagline'                  => Untrusted::wrap( wp_specialchars_decode( (string) get_option( 'blogdescription' ), ENT_QUOTES ), 'site:0/tagline' ),
			'permalink_structure'      => (string) get_option( 'permalink_structure' ),
			'show_on_front'            => (string) get_option( 'show_on_front' ),
			'page_on_front'            => (int) get_option( 'page_on_front' ),
			'page_for_posts'           => (int) get_option( 'page_for_posts' ),
			'posts_per_page'           => (int) get_option( 'posts_per_page' ),
			'date_format'              => (string) get_option( 'date_format' ),
			'time_format'              => (string) get_option( 'time_format' ),
			'start_of_week'            => (int) get_option( 'start_of_week' ),
			'default_category'         => (int) get_option( 'default_category' ),
			// True when search engines may index the site (blog_public).
			'search_engine_visibility' => '0' !== (string) get_option( 'blog_public' ),
		);
	}
}
