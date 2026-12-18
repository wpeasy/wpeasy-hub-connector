<?php
namespace WPEasy\HubConnector;

defined( 'ABSPATH' ) || exit;

/**
 * Updates one thing (a plugin, a theme, or WordPress itself) when the Hub asks, using WordPress's own updater. A plugin or theme is backed up first; afterwards
 * the website is checked, and if it is broken the backup is put back, all inside this one request (so it still works when the updated code breaks the site).
 * WordPress itself cannot be put back, so it is only checked and reported.
 */
class Runner {
	/** @return array{ok: bool, status: string, message: string, from?: string, to?: string, backup?: bool} status: updated, reverted, failed */
	public static function run( $kind, $id, $wanted ) {
		@set_time_limit( 600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		ignore_user_abort( true );
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/update.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		if ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) {
			return self::fail( __( 'File changes are switched off on this website (DISALLOW_FILE_MODS), so it cannot be updated from the Hub.', 'wpeasy-hub-connector' ) );
		}
		if ( 'direct' !== get_filesystem_method() ) {
			return self::fail( __( 'WordPress cannot write files directly on this website (it asks for FTP details), so it cannot be updated from the Hub.', 'wpeasy-hub-connector' ) );
		}
		if ( 'plugin' === $kind ) {
			return self::plugin( $id, $wanted );
		}
		if ( 'theme' === $kind ) {
			return self::theme( $id, $wanted );
		}
		if ( 'core' === $kind ) {
			return self::core( $wanted );
		}
		if ( 'translation' === $kind ) {
			return self::translations();
		}
		return self::fail( __( 'That is not something the Hub can update.', 'wpeasy-hub-connector' ) );
	}

	private static function fail( $message, $extra = array() ) {
		return array_merge( array( 'ok' => false, 'status' => 'failed', 'message' => $message ), $extra );
	}

	/** The codes of errors that happen before WordPress touches any files (the download or the package): the old version is still in place, so there is nothing to put back. */
	const UNTOUCHED = array( 'download_failed', 'http_request_failed', 'no_package', 'incompatible_archive', 'fs_unavailable', 'fs_no_plugins_dir', 'fs_no_themes_dir', 'fs_no_content_dir', 'fs_no_root_dir', 'up_to_date' );

	/**
	 * Every error WordPress reported for this upgrade: what it returned, what its skin kept, and (with the Ajax skin) every error raised on the way. A failed download is the
	 * important case: WordPress's upgrader then returns plain false with no error, and the reason is only in the skin.
	 *
	 * @return list<array{code: string, message: string, detail: string}>
	 */
	private static function errors( $result, $skin ) {
		$found = array();
		$add   = function ( $e ) use ( &$found ) {
			if ( ! is_wp_error( $e ) ) {
				return;
			}
			foreach ( $e->get_error_codes() as $code ) {
				$data = $e->get_error_data( $code );
				if ( is_array( $data ) || is_object( $data ) ) {
					$data = wp_json_encode( $data );
				}
				$found[ $code . '|' . $e->get_error_message( $code ) ] = array( 'code' => (string) $code, 'message' => (string) $e->get_error_message( $code ), 'detail' => substr( (string) $data, 0, 300 ) );
			}
		};
		$add( $result );
		$add( isset( $skin->result ) ? $skin->result : null );
		if ( ( ! $result || is_wp_error( $result ) ) && method_exists( $skin, 'get_errors' ) ) { // only when it did not succeed: a passing warning never turns a good update into a failure
			$add( $skin->get_errors() );
		}
		return array_values( $found );
	}

	/** The error that explains it best: one from before any file was touched when there is one, else the first. */
	private static function main_error( $result, $skin ) {
		$all = self::errors( $result, $skin );
		foreach ( $all as $e ) {
			if ( in_array( $e['code'], self::UNTOUCHED, true ) ) {
				return $e;
			}
		}
		return $all ? $all[0] : null;
	}

	/** True when WordPress failed before it touched any files. */
	private static function untouched( $result, $skin ) {
		$e = self::main_error( $result, $skin );
		return $e && in_array( $e['code'], self::UNTOUCHED, true );
	}

	/** What the Hub is told about the error, so it can tell a busy vendor (try again later) from a licence problem (do not). */
	private static function error_info( $result, $skin ) {
		$e = self::main_error( $result, $skin );
		return $e ? array( 'error' => array( 'code' => $e['code'], 'detail' => $e['detail'], 'codes' => array_slice( array_column( self::errors( $result, $skin ), 'code' ), 0, 5 ) ) ) : array();
	}

