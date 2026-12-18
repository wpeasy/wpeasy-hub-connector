<?php
namespace WPEasy\HubConnector;

defined( 'ABSPATH' ) || exit;

/**
 * Translations (language packs) waiting to be installed: for WordPress itself, plugins and themes, in every language installed on the website (not only the one in use).
 * WordPress normally installs them in the background; when that does not happen they pile up, so the Hub is told and can install them.
 */
class Translations {
	/** The most the report lists (the Hub only needs to show them and count them). */
	const MAX = 300;

	/**
	 * What is waiting, as plain facts: type (core, plugin or theme), slug and language. A translation a person chose to defer (WordPress 7.2) is left out.
	 *
	 * @return list<array{type: string, slug: string, language: string}>
	 */
	public static function waiting() {
		if ( ! function_exists( 'wp_get_translation_updates' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}
		$out = array();
		foreach ( (array) wp_get_translation_updates() as $u ) {
			if ( function_exists( 'wp_is_translation_update_deferred' ) && wp_is_translation_update_deferred( $u ) ) {
				continue;
			}
			$out[] = array(
				'type'     => substr( preg_replace( '/[^a-z]/', '', strtolower( (string) ( $u->type ?? '' ) ) ), 0, 10 ),
				'slug'     => substr( preg_replace( '/[^A-Za-z0-9._\/-]/', '', (string) ( $u->slug ?? '' ) ), 0, 120 ),
				'language' => substr( preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $u->language ?? '' ) ), 0, 20 ),
			);
			if ( count( $out ) >= self::MAX ) {
				break;
			}
		}
		return $out;
	}
}
