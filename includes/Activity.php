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
	/** Each change itself (what, when, a link, who) is kept in its own option: at most MAX_CHANGES for KEEP_DAYS, and the newest SEND_CHANGES go with every report (the Hub keeps the history). */
	const CHANGES_OPTION = 'wpeasy_hub_changes';
	const MAX_CHANGES    = 1000;
	const SEND_CHANGES   = 100;
	const MAX_PER_REQUEST = 200;
	/** What a status change is called in the list of changes. */
	const ACTION_NAMES = array( 'publish' => 'published', 'draft' => 'drafted', 'pending' => 'pending', 'private' => 'made_private', 'future' => 'scheduled', 'trash' => 'trashed' );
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
	/** @var array<int, array<string, mixed>> the changes made in this request, written once at the end */
	private static $events = array();
	private static $seq = 0;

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
			self::log( $post, 'added', (string) $new );
			return;
		}
		if ( in_array( $new, self::STATUSES, true ) ) {
			self::add( $type, 'to_' . $new );
			self::log( $post, self::ACTION_NAMES[ $new ], (string) $new, (string) $old );
		}
	}

	/**
	 * Writes down one change: what it was, which item (title and links) and who did it. A title, an address and a person's display name, nothing of the content itself, never an email address.
	 *
	 * @param object $post
	 */
	private static function log( $post, $action, $status, $from = '' ) {
		if ( count( self::$events ) >= self::MAX_PER_REQUEST ) {
			return; // a bulk import: the counts still have it all
		}
		$id    = (int) $post->ID;
		$user  = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		$title = isset( $post->post_title ) ? trim( wp_strip_all_tags( (string) $post->post_title ) ) : '';
		++self::$seq;
		self::$events[] = array(
			'id'     => $id . '-' . $action . '-' . time() . '-' . self::$seq,
			't'      => gmdate( 'Y-m-d H:i:s' ),
			'post'   => $id,
			'type'   => (string) $post->post_type,
			'action' => $action,
			'status' => $status,
			'from'   => $from,
			'title'  => function_exists( 'mb_substr' ) ? mb_substr( $title, 0, 150 ) : substr( $title, 0, 150 ),
			'url'    => (string) get_permalink( $id ),
			'edit'   => 'deleted' === $action ? '' : (string) get_edit_post_link( $id, 'raw' ),
			'by'     => ( $user && ! empty( $user->ID ) ) ? mb_substr( (string) $user->display_name, 0, 80 ) : '',
		);
		if ( ! self::$hooked ) {
			self::$hooked = true;
			add_action( 'shutdown', array( __CLASS__, 'flush' ), 5 );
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
		self::log( $after, 'edited', (string) $after->post_status );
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
		self::log( $post, 'deleted', (string) $post->post_status );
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
		if ( self::$events ) {
			self::flush_changes();
		}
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

	/** Adds this request's changes to the stored list (read again just before), dropping the oldest beyond MAX_CHANGES or KEEP_DAYS. */
	private static function flush_changes() {
		$list = get_option( self::CHANGES_OPTION );
		$list = is_array( $list ) ? $list : array();
		$list = array_merge( $list, self::$events );
		self::$events = array();
		update_option( self::CHANGES_OPTION, self::prune_changes( $list ), false );
	}

	/** @param array<int, array<string, mixed>> $list */
	public static function prune_changes( array $list, $now = null ) {
		$cut  = gmdate( 'Y-m-d H:i:s', ( $now ? $now : time() ) - self::KEEP_DAYS * 86400 );
		$list = array_values( array_filter( $list, function ( $e ) use ( $cut ) {
			return is_array( $e ) && isset( $e['t'] ) && $e['t'] >= $cut;
		} ) );
		return count( $list ) > self::MAX_CHANGES ? array_slice( $list, -self::MAX_CHANGES ) : $list;
	}

	/** The newest changes, for the report (oldest first). @return array<int, array<string, mixed>> */
	public static function changes() {
		$list = get_option( self::CHANGES_OPTION );
		$list = is_array( $list ) ? self::prune_changes( $list ) : array();
		return array_slice( $list, -self::SEND_CHANGES );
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
		foreach ( self::changes() as $e ) {
			if ( empty( $e['type'] ) ) {
				continue;
			}
			// the type names of changes too (a type with only changes still needs its plural name)
			$object = function_exists( 'get_post_type_object' ) ? get_post_type_object( (string) $e['type'] ) : null;
			if ( $object && ! empty( $object->public ) && ! isset( $labels[ $e['type'] ] ) ) {
				$labels[ $e['type'] ] = isset( $object->labels->name ) ? (string) $object->labels->name : (string) $e['type'];
			}
		}
		return array( 'since' => (string) $data['since'], 'days' => $days, 'types' => $labels, 'changes' => self::changes() );
	}

	/** For tests: forget what this request has counted. */
	public static function reset() {
		self::$buffer = array();
		self::$edited = null;
		self::$hooked = false;
		self::$events = array();
		self::$seq    = 0;
	}
}
