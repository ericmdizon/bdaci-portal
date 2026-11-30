<?php
/**
 * Meeting invites by email, like Outlook (2.13).
 *
 * Each invited person gets a branded HTML email (with a plain-text version) and a calendar invite
 * (invite.ics, METHOD:REQUEST, one stable UID per meeting) so Outlook, Gmail and Apple Mail show their own
 * Accept / Tentative / Decline buttons. The email also has Accept, Maybe and Decline buttons: signed one-time
 * links that record the answer in the portal without signing in. Changing the date, time or place sends an
 * updated invite (same UID, higher SEQUENCE); cancelling sends METHOD:CANCEL.
 *
 * Answers are stored in the RSVP table, so a reply by email and a reply in the portal are the same thing.
 * Mail goes through wp_mail(), so any SMTP plugin works.
 *
 * @package BDACI_Portal_Access
 */

defined( 'ABSPATH' ) || exit;

/**
 * Invites.
 */
class BDACI_PA_Invites {

	/**
	 * Email button => RSVP response.
	 */
	const ANSWERS = array(
		'a' => 'attending',
		'm' => 'tentative',
		'd' => 'regrets',
	);

	/**
	 * The calendar part and plain-text version for the mail being sent now (set around one wp_mail call).
	 *
	 * @var array|null
	 */
	private static $sending = null;

