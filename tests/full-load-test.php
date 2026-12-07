<?php
// Run: php tests/full-load-test.php
// Only finishing a move with permalinks waits for WordPress to load completely; asked earlier, WordPress would put the rebuild off and the request would end before it happened.
namespace {
define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/../includes/Remote.php';
use WPEasy\HubConnector\Remote;
$cases = array(
	array( '{"action":"restore_finish","permalinks":true}', true ),
	array( '{"action":"restore_finish","permalinks":false}', false ),
	array( '{"action":"restore_finish"}', false ),
	array( '{"action":"report"}', false ),
	array( 'not json', false ),
);
foreach ( $cases as list( $body, $want ) ) {
	if ( Remote::needs_full_load( $body ) !== $want ) { fwrite( STDERR, "FAIL: $body\n" ); exit( 1 ); }
}
echo "ok\n";
}