	/** Why an upgrade did not work, in words, or null when it did. (WordPress returns true, an array, false or a WP_Error; the skin keeps its own errors.) */
	private static function why_not( $result, $skin ) {
		$e = self::main_error( $result, $skin );
		if ( $e ) {
			return trim( $e['message'] . ( '' !== $e['detail'] && false === strpos( $e['message'], $e['detail'] ) ? ' ' . $e['detail'] : '' ) );
		}
		if ( ! $result ) {
			return __( 'WordPress could not update it.', 'wpeasy-hub-connector' );
		}
		return null;
	}

	/** True when WordPress has no real download address for an update: a premium plugin or theme whose licence or subscription has lapsed (or was never connected) offers a placeholder instead. */
	public static function no_download( $package ) {
		return ! is_string( $package ) || ! preg_match( '#^https?://#i', $package );
	}

	private static function no_download_message() {
		return __( 'The update cannot be downloaded: this is a premium plugin or theme whose licence or subscription is not active (WordPress has no download address for it). Renew or connect it with its seller, then try again. Nothing was changed.', 'wpeasy-hub-connector' );
	}

	/** Nothing to do because it is already there: not an error. */
	private static function already( $version ) {
		return array( 'ok' => true, 'status' => 'updated', 'message' => __( 'Already updated.', 'wpeasy-hub-connector' ), 'from' => $version, 'to' => $version, 'backup' => false );
	}

	/** The Ajax skin keeps every error raised during the upgrade (the automatic one does not), so a failed download can be told apart from a broken update. */
	private static function skin() {
		return class_exists( 'WP_Ajax_Upgrader_Skin' ) ? new \WP_Ajax_Upgrader_Skin() : new \Automatic_Upgrader_Skin();
	}

	private static function plugin( $file, $wanted ) {
		$plugins = get_plugins();
		if ( ! isset( $plugins[ $file ] ) ) {
			return self::fail( __( 'That plugin is not on this website any more.', 'wpeasy-hub-connector' ) );
		}
		wp_update_plugins();
		$offers = get_site_transient( 'update_plugins' );
		if ( empty( $offers->response[ $file ] ) ) {
			if ( '' !== (string) $wanted && version_compare( (string) $plugins[ $file ]['Version'], (string) $wanted, '>=' ) ) {
				return self::already( $plugins[ $file ]['Version'] ); // updated by someone (or something) else since the Hub looked
			}
			return self::fail( __( 'No update is offered for this plugin any more.', 'wpeasy-hub-connector' ) );
		}
		if ( isset( $offers->response[ $file ]->new_version ) && version_compare( (string) $offers->response[ $file ]->new_version, (string) $plugins[ $file ]['Version'], '<=' ) ) {
			// Already on this version (WordPress was still listing the offer): nothing to do, and nothing to put back.
			return self::already( $plugins[ $file ]['Version'] );
		}
		if ( self::no_download( isset( $offers->response[ $file ]->package ) ? $offers->response[ $file ]->package : '' ) ) {
			return self::fail( self::no_download_message() ); // before anything is touched: no backup, nothing to put back
		}
		$from   = $plugins[ $file ]['Version'];
		$active = is_plugin_active( $file );
		$net    = is_multisite() && is_plugin_active_for_network( $file );
		$dir    = dirname( $file );
		$source = '.' === $dir ? WP_PLUGIN_DIR . '/' . $file : WP_PLUGIN_DIR . '/' . $dir;

		$backup = Backup::make( 'plugin', '.' === $dir ? basename( $file, '.php' ) : $dir, $source, $from );
		if ( is_wp_error( $backup ) ) {
			return self::fail( $backup->get_error_message() );
		}

		// Anything that goes wrong from here (an error from WordPress, a PHP fatal in the updated code, a failed check) puts the backup back.
		try {
			$skin   = self::skin();
			$result = ( new \Plugin_Upgrader( $skin ) )->upgrade( $file, array( 'clear_update_cache' => true ) );
			wp_clean_plugins_cache( true );
			$why = self::why_not( $result, $skin );
			if ( null !== $why ) {
				if ( self::untouched( $result, $skin ) ) {
					return self::fail( $why . ' ' . __( 'Nothing was changed on the website.', 'wpeasy-hub-connector' ), array( 'from' => $from, 'untouched' => true ) + self::error_info( $result, $skin ) );
				}
				return self::put_back( 'plugin', $backup, $source, $file, $active, $net, $why, $from );
			}
			if ( $active && ! is_plugin_active( $file ) ) {
				activate_plugin( $file, '', $net, true );
			}
			$health = Health::check();
			if ( ! $health['ok'] ) {
				return self::put_back( 'plugin', $backup, $source, $file, $active, $net, $health['message'], $from );
			}
		} catch ( \Throwable $e ) {
			return self::put_back( 'plugin', $backup, $source, $file, $active, $net, $e->getMessage(), $from );
		}
		$now = get_plugins();
		return array( 'ok' => true, 'status' => 'updated', 'message' => '', 'from' => $from, 'to' => isset( $now[ $file ] ) ? $now[ $file ]['Version'] : $wanted, 'backup' => true );
	}

