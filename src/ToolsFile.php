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
			return 'tools file is missing or unreadable';
		}
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) || 1 !== ( $data['version'] ?? null ) || ! is_array( $data['tools'] ?? null ) ) {
			return 'tools file must have version 1 and a tools list';
		}
		$features = $data['features'] ?? null;
		if ( ! is_array( $features ) || ! array_is_list( $features ) || array() === $features ) {
			return 'tools file must have a features list';
		}
		foreach ( $features as $id ) {
			if ( ! is_string( $id ) || 1 !== preg_match( self::ID_PATTERN, $id ) ) {
				return 'features list has an invalid id';
			}
		}
		if ( count( array_unique( $features ) ) !== count( $features ) ) {
			return 'features list repeats an id';
		}

		$out = array();
		foreach ( $data['tools'] as $i => $tool ) {
			if ( ! is_array( $tool ) ) {
				return "tool #{$i} is not an object";
			}
			foreach ( self::KEYS as $key ) {
				if ( ! array_key_exists( $key, $tool ) ) {
					return "tool #{$i} is missing '{$key}'";
				}
			}
			$name = $tool['name'];
			if ( ! is_string( $name ) || 1 !== preg_match( self::NAME_PATTERN, $name ) ) {
				return "tool #{$i} has an invalid name";
			}
			if ( isset( $out[ $name ] ) ) {
				return "duplicate tool name '{$name}'";
			}
			if ( ! in_array( $tool['feature'], $features, true ) ) {
				return "'{$name}' names a feature the features list does not have";
			}
			foreach ( array( 'input_schema', 'output_schema' ) as $schema_key ) {
				$schema = $tool[ $schema_key ];
				if ( ! is_array( $schema ) || 'object' !== ( $schema['type'] ?? null ) || false !== ( $schema['additionalProperties'] ?? null ) ) {
					return "'{$name}' {$schema_key} must be an object schema with additionalProperties false";
				}
			}
			$annotations = $tool['annotations'];
			if ( ! is_array( $annotations ) ) {
				return "'{$name}' annotations must be an object";
			}
			foreach ( array( 'readonly', 'destructive', 'idempotent' ) as $flag ) {
				if ( ! isset( $annotations[ $flag ] ) || ! is_bool( $annotations[ $flag ] ) ) {
					return "'{$name}' annotation '{$flag}' must be a boolean";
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
