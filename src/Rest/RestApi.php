<?php
/**
 * REST API support.
 *
 * @package Tonguana
 */

namespace Tonguana\Rest;

use Tonguana\Frontend\Alternates;
use Tonguana\Language\LanguageRegistry;
use Tonguana\Settings;
use Tonguana\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Language support in the REST API, for headless sites, apps and imports.
 *
 * - Collections of translated post types and taxonomies take `lang`
 *   (a language code, or `all`), e.g. /wp/v2/posts?lang=fr.
 * - Items get a `lang` field (writable by anyone who can edit the item) and
 *   a read-only `translations` field: language code => id of each version.
 * - /tonguana/v1/languages lists the languages, and
 *   /tonguana/v1/translations/post/<id> (or term/<id>) returns each
 *   version's id, title and URL, which is what a language switcher needs.
 *
 * Lists stay at a fixed number of queries: the language rows are loaded in
 * one batch, and the translations' posts in one more.
 */
final class RestApi {

	const NAMESPACE_V1 = 'tonguana/v1';

	/**
	 * Languages.
	 *
	 * @var LanguageRegistry
	 */
	private $languages;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Translations.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Alternates.
	 *
	 * @var Alternates
	 */
	private $alternates;

	/**
	 * Depth of REST dispatches in progress (the list priming only runs there).
	 *
	 * @var int
	 */
	private $dispatching = 0;

	/**
	 * Constructor.
	 *
	 * @param LanguageRegistry      $languages    Languages.
	 * @param Settings              $settings     Settings.
	 * @param TranslationRepository $translations Translations.
	 * @param Alternates            $alternates   Alternates.
	 */
	public function __construct( LanguageRegistry $languages, Settings $settings, TranslationRepository $translations, Alternates $alternates ) {
		$this->languages    = $languages;
		$this->settings     = $settings;
		$this->translations = $translations;
		$this->alternates   = $alternates;
	}

