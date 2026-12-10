<?php
// Run: php tests/login-token-test.php
// The Hub's token for (secret "test-secret", connection "c_abc", user 7, issued at 1700000000, nonce "nonce123") must be read by this plugin, and bad ones refused.
define( 'ABSPATH', __DIR__ );
require __DIR__ . '/../includes/LoginToken.php';
use WPEasy\HubConnector\LoginToken;

$token = 'eyJ2IjoxLCJjIjoiY19hYmMiLCJ1Ijo3LCJlIjoxNzAwMDAwMDYwLCJuIjoibm9uY2UxMjMifQ.67b7ad5942a1d48435360048457c8879af72b6c6d89c8ac47e9b80b846087381';
$fail  = function ( $m ) { fwrite( STDERR, "FAIL: $m\n" ); exit( 1 ); };

$p = LoginToken::read( $token, 'test-secret', 'c_abc', 1700000010 );
if ( ! $p || 7 !== $p['u'] ) { $fail( 'a genuine token was not read' ); }
if ( null !== LoginToken::read( $token, 'wrong-secret', 'c_abc', 1700000010 ) ) { $fail( 'a token signed with another secret was accepted' ); }
if ( null !== LoginToken::read( $token, 'test-secret', 'c_other', 1700000010 ) ) { $fail( 'a token for another connection was accepted' ); }
if ( null !== LoginToken::read( $token, 'test-secret', 'c_abc', 1700000100 ) ) { $fail( 'an expired token was accepted' ); }
if ( null !== LoginToken::read( $token, 'test-secret', 'c_abc', 1699999000 ) ) { $fail( 'a token valid far in the future was accepted' ); }
$parts = explode( '.', $token );
if ( null !== LoginToken::read( $parts[0] . '.' . str_repeat( 'a', 64 ), 'test-secret', 'c_abc', 1700000010 ) ) { $fail( 'a forged signature was accepted' ); }
// Kinds (0.19.0): the Hub's portal and link tokens (same vectors as the Hub's PortalWordpressTest).
$portal = 'eyJ2IjoxLCJjIjoiY19hYmMiLCJrIjoicG9ydGFsIiwidSI6NywiZSI6MTcwMDAwMDA2MCwibiI6Im5vbmNlMTIzIn0.4064757b7a00a97d23637d8f3bdb3f402cf3e8f0dfd0ee2e15aea5cc5875ef93';
$p = LoginToken::read( $portal, 'test-secret', 'c_abc', 1700000010 );
if ( ! $p || 'portal' !== $p['k'] || 7 !== $p['u'] ) { $fail( 'a portal token was not read' ); }
$link = 'eyJ2IjoxLCJjIjoiY19hYmMiLCJrIjoibGluayIsInUiOjQyLCJubSI6IkFubiIsImUiOjE3MDAwMDE4MDAsIm4iOiJub25jZTQ1NiJ9.434098d45acbdd0cf69b792e6c2092419a93b2e33266cb459ffd078d786ef031';
if ( null !== LoginToken::read( $link, 'test-secret', 'c_abc', 1700000010 ) ) { $fail( 'a 30-minute link token passed the one-minute login check' ); }
$p = LoginToken::read( $link, 'test-secret', 'c_abc', 1700000010, LoginToken::LINK_LIFETIME );
if ( ! $p || 'link' !== $p['k'] || 'Ann' !== $p['nm'] ) { $fail( 'a link token was not read' ); }
echo "ok: login token matches the Hub\n";
