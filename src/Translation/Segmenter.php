<?php
/**
 * Splits content into translatable passages and puts translations back.
 *
 * @package Tonguana
 */

namespace Tonguana\Translation;

defined( 'ABSPATH' ) || exit;

/**
 * Block-aware segmentation.
 *
 * A post becomes a list of segments: its title, its excerpt, each block's
 * HTML pieces that contain readable text, readable HTML attributes (alt,
 * title, placeholder, aria-label) and a short list of block attributes that
 * blocks keep in their comment delimiter (search labels, navigation link
 * labels…). Rebuilding walks the same tree and swaps each piece for its
 * translation, then serializes the blocks, so the markup stays valid: block
 * structure, attributes and non-text markup are never touched.
 *
 * A segment's key is a hash of its kind and source text. Translations are
 * stored by key, so identical passages share one translation, unchanged
 * passages keep theirs when the source is edited, and a changed passage
 * simply has no translation yet (which is how out-of-date passages are found).
 */
final class Segmenter {

	const KIND_TITLE   = 'title';
	const KIND_EXCERPT = 'excerpt';
	const KIND_HTML    = 'html';
	const KIND_ATTR    = 'attr';
	const KIND_META    = 'meta';

	/** HTML attributes whose values people read. */
	const HTML_ATTRIBUTES = array( 'alt', 'title', 'placeholder', 'aria-label' );

	/**
	 * Segments of a post, in reading order, without duplicates.
	 *
	 * @param \WP_Post $post Post.
	 * @return array<string, array{key: string, kind: string, format: string, text: string, label: string}> Keyed by segment key.
	 */
	public function segments( \WP_Post $post ): array {
		$segments = array();
		$this->add( $segments, self::KIND_TITLE, 'text', $post->post_title, __( 'Title', 'tonguana' ) );
		$this->add( $segments, self::KIND_EXCERPT, 'text', $post->post_excerpt, __( 'Excerpt', 'tonguana' ) );
		foreach ( self::meta_passages( $post ) as $passage ) {
			$this->add( $segments, self::KIND_META, $passage['format'], $passage['text'], $passage['label'] );
		}
		$builder = self::builder( $post );
		if ( $builder ) {
			foreach ( $builder->passages( $post ) as $passage ) {
				$this->add( $segments, self::builder_kind( (string) $passage['format'] ), (string) $passage['format'], (string) $passage['text'], (string) $passage['label'] );
			}
			return $segments;
		}
		$this->walk(
			parse_blocks( $post->post_content ),
			function ( string $kind, string $format, string $text, string $label ) use ( &$segments ) {
				$this->add( $segments, $kind, $format, $text, $label );
				return $text;
			}
		);
		return $segments;
	}

	/**
	 * Builds the translated title, excerpt and content from the source post and
	 * a set of translations (segment key => text). Passages with no
	 * translation keep the source text.
	 *
	 * @param \WP_Post              $source       Source post.
	 * @param array<string, string> $translations Translations by segment key.
	 * @param string                $lang         Target language (page builders map links with it).
	 * @return array{post_title: string, post_excerpt: string, post_content: string, meta: array<string, string>, builder: array|null}
	 */
	public function rebuild( \WP_Post $source, array $translations, string $lang = '' ): array {
		$swap    = function ( string $kind, string $format, string $text ) use ( $translations ) {
			foreach ( array_unique( array( self::key( $kind, $text ), self::legacy_key( $kind, $text ) ) ) as $key ) {
				if ( isset( $translations[ $key ] ) && '' !== $translations[ $key ] ) {
					return self::KIND_HTML === $kind ? self::rewrap_heading( $text, $translations[ $key ] ) : $translations[ $key ];
				}
			}
			return $text;
		};
		$content = $source->post_content;
		$builder = self::builder( $source );
		$built   = null;
		if ( $builder ) {
			// The builder writes the translation's post_content itself when it saves.
			$built = array(
				'builder' => $builder,
				'data'    => $builder->rebuild(
					$source,
					static function ( string $text, string $format ) use ( $swap ) {
						return $swap( self::builder_kind( $format ), $format, $text );
					},
					$lang
				),
			);
		} elseif ( '' !== trim( $content ) ) {
			$blocks  = $this->walk( parse_blocks( $content ), $swap );
			$content = serialize_blocks( $blocks );
		}
		$meta = array();
		foreach ( self::meta_passages( $source ) as $meta_key => $passage ) {
			$meta[ $meta_key ] = $swap( self::KIND_META, $passage['format'], $passage['text'] );
		}
		return array(
			'post_title'   => $swap( self::KIND_TITLE, 'text', $source->post_title ),
			'post_excerpt' => '' === trim( $source->post_excerpt ) ? '' : $swap( self::KIND_EXCERPT, 'text', $source->post_excerpt ),
			'post_content' => $content,
			'meta'         => $meta,
			'builder'      => $built,
		);
	}

