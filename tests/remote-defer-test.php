<?php
// Run: php tests/remote-defer-test.php
// Which of the Hub's requests wait until WordPress has loaded completely. A paid plugin (Gravity Forms, Divi...) switches its "update available" answer on when WordPress runs `init`, which is after this
// plugin first looks at a request, so the report and update requests must wait or the Hub is told "nothing is waiting". Everything else (backups, restores, reads) must NOT wait: they have to stay independent
// of the other plugins' start-up work.
namespace WPEasy\HubConnector { class SiteBackup { const ACTIONS = array(); } class SiteRestore { const ACTIONS = array(); } class DbScan { const ACTIONS = array(); } class DbFix { const ACTIONS = array(); } class UserTools { const ACTIONS = array(); } class Cleanup { const ACTIONS = array(); } class SearchReplace { const ACTIONS = array(); } class Tables { const ACTIONS = array(); } class Shield { const ACTIONS = array(); } class CacheClear { const ACTIONS = array(); } }
namespace {
	define( 'ABSPATH', sys_get_temp_dir() . '/' );
	require __DIR__ . '/../includes/Remote.php';
	use WPEasy\HubConnector\Remote;
	$fail = function ( $m ) { fwrite( STDERR, "FAIL: $m\n" ); exit( 1 ); };
	$wait = function ( $body ) { return Remote::needs_full_load( $body ); };

	foreach ( array( 'report', 'update' ) as $action ) {
		if ( ! $wait( json_encode( array( 'action' => $action, 'kind' => 'plugin' ) ) ) ) { $fail( "$action must wait for WordPress to finish loading" ); }
	}
	if ( ! $wait( json_encode( array( 'action' => 'restore_finish', 'permalinks' => true ) ) ) ) { $fail( 'the permalink rebuild must wait' ); }
	if ( $wait( json_encode( array( 'action' => 'restore_finish' ) ) ) ) { $fail( 'an ordinary restore finish must not wait' ); }
	foreach ( array( 'backup_info', 'backup_dirs', 'backup_files', 'backup_tables', 'backup_rows', 'restore_begin', 'restore_dirs', 'restore_files', 'restore_sql', 'restore_core', 'db_scan', 'db_fix', 'users', 'cleanup', 'shield', 'tables', 'replace', 'clear_cache', 'remove', 'link' ) as $action ) {
		if ( $wait( json_encode( array( 'action' => $action ) ) ) ) { $fail( "$action must NOT wait: it has to stay independent of the other plugins' start-up work" ); }
	}
	foreach ( array( '', 'not json', '[]', '{}', '{"action":""}', '{"action":["report"]}', 'null', '"report"' ) as $body ) {
		if ( $wait( $body ) ) { $fail( 'a body that is not a request must not wait: ' . $body ); }
	}
	echo "ok: the report and update requests wait for WordPress to finish loading; backups, restores and reads do not\n";
}
