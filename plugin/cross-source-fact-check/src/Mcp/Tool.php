<?php
/**
 * One tool an MCP server offers.
 *
 * @package Factchecker
 */

namespace Factchecker\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * Name, description and input schema of a tool (read-only value).
 */
final class Tool {

	/**
	 * Tool name.
	 *
	 * @var string
	 */
	public string $name;

	/**
	 * Description for the model.
	 *
	 * @var string
	 */
	public string $description;

	/**
	 * JSON schema of the arguments.
	 *
	 * @var array<string,mixed>
	 */
	public array $schema;

	/**
	 * Constructor.
	 *
	 * @param string              $name        Name.
	 * @param string              $description Description.
	 * @param array<string,mixed> $schema      Input schema.
	 */
	public function __construct( string $name, string $description = '', array $schema = array() ) {
		$this->name        = $name;
		$this->description = $description;
		$this->schema      = $schema ? $schema : array(
			'type'       => 'object',
			'properties' => new \stdClass(),
		);
	}

	/**
	 * Builds a tool from an entry of a tools/list answer.
	 *
	 * @param mixed $entry Decoded entry.
	 */
	public static function from_array( $entry ): ?self {
		if ( ! is_array( $entry ) || '' === (string) ( $entry['name'] ?? '' ) ) {
			return null;
		}
		$schema = isset( $entry['inputSchema'] ) && is_array( $entry['inputSchema'] ) ? $entry['inputSchema'] : array();
		return new self( (string) $entry['name'], (string) ( $entry['description'] ?? '' ), $schema );
	}
}