	/**
	 * Mails sent in this request (for tests and the admin notice).
	 *
	 * @var int
	 */
	public static $sent = 0;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'route' ), 1 );
		add_action( 'phpmailer_init', array( __CLASS__, 'phpmailer' ), 99 );
	}

	/**
	 * Invites table.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'bdaci_pa_invites';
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
				user_id bigint(20) unsigned NOT NULL,
				email varchar(190) NOT NULL DEFAULT '',
				status varchar(16) NOT NULL DEFAULT 'sent',
				seq int(11) NOT NULL DEFAULT 0,
				secret varchar(64) NOT NULL DEFAULT '',
				used text NULL,
				sends int(11) NOT NULL DEFAULT 0,
				first_sent datetime NULL,
				last_sent datetime NULL,
				reminders int(11) NOT NULL DEFAULT 0,
				reminded_at datetime NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY meeting_user (meeting_id,user_id)
			) {$wpdb->get_charset_collate()};"
		);
	}

	/* ---------------------------------------------------------------------
	 * Who is invited
	 * ------------------------------------------------------------------ */

	/**
	 * Roles that can be invited as a group.
	 *
	 * @return array member role => label
	 */
	public static function role_choices() {
		return array(
			'board'     => __( 'Board', 'bdaci-portal-access' ),
			'committee' => __( 'Education Committee', 'bdaci-portal-access' ),
			'finance'   => __( 'Finance Committee', 'bdaci-portal-access' ),
		);
	}

	/**
	 * Roles invited by default for a calendar group.
	 *
	 * @param string $grp Group.
	 * @return array
	 */
	public static function default_roles( $grp ) {
		$d = array(
			'board' => array( 'board' ),
			'edu'   => array( 'committee' ),
			'fin'   => array( 'finance' ),
		);
		return $d[ $grp ] ?? array();
	}

	/**
	 * Roles chosen for a meeting ('' = never chosen, so the group's default; '-' = none).
	 *
	 * @param object $m Meeting.
	 * @return array
	 */
	public static function roles_of( $m ) {
		$raw = (string) ( $m->invite_roles ?? '' );
		if ( '' === $raw ) {
			return self::default_roles( $m->grp );
		}
		return array_values( array_intersect( array_keys( self::role_choices() ), explode( ',', $raw ) ) );
	}

	/**
	 * Individually invited user IDs.
	 *
	 * @param object $m Meeting.
	 * @return int[]
	 */
	public static function users_of( $m ) {
		return array_values( array_filter( array_map( 'absint', explode( ',', (string) ( $m->invite_users ?? '' ) ) ) ) );
	}

	/**
	 * Active members who can be invited: user ID => [WP_User, member roles].
	 *
	 * @return array
	 */
	public static function members() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$cache = array();
		foreach ( BDACI_PA_Members::all() as $r ) {
			if ( BDACI_PA_Members::ACTIVE !== $r->status ) {
				continue;
			}
			$u = $r->user_id ? get_userdata( (int) $r->user_id ) : get_user_by( 'email', $r->email );
			if ( $u && is_email( $u->user_email ) ) {
				$cache[ (int) $u->ID ] = array( $u, BDACI_PA_Members::clean_roles( $r->roles ) );
			}
		}
		uasort(
			$cache,
			static function ( $a, $b ) {
				return strcasecmp( $a[0]->display_name, $b[0]->display_name );
			}
		);
		return $cache;
	}

	/**
	 * Everyone invited to a meeting: user ID => WP_User.
	 *
	 * @param object $m Meeting.
	 * @return WP_User[]
	 */
	public static function recipients( $m ) {
		$roles = self::roles_of( $m );
		$ids   = self::users_of( $m );
		$out   = array();
		foreach ( self::members() as $uid => $row ) {
			if ( in_array( $uid, $ids, true ) || array_intersect( $roles, $row[1] ) ) {
				$out[ $uid ] = $row[0];
			}
		}
		return $out;
	}

	/**
	 * Whether a person is on a meeting's invite list.
	 *
	 * @param object $m       Meeting.
	 * @param int    $user_id User.
	 * @return bool
	 */
	public static function is_invited( $m, $user_id ) {
		if ( ! isset( $m->invite_roles ) ) {
			return false;
		}
		if ( in_array( (int) $user_id, self::users_of( $m ), true ) ) {
			return true;
		}
		$row = self::members()[ (int) $user_id ] ?? null;
		return $row && array_intersect( self::roles_of( $m ), $row[1] );
	}

	/* ---------------------------------------------------------------------
	 * Invite rows
	 * ------------------------------------------------------------------ */

	/**
	 * Invite rows of a meeting: user ID => row.
	 *
	 * @param int $meeting_id Meeting.
	 * @return array
	 */
	public static function rows( $meeting_id ) {
		global $wpdb;
		$out = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE meeting_id = %d', $meeting_id ) ) as $r ) {
			$out[ (int) $r->user_id ] = $r;
		}
		return $out;
	}

	/**
	 * One invite row.
	 *
	 * @param int $id Row.
	 * @return object|null
	 */
	public static function row( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) );
	}

	/**
	 * Whether any invite was ever sent for a meeting.
	 *
	 * @param int $meeting_id Meeting.
	 * @return bool
	 */
	public static function any_sent( $meeting_id ) {
		foreach ( self::rows( $meeting_id ) as $r ) {
			if ( 'sent' === $r->status ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Delete a meeting's invite rows.
	 *
	 * @param int $meeting_id Meeting.
	 */
	public static function delete_for( $meeting_id ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'meeting_id' => (int) $meeting_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * The calendar UID of a meeting, created once and then never changed.
	 *
	 * @param object $m Meeting.
	 * @return string
	 */
	public static function uid( $m ) {
		global $wpdb;
		if ( ! empty( $m->ical_uid ) ) {
			return $m->ical_uid;
		}
		$host       = wp_parse_url( home_url(), PHP_URL_HOST );
		$m->ical_uid = 'bdaci-meeting-' . (int) $m->id . '-' . strtolower( wp_generate_password( 12, false ) ) . '@' . ( $host ? $host : 'bdaci.local' );
		$wpdb->update( BDACI_PA_Meetings::table(), array( 'ical_uid' => $m->ical_uid ), array( 'id' => (int) $m->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $m->ical_uid;
	}

	/* ---------------------------------------------------------------------
	 * Sending
	 * ------------------------------------------------------------------ */

	/**
	 * What to send after an admin saved a meeting.
	 *
	 * @param object|null $before Meeting before the save (null when new).
	 * @param object      $after  Meeting after the save.
	 * @param bool        $send   "Send invites now" ticked.
	 * @return array [invited, updated, cancelled] counts.
	 */
	public static function after_save( $before, $after, $send ) {
		$done = array( 0, 0, 0 );
		if ( ! $send || ! empty( $after->cancelled_at ) || BDACI_PA_Meetings::is_past( $after ) ) {
			return $done;
		}
		$people = self::recipients( $after );
		$rows   = self::rows( $after->id );
		$sent   = array_filter(
			$rows,
			static function ( $r ) {
				return 'sent' === $r->status;
			}
		);
		$changed = $before && $sent && self::changed( $before, $after );
		if ( $changed ) {
			self::bump( $after );
			if ( self::time_changed( $before, $after ) ) {
				// Like Outlook: a new date or time asks everyone to answer again.
				global $wpdb;
				$wpdb->delete( BDACI_PA_Meetings::rsvp_table(), array( 'meeting_id' => (int) $after->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
		foreach ( $people as $uid => $u ) {
			if ( isset( $sent[ $uid ] ) ) {
				if ( $changed ) {
					self::send( $after, $u, 'update' );
					++$done[1];
				}
				continue;
			}
			self::send( $after, $u, 'invite' );
			++$done[0];
		}
		// People taken off the list get a cancellation, so the meeting leaves their calendar.
		foreach ( $sent as $uid => $r ) {
			if ( ! isset( $people[ $uid ] ) ) {
				$u = get_userdata( $uid );
				if ( $u ) {
					self::send( $after, $u, 'removed' );
					++$done[2];
				}
			}
		}
		return $done;
	}

	/**
	 * Whether a change needs an updated invite (title, date, time, place, link or agenda notes).
	 *
	 * @param object $a Before.
	 * @param object $b After.
	 * @return bool
	 */
	public static function changed( $a, $b ) {
		foreach ( array( 'title', 'starts_at', 'ends_at', 'location', 'video_url', 'notes' ) as $k ) {
			if ( (string) $a->$k !== (string) $b->$k ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the date or time changed.
	 *
	 * @param object $a Before.
	 * @param object $b After.
	 * @return bool
	 */
	public static function time_changed( $a, $b ) {
		return (string) $a->starts_at !== (string) $b->starts_at || (string) $a->ends_at !== (string) $b->ends_at;
	}

	/**
	 * Raise the calendar SEQUENCE.
	 *
	 * @param object $m Meeting (updated in place).
	 */
	public static function bump( $m ) {
		global $wpdb;
		$m->ical_seq = (int) $m->ical_seq + 1;
		$wpdb->update( BDACI_PA_Meetings::table(), array( 'ical_seq' => $m->ical_seq ), array( 'id' => (int) $m->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Cancel a meeting: mark it, and send everyone invited a cancellation.
	 *
	 * @param object $m Meeting.
	 * @return int Cancellations sent.
	 */
	public static function cancel( $m ) {
		global $wpdb;
		$n = 0;
		if ( empty( $m->cancelled_at ) ) {
			$m->cancelled_at = BDACI_PA_Meetings::now();
			$wpdb->update( BDACI_PA_Meetings::table(), array( 'cancelled_at' => $m->cancelled_at ), array( 'id' => (int) $m->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			BDACI_PA_Log::add( 'meeting_cancelled', '', get_current_user_id(), $m->title . ' ' . $m->starts_at );
		}
		$n = self::send_cancellations( $m );
		return $n;
	}

	/**
	 * Send a cancellation to everyone who has an invite (used by Cancel and by Delete).
	 *
	 * @param object $m Meeting.
	 * @return int
	 */
	public static function send_cancellations( $m ) {
		$n    = 0;
		$rows = array_filter(
			self::rows( $m->id ),
			static function ( $r ) {
				return 'sent' === $r->status;
			}
		);
		if ( ! $rows || BDACI_PA_Meetings::is_past( $m ) ) {
			return 0;
		}
		self::bump( $m );
		foreach ( $rows as $uid => $r ) {
			$u = get_userdata( $uid );
			if ( $u ) {
				self::send( $m, $u, 'cancel' );
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Send a reminder to everyone invited who has not answered.
	 *
	 * @param object $m Meeting.
	 * @return int
	 */
	public static function remind( $m ) {
		$n = 0;
		foreach ( self::status( $m ) as $uid => $s ) {
			if ( '' === $s['response'] && $s['invited'] ) {
				self::send( $m, $s['user'], 'reminder' );
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Resend one person's invite (or send it for the first time).
	 *
	 * @param object $m       Meeting.
	 * @param int    $user_id User.
	 * @return bool
	 */
	public static function resend( $m, $user_id ) {
		$people = self::recipients( $m );
		if ( ! isset( $people[ (int) $user_id ] ) || ! empty( $m->cancelled_at ) || BDACI_PA_Meetings::is_past( $m ) ) {
			return false;
		}
		$rows = self::rows( $m->id );
		return self::send( $m, $people[ (int) $user_id ], isset( $rows[ (int) $user_id ] ) && 'sent' === $rows[ (int) $user_id ]->status ? 'resend' : 'invite' );
	}

	/**
	 * Send one email.
	 *
	 * @param object  $m    Meeting.
	 * @param WP_User $u    Person.
	 * @param string  $kind invite|update|resend|reminder|cancel|removed.
	 * @return bool
	 */
	public static function send( $m, WP_User $u, $kind ) {
		global $wpdb;
		self::uid( $m );
		$now  = BDACI_PA_Meetings::now();
		$rows = self::rows( $m->id );
		$row  = $rows[ (int) $u->ID ] ?? null;
		$stop = in_array( $kind, array( 'cancel', 'removed' ), true );
		if ( ! $row ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				self::table(),
				array(
					'meeting_id' => (int) $m->id,
					'user_id'    => (int) $u->ID,
					'email'      => $u->user_email,
					'status'     => 'sent',
					'seq'        => (int) $m->ical_seq,
					'secret'     => wp_generate_password( 32, false ),
					'used'       => '',
					'first_sent' => $now,
				)
			);
			$row = self::row( (int) $wpdb->insert_id );
		}
		$upd = array(
			'email'     => $u->user_email,
			'status'    => $stop ? ( 'cancel' === $kind ? 'cancelled' : 'removed' ) : 'sent',
			'seq'       => (int) $m->ical_seq,
			'sends'     => (int) $row->sends + 1,
			'last_sent' => $now,
		);
		if ( ! $row->first_sent ) {
			$upd['first_sent'] = $now;
		}
		if ( 'reminder' === $kind ) {
			$upd['reminders']   = (int) $row->reminders + 1;
			$upd['reminded_at'] = $now;
		}
		$wpdb->update( self::table(), $upd, array( 'id' => (int) $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = self::row( (int) $row->id );

		$mail = self::compose( $m, $u, $kind, $row );
		$dir  = trailingslashit( get_temp_dir() ) . 'bdaci-ics-' . wp_generate_password( 12, false );
		wp_mkdir_p( $dir );
		$file = $dir . '/' . ( $stop ? 'cancel.ics' : 'invite.ics' );
		file_put_contents( $file, $mail['ics'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$headers = array( 'Content-Type: text/html; charset=UTF-8', 'Reply-To: ' . self::organizer_name() . ' <' . self::organizer() . '>' );

		self::$sending = array(
			'ics'    => $mail['ics'],
			'method' => $stop ? 'CANCEL' : 'REQUEST',
			'text'   => $mail['text'],
		);
		$ok            = wp_mail( $u->user_email, $mail['subject'], $mail['html'], $headers, array( $file ) );
		self::$sending = null;
		global $phpmailer;
		if ( is_object( $phpmailer ) && property_exists( $phpmailer, 'Ical' ) ) {
			$phpmailer->Ical = ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- So later mail does not carry this invite.
		}
		wp_delete_file( $file );
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir

		$events = array(
			'invite'   => 'invite_sent',
			'resend'   => 'invite_resent',
			'update'   => 'invite_updated',
			'reminder' => 'invite_reminded',
			'cancel'   => 'invite_cancelled',
			'removed'  => 'invite_cancelled',
		);
		BDACI_PA_Log::add( $events[ $kind ], $u->user_email, get_current_user_id(), $m->title . ' ' . $m->starts_at . ' → ' . $u->display_name . ( $ok ? '' : ' (' . __( 'mail could not be sent', 'bdaci-portal-access' ) . ')' ) );
		if ( $ok ) {
			++self::$sent;
		}
		return (bool) $ok;
	}

	/**
	 * Add the calendar part and the plain-text version to the PHPMailer message.
	 *
	 * @param PHPMailer\PHPMailer\PHPMailer $phpmailer Mailer.
	 */
	public static function phpmailer( $phpmailer ) {
		if ( ! self::$sending ) {
			return;
		}
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's names.
		$phpmailer->AltBody = self::$sending['text'];
		if ( property_exists( $phpmailer, 'Ical' ) ) {
			// A text/calendar;method=… part inside multipart/alternative: Outlook shows Accept / Tentative / Decline.
			$phpmailer->Ical = self::$sending['ics'];
		}
		// Swap the plain file attachment for one that also carries the method, as Outlook and Gmail send it.
		$phpmailer->clearAttachments();
		$phpmailer->addStringAttachment( self::$sending['ics'], 'CANCEL' === self::$sending['method'] ? 'cancel.ics' : 'invite.ics', 'base64', 'text/calendar; method=' . self::$sending['method'] . '; charset=UTF-8' );
		// phpcs:enable
	}

	/**
	 * Organizer address (calendar replies from Outlook/Gmail go here).
	 *
	 * @return string
	 */
	public static function organizer() {
		$org = '';
		foreach ( array( BDACI_PA_Settings::get( 'support_email' ), get_option( 'admin_email' ) ) as $e ) {
			if ( $e && is_email( $e ) ) {
				$org = $e;
				break;
			}
		}
		/**
		 * Organizer address in invites (where Outlook/Gmail calendar replies are emailed). Defaults to the
		 * help contact email (Settings), else the site admin email.
		 *
		 * @param string $org Address.
		 */
		$org = (string) apply_filters( 'bdaci_pa_invite_organizer', $org );
		return is_email( $org ) ? $org : 'wordpress@' . wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/**
	 * Organizer name.
	 *
	 * @return string
	 */
	public static function organizer_name() {
		return 'BDACI';
	}

	/* ---------------------------------------------------------------------
	 * Signed one-time links
	 * ------------------------------------------------------------------ */

	/**
	 * Signature of a link.
	 *
	 * @param object $row Invite row.
	 * @param string $a   a|m|d.
	 * @param int    $seq Sequence.
	 * @return string
	 */
	private static function sig( $row, $a, $seq ) {
		return substr( hash_hmac( 'sha256', 'bdaci-invite|' . (int) $row->id . '|' . $a . '|' . (int) $seq . '|' . $row->secret, wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * Answer link for one button.
	 *
	 * @param object $row Invite row.
	 * @param string $a   a|m|d.
	 * @return string
	 */
	public static function link( $row, $a ) {
		return add_query_arg( 'bdaci_invite', (int) $row->id . '.' . $a . '.' . (int) $row->seq . '.' . self::sig( $row, $a, $row->seq ), home_url( '/' ) );
	}

	/**
	 * Check a token.
	 *
	 * @param string $token Token.
	 * @return array [state, row, meeting, answer] state: ok|used|old|bad|over|cancelled.
	 */
	public static function check( $token ) {
		if ( ! preg_match( '/^(\d+)\.([amd])\.(\d+)\.([a-f0-9]{32})$/', (string) $token, $p ) ) {
			return array( 'bad', null, null, '' );
		}
		$row = self::row( (int) $p[1] );
		if ( ! $row || ! hash_equals( self::sig( $row, $p[2], (int) $p[3] ), $p[4] ) ) {
			return array( 'bad', null, null, '' );
		}
		$m = BDACI_PA_Meetings::get( (int) $row->meeting_id );
		if ( ! $m ) {
			return array( 'bad', $row, null, $p[2] );
		}
		if ( ! empty( $m->cancelled_at ) || 'sent' !== $row->status ) {
			return array( 'cancelled', $row, $m, $p[2] );
		}
		if ( BDACI_PA_Meetings::is_past( $m ) ) {
			return array( 'over', $row, $m, $p[2] );
		}
		if ( (int) $p[3] !== (int) $m->ical_seq && self::time_seq_reset( $row, (int) $p[3] ) ) {
			return array( 'old', $row, $m, $p[2] );
		}
		$used = array_filter( explode( ',', (string) $row->used ) );
		if ( in_array( $p[2] . (int) $p[3], $used, true ) ) {
			return array( 'used', $row, $m, $p[2] );
		}
		$u = get_userdata( (int) $row->user_id );
		$mem = $u ? BDACI_PA_Members::get_by_email( $u->user_email ) : null;
		if ( ! $u || ! $mem || BDACI_PA_Members::ACTIVE !== $mem->status ) {
			return array( 'bad', $row, $m, $p[2] );
		}
		return array( 'ok', $row, $m, $p[2] );
	}

	/**
	 * Links from an older invite stop working once a newer one was sent (the email the person holds is out of date).
	 *
	 * @param object $row Invite row.
	 * @param int    $seq Sequence in the link.
	 * @return bool
	 */
	private static function time_seq_reset( $row, $seq ) {
		return $seq < (int) $row->seq;
	}

	/**
	 * Record an answer from an email button.
	 *
	 * @param object $row Invite row.
	 * @param object $m   Meeting.
	 * @param string $a   a|m|d.
	 * @return string Response.
	 */
	public static function record( $row, $m, $a ) {
		global $wpdb;
		$resp = self::ANSWERS[ $a ];
		$uid  = (int) $row->user_id;
		BDACI_PA_Meetings::set_rsvp( (int) $m->id, $uid, $resp, 'email' );
		$used   = array_filter( explode( ',', (string) $row->used ) );
		$used[] = $a . (int) $row->seq;
		$wpdb->update( self::table(), array( 'used' => implode( ',', array_unique( $used ) ) ), array( 'id' => (int) $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$u = get_userdata( $uid );
		BDACI_PA_Log::add( 'invite_response', $u ? $u->user_email : '', $uid, $m->title . ' ' . $m->starts_at . ': ' . self::label( $resp ) . ' ' . __( '(from the invite email)', 'bdaci-portal-access' ) );
		return $resp;
	}

	/**
	 * Handle the email buttons: a confirm page (GET), then record and confirm (POST).
	 *
	 * The answer is recorded on a button press, not on the link itself, so email security scanners that open
	 * every link (Microsoft Safe Links and similar) cannot answer for the person.
	 */
	public static function route() {
		// phpcs:disable WordPress.Security.NonceVerification -- The signed token is the check (no sign-in by design).
		if ( empty( $_GET['bdaci_invite'] ) ) {
			return;
		}
		$token = sanitize_text_field( wp_unslash( $_GET['bdaci_invite'] ) );
		$post  = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] && ! empty( $_POST['bdaci_invite_go'] );
		// phpcs:enable
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		list( $state, $row, $m, $a ) = self::check( $token );
		if ( 'ok' === $state && $post ) {
			$resp = self::record( $row, $m, $a );
			self::page( 'done', $m, $row, $resp, $token );
		}
		self::page( $state, $m, $row, 'ok' === $state || 'used' === $state ? self::ANSWERS[ $a ] : '', $token );
	}

	/**
	 * Small standalone page.
	 *
	 * @param string      $state ok|done|used|old|over|cancelled|bad.
	 * @param object|null $m     Meeting.
	 * @param object|null $row   Invite row.
	 * @param string      $resp  Response.
	 * @param string      $token Token.
	 */
	private static function page( $state, $m, $row, $resp, $token ) {
		$c      = self::colors();
		$portal = $m ? BDACI_PA_Portal::url( 'calendar', array( 'cal' => substr( $m->starts_at, 0, 7 ), 'ev' => (int) $m->id ) ) . '#evdetail' : BDACI_PA_Settings::portal_home_url();
		$cur    = $m && $row ? BDACI_PA_Meetings::rsvp( (int) $m->id, (int) $row->user_id ) : null;
		$title  = __( 'Meeting reply', 'bdaci-portal-access' );
		$body   = '';
		$when   = $m ? '<p class="when"><b>' . esc_html( $m->title ) . '</b><br>' . esc_html( self::when_text( $m ) ) . '</p>' : '';
		switch ( $state ) {
			case 'ok':
				$title = __( 'Confirm your reply', 'bdaci-portal-access' );
				/* translators: %s: Accept / Maybe / Decline */
				$body = $when . '<p>' . esc_html( sprintf( __( 'You chose: %s', 'bdaci-portal-access' ), self::button_label( $resp ) ) ) . '</p><form method="post"><input type="hidden" name="bdaci_invite_go" value="1"><button type="submit" class="go r-' . esc_attr( $resp ) . '">' . esc_html( sprintf( /* translators: %s: Accept / Maybe / Decline */ __( 'Confirm: %s', 'bdaci-portal-access' ), self::button_label( $resp ) ) ) . '</button></form><p class="small">' . esc_html__( 'One more click keeps email security scanners from answering for you.', 'bdaci-portal-access' ) . '</p>';
				break;
			case 'done':
				$title = __( 'Thank you, your reply is recorded', 'bdaci-portal-access' );
				/* translators: %s: Accepted / Maybe / Declined */
				$body = $when . '<p class="big r-' . esc_attr( $resp ) . '">' . esc_html( sprintf( __( 'Your reply: %s', 'bdaci-portal-access' ), self::label( $resp ) ) ) . '</p><p>' . esc_html__( 'The meeting organizer can see your answer in the portal. To change it, use another button in the email or sign in to the portal.', 'bdaci-portal-access' ) . '</p>';
				break;
			case 'used':
				$title = __( 'This link was already used', 'bdaci-portal-access' );
				$body  = $when . ( $cur ? '<p>' . esc_html( sprintf( /* translators: %s: answer */ __( 'Your recorded reply: %s', 'bdaci-portal-access' ), self::label( $cur->response ) ) ) . '</p>' : '' ) . '<p>' . esc_html__( 'Each button in the email works once. To change your answer, use a different button or sign in to the portal.', 'bdaci-portal-access' ) . '</p>';
				break;
			case 'old':
				$title = __( 'This invite was updated', 'bdaci-portal-access' );
				$body  = $when . '<p>' . esc_html__( 'The meeting changed after this email was sent. Please use the buttons in the newest invite email, or sign in to the portal to reply.', 'bdaci-portal-access' ) . '</p>';
				break;
			case 'over':
				$title = __( 'This meeting is over', 'bdaci-portal-access' );
				$body  = $when . '<p>' . esc_html__( 'Replies are closed.', 'bdaci-portal-access' ) . '</p>';
				break;
			case 'cancelled':
				$title = __( 'This meeting was cancelled', 'bdaci-portal-access' );
				$body  = $when . '<p>' . esc_html__( 'No reply is needed.', 'bdaci-portal-access' ) . '</p>';
				break;
			default:
				$title  = __( 'This link does not work', 'bdaci-portal-access' );
				$body   = '<p>' . esc_html__( 'The link is not valid. Please sign in to the portal to reply to the meeting.', 'bdaci-portal-access' ) . '</p>';
				$portal = BDACI_PA_Settings::portal_home_url();
		}
		status_header( 'bad' === $state ? 403 : 200 );
		header( 'Content-Type: text/html; charset=utf-8' );
		$logo = esc_url( BDACI_PA_URL . 'assets/logo-full.png' );
		echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>' . esc_html( $title ) . ' · BDACI</title><style>'
			. 'body{margin:0;background:#f4f7f9;font-family:"Open Sans",Segoe UI,Arial,sans-serif;color:#1f2a37}.bar{height:8px;background:linear-gradient(90deg,' . $c['blue'] . ',' . $c['green'] . ')}'
			. '.card{max-width:520px;margin:32px auto;background:#fff;border-radius:14px;box-shadow:0 2px 14px rgba(0,0,0,.08);padding:28px 24px;margin-left:16px;margin-right:16px}@media(min-width:560px){.card{margin-left:auto;margin-right:auto}}'
			. 'h1{font-family:Ubuntu,"Open Sans",Arial,sans-serif;font-size:22px;margin:16px 0 10px}.when{background:#f1f6fa;border-radius:10px;padding:12px 14px}.small{font-size:13px;color:#5b6675}'
			. '.go{border:0;border-radius:10px;padding:13px 20px;font-size:16px;font-weight:700;color:#fff;cursor:pointer;width:100%}.r-attending{background:' . $c['green_dark'] . '}.r-tentative{background:' . $c['blue_dark'] . '}.r-regrets{background:#9b2c2c}'
			. 'p.big{color:#fff;border-radius:10px;padding:12px 14px;font-weight:700}a.btn{display:inline-block;margin-top:8px;color:' . $c['blue_dark'] . ';font-weight:600}'
			. '</style></head><body><div class="bar"></div><main class="card"><img src="' . $logo . '" alt="BDACI" width="170" style="max-width:60%;height:auto"><h1>' . esc_html( $title ) . '</h1>' . $body // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
			. '<p><a class="btn" href="' . esc_url( $portal ) . '">' . esc_html__( 'Open the meeting in the portal', 'bdaci-portal-access' ) . ' →</a></p></main></body></html>';
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Status for admins
	 * ------------------------------------------------------------------ */

	/**
	 * Admin label of a response.
	 *
	 * @param string $r Response ('' = no reply).
	 * @return string
	 */
	public static function label( $r ) {
		$l = array(
			'attending' => __( 'Accepted', 'bdaci-portal-access' ),
			'tentative' => __( 'Maybe', 'bdaci-portal-access' ),
			'regrets'   => __( 'Declined', 'bdaci-portal-access' ),
		);
		return $l[ $r ] ?? __( 'No reply', 'bdaci-portal-access' );
	}

	/**
	 * Button label of a response.
	 *
	 * @param string $r Response.
	 * @return string
	 */
	public static function button_label( $r ) {
		$l = array(
			'attending' => __( 'Accept', 'bdaci-portal-access' ),
			'tentative' => __( 'Maybe', 'bdaci-portal-access' ),
			'regrets'   => __( 'Decline', 'bdaci-portal-access' ),
		);
		return $l[ $r ] ?? $r;
	}

	/**
	 * Everyone invited, with their answer: user ID => [user, response, answered_at, via, row, invited].
	 * People who answered in the portal without being on the list are included too.
	 *
	 * @param object $m Meeting.
	 * @return array
	 */
	public static function status( $m ) {
		$rows   = self::rows( $m->id );
		$rsvps  = array();
		$out    = array();
		foreach ( BDACI_PA_Meetings::rsvps( $m->id ) as $r ) {
			$rsvps[ (int) $r->user_id ] = $r;
		}
		$people = self::recipients( $m );
		foreach ( $rsvps as $uid => $r ) {
			if ( ! isset( $people[ $uid ] ) ) {
				$u = get_userdata( $uid );
				if ( $u ) {
					$people[ $uid ] = $u;
				}
			}
		}
		foreach ( $people as $uid => $u ) {
			$row         = $rows[ $uid ] ?? null;
			$r           = $rsvps[ $uid ] ?? null;
			$out[ $uid ] = array(
				'user'     => $u,
				'response' => $r ? $r->response : '',
				'at'       => $r ? $r->updated_at : '',
				'via'      => $r && isset( $r->via ) ? (string) $r->via : '',
				'row'      => $row,
				'invited'  => $row && 'sent' === $row->status,
			);
		}
		uasort(
			$out,
			static function ( $a, $b ) {
				return strcasecmp( $a['user']->display_name, $b['user']->display_name );
			}
		);
		return $out;
	}

	/**
	 * Counts by answer.
	 *
	 * @param object $m Meeting.
	 * @return array
	 */
	public static function counts( $m ) {
		$c = array( 'attending' => 0, 'tentative' => 0, 'regrets' => 0, '' => 0 );
		foreach ( self::status( $m ) as $s ) {
			++$c[ isset( $c[ $s['response'] ] ) ? $s['response'] : '' ];
		}
		return $c;
	}

	/* ---------------------------------------------------------------------
	 * The email
	 * ------------------------------------------------------------------ */

	/**
	 * Brand colours.
	 *
	 * @return array
	 */
	public static function colors() {
		return array(
			'blue'       => '#0093CC',
			'green'      => '#7AC143',
			'blue_dark'  => '#0077A8',
			'green_dark' => '#3F8A1F',
		);
	}

	/**
	 * Start and end as DateTimeImmutable in the site's time zone.
	 *
	 * @param object $m Meeting.
	 * @return DateTimeImmutable[]
	 */
	public static function times( $m ) {
		$tz = wp_timezone();
		$s  = new DateTimeImmutable( $m->starts_at, $tz );
		$e  = new DateTimeImmutable( BDACI_PA_Meetings::ends( $m ), $tz );
		return array( $s, $e );
	}

	/**
	 * Time zone shown in the email, e.g. "EST (America/Toronto)".
	 *
	 * @param DateTimeImmutable $d Date.
	 * @return string
	 */
	public static function tz_label( DateTimeImmutable $d ) {
		$name = wp_timezone_string();
		$abbr = self::tz_abbr( $d );
		return false !== strpos( $name, '/' ) ? $abbr . ' (' . str_replace( '_', ' ', $name ) . ')' : $abbr;
	}

	/**
	 * Short time zone, e.g. "EST", or "UTC" / "UTC-05:00" when the site uses an offset.
	 *
	 * @param DateTimeImmutable $d Date.
	 * @return string
	 */
	public static function tz_abbr( DateTimeImmutable $d ) {
		$abbr = $d->format( 'T' );
		if ( '' === $abbr || preg_match( '/^(GMT)?[+-]\d/', $abbr ) ) {
			$abbr = '+00:00' === $d->format( 'P' ) ? 'UTC' : 'UTC' . $d->format( 'P' );
		}
		return $abbr;
	}

	/**
	 * "Tuesday, December 8, 2026 · 6:00 PM – 8:00 PM EST (America/Toronto)".
	 *
	 * @param object $m Meeting.
	 * @return string
	 */
	public static function when_text( $m ) {
		list( $s, $e ) = self::times( $m );
		$f             = get_option( 'time_format', 'g:i a' );
		$t             = wp_date( $f, $s->getTimestamp() ) . ( $m->ends_at ? ' – ' . wp_date( $f, $e->getTimestamp() ) : '' );
		return wp_date( 'l, F j, Y', $s->getTimestamp() ) . ' · ' . $t . ' ' . self::tz_label( $s );
	}

	/**
	 * Build subject, HTML, text and calendar file.
	 *
	 * @param object  $m    Meeting.
	 * @param WP_User $u    Person.
	 * @param string  $kind Kind.
	 * @param object  $row  Invite row.
	 * @return array
	 */
	public static function compose( $m, WP_User $u, $kind, $row ) {
		list( $s, $e ) = self::times( $m );
		$c      = self::colors();
		$stop   = in_array( $kind, array( 'cancel', 'removed' ), true );
		$short  = wp_date( 'D M j, Y g:i A', $s->getTimestamp() ) . ' (' . self::tz_abbr( $s ) . ')';
		$subj   = array(
			'invite'   => __( 'Invitation: %1$s @ %2$s', 'bdaci-portal-access' ),
			'resend'   => __( 'Invitation: %1$s @ %2$s', 'bdaci-portal-access' ),
			'update'   => __( 'Updated invitation: %1$s @ %2$s', 'bdaci-portal-access' ),
			'reminder' => __( 'Reminder, please reply: %1$s @ %2$s', 'bdaci-portal-access' ),
			'cancel'   => __( 'Cancelled: %1$s @ %2$s', 'bdaci-portal-access' ),
			'removed'  => __( 'Cancelled for you: %1$s @ %2$s', 'bdaci-portal-access' ),
		);
		$subject = sprintf( $subj[ $kind ], $m->title, $short );
		$intro   = array(
			'invite'   => __( 'You are invited to the meeting below. Please let us know if you can attend.', 'bdaci-portal-access' ),
			'resend'   => __( 'Here is your invitation again. Please let us know if you can attend.', 'bdaci-portal-access' ),
			'update'   => __( 'This meeting has changed. Please check the details below. If the date or time changed, please reply again.', 'bdaci-portal-access' ),
			'reminder' => __( 'We have not heard from you yet. Please let us know if you can attend.', 'bdaci-portal-access' ),
			'cancel'   => __( 'This meeting has been cancelled. It will be removed from your calendar.', 'bdaci-portal-access' ),
			'removed'  => __( 'You are no longer invited to this meeting. It will be removed from your calendar.', 'bdaci-portal-access' ),
		)[ $kind ];
		$heading = array(
			'invite'   => __( 'Meeting invitation', 'bdaci-portal-access' ),
			'resend'   => __( 'Meeting invitation', 'bdaci-portal-access' ),
			'update'   => __( 'Updated meeting invitation', 'bdaci-portal-access' ),
			'reminder' => __( 'Reminder: please reply', 'bdaci-portal-access' ),
			'cancel'   => __( 'Meeting cancelled', 'bdaci-portal-access' ),
			'removed'  => __( 'Meeting cancelled for you', 'bdaci-portal-access' ),
		)[ $kind ];
		$f        = get_option( 'time_format', 'g:i a' );
		$date     = wp_date( 'l, F j, Y', $s->getTimestamp() );
		$time     = wp_date( $f, $s->getTimestamp() ) . ( $m->ends_at ? ' – ' . wp_date( $f, $e->getTimestamp() ) : '' ) . ' ' . self::tz_label( $s );
		$docs_url = BDACI_PA_Portal::url( 'calendar', array( 'cal' => substr( $m->starts_at, 0, 7 ), 'ev' => (int) $m->id ) ) . '#evdetail';
		$agenda   = $m->agenda_id ? get_the_title( (int) $m->agenda_id ) : '';
		$cur      = BDACI_PA_Meetings::rsvp( (int) $m->id, (int) $u->ID );

		// Plain text.
		$t  = sprintf( /* translators: %s: name */ __( 'Hello %s,', 'bdaci-portal-access' ), $u->display_name ) . "\n\n" . $intro . "\n\n";
		$t .= strtoupper( $m->title ) . "\n";
		$t .= __( 'Date', 'bdaci-portal-access' ) . ': ' . $date . "\n" . __( 'Time', 'bdaci-portal-access' ) . ': ' . $time . "\n";
		$t .= $m->location ? __( 'Location', 'bdaci-portal-access' ) . ': ' . $m->location . "\n" : '';
		$t .= $m->video_url ? __( 'Join online', 'bdaci-portal-access' ) . ': ' . $m->video_url . "\n" : '';
		if ( $m->notes || $agenda ) {
			$t .= "\n" . __( 'Agenda', 'bdaci-portal-access' ) . ":\n" . ( $m->notes ? $m->notes . "\n" : '' ) . ( $agenda ? __( 'Agenda document', 'bdaci-portal-access' ) . ': ' . $agenda . "\n" : '' );
		}
		$t .= "\n" . __( 'Meeting documents in the portal', 'bdaci-portal-access' ) . ': ' . $docs_url . "\n";
		if ( ! $stop ) {
			$t .= "\n" . __( 'Reply', 'bdaci-portal-access' ) . ":\n";
			foreach ( self::ANSWERS as $a => $r ) {
				$t .= '  ' . self::button_label( $r ) . ': ' . self::link( $row, $a ) . "\n";
			}
			if ( $cur ) {
				/* translators: %s: answer */
				$t .= sprintf( __( 'Your current reply: %s', 'bdaci-portal-access' ), self::label( $cur->response ) ) . "\n";
			}
			$t .= "\n" . __( 'The attached calendar invite (invite.ics) adds the meeting to Outlook, Gmail or Apple Calendar.', 'bdaci-portal-access' ) . "\n";
		}
		$t .= "\n-- \nBDACI · " . BDACI_PA_Settings::get( 'portal_name' ) . "\n";

		// HTML (tables and inline styles, so it looks the same in Outlook).
		$esc  = static function ( $x ) {
			return esc_html( (string) $x );
		};
		$row_ = static function ( $label, $value ) {
			return '<tr><td style="padding:6px 12px 6px 0;color:#5b6675;font-size:14px;vertical-align:top;white-space:nowrap;width:90px">' . $label . '</td><td style="padding:6px 0;font-size:15px;color:#1f2a37;vertical-align:top">' . $value . '</td></tr>';
		};
		$font  = "'Open Sans',Segoe UI,Arial,sans-serif";
		$hfont = "Ubuntu,'Open Sans',Segoe UI,Arial,sans-serif";
		$det   = $row_( esc_html__( 'Date', 'bdaci-portal-access' ), '<b>' . $esc( $date ) . '</b>' );
		$det  .= $row_( esc_html__( 'Time', 'bdaci-portal-access' ), $esc( $time ) );
		$det  .= $m->location ? $row_( esc_html__( 'Location', 'bdaci-portal-access' ), $esc( $m->location ) ) : '';
		$det  .= $m->video_url ? $row_( esc_html__( 'Online', 'bdaci-portal-access' ), '<a href="' . esc_url( $m->video_url ) . '" style="color:' . $c['blue_dark'] . ';font-weight:600">' . esc_html__( 'Join the video call', 'bdaci-portal-access' ) . '</a>' ) : '';
		if ( $m->notes || $agenda ) {
			$det .= $row_( esc_html__( 'Agenda', 'bdaci-portal-access' ), ( $m->notes ? '<div style="white-space:pre-line">' . $esc( $m->notes ) . '</div>' : '' ) . ( $agenda ? '<div style="margin-top:4px">' . esc_html__( 'Agenda document:', 'bdaci-portal-access' ) . ' ' . $esc( $agenda ) . '</div>' : '' ) );
		}
		$btn = static function ( $href, $label, $bg, $fg = '#ffffff', $border = '' ) use ( $font ) {
			$b = $border ? $border : $bg;
			return '<td style="padding:0 8px 8px 0"><a href="' . esc_url( $href ) . '" style="display:inline-block;background:' . $bg . ';color:' . $fg . ';border:2px solid ' . $b . ';border-radius:8px;padding:11px 16px;font-family:' . $font . ';font-size:15px;font-weight:700;text-decoration:none">' . esc_html( $label ) . '</a></td>';
		};
		$answer = '';
		if ( ! $stop ) {
			$answer  = '<p style="margin:22px 0 10px;font-size:15px;font-weight:700;color:#1f2a37">' . esc_html__( 'Will you attend?', 'bdaci-portal-access' ) . '</p>';
			$answer .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>' . $btn( self::link( $row, 'a' ), self::button_label( 'attending' ), $c['green_dark'] ) . $btn( self::link( $row, 'm' ), self::button_label( 'tentative' ), $c['blue_dark'] ) . $btn( self::link( $row, 'd' ), self::button_label( 'regrets' ), '#ffffff', '#9b2c2c', '#9b2c2c' ) . '</tr></table>';
			$answer .= $cur ? '<p style="margin:4px 0 0;font-size:13px;color:#5b6675">' . esc_html( sprintf( /* translators: %s: answer */ __( 'Your current reply: %s', 'bdaci-portal-access' ), self::label( $cur->response ) ) ) . '</p>' : '';
			$answer .= '<p style="margin:10px 0 0;font-size:13px;color:#5b6675">' . esc_html__( 'Your answer is saved in the BDACI portal; no sign-in needed. The attached calendar invite adds the meeting to Outlook, Gmail or Apple Calendar.', 'bdaci-portal-access' ) . '</p>';
		}
		$logo = esc_url( BDACI_PA_URL . 'assets/logo-full.png' );
		$h    = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $esc( $subject ) . '</title></head>';
		$h   .= '<body style="margin:0;padding:0;background:#f4f7f9"><div style="display:none;max-height:0;overflow:hidden">' . $esc( $m->title . ' · ' . $date ) . '</div>';
		$h   .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f4f7f9"><tr><td align="center" style="padding:24px 12px">';
		$h   .= '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background:#ffffff;border-radius:12px;overflow:hidden;font-family:' . $font . '">';
		$h   .= '<tr><td bgcolor="' . $c['blue'] . '" style="background:' . $c['blue'] . ';background-image:linear-gradient(90deg,' . $c['blue'] . ',' . $c['green'] . ');padding:22px 28px;color:#ffffff">';
		$h   .= '<div style="font-family:' . $hfont . ';font-size:13px;letter-spacing:.08em;text-transform:uppercase;opacity:.95">BDACI · ' . $esc( $heading ) . '</div>';
		$h   .= '<div style="font-family:' . $hfont . ';font-size:24px;font-weight:700;line-height:1.25;margin-top:6px' . ( $stop ? ';text-decoration:line-through' : '' ) . '">' . $esc( $m->title ) . '</div></td></tr>';
		$h   .= '<tr><td style="padding:24px 28px">';
		$h   .= '<p style="margin:0 0 6px;font-size:15px;color:#1f2a37">' . $esc( sprintf( /* translators: %s: name */ __( 'Hello %s,', 'bdaci-portal-access' ), $u->display_name ) ) . '</p>';
		$h   .= '<p style="margin:0 0 16px;font-size:15px;color:#1f2a37">' . $esc( $intro ) . '</p>';
		$h   .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="width:100%;background:#f1f6fa;border-left:4px solid ' . ( $stop ? '#9b2c2c' : $c['blue'] ) . ';border-radius:8px"><tr><td style="padding:12px 16px"><table role="presentation" cellpadding="0" cellspacing="0" border="0">' . $det . '</table></td></tr></table>';
		$h   .= $answer;
		$h   .= '<p style="margin:22px 0 0"><a href="' . esc_url( $docs_url ) . '" style="color:' . $c['blue_dark'] . ';font-weight:700;font-size:15px">' . esc_html__( 'Open the meeting documents in the portal', 'bdaci-portal-access' ) . ' →</a></p>';
		$h   .= '</td></tr><tr><td style="padding:16px 28px 22px;border-top:1px solid #e5e9ee"><img src="' . $logo . '" alt="BDACI" width="180" style="display:block;width:180px;max-width:60%;height:auto;border:0"><p style="margin:8px 0 0;font-size:12px;color:#7a8594">' . $esc( BDACI_PA_Settings::get( 'portal_name' ) ) . '. ' . esc_html__( 'You received this because you are invited to this meeting.', 'bdaci-portal-access' ) . '</p></td></tr>';
		$h   .= '</table></td></tr></table></body></html>';

		return array(
			'subject' => $subject,
			'html'    => $h,
			'text'    => $t,
			'ics'     => self::ics( $m, $u, $stop ? 'CANCEL' : 'REQUEST', $docs_url ),
		);
	}

	/* ---------------------------------------------------------------------
	 * Calendar file
	 * ------------------------------------------------------------------ */

	/**
	 * Escape an iCalendar text value.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	public static function ical_text( $s ) {
		$s = str_replace( array( '\\', ';', ',', "\r\n", "\r", "\n" ), array( '\\\\', '\\;', '\\,', '\n', '\n', '\n' ), (string) $s );
		return $s;
	}

	/**
	 * Quoted parameter value (CN=...).
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function ical_param( $s ) {
		return '"' . str_replace( array( '"', "\r", "\n" ), array( "'", ' ', ' ' ), (string) $s ) . '"';
	}

	/**
	 * Fold a content line at 75 octets (RFC 5545 3.1), never inside a UTF-8 character.
	 *
	 * @param string $line Line.
	 * @return string
	 */
	public static function fold( $line ) {
		$out = '';
		$cur = '';
		$max = 75;
		foreach ( preg_split( '//u', $line, -1, PREG_SPLIT_NO_EMPTY ) as $ch ) {
			if ( strlen( $cur ) + strlen( $ch ) > $max ) {
				$out .= $cur . "\r\n ";
				$cur  = '';
				$max  = 74;
			}
			$cur .= $ch;
		}
		return $out . $cur;
	}

	/**
	 * The calendar file for one person.
	 *
	 * @param object  $m      Meeting.
	 * @param WP_User $u      Person.
	 * @param string  $method REQUEST|CANCEL.
	 * @param string  $url    Portal link.
	 * @return string
	 */
	public static function ics( $m, WP_User $u, $method, $url ) {
		list( $s, $e ) = self::times( $m );
		$utc           = new DateTimeZone( 'UTC' );
		$fmt           = static function ( DateTimeImmutable $d ) use ( $utc ) {
			return $d->setTimezone( $utc )->format( 'Ymd\THis\Z' );
		};
		$loc  = trim( $m->location . ( $m->location && $m->video_url ? ' · ' : '' ) . $m->video_url );
		$desc = ( $m->notes ? __( 'Agenda', 'bdaci-portal-access' ) . ":\n" . $m->notes . "\n\n" : '' ) . ( $m->video_url ? __( 'Join online', 'bdaci-portal-access' ) . ': ' . $m->video_url . "\n" : '' ) . __( 'Meeting documents in the portal', 'bdaci-portal-access' ) . ': ' . $url;
		$org  = self::organizer();
		$l    = array(
			'BEGIN:VCALENDAR',
			'PRODID:-//BDACI//Board Portal ' . BDACI_PA_VERSION . '//EN',
			'VERSION:2.0',
			'CALSCALE:GREGORIAN',
			'METHOD:' . $method,
			'BEGIN:VEVENT',
			'UID:' . self::uid( $m ),
			'SEQUENCE:' . (int) $m->ical_seq,
			'DTSTAMP:' . gmdate( 'Ymd\THis\Z' ),
			'DTSTART:' . $fmt( $s ),
			'DTEND:' . $fmt( $e ),
			'SUMMARY:' . self::ical_text( $m->title ),
		);
		if ( $loc ) {
			$l[] = 'LOCATION:' . self::ical_text( $loc );
		}
		$l[] = 'DESCRIPTION:' . self::ical_text( $desc );
		$l[] = 'URL:' . $url;
		$l[] = 'ORGANIZER;CN=' . self::ical_param( self::organizer_name() ) . ':mailto:' . $org;
		$l[] = 'ATTENDEE;CN=' . self::ical_param( $u->display_name ) . ';CUTYPE=INDIVIDUAL;ROLE=REQ-PARTICIPANT;PARTSTAT=NEEDS-ACTION;RSVP=' . ( 'CANCEL' === $method ? 'FALSE' : 'TRUE' ) . ':mailto:' . $u->user_email;
		$l[] = 'STATUS:' . ( 'CANCEL' === $method ? 'CANCELLED' : 'CONFIRMED' );
		$l[] = 'TRANSP:OPAQUE';
		$l[] = 'CLASS:PRIVATE';
		if ( 'CANCEL' !== $method ) {
			$l[] = 'BEGIN:VALARM';
			$l[] = 'ACTION:DISPLAY';
			$l[] = 'DESCRIPTION:' . self::ical_text( $m->title );
			$l[] = 'TRIGGER:-PT30M';
			$l[] = 'END:VALARM';
		}
		$l[] = 'END:VEVENT';
		$l[] = 'END:VCALENDAR';
		return implode( "\r\n", array_map( array( __CLASS__, 'fold' ), $l ) ) . "\r\n";
	}
}
