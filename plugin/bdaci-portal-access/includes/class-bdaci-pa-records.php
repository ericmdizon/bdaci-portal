<?php
/**
 * Meeting records: draft and approved minutes, attendance, motions, action items
 * (business arising, carried forward until done), and what members send before a
 * meeting (consent agenda items to pull for discussion, conflict of interest declarations).
 *
 * @package BDACI_Portal_Access
 */

defined( 'ABSPATH' ) || exit;

/**
 * Meeting records.
 */
class BDACI_PA_Records {

	const META_MIN    = '_bdaci_minutes_status'; // draft | approved (no value = approved, as before 2.14).
	const META_MIN_IN = '_bdaci_minutes_approved_in'; // Meeting ID where they were approved.
	const META_MIN_AT = '_bdaci_minutes_approved_at'; // Local date-time.

	const KINDS = array( 'motion', 'action', 'pull', 'conflict' );

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'bdaci_pa_items';
	}

	/**
	 * Create the table.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			'CREATE TABLE ' . self::table() . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				meeting_id bigint(20) unsigned NOT NULL,
				kind varchar(16) NOT NULL DEFAULT '',
				body text NULL,
				who varchar(190) NOT NULL DEFAULT '',
				who_id bigint(20) unsigned NOT NULL DEFAULT 0,
				who2 varchar(190) NOT NULL DEFAULT '',
				status varchar(16) NOT NULL DEFAULT '',
				due varchar(100) NOT NULL DEFAULT '',
				updates text NULL,
				ref_id bigint(20) unsigned NOT NULL DEFAULT 0,
				agenda_key varchar(16) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				pos int(11) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY meeting_id (meeting_id),
				KEY kind (kind)
			) {$wpdb->get_charset_collate()};"
		);
	}

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_post_bdaci_pa_record', array( __CLASS__, 'handle_admin' ) );
	}

	/**
	 * Short escape.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function e( $s ) {
		return esc_html( (string) $s );
	}

	/* ---------------------------------------------------------------------
	 * Minutes status
	 * ------------------------------------------------------------------ */

	/**
	 * Whether a document is draft minutes (not yet approved).
	 *
	 * @param int $doc_id Document.
	 * @return bool
	 */
	public static function is_draft( $doc_id ) {
		return 'draft' === get_post_meta( (int) $doc_id, self::META_MIN, true );
	}

	/**
	 * Mark minutes as draft, or approved.
	 *
	 * @param int  $doc_id     Document.
	 * @param bool $draft      Draft?
	 * @param int  $meeting_id Meeting where they were approved (0 = not recorded).
	 */
	public static function set_draft( $doc_id, $draft, $meeting_id = 0 ) {
		$doc_id = (int) $doc_id;
		if ( ! $doc_id ) {
			return;
		}
		$was = self::is_draft( $doc_id );
		if ( $draft ) {
			update_post_meta( $doc_id, self::META_MIN, 'draft' );
			delete_post_meta( $doc_id, self::META_MIN_IN );
			delete_post_meta( $doc_id, self::META_MIN_AT );
			if ( ! $was ) {
				BDACI_PA_Log::add( 'minutes_draft', '', get_current_user_id(), get_the_title( $doc_id ) );
				BDACI_PA_Agenda::refresh( $doc_id );
			}
			return;
		}
		update_post_meta( $doc_id, self::META_MIN, 'approved' );
		update_post_meta( $doc_id, self::META_MIN_AT, BDACI_PA_Meetings::now() );
		if ( $meeting_id ) {
			update_post_meta( $doc_id, self::META_MIN_IN, (int) $meeting_id );
		} else {
			delete_post_meta( $doc_id, self::META_MIN_IN );
		}
		if ( $was ) {
			BDACI_PA_Log::add( 'minutes_approved', '', get_current_user_id(), get_the_title( $doc_id ) );
			BDACI_PA_Agenda::refresh( $doc_id ); // Minutes the portal made lose their DRAFT heading.
		}
	}

	/**
	 * "Approved at the Board meeting of Nov 30, 2026", or ''.
	 *
	 * @param int $doc_id Document.
	 * @return string
	 */
	public static function approved_text( $doc_id ) {
		if ( 'approved' !== get_post_meta( (int) $doc_id, self::META_MIN, true ) ) {
			return '';
		}
		$m = BDACI_PA_Meetings::get( (int) get_post_meta( (int) $doc_id, self::META_MIN_IN, true ) );
		/* translators: %s: meeting date */
		return $m ? sprintf( __( 'Approved at the meeting of %s', 'bdaci-portal-access' ), BDACI_PA_Meetings::fmt_short( $m->starts_at ) ) : __( 'Approved', 'bdaci-portal-access' );
	}

	/**
	 * Draft minutes the current person can open, newest first.
	 *
	 * @param array $exclude Section IDs to leave out (e.g. committees on the Board page).
	 * @param array $only    Only documents in all of these sections.
	 * @return WP_Post[]
	 */
	public static function drafts( array $exclude = array(), array $only = array( 'minutes' ) ) {
		$args = $only ? array( 'all_of' => $only ) : array( 'section' => 'minutes' );
		if ( $exclude ) {
			$args['exclude'] = $exclude;
		}
		return array_values(
			array_filter(
				BDACI_PA_Sections::docs( $args ),
				static function ( $d ) {
					return self::is_draft( $d->ID );
				}
			)
		);
	}

	/**
	 * Remove draft minutes from a list (for the approved archives).
	 *
	 * @param WP_Post[] $docs Documents.
	 * @return WP_Post[]
	 */
	public static function without_drafts( array $docs ) {
		return array_values(
			array_filter(
				$docs,
				static function ( $d ) {
					return ! self::is_draft( $d->ID );
				}
			)
		);
	}

	/**
	 * Small status pill for a document ('' when it is not minutes with a status).
	 *
	 * @param int $doc_id Document.
	 * @return string
	 */
	public static function pill( $doc_id ) {
		if ( self::is_draft( $doc_id ) ) {
			return '<span class="pill pill-warn" title="' . esc_attr__( 'Not approved yet. The Board approves minutes at its next meeting.', 'bdaci-portal-access' ) . '">' . esc_html__( 'Draft', 'bdaci-portal-access' ) . '</span>';
		}
		$t = self::approved_text( $doc_id );
		return $t ? '<span class="pill pill-ok" title="' . esc_attr( $t ) . '">' . esc_html__( 'Approved', 'bdaci-portal-access' ) . '</span>' : '';
	}

	/* ---------------------------------------------------------------------
	 * Attendance
	 * ------------------------------------------------------------------ */

	/**
	 * Recorded attendance.
	 *
	 * @param object $m Meeting.
	 * @return array present (ids), regrets (ids), staff, guests, saved (bool)
	 */
	public static function attendance( $m ) {
		$a = json_decode( (string) ( $m->attendance ?? '' ), true );
		$a = is_array( $a ) ? $a : array();
		return array(
			'present' => array_map( 'intval', (array) ( $a['present'] ?? array() ) ),
			'regrets' => array_map( 'intval', (array) ( $a['regrets'] ?? array() ) ),
			'staff'   => (string) ( $a['staff'] ?? '' ),
			'guests'  => (string) ( $a['guests'] ?? '' ),
			'saved'   => ! empty( $a ),
		);
	}

	/**
	 * People to take attendance for: everyone invited, plus anyone already recorded.
	 *
	 * @param object $m Meeting.
	 * @return array user ID => [WP_User, RSVP response]
	 */
	public static function roll( $m ) {
		$out = array();
		foreach ( BDACI_PA_Invites::status( $m ) as $uid => $s ) {
			$out[ (int) $uid ] = array( $s['user'], $s['response'] );
		}
		$a = self::attendance( $m );
		foreach ( array_merge( $a['present'], $a['regrets'] ) as $uid ) {
			if ( ! isset( $out[ $uid ] ) && ( $u = get_userdata( $uid ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
				$out[ $uid ] = array( $u, '' );
			}
		}
		return $out;
	}

	/**
	 * Save attendance.
	 *
	 * @param object $m    Meeting.
	 * @param array  $each user ID => present|regrets|absent.
	 * @param string $staff  Staff present (free text).
	 * @param string $guests Guests (free text).
	 */
	public static function save_attendance( $m, array $each, $staff, $guests ) {
		global $wpdb;
		$roll = self::roll( $m );
		$a    = array(
			'present' => array(),
			'regrets' => array(),
			'staff'   => mb_substr( sanitize_text_field( $staff ), 0, 500 ),
			'guests'  => mb_substr( sanitize_text_field( $guests ), 0, 500 ),
		);
		foreach ( $each as $uid => $v ) {
			$uid = (int) $uid;
			if ( isset( $roll[ $uid ] ) && in_array( $v, array( 'present', 'regrets' ), true ) ) {
				$a[ $v ][] = $uid;
			}
		}
		$wpdb->update( BDACI_PA_Meetings::table(), array( 'attendance' => wp_json_encode( $a ) ), array( 'id' => (int) $m->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		BDACI_PA_Log::add( 'record_attendance', '', get_current_user_id(), $m->title . ' ' . $m->starts_at . ': ' . count( $a['present'] ) . ' present, ' . count( $a['regrets'] ) . ' regrets' );
	}

	/**
	 * Names for a list of user IDs.
	 *
	 * @param int[] $ids Users.
	 * @return string[]
	 */
	private static function names( array $ids ) {
		$out = array();
		foreach ( $ids as $id ) {
			$u = get_userdata( (int) $id );
			if ( $u ) {
				$out[] = $u->display_name;
			}
		}
		sort( $out, SORT_FLAG_CASE | SORT_STRING );
		return $out;
	}

	/* ---------------------------------------------------------------------
	 * Items: motions, action items, pull requests, conflict declarations
	 * ------------------------------------------------------------------ */

	/**
	 * Motion results.
	 *
	 * @return array
	 */
	public static function results() {
		return array(
			'carried'   => __( 'Carried', 'bdaci-portal-access' ),
			'defeated'  => __( 'Defeated', 'bdaci-portal-access' ),
			'tabled'    => __( 'Tabled', 'bdaci-portal-access' ),
			'withdrawn' => __( 'Withdrawn', 'bdaci-portal-access' ),
		);
	}

	/**
	 * Action item statuses.
	 *
	 * @return array
	 */
	public static function statuses() {
		return array(
			'open'     => __( 'Open', 'bdaci-portal-access' ),
			'progress' => __( 'In progress', 'bdaci-portal-access' ),
			'deferred' => __( 'Deferred', 'bdaci-portal-access' ),
			'done'     => __( 'Done', 'bdaci-portal-access' ),
		);
	}

	/**
	 * Pill class for a status or result.
	 *
	 * @param string $s Status.
	 * @return string
	 */
	private static function pill_class( $s ) {
		$c = array(
			'carried'   => 'pill-ok',
			'done'      => 'pill-ok',
			'defeated'  => 'pill-err',
			'progress'  => 'pill-warn',
			'open'      => 'pill-warn',
			'deferred'  => 'pill-muted',
			'tabled'    => 'pill-muted',
			'withdrawn' => 'pill-muted',
		);
		return $c[ $s ] ?? 'pill-muted';
	}

	/**
	 * One item.
	 *
	 * @param int $id ID.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) );
	}

	/**
	 * Items of a meeting.
	 *
	 * @param int    $meeting_id Meeting.
	 * @param string $kind       Kind.
	 * @return array
	 */
	public static function items( $meeting_id, $kind ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE meeting_id = %d AND kind = %s ORDER BY pos ASC, id ASC', $meeting_id, $kind ) );
	}

	/**
	 * Action items of a group, with the meeting they were raised at.
	 *
	 * @param string $grp       Meeting group.
	 * @param bool   $open_only Only not done.
	 * @return array of [item, meeting]
	 */
	public static function actions_of( $grp, $open_only = true ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT i.* FROM ' . self::table() . ' i JOIN ' . BDACI_PA_Meetings::table() . ' m ON m.id = i.meeting_id WHERE i.kind = %s AND m.grp = %s ORDER BY m.starts_at ASC, i.pos ASC, i.id ASC', 'action', $grp ) );
		$out  = array();
		foreach ( $rows as $r ) {
			if ( $open_only && 'done' === $r->status ) {
				continue;
			}
			$out[] = array( $r, BDACI_PA_Meetings::get( (int) $r->meeting_id ) );
		}
		return $out;
	}

	/**
	 * Business arising for a meeting: action items raised at earlier meetings of the same group
	 * that were still open when this meeting began, or were closed at this meeting.
	 *
	 * @param object $m Meeting.
	 * @return array of [item, meeting raised at]
	 */
	public static function arising( $m ) {
		$out = array();
		foreach ( self::actions_of( $m->grp, false ) as $pair ) {
			list( $it, $at ) = $pair;
			if ( ! $at || $at->starts_at >= $m->starts_at ) {
				continue;
			}
			if ( 'done' === $it->status && ( (int) $it->ref_id !== (int) $m->id ) ) {
				continue; // Closed at some other meeting.
			}
			$out[] = $pair;
		}
		return $out;
	}

	/**
	 * Open action items owned by a person, in meetings they can see.
	 *
	 * @param int $user_id User.
	 * @return array of [item, meeting]
	 */
	public static function mine( $user_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE kind = 'action' AND who_id = %d AND status <> 'done' ORDER BY id ASC", $user_id ) );
		$out  = array();
		foreach ( $rows as $r ) {
			$m = BDACI_PA_Meetings::get( (int) $r->meeting_id );
			if ( $m && BDACI_PA_Meetings::visible( $m, $user_id ) ) {
				$out[] = array( $r, $m );
			}
		}
		return $out;
	}

	/**
	 * Match a typed name to a portal member, for "my action items".
	 *
	 * @param string $name Name.
	 * @return int User ID or 0.
	 */
	public static function match_person( $name ) {
		$n = strtolower( trim( $name ) );
		if ( '' === $n ) {
			return 0;
		}
		$first = array();
		foreach ( BDACI_PA_Invites::members() as $uid => $row ) {
			$dn = strtolower( $row[0]->display_name );
			if ( $dn === $n || strtolower( $row[0]->user_email ) === $n ) {
				return (int) $uid;
			}
			if ( strtolower( (string) strtok( $dn, ' ' ) ) === $n ) {
				$first[] = (int) $uid;
			}
		}
		return 1 === count( $first ) ? $first[0] : 0;
	}

	/**
	 * Add an item.
	 *
	 * @param int    $meeting_id Meeting.
	 * @param string $kind       Kind.
	 * @param array  $f          Fields.
	 * @return int
	 */
	public static function add( $meeting_id, $kind, array $f ) {
		global $wpdb;
		$now = BDACI_PA_Meetings::now();
		$row = array(
			'meeting_id' => (int) $meeting_id,
			'kind'       => $kind,
			'body'       => mb_substr( sanitize_textarea_field( $f['body'] ?? '' ), 0, 4000 ),
			'who'        => mb_substr( sanitize_text_field( $f['who'] ?? '' ), 0, 190 ),
			'who_id'     => (int) ( $f['who_id'] ?? 0 ),
			'who2'       => mb_substr( sanitize_text_field( $f['who2'] ?? '' ), 0, 190 ),
			'status'     => sanitize_key( $f['status'] ?? '' ),
			'due'        => mb_substr( sanitize_text_field( $f['due'] ?? '' ), 0, 100 ),
			'updates'    => '',
			'ref_id'     => (int) ( $f['ref_id'] ?? 0 ),
			'agenda_key' => substr( sanitize_key( $f['agenda_key'] ?? '' ), 0, 16 ),
			'user_id'    => (int) ( $f['user_id'] ?? get_current_user_id() ),
			'pos'        => count( self::items( $meeting_id, $kind ) ),
			'created_at' => $now,
			'updated_at' => $now,
		);
		$wpdb->insert( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->insert_id;
	}

	/**
	 * Delete an item.
	 *
	 * @param int $id ID.
	 */
	public static function delete( $id ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Delete everything recorded for a meeting (when the meeting is deleted).
	 *
	 * @param int $meeting_id Meeting.
	 */
	public static function delete_for( $meeting_id ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'meeting_id' => (int) $meeting_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Updates of an action item: list of [meeting ID, date, text].
	 *
	 * @param object $it Item.
	 * @return array
	 */
	public static function updates( $it ) {
		$u = json_decode( (string) $it->updates, true );
		return is_array( $u ) ? $u : array();
	}

	/**
	 * A motion's effect on minutes: when a motion to approve minutes is carried, the minutes become
	 * approved; otherwise they go back to draft.
	 *
	 * @param object $it Motion.
	 */
	private static function apply_motion( $it ) {
		if ( ! $it->ref_id ) {
			return;
		}
		$prev = BDACI_PA_Meetings::get( (int) $it->ref_id );
		if ( ! $prev || ! $prev->minutes_id ) {
			return;
		}
		if ( 'carried' === $it->status ) {
			self::set_draft( (int) $prev->minutes_id, false, (int) $it->meeting_id );
		} elseif ( ! self::is_draft( (int) $prev->minutes_id ) && (int) get_post_meta( (int) $prev->minutes_id, self::META_MIN_IN, true ) === (int) $it->meeting_id ) {
			self::set_draft( (int) $prev->minutes_id, true );
		}
	}

	/**
	 * Earlier meetings of the same group, newest first (for "approve the minutes of").
	 *
	 * @param object $m Meeting.
	 * @return array
	 */
	private static function earlier( $m ) {
		$out = array();
		foreach ( array_reverse( BDACI_PA_Meetings::all() ) as $x ) {
			if ( $x->grp === $m->grp && $x->starts_at < $m->starts_at && empty( $x->cancelled_at ) ) {
				$out[] = $x;
			}
		}
		return array_slice( $out, 0, 12 );
	}

	/* ---------------------------------------------------------------------
	 * Members: before the meeting
	 * ------------------------------------------------------------------ */

	/**
	 * Whether a person can send consent pulls / conflict declarations for a meeting.
	 *
	 * @param object $m   Meeting.
	 * @param int    $uid User.
	 * @return bool
	 */
	public static function can_send( $m, $uid ) {
		return $m && 'other' !== $m->grp && empty( $m->cancelled_at ) && ! BDACI_PA_Meetings::is_past( $m ) && BDACI_PA_Meetings::visible( $m, $uid );
	}

	/**
	 * Portal form post from a member (pull a consent item, declare a conflict, take one back).
	 *
	 * @param string $do  Action.
	 * @param int    $uid User.
	 */
	public static function handle_front( $do, $uid ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in BDACI_PA_Portal::handle().
		$m = BDACI_PA_Meetings::get( isset( $_POST['meeting'] ) ? absint( $_POST['meeting'] ) : 0 );
		if ( ! self::can_send( $m, $uid ) ) {
			BDACI_PA_Portal::flash( __( 'This meeting is over or you are not invited to it.', 'bdaci-portal-access' ), 'err' );
			return;
		}
		if ( 'meeting_note_del' === $do ) {
			$it = self::get( isset( $_POST['item'] ) ? absint( $_POST['item'] ) : 0 );
			if ( $it && (int) $it->user_id === (int) $uid && (int) $it->meeting_id === (int) $m->id && in_array( $it->kind, array( 'pull', 'conflict' ), true ) ) {
				self::delete( $it->id );
				BDACI_PA_Portal::flash( __( 'Taken back. The Secretary will see it is gone.', 'bdaci-portal-access' ) );
			}
			return;
		}
		$kind = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : '';
		$body = isset( $_POST['body'] ) ? trim( sanitize_textarea_field( wp_unslash( $_POST['body'] ) ) ) : '';
		// phpcs:enable
		if ( ! in_array( $kind, array( 'pull', 'conflict' ), true ) ) {
			return;
		}
		if ( '' === $body ) {
			BDACI_PA_Portal::flash( 'pull' === $kind ? __( 'Write which consent agenda item you would like to discuss.', 'bdaci-portal-access' ) : __( 'Write which item your conflict of interest is about.', 'bdaci-portal-access' ), 'err' );
			return;
		}
		$mine = 0;
		foreach ( array_merge( self::items( $m->id, 'pull' ), self::items( $m->id, 'conflict' ) ) as $x ) {
			$mine += (int) $x->user_id === (int) $uid ? 1 : 0;
		}
		if ( $mine >= 10 ) {
			BDACI_PA_Portal::flash( __( 'You have already sent several notes for this meeting. Please email the Secretary instead.', 'bdaci-portal-access' ), 'err' );
			return;
		}
		$user = get_userdata( $uid );
		self::add(
			$m->id,
			$kind,
			array(
				'body'    => $body,
				'who'     => $user->display_name,
				'who_id'  => $uid,
				'user_id' => $uid,
			)
		);
		BDACI_PA_Log::add( 'pull' === $kind ? 'consent_pull' : 'conflict_declared', $user->user_email, $uid, $m->title . ' ' . $m->starts_at . ': ' . $body );
		$what = 'pull' === $kind ? __( 'asked to pull a consent agenda item for discussion', 'bdaci-portal-access' ) : __( 'declared a conflict of interest', 'bdaci-portal-access' );
		/* translators: 1: person, 2: what they did, 3: meeting, 4: date */
		$subject = sprintf( __( '[Portal] %1$s %2$s (%3$s, %4$s)', 'bdaci-portal-access' ), $user->display_name, $what, $m->title, BDACI_PA_Meetings::fmt_short( $m->starts_at ) );
		$link    = add_query_arg( array( 'manage' => 'records', 'record' => (int) $m->id ), BDACI_PA_Settings::portal_home_url() );
		wp_mail( BDACI_PA_Settings::support_email(), $subject, $user->display_name . ' <' . $user->user_email . ">\n\n" . $body . "\n\n" . __( 'Meeting record:', 'bdaci-portal-access' ) . ' ' . $link, array( 'Reply-To: ' . $user->display_name . ' <' . $user->user_email . '>' ) );
		BDACI_PA_Portal::flash( 'pull' === $kind ? __( 'Sent. The item will be pulled from the consent agenda for discussion, and the Secretary has been told.', 'bdaci-portal-access' ) : __( 'Sent. Your declaration is recorded for the meeting, and the Secretary has been told.', 'bdaci-portal-access' ) );
	}

	/**
	 * "Before the meeting" box on an upcoming meeting.
	 *
	 * @param object $m Meeting.
	 * @return string
	 */
	public static function before_box( $m ) {
		$uid = get_current_user_id();
		if ( ! self::can_send( $m, $uid ) ) {
			return '';
		}
		$mine = '';
		foreach ( array( 'pull', 'conflict' ) as $k ) {
			foreach ( self::items( $m->id, $k ) as $it ) {
				if ( (int) $it->user_id !== (int) $uid ) {
					continue;
				}
				$mine .= '<li><span class="pill ' . ( 'pull' === $k ? 'pill-board' : 'pill-warn' ) . '">' . ( 'pull' === $k ? esc_html__( 'Pull for discussion', 'bdaci-portal-access' ) : esc_html__( 'Conflict of interest', 'bdaci-portal-access' ) ) . '</span><div class="grow"><b>' . self::e( $it->body ) . '</b><span class="muted small">' . self::e( sprintf( /* translators: %s: date */ __( 'Sent %s', 'bdaci-portal-access' ), BDACI_PA_Signoffs::fmt( $it->created_at ) ) ) . '</span></div>' . BDACI_PA_Portal::form( 'meeting_note_del', array( 'meeting' => $m->id, 'item' => $it->id ), '<button class="btn btn-sm" type="submit">' . esc_html__( 'Take back', 'bdaci-portal-access' ) . '</button>' ) . '</li>';
			}
		}
		$form = static function ( $kind, $label, $ph, $btn ) use ( $m ) {
			$id = 'mn-' . $kind . '-' . (int) $m->id;
			return BDACI_PA_Portal::form( 'meeting_note', array( 'meeting' => $m->id, 'kind' => $kind ), '<div class="field"><label for="' . esc_attr( $id ) . '">' . self::e( $label ) . '</label><textarea id="' . esc_attr( $id ) . '" name="body" rows="2" maxlength="2000" placeholder="' . esc_attr( $ph ) . '"></textarea></div><button class="btn btn-sm" type="submit">' . self::e( $btn ) . '</button>', 'style="display:grid;gap:8px"' );
		};
		return '<details class="before-box" style="margin-top:14px;border:1px solid var(--line);border-radius:12px;padding:10px 14px"><summary>' . esc_html__( 'Before the meeting: pull a consent item or declare a conflict', 'bdaci-portal-access' ) . '</summary><div style="display:grid;gap:14px;margin-top:10px">' .
			( $mine ? '<ul class="list">' . $mine . '</ul>' : '' ) .
			'<p class="small muted" style="margin:0">' . esc_html__( 'Consent agenda items are approved together without discussion. If you would like to speak to or ask about one, say which here and it will be pulled for discussion. Only the Secretary and Portal Admins see what you send.', 'bdaci-portal-access' ) . '</p>' .
			'<div class="two" style="gap:14px">' . $form( 'pull', __( 'Consent item to pull for discussion', 'bdaci-portal-access' ), __( 'e.g. 9.4 Executive Director report', 'bdaci-portal-access' ), __( 'Ask to pull it', 'bdaci-portal-access' ) ) . $form( 'conflict', __( 'Declare a conflict of interest', 'bdaci-portal-access' ), __( 'Which item, and why (briefly)', 'bdaci-portal-access' ), __( 'Send declaration', 'bdaci-portal-access' ) ) . '</div></div></details>';
	}

	/* ---------------------------------------------------------------------
	 * What members see on a meeting
	 * ------------------------------------------------------------------ */

	/**
	 * Whether anything has been recorded for a meeting.
	 *
	 * @param object $m Meeting.
	 * @return bool
	 */
	public static function has_record( $m ) {
		return self::attendance( $m )['saved'] || self::items( $m->id, 'motion' ) || self::items( $m->id, 'action' );
	}

	/**
	 * Meeting record for members: attendance, decisions, action items, business arising.
	 *
	 * @param object $m Meeting.
	 * @return string
	 */
	public static function view( $m ) {
		$h = '';
		$a = self::attendance( $m );
		if ( $a['saved'] ) {
			$rows = array(
				__( 'Present', 'bdaci-portal-access' ) => implode( ', ', self::names( $a['present'] ) ),
				__( 'Regrets', 'bdaci-portal-access' ) => implode( ', ', self::names( $a['regrets'] ) ),
				__( 'Staff', 'bdaci-portal-access' )   => $a['staff'],
				__( 'Guests', 'bdaci-portal-access' )  => $a['guests'],
			);
			$dl   = '';
			foreach ( $rows as $k => $v ) {
				if ( '' !== $v ) {
					$dl .= '<div><dt>' . self::e( $k ) . '</dt><dd>' . self::e( $v ) . '</dd></div>';
				}
			}
			$h .= '<h3>' . esc_html__( 'Attendance', 'bdaci-portal-access' ) . ' <span class="muted small tabnum">' . self::e( sprintf( /* translators: 1: present, 2: total */ __( '%1$d of %2$d present', 'bdaci-portal-access' ), count( $a['present'] ), count( $a['present'] ) + count( $a['regrets'] ) ) ) . '</span></h3><dl class="att-dl">' . $dl . '</dl>';
		}
		$mot = self::items( $m->id, 'motion' );
		if ( $mot ) {
			$h .= '<h3>' . esc_html__( 'Motions & decisions', 'bdaci-portal-access' ) . '</h3><ul class="list rec-list">';
			foreach ( $mot as $it ) {
				$h .= '<li><span class="pill ' . esc_attr( self::pill_class( $it->status ) ) . '">' . self::e( self::results()[ $it->status ] ?? $it->status ) . '</span><div class="grow"><b>' . self::e( $it->body ) . '</b><span class="muted small">' . self::e( self::moved_text( $it ) ) . '</span></div></li>';
			}
			$h .= '</ul>';
		}
		$arise = self::arising( $m );
		if ( $arise ) {
			$h .= '<h3>' . esc_html__( 'Business arising (carried forward)', 'bdaci-portal-access' ) . '</h3>' . self::action_list( $arise, $m );
		}
		$new = self::items( $m->id, 'action' );
		if ( $new ) {
			$h .= '<h3>' . esc_html__( 'New action items', 'bdaci-portal-access' ) . '</h3>' . self::action_list( array_map( static function ( $it ) use ( $m ) { return array( $it, $m ); }, $new ), null );
		}
		return $h ? '<div class="meeting-record" style="margin-top:18px">' . $h . '</div>' : '';
	}

	/**
	 * "Moved by Lisa · Seconded by David".
	 *
	 * @param object $it Motion.
	 * @return string
	 */
	private static function moved_text( $it ) {
		$bits = array();
		if ( '' !== $it->who ) {
			/* translators: %s: name */
			$bits[] = sprintf( __( 'Moved by %s', 'bdaci-portal-access' ), $it->who );
		}
		if ( '' !== $it->who2 ) {
			/* translators: %s: name */
			$bits[] = sprintf( __( 'Seconded by %s', 'bdaci-portal-access' ), $it->who2 );
		}
		if ( $it->ref_id && ( $p = BDACI_PA_Meetings::get( (int) $it->ref_id ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
			/* translators: %s: date */
			$bits[] = sprintf( __( 'Approves the minutes of %s', 'bdaci-portal-access' ), BDACI_PA_Meetings::fmt_short( $p->starts_at ) );
		}
		return implode( ' · ', $bits );
	}

	/**
	 * Action items list (read only).
	 *
	 * @param array       $pairs [item, meeting raised at].
	 * @param object|null $at    The meeting being shown (to name updates made there), or null.
	 * @return string
	 */
	public static function action_list( array $pairs, $at ) {
		$h = '<ul class="list rec-list">';
		foreach ( $pairs as $pair ) {
			list( $it, $raised ) = $pair;
			$h .= '<li><span class="pill ' . esc_attr( self::pill_class( $it->status ) ) . '">' . self::e( self::statuses()[ $it->status ] ?? $it->status ) . '</span><div class="grow"><b>' . self::e( $it->body ) . '</b><span class="muted small">' . self::e( self::action_meta( $it, $raised, $at ) ) . '</span>' . self::updates_html( $it ) . '</div></li>';
		}
		return $h . '</ul>';
	}

	/**
	 * "Kimberley · Sept/Oct · raised Mar 23, 2026".
	 *
	 * @param object      $it     Item.
	 * @param object|null $raised Meeting raised at.
	 * @param object|null $at     Meeting being shown.
	 * @return string
	 */
	private static function action_meta( $it, $raised, $at ) {
		$bits = array();
		if ( '' !== $it->who ) {
			$bits[] = $it->who;
		}
		if ( '' !== $it->due ) {
			/* translators: %s: when */
			$bits[] = sprintf( __( 'When: %s', 'bdaci-portal-access' ), $it->due );
		}
		if ( $raised && ( ! $at || (int) $raised->id !== (int) $at->id ) ) {
			/* translators: %s: date */
			$bits[] = sprintf( __( 'raised %s', 'bdaci-portal-access' ), BDACI_PA_Meetings::fmt_short( $raised->starts_at ) );
		}
		return implode( ' · ', $bits );
	}

	/**
	 * Update history of an action item.
	 *
	 * @param object $it Item.
	 * @return string
	 */
	private static function updates_html( $it ) {
		$u = self::updates( $it );
		if ( ! $u ) {
			return '';
		}
		$h = '<ul class="upd">';
		foreach ( $u as $x ) {
			$h .= '<li><span class="tabnum muted">' . self::e( date_i18n( 'M j, Y', strtotime( (string) ( $x[1] ?? '' ) ) ) ) . '</span> ' . self::e( $x[2] ?? '' ) . '</li>';
		}
		return $h . '</ul>';
	}

	/**
	 * Action items panel for the Meetings page (open items in groups the person can see).
	 *
	 * @param int $uid User.
	 * @return string
	 */
	public static function actions_panel( $uid ) {
		$groups = BDACI_PA_Meetings::groups();
		$out    = '';
		foreach ( array( 'board', 'edu', 'fin' ) as $g ) {
			if ( ! BDACI_PA_Access::user_meets( $groups[ $g ][2], $uid ) ) {
				continue;
			}
			$open = self::actions_of( $g, true );
			if ( $open ) {
				$out .= '<h3 style="margin-top:6px"><span class="pill ' . esc_attr( $groups[ $g ][1] ) . '">' . self::e( $groups[ $g ][0] ) . '</span></h3>' . self::action_list( $open, null );
			}
		}
		return '<section class="panel" id="actions"><div class="panel-h"><h2>' . esc_html__( 'Open action items', 'bdaci-portal-access' ) . '</h2><span class="muted small">' . esc_html__( 'Carried forward from meeting to meeting until they are done', 'bdaci-portal-access' ) . '</span></div>' . ( $out ? $out : '<p class="muted">' . esc_html__( 'No open action items.', 'bdaci-portal-access' ) . '</p>' ) . '</section>';
	}

	/* ---------------------------------------------------------------------
	 * Admin: the meeting record screen
	 * ------------------------------------------------------------------ */

	/**
	 * Form start for the record screen.
	 *
	 * @param object $m  Meeting.
	 * @param string $op Operation.
	 * @param string $attrs Attributes.
	 * @return string
	 */
	private static function form_open( $m, $op, $attrs = '' ) {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" ' . $attrs . '><input type="hidden" name="action" value="bdaci_pa_record"><input type="hidden" name="op" value="' . esc_attr( $op ) . '"><input type="hidden" name="id" value="' . (int) $m->id . '">' . wp_nonce_field( 'bdaci_pa_record_' . (int) $m->id, '_wpnonce', true, false ) . BDACI_PA_Admin_Portal::front_field();
	}

	/**
	 * Names to suggest in the "moved by", "who" fields.
	 *
	 * @param object $m Meeting.
	 * @return string datalist HTML.
	 */
	private static function people_list( $m ) {
		$o = '';
		foreach ( self::roll( $m ) as $row ) {
			$o .= '<option value="' . esc_attr( $row[0]->display_name ) . '">';
		}
		return '<datalist id="rec-people-' . (int) $m->id . '">' . $o . '</datalist>';
	}

	/**
	 * The record screen (Portal admin › Meeting Records › one meeting). Lists stay on the page;
	 * adding or changing something opens a pop-up window.
	 *
	 * @param object $m Meeting.
	 * @return string
	 */
	public static function page( $m ) {
		$dl     = 'rec-people-' . (int) $m->id;
		$P      = 'BDACI_PA_Admin_Portal';
		$back   = '<a href="' . esc_url( BDACI_PA_Admin_Portal::url( 'bdaci-portal-records' ) ) . '">' . esc_html__( '← All meeting records', 'bdaci-portal-access' ) . '</a>';
		$g      = BDACI_PA_Meetings::groups()[ $m->grp ] ?? BDACI_PA_Meetings::groups()['other'];
		$modals = '';
		$h      = '<section class="panel mt-toolbar"><div class="panel-h"><div><span class="pill ' . esc_attr( $g[1] ) . '">' . self::e( $g[0] ) . '</span><h2 style="margin-top:6px">' . self::e( sprintf( /* translators: %s: meeting */ __( 'Meeting record: %s', 'bdaci-portal-access' ), $m->title ) ) . '</h2><p class="muted tabnum" style="margin:2px 0 0">' . self::e( BDACI_PA_Meetings::fmt_date( $m->starts_at ) . ' · ' . BDACI_PA_Meetings::fmt_time( $m ) ) . '</p></div>' . $back . '</div>';
		$h     .= '<div class="row-btns rec-tools">' . $P::modal_btn( 'rec-m-att', __( 'Record attendance', 'bdaci-portal-access' ), 'btn-primary' ) . $P::modal_btn( 'rec-m-motion', __( '+ Add motion', 'bdaci-portal-access' ), 'btn-primary' ) . $P::modal_btn( 'rec-m-action', __( '+ Add action item', 'bdaci-portal-access' ), 'btn-primary' ) . '<a class="btn" href="' . esc_url( BDACI_PA_Admin_Portal::url( 'bdaci-portal-meetings&edit=' . (int) $m->id ) ) . '">' . esc_html__( 'Edit meeting, agenda & minutes', 'bdaci-portal-access' ) . '</a></div>';
		$h     .= '<p class="small muted" style="margin:10px 0 0">' . esc_html__( 'What you record here shows on the meeting in Calendar and Meetings for everyone in the group, under the agenda and minutes buttons. Action items also show on Meetings › Open action items and on the owner\'s Home to-do list until they are marked Done.', 'bdaci-portal-access' ) . '</p>' . self::people_list( $m ) . '</section>';

		$agenda_at = strlen( $h ); // The Agenda & minutes panel goes here, once the motion fields are ready.

		// Before the meeting: pulls and conflicts.
		$notes = '';
		foreach ( array( 'pull', 'conflict' ) as $k ) {
			foreach ( self::items( $m->id, $k ) as $it ) {
				$notes .= '<li><span class="pill ' . ( 'pull' === $k ? 'pill-board' : 'pill-warn' ) . '">' . ( 'pull' === $k ? esc_html__( 'Pull for discussion', 'bdaci-portal-access' ) : esc_html__( 'Conflict of interest', 'bdaci-portal-access' ) ) . '</span><div class="grow"><b>' . self::e( $it->who ) . ': ' . self::e( $it->body ) . '</b><span class="muted small">' . self::e( BDACI_PA_Signoffs::fmt( $it->created_at ) ) . '</span></div>' . self::form_open( $m, 'item_del', 'class="inline-form"' ) . '<input type="hidden" name="item" value="' . (int) $it->id . '"><button class="btn btn-sm">' . esc_html__( 'Remove', 'bdaci-portal-access' ) . '</button></form></li>';
			}
		}
		$h .= '<section class="panel" id="rec-before"><h2>' . esc_html__( 'Sent in before the meeting', 'bdaci-portal-access' ) . '</h2><p class="small muted">' . esc_html__( 'Members can ask to pull a consent agenda item for discussion, or declare a conflict of interest, from the meeting in the portal until it starts. You also get an email for each one.', 'bdaci-portal-access' ) . '</p>' . ( $notes ? '<ul class="list">' . $notes . '</ul>' : '<p class="muted">' . esc_html__( 'Nothing sent in.', 'bdaci-portal-access' ) . '</p>' ) . '</section>';

		// Attendance: summary on the page, the roll call in a pop-up.
		$a       = self::attendance( $m );
		$rows    = '';
		$present = array();
		$regrets = array();
		foreach ( self::roll( $m ) as $uid => $row ) {
			$cur = in_array( $uid, $a['present'], true ) ? 'present' : ( in_array( $uid, $a['regrets'], true ) ? 'regrets' : ( $a['saved'] ? 'absent' : ( 'attending' === $row[1] ? 'present' : ( 'regrets' === $row[1] ? 'regrets' : 'absent' ) ) ) );
			if ( $a['saved'] && 'present' === $cur ) {
				$present[] = $row[0]->display_name;
			} elseif ( $a['saved'] && 'regrets' === $cur ) {
				$regrets[] = $row[0]->display_name;
			}
			$rows .= '<tr><td><b>' . self::e( $row[0]->display_name ) . '</b><br><span class="muted small">' . self::e( $row[1] ? sprintf( /* translators: %s: RSVP */ __( 'RSVP: %s', 'bdaci-portal-access' ), BDACI_PA_Invites::label( $row[1] ) ) : __( 'No RSVP', 'bdaci-portal-access' ) ) . '</span></td>';
			foreach ( array( 'present' => __( 'Present', 'bdaci-portal-access' ), 'regrets' => __( 'Regrets', 'bdaci-portal-access' ), 'absent' => __( 'Not recorded', 'bdaci-portal-access' ) ) as $v => $l ) {
				$rows .= '<td><label class="check" style="font-weight:400"><input type="radio" name="att[' . (int) $uid . ']" value="' . esc_attr( $v ) . '"' . checked( $cur, $v, false ) . '> ' . self::e( $l ) . '</label></td>';
			}
			$rows .= '</tr>';
		}
		$modals .= $P::modal(
			'rec-m-att',
			__( 'Record attendance', 'bdaci-portal-access' ),
			self::form_open( $m, 'attendance', 'style="display:grid;gap:12px"' ) .
			( $a['saved'] ? '' : '<p class="small muted" style="margin:0">' . esc_html__( 'Filled in from the RSVPs: Accept = Present, Decline = Regrets. Check it and save.', 'bdaci-portal-access' ) . '</p>' ) .
			( $rows ? '<div class="tablewrap"><table><thead><tr><th>' . esc_html__( 'Person', 'bdaci-portal-access' ) . '</th><th></th><th></th><th></th></tr></thead><tbody>' . $rows . '</tbody></table></div>' : '<p class="muted">' . esc_html__( 'Nobody is invited to this meeting yet.', 'bdaci-portal-access' ) . '</p>' ) .
			'<div class="two" style="gap:12px"><div class="field"><label for="rec-staff">' . esc_html__( 'Staff', 'bdaci-portal-access' ) . '</label><input id="rec-staff" name="staff" value="' . esc_attr( $a['staff'] ) . '" placeholder="' . esc_attr__( 'e.g. Executive Director', 'bdaci-portal-access' ) . '"></div><div class="field"><label for="rec-guests">' . esc_html__( 'Guests', 'bdaci-portal-access' ) . '</label><input id="rec-guests" name="guests" value="' . esc_attr( $a['guests'] ) . '" placeholder="' . esc_attr__( 'Name, and the time they joined if only for part', 'bdaci-portal-access' ) . '"></div></div>' .
			'<div class="row-btns bp-modal-f"><button class="btn btn-primary">' . esc_html__( 'Save attendance', 'bdaci-portal-access' ) . '</button><button type="button" class="btn" data-close>' . esc_html__( 'Cancel', 'bdaci-portal-access' ) . '</button></div></form>'
		);
		$sum = '';
		if ( $a['saved'] ) {
			$sum .= '<dl class="rec-att">';
			$sum .= '<dt>' . esc_html__( 'Present', 'bdaci-portal-access' ) . '</dt><dd>' . self::e( $present ? implode( ', ', $present ) : '—' ) . '</dd>';
			$sum .= '<dt>' . esc_html__( 'Regrets', 'bdaci-portal-access' ) . '</dt><dd>' . self::e( $regrets ? implode( ', ', $regrets ) : '—' ) . '</dd>';
			$sum .= '' !== $a['staff'] ? '<dt>' . esc_html__( 'Staff', 'bdaci-portal-access' ) . '</dt><dd>' . self::e( $a['staff'] ) . '</dd>' : '';
			$sum .= '' !== $a['guests'] ? '<dt>' . esc_html__( 'Guests', 'bdaci-portal-access' ) . '</dt><dd>' . self::e( $a['guests'] ) . '</dd>' : '';
			$sum .= '</dl>';
		} else {
			$sum = '<p class="muted">' . esc_html__( 'Not recorded yet. It starts from the RSVPs when you open it.', 'bdaci-portal-access' ) . '</p>';
		}
		$h .= '<section class="panel" id="rec-att"><div class="panel-h"><h2>' . esc_html__( 'Attendance', 'bdaci-portal-access' ) . '</h2>' . $P::modal_btn( 'rec-m-att', $a['saved'] ? __( 'Edit attendance', 'bdaci-portal-access' ) : __( 'Record attendance', 'bdaci-portal-access' ), 'btn-sm' ) . '</div>' . $sum . '</section>';

		// Minutes status.
		if ( $m->minutes_id && get_post( $m->minutes_id ) ) {
			$draft = self::is_draft( $m->minutes_id );
			$h    .= self::form_open( $m, 'minutes', 'class="panel" id="rec-minutes" style="display:grid;gap:10px"' ) . '<h2>' . esc_html__( 'Minutes of this meeting', 'bdaci-portal-access' ) . '</h2><p><b>' . self::e( get_the_title( $m->minutes_id ) ) . '</b> ' . self::pill( $m->minutes_id ) . ( $draft ? '' : ' <span class="muted small">' . self::e( self::approved_text( $m->minutes_id ) ) . '</span>' ) . '</p>' .
				'<p class="small muted">' . esc_html__( 'Draft minutes show on this meeting with a Draft label, and stay out of the approved minutes archive. They are approved by a motion at the next meeting: record that motion there and tick which minutes it approves, or mark them here.', 'bdaci-portal-access' ) . '</p>' .
				'<input type="hidden" name="draft" value="' . ( $draft ? '0' : '1' ) . '"><div class="row-btns"><button class="btn">' . ( $draft ? esc_html__( 'Mark as approved', 'bdaci-portal-access' ) : esc_html__( 'Mark as draft again', 'bdaci-portal-access' ) ) . '</button></div></form>';
		} else {
			$h .= '<section class="panel" id="rec-minutes"><div class="panel-h"><h2>' . esc_html__( 'Minutes of this meeting', 'bdaci-portal-access' ) . '</h2><a class="btn btn-sm" href="' . esc_url( BDACI_PA_Admin_Portal::url( 'bdaci-portal-meetings&edit=' . (int) $m->id ) ) . '">' . esc_html__( 'Attach or upload minutes', 'bdaci-portal-access' ) . '</a></div><p class="muted">' . esc_html__( 'No minutes attached yet.', 'bdaci-portal-access' ) . '</p></section>';
		}

		// Motions.
		$list = '';
		foreach ( self::items( $m->id, 'motion' ) as $it ) {
			$list .= '<li><span class="pill ' . esc_attr( self::pill_class( $it->status ) ) . '">' . self::e( self::results()[ $it->status ] ?? $it->status ) . '</span><div class="grow"><b>' . self::e( $it->body ) . '</b><span class="muted small">' . self::e( self::moved_text( $it ) ) . '</span></div>' . self::form_open( $m, 'item_del', 'class="inline-form" onsubmit="return confirm(\'' . esc_js( __( 'Remove this motion? If it approved minutes, they go back to draft.', 'bdaci-portal-access' ) ) . '\')"' ) . '<input type="hidden" name="item" value="' . (int) $it->id . '"><button class="btn btn-sm">' . esc_html__( 'Remove', 'bdaci-portal-access' ) . '</button></form></li>';
		}
		$res = '';
		foreach ( self::results() as $k => $l ) {
			$res .= '<option value="' . esc_attr( $k ) . '">' . self::e( $l ) . '</option>';
		}
		$prev = '<option value="0">' . esc_html__( '— No, another motion —', 'bdaci-portal-access' ) . '</option>';
		foreach ( self::earlier( $m ) as $x ) {
			$prev .= '<option value="' . (int) $x->id . '">' . self::e( BDACI_PA_Meetings::fmt_short( $x->starts_at ) . ' · ' . $x->title . ( $x->minutes_id ? ( self::is_draft( $x->minutes_id ) ? ' · ' . __( 'draft minutes', 'bdaci-portal-access' ) : ' · ' . __( 'minutes approved', 'bdaci-portal-access' ) ) : ' · ' . __( 'no minutes attached', 'bdaci-portal-access' ) ) ) . '</option>';
		}
		$h      .= '<section class="panel" id="rec-motions"><div class="panel-h"><h2>' . esc_html__( 'Motions & decisions', 'bdaci-portal-access' ) . '</h2>' . $P::modal_btn( 'rec-m-motion', __( '+ Add motion', 'bdaci-portal-access' ), 'btn-sm' ) . '</div>' . ( $list ? '<ul class="list">' . $list . '</ul>' : '<p class="muted">' . esc_html__( 'No motions recorded yet.', 'bdaci-portal-access' ) . '</p>' ) . '</section>';
		$motion_fields = '<div class="field"><label for="rec-mot">' . esc_html__( 'Motion', 'bdaci-portal-access' ) . '</label><input id="rec-mot" name="body" required maxlength="1000" placeholder="' . esc_attr__( 'e.g. Motion to approve the agenda, including the consent agenda', 'bdaci-portal-access' ) . '"></div>' .
			'<div class="grid3" style="align-items:start"><div class="field"><label for="rec-mv">' . esc_html__( 'Moved by', 'bdaci-portal-access' ) . '</label><input id="rec-mv" name="who" list="' . esc_attr( $dl ) . '"></div><div class="field"><label for="rec-sc">' . esc_html__( 'Seconded by', 'bdaci-portal-access' ) . '</label><input id="rec-sc" name="who2" list="' . esc_attr( $dl ) . '"><span class="small muted">' . esc_html__( 'Leave empty if none is needed (e.g. to adjourn).', 'bdaci-portal-access' ) . '</span></div><div class="field"><label for="rec-res">' . esc_html__( 'Result', 'bdaci-portal-access' ) . '</label><select id="rec-res" name="status">' . $res . '</select></div></div>' .
			'<div class="field"><label for="rec-ref">' . esc_html__( 'Does this motion approve earlier minutes?', 'bdaci-portal-access' ) . '</label><select id="rec-ref" name="ref_id">' . $prev . '</select><span class="small muted">' . esc_html__( 'If it is carried, those minutes lose their Draft label and move into the approved minutes archive.', 'bdaci-portal-access' ) . '</span></div>';
		$modals .= $P::modal(
			'rec-m-motion',
			__( 'Add a motion', 'bdaci-portal-access' ),
			self::form_open( $m, 'motion_add', 'style="display:grid;gap:12px"' ) . $motion_fields .
			( BDACI_PA_Agenda::get( $m )['items'] ? '<div class="field"><label for="rec-agk">' . esc_html__( 'Agenda item', 'bdaci-portal-access' ) . '</label><select id="rec-agk" name="agenda_key">' . BDACI_PA_Agenda::item_options( $m ) . '</select><span class="small muted">' . esc_html__( 'The motion is written into the minutes under this item.', 'bdaci-portal-access' ) . '</span></div>' : '' ) .
			'<div class="row-btns bp-modal-f"><button class="btn btn-primary">' . esc_html__( 'Add motion', 'bdaci-portal-access' ) . '</button><button type="button" class="btn" data-close>' . esc_html__( 'Cancel', 'bdaci-portal-access' ) . '</button></div></form>'
		);

		// Business arising + new action items: each item has an Update button that opens a pop-up.
		$st   = self::statuses();
		$edit = function ( $pair ) use ( $m, $st, $P, &$modals ) {
			list( $it, $raised ) = $pair;
			$opt = '';
			foreach ( $st as $k => $l ) {
				$opt .= '<option value="' . esc_attr( $k ) . '"' . selected( $it->status, $k, false ) . '>' . self::e( $l ) . '</option>';
			}
			$mid     = 'rec-m-upd-' . (int) $it->id;
			$modals .= $P::modal(
				$mid,
				__( 'Update action item', 'bdaci-portal-access' ),
				'<p style="margin:0 0 10px"><b>' . self::e( $it->body ) . '</b><br><span class="muted small">' . self::e( self::action_meta( $it, $raised, $m ) ) . '</span></p>' . self::updates_html( $it ) .
				self::form_open( $m, 'action_update', 'style="display:grid;gap:12px;margin-top:10px"' ) . '<input type="hidden" name="item" value="' . (int) $it->id . '"><div class="field"><label for="rec-u-' . (int) $it->id . '">' . esc_html__( 'Update at this meeting', 'bdaci-portal-access' ) . '</label><input id="rec-u-' . (int) $it->id . '" name="update" maxlength="1000" placeholder="' . esc_attr__( 'e.g. Date set for Sunday Nov 15th', 'bdaci-portal-access' ) . '"></div><div class="field"><label for="rec-s-' . (int) $it->id . '">' . esc_html__( 'Status', 'bdaci-portal-access' ) . '</label><select id="rec-s-' . (int) $it->id . '" name="status">' . $opt . '</select><span class="small muted">' . esc_html__( 'Done takes the item off later agendas and the owner\'s to-do list.', 'bdaci-portal-access' ) . '</span></div><div class="row-btns bp-modal-f"><button class="btn btn-primary">' . esc_html__( 'Save', 'bdaci-portal-access' ) . '</button><button type="button" class="btn" data-close>' . esc_html__( 'Cancel', 'bdaci-portal-access' ) . '</button></div></form>'
			);
			return '<li style="align-items:flex-start"><span class="pill ' . esc_attr( self::pill_class( $it->status ) ) . '">' . self::e( $st[ $it->status ] ?? $it->status ) . '</span><div class="grow"><b>' . self::e( $it->body ) . '</b><span class="muted small">' . self::e( self::action_meta( $it, $raised, $m ) ) . '</span>' . self::updates_html( $it ) . '</div><div class="row-btns" style="flex-wrap:nowrap">' . $P::modal_btn( $mid, __( 'Update', 'bdaci-portal-access' ), 'btn-sm' ) .
				( (int) $it->meeting_id === (int) $m->id ? self::form_open( $m, 'item_del', 'class="inline-form" onsubmit="return confirm(\'' . esc_js( __( 'Remove this action item?', 'bdaci-portal-access' ) ) . '\')"' ) . '<input type="hidden" name="item" value="' . (int) $it->id . '"><button class="btn btn-sm">' . esc_html__( 'Remove', 'bdaci-portal-access' ) . '</button></form>' : '' ) . '</div></li>';
		};
		$arise = self::arising( $m );
		$h    .= '<section class="panel" id="rec-arising"><h2>' . esc_html__( 'Business arising from previous meetings', 'bdaci-portal-access' ) . '</h2><p class="small muted">' . esc_html__( 'Action items from earlier meetings that are not done yet. Use Update to add what was said and set the status; Done takes the item off later agendas.', 'bdaci-portal-access' ) . '</p>' . ( $arise ? '<ul class="list">' . implode( '', array_map( $edit, $arise ) ) . '</ul>' : '<p class="muted">' . esc_html__( 'Nothing carried forward.', 'bdaci-portal-access' ) . '</p>' ) . '</section>';
		$new     = array_map( static function ( $it ) use ( $m ) { return array( $it, $m ); }, self::items( $m->id, 'action' ) );
		$h      .= '<section class="panel" id="rec-actions"><div class="panel-h"><h2>' . esc_html__( 'New action items and workplan tasks', 'bdaci-portal-access' ) . '</h2>' . $P::modal_btn( 'rec-m-action', __( '+ Add action item', 'bdaci-portal-access' ), 'btn-sm' ) . '</div>' . ( $new ? '<ul class="list">' . implode( '', array_map( $edit, $new ) ) . '</ul>' : '<p class="muted">' . esc_html__( 'No action items from this meeting yet.', 'bdaci-portal-access' ) . '</p>' ) . '</section>';
		$modals .= $P::modal(
			'rec-m-action',
			__( 'Add an action item', 'bdaci-portal-access' ),
			self::form_open( $m, 'action_add', 'style="display:grid;gap:12px"' ) .
			'<div class="field"><label for="rec-act">' . esc_html__( 'Task', 'bdaci-portal-access' ) . '</label><input id="rec-act" name="body" required maxlength="1000" placeholder="' . esc_attr__( 'e.g. Follow up with the facilitator about timing and format', 'bdaci-portal-access' ) . '"></div>' .
			'<div class="two" style="gap:12px;align-items:start"><div class="field"><label for="rec-who">' . esc_html__( 'Who', 'bdaci-portal-access' ) . '</label><input id="rec-who" name="who" list="' . esc_attr( $dl ) . '"><span class="small muted">' . esc_html__( 'Pick a portal member to put it on their Home to-do list, or type any name.', 'bdaci-portal-access' ) . '</span></div><div class="field"><label for="rec-due">' . esc_html__( 'When', 'bdaci-portal-access' ) . '</label><input id="rec-due" name="due" maxlength="100" placeholder="' . esc_attr__( 'e.g. Sept/Oct, Nov 18, TBD', 'bdaci-portal-access' ) . '"></div></div>' .
			'<div class="row-btns bp-modal-f"><button class="btn btn-primary">' . esc_html__( 'Add action item', 'bdaci-portal-access' ) . '</button><button type="button" class="btn" data-close>' . esc_html__( 'Cancel', 'bdaci-portal-access' ) . '</button></div></form>'
		);
		$h = substr( $h, 0, $agenda_at ) . BDACI_PA_Agenda::panel( $m, $modals, $motion_fields ) . substr( $h, $agenda_at );
		return $h . $modals;
	}

	/**
	 * Admin form posts on the record screen.
	 */
	public static function handle_admin() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked with check_admin_referer() below.
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		if ( ! current_user_can( 'bdaci_manage_portal' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'bdaci-portal-access' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'bdaci_pa_record_' . $id );
		$m  = BDACI_PA_Meetings::get( $id );
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$p  = static function ( $k ) {
			return isset( $_POST[ $k ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) ) : '';
		};
		$u  = admin_url( 'admin.php?page=bdaci-portal-records&record=' . $id );
		if ( ! $m ) {
			self::back( admin_url( 'admin.php?page=bdaci-portal-records' ), __( 'Meeting not found.', 'bdaci-portal-access' ), 'error' );
		}
		if ( 0 === strpos( $op, 'ag_' ) ) {
			$r = BDACI_PA_Agenda::handle( $op, $m );
			self::back( $u . $r[2], $r[0], $r[1] );
		}
		$it = isset( $_POST['item'] ) ? self::get( absint( $_POST['item'] ) ) : null;
		switch ( $op ) {
			case 'attendance':
				$att = isset( $_POST['att'] ) && is_array( $_POST['att'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['att'] ) ) : array();
				self::save_attendance( $m, $att, $p( 'staff' ), $p( 'guests' ) );
				self::back( $u . '#rec-att', __( 'Attendance saved.', 'bdaci-portal-access' ) );
				break;
			case 'minutes':
				if ( $m->minutes_id ) {
					self::set_draft( (int) $m->minutes_id, '1' === $p( 'draft' ) );
				}
				self::back( $u . '#rec-minutes', '1' === $p( 'draft' ) ? __( 'Minutes marked as draft. They are out of the approved archive.', 'bdaci-portal-access' ) : __( 'Minutes marked as approved. They are now in the approved minutes archive.', 'bdaci-portal-access' ) );
				break;
			case 'motion_add':
				$body = $p( 'body' );
				$res  = $p( 'status' );
				if ( '' === $body || ! isset( self::results()[ $res ] ) ) {
					self::back( $u . '#rec-motions', __( 'Write the motion and pick its result.', 'bdaci-portal-access' ), 'error' );
				}
				$ref = absint( $p( 'ref_id' ) );
				$ok  = false;
				foreach ( self::earlier( $m ) as $x ) {
					$ok = $ok || (int) $x->id === $ref;
				}
				$agk = sanitize_key( $p( 'agenda_key' ) );
				$agk = in_array( $agk, array_column( BDACI_PA_Agenda::get( $m )['items'], 'k' ), true ) ? $agk : '';
				$new = self::add( $m->id, 'motion', array( 'body' => $body, 'who' => $p( 'who' ), 'who2' => $p( 'who2' ), 'status' => $res, 'ref_id' => $ok ? $ref : 0, 'agenda_key' => $agk ) );
				$row = self::get( $new );
				self::apply_motion( $row );
				BDACI_PA_Log::add( 'record_motion', '', get_current_user_id(), $m->title . ' ' . $m->starts_at . ': ' . $body . ' (' . $res . ')' );
				$msg = __( 'Motion added.', 'bdaci-portal-access' );
				if ( $row->ref_id && 'carried' === $res ) {
					$prev = BDACI_PA_Meetings::get( (int) $row->ref_id );
					$msg .= ' ' . ( $prev && $prev->minutes_id ? __( 'Those minutes are now approved.', 'bdaci-portal-access' ) : __( 'That meeting has no minutes attached yet: attach them and they will show as approved.', 'bdaci-portal-access' ) );
				}
				self::back( $u . ( '' !== $agk ? '#ag-' . $agk : '#rec-motions' ), $msg );
				break;
			case 'action_add':
				$body = $p( 'body' );
				if ( '' === $body ) {
					self::back( $u . '#rec-actions', __( 'Write the task.', 'bdaci-portal-access' ), 'error' );
				}
				self::add( $m->id, 'action', array( 'body' => $body, 'who' => $p( 'who' ), 'who_id' => self::match_person( $p( 'who' ) ), 'due' => $p( 'due' ), 'status' => 'open' ) );
				BDACI_PA_Log::add( 'record_action', '', get_current_user_id(), $m->title . ' ' . $m->starts_at . ': ' . $body );
				self::back( $u . '#rec-actions', __( 'Action item added. It is carried forward to the next meetings until it is marked Done.', 'bdaci-portal-access' ) );
				break;
			case 'action_update':
				if ( ! $it || 'action' !== $it->kind ) {
					self::back( $u, __( 'Action item not found.', 'bdaci-portal-access' ), 'error' );
				}
				$st  = $p( 'status' );
				$txt = mb_substr( $p( 'update' ), 0, 1000 );
				$row = array( 'updated_at' => BDACI_PA_Meetings::now() );
				if ( isset( self::statuses()[ $st ] ) ) {
					$row['status'] = $st;
					$row['ref_id'] = 'done' === $st ? (int) $m->id : 0; // Meeting where it was closed.
				}
				if ( '' !== $txt ) {
					$ups = self::updates( $it );
					$ups[] = array( (int) $m->id, substr( $m->starts_at, 0, 10 ), $txt );
					$row['updates'] = wp_json_encode( $ups );
				}
				global $wpdb;
				$wpdb->update( self::table(), $row, array( 'id' => (int) $it->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				BDACI_PA_Log::add( 'record_action_update', '', get_current_user_id(), $it->body . ': ' . ( $row['status'] ?? $it->status ) . ( '' !== $txt ? ' · ' . $txt : '' ) );
				self::back( $u . ( (int) $it->meeting_id === (int) $m->id ? '#rec-actions' : '#rec-arising' ), __( 'Action item updated.', 'bdaci-portal-access' ) );
				break;
			case 'item_del':
				if ( ! $it || (int) $it->meeting_id !== (int) $m->id ) {
					self::back( $u, __( 'That item is not part of this meeting.', 'bdaci-portal-access' ), 'error' );
				}
				self::delete( $it->id );
				if ( 'motion' === $it->kind && 'carried' === $it->status ) {
					$it->status = 'withdrawn';
					self::apply_motion( $it );
				}
				BDACI_PA_Log::add( 'record_item_removed', '', get_current_user_id(), $it->kind . ': ' . $it->body );
				self::back( $u, __( 'Removed.', 'bdaci-portal-access' ) );
				break;
		}
		self::back( $u, __( 'Nothing changed.', 'bdaci-portal-access' ), 'error' );
		// phpcs:enable
	}

	/**
	 * Redirect with a notice, back to the portal when the form came from there.
	 *
	 * @param string $url    Admin URL.
	 * @param string $notice Text.
	 * @param string $type   success|error.
	 */
	private static function back( $url, $notice, $type = 'success' ) {
		set_transient( 'bdaci_pa_notice_' . get_current_user_id(), array( $notice, $type ), 60 );
		wp_safe_redirect( BDACI_PA_Admin_Portal::from_front() ? BDACI_PA_Admin_Portal::to_front( $url ) : $url );
		exit;
	}
}
