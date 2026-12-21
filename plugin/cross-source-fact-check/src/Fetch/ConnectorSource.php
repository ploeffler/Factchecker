<?php
/**
 * Procurement through AI connectors (MCP): search and page text from the tools of a connector,
 * called by the plugin itself with the shared daily budget of the connectors.
 *
 * The connector's text is stored only after the plugin checked robots.txt of the address and the
 * paywall stage of the text; no second download takes place. Direct connections (Yep, Tavily,
 * Apify) stay as the replacement ("Ersatz") behind this path, see Providers.
 *
 * @package Factchecker
 */

namespace Factchecker\Fetch;

use Factchecker\AI\AiException;
use Factchecker\Connectors\Budget;
use Factchecker\Connectors\Connector;
use Factchecker\Connectors\Repository;
use Factchecker\Mcp\Client;
use Factchecker\Mcp\Tool;

defined( 'ABSPATH' ) || exit;

/**
 * Search and page text through connectors.
 */
final class ConnectorSource {

	public const ORIGIN    = 'connector_article';
	public const MIN_CHARS = 400;
	public const MAX_CHARS = 24000;

	private const SEARCH_NAME = '/search/i';
	private const FETCH_NAME  = '/extract|fetch|scrape|read|browser|content/i';
	private const QUERY_PROPS = array( 'query', 'q', 'search', 'search_query', 'searchQuery', 'keywords', 'term' );
	private const URL_PROPS   = array( 'url', 'urls', 'uri', 'link', 'address' );
	private const LIMIT_PROPS = array( 'max_results', 'maxResults', 'limit', 'num_results', 'count' );

	/**
	 * Replaces the client factory (tests). Receives (url, token), returns a Client.
	 *
	 * @var callable|null
	 */
	private static $factory = null;

	/**
	 * Tools per connector id, for one request.
	 *
	 * @var array<string,array<int,Tool>>
	 */
	private static array $tools = array();

	/**
	 * Sets the client factory.
	 *
	 * @param callable|null $factory Factory or null for the default.
	 */
	public static function set_client_factory( ?callable $factory ): void {
		self::$factory = $factory;
		self::$tools   = array();
	}

	/**
	 * Whether a connector with room today has a tool for the purpose (no network call).
	 *
	 * @param string $purpose search or fetch.
	 */
	public static function available( string $purpose ): bool {
		return (bool) self::candidates( $purpose );
	}

	/**
	 * Search with the first connector that answers.
	 *
	 * @param string              $query   Search terms.
	 * @param array<string,mixed> $options include_domains and others as for Providers::search().
	 * @return array<int,array{url:string,title:string,text:string,published:int}>|null Null when unavailable or failed.
	 */
	public static function search( string $query, array $options = array() ): ?array {
		foreach ( self::candidates( 'search' ) as $connector ) {
			$text = self::call( $connector, 'search', $query, $options );
			if ( null === $text ) {
				continue;
			}
			$rows = self::parse_results( $text );
			if ( $rows ) {
				return array_values( array_filter( $rows, static fn( array $r ): bool => Url::allowed( $r['url'] ) ) );
			}
		}
		return null;
	}

	/**
	 * Page text of an address from the first connector that gives full text. Nothing is returned for
	 * addresses robots.txt closes, for texts behind a paywall or login and for snippets.
	 *
	 * @param string $url Address.
	 * @return string|null Text, null when unavailable or not usable.
	 */
	public static function extract( string $url ): ?string {
		$connectors = self::candidates( 'fetch' );
		if ( ! $connectors || ! Url::allowed( $url ) || ! Robots::url_allowed( $url ) ) {
			return null;
		}
		foreach ( $connectors as $connector ) {
			$raw = self::call( $connector, 'fetch', $url, array() );
			if ( null === $raw ) {
				continue;
			}
			$text = self::article_text( $raw );
			if ( mb_strlen( $text ) < self::MIN_CHARS || null !== FullText::barrier( array(), $text ) ) {
				continue; // A snippet or a locked page: the paywall is never bypassed.
			}
			return mb_substr( $text, 0, self::MAX_CHARS );
		}
		return null;
	}

	/**
	 * Connectors with room today that allow a tool for the purpose.
	 *
	 * @param string $purpose search or fetch.
	 * @return Connector[]
	 */
	private static function candidates( string $purpose ): array {
		$list = array();
		foreach ( Repository::all() as $c ) {
			if ( null === $c->config() || ! Budget::allows( $c ) ) {
				continue;
			}
			if ( self::pick_name( $c->allowed(), $purpose ) ) {
				$list[] = $c;
			}
		}
		return $list;
	}

	/**
	 * First allowed tool name that fits the purpose.
	 *
	 * @param string[] $names   Allowed names.
	 * @param string   $purpose search or fetch.
	 */
	private static function pick_name( array $names, string $purpose ): string {
		if ( 'search' === $purpose ) {
			foreach ( $names as $n ) {
				if ( preg_match( self::SEARCH_NAME, $n ) ) {
					return $n;
				}
			}
		}
		foreach ( $names as $n ) {
			if ( ( 'fetch' === $purpose && preg_match( self::FETCH_NAME, $n ) && ! preg_match( self::SEARCH_NAME, $n ) ) || preg_match( '/web-browser/i', $n ) ) {
				return $n;
			}
		}
		return '';
	}

