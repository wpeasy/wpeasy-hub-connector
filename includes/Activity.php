<?php
namespace WPEasy\HubConnector;

defined( 'ABSPATH' ) || exit;

/**
 * Counts what happens to this website's content, for the client report: how many posts, pages and other content types were added, edited and deleted each day, and how many were published,
 * moved to draft, made pending, private or scheduled, or trashed. COUNTS ONLY, per day and per content type: never a title, a word of the content, an address, or who did it.
 *
 * Only content types that have a public face are counted (posts, pages, products, events...), never media files, menus, templates, orders, form entries or other things people did.
 * A post counts as edited at most once a day (a page builder that saves every few seconds is one edit). Counts are kept here for KEEP_DAYS and sent with each report for the last SEND_DAYS;
 * the Hub keeps the history. Recording starts the day this version first runs (`since`): WordPress keeps no history to read back.
 */
class Activity {
	const OPTION    = 'wpeasy_hub_activity';
	const KEEP_DAYS = 60;
	const SEND_DAYS = 45;
	const MAX_IDS   = 5000;
	/** The counters a day and a content type can hold. */
	const COUNTERS  = array( 'added', 'edited', 'deleted', 'to_publish', 'to_draft', 'to_pending', 'to_private', 'to_future', 'to_trash' );
	/** Statuses whose arrival is counted (as "to_<status>"). */
	const STATUSES  = array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' );
	/** Never counted, whatever they claim: they are not the website's content. */
	const SKIP_TYPES = array( 'attachment', 'revision', 'nav_menu_item', 'custom_css', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_global_styles', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_font_family', 'wp_font_face' );

	/** @var array<string, array<string, array<string, int>>> counts made in this request, written once at the end: day => type => counter => n */
	private static $buffer = array();
	/** @var array<int, true>|null the posts already counted as edited today (loaded once) */
	private static $edited = null;
	private static $hooked = false;