	private static function theme( $slug, $wanted ) {
		$theme = wp_get_theme( $slug );
		if ( ! $theme->exists() ) {
			return self::fail( __( 'That theme is not on this website any more.', 'wpeasy-hub-connector' ) );
		}
		wp_update_themes();
		$offers = get_site_transient( 'update_themes' );
		if ( empty( $offers->response[ $slug ] ) ) {
			if ( '' !== (string) $wanted && version_compare( (string) $theme->get( 'Version' ), (string) $wanted, '>=' ) ) {
				return self::already( (string) $theme->get( 'Version' ) );
			}
			return self::fail( __( 'No update is offered for this theme any more.', 'wpeasy-hub-connector' ) );
		}
		if ( isset( $offers->response[ $slug ]['new_version'] ) && version_compare( (string) $offers->response[ $slug ]['new_version'], (string) $theme->get( 'Version' ), '<=' ) ) {
			return self::already( (string) $theme->get( 'Version' ) );
		}
		if ( self::no_download( isset( $offers->response[ $slug ]['package'] ) ? $offers->response[ $slug ]['package'] : '' ) ) {
			return self::fail( self::no_download_message() );
		}
		$from   = (string) $theme->get( 'Version' );
		$source = get_theme_root( $slug ) . '/' . $slug;
		$backup = Backup::make( 'theme', $slug, $source, $from );
		if ( is_wp_error( $backup ) ) {
			return self::fail( $backup->get_error_message() );
		}

		try {
			$skin   = self::skin();
			$result = ( new \Theme_Upgrader( $skin ) )->upgrade( $slug, array( 'clear_update_cache' => true ) );
			wp_clean_themes_cache( true );
			$why = self::why_not( $result, $skin );
			if ( null !== $why ) {
				if ( self::untouched( $result, $skin ) ) {
					return self::fail( $why . ' ' . __( 'Nothing was changed on the website.', 'wpeasy-hub-connector' ), array( 'from' => $from, 'untouched' => true ) + self::error_info( $result, $skin ) );
				}
				return self::put_back( 'theme', $backup, $source, null, false, false, $why, $from );
			}
			$health = Health::check();
			if ( ! $health['ok'] ) {
				return self::put_back( 'theme', $backup, $source, null, false, false, $health['message'], $from );
			}
		} catch ( \Throwable $e ) {
			return self::put_back( 'theme', $backup, $source, null, false, false, $e->getMessage(), $from );
		}
		return array( 'ok' => true, 'status' => 'updated', 'message' => '', 'from' => $from, 'to' => (string) wp_get_theme( $slug )->get( 'Version' ), 'backup' => true );
	}

