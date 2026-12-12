<?php
// Run: php tests/activity-test.php
// The content counts for the client report: what is counted, what is never counted, once-a-day edits, the report's shape, and that nothing but counts is ever stored.
namespace WPEasy\HubConnector {
	class Store { public static $on = true; public static function connected() { return self::$on; } }
}
namespace {
	define( 'ABSPATH', sys_get_temp_dir() . '/' );
	$GLOBALS['opts']    = array();
	$GLOBALS['actions'] = array();
	$GLOBALS['types']   = array(
		'post'    => (object) array( 'public' => true, 'labels' => (object) array( 'name' => 'Posts' ) ),
		'page'    => (object) array( 'public' => true, 'labels' => (object) array( 'name' => 'Pages' ) ),
		'event'   => (object) array( 'public' => true, 'labels' => (object) array( 'name' => 'Events' ) ),
		'shop_order' => (object) array( 'public' => false, 'labels' => (object) array( 'name' => 'Orders' ) ),
		'attachment' => (object) array( 'public' => true, 'labels' => (object) array( 'name' => 'Media' ) ),
	);
	function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
	function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }
	function add_action( $hook, $cb, $p = 10, $n = 1 ) { $GLOBALS['actions'][ $hook ][] = $cb; }
	function get_post_type_object( $t ) { return isset( $GLOBALS['types'][ $t ] ) ? $GLOBALS['types'][ $t ] : null; }
	function wp_is_post_revision( $p ) { return ! empty( $p->is_revision ); }
	function wp_is_post_autosave( $p ) { return ! empty( $p->is_autosave ); }
	function get_post( $id ) { return isset( $GLOBALS['posts'][ $id ] ) ? $GLOBALS['posts'][ $id ] : null; }
	require __DIR__ . '/../includes/Activity.php';
	use WPEasy\HubConnector\Activity;
	use WPEasy\HubConnector\Store;
	$fail = function ( $m ) { fwrite( STDERR, "FAIL: $m\n" ); exit( 1 ); };
	$post = function ( $type = 'post', $status = 'publish', $extra = array() ) { return (object) ( $extra + array( 'ID' => 1, 'post_type' => $type, 'post_status' => $status, 'post_title' => 'A SECRET TITLE', 'post_content' => 'SECRET WORDS' ) ); };
	$stored = function () { Activity::flush(); $d = get_option( Activity::OPTION ); return isset( $d['days'][ gmdate( 'Y-m-d' ) ] ) ? $d['days'][ gmdate( 'Y-m-d' ) ] : array(); };
	$fresh  = function () { $GLOBALS['opts'] = array(); Activity::reset(); };
	$today  = gmdate( 'Y-m-d' );

	Activity::init();
	foreach ( array( 'transition_post_status', 'post_updated', 'before_delete_post' ) as $hook ) { if ( empty( $GLOBALS['actions'][ $hook ] ) ) { $fail( "not hooked: $hook" ); } }

	// A new post: added; made and published in one go: added and published. A draft that is first saved is just added.
	$fresh(); Activity::on_transition( 'draft', 'new', $post( 'post', 'draft' ) ); Activity::on_transition( 'publish', 'new', $post( 'page', 'publish', array( 'ID' => 2 ) ) );
	$s = $stored();
	if ( $s['post'] !== array( 'added' => 1 ) ) { $fail( 'new draft post: ' . json_encode( $s['post'] ) ); }
	if ( $s['page'] !== array( 'added' => 1, 'to_publish' => 1 ) ) { $fail( 'new published page: ' . json_encode( $s['page'] ) ); }
	$fresh(); Activity::on_transition( 'draft', 'auto-draft', $post( 'post', 'draft' ) ); Activity::on_transition( 'auto-draft', 'new', $post( 'post', 'auto-draft' ) );
	if ( $stored() !== array( 'post' => array( 'added' => 1 ) ) ) { $fail( 'an auto-draft is not a post; leaving one is an add' ); }

	// Status changes of an existing post.
	$fresh();
	foreach ( array( array( 'publish', 'draft' ), array( 'draft', 'publish' ), array( 'pending', 'draft' ), array( 'private', 'publish' ), array( 'future', 'draft' ), array( 'trash', 'publish' ), array( 'draft', 'trash' ) ) as $t ) { Activity::on_transition( $t[0], $t[1], $post( 'post', $t[0] ) ); }
	Activity::on_transition( 'publish', 'publish', $post() ); // no change: nothing
	Activity::on_transition( 'inherit', 'publish', $post() ); // not a status that is counted
	$s = $stored();
	if ( $s['post'] !== array( 'to_publish' => 1, 'to_draft' => 2, 'to_pending' => 1, 'to_private' => 1, 'to_future' => 1, 'to_trash' => 1 ) ) { $fail( 'status changes: ' . json_encode( $s['post'] ) ); }

	// Edits: once per post per day, only when the status did not change, never for the bin or an auto-draft.
	$fresh();
	Activity::on_updated( 5, $post( 'page', 'publish', array( 'ID' => 5 ) ), $post( 'page', 'publish', array( 'ID' => 5 ) ) );
	Activity::on_updated( 5, $post( 'page', 'publish', array( 'ID' => 5 ) ), $post( 'page', 'publish', array( 'ID' => 5 ) ) ); // a page builder saving again
	Activity::on_updated( 6, $post( 'page', 'publish', array( 'ID' => 6 ) ), $post( 'page', 'publish', array( 'ID' => 6 ) ) );
	Activity::on_updated( 7, $post( 'page', 'publish', array( 'ID' => 7 ) ), $post( 'page', 'draft', array( 'ID' => 7 ) ) );   // status changed: not an edit
	Activity::on_updated( 8, $post( 'page', 'trash', array( 'ID' => 8 ) ), $post( 'page', 'trash', array( 'ID' => 8 ) ) );
	Activity::on_updated( 9, $post( 'page', 'auto-draft', array( 'ID' => 9 ) ), $post( 'page', 'auto-draft', array( 'ID' => 9 ) ) );
	$s = $stored();
	if ( $s['page'] !== array( 'edited' => 2 ) ) { $fail( 'edits: ' . json_encode( $s['page'] ) ); }
	// ... and the same post saved again later the same day, in another request, is still one edit.
	Activity::reset();
	Activity::on_updated( 5, $post( 'page', 'publish', array( 'ID' => 5 ) ), $post( 'page', 'publish', array( 'ID' => 5 ) ) );
	if ( $stored()['page'] !== array( 'edited' => 2 ) ) { $fail( 'a second request the same day counted the same page again: ' . json_encode( $stored() ) ); }
	// ... but another day counts it again.
	$d = get_option( Activity::OPTION ); $d['edited']['day'] = '2000-01-01'; update_option( Activity::OPTION, $d ); Activity::reset();
	Activity::on_updated( 5, $post( 'page', 'publish', array( 'ID' => 5 ) ), $post( 'page', 'publish', array( 'ID' => 5 ) ) );
	if ( $stored()['page'] !== array( 'edited' => 3 ) ) { $fail( 'a new day starts again: ' . json_encode( $stored() ) ); }

	// Deleted for good (never an auto-draft).
	$fresh(); Activity::on_delete( 1, $post( 'event', 'publish' ) ); Activity::on_delete( 2, $post( 'event', 'auto-draft' ) );
	$GLOBALS['posts'] = array( 3 => $post( 'post', 'draft', array( 'ID' => 3 ) ) ); Activity::on_delete( 3 ); // WordPress before 5.5 gives only the id
	$s = $stored();
	if ( $s['event'] !== array( 'deleted' => 1 ) || $s['post'] !== array( 'deleted' => 1 ) ) { $fail( 'deleted: ' . json_encode( $s ) ); }

	// Never counted: media, orders (not public), revisions and autosaves, content types nobody knows, and anything while not connected to a Hub.
	$fresh();
	Activity::on_transition( 'publish', 'new', $post( 'attachment', 'publish' ) );
	Activity::on_transition( 'publish', 'new', $post( 'shop_order', 'publish' ) );
	Activity::on_transition( 'publish', 'new', $post( 'nav_menu_item', 'publish' ) );
	Activity::on_transition( 'publish', 'new', $post( 'unknown_type', 'publish' ) );
	Activity::on_transition( 'publish', 'new', $post( 'post', 'publish', array( 'is_revision' => true ) ) );
	Activity::on_updated( 1, $post( 'post', 'publish', array( 'is_autosave' => true ) ), $post( 'post', 'publish' ) );
	Store::$on = false; Activity::on_transition( 'publish', 'new', $post( 'post', 'publish' ) ); Store::$on = true;
	if ( $stored() !== array() ) { $fail( 'something that must not be counted was: ' . json_encode( $stored() ) ); }

	// Nothing but numbers is ever stored or sent: no title, no content, no id (the ids of today's edits stay on this website and are not in the report).
	$fresh(); Activity::on_transition( 'publish', 'new', $post( 'post', 'publish' ) ); Activity::on_updated( 9, $post( 'post', 'publish', array( 'ID' => 9 ) ), $post( 'post', 'publish', array( 'ID' => 9 ) ) ); Activity::flush();
	$report = Activity::report();
	$json   = json_encode( $report );
	if ( false !== strpos( $json, 'SECRET' ) ) { $fail( 'a title or content got into the report' ); }
	if ( array( 'since', 'days', 'types' ) !== array_keys( $report ) ) { $fail( 'report keys: ' . json_encode( array_keys( $report ) ) ); }
	if ( $report['days'][ $today ]['post'] !== array( 'added' => 1, 'to_publish' => 1, 'edited' => 1 ) && $report['days'][ $today ]['post'] !== array( 'added' => 1, 'edited' => 1, 'to_publish' => 1 ) ) { $fail( 'report counts: ' . json_encode( $report['days'] ) ); }
	if ( $report['types'] !== array( 'post' => 'Posts' ) ) { $fail( 'type names: ' . json_encode( $report['types'] ) ); }
	if ( $report['since'] !== $today ) { $fail( 'recording began today: ' . $report['since'] ); }
	array_walk_recursive( $report['days'], function ( $v ) use ( $fail ) { if ( ! is_int( $v ) ) { $fail( 'only whole numbers are sent' ); } } );

	// The report sends the last SEND_DAYS only and forgets types that are no longer public; old days are pruned.
	$data = get_option( Activity::OPTION );
	$data['days']['2000-01-01'] = array( 'post' => array( 'added' => 9 ) );
	$data['days'][ gmdate( 'Y-m-d', time() - 50 * 86400 ) ] = array( 'post' => array( 'added' => 4 ) );    // kept here, not sent (older than 45 days)
	$data['days'][ $today ]['legacy_type'] = array( 'added' => 3 );                                         // a type that is gone
	$pruned = Activity::prune( $data );
	if ( isset( $pruned['days']['2000-01-01'] ) || ! isset( $pruned['days'][ gmdate( 'Y-m-d', time() - 50 * 86400 ) ] ) ) { $fail( 'pruning keeps 60 days' ); }
	update_option( Activity::OPTION, $data ); Activity::reset();
	$r = Activity::report();
	if ( isset( $r['days'][ gmdate( 'Y-m-d', time() - 50 * 86400 ) ] ) || isset( $r['days'][ $today ]['legacy_type'] ) ) { $fail( 'the report sent too much: ' . json_encode( $r['days'] ) ); }

	// A first report on a website that has counted nothing remembers the day recording began.
	$fresh(); $r = Activity::report();
	if ( $r['days'] !== array() || $r['since'] !== $today || get_option( Activity::OPTION )['since'] !== $today ) { $fail( 'first report: ' . json_encode( $r ) ); }

	echo "ok: content changes are counted per day and type, never by name, and only for content with a public face\n";
}