	/**
	 * The page builder that handles a post, if any.
	 *
	 * @param \WP_Post $post Post.
	 */
	private static function builder( \WP_Post $post ): ?PageBuilder {
		/**
		 * Filters the page builders (objects implementing
		 * Tonguana\Translation\PageBuilder). The first that handles a
		 * post provides its passages instead of post_content.
		 *
		 * @param PageBuilder[] $builders Builders.
		 * @param \WP_Post      $post     Post.
		 */
		foreach ( (array) apply_filters( 'tonguana_page_builders', array(), $post ) as $builder ) {
			if ( $builder instanceof PageBuilder && $builder->handles( $post ) ) {
				return $builder;
			}
		}
		return null;
	}

	/**
	 * Segment kind for a page-builder text: HTML passages share keys with
	 * block HTML, plain ones with attributes.
	 *
	 * @param string $format 'html' or 'text'.
	 */
	private static function builder_kind( string $format ): string {
		return 'html' === $format ? self::KIND_HTML : self::KIND_ATTR;
	}

	/**
	 * Custom fields of a post that are translated (see Content\MetaFields).
	 *
	 * @param \WP_Post $post Post.
	 * @return array<string, array{text: string, format: string, label: string}> By meta key.
	 */
	private static function meta_passages( \WP_Post $post ): array {
		/**
		 * Filters the custom-field passages of a post: meta key => [text, format ('text' or 'html'), label].
		 *
		 * @param array    $passages Passages.
		 * @param \WP_Post $post     Post.
		 */
		$passages = (array) apply_filters( 'tonguana_meta_passages', array(), $post );
		$clean    = array();
		foreach ( $passages as $meta_key => $passage ) {
			if ( is_array( $passage ) && isset( $passage['text'] ) && is_string( $passage['text'] ) && '' !== trim( $passage['text'] ) ) {
				$clean[ (string) $meta_key ] = array(
					'text'   => $passage['text'],
					'format' => isset( $passage['format'] ) && 'html' === $passage['format'] ? 'html' : 'text',
					'label'  => isset( $passage['label'] ) ? (string) $passage['label'] : (string) $meta_key,
				);
			}
		}
		return $clean;
	}

	/**
	 * The key of a passage.
	 *
	 * @param string $kind Segment kind.
	 * @param string $text Source text.
	 */
	public static function key( string $kind, string $text ): string {
		// A heading is keyed by its text and inline formatting only, so
		// changing its level, class or anchor keeps its translation.
		$heading = self::KIND_HTML === $kind ? self::heading_parts( $text ) : null;
		if ( $heading ) {
			return substr( md5( "heading\0" . trim( $heading['inner'] ) ), 0, 16 );
		}
		return self::legacy_key( $kind, $text );
	}

	/**
	 * The key a passage had before headings were keyed by text only (the
	 * same as key() for everything but headings).
	 *
	 * @param string $kind Segment kind.
	 * @param string $text Source text.
	 */
	public static function legacy_key( string $kind, string $text ): string {
		// Titles and excerpts are plain text like attributes; HTML pieces are their own kind.
		$family = self::KIND_HTML === $kind ? 'html' : 'text';
		return substr( md5( $family . "\0" . trim( $text ) ), 0, 16 );
	}

