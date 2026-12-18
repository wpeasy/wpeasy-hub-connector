<?php
// Run: php tests/translations-test.php
// The translations the report lists: type, slug and language only, nothing deferred, cleaned, and never more than the limit.
namespace {
define( 'ABSPATH', __DIR__ );
$GLOBALS['updates']  = array();
$GLOBALS['deferred'] = array();
function wp_get_translation_updates() { return $GLOBALS['updates']; }
function wp_is_translation_update_deferred( $u ) { return in_array( $u->language . '/' . $u->slug, $GLOBALS['deferred'], true ); }
}
namespace {
require __DIR__ . '/../includes/Translations.php';
use WPEasy\HubConnector\Translations;
$fail = function ( $msg, $got ) { fwrite( STDERR, 'FAIL: ' . $msg . ' ' . json_encode( $got ) . "\n" ); exit( 1 ); };
$u    = function ( $type, $slug, $lang ) { return (object) array( 'type' => $type, 'slug' => $slug, 'language' => $lang, 'version' => '1.0', 'package' => 'https://x/y.zip', 'autoupdate' => true ); };

if ( array() !== Translations::waiting() ) { $fail( 'nothing waiting', Translations::waiting() ); }

$GLOBALS['updates'] = array( $u( 'core', 'default', 'de_DE' ), $u( 'plugin', 'filebird', 'ru_RU' ), $u( 'theme', 'ipsum', 'tr_TR' ) );
$got = Translations::waiting();
if ( $got !== array( array( 'type' => 'core', 'slug' => 'default', 'language' => 'de_DE' ), array( 'type' => 'plugin', 'slug' => 'filebird', 'language' => 'ru_RU' ), array( 'type' => 'theme', 'slug' => 'ipsum', 'language' => 'tr_TR' ) ) ) { $fail( 'three facts only', $got ); }
if ( isset( $got[0]['package'] ) || isset( $got[0]['version'] ) ) { $fail( 'no package or version leaves the site', $got ); }

$GLOBALS['deferred'] = array( 'ru_RU/filebird' );
if ( 2 !== count( Translations::waiting() ) ) { $fail( 'a deferred one is left out', Translations::waiting() ); }

$GLOBALS['deferred'] = array();
$GLOBALS['updates']  = array( $u( 'plugin', "bad<slug>'\"", 'x y;' ) );
$got = Translations::waiting();
if ( 'badslug' !== $got[0]['slug'] || 'xy' !== $got[0]['language'] ) { $fail( 'cleaned', $got ); }

$GLOBALS['updates'] = array();
for ( $i = 0; $i < 400; $i++ ) { $GLOBALS['updates'][] = $u( 'plugin', 'p' . $i, 'fr_FR' ); }
if ( Translations::MAX !== count( Translations::waiting() ) ) { $fail( 'limit', count( Translations::waiting() ) ); }

echo "translations ok\n";
}
