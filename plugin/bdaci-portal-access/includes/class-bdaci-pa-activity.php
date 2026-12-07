<?php
/**
 * Activity Log page inside the portal (Portal admin › Activity Log, <portal home>?manage=log):
 * filters by type, dates and search, pages of 50, CSV export, and who can see it.
 * The same page is drawn in wp-admin (BDACI Portal › Activity Log) for site administrators.
 *
 * @package BDACI_Portal_Access
 */

defined( 'ABSPATH' ) || exit;

/**
 * Activity Log screen.
 */
class BDACI_PA_Activity {

	const OPT_ROLES = 'bdaci_pa_log_roles';
	const PER_PAGE  = 50;
	const MAX_CSV   = 10000;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'early' ), 1 );
		add_action( 'admin_init', array( __CLASS__, 'early' ) );
	}

	/**
	 * Portal roles (other than Portal Admin) that may also see the log.
	 *
	 * @return array
	 */
	public static function allowed_roles() {
		$r = get_option( self::OPT_ROLES, array() );
		return is_array( $r ) ? array_values( array_intersect( $r, array( 'board', 'committee', 'finance' ) ) ) : array();
	}

	/**
	 * Can this person see the Activity Log?
	 *
	 * @param int $uid User (default: current).
	 * @return bool
	 */
	public static function can_view( $uid = 0 ) {
		$uid = $uid ? (int) $uid : get_current_user_id();
		if ( ! $uid ) {
			return false;
		}
		if ( user_can( $uid, 'bdaci_manage_portal' ) ) {
			return true;
		}
		$allowed = self::allowed_roles();
		if ( ! $allowed || ! BDACI_PA_Members::is_authorized( $uid ) ) {
			return false;
		}
		$row = BDACI_PA_Members::for_user( $uid );
		return $row && (bool) array_intersect( BDACI_PA_Members::clean_roles( $row->roles ), $allowed );
	}

	/**
	 * Event types: key => [label, events].
	 *
	 * @return array
	 */
	public static function types() {
		return array(
			'signin'   => array( __( 'Sign-ins', 'bdaci-portal-access' ), array( 'login_success', 'code_sent', 'code_skipped_trusted', 'device_trusted', 'device_forgotten' ) ),
			'security' => array( __( 'Security alerts', 'bdaci-portal-access' ), array( 'login_failed', 'login_locked', 'login_not_authorized', 'code_failed', 'sso_failed', 'sso_subject_mismatch', 'sso_blocked_privileged', 'session_ended_unauthorized', 'access_denied', 'document_denied', 'signed_out_everywhere', 'trusted_devices_cleared' ) ),
			'docs'     => array( __( 'Documents', 'bdaci-portal-access' ), array( 'document_uploaded', 'document_updated', 'document_deleted', 'document_renamed', 'document_moved', 'section_created', 'section_removed', 'portal_pages_created' ) ),
			'signoffs' => array( __( 'Sign-offs', 'bdaci-portal-access' ), array( 'signed_off', 'document_signed', 'signoff_sent', 'signoff_reminded', 'signoff_new_round', 'signoff_settings', 'document_signoff_reminded', 'signature_saved', 'signature_deleted' ) ),
			'people'   => array( __( 'People & access', 'bdaci-portal-access' ), array( 'member_added', 'member_approved', 'member_roles_changed', 'member_revoked', 'member_rejected', 'member_restored', 'member_removed', 'member_invited', 'account_created', 'access_requested', 'access_request_approved', 'access_request_declined', 'directory_updated' ) ),
			'meetings' => array( __( 'Meetings', 'bdaci-portal-access' ), array( 'meeting_added', 'meeting_updated', 'meeting_deleted', 'meeting_cancelled', 'rsvp', 'invite_sent', 'invite_resent', 'invite_updated', 'invite_reminded', 'invite_cancelled', 'invite_response', 'record_attendance', 'record_motion', 'record_action', 'record_action_update', 'record_item_removed', 'minutes_draft', 'minutes_approved', 'consent_pull', 'conflict_declared', 'agenda_item_saved', 'agenda_item_removed', 'agenda_pasted', 'agenda_started', 'minutes_written', 'document_made', 'document_remade', 'word_downloaded' ) ),
			'admin'    => array( __( 'Settings & system', 'bdaci-portal-access' ), array( 'settings_saved', 'plugin_updated', 'test_data_added', 'test_data_removed', 'launch_reset', 'qa_access', 'support_message', 'log_access_changed', 'log_exported' ) ),
		);
	}

	/**
	 * Plain-language name of an event.
	 *
	 * @param string $event Event key.
	 * @return string
	 */
	public static function label( $event ) {
		$l = array(
			'login_success'              => __( 'Signed in', 'bdaci-portal-access' ),
			'code_sent'                  => __( 'Emailed code sent', 'bdaci-portal-access' ),
			'code_skipped_trusted'       => __( 'Signed in on a remembered browser (no code needed)', 'bdaci-portal-access' ),
			'device_trusted'             => __( 'Browser remembered', 'bdaci-portal-access' ),
			'device_forgotten'           => __( 'Browser forgotten', 'bdaci-portal-access' ),
			'login_failed'               => __( 'Wrong email or password', 'bdaci-portal-access' ),
			'login_locked'               => __( 'Sign-in paused after failed attempts', 'bdaci-portal-access' ),
			'login_not_authorized'       => __( 'Sign-in refused: not on the list', 'bdaci-portal-access' ),
			'code_failed'                => __( 'Wrong emailed code', 'bdaci-portal-access' ),
			'sso_failed'                 => __( 'Microsoft/Google sign-in failed', 'bdaci-portal-access' ),
			'sso_subject_mismatch'       => __( 'Microsoft/Google account mismatch', 'bdaci-portal-access' ),
			'sso_blocked_privileged'     => __( 'Microsoft/Google sign-in blocked for an admin account', 'bdaci-portal-access' ),
			'session_ended_unauthorized' => __( 'Signed out: access ended', 'bdaci-portal-access' ),
			'access_denied'              => __( 'Page refused', 'bdaci-portal-access' ),
			'document_denied'            => __( 'Document refused', 'bdaci-portal-access' ),
			'signed_out_everywhere'      => __( 'Signed out of all devices', 'bdaci-portal-access' ),
			'trusted_devices_cleared'    => __( 'Remembered browsers cleared', 'bdaci-portal-access' ),
			'document_uploaded'          => __( 'Document uploaded', 'bdaci-portal-access' ),
			'document_updated'           => __( 'Document edited', 'bdaci-portal-access' ),
			'document_deleted'           => __( 'Document deleted', 'bdaci-portal-access' ),
			'document_renamed'           => __( 'Document file renamed', 'bdaci-portal-access' ),
			'document_moved'             => __( 'Document moved', 'bdaci-portal-access' ),
			'section_created'            => __( 'Section added', 'bdaci-portal-access' ),
			'section_removed'            => __( 'Section removed', 'bdaci-portal-access' ),
			'portal_pages_created'       => __( 'Portal pages created', 'bdaci-portal-access' ),
			'signed_off'                 => __( 'Signed off (Orientation / QA)', 'bdaci-portal-access' ),
			'document_signed'            => __( 'Signed off on a document', 'bdaci-portal-access' ),
			'signoff_sent'               => __( 'Sign-off request sent', 'bdaci-portal-access' ),
			'signoff_reminded'           => __( 'Sign-off reminder sent', 'bdaci-portal-access' ),
			'signoff_new_round'          => __( 'New sign-off round started', 'bdaci-portal-access' ),
			'signoff_settings'           => __( 'Sign-off settings changed', 'bdaci-portal-access' ),
			'document_signoff_reminded'  => __( 'Document sign-off reminder sent', 'bdaci-portal-access' ),
			'signature_saved'            => __( 'Signature saved for next time', 'bdaci-portal-access' ),
			'signature_deleted'          => __( 'Saved signature deleted', 'bdaci-portal-access' ),
			'member_added'               => __( 'Person added', 'bdaci-portal-access' ),
			'member_approved'            => __( 'Person approved', 'bdaci-portal-access' ),
			'member_roles_changed'       => __( 'Roles changed', 'bdaci-portal-access' ),
			'member_revoked'             => __( 'Access revoked', 'bdaci-portal-access' ),
			'member_rejected'            => __( 'Request rejected', 'bdaci-portal-access' ),
			'member_restored'            => __( 'Access restored', 'bdaci-portal-access' ),
			'member_removed'             => __( 'Person removed from the list', 'bdaci-portal-access' ),
			'member_invited'             => __( 'Set-password email sent', 'bdaci-portal-access' ),
			'account_created'            => __( 'Account created', 'bdaci-portal-access' ),
			'access_requested'           => __( 'Access requested', 'bdaci-portal-access' ),
			'access_request_approved'    => __( 'Access request approved', 'bdaci-portal-access' ),
			'access_request_declined'    => __( 'Access request declined', 'bdaci-portal-access' ),
			'directory_updated'          => __( 'Directory details changed', 'bdaci-portal-access' ),
			'meeting_added'              => __( 'Meeting added', 'bdaci-portal-access' ),
			'meeting_updated'            => __( 'Meeting changed', 'bdaci-portal-access' ),
			'meeting_deleted'            => __( 'Meeting deleted', 'bdaci-portal-access' ),
			'rsvp'                       => __( 'RSVP', 'bdaci-portal-access' ),
			'meeting_cancelled'          => __( 'Meeting cancelled', 'bdaci-portal-access' ),
			'invite_sent'                => __( 'Meeting invite sent', 'bdaci-portal-access' ),
			'invite_resent'              => __( 'Meeting invite sent again', 'bdaci-portal-access' ),
			'invite_updated'             => __( 'Updated meeting invite sent', 'bdaci-portal-access' ),
			'invite_reminded'            => __( 'Meeting reply reminder sent', 'bdaci-portal-access' ),
			'invite_cancelled'           => __( 'Meeting cancellation sent', 'bdaci-portal-access' ),
			'invite_response'            => __( 'Replied to a meeting invite by email', 'bdaci-portal-access' ),
			'record_attendance'          => __( 'Attendance recorded', 'bdaci-portal-access' ),
			'record_motion'              => __( 'Motion recorded', 'bdaci-portal-access' ),
			'agenda_item_saved'          => __( 'Agenda item saved', 'bdaci-portal-access' ),
			'agenda_item_removed'        => __( 'Agenda item removed', 'bdaci-portal-access' ),
			'agenda_pasted'              => __( 'Agenda pasted', 'bdaci-portal-access' ),
			'agenda_started'             => __( 'Agenda started', 'bdaci-portal-access' ),
			'minutes_written'            => __( 'Minutes written', 'bdaci-portal-access' ),
			'document_made'              => __( 'Agenda or minutes PDF created', 'bdaci-portal-access' ),
			'document_remade'            => __( 'Agenda or minutes PDF updated', 'bdaci-portal-access' ),
			'word_downloaded'            => __( 'Word file downloaded', 'bdaci-portal-access' ),
			'record_action'              => __( 'Action item added', 'bdaci-portal-access' ),
			'record_action_update'       => __( 'Action item updated', 'bdaci-portal-access' ),
			'record_item_removed'        => __( 'Meeting record item removed', 'bdaci-portal-access' ),
			'minutes_draft'              => __( 'Minutes marked as draft', 'bdaci-portal-access' ),
			'minutes_approved'           => __( 'Minutes approved', 'bdaci-portal-access' ),
			'consent_pull'               => __( 'Asked to pull a consent agenda item', 'bdaci-portal-access' ),
			'conflict_declared'          => __( 'Conflict of interest declared', 'bdaci-portal-access' ),
			'settings_saved'             => __( 'Settings saved', 'bdaci-portal-access' ),
			'plugin_updated'             => __( 'Portal plugin updated', 'bdaci-portal-access' ),
			'test_data_added'            => __( 'Test data added', 'bdaci-portal-access' ),
			'test_data_removed'          => __( 'Test data removed', 'bdaci-portal-access' ),
			'launch_reset'               => __( 'Activity cleared for launch', 'bdaci-portal-access' ),
			'qa_access'                  => __( 'QA Testing access changed', 'bdaci-portal-access' ),
			'support_message'            => __( 'Support message sent', 'bdaci-portal-access' ),
			'log_access_changed'         => __( 'Activity Log access changed', 'bdaci-portal-access' ),
			'log_exported'               => __( 'Activity Log exported', 'bdaci-portal-access' ),
		);
		return $l[ $event ] ?? ucfirst( str_replace( '_', ' ', (string) $event ) );
	}

	/**
	 * Filters from the address.
	 *
	 * @return array type, q, from, to, pg
	 */
	public static function filters() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters.
		$type = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : 'all';
		$q    = isset( $_GET['q'] ) ? mb_substr( trim( sanitize_text_field( wp_unslash( $_GET['q'] ) ) ), 0, 100 ) : '';
		$from = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '';
		$to   = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '';
		$pg   = isset( $_GET['pg'] ) ? max( 1, absint( $_GET['pg'] ) ) : 1;
		// phpcs:enable
		$ok = static function ( $d ) {
			return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) ? $d : '';
		};
		if ( 'all' !== $type && 'other' !== $type && ! isset( self::types()[ $type ] ) ) {
			$type = 'all';
		}
		return array(
			'type' => $type,
			'q'    => $q,
			'from' => $ok( $from ),
			'to'   => $ok( $to ),
			'pg'   => $pg,
		);
	}

	/**
	 * WHERE clause for the filters (optionally without the type).
	 *
	 * @param array $f       Filters.
	 * @param bool  $by_type Include the type.
	 * @return string SQL (prepared parts).
	 */
	private static function where( array $f, $by_type = true ) {
		global $wpdb;
		$w = array( '1=1' );
		if ( $by_type && 'all' !== $f['type'] ) {
			$types = self::types();
			if ( 'other' === $f['type'] ) {
				$known = array();
				foreach ( $types as $t ) {
					$known = array_merge( $known, $t[1] );
				}
				$w[] = 'l.event NOT IN (' . implode( ',', array_map( static function ( $e ) use ( $wpdb ) { return $wpdb->prepare( '%s', $e ); }, $known ) ) . ')';
			} else {
				$w[] = 'l.event IN (' . implode( ',', array_map( static function ( $e ) use ( $wpdb ) { return $wpdb->prepare( '%s', $e ); }, $types[ $f['type'] ][1] ) ) . ')';
			}
		}
		if ( $f['from'] ) {
			$w[] = $wpdb->prepare( 'l.created_at >= %s', get_gmt_from_date( $f['from'] . ' 00:00:00' ) );
		}
		if ( $f['to'] ) {
			$w[] = $wpdb->prepare( 'l.created_at <= %s', get_gmt_from_date( $f['to'] . ' 23:59:59' ) );
		}
		if ( '' !== $f['q'] ) {
			$like = '%' . $wpdb->esc_like( $f['q'] ) . '%';
			// Also match the plain-language event names.
			$events = array();
			foreach ( self::types() as $t ) {
				foreach ( $t[1] as $e ) {
					if ( false !== stripos( self::label( $e ), $f['q'] ) ) {
						$events[] = $wpdb->prepare( '%s', $e );
					}
				}
			}
			$w[] = '(' . $wpdb->prepare( 'l.email LIKE %s OR l.details LIKE %s OR l.event LIKE %s OR l.ip LIKE %s OR u.display_name LIKE %s', $like, $like, $like, $like, $like ) . ( $events ? ' OR l.event IN (' . implode( ',', $events ) . ')' : '' ) . ')';
		}
		return implode( ' AND ', $w );
	}

	/**
	 * Rows for the filters.
	 *
	 * @param array $f      Filters.
	 * @param int   $limit  Rows.
	 * @param int   $offset Offset.
	 * @return array [rows, total]
	 */
	public static function query( array $f, $limit, $offset = 0 ) {
		global $wpdb;
		$t     = BDACI_PA_Log::table();
		$where = self::where( $f );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names and prepared parts.
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} l LEFT JOIN {$wpdb->users} u ON u.ID = l.user_id WHERE {$where}" );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT l.*, u.display_name AS who FROM {$t} l LEFT JOIN {$wpdb->users} u ON u.ID = l.user_id WHERE {$where} ORDER BY l.id DESC LIMIT %d OFFSET %d", (int) $limit, (int) $offset ) );
		// phpcs:enable
		return array( $rows, $total );
	}

	/**
	 * Count per type for the tabs (with the other filters applied).
	 *
	 * @param array $f Filters.
	 * @return array type => count, plus 'all' and 'other'.
	 */
	private static function counts( array $f ) {
		global $wpdb;
		$t     = BDACI_PA_Log::table();
		$where = self::where( $f, false );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$by  = $wpdb->get_results( "SELECT l.event, COUNT(*) AS n FROM {$t} l LEFT JOIN {$wpdb->users} u ON u.ID = l.user_id WHERE {$where} GROUP BY l.event" );
		$out = array( 'all' => 0, 'other' => 0 );
		$map = array();
		foreach ( self::types() as $k => $ty ) {
			$out[ $k ] = 0;
			foreach ( $ty[1] as $e ) {
				$map[ $e ] = $k;
			}
		}
		foreach ( $by as $r ) {
			$out['all'] += (int) $r->n;
			$out[ $map[ $r->event ] ?? 'other' ] += (int) $r->n;
		}
		return $out;
	}

	/**
	 * Address of the page with some filters (portal or wp-admin version).
	 *
	 * @param array $args Query args.
	 * @return string
	 */
	public static function link( array $args = array() ) {
		$args = array_filter( $args, static function ( $v ) { return '' !== $v && null !== $v && 'all' !== $v && 1 !== $v; } );
		if ( BDACI_PA_Admin_Portal::$front ) {
			return BDACI_PA_Admin_Portal::front_url( 'log', $args );
		}
		return add_query_arg( $args, admin_url( 'admin.php?page=bdaci-portal-log' ) );
	}

	/**
	 * When an entry happened, in the site's time zone.
	 *
	 * @param string $gmt GMT datetime.
	 * @return array [date, time]
	 */
	private static function when( $gmt ) {
		$ts = strtotime( $gmt . ' UTC' );
		return array( wp_date( 'M j, Y', $ts ), wp_date( 'g:i A', $ts ) );
	}

	/**
	 * Draw the page (inside the portal, or in wp-admin).
	 */
	public static function page() {
		if ( ! self::can_view() ) {
			return;
		}
		$front  = BDACI_PA_Admin_Portal::$front;
		$f      = self::filters();
		$manage = current_user_can( 'bdaci_manage_portal' );
		list( $rows, $total ) = self::query( $f, self::PER_PAGE, ( $f['pg'] - 1 ) * self::PER_PAGE );
		$counts = self::counts( $f );

		BDACI_PA_Admin_Portal::open_page( __( 'Activity Log', 'bdaci-portal-access' ), __( 'Every sign-in, security alert, upload, sign-off and admin change in the portal, newest first. Times are in the site\'s time zone.', 'bdaci-portal-access' ) );
		BDACI_PA_Admin_Portal::notice();

		$h  = '<div class="bp bp-admin">';
		$h .= '<p class="where-line small muted"><span>' . esc_html__( 'Where this page is:', 'bdaci-portal-access' ) . '</span><span class="crumbs-inline"><b>' . esc_html__( 'Portal', 'bdaci-portal-access' ) . '</b> › ' . esc_html__( 'side menu', 'bdaci-portal-access' ) . ' › <b>' . esc_html__( 'Portal admin', 'bdaci-portal-access' ) . '</b> › <b>' . esc_html__( 'Activity Log', 'bdaci-portal-access' ) . '</b></span>' . ( self::allowed_roles() ? '<span>· ' . esc_html__( 'Members you allow see it under Records › Activity Log.', 'bdaci-portal-access' ) . '</span>' : '' ) . ( ! $front ? ' <a href="' . esc_url( BDACI_PA_Admin_Portal::front_url( 'log' ) ) . '">' . esc_html__( 'Open it in the portal', 'bdaci-portal-access' ) . '</a>' : '' ) . '</p>';

		// Filters: search and dates (a GET form to this page).
		$hidden = '';
		$action = $front ? BDACI_PA_Settings::portal_home_url() : admin_url( 'admin.php' );
		if ( $front ) {
			$q = array();
			wp_parse_str( (string) wp_parse_url( $action, PHP_URL_QUERY ), $q );
			foreach ( $q as $k => $v ) {
				$hidden .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
			}
			$hidden .= '<input type="hidden" name="manage" value="log">';
		} else {
			$hidden .= '<input type="hidden" name="page" value="bdaci-portal-log">';
		}
		if ( 'all' !== $f['type'] ) {
			$hidden .= '<input type="hidden" name="type" value="' . esc_attr( $f['type'] ) . '">';
		}
		$h .= '<section class="panel"><form method="get" action="' . esc_url( $action ) . '" class="log-filters" role="search">' . $hidden;
		$h .= '<div class="field"><label for="log-q">' . esc_html__( 'Search', 'bdaci-portal-access' ) . '</label><input type="search" id="log-q" name="q" value="' . esc_attr( $f['q'] ) . '" placeholder="' . esc_attr__( 'Name, email, document, IP or what happened', 'bdaci-portal-access' ) . '"></div>';
		$h .= '<div class="field"><label for="log-from">' . esc_html__( 'From', 'bdaci-portal-access' ) . '</label><input type="date" id="log-from" name="from" value="' . esc_attr( $f['from'] ) . '"></div>';
		$h .= '<div class="field"><label for="log-to">' . esc_html__( 'To', 'bdaci-portal-access' ) . '</label><input type="date" id="log-to" name="to" value="' . esc_attr( $f['to'] ) . '"></div>';
		$h .= '<div class="row-btns"><button class="btn btn-primary" type="submit">' . esc_html__( 'Filter', 'bdaci-portal-access' ) . '</button>' . ( $f['q'] || $f['from'] || $f['to'] || 'all' !== $f['type'] ? '<a class="btn" href="' . esc_url( self::link() ) . '">' . esc_html__( 'Clear', 'bdaci-portal-access' ) . '</a>' : '' ) . '</div></form>';

		// Type tabs.
		$keep = array( 'q' => $f['q'], 'from' => $f['from'], 'to' => $f['to'] );
		$tabs = array( 'all' => __( 'All', 'bdaci-portal-access' ) );
		foreach ( self::types() as $k => $ty ) {
			$tabs[ $k ] = $ty[0];
		}
		$tabs['other'] = __( 'Other', 'bdaci-portal-access' );
		$h .= '<nav class="log-tabs" aria-label="' . esc_attr__( 'Type of activity', 'bdaci-portal-access' ) . '" style="margin-top:14px">';
		foreach ( $tabs as $k => $l ) {
			if ( 'other' === $k && ! $counts['other'] && 'other' !== $f['type'] ) {
				continue;
			}
			$h .= '<a href="' . esc_url( self::link( $keep + array( 'type' => $k ) ) ) . '" aria-current="' . ( $f['type'] === $k ? 'true' : 'false' ) . '" data-type="' . esc_attr( $k ) . '">' . esc_html( $l ) . ' <span class="tabnum">' . (int) $counts[ $k ] . '</span></a>';
		}
		$h .= '</nav></section>';

		// Results.
		$first = $total ? ( $f['pg'] - 1 ) * self::PER_PAGE + 1 : 0;
		$last  = min( $total, $f['pg'] * self::PER_PAGE );
		$csv   = self::link( array_merge( $keep, array( 'type' => $f['type'], 'export' => 'csv', '_lognonce' => wp_create_nonce( 'bdaci_pa_log_export' ) ) ) );
		$h    .= '<section class="panel"><div class="panel-h"><h2>' . esc_html__( 'Entries', 'bdaci-portal-access' ) . '</h2><span class="row-btns"><span class="small muted" data-log-count>' . esc_html( sprintf( /* translators: 1: first, 2: last, 3: total */ __( 'Showing %1$d–%2$d of %3$d', 'bdaci-portal-access' ), $first, $last, $total ) ) . '</span><a class="btn btn-sm" href="' . esc_url( $csv ) . '" data-log-export>' . esc_html__( 'Export CSV', 'bdaci-portal-access' ) . '</a></span></div>';
		$h    .= '<div class="tablewrap"><table class="log-table widefat striped"><thead><tr><th>' . esc_html__( 'When', 'bdaci-portal-access' ) . '</th><th>' . esc_html__( 'What happened', 'bdaci-portal-access' ) . '</th><th>' . esc_html__( 'Person', 'bdaci-portal-access' ) . '</th><th>' . esc_html__( 'Details', 'bdaci-portal-access' ) . '</th><th>' . esc_html__( 'IP address', 'bdaci-portal-access' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			list( $d, $t ) = self::when( $r->created_at );
			$who = $r->who ? '<b>' . esc_html( $r->who ) . '</b>' . ( $r->email ? '<br><span class="small muted">' . esc_html( $r->email ) . '</span>' : '' ) : esc_html( $r->email ? $r->email : '—' );
			$h  .= '<tr data-event="' . esc_attr( $r->event ) . '"><td class="tabnum" style="white-space:nowrap">' . esc_html( $d ) . '<br><span class="small muted">' . esc_html( $t ) . '</span></td><td>' . esc_html( self::label( $r->event ) ) . '<span class="ev-key">' . esc_html( $r->event ) . '</span></td><td>' . $who . '</td><td style="white-space:normal">' . esc_html( (string) $r->details ) . '</td><td class="tabnum small">' . esc_html( $r->ip ) . '</td></tr>';
		}
		if ( ! $rows ) {
			$h .= '<tr><td colspan="5" class="muted">' . esc_html__( 'Nothing matches these filters.', 'bdaci-portal-access' ) . '</td></tr>';
		}
		$h .= '</tbody></table></div>';
		$pages = (int) ceil( $total / self::PER_PAGE );
		if ( $pages > 1 ) {
			$base = $keep + array( 'type' => $f['type'] );
			$h   .= '<div class="log-pages"><span>' . ( $f['pg'] > 1 ? '<a class="btn btn-sm" href="' . esc_url( self::link( $base + array( 'pg' => $f['pg'] - 1 ) ) ) . '">← ' . esc_html__( 'Newer', 'bdaci-portal-access' ) . '</a>' : '' ) . '</span><span class="small muted">' . esc_html( sprintf( /* translators: 1: page, 2: pages */ __( 'Page %1$d of %2$d', 'bdaci-portal-access' ), $f['pg'], $pages ) ) . '</span><span>' . ( $f['pg'] < $pages ? '<a class="btn btn-sm" href="' . esc_url( self::link( $base + array( 'pg' => $f['pg'] + 1 ) ) ) . '">' . esc_html__( 'Older', 'bdaci-portal-access' ) . ' →</a>' : '' ) . '</span></div>';
		}
		$h .= '</section>';

		if ( $manage ) {
			$h .= self::access_panel();
		}
		$h .= '</div></div>';
		echo $h; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
	}

	/**
	 * Who can see this page (Portal Admins only).
	 *
	 * @return string
	 */
	private static function access_panel() {
		$labels  = BDACI_PA_Roles::labels();
		$allowed = self::allowed_roles();
		$h       = '<section class="panel" id="log-access"><div class="panel-h"><h2>' . esc_html__( 'Who can see this page', 'bdaci-portal-access' ) . '</h2><span class="small muted">' . esc_html__( 'Portal Admins always can. Nobody else can unless you tick their role here; they then see Records › Activity Log in their side menu.', 'bdaci-portal-access' ) . '</span></div>';
		$h      .= '<form method="post" action="' . esc_url( self::link() ) . '" style="display:grid;gap:10px">' . wp_nonce_field( 'bdaci_pa_log_access', '_lognonce', true, false ) . '<input type="hidden" name="bdaci_log_access" value="1"><div class="years" role="group" aria-label="' . esc_attr__( 'Roles', 'bdaci-portal-access' ) . '">';
		$h      .= '<label class="check" style="font-weight:400"><input type="checkbox" checked disabled> ' . esc_html( $labels['admin'] ) . '</label>';
		foreach ( array( 'board', 'committee', 'finance' ) as $k ) {
			$h .= '<label class="check" style="font-weight:400"><input type="checkbox" name="log_roles[]" value="' . esc_attr( $k ) . '"' . checked( in_array( $k, $allowed, true ), true, false ) . '> ' . esc_html( $labels[ $k ] ) . '</label>';
		}
		return $h . '</div><div><button class="btn btn-primary" type="submit">' . esc_html__( 'Save who can see this page', 'bdaci-portal-access' ) . '</button></div></form></section>';
	}

	/**
	 * Before the page is drawn: CSV export and saving who can see it.
	 * Runs on the portal page (?manage=log) and on the wp-admin page.
	 */
	public static function early() {
		// phpcs:disable WordPress.Security.NonceVerification -- Nonces checked below.
		$in_admin = is_admin() && isset( $_GET['page'] ) && 'bdaci-portal-log' === $_GET['page'];
		$in_front = ! is_admin() && 'log' === BDACI_PA_Portal::manage_key();
		if ( ! $in_admin && ! $in_front ) {
			return;
		}
		$export = isset( $_GET['export'] ) && 'csv' === $_GET['export'];
		$save   = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && ! empty( $_POST['bdaci_log_access'] );
		// phpcs:enable
		if ( ( ! $export && ! $save ) || ! is_user_logged_in() ) {
			return; // Signed-out visitors are sent to the sign-in page by the normal portal check.
		}
		if ( ! self::can_view() ) {
			wp_die( esc_html__( 'You do not have permission to see the Activity Log.', 'bdaci-portal-access' ), '', array( 'response' => 403 ) );
		}
		BDACI_PA_Admin_Portal::$front = $in_front;
		if ( $save ) {
			if ( ! current_user_can( 'bdaci_manage_portal' ) || ! isset( $_POST['_lognonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_lognonce'] ) ), 'bdaci_pa_log_access' ) ) {
				wp_die( esc_html__( 'This form has expired. Go back, reload the page and try again.', 'bdaci-portal-access' ), '', array( 'response' => 403 ) );
			}
			$roles = isset( $_POST['log_roles'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['log_roles'] ) ) : array();
			$roles = array_values( array_intersect( $roles, array( 'board', 'committee', 'finance' ) ) );
			update_option( self::OPT_ROLES, $roles, false );
			BDACI_PA_Log::add( 'log_access_changed', '', get_current_user_id(), $roles ? implode( ',', $roles ) : 'admins only' );
			set_transient( 'bdaci_pa_notice_' . get_current_user_id(), array( __( 'Saved who can see the Activity Log.', 'bdaci-portal-access' ), 'success' ), 60 );
			wp_safe_redirect( self::link() . '#log-access' );
			exit;
		}
		if ( ! isset( $_GET['_lognonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_lognonce'] ) ), 'bdaci_pa_log_export' ) ) {
			wp_die( esc_html__( 'This link has expired. Reload the page and try again.', 'bdaci-portal-access' ), '', array( 'response' => 403 ) );
		}
		$f = self::filters();
		list( $rows ) = self::query( $f, self::MAX_CSV, 0 );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="bdaci-activity-log-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Excel needs the BOM for UTF-8.
		$safe = static function ( array $r ) {
			return array_map( static function ( $v ) { $v = (string) $v; return preg_match( '/^[=+\-@\t\r]/', $v ) ? "'" . $v : $v; }, $r );
		};
		fputcsv( $out, $safe( array( 'Date', 'Time', 'What happened', 'Event code', 'Person', 'Email', 'Details', 'IP address' ) ) );
		foreach ( $rows as $r ) {
			list( $d, $t ) = self::when( $r->created_at );
			fputcsv( $out, $safe( array( $d, $t, self::label( $r->event ), $r->event, (string) $r->who, $r->email, $r->details, $r->ip ) ) );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$u = wp_get_current_user();
		BDACI_PA_Log::add( 'log_exported', $u->user_email, $u->ID, count( $rows ) . ' rows' );
		exit;
	}
}