	/**
	 * Splits a passage that is exactly one heading element into its opening
	 * tag, inner HTML and closing tag.
	 *
	 * @param string $html Passage.
	 * @return array{open: string, inner: string, close: string}|null Null when it is not a single heading.
	 */
	public static function heading_parts( string $html ): ?array {
		if ( ! preg_match( '#^<(h[1-6])(\s[^>]*)?>(.*)</\1\s*>$#is', trim( $html ), $m ) ) {
			return null;
		}
		// Two headings in one passage are not "one heading".
		if ( preg_match( '#</?h[1-6]\b#i', $m[3] ) ) {
			return null;
		}
		return array(
			'open'  => '<' . $m[1] . $m[2] . '>',
			'inner' => $m[3],
			'close' => '</' . $m[1] . '>',
		);
	}

	/**
	 * Translations stored under a passage's legacy key, moved to its key.
	 *
	 * @param array<string, string> $stored   Stored translations by key.
	 * @param array<string, array>  $segments Current passages by key.
	 * @return array<string, string>
	 */
	public static function upgrade_keys( array $stored, array $segments ): array {
		foreach ( $segments as $key => $segment ) {
			if ( isset( $stored[ $key ] ) ) {
				continue;
			}
			$legacy = self::legacy_key( (string) $segment['kind'], (string) $segment['text'] );
			if ( $legacy !== $key && isset( $stored[ $legacy ] ) ) {
				$stored[ $key ] = $stored[ $legacy ];
				unset( $stored[ $legacy ] );
			}
		}
		return $stored;
	}

	/**
	 * A heading's translation inside the source heading's current tags, so
	 * a new level, class or anchor in the source carries over.
	 *
	 * @param string $source      Source passage.
	 * @param string $translation Stored translation.
	 */
	public static function rewrap_heading( string $source, string $translation ): string {
		$heading = self::heading_parts( $source );
		if ( ! $heading ) {
			return $translation;
		}
		$translated = self::heading_parts( $translation );
		$inner      = $translated ? $translated['inner'] : trim( $translation );
		// Keep the source's spacing around the element.
		$core = trim( $source );
		return substr( $source, 0, (int) strpos( $source, $core ) ) . $heading['open'] . $inner . $heading['close'] . substr( $source, (int) strpos( $source, $core ) + strlen( $core ) );
	}

	/**
	 * Block attributes kept in the block comment that hold readable text.
	 *
	 * @return array<string, string[]> Block name => attribute names.
	 */
	public static function block_attributes(): array {
		/**
		 * Filters the block attributes (stored in the block comment) that are translated.
		 *
		 * @param array<string, string[]> $attributes Block name => attribute names.
		 */
		return (array) apply_filters(
			'tonguana_translatable_block_attributes',
			array(
				'core/search'                    => array( 'label', 'placeholder', 'buttonText' ),
				'core/navigation-link'           => array( 'label', 'title', 'description' ),
				'core/navigation-submenu'        => array( 'label', 'title', 'description' ),
				'core/social-link'               => array( 'label' ),
				'core/read-more'                 => array( 'content' ),
				'core/post-excerpt'              => array( 'moreText' ),
				'core/query-pagination-next'     => array( 'label' ),
				'core/query-pagination-previous' => array( 'label' ),
				'core/post-navigation-link'      => array( 'label' ),
				'core/comments-title'            => array( 'singleCommentLabel', 'multipleCommentsLabel' ),
			)
		);
	}