	/**
	 * Calls the tool of a connector; counts the call against the shared budget. Never throws.
	 *
	 * @param Connector           $c       Connector.
	 * @param string              $purpose search or fetch.
	 * @param string              $input   Search terms or address.
	 * @param array<string,mixed> $options Search options.
	 */
	private static function call( Connector $c, string $purpose, string $input, array $options ): ?string {
		$config = $c->config();
		$name   = self::pick_name( $c->allowed(), $purpose );
		if ( null === $config || '' === $name ) {
			return null;
		}
		try {
			$client = self::$factory ? ( self::$factory )( $c->url, $c->token ) : Client::for_server( $c->url, $c->token, 30 );
			if ( ! isset( self::$tools[ $c->id ] ) ) {
				self::$tools[ $c->id ] = $client->list_tools();
			}
			$tool = null;
			foreach ( self::$tools[ $c->id ] as $t ) {
				if ( $t->name === $name ) {
					$tool = $t;
				}
			}
			$args = $tool ? self::arguments( $tool, $purpose, $input, $options ) : null;
			if ( null === $args || ! Budget::reserve( $c, (float) $config['run_cap'] ) ) {
				return null;
			}
			$result = $client->call_tool( $name, $args );
		} catch ( AiException $e ) {
			unset( $e );
			return null;
		}
		return $result['error'] || '' === trim( $result['text'] ) ? null : $result['text'];
	}

	/**
	 * Arguments for a tool from its input schema, or null when the schema has no fitting field.
	 *
	 * @param Tool                $tool    Tool.
	 * @param string              $purpose search or fetch.
	 * @param string              $input   Search terms or address.
	 * @param array<string,mixed> $options Search options.
	 * @return array<string,mixed>|null
	 */
	public static function arguments( Tool $tool, string $purpose, string $input, array $options ): ?array {
		$props = (array) ( $tool->schema['properties'] ?? array() );
		$args  = array();
		$field = '';
		foreach ( 'fetch' === $purpose ? array_merge( self::URL_PROPS, self::QUERY_PROPS ) : self::QUERY_PROPS as $name ) {
			if ( isset( $props[ $name ] ) ) {
				$field = $name;
				break;
			}
		}
		if ( '' === $field ) {
			return null;
		}
		$type           = is_array( $props[ $field ] ) ? ( $props[ $field ]['type'] ?? 'string' ) : 'string';
		$args[ $field ] = 'array' === $type ? array( $input ) : $input;
		foreach ( self::LIMIT_PROPS as $name ) {
			if ( isset( $props[ $name ] ) ) {
				$args[ $name ] = 'search' === $purpose ? 8 : 1;
				break;
			}
		}
		$domains = array_values( array_filter( array_map( 'strval', (array) ( $options['include_domains'] ?? array() ) ) ) );
		if ( 'search' === $purpose && $domains && isset( $props['include_domains'] ) ) {
			$args['include_domains'] = $domains;
		}
		return $args;
	}

	/**
	 * Search hits from a tool answer: JSON with a list, or text blocks with title, address and snippet.
	 *
	 * @param string $text Tool text.
	 * @return array<int,array{url:string,title:string,text:string,published:int}>
	 */
	public static function parse_results( string $text ): array {
		$json = json_decode( trim( $text ), true );
		if ( is_array( $json ) ) {
			$rows = Providers::parse_search( array_is_list( $json ) ? array( 'results' => $json ) : $json );
			if ( $rows ) {
				return $rows;
			}
		}
		$out = array();
		foreach ( preg_split( '/\n\s*\n/', $text ) ?: array() as $block ) {
			$url   = '';
			$title = '';
			if ( preg_match( '/^\s*(?:URL|Link)\s*:\s*(https?:\/\/\S+)/mi', $block, $m ) ) {
				$url = $m[1];
			} elseif ( preg_match( '/\[([^\]]{3,})\]\((https?:\/\/[^)\s]+)\)/', $block, $m ) ) {
				$title = $m[1];
				$url   = $m[2];
			}
			if ( '' === $url ) {
				continue;
			}
			if ( '' === $title && preg_match( '/^\s*Title\s*:\s*(.+)$/mi', $block, $m ) ) {
				$title = trim( $m[1] );
			}
			if ( '' === $title ) {
				continue;
			}
			$snippet     = preg_match( '/^\s*(?:Content|Snippet|Description)\s*:\s*(.+)$/msi', $block, $m ) ? $m[1] : '';
			$out[ $url ] = array(
				'url'       => rtrim( $url, '.,;' ),
				'title'     => mb_substr( $title, 0, 300 ),
				'text'      => mb_substr( trim( wp_strip_all_tags( $snippet ) ), 0, 1000 ),
				'published' => 0,
			);
		}
		return array_values( $out );
	}

	/**
	 * Page text from a tool answer: a text field of a JSON answer, or the plain text (after "Raw Content:" if present).
	 *
	 * @param string $text Tool text.
	 */
	public static function article_text( string $text ): string {
		$json = json_decode( trim( $text ), true );
		if ( is_array( $json ) ) {
			$row = array_is_list( $json ) ? ( $json[0] ?? array() ) : ( $json['results'][0] ?? $json['data'][0] ?? $json );
			foreach ( array( 'raw_content', 'markdown', 'text', 'content', 'body' ) as $key ) {
				if ( is_array( $row ) && is_string( $row[ $key ] ?? null ) && '' !== trim( $row[ $key ] ) ) {
					return trim( $row[ $key ] );
				}
			}
			return '';
		}
		if ( preg_match( '/Raw Content\s*:\s*(.+)$/si', $text, $m ) ) {
			return trim( $m[1] );
		}
		return trim( $text );
	}
}