	/**
	 * Installs every translation (language pack) waiting, with WordPress's own language updater. Only language files change (in wp-content/languages), so there is no
	 * backup and nothing to put back. A person's deferral (WordPress 7.2) is respected, because the list comes from Translations::waiting().
	 */
	private static function translations() {
		require_once ABSPATH . 'wp-admin/includes/update.php';
		// WordPress keeps its list of updates for 12 hours (and only learns a language's packs for plugins and themes when it asks again), so ask afresh.
		delete_site_transient( 'update_plugins' );
		delete_site_transient( 'update_themes' );
		wp_version_check( array(), true );
		wp_update_plugins();
		wp_update_themes();
		$items = array();
		foreach ( (array) wp_get_translation_updates() as $u ) {
			if ( ! function_exists( 'wp_is_translation_update_deferred' ) || ! wp_is_translation_update_deferred( $u ) ) {
				$items[] = $u;
			}
		}
		$before = count( $items );
		if ( 0 === $before ) {
			return array( 'ok' => true, 'status' => 'updated', 'message' => __( 'No translations were waiting.', 'wpeasy-hub-connector' ), 'from' => '0', 'to' => '0', 'backup' => false, 'count' => 0 );
		}
		$skin   = self::skin();
		$result = ( new \Language_Pack_Upgrader( $skin ) )->bulk_upgrade( $items );
		$done   = 0;
		foreach ( is_array( $result ) ? $result : array() as $one ) {
			if ( $one && ! is_wp_error( $one ) ) {
				++$done;
			}
		}
		// Look again, so the Hub sees what is still waiting (installing a language can also reveal packs for plugins and themes that were not listed before).
		delete_site_transient( 'update_plugins' );
		delete_site_transient( 'update_themes' );
		wp_version_check( array(), true );
		wp_update_plugins();
		wp_update_themes();
		$after = count( Translations::waiting() );
		$extra = array( 'from' => (string) $before, 'to' => (string) $after, 'backup' => false, 'count' => $done );
		if ( 0 === $done ) {
			$why = is_wp_error( $result ) ? $result->get_error_message() : (string) self::why_not( false, $skin );
			return self::fail( '' !== $why && __( 'WordPress could not update it.', 'wpeasy-hub-connector' ) !== $why ? $why : __( 'WordPress could not install the translations.', 'wpeasy-hub-connector' ), $extra );
		}
		$message = $done < $before ? sprintf( /* translators: 1: installed, 2: asked for */ __( 'Installed %1$d of %2$d translations.', 'wpeasy-hub-connector' ), $done, $before ) : '';
		return array( 'ok' => true, 'status' => 'updated', 'message' => $message ) + $extra;
	}

	/** WordPress itself: no backup is possible (it is the whole site), so this only updates, checks and reports. */
	private static function core( $wanted ) {
		global $wp_version;
		$from = $wp_version;
		wp_version_check( array(), true );
		$offer = null;
		foreach ( (array) get_core_updates() as $u ) {
			if ( isset( $u->response ) && 'upgrade' === $u->response ) {
				$offer = $u;
				break;
			}
		}
		if ( ! $offer ) {
			if ( '' !== (string) $wanted && version_compare( (string) $from, (string) $wanted, '>=' ) ) {
				return self::already( $from );
			}
			return self::fail( __( 'No WordPress update is offered any more.', 'wpeasy-hub-connector' ) );
		}
		$skin   = self::skin();
		$result = ( new \Core_Upgrader( $skin ) )->upgrade( $offer );
		if ( is_wp_error( $result ) || ! $result ) {
			$extra = array( 'from' => $from ) + self::error_info( $result, $skin );
			if ( self::untouched( $result, $skin ) ) {
				$extra['untouched'] = true;
			}
			return self::fail( (string) self::why_not( $result, $skin ), $extra );
		}
		$health = Health::check();
		if ( ! $health['ok'] ) {
			return self::fail( $health['message'] . ' ' . __( 'WordPress itself cannot be put back automatically: check the website now.', 'wpeasy-hub-connector' ), array( 'from' => $from, 'to' => is_string( $result ) ? $result : $wanted ) );
		}
		return array( 'ok' => true, 'status' => 'updated', 'message' => '', 'from' => $from, 'to' => is_string( $result ) ? $result : $wanted, 'backup' => false );
	}

	/** The update broke it (or failed half way): put the backup back, check again, and say plainly what happened. */
	private static function put_back( $kind, $backup, $source, $file, $active, $net, $reason, $from ) {
		$restored = Backup::restore( $backup, $source );
		if ( 'plugin' === $kind ) {
			wp_clean_plugins_cache( true );
			if ( $active && $file && ! is_plugin_active( $file ) ) {
				activate_plugin( $file, '', $net, true );
			}
		} else {
			wp_clean_themes_cache( true );
		}
		if ( is_wp_error( $restored ) ) {
			return self::fail( $reason . ' ' . sprintf( /* translators: 1: why, 2: backup path */ __( 'Putting the old version back failed (%1$s): check the website now. The backup is the zip file %2$s.', 'wpeasy-hub-connector' ), $restored->get_error_message(), $backup ), array( 'from' => $from, 'backup' => true ) );
		}
		$health = Health::check();
		if ( ! $health['ok'] ) {
			return self::fail( $reason . ' ' . __( 'The old version was put back, but the website still has a problem: check it now.', 'wpeasy-hub-connector' ), array( 'from' => $from, 'backup' => true ) );
		}
		return array( 'ok' => false, 'status' => 'reverted', 'message' => $reason, 'from' => $from, 'to' => $from, 'backup' => true );
	}
}