	/**
	 * Walks blocks, calling $visit for every readable passage and replacing
	 * the passage with what $visit returns.
	 *
	 * @param array    $blocks Parsed blocks.
	 * @param callable $visit  fn( string $kind, string $format, string $text, string $label ): string.
	 * @return array Blocks with passages replaced.
	 */
	private function walk( array $blocks, callable $visit ): array {
		$attributes = self::block_attributes();
		foreach ( $blocks as $i => $block ) {
			$name  = (string) ( $block['blockName'] ?? '' );
			$label = '' === $name ? __( 'Text', 'tonguana' ) : $this->label( $name );

			// Block attributes kept in the comment delimiter.
			foreach ( $attributes[ $name ] ?? array() as $attribute ) {
				if ( isset( $block['attrs'][ $attribute ] ) && is_string( $block['attrs'][ $attribute ] ) && $this->readable( $block['attrs'][ $attribute ] ) ) {
					$block['attrs'][ $attribute ] = $visit( self::KIND_ATTR, 'text', $block['attrs'][ $attribute ], $label );
				}
			}

			// HTML pieces between inner blocks.
			foreach ( $block['innerContent'] ?? array() as $c => $chunk ) {
				if ( ! is_string( $chunk ) ) {
					continue;
				}
				$block['innerContent'][ $c ] = '' === $name ? $this->visit_freeform( $chunk, $visit, $label ) : $this->visit_chunk( $chunk, $visit, $label );
			}
			$block['innerHTML'] = implode( '', array_filter( $block['innerContent'] ?? array(), 'is_string' ) );

			if ( ! empty( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = $this->walk( $block['innerBlocks'], $visit );
			}
			$blocks[ $i ] = $block;
		}//end foreach
		return $blocks;
	}

	/**
	 * Classic (non-block) content: one passage per paragraph.
	 *
	 * @param string   $html  HTML.
	 * @param callable $visit Visitor.
	 * @param string   $label Label.
	 */
	private function visit_freeform( string $html, callable $visit, string $label ): string {
		$parts = preg_split( '/(\n\s*\n)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( (array) $parts as $p => $part ) {
			if ( 0 === $p % 2 ) {
				$parts[ $p ] = $this->visit_chunk( (string) $part, $visit, $label );
			}
		}
		return implode( '', (array) $parts );
	}

	/**
	 * One HTML piece: its readable text as a passage, then readable attributes.
	 *
	 * @param string   $chunk HTML.
	 * @param callable $visit Visitor.
	 * @param string   $label Label.
	 */
	private function visit_chunk( string $chunk, callable $visit, string $label ): string {
		if ( $this->readable( wp_strip_all_tags( $chunk ) ) ) {
			$core     = trim( $chunk );
			$position = strpos( $chunk, $core );
			$replaced = $visit( self::KIND_HTML, 'html', $core, $label );
			$chunk    = substr( $chunk, 0, (int) $position ) . $replaced . substr( $chunk, (int) $position + strlen( $core ) );
		}
		return $this->visit_html_attributes( $chunk, $visit, $label );
	}

	/**
	 * Readable HTML attribute values (alt="…" and friends).
	 *
	 * @param string   $html  HTML.
	 * @param callable $visit Visitor.
	 * @param string   $label Label.
	 */
	private function visit_html_attributes( string $html, callable $visit, string $label ): string {
		if ( ! class_exists( '\WP_HTML_Tag_Processor' ) ) {
			return $html;
		}
		$processor = new \WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag() ) {
			foreach ( self::HTML_ATTRIBUTES as $attribute ) {
				$value = $processor->get_attribute( $attribute );
				if ( is_string( $value ) && $this->readable( $value ) ) {
					$translated = $visit( self::KIND_ATTR, 'text', $value, $label );
					if ( $translated !== $value ) {
						$processor->set_attribute( $attribute, $translated );
					}
				}
			}
		}
		return $processor->get_updated_html();
	}

	/**
	 * Whether text contains anything worth translating (letters, not just
	 * whitespace, punctuation or numbers).
	 *
	 * @param string $text Text.
	 */
	private function readable( string $text ): bool {
		return 1 === preg_match( '/\p{L}/u', html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Adds a segment once.
	 *
	 * @param array  $segments Segments so far.
	 * @param string $kind     Kind.
	 * @param string $format   'html' or 'text'.
	 * @param string $text     Source text.
	 * @param string $label    Label.
	 */
	private function add( array &$segments, string $kind, string $format, string $text, string $label ): void {
		$text = trim( $text );
		if ( '' === $text || ! $this->readable( wp_strip_all_tags( $text ) ) ) {
			return;
		}
		$key = self::key( $kind, $text );
		if ( ! isset( $segments[ $key ] ) ) {
			$segments[ $key ] = array(
				'key'    => $key,
				'kind'   => $kind,
				'format' => $format,
				'text'   => $text,
				'label'  => $label,
			);
		}
	}

	/**
	 * Human-readable block name, e.g. "Paragraph".
	 *
	 * @param string $name Block name.
	 */
	private function label( string $name ): string {
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
		if ( $type && ! empty( $type->title ) ) {
			return (string) $type->title;
		}
		$short = substr( (string) strrchr( '/' . $name, '/' ), 1 );
		return ucfirst( str_replace( '-', ' ', $short ) );
	}
}