	/**
	 * Registers hooks.
	 */
	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register' ) );
	}

	/**
	 * Registers fields, parameters and routes.
	 */
	public function register(): void {
		foreach ( $this->settings->post_types() as $post_type ) {
			$object = get_post_type_object( $post_type );
			if ( ! $object || empty( $object->show_in_rest ) ) {
				continue;
			}
			$this->register_fields( $post_type, TranslationRepository::TYPE_POST );
			add_filter( "rest_{$post_type}_collection_params", array( $this, 'collection_params' ) );
			add_filter( "rest_{$post_type}_query", array( $this, 'query_args' ), 10, 2 );
		}
		foreach ( $this->settings->taxonomies() as $taxonomy ) {
			$object = get_taxonomy( $taxonomy );
			if ( ! $object || empty( $object->show_in_rest ) ) {
				continue;
			}
			$this->register_fields( $taxonomy, TranslationRepository::TYPE_TERM );
			add_filter( "rest_{$taxonomy}_collection_params", array( $this, 'collection_params' ) );
			add_filter( "rest_{$taxonomy}_query", array( $this, 'query_args' ), 10, 2 );
		}
		add_filter( 'the_posts', array( $this, 'prime_translations' ), 20 );
		add_filter( 'rest_pre_dispatch', array( $this, 'dispatch_starts' ), 0 );
		add_filter( 'rest_post_dispatch', array( $this, 'dispatch_ends' ), PHP_INT_MAX );

		register_rest_route(
			self::NAMESPACE_V1,
			'/languages',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_languages' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/translations/(?P<type>post|term)/(?P<id>\d+)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_versions' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'type' => array(
						'type' => 'string',
						'enum' => array( TranslationRepository::TYPE_POST, TranslationRepository::TYPE_TERM ),
					),
					'id'   => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
			)
		);
	}

	/**
	 * Adds the lang and translations fields to one object type.
	 *
	 * @param string $object_type Post type or taxonomy.
	 * @param string $kind        TranslationRepository::TYPE_POST or TYPE_TERM.
	 */
	private function register_fields( string $object_type, string $kind ): void {
		$codes = $this->languages->codes();
		register_rest_field(
			$object_type,
			'lang',
			array(
				'get_callback'    => function ( $item ) use ( $kind ) {
					return $this->language_of( $kind, (int) $item['id'] );
				},
				'update_callback' => function ( $value, $item ) use ( $kind ) {
					$id     = TranslationRepository::TYPE_POST === $kind ? (int) $item->ID : (int) $item->term_id;
					$result = $this->translations->set_language( $kind, $id, (string) $value );
					return is_wp_error( $result ) ? new \WP_Error( $result->get_error_code(), $result->get_error_message(), array( 'status' => 400 ) ) : true;
				},
				'schema'          => array(
					'description' => __( 'Language code of the item.', 'tonguana' ),
					'type'        => 'string',
					'enum'        => $codes,
					'context'     => array( 'view', 'edit', 'embed' ),
				),
			)
		);
		register_rest_field(
			$object_type,
			'translations',
			array(
				'get_callback' => function ( $item, $field, $request ) use ( $kind ) {
					return (object) $this->visible_translations( $kind, (int) $item['id'], 'edit' === $request['context'] );
				},
				'schema'       => array(
					'description'          => __( 'Ids of the item\'s language versions, by language code, the item itself included.', 'tonguana' ),
					'type'                 => 'object',
					'additionalProperties' => array( 'type' => 'integer' ),
					'context'              => array( 'view', 'edit', 'embed' ),
					'readonly'             => true,
				),
			)
		);
	}

	/**
	 * Adds `lang` to a collection's parameters.
	 *
	 * @param array $params Parameters.
	 * @return array
	 */
	public function collection_params( $params ): array {
		$params         = (array) $params;
		$params['lang'] = array(
			'description' => __( 'Limit results to one language, or "all" for every language.', 'tonguana' ),
			'type'        => 'string',
			'enum'        => array_merge( $this->languages->codes(), array( 'all' ) ),
		);
		return $params;
	}

	/**
	 * Passes `lang` to the query.
	 *
	 * @param array            $args    Query arguments.
	 * @param \WP_REST_Request $request Request.
	 * @return array
	 */
	public function query_args( $args, $request ): array {
		$args = (array) $args;
		$lang = $request instanceof \WP_REST_Request ? (string) $request->get_param( 'lang' ) : '';
		if ( '' !== $lang ) {
			$args['lang'] = $lang;
		}
		return $args;
	}

	/**
	 * Loads the posts of a REST list's translations in one query, so the
	 * translations field costs nothing per item.
	 *
	 * @param mixed $posts Posts.
	 * @return mixed
	 */
	public function prime_translations( $posts ) {
		if ( ! is_array( $posts ) || ! $posts || $this->dispatching < 1 ) {
			return $posts;
		}
		$ids = array();
		foreach ( $posts as $post ) {
			if ( $post instanceof \WP_Post && $this->settings->is_translated_post_type( $post->post_type ) ) {
				$ids[] = (int) $post->ID;
			}
		}
		if ( ! $ids ) {
			return $posts;
		}
		$this->translations->prime( TranslationRepository::TYPE_POST, $ids );
		$all = array();
		foreach ( $ids as $id ) {
			$all = array_merge( $all, array_values( $this->translations->get_translations( TranslationRepository::TYPE_POST, $id ) ) );
		}
		_prime_post_caches( array_diff( array_unique( array_map( 'intval', $all ) ), $ids ), false, false );
		return $posts;
	}

	/**
	 * Marks the start of a REST dispatch.
	 *
	 * @param mixed $result Short-circuit result, passed through.
	 * @return mixed
	 */
	public function dispatch_starts( $result ) {
		++$this->dispatching;
		return $result;
	}

	/**
	 * Marks the end of a REST dispatch.
	 *
	 * @param mixed $response Response, passed through.
	 * @return mixed
	 */
	public function dispatch_ends( $response ) {
		$this->dispatching = max( 0, $this->dispatching - 1 );
		return $response;
	}

	/**
	 * GET /tonguana/v1/languages.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_languages() {
		$default = $this->languages->default_language();
		$list    = array();
		foreach ( $this->languages->all() as $code => $language ) {
			$list[] = array(
				'code'        => $code,
				'locale'      => $language->locale(),
				'hreflang'    => \Tonguana\Frontend\Hreflang::hreflang_code( $code ),
				'name'        => $language->name(),
				'native_name' => $language->native_name(),
				'rtl'         => $language->is_rtl(),
				'default'     => $default && $default->code() === $code,
				'home_url'    => $this->alternates->home( $code ),
			);
		}
		return rest_ensure_response( $list );
	}

	/**
	 * GET /tonguana/v1/translations/<type>/<id>: each language
	 * version the requester may see, with its title and URL.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_versions( $request ) {
		$kind = (string) $request['type'];
		$id   = (int) $request['id'];
		if ( ! $this->readable( $kind, $id ) ) {
			return new \WP_Error( 'rest_not_found', __( 'Not found.', 'tonguana' ), array( 'status' => 404 ) );
		}
		$versions = array();
		foreach ( $this->visible_translations( $kind, $id, false ) as $code => $version_id ) {
			if ( TranslationRepository::TYPE_POST === $kind ) {
				$title = get_the_title( $version_id );
				$url   = (string) get_permalink( $version_id );
			} else {
				$term  = get_term( $version_id );
				$title = $term instanceof \WP_Term ? $term->name : '';
				$link  = $term instanceof \WP_Term ? get_term_link( $term ) : '';
				$url   = is_string( $link ) ? $link : '';
			}
			$versions[] = array(
				'lang'  => $code,
				'id'    => $version_id,
				'title' => html_entity_decode( (string) $title, ENT_QUOTES, 'UTF-8' ),
				'url'   => $url,
			);
		}
		return rest_ensure_response( $versions );
	}

	/**
	 * Language code of an object; untagged content is the default language.
	 *
	 * @param string $kind Object kind.
	 * @param int    $id   Object id.
	 */
	private function language_of( string $kind, int $id ): string {
		$lang = $this->translations->get_language( $kind, $id );
		if ( null !== $lang ) {
			return $lang;
		}
		$default = $this->languages->default_language();
		return $default ? $default->code() : '';
	}

	/**
	 * Translations the current user may see.
	 *
	 * @param string $kind Object kind.
	 * @param int    $id   Object id.
	 * @param bool   $edit Whether the edit context was asked for.
	 * @return array<string, int>
	 */
	private function visible_translations( string $kind, int $id, bool $edit ): array {
		$group = $this->translations->get_translations( $kind, $id );
		if ( ! $group ) {
			return array( $this->language_of( $kind, $id ) => $id );
		}
		$visible = array();
		foreach ( $group as $code => $version_id ) {
			$version_id = (int) $version_id;
			if ( $version_id === $id || ! $this->languages->exists( $code ) ) {
				if ( $version_id === $id ) {
					$visible[ $code ] = $version_id;
				}
				continue;
			}
			if ( TranslationRepository::TYPE_TERM === $kind || $this->post_visible( $version_id, $edit ) ) {
				$visible[ $code ] = $version_id;
			}
		}
		return $visible;
	}

	/**
	 * Whether a post version may be listed.
	 *
	 * @param int  $id   Post id.
	 * @param bool $edit Edit context.
	 */
	private function post_visible( int $id, bool $edit ): bool {
		$post = get_post( $id );
		if ( ! $post ) {
			return false;
		}
		if ( 'publish' === $post->post_status ) {
			return true;
		}
		return $edit && current_user_can( 'read_post', $id );
	}

	/**
	 * Whether the requester may see an object at all.
	 *
	 * @param string $kind Object kind.
	 * @param int    $id   Object id.
	 */
	private function readable( string $kind, int $id ): bool {
		if ( TranslationRepository::TYPE_TERM === $kind ) {
			$term = get_term( $id );
			// Only public taxonomies, unless the user may edit the term.
			return $term instanceof \WP_Term && $this->settings->is_translated_taxonomy( $term->taxonomy )
				&& ( is_taxonomy_viewable( $term->taxonomy ) || current_user_can( 'edit_term', $id ) );
		}
		$post = get_post( $id );
		if ( ! $post || ! $this->settings->is_translated_post_type( $post->post_type ) ) {
			return false;
		}
		return 'publish' === $post->post_status || current_user_can( 'read_post', $id );
	}
}
