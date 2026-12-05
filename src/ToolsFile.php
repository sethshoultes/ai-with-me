<?php
/**
 * Reads and checks a tools file: format 1, a features list, and tools that each name one of those features.
 *
 * @package AIWithMe
 */

namespace AIWithMe;

defined( 'ABSPATH' ) || exit;

final class ToolsFile {

	/** A feature id: lowercase words joined by single hyphens, short enough for a category slug. */
	public const ID_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D';

	/** An ability name, as the Abilities API accepts it. */
	private const NAME_PATTERN = '/^[a-z0-9-]+\/[a-z0-9-]+$/D';

	private const KEYS = array( 'name', 'feature', 'label', 'description', 'input_schema', 'output_schema', 'annotations' );

	/** @var array<string,array|string> Parsed files by path, for this request. */
	private static array $cache = array();

	/**
	 * The file's tools by name, or the first problem found. A file fails as a whole.
	 *
	 * @return array{features: string[], tools: array<string,array>}|string
	 */
	public static function read( string $path ): array|string {
		return self::$cache[ $path ] ??= self::parse( $path );
	}

	/** @return array{features: string[], tools: array<string,array>}|string */
	private static function parse( string $path ): array|string {
		$raw = is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $raw ) {
			return __( 'tools file is missing or unreadable', 'ai-with-me' );
		}
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) || 1 !== ( $data['version'] ?? null ) || ! is_array( $data['tools'] ?? null ) ) {
			return __( 'tools file must have version 1 and a tools list', 'ai-with-me' );
		}
		$features = $data['features'] ?? null;
		if ( ! is_array( $features ) || ! array_is_list( $features ) || array() === $features ) {
			return __( 'tools file must have a features list', 'ai-with-me' );
		}
		foreach ( $features as $id ) {
			if ( ! is_string( $id ) || 1 !== preg_match( self::ID_PATTERN, $id ) ) {
				return __( 'features list has an invalid id', 'ai-with-me' );
			}
		}
		if ( count( array_unique( $features ) ) !== count( $features ) ) {
			return __( 'features list repeats an id', 'ai-with-me' );
		}

		$out = array();
		foreach ( $data['tools'] as $i => $tool ) {
			if ( ! is_array( $tool ) ) {
				/* translators: %s: the tool's position in the tools list. */
				return sprintf( __( 'tool #%s is not an object', 'ai-with-me' ), $i );
			}
			foreach ( self::KEYS as $key ) {
				if ( ! array_key_exists( $key, $tool ) ) {
					/* translators: 1: the tool's position in the tools list, 2: a field name. */
					return sprintf( __( 'tool #%1$s is missing \'%2$s\'', 'ai-with-me' ), $i, $key );
				}
			}
			$name = $tool['name'];
			if ( ! is_string( $name ) || 1 !== preg_match( self::NAME_PATTERN, $name ) ) {
				/* translators: %s: the tool's position in the tools list. */
				return sprintf( __( 'tool #%s has an invalid name', 'ai-with-me' ), $i );
			}
			if ( isset( $out[ $name ] ) ) {
				/* translators: %s: tool name. */
				return sprintf( __( 'duplicate tool name \'%s\'', 'ai-with-me' ), $name );
			}
			if ( ! in_array( $tool['feature'], $features, true ) ) {
				/* translators: %s: tool name. */
				return sprintf( __( '\'%s\' names a feature the features list does not have', 'ai-with-me' ), $name );
			}
			foreach ( array( 'input_schema', 'output_schema' ) as $schema_key ) {
				$schema = $tool[ $schema_key ];
				if ( ! is_array( $schema ) || 'object' !== ( $schema['type'] ?? null ) || false !== ( $schema['additionalProperties'] ?? null ) ) {
					/* translators: 1: tool name, 2: input_schema or output_schema. */
					return sprintf( __( '\'%1$s\' %2$s must be an object schema with additionalProperties false', 'ai-with-me' ), $name, $schema_key );
				}
			}
			$annotations = $tool['annotations'];
			if ( ! is_array( $annotations ) ) {
				/* translators: %s: tool name. */
				return sprintf( __( '\'%s\' annotations must be an object', 'ai-with-me' ), $name );
			}
			foreach ( array( 'readonly', 'destructive', 'idempotent' ) as $flag ) {
				if ( ! isset( $annotations[ $flag ] ) || ! is_bool( $annotations[ $flag ] ) ) {
					/* translators: 1: tool name, 2: annotation name. */
					return sprintf( __( '\'%1$s\' annotation \'%2$s\' must be a boolean', 'ai-with-me' ), $name, $flag );
				}
			}
			$out[ $name ] = $tool;
		}
		return array(
			'features' => $features,
			'tools'    => $out,
		);
	}
}
