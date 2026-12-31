<?php
/**
 * Regression tests for the parameters sent by the backend search.
 *
 * Standalone: needs no WordPress install, database or Algolia account.
 * The bundled Algolia SDK runs for real and only its HTTP client is replaced,
 * so the assertions are made against the outgoing request body.
 *
 * Usage: php tests/test-search-params.php
 *
 * @package WebDevStudios\WPSWA
 */

use WebDevStudios\WPSWA\Algolia\AlgoliaSearch\Algolia;
use WebDevStudios\WPSWA\Algolia\AlgoliaSearch\Api\SearchClient;
use WebDevStudios\WPSWA\Algolia\AlgoliaSearch\Http\HttpClientInterface;
use WebDevStudios\WPSWA\Algolia\AlgoliaSearch\Http\Psr7\Response;
use WebDevStudios\WPSWA\Psr\Http\Message\RequestInterface;

error_reporting( E_ALL );
// Turn every warning, notice and deprecation into a test failure.
set_error_handler(
	function ( $severity, $message, $file, $line ) {
		throw new ErrorException( $message, 0, $severity, $file, $line );
	}
);

$plugin_dir = dirname( __DIR__ );

require $plugin_dir . '/vendor_prefixed/autoload.php';

// Minimal WordPress stubs, limited to what the backend search touches.
$GLOBALS['wp_test_filters']    = [];
$GLOBALS['wp_test_query_vars'] = [];

function add_filter( $hook, $callback ) {
	$GLOBALS['wp_test_filters'][ $hook ][] = $callback;
}

function add_action( $hook, $callback ) {}

function apply_filters( $hook, $value, ...$args ) {
	foreach ( $GLOBALS['wp_test_filters'][ $hook ] ?? [] as $callback ) {
		$value = $callback( $value );
	}

	return $value;
}

function get_option( $name ) {
	return 'posts_per_page' === $name ? '10' : false;
}

function get_query_var( $name ) {
	return $GLOBALS['wp_test_query_vars'][ $name ] ?? '';
}

class WP_Query {
	public $is_admin = false;
	public $query;
	public $vars = [];

	public function __construct( $search ) {
		$this->query = [ 's' => $search ];
	}

	public function is_search() {
		return true;
	}

	public function is_main_query() {
		return true;
	}

	public function set( $key, $value ) {
		$this->vars[ $key ] = $value;
	}
}

require $plugin_dir . '/includes/indices/class-algolia-index.php';
require $plugin_dir . '/includes/indices/class-algolia-index-replica.php';
require $plugin_dir . '/includes/class-algolia-search.php';

class Test_Index extends Algolia_Index {
	protected $contains_only = 'posts';

	public function get_admin_name() {
		return 'Test';
	}

	public function supports( $item ) {
		return true;
	}

	protected function should_index( $item ) {
		return true;
	}

	protected function get_records( $item ) {
		return [];
	}

	protected function get_settings() {
		return [];
	}

	protected function get_synonyms() {
		return [];
	}

	public function get_id() {
		return 'test';
	}

	protected function get_re_index_items_count() {
		return 0;
	}

	protected function get_items( $page, $batch_size, $specific_ids = [] ) {
		return [];
	}

	public function get_replicas() {
		return [ new Algolia_Index_Replica( 'post_date', 'asc' ) ];
	}

	public function update_records( $item, array $records ) {}

	public function delete_item( $item ) {}
}

/**
 * Records the outgoing requests and replies with a canned search response.
 */
class Test_Http_Client implements HttpClientInterface {
	public $requests = [];
	public $response = [];

	public function sendRequest( RequestInterface $request, $timeout, $connectTimeout ) {
		$this->requests[] = $request;

		return new Response( 200, [ 'Content-Type' => 'application/json' ], json_encode( $this->response ) );
	}
}

$http = new Test_Http_Client();
Algolia::setHttpClient( $http );

$index = new Test_Index();
$index->set_client( SearchClient::create( 'TESTAPPID', 'test-api-key' ) );

const DEFAULTS = [
	'attributesToRetrieve' => 'post_id',
	'hitsPerPage'          => 10,
	'page'                 => 0,
	'highlightPreTag'      => '<em class="algolia-search-highlight">',
	'highlightPostTag'     => '</em>',
];

const RANKING = [ 'asc(post_date)', 'typo', 'geo', 'words', 'filters', 'proximity', 'attribute', 'exact', 'custom' ];

/**
 * Reset state and set the canned response.
 */