	public static function init() {
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 10, 3 );
		add_action( 'post_updated', array( __CLASS__, 'on_updated' ), 10, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'on_delete' ), 10, 2 );
	}

	public static function today() {
		return gmdate( 'Y-m-d' );
	}

	/** Is this the kind of content that is counted? */
	public static function counts( $post ) {
		if ( ! is_object( $post ) || empty( $post->post_type ) || in_array( $post->post_type, self::SKIP_TYPES, true ) ) {
			return false;
		}
		if ( ! Store::connected() ) {
			return false;
		}
		if ( function_exists( 'wp_is_post_revision' ) && wp_is_post_revision( $post ) ) {
			return false;
		}
		if ( function_exists( 'wp_is_post_autosave' ) && wp_is_post_autosave( $post ) ) {
			return false;
		}
		$object = function_exists( 'get_post_type_object' ) ? get_post_type_object( $post->post_type ) : null;
		return $object && ! empty( $object->public );
	}

	private static function add( $type, $counter ) {
		$day = self::today();
		if ( ! isset( self::$buffer[ $day ][ $type ][ $counter ] ) ) {
			self::$buffer[ $day ][ $type ][ $counter ] = 0;
		}
		++self::$buffer[ $day ][ $type ][ $counter ];
		if ( ! self::$hooked ) {
			self::$hooked = true;
			add_action( 'shutdown', array( __CLASS__, 'flush' ), 5 );
		}
	}

	/** A post changed status (or was made). */
	public static function on_transition( $new, $old, $post ) {
		if ( $new === $old || 'auto-draft' === $new || ! self::counts( $post ) ) {
			return;
		}
		$type = (string) $post->post_type;
		if ( 'new' === $old || 'auto-draft' === $old ) {
			self::add( $type, 'added' );
			if ( 'publish' === $new ) {
				self::add( $type, 'to_publish' ); // made and published in one go: it was published
			}
			return;
		}
		if ( in_array( $new, self::STATUSES, true ) ) {
			self::add( $type, 'to_' . $new );
		}
	}

	/** A post was saved (this does not run when it is first made). Counted as an edit when its status did not change, once per post per day. */
	public static function on_updated( $id, $after, $before ) {
		if ( ! self::counts( $after ) || ! is_object( $before ) || $after->post_status !== $before->post_status || in_array( $after->post_status, array( 'auto-draft', 'trash', 'inherit' ), true ) ) {
			return;
		}
		$edited = self::edited();
		if ( isset( $edited[ (int) $id ] ) || count( $edited ) >= self::MAX_IDS ) {
			return;
		}
		self::$edited[ (int) $id ] = true;
		self::add( (string) $after->post_type, 'edited' );
	}

	/** A post was deleted for good (moving it to the bin is a status change, counted above). */
	public static function on_delete( $id, $post = null ) {
		if ( ! is_object( $post ) && function_exists( 'get_post' ) ) {
			$post = get_post( $id );
		}
		if ( ! is_object( $post ) || 'auto-draft' === $post->post_status || ! self::counts( $post ) ) {
			return;
		}
		self::add( (string) $post->post_type, 'deleted' );
	}

	/** The ids already counted as edited today (a new day starts empty). @return array<int, true> */
	private static function edited() {
		if ( null === self::$edited ) {
			$data         = get_option( self::OPTION );
			$data         = is_array( $data ) ? $data : array();
			self::$edited = ( isset( $data['edited']['day'] ) && self::today() === $data['edited']['day'] && ! empty( $data['edited']['ids'] ) && is_array( $data['edited']['ids'] ) ) ? $data['edited']['ids'] : array();
		}
		return self::$edited;
	}

	/** Writes what was counted in this request (read again just before, so two requests at once lose as little as possible). */
	public static function flush() {
		if ( ! self::$buffer ) {
			return;
		}
		$data = self::load();
		foreach ( self::$buffer as $day => $types ) {
			foreach ( $types as $type => $counters ) {
				foreach ( $counters as $counter => $n ) {
					$data['days'][ $day ][ $type ][ $counter ] = ( isset( $data['days'][ $day ][ $type ][ $counter ] ) ? (int) $data['days'][ $day ][ $type ][ $counter ] : 0 ) + (int) $n;
				}
			}
		}
		if ( null !== self::$edited ) {
			$ids = ( isset( $data['edited']['day'] ) && self::today() === $data['edited']['day'] && is_array( $data['edited']['ids'] ) ) ? $data['edited']['ids'] : array();
			$data['edited'] = array( 'day' => self::today(), 'ids' => $ids + self::$edited );
		}
		self::$buffer = array();
		update_option( self::OPTION, self::prune( $data ), false );
	}

	/** The stored counts, with `since` set (the first day anything is recorded or reported). */
	public static function load() {
		$data = get_option( self::OPTION );
		$data = is_array( $data ) ? $data : array();
		if ( empty( $data['since'] ) ) {
			$data['since'] = self::today();
		}
		if ( empty( $data['days'] ) || ! is_array( $data['days'] ) ) {
			$data['days'] = array();
		}
		return $data;
	}

	/** Forgets days older than KEEP_DAYS. */
	public static function prune( array $data, $today = null ) {
		$cut = gmdate( 'Y-m-d', strtotime( ( $today ? $today : self::today() ) . ' UTC' ) - self::KEEP_DAYS * 86400 );
		foreach ( array_keys( $data['days'] ) as $day ) {
			if ( $day < $cut ) {
				unset( $data['days'][ $day ] );
			}
		}
		return $data;
	}

	/**
	 * What goes into the report: when recording began, the counts for the last SEND_DAYS days (only content types that still have a public face), and each type's name.
	 *
	 * @return array{since: string, days: array<string, array<string, array<string, int>>>, types: array<string, string>}
	 */
	public static function report() {
		$data = self::load();
		if ( false === get_option( self::OPTION ) ) {
			update_option( self::OPTION, $data, false ); // recording starts now: remember the day
		}
		$labels = array();
		$days   = array();
		$from   = gmdate( 'Y-m-d', time() - self::SEND_DAYS * 86400 );
		foreach ( $data['days'] as $day => $types ) {
			if ( $day < $from ) {
				continue;
			}
			foreach ( $types as $type => $counters ) {
				$object = function_exists( 'get_post_type_object' ) ? get_post_type_object( $type ) : null;
				if ( ! $object || empty( $object->public ) ) {
					continue; // no longer a content type of this website
				}
				$labels[ $type ] = isset( $object->labels->name ) ? (string) $object->labels->name : $type;
				foreach ( self::COUNTERS as $c ) {
					if ( ! empty( $counters[ $c ] ) ) {
						$days[ $day ][ $type ][ $c ] = (int) $counters[ $c ];
					}
				}
			}
		}
		return array( 'since' => (string) $data['since'], 'days' => $days, 'types' => $labels );
	}

	/** For tests: forget what this request has counted. */
	public static function reset() {
		self::$buffer = array();
		self::$edited = null;
		self::$hooked = false;
	}
}
