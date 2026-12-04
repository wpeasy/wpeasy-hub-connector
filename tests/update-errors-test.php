<?php
// Run: php tests/update-errors-test.php
// A failed download: WordPress's upgrader returns plain false and the error is only in the skin. The plugin must still see the error, know nothing was touched,
// and tell the Hub WordPress's own code and detail (so a busy vendor can be retried). A real error in the return value still wins.
define( 'ABSPATH', __DIR__ );
function __( $s ) { return $s; }
function wp_json_encode( $v ) { return json_encode( $v ); }
class WP_Error {
	private $e = array();
	public function __construct( $code = '', $message = '', $data = '' ) { if ( $code ) { $this->add( $code, $message, $data ); } }
	public function add( $code, $message, $data = '' ) { $this->e[ $code ] = array( $message, $data ); }
	public function get_error_codes() { return array_keys( $this->e ); }
	public function get_error_code() { return array_key_first( $this->e ); }
	public function get_error_message( $code = '' ) { $code = $code ?: $this->get_error_code(); return $this->e[ $code ][0] ?? ''; }
	public function get_error_data( $code = '' ) { $code = $code ?: $this->get_error_code(); return $this->e[ $code ][1] ?? null; }
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }
class FakeSkin { public $result; private $errors; public function __construct( $e ) { $this->errors = $e; } public function get_errors() { return $this->errors; } }
require __DIR__ . '/../includes/Runner.php';

$call = function ( $name, ...$args ) { $m = new ReflectionMethod( 'WPEasy\HubConnector\Runner', $name ); $m->setAccessible( true ); return $m->invoke( null, ...$args ); };
$fail = function ( $msg, $got ) { fwrite( STDERR, 'FAIL: ' . $msg . ' ' . json_encode( $got ) . "\n" ); exit( 1 ); };

// The busy vendor: upgrade() returned false, the skin holds download_failed with the inner message.
$skin = new FakeSkin( new WP_Error( 'download_failed', 'Download failed.', 'Service Unavailable' ) );
if ( true !== $call( 'untouched', false, $skin ) ) { $fail( 'a failed download is untouched', null ); }
$info = $call( 'error_info', false, $skin );
if ( 'download_failed' !== $info['error']['code'] || 'Service Unavailable' !== $info['error']['detail'] ) { $fail( 'error info', $info ); }
if ( 'Download failed. Service Unavailable' !== $call( 'why_not', false, $skin ) ) { $fail( 'why', $call( 'why_not', false, $skin ) ); }

// Before 0.18.0 the same answer read as "WordPress could not update it." and was put back. Nothing in the skin at all still says that (and is not untouched).
$empty = new FakeSkin( new WP_Error() );
if ( 'WordPress could not update it.' !== $call( 'why_not', false, $empty ) || $call( 'untouched', false, $empty ) ) { $fail( 'nothing known', null ); }

// A successful upgrade never looks at the skin's passing warnings.
$warn = new FakeSkin( new WP_Error( 'some_warning', 'A notice.' ) );
if ( null !== $call( 'why_not', true, $warn ) ) { $fail( 'success with a warning', $call( 'why_not', true, $warn ) ); }

// An error that happened after files changed is not untouched (it is put back).
$broken = new FakeSkin( new WP_Error() );
if ( $call( 'untouched', new WP_Error( 'copy_failed', 'Could not copy file.' ), $broken ) ) { $fail( 'copy failure is not untouched', null ); }

// When both are there, the download error explains it best.
$both = new FakeSkin( new WP_Error( 'download_failed', 'Download failed.', 'cURL error 28: Operation timed out' ) );
$e = $call( 'main_error', new WP_Error( 'other', 'Something else.' ), $both );
if ( 'download_failed' !== $e['code'] ) { $fail( 'prefers the download error', $e ); }
echo "update errors: ok\n";