function reset_test( array $response = [] ) {
	global $http;

	$GLOBALS['wp_test_filters']    = [];
	$GLOBALS['wp_test_query_vars'] = [];

	$http->requests = [];
	$http->response = array_merge(
		[
			'hits'        => [ [ 'post_id' => 7 ], [ 'post_id' => 3 ] ],
			'nbHits'      => 25,
			'hitsPerPage' => 10,
		],
		$response
	);
}

/**
 * Get the index name and decoded body of the only request sent.
 */
function sent_request() {
	global $http;

	assert_same( 1, count( $http->requests ), 'request count' );
	preg_match( '#^/1/indexes/([^/]+)/query$#', $http->requests[0]->getUri()->getPath(), $matches );

	return [ $matches[1] ?? null, json_decode( (string) $http->requests[0]->getBody(), true ) ];
}

/**
 * Run the WordPress search flow, optionally filtering the parameters.
 */
function run_search( $filter = null, $order_by = null, array $response = [] ) {
	global $index;

	reset_test( $response );
	$search = new Algolia_Search( $index );

	if ( $filter ) {
		add_filter( 'algolia_search_params', $filter );
	}
	if ( $order_by ) {
		add_filter( 'algolia_search_order_by', fn() => $order_by );
		add_filter( 'algolia_search_order', fn() => 'asc' );
	}

	$query = new WP_Query( 'hello' );
	$search->pre_get_posts( $query );

	return [ $search, $query ];
}

/**
 * Compare strictly, ignoring the order of associative keys.
 */
function assert_same( $expected, $actual, $label = 'value' ) {
	$normalize = function ( $value ) use ( &$normalize ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		ksort( $value );

		return array_map( $normalize, $value );
	};

	if ( $normalize( $expected ) !== $normalize( $actual ) ) {
		throw new RuntimeException(
			sprintf( '%s: expected %s, got %s', $label, json_encode( $expected ), json_encode( $actual ) )
		);
	}
}

