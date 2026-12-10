<?php
namespace WPEasy\HubConnector;

defined( 'ABSPATH' ) || exit;

/**
 * Connecting a client's Hub portal login to their own WordPress user, so the portal's "Log in to WordPress" button can sign them in afterwards.
 *
 *   1. start   (POST ?wpeasy_hub_link=start, from the Hub in a new tab): a signed "link" token (LoginToken, kind "link", lasts up to 30 minutes) is
 *              checked and kept in a short-lived cookie, then the person goes to "finish".
 *   2. finish  (GET): not signed in = WordPress's own sign-in page, which comes back here. Signed in = a page asking them to confirm which WordPress
 *              account to connect, with a way to use another one.
 *   3. confirm (POST, WordPress nonce): the token is used up (it works once) and the Hub is told, in a request signed with this website's pairing secret,
 *              which WordPress user signed in. Only then does the Hub remember the connection.
 *
 * Nothing here signs anyone in: WordPress's own sign-in page does that (with any security or two-factor plugin the website has). Respects the
 * "one-click login" switch in Settings > Hub Connector.
 */
class PortalLink {
	const COOKIE = 'wpeasy_hub_link';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'handle' ), 1 );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	public static function handle() {
		$step = isset( $_GET['wpeasy_hub_link'] ) ? sanitize_key( wp_unslash( $_GET['wpeasy_hub_link'] ) ) : '';
		if ( '' === $step ) {
			return;
		}
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		$post = 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' );

		if ( ! Store::connected() || ! Store::get( 'allow_login', true ) ) {
			self::page( __( 'Not available', 'wpeasy-hub-connector' ), '<p>' . esc_html__( 'Logging in from the Hub is switched off for this website.', 'wpeasy-hub-connector' ) . '</p>', 403 );
		}

		if ( 'start' === $step && $post ) {
			$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
			if ( ! self::read( $token ) ) {
				self::page( __( 'This link did not work', 'wpeasy-hub-connector' ), '<p>' . esc_html__( 'It may have expired or already been used. Go back to your portal and press Connect again.', 'wpeasy-hub-connector' ) . '</p>', 403 );
			}
			setcookie( self::COOKIE, $token, array( 'expires' => time() + LoginToken::LINK_LIFETIME, 'path' => COOKIEPATH ? COOKIEPATH : '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
			wp_safe_redirect( self::url( 'finish' ) );
			exit;
		}

		$token = self::cookie();
		$p     = $token ? self::read( $token ) : null;
		if ( ! $p ) {
			self::page( __( 'Nothing to connect', 'wpeasy-hub-connector' ), '<p>' . esc_html__( 'The connection request has expired. Go back to your portal and press Connect again.', 'wpeasy-hub-connector' ) . '</p>', 403 );
		}

		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( self::url( 'finish' ) ) );
			exit;
		}
		$user = wp_get_current_user();

		if ( 'confirm' === $step && $post ) {
			if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'wpeasy_hub_link' ) ) {
				self::page( __( 'Please try again', 'wpeasy-hub-connector' ), '<p>' . esc_html__( 'This page was open too long. Go back and press Connect again.', 'wpeasy-hub-connector' ) . '</p>', 403 );
			}
			if ( ! Login::claim_nonce( 'link-' . $p['n'] ) ) {
				self::page( __( 'Already used', 'wpeasy-hub-connector' ), '<p>' . esc_html__( 'This connection request has already been used. Go back to your portal and press Connect again if it did not work.', 'wpeasy-hub-connector' ) . '</p>', 403 );
			}
			$res = Client::signed_post( '/api/connector/portal-link', array(
				'token' => $token,
				'user'  => array( 'id' => (int) $user->ID, 'login' => $user->user_login, 'name' => $user->display_name, 'roles' => array_values( (array) $user->roles ) ),
			) );
			self::forget();
			if ( empty( $res['ok'] ) ) {
				$why = ! empty( $res['data']['message'] ) ? $res['data']['message'] : __( 'The Hub could not save the connection. Go back to your portal and try again.', 'wpeasy-hub-connector' );
				self::page( __( 'Not connected', 'wpeasy-hub-connector' ), '<p>' . esc_html( $why ) . '</p>', 502 );
			}
			self::page( __( 'Connected', 'wpeasy-hub-connector' ),
				'<p>' . esc_html( sprintf( /* translators: %s: WordPress display name */ __( 'Your Hub portal is now connected to %s. From now on, Log in to WordPress in your portal signs you straight in.', 'wpeasy-hub-connector' ), $user->display_name ) ) . '</p>'
				. '<p>' . esc_html__( 'You can close this tab.', 'wpeasy-hub-connector' ) . '</p>' );
		}

		// finish (signed in): ask which account to connect.
		$who  = isset( $p['nm'] ) ? (string) $p['nm'] : '';
		$body = '<p>' . esc_html( '' !== $who
				? sprintf( /* translators: 1: Hub person, 2: WordPress name, 3: WordPress login */ __( 'Connect the Hub portal login of %1$s to the WordPress account %2$s (%3$s)?', 'wpeasy-hub-connector' ), $who, $user->display_name, $user->user_login )
				: sprintf( /* translators: 1: WordPress name, 2: WordPress login */ __( 'Connect your Hub portal login to the WordPress account %1$s (%2$s)?', 'wpeasy-hub-connector' ), $user->display_name, $user->user_login ) ) . '</p>'
			. '<p>' . esc_html__( 'After this, the Log in to WordPress button in your portal signs you in as this account without asking for a password.', 'wpeasy-hub-connector' ) . '</p>'
			. '<form method="post" action="' . esc_url( self::url( 'confirm' ) ) . '">' . wp_nonce_field( 'wpeasy_hub_link', '_wpnonce', false, false )
			. '<p><button type="submit">' . esc_html__( 'Connect', 'wpeasy-hub-connector' ) . '</button></p></form>'
			. '<p><a href="' . esc_url( wp_logout_url( self::url( 'finish' ) ) ) . '">' . esc_html__( 'Use a different WordPress account', 'wpeasy-hub-connector' ) . '</a></p>';
		self::page( __( 'Connect your WordPress login', 'wpeasy-hub-connector' ), $body );
	}

	/** In the dashboard, if a sign-in plugin did not send them back: a link to finish connecting. */
	public static function notice() {
		$token = self::cookie();
		if ( ! $token || ! self::read( $token ) ) {
			return;
		}
		echo '<div class="notice notice-info"><p>' . esc_html__( 'You started connecting your Hub portal to WordPress.', 'wpeasy-hub-connector' ) . ' <a href="' . esc_url( self::url( 'finish' ) ) . '">' . esc_html__( 'Finish connecting', 'wpeasy-hub-connector' ) . '</a></p></div>';
	}

	/** A link token that is genuine, current, for this connection and of kind "link". @return array|null */
	private static function read( $token ) {
		$p = LoginToken::read( (string) $token, Store::get( 'secret' ), Store::get( 'connection' ), time(), LoginToken::LINK_LIFETIME );
		return ( $p && isset( $p['k'] ) && 'link' === $p['k'] ) ? $p : null;
	}

	private static function cookie() {
		return isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
	}

	private static function forget() {
		setcookie( self::COOKIE, '', array( 'expires' => time() - 3600, 'path' => COOKIEPATH ? COOKIEPATH : '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
	}

	private static function url( $step ) {
		return add_query_arg( 'wpeasy_hub_link', $step, home_url( '/' ) );
	}

	private static function page( $title, $body, $status = 200 ) {
		status_header( $status );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>' . esc_html( $title ) . '</title>'
			. '<style>body{font:16px/1.5 system-ui,sans-serif;max-width:34rem;margin:3rem auto;padding:0 1.25rem;color:#141414;background:#fff}h1{font-size:1.3rem}button{font:inherit;font-weight:700;padding:.5rem 1.2rem;border-radius:.5rem;border:0;background:#ffd64f;color:#141414;cursor:pointer}a{color:#0a6fa3}@media (prefers-color-scheme:dark){body{color:#eee;background:#141414}a{color:#5cc4f5}}</style>'
			. '</head><body><h1>' . esc_html( $title ) . '</h1>' . $body . '</body></html>';
		exit;
	}
}