$tests = [
	'regular search sends the default parameters'            => function () {
		run_search();
		assert_same( [ 'test', DEFAULTS + [ 'query' => 'hello' ] ], sent_request() );
	},
	'filters, facetFilters and numericFilters are forwarded' => function () {
		$extra = [
			'filters'        => 'post_type:post',
			'facetFilters'   => [ [ 'taxonomies.category:News', 'taxonomies.category:Blog' ] ],
			'numericFilters' => [ 'post_date>0' ],
		];
		run_search( fn( $params ) => $params + $extra );
		assert_same( DEFAULTS + $extra + [ 'query' => 'hello' ], sent_request()[1] );
	},
	'additional parameters are forwarded'                    => function () {
		$extra = [
			'attributesToHighlight' => [ 'post_title' ],
			'distinct'              => 2,
		];
		run_search( fn( $params ) => $params + $extra );
		assert_same( DEFAULTS + $extra + [ 'query' => 'hello' ], sent_request()[1] );
	},
	'false, zero and empty array values are preserved'       => function () {
		$extra = [
			'analytics'             => false,
			'distinct'              => 0,
			'hitsPerPage'           => 0,
			'attributesToHighlight' => [],
		];
		run_search( fn( $params ) => array_merge( $params, $extra ), null, [ 'hitsPerPage' => 0 ] );
		assert_same( array_merge( DEFAULTS, $extra, [ 'query' => 'hello' ] ), sent_request()[1] );
	},
	'the original search query cannot be overridden'         => function () {
		run_search( fn( $params ) => $params + [ 'query' => 'other' ] );
		assert_same( 'hello', sent_request()[1]['query'] );
	},
	'removed optional parameters are not sent'               => function () {
		[ , $query ] = run_search( fn() => [], null, [ 'hitsPerPage' => 20 ] );
		assert_same( [ 'query' => 'hello' ], sent_request()[1] );
		assert_same( 20, $query->vars['posts_per_page'], 'posts_per_page' );
		assert_same( [ 7, 3 ], $query->vars['post__in'], 'post__in' );
	},
	'null parameter values are not sent'                     => function () {
		run_search( fn( $params ) => array_merge( $params, [ 'hitsPerPage' => null ] ), null, [ 'hitsPerPage' => 20 ] );
		assert_same( false, array_key_exists( 'hitsPerPage', sent_request()[1] ), 'hitsPerPage sent' );
	},
	'a filter returning null still searches'                 => function () {
		[ , $query ] = run_search( fn() => null, null, [ 'hitsPerPage' => 20 ] );
		assert_same( [ 'query' => 'hello' ], sent_request()[1] );
		assert_same( 20, $query->vars['posts_per_page'], 'posts_per_page' );
	},
	'null search arguments'                                  => function () {
		global $index;

		reset_test();
		$index->search( 'hello' );
		assert_same( [ 'test', [ 'query' => 'hello' ] ], sent_request() );

		reset_test();
		$index->search( 'hello', null, 'post_date', 'asc' );
		assert_same(
			[
				'test_post_date_asc',
				[
					'query'   => 'hello',
					'ranking' => RANKING,
				],
			],
			sent_request()
		);
	},
	'sorted search forwards parameters to the replica'       => function () {
		$extra = [
			'filters'  => 'post_type:post',
			'distinct' => false,
		];
		run_search( fn( $params ) => $params + $extra, 'post_date' );
		assert_same(
			[
				'test_post_date_asc',
				DEFAULTS + $extra + [
					'query'   => 'hello',
					'ranking' => RANKING,
				],
			],
			sent_request()
		);
	},
	'sorted search keeps the replica ranking'                => function () {
		run_search( fn( $params ) => $params + [ 'ranking' => [ 'custom' ] ], 'post_date' );
		assert_same( RANKING, sent_request()[1]['ranking'] );
	},
	'pagination'                                             => function () {
		global $index;

		reset_test( [ 'hitsPerPage' => 5 ] );
		$GLOBALS['wp_test_query_vars']['paged'] = 3;
		add_filter( 'algolia_search_params', fn( $params ) => array_merge( $params, [ 'hitsPerPage' => 5 ] ) );

		$search = new Algolia_Search( $index );
		$query  = new WP_Query( 'hello' );
		$search->pre_get_posts( $query );

		assert_same( 2, sent_request()[1]['page'], 'page' );
		assert_same( 5, $query->vars['posts_per_page'], 'posts_per_page' );
		assert_same( 0, $query->vars['offset'], 'offset' );
		assert_same( 'post__in', $query->vars['orderby'], 'orderby' );
		assert_same( 25, $search->found_posts( 0, $query ), 'found_posts' );
	},
	'posts_per_page follows the limit Algolia applied'       => function () {
		[ , $query ] = run_search(
			fn( $params ) => array_merge( $params, [ 'hitsPerPage' => 5000 ] ),
			null,
			[ 'hitsPerPage' => 1000 ]
		);
		assert_same( 1000, $query->vars['posts_per_page'], 'posts_per_page' );
	},
	'offset and length pagination'                           => function () {
		global $index;

		// Both fields in the response: `length` is the one that applies.
		reset_test( [ 'length' => 4 ] );
		add_filter(
			'algolia_search_params',
			fn( $params ) => $params + [
				'offset' => 8,
				'length' => 4,
			]
		);

		$query = new WP_Query( 'hello' );
		( new Algolia_Search( $index ) )->pre_get_posts( $query );
		assert_same( 4, $query->vars['posts_per_page'], 'posts_per_page' );
	},
	'highlighting'                                           => function () {
		[ $search ] = run_search(
			null,
			null,
			[
				'hits' => [
					[
						'post_id'          => 7,
						'_highlightResult' => [ 'post_title' => [ 'value' => '<em>Hello</em>' ] ],
						'_snippetResult'   => [ 'content' => [ 'value' => '<em>hello</em> world' ] ],
					],
				],
			]
		);
		assert_same( '<em>Hello</em>', $search->highlight_the_title( 'Hello', 7 ) );
		assert_same( '<em>hello</em> world', $search->highlight_get_the_excerpt( '', (object) [ 'ID' => 7 ] ) );
		assert_same( 'Other', $search->highlight_the_title( 'Other', 99 ) );
	},
	'no results'                                             => function () {
		[ $search, $query ] = run_search(
			null,
			null,
			[
				'hits'   => [],
				'nbHits' => 0,
			]
		);
		assert_same( [ 0 ], $query->vars['post__in'], 'post__in' );
		assert_same( 0, $search->found_posts( 9, $query ), 'found_posts' );
	},
];

$failed = 0;
foreach ( $tests as $name => $test ) {
	try {
		$test();
		echo "PASS  {$name}\n";
	} catch ( Throwable $e ) {
		++$failed;
		echo "FAIL  {$name}\n      {$e->getMessage()}\n";
	}
}

printf( "\n%d tests, %d failed\n", count( $tests ), $failed );
exit( $failed ? 1 : 0 );
