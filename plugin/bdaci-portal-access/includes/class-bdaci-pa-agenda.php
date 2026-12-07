<?php
/**
 * Agenda builder and minutes: the agenda of a meeting is built in the portal (numbered items,
 * presenters, Info / Discussion / Decision, consent agenda, business arising, workplan tables),
 * minutes are written against the same items, and the portal makes the agenda and minutes PDFs
 * and files them with the meeting (draft minutes first, re-made without "DRAFT" once approved).
 *
 * @package BDACI_Portal_Access
 */

defined( 'ABSPATH' ) || exit;

/**
 * Agenda and minutes.
 */
class BDACI_PA_Agenda {

	const META_GEN = '_bdaci_generated'; // "meeting ID:agenda|minutes" on documents the portal made.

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
	 * Data
	 * ------------------------------------------------------------------ */

	/**
	 * Item types.
	 *
	 * @return array
	 */
	public static function types() {
		return array(
			''           => __( '—', 'bdaci-portal-access' ),
			'info'       => __( 'Info', 'bdaci-portal-access' ),
			'discussion' => __( 'Discussion', 'bdaci-portal-access' ),
			'decision'   => __( 'Decision', 'bdaci-portal-access' ),
		);
	}

	/**
	 * Items the portal fills in by itself.
	 *
	 * @return array
	 */
	public static function autos() {
		return array(
			''          => __( 'Nothing: I write it', 'bdaci-portal-access' ),
			'consent'   => __( 'Approval of agenda: list consent items members asked to pull', 'bdaci-portal-access' ),
			'conflicts' => __( 'Declarations of conflict: list what members declared', 'bdaci-portal-access' ),
			'arising'   => __( 'Business arising: list open action items from earlier meetings', 'bdaci-portal-access' ),
		);
	}

	/**
	 * Empty agenda.
	 *
	 * @return array
	 */
	private static function blank() {
		return array(
			'items' => array(),
			'next'  => '',
		);
	}

	/**
	 * The agenda of a meeting.
	 *
	 * @param object $m Meeting.
	 * @return array items, next
	 */
	public static function get( $m ) {
		$a = json_decode( (string) ( $m->agenda ?? '' ), true );
		if ( ! is_array( $a ) ) {
			return self::blank();
		}
		$out = self::blank();
		foreach ( (array) ( $a['items'] ?? array() ) as $it ) {
			if ( is_array( $it ) ) {
				$out['items'][] = self::clean_item( $it );
			}
		}
		$out['next'] = (string) ( $a['next'] ?? '' );
		return $out;
	}

	/**
	 * Tidy one item.
	 *
	 * @param array $it Item.
	 * @return array
	 */
	private static function clean_item( array $it ) {
		$wp = array();
		foreach ( (array) ( $it['wp'] ?? array() ) as $row ) {
			$row = array_slice( array_map( static function ( $c ) { return mb_substr( sanitize_textarea_field( (string) $c ), 0, 600 ); }, array_values( (array) $row ) ), 0, 5 );
			$row = array_pad( $row, 5, '' );
			if ( implode( '', $row ) !== '' ) {
				$wp[] = $row;
			}
		}
		$k = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) ( $it['k'] ?? '' ) ) );
		return array(
			'k'    => '' !== $k ? substr( $k, 0, 12 ) : self::key(),
			't'    => mb_substr( sanitize_text_field( (string) ( $it['t'] ?? '' ) ), 0, 300 ),
			'who'  => mb_substr( sanitize_text_field( (string) ( $it['who'] ?? '' ) ), 0, 190 ),
			'type' => isset( self::types()[ $it['type'] ?? '' ] ) ? (string) $it['type'] : '',
			'note' => mb_substr( sanitize_textarea_field( (string) ( $it['note'] ?? '' ) ), 0, 8000 ),
			'min'  => mb_substr( sanitize_textarea_field( (string) ( $it['min'] ?? '' ) ), 0, 20000 ),
			'sub'  => ! empty( $it['sub'] ) ? 1 : 0,
			'auto' => isset( self::autos()[ $it['auto'] ?? '' ] ) ? (string) $it['auto'] : '',
			'wp'   => array_slice( $wp, 0, 40 ),
		);
	}

	/**
	 * New item key.
	 *
	 * @return string
	 */
	private static function key() {
		return strtolower( wp_generate_password( 8, false, false ) );
	}

	/**
	 * Save the agenda of a meeting.
	 *
	 * @param object $m Meeting.
	 * @param array  $a Agenda.
	 */
	public static function save( $m, array $a ) {
		global $wpdb;
		$items = array();
		foreach ( array_slice( (array) $a['items'], 0, 80 ) as $i => $it ) {
			$it = self::clean_item( $it );
			if ( 0 === $i ) {
				$it['sub'] = 0; // The first item cannot sit under another.
			}
			$items[] = $it;
		}
		$json = wp_json_encode(
			array(
				'items' => $items,
				'next'  => mb_substr( sanitize_textarea_field( (string) ( $a['next'] ?? '' ) ), 0, 2000 ),
			)
		);
		$wpdb->update( BDACI_PA_Meetings::table(), array( 'agenda' => $json ), array( 'id' => (int) $m->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$m->agenda = $json;
	}

	/**
	 * Numbers: "1", "2", "9.1", …: key => label.
	 *
	 * @param array $items Items.
	 * @return array
	 */
	public static function numbers( array $items ) {
		$out = array();
		$top = 0;
		$sub = 0;
		foreach ( $items as $it ) {
			if ( $it['sub'] && $top ) {
				++$sub;
				$out[ $it['k'] ] = $top . '.' . $sub;
			} else {
				++$top;
				$sub             = 0;
				$out[ $it['k'] ] = (string) $top;
			}
		}
		return $out;
	}

	/**
	 * Item by key.
	 *
	 * @param array  $a Agenda.
	 * @param string $k Key.
	 * @return int Index or -1.
	 */
	private static function find( array $a, $k ) {
		foreach ( $a['items'] as $i => $it ) {
			if ( $it['k'] === $k ) {
				return $i;
			}
		}
		return -1;
	}

	/**
	 * Standing items for a new agenda (generic governance order; edit freely).
	 *
	 * @param string $grp Meeting group.
	 * @return array
	 */
	public static function standard( $grp ) {
		$chair = __( 'Chair', 'bdaci-portal-access' );
		$all   = __( 'All', 'bdaci-portal-access' );
		$x     = static function ( $t, $who = '', $type = '', $auto = '', $sub = 0, $note = '' ) {
			return array( 't' => $t, 'who' => $who, 'type' => $type, 'auto' => $auto, 'sub' => $sub, 'note' => $note );
		};
		$items = array(
			$x( __( 'Welcome and call to order', 'bdaci-portal-access' ), $chair ),
			$x( __( 'Declarations of conflict of interest', 'bdaci-portal-access' ), $all, '', 'conflicts' ),
			$x( __( 'Approval of agenda (including consent agenda)', 'bdaci-portal-access' ), $all, 'decision', 'consent', 0, __( 'Please say which consent agenda items you wish to speak to or ask questions on. They will be pulled from the consent agenda for discussion.', 'bdaci-portal-access' ) ),
			$x( __( 'Approval of the previous minutes', 'bdaci-portal-access' ), $all, 'decision' ),
			$x( __( 'Business arising from the previous minutes', 'bdaci-portal-access' ), '', 'discussion', 'arising' ),
			$x( __( 'Correspondence', 'bdaci-portal-access' ), $chair, 'info' ),
		);
		if ( 'board' === $grp ) {
			$items[] = $x( __( 'Consent agenda', 'bdaci-portal-access' ), '', 'info' );
			foreach ( array( __( 'Finance Committee', 'bdaci-portal-access' ), __( 'Education Committee', 'bdaci-portal-access' ), __( 'Executive Director\'s report', 'bdaci-portal-access' ) ) as $t ) {
				$items[] = $x( $t, '', 'info', '', 1 );
			}
		}
		$items[] = $x( __( 'New business', 'bdaci-portal-access' ), '', 'discussion' );
		$items[] = $x( __( 'In camera (legal, property, personnel, when required) and adjournment', 'bdaci-portal-access' ), $chair, 'decision' );
		return array_map( array( __CLASS__, 'clean_item' ), $items );
	}

	/**
	 * Last earlier meeting of the same group that has an agenda.
	 *
	 * @param object $m Meeting.
	 * @return object|null
	 */
	public static function previous( $m ) {
		foreach ( array_reverse( BDACI_PA_Meetings::all() ) as $x ) {
			if ( $x->grp === $m->grp && $x->starts_at < $m->starts_at && (int) $x->id !== (int) $m->id && self::get( $x )['items'] ) {
				return $x;
			}
		}
		return null;
	}

	/**
	 * Copy items from another agenda: no minutes, workplan outcomes kept so they can be updated.
	 *
	 * @param array $items Items.
	 * @return array
	 */
	private static function copy_items( array $items ) {
		return array_map(
			static function ( $it ) {
				$it['k']   = self::key();
				$it['min'] = '';
				return $it;
			},
			$items
		);
	}

	/**
	 * Turn pasted agenda text (from Word or a PDF) into items.
	 * "9. Consent agenda" starts an item; a lower number after it ("1. Finance") is a sub-item;
	 * "a)" / "i." are sub-items; "•" / "-" lines and other text go into the item's notes.
	 * Two or more spaces or a tab between the title and a name: the name is the presenter.
	 *
	 * @param string $text Text.
	 * @return array Items.
	 */
	public static function parse( $text ) {
		$items = array();
		$top   = 0;
		$cur   = -1;
		$lines = preg_split( '/\r\n|\r|\n/', (string) $text );
		foreach ( $lines as $raw ) {
			$line = rtrim( str_replace( "\xc2\xa0", ' ', $raw ) );
			if ( '' === trim( $line ) ) {
				if ( $cur >= 0 && '' !== $items[ $cur ]['note'] ) {
					$items[ $cur ]['note'] .= "\n";
				}
				continue;
			}
			$indent = strlen( $line ) - strlen( ltrim( $line ) );
			$t      = trim( $line );
			$sub    = null;
			$num    = 0;
			if ( preg_match( '/^(\d{1,2})(?:\.\d+)?[\.\):]?\s+(\S.*)$/u', $t, $mm ) ) {
				$num  = (int) $mm[1];
				$rest = $mm[2];
				$sub  = ( $top && ( $num < $top || $indent >= 4 ) );
			} elseif ( preg_match( '/^(?:[a-hj-z]|i{1,3}|iv|v|vi{0,3})[\.\)]\s+(\S.*)$/u', $t, $mm ) && $top ) {
				$rest = $mm[1];
				$sub  = true;
			}
			if ( null !== $sub ) {
				$parts = preg_split( '/\t+|\s{2,}/u', $rest, 2 );
				$title = trim( $parts[0] );
				$who   = isset( $parts[1] ) ? trim( $parts[1] ) : '';
				$extra = '';
				if ( '' !== $who && ! self::looks_like_names( $who ) ) { // "No update", "Written report provided": notes, not a presenter.
					$extra = $who;
					$who   = '';
				}
				if ( ! $sub ) {
					$top = $num;
				}
				$lc   = strtolower( $title );
				$auto = '';
				if ( ! $sub && false !== strpos( $lc, 'conflict' ) ) {
					$auto = 'conflicts';
				} elseif ( ! $sub && false !== strpos( $lc, 'business arising' ) ) {
					$auto = 'arising';
				} elseif ( ! $sub && false !== strpos( $lc, 'approval of agenda' ) || ( ! $sub && false !== strpos( $lc, 'approval of the agenda' ) ) ) {
					$auto = 'consent';
				}
				$type    = ( false !== strpos( $lc, 'approv' ) || false !== strpos( $lc, 'adjourn' ) ) ? 'decision' : '';
				$items[] = array(
					't'    => $title,
					'who'  => $who,
					'type' => $type,
					'note' => $extra,
					'sub'  => $sub ? 1 : 0,
					'auto' => $auto,
				);
				$cur     = count( $items ) - 1;
				continue;
			}
			if ( $cur < 0 ) {
				continue; // Headings before the first item (title, date) are skipped.
			}
			$t = preg_replace( '/^[•▪◦●\*\-–]\s*/u', '- ', $t );
			$items[ $cur ]['note'] = ltrim( $items[ $cur ]['note'] . ( '' !== $items[ $cur ]['note'] && "\n" !== substr( $items[ $cur ]['note'], -1 ) ? "\n" : '' ) . $t );
		}
		foreach ( $items as &$it ) {
			$it['note'] = trim( preg_replace( "/\n{3,}/", "\n\n", $it['note'] ) );
		}
		unset( $it );
		return array_map( array( __CLASS__, 'clean_item' ), $items );
	}

	/**
	 * Whether text looks like names ("Chair", "All", "Sam and Alex", "Treasurer – Pat"):
	 * short, and every word capitalised apart from little joining words.
	 *
	 * @param string $s Text.
	 * @return bool
	 */
	public static function looks_like_names( $s ) {
		$words = preg_split( '/[\s,\/]+/u', trim( $s ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! $words || count( $words ) > 8 || mb_strlen( $s ) > 80 ) {
			return false;
		}
		foreach ( $words as $w ) {
			if ( in_array( strtolower( $w ), array( 'and', '&', 'or', 'of', 'the', 'de', 'van', '-', '–', '—' ), true ) ) {
				continue;
			}
			$c = mb_substr( $w, 0, 1 );
			if ( mb_strtoupper( $c ) === $c && mb_strtolower( $c ) !== $c ) {
				continue;
			}
			return false;
		}
		return strtolower( trim( $s ) ) !== 'none' && ! preg_match( '/^(no|none|tbd|n\/a)\b/i', trim( $s ) );
	}

	/* ---------------------------------------------------------------------
	 * What goes into the documents
	 * ------------------------------------------------------------------ */

	/**
	 * Motions of the meeting, by agenda item key ('' = not under an item).
	 *
	 * @param object $m Meeting.
	 * @param array  $a Agenda.
	 * @return array
	 */
	private static function motions_by_item( $m, array $a ) {
		$keys = array_column( $a['items'], 'k' );
		$out  = array();
		foreach ( BDACI_PA_Records::items( $m->id, 'motion' ) as $mo ) {
			$k           = in_array( (string) $mo->agenda_key, $keys, true ) ? (string) $mo->agenda_key : '';
			$out[ $k ][] = $mo;
		}
		return $out;
	}

	/**
	 * "Monday October 26th, 2026".
	 *
	 * @param object $m Meeting.
	 * @return string
	 */
	public static function long_date( $m ) {
		return date_i18n( 'l F jS, Y', strtotime( $m->starts_at ) );
	}

	/**
	 * "6:00 pm Zoom".
	 *
	 * @param object $m Meeting.
	 * @return string
	 */
	public static function where_when( $m ) {
		$where = trim( (string) $m->location );
		if ( '' === $where && $m->video_url ) {
			$where = __( 'Video call', 'bdaci-portal-access' );
		}
		return trim( date_i18n( 'g:i a', strtotime( $m->starts_at ) ) . ' ' . $where );
	}

	/**
	 * Document heading: "Board Meeting DRAFT MINUTES".
	 *
	 * @param object $m     Meeting.
	 * @param string $kind  agenda|minutes.
	 * @param bool   $draft Draft?
	 * @return string
	 */
	public static function heading( $m, $kind, $draft ) {
		$g    = BDACI_PA_Meetings::groups()[ $m->grp ] ?? BDACI_PA_Meetings::groups()['other'];
		$name = 'other' === $m->grp ? $m->title : $g[0] . ' ' . __( 'Meeting', 'bdaci-portal-access' );
		if ( 'agenda' === $kind ) {
			$what = $draft ? __( 'DRAFT AGENDA', 'bdaci-portal-access' ) : __( 'AGENDA', 'bdaci-portal-access' );
		} else {
			$what = $draft ? __( 'DRAFT MINUTES', 'bdaci-portal-access' ) : __( 'MINUTES', 'bdaci-portal-access' );
		}
		return $name . ' ' . $what;
	}

	/**
	 * Paragraph list for a block of text: [text, style, indent, bullet].
	 * "- " / "• " lines are bullets; a line wrapped in **…** is bold.
	 *
	 * @param string $text  Text.
	 * @param string $style Base style.
	 * @return array
	 */
	private static function paras( $text, $style = '' ) {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			$t = trim( $line );
			if ( '' === $t ) {
				$out[] = array( '', $style, 0, '' );
				continue;
			}
			$st = $style;
			if ( preg_match( '/^\*\*(.+)\*\*$/u', $t, $mm ) ) {
				$t  = $mm[1];
				$st = 'B';
			}
			if ( preg_match( '/^[-•\*]\s+(.*)$/u', $t, $mm ) ) {
				$out[] = array( $mm[1], $st, 6, '•' );
			} else {
				$out[] = array( $t, $st, 0, '' );
			}
		}
		while ( $out && '' === $out[ count( $out ) - 1 ][0] ) {
			array_pop( $out );
		}
		return $out;
	}

	/**
	 * Motion lines for the minutes.
	 *
	 * @param object $mo Motion.
	 * @return array paras
	 */
	private static function motion_paras( $mo ) {
		$p = array( array( $mo->body, 'B', 0, '' ) );
		if ( '' !== $mo->who ) {
			/* translators: %s: name */
			$p[] = array( sprintf( __( 'Moved by: %s', 'bdaci-portal-access' ), $mo->who ), '', 0, '' );
		}
		if ( '' !== $mo->who2 ) {
			/* translators: %s: name */
			$p[] = array( sprintf( __( 'Second by: %s', 'bdaci-portal-access' ), $mo->who2 ), '', 0, '' );
		}
		$p[] = array( BDACI_PA_Records::results()[ $mo->status ] ?? $mo->status, '', 0, '' );
		return $p;
	}

	/**
	 * Rows of the document: each row is [num, title paras, who, detail paras, wide, workplan rows].
	 *
	 * @param object $m    Meeting.
	 * @param string $kind agenda|minutes.
	 * @return array
	 */
	public static function rows( $m, $kind ) {
		$a    = self::get( $m );
		$nums = self::numbers( $a['items'] );
		$mot  = 'minutes' === $kind ? self::motions_by_item( $m, $a ) : array();
		$rows = array();
		$prev = null;
		foreach ( $a['items'] as $i => $it ) {
			$d = array();
			if ( 'agenda' === $kind ) {
				if ( $it['type'] && 'decision' !== $it['type'] ) {
					$d[] = array( self::types()[ $it['type'] ], 'I', 0, '' );
				}
				$d = array_merge( $d, self::paras( $it['note'] ) );
			} else {
				$d = self::paras( $it['min'] );
			}
			// Filled in by the portal.
			if ( 'consent' === $it['auto'] ) {
				$pulls = BDACI_PA_Records::items( $m->id, 'pull' );
				if ( 'agenda' === $kind ) {
					$d[] = array( '', '', 0, '' );
					$d[] = array( __( 'Agreement to pull the following from the consent agenda for discussion:', 'bdaci-portal-access' ), '', 0, '' );
					foreach ( $pulls as $p ) {
						$d[] = array( $p->body, '', 6, '•' );
					}
					if ( ! $pulls ) {
						$d[] = array( '', '', 6, '•' );
					}
				} elseif ( $pulls ) {
					array_unshift( $d, array( __( 'Pulled from the consent agenda for discussion:', 'bdaci-portal-access' ), '', 0, '' ) );
					$at = 1;
					foreach ( $pulls as $p ) {
						array_splice( $d, $at++, 0, array( array( $p->body . ' (' . $p->who . ')', '', 6, '•' ) ) );
					}
				} else {
					array_unshift( $d, array( __( 'No items from the consent agenda were pulled for questions or discussion.', 'bdaci-portal-access' ), '', 0, '' ) );
				}
			} elseif ( 'conflicts' === $it['auto'] && 'minutes' === $kind ) {
				$c = BDACI_PA_Records::items( $m->id, 'conflict' );
				foreach ( array_reverse( $c ) as $x ) {
					array_unshift( $d, array( $x->who . ': ' . $x->body, '', 6, '•' ) );
				}
				if ( ! $c && ! $d ) {
					$d[] = array( __( 'None noted', 'bdaci-portal-access' ), '', 0, '' );
				}
			} elseif ( 'arising' === $it['auto'] ) {
				foreach ( BDACI_PA_Records::arising( $m ) as $pair ) {
					list( $ai, $raised ) = $pair;
					$d[]  = array( '', '', 0, '' );
					$meta = array_filter( array( $ai->who, '' !== $ai->due ? sprintf( /* translators: %s: when */ __( 'When: %s', 'bdaci-portal-access' ), $ai->due ) : '', $raised ? sprintf( /* translators: %s: date */ __( 'raised %s', 'bdaci-portal-access' ), date_i18n( 'F Y', strtotime( $raised->starts_at ) ) ) : '' ) );
					$d[]  = array( $ai->body . ( $meta ? ' (' . implode( ', ', $meta ) . ')' : '' ), '', 6, '•' );
					foreach ( BDACI_PA_Records::updates( $ai ) as $u ) {
						$here = (int) ( $u[0] ?? 0 ) === (int) $m->id;
						if ( $here && 'agenda' === $kind ) {
							continue;
						}
						$d[] = array( ( $here ? __( 'Update:', 'bdaci-portal-access' ) : date_i18n( 'F Y', strtotime( (string) ( $u[1] ?? '' ) ) ) . ':' ) . ' ' . ( $u[2] ?? '' ), $here ? 'B' : '', 6, '' );
					}
					if ( 'minutes' === $kind && 'done' === $ai->status && (int) $ai->ref_id === (int) $m->id ) {
						$d[] = array( __( 'Done.', 'bdaci-portal-access' ), 'B', 6, '' );
					}
				}
			}
			if ( 'agenda' === $kind && 'decision' === $it['type'] ) {
				$d[] = array( '', '', 0, '' );
				foreach ( array( __( 'Motion to approve moved by:', 'bdaci-portal-access' ), __( 'Second by:', 'bdaci-portal-access' ), __( 'All in favour?', 'bdaci-portal-access' ), __( 'Carried: Yes or no?', 'bdaci-portal-access' ) ) as $l ) {
					$d[] = array( $l, '', 0, '' );
				}
			}
			foreach ( $mot[ $it['k'] ] ?? array() as $mo ) {
				if ( $d ) {
					$d[] = array( '', '', 0, '' );
				}
				$d = array_merge( $d, self::motion_paras( $mo ) );
			}
			while ( $d && '' === $d[0][0] && '' === $d[0][3] ) {
				array_shift( $d );
			}
			$len  = 0;
			foreach ( $d as $p ) {
				$len += mb_strlen( $p[0] ) + 20;
			}
			$wide   = $len > 420 || 'arising' === $it['auto'];
			$rows[] = array( $nums[ $it['k'] ], $it['t'], $it['who'], $d, $wide, $it['wp'], (bool) $it['sub'], $kind );
			$prev   = $it;
		}
		if ( 'minutes' === $kind ) {
			$loose = $mot[''] ?? array();
			if ( $loose ) {
				$d = array();
				foreach ( $loose as $mo ) {
					if ( $d ) {
						$d[] = array( '', '', 0, '' );
					}
					$d = array_merge( $d, self::motion_paras( $mo ) );
				}
				$rows[] = array( '', __( 'Other motions', 'bdaci-portal-access' ), '', $d, false, array(), false, $kind );
			}
		}
		return $rows;
	}

	/* ---------------------------------------------------------------------
	 * PDF
	 * ------------------------------------------------------------------ */

	/**
	 * Make the PDF.
	 *
	 * @param object $m     Meeting.
	 * @param string $kind  agenda|minutes.
	 * @param bool   $draft Draft label.
	 * @return string PDF bytes.
	 */
	public static function pdf( $m, $kind, $draft ) {
		if ( ! class_exists( 'BDACI_PA_Agenda_PDF', false ) ) {
			require_once BDACI_PA_DIR . 'includes/class-bdaci-pa-agenda-pdf.php';
		}
		$pdf = new BDACI_PA_Agenda_PDF( self::heading( $m, $kind, $draft ), self::long_date( $m ), self::where_when( $m ), $draft );
		$pdf->SetTitle( self::heading( $m, $kind, $draft ) . ' ' . self::long_date( $m ), true );
		$pdf->AddPage();
		if ( 'minutes' === $kind ) {
			$pdf->attendance( self::attendance_rows( $m ) );
		}
		$rows = self::rows( $m, $kind );
		if ( 'agenda' === $kind ) {
			$pdf->table_head( array( '', __( 'ITEM', 'bdaci-portal-access' ), __( 'PRESENTED BY', 'bdaci-portal-access' ), __( 'INFO / DISCUSSION / DECISION', 'bdaci-portal-access' ) ), true );
		} else {
			$pdf->table_head( array( '', __( 'ITEM', 'bdaci-portal-access' ), __( 'MINUTES', 'bdaci-portal-access' ) ), false );
		}
		foreach ( $rows as $r ) {
			$pdf->item_row( $r, 'agenda' === $kind );
		}
		if ( ! $rows ) {
			$pdf->note( __( 'No agenda items yet.', 'bdaci-portal-access' ) );
		}
		$acts = 'minutes' === $kind ? self::action_rows( $m ) : array();
		if ( $acts ) {
			$pdf->subhead( __( 'Action items', 'bdaci-portal-access' ) );
			$pdf->grid( array( __( 'Task', 'bdaci-portal-access' ), __( 'Who', 'bdaci-portal-access' ), __( 'When', 'bdaci-portal-access' ), __( 'Status', 'bdaci-portal-access' ) ), array( 0.5, 0.2, 0.15, 0.15 ), $acts );
		}
		$next = self::next_lines( $m );
		if ( $next ) {
			$pdf->subhead( __( 'Next meetings:', 'bdaci-portal-access' ) );
			foreach ( $next as $n => $l ) {
				$pdf->note( ( $n + 1 ) . '. ' . $l, 6 );
			}
		}
		return $pdf->Output( 'S' );
	}

	/**
	 * Attendance lines for the minutes: label => names.
	 *
	 * @param object $m Meeting.
	 * @return array
	 */
	public static function attendance_rows( $m ) {
		$att  = BDACI_PA_Records::attendance( $m );
		$name = static function ( $ids ) {
			$n = array();
			foreach ( $ids as $id ) {
				$u = get_userdata( (int) $id );
				if ( $u ) {
					$n[] = $u->display_name;
				}
			}
			sort( $n, SORT_FLAG_CASE | SORT_STRING );
			return $n;
		};
		return array_filter(
			array(
				__( 'Present', 'bdaci-portal-access' ) => self::join( $name( $att['present'] ) ),
				__( 'Regrets', 'bdaci-portal-access' ) => self::join( $name( $att['regrets'] ) ),
				__( 'Staff', 'bdaci-portal-access' )   => $att['staff'],
				__( 'Guests', 'bdaci-portal-access' )  => $att['guests'],
			),
			'strlen'
		);
	}

	/**
	 * Action items raised at the meeting, as table rows.
	 *
	 * @param object $m Meeting.
	 * @return array
	 */
	public static function action_rows( $m ) {
		$out = array();
		foreach ( BDACI_PA_Records::items( $m->id, 'action' ) as $x ) {
			$out[] = array( $x->body, $x->who, $x->due, BDACI_PA_Records::statuses()[ $x->status ] ?? $x->status );
		}
		return $out;
	}

	/**
	 * "Next meetings" lines.
	 *
	 * @param object $m Meeting.
	 * @return string[]
	 */
	public static function next_lines( $m ) {
		return array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', self::get( $m )['next'] ) ), 'strlen' ) );
	}

	/**
	 * Make the Word version (.docx) of the agenda or minutes.
	 *
	 * @param object $m     Meeting.
	 * @param string $kind  agenda|minutes.
	 * @param bool   $draft Draft label.
	 * @return string|WP_Error File bytes.
	 */
	public static function docx( $m, $kind, $draft ) {
		if ( ! class_exists( 'BDACI_PA_Agenda_Docx', false ) ) {
			require_once BDACI_PA_DIR . 'includes/class-bdaci-pa-agenda-docx.php';
		}
		return BDACI_PA_Agenda_Docx::make( $m, $kind, $draft );
	}

	/**
	 * "A, B, and C".
	 *
	 * @param array $n Names.
	 * @return string
	 */
	private static function join( array $n ) {
		if ( count( $n ) < 3 ) {
			return implode( ' ' . __( 'and', 'bdaci-portal-access' ) . ' ', $n );
		}
		$last = array_pop( $n );
		return implode( ', ', $n ) . ', ' . __( 'and', 'bdaci-portal-access' ) . ' ' . $last;
	}

	/**
	 * File name for a made document.
	 *
	 * @param object $m    Meeting.
	 * @param string $kind agenda|minutes.
	 * @return string
	 */
	private static function file_name( $m, $kind ) {
		return sanitize_file_name( strtolower( ( BDACI_PA_Meetings::groups()[ $m->grp ][0] ?? 'meeting' ) . '-' . $kind . '-' . substr( $m->starts_at, 0, 10 ) ) ) . '.pdf';
	}

	/**
	 * Document title for a made document.
	 *
	 * @param object $m     Meeting.
	 * @param string $kind  agenda|minutes.
	 * @param bool   $draft Draft.
	 * @return string
	 */
	private static function doc_title( $m, $kind, $draft ) {
		$label = 'agenda' === $kind ? __( 'Agenda', 'bdaci-portal-access' ) : ( $draft ? __( 'Draft Minutes', 'bdaci-portal-access' ) : __( 'Minutes', 'bdaci-portal-access' ) );
		/* translators: 1: meeting title, 2: Agenda/Minutes, 3: date */
		return sprintf( __( '%1$s %2$s, %3$s', 'bdaci-portal-access' ), $m->title, $label, BDACI_PA_Meetings::fmt_short( $m->starts_at ) );
	}

	/**
	 * Whether a document was made by the portal for this meeting and kind.
	 *
	 * @param int    $doc_id Document.
	 * @param object $m      Meeting.
	 * @param string $kind   agenda|minutes.
	 * @return bool
	 */
	public static function is_made( $doc_id, $m, $kind ) {
		return $doc_id && get_post_meta( (int) $doc_id, self::META_GEN, true ) === (int) $m->id . ':' . $kind;
	}

	/**
	 * Make the document and file it with the meeting. A document the portal made before is
	 * replaced in place (same document, so links and sign-off requests stay); an uploaded one
	 * stays in Documents and the meeting points to the new one.
	 *
	 * @param object $m    Meeting.
	 * @param string $kind agenda|minutes.
	 * @return int|WP_Error Document ID.
	 */
	public static function file( $m, $kind ) {
		global $wpdb;
		$field = 'agenda' === $kind ? 'agenda_id' : 'minutes_id';
		$cur   = (int) $m->$field;
		$made  = self::is_made( $cur, $m, $kind ) && get_post( $cur ) && get_attached_file( $cur );
		$draft = 'minutes' === $kind ? ( $made ? BDACI_PA_Records::is_draft( $cur ) : true ) : false;
		$bytes = self::pdf( $m, $kind, $draft );
		if ( $made ) {
			file_put_contents( get_attached_file( $cur ), $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			wp_update_post( array( 'ID' => $cur, 'post_title' => self::doc_title( $m, $kind, $draft ) ) );
			BDACI_PA_Log::add( 'document_remade', '', get_current_user_id(), get_the_title( $cur ) );
			return $cur;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = wp_tempnam( 'bdaci-' . $kind );
		file_put_contents( $tmp, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$level = BDACI_PA_Meetings::groups()[ $m->grp ][2] ?? 'board';
		$id    = BDACI_PA_Documents::sideload( $tmp, self::file_name( $m, $kind ), self::doc_title( $m, $kind, $draft ), $level );
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			return $id;
		}
		update_post_meta( $id, self::META_GEN, (int) $m->id . ':' . $kind );
		BDACI_PA_Sections::set_doc_sections( $id, array( $kind ) );
		update_post_meta( $id, BDACI_PA_Sections::META_DATE, substr( $m->starts_at, 0, 10 ) );
		$wpdb->update( BDACI_PA_Meetings::table(), array( $field => (int) $id ), array( 'id' => (int) $m->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$m->$field = (int) $id;
		if ( 'minutes' === $kind ) {
			BDACI_PA_Records::set_draft( $id, true );
		}
		BDACI_PA_Log::add( 'document_made', '', get_current_user_id(), get_the_title( $id ) . ' (' . $level . ')' );
		return (int) $id;
	}

	/**
	 * When minutes the portal made are approved (or go back to draft), make them again with the
	 * right heading and title.
	 *
	 * @param int $doc_id Document.
	 */
	public static function refresh( $doc_id ) {
		$g = (string) get_post_meta( (int) $doc_id, self::META_GEN, true );
		if ( ! preg_match( '/^(\d+):minutes$/', $g, $mm ) ) {
			return;
		}
		$m = BDACI_PA_Meetings::get( (int) $mm[1] );
		if ( ! $m || (int) $m->minutes_id !== (int) $doc_id || ! get_attached_file( $doc_id ) ) {
			return;
		}
		$draft = BDACI_PA_Records::is_draft( $doc_id );
		file_put_contents( get_attached_file( $doc_id ), self::pdf( $m, 'minutes', $draft ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		wp_update_post( array( 'ID' => (int) $doc_id, 'post_title' => self::doc_title( $m, 'minutes', $draft ) ) );
	}

	/* ---------------------------------------------------------------------
	 * Admin: the Agenda & minutes panel on the meeting record
	 * ------------------------------------------------------------------ */

	/**
	 * Item fields (used in the add and edit pop-ups).
	 *
	 * @param object $m  Meeting.
	 * @param array  $it Item (empty for new).
	 * @param string $p  Id prefix.
	 * @param bool   $first Is it the first item.
	 * @return string
	 */
	private static function item_fields( $m, array $it, $p, $first ) {
		$it   = $it + array( 't' => '', 'who' => '', 'type' => '', 'note' => '', 'sub' => 0, 'auto' => '', 'wp' => array() );
		$dl   = 'rec-people-' . (int) $m->id;
		$type = '';
		foreach ( self::types() as $k => $l ) {
			$type .= '<option value="' . esc_attr( $k ) . '"' . selected( $it['type'], $k, false ) . '>' . self::e( $l ) . '</option>';
		}
		$auto = '';
		foreach ( self::autos() as $k => $l ) {
			$auto .= '<option value="' . esc_attr( $k ) . '"' . selected( $it['auto'], $k, false ) . '>' . self::e( $l ) . '</option>';
		}
		$wp   = '';
		$rows = $it['wp'];
		$n    = max( 3, count( $rows ) + 2 );
		for ( $i = 0; $i < $n; $i++ ) {
			$r   = $rows[ $i ] ?? array( '', '', '', '', '' );
			$wp .= '<tr>';
			foreach ( array( 0, 1, 2, 3, 4 ) as $c ) {
				$wp .= '<td><textarea name="wp[' . $i . '][' . $c . ']" rows="2" aria-label="' . esc_attr( self::wp_cols()[ $c ] . ' ' . ( $i + 1 ) ) . '">' . esc_textarea( $r[ $c ] ) . '</textarea></td>';
			}
			$wp .= '</tr>';
		}
		$head = '';
		foreach ( self::wp_cols() as $c ) {
			$head .= '<th>' . self::e( $c ) . '</th>';
		}
		return '<div class="field"><label for="' . $p . '-t">' . esc_html__( 'Item', 'bdaci-portal-access' ) . '</label><input id="' . $p . '-t" name="t" required maxlength="300" value="' . esc_attr( $it['t'] ) . '" placeholder="' . esc_attr__( 'e.g. Approval of the previous minutes', 'bdaci-portal-access' ) . '"></div>' .
			'<div class="grid3" style="align-items:start"><div class="field"><label for="' . $p . '-who">' . esc_html__( 'Presented by', 'bdaci-portal-access' ) . '</label><input id="' . $p . '-who" name="who" maxlength="190" list="' . esc_attr( $dl ) . '" value="' . esc_attr( $it['who'] ) . '" placeholder="' . esc_attr__( 'e.g. Chair, All', 'bdaci-portal-access' ) . '"></div>' .
			'<div class="field"><label for="' . $p . '-type">' . esc_html__( 'Info, discussion or decision', 'bdaci-portal-access' ) . '</label><select id="' . $p . '-type" name="type">' . $type . '</select><span class="small muted">' . esc_html__( 'Decision adds "Motion to approve moved by / Second by / Carried" lines to the agenda.', 'bdaci-portal-access' ) . '</span></div>' .
			'<div class="field"><span class="lbl">' . esc_html__( 'Place', 'bdaci-portal-access' ) . '</span><label class="check" style="font-weight:400"><input type="checkbox" name="sub" value="1"' . checked( $it['sub'], 1, false ) . ( $first ? ' disabled' : '' ) . '> ' . esc_html__( 'Sub-item of the item above (numbered 9.1, 9.2…), e.g. a consent agenda report', 'bdaci-portal-access' ) . '</label></div></div>' .
			'<div class="field"><label for="' . $p . '-note">' . esc_html__( 'Agenda notes', 'bdaci-portal-access' ) . '</label><textarea id="' . $p . '-note" name="note" rows="4" maxlength="8000" placeholder="' . esc_attr__( 'What members should know or read first. Start a line with - for a bullet.', 'bdaci-portal-access' ) . '">' . esc_textarea( $it['note'] ) . '</textarea></div>' .
			'<div class="field"><label for="' . $p . '-auto">' . esc_html__( 'The portal fills in', 'bdaci-portal-access' ) . '</label><select id="' . $p . '-auto" name="auto">' . $auto . '</select></div>' .
			'<details class="ag-wp"' . ( $rows ? ' open' : '' ) . '><summary>' . esc_html__( 'Workplan table under this item (optional)', 'bdaci-portal-access' ) . '</summary><p class="small muted" style="margin:6px 0">' . esc_html__( 'One row per task. Empty rows are left out. "Start from last meeting" copies the table so you only update the Outcome.', 'bdaci-portal-access' ) . '</p><div class="tablewrap"><table class="ag-wp-t"><thead><tr>' . $head . '</tr></thead><tbody>' . $wp . '</tbody></table></div></details>';
	}

	/**
	 * Workplan columns.
	 *
	 * @return array
	 */
	public static function wp_cols() {
		return array( __( 'Area', 'bdaci-portal-access' ), __( 'Task', 'bdaci-portal-access' ), __( 'Responsibility', 'bdaci-portal-access' ), __( 'Dates', 'bdaci-portal-access' ), __( 'Outcome', 'bdaci-portal-access' ) );
	}

	/**
	 * Form start (same handler as the rest of the record screen).
	 *
	 * @param object $m     Meeting.
	 * @param string $op    Operation.
	 * @param string $attrs Attributes.
	 * @return string
	 */
	private static function form_open( $m, $op, $attrs = '' ) {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" ' . $attrs . '><input type="hidden" name="action" value="bdaci_pa_record"><input type="hidden" name="op" value="' . esc_attr( $op ) . '"><input type="hidden" name="id" value="' . (int) $m->id . '">' . wp_nonce_field( 'bdaci_pa_record_' . (int) $m->id, '_wpnonce', true, false ) . BDACI_PA_Admin_Portal::front_field();
	}

	/**
	 * Footer buttons of a pop-up form.
	 *
	 * @param string $label Save label.
	 * @return string
	 */
	private static function foot( $label, $sticky = true ) {
		return '<div class="row-btns bp-modal-f"' . ( $sticky ? '' : ' style="position:static"' ) . '><button class="btn btn-primary">' . self::e( $label ) . '</button><button type="button" class="btn" data-close>' . esc_html__( 'Cancel', 'bdaci-portal-access' ) . '</button></div>';
	}

	/**
	 * Options for "which agenda item" selects.
	 *
	 * @param object $m   Meeting.
	 * @param string $sel Selected key.
	 * @return string
	 */
	public static function item_options( $m, $sel = '' ) {
		$a    = self::get( $m );
		$nums = self::numbers( $a['items'] );
		$o    = '<option value="">' . esc_html__( '— Not under an agenda item —', 'bdaci-portal-access' ) . '</option>';
		foreach ( $a['items'] as $it ) {
			$o .= '<option value="' . esc_attr( $it['k'] ) . '"' . selected( $sel, $it['k'], false ) . '>' . self::e( $nums[ $it['k'] ] . '. ' . mb_strimwidth( $it['t'], 0, 70, '…' ) ) . '</option>';
		}
		return $o;
	}

	/**
	 * The Agenda & minutes panel, plus its pop-ups (added to $modals).
	 *
	 * @param object $m      Meeting.
	 * @param string $modals Pop-ups (appended).
	 * @param string $motion_fields Motion form fields (without agenda item select), for "Add a motion under this item".
	 * @return string
	 */
	public static function panel( $m, &$modals, $motion_fields ) {
		$P     = 'BDACI_PA_Admin_Portal';
		$a     = self::get( $m );
		$nums  = self::numbers( $a['items'] );
		$mot   = self::motions_by_item( $m, $a );
		$list  = '';
		$count = count( $a['items'] );
		foreach ( $a['items'] as $i => $it ) {
			$k     = $it['k'];
			$pills = '';
			if ( $it['type'] ) {
				$pills .= ' <span class="pill pill-muted">' . self::e( self::types()[ $it['type'] ] ) . '</span>';
			}
			if ( $it['auto'] ) {
				$pills .= ' <span class="pill pill-board" title="' . esc_attr( self::autos()[ $it['auto'] ] ) . '">' . esc_html__( 'Filled in by the portal', 'bdaci-portal-access' ) . '</span>';
			}
			if ( $it['wp'] ) {
				/* translators: %d: rows */
				$pills .= ' <span class="pill pill-muted">' . self::e( sprintf( _n( 'Workplan: %d row', 'Workplan: %d rows', count( $it['wp'] ), 'bdaci-portal-access' ), count( $it['wp'] ) ) ) . '</span>';
			}
			$nm    = count( $mot[ $k ] ?? array() );
			$state = '' !== trim( $it['min'] ) ? '<span class="pill pill-ok">' . esc_html__( 'Minutes written', 'bdaci-portal-access' ) . '</span>' : '<span class="pill pill-muted">' . esc_html__( 'No minutes yet', 'bdaci-portal-access' ) . '</span>';
			if ( $nm ) {
				/* translators: %d: motions */
				$state .= ' <span class="pill pill-ok">' . self::e( sprintf( _n( '%d motion', '%d motions', $nm, 'bdaci-portal-access' ), $nm ) ) . '</span>';
			}
			$mv = static function ( $dir, $label, $sym, $off ) use ( $m, $k ) {
				return self::form_open( $m, 'ag_move', 'class="inline-form"' ) . '<input type="hidden" name="key" value="' . esc_attr( $k ) . '"><input type="hidden" name="dir" value="' . esc_attr( $dir ) . '"><button class="btn btn-sm ag-mv" title="' . esc_attr( $label ) . '" aria-label="' . esc_attr( $label ) . '"' . ( $off ? ' disabled' : '' ) . '>' . $sym . '</button></form>';
			};
			$list .= '<li class="ag-item' . ( $it['sub'] ? ' ag-sub' : '' ) . '" id="ag-' . esc_attr( $k ) . '"><span class="ag-num tabnum">' . self::e( $nums[ $k ] ) . '</span><div class="grow"><div class="ag-t"><b>' . self::e( $it['t'] ) . '</b>' . $pills . '</div><div class="ag-meta small">' . ( '' !== $it['who'] ? '<span class="muted">' . self::e( $it['who'] ) . '</span> ' : '' ) . $state . '</div></div><div class="row-btns ag-btns">' .
				$P::modal_btn( 'ag-m-min-' . $k, __( 'Minutes', 'bdaci-portal-access' ), 'btn-sm btn-primary' ) . $P::modal_btn( 'ag-m-edit-' . $k, __( 'Edit', 'bdaci-portal-access' ), 'btn-sm' ) .
				$mv( 'up', __( 'Move up', 'bdaci-portal-access' ), '↑', 0 === $i ) . $mv( 'down', __( 'Move down', 'bdaci-portal-access' ), '↓', $i === $count - 1 ) .
				self::form_open( $m, 'ag_del', 'class="inline-form" onsubmit="return confirm(\'' . esc_js( $it['sub'] ? __( 'Remove this agenda item?', 'bdaci-portal-access' ) : __( 'Remove this agenda item and its sub-items?', 'bdaci-portal-access' ) ) . '\')"' ) . '<input type="hidden" name="key" value="' . esc_attr( $k ) . '"><button class="btn btn-sm">' . esc_html__( 'Remove', 'bdaci-portal-access' ) . '</button></form></div></li>';

			// Edit pop-up.
			$modals .= $P::modal(
				'ag-m-edit-' . $k,
				/* translators: %s: item number */
				sprintf( __( 'Edit agenda item %s', 'bdaci-portal-access' ), $nums[ $k ] ),
				self::form_open( $m, 'ag_save', 'style="display:grid;gap:12px"' ) . '<input type="hidden" name="key" value="' . esc_attr( $k ) . '">' . self::item_fields( $m, $it, 'ag-e-' . $k, 0 === $i ) . self::foot( __( 'Save item', 'bdaci-portal-access' ) ) . '</form>'
			);
			// Minutes pop-up.
			$mlist = '';
			foreach ( $mot[ $k ] ?? array() as $mo ) {
				$mlist .= '<li><span class="pill ' . ( 'carried' === $mo->status ? 'pill-ok' : 'pill-muted' ) . '">' . self::e( BDACI_PA_Records::results()[ $mo->status ] ?? $mo->status ) . '</span><div class="grow"><b>' . self::e( $mo->body ) . '</b><span class="muted small">' . self::e( trim( ( '' !== $mo->who ? sprintf( /* translators: %s: name */ __( 'Moved by %s', 'bdaci-portal-access' ), $mo->who ) : '' ) . ( '' !== $mo->who2 ? ' · ' . sprintf( /* translators: %s: name */ __( 'Seconded by %s', 'bdaci-portal-access' ), $mo->who2 ) : '' ), ' ·' ) ) . '</span></div></li>';
			}
			$auto_note = '';
			if ( 'consent' === $it['auto'] ) {
				$auto_note = __( 'The minutes say which consent items were pulled for discussion (or that none were) from what members sent in. Add the motion to approve the agenda below.', 'bdaci-portal-access' );
			} elseif ( 'conflicts' === $it['auto'] ) {
				$auto_note = __( 'Declarations members sent in are listed in the minutes. With none and nothing written here, the minutes say "None noted".', 'bdaci-portal-access' );
			} elseif ( 'arising' === $it['auto'] ) {
				$auto_note = __( 'Open action items from earlier meetings are listed with the updates you add under Business arising on this page.', 'bdaci-portal-access' );
			}
			$modals .= $P::modal(
				'ag-m-min-' . $k,
				/* translators: 1: number, 2: item */
				sprintf( __( 'Minutes for %1$s. %2$s', 'bdaci-portal-access' ), $nums[ $k ], mb_strimwidth( $it['t'], 0, 60, '…' ) ),
				( '' !== $it['note'] ? '<details class="ag-agnote"><summary>' . esc_html__( 'What the agenda says', 'bdaci-portal-access' ) . '</summary><p class="small" style="white-space:pre-line;margin:6px 0 0">' . self::e( $it['note'] ) . '</p></details>' : '' ) .
				( $auto_note ? '<p class="small muted" style="margin:0 0 10px">' . self::e( $auto_note ) . '</p>' : '' ) .
				self::form_open( $m, 'ag_min', 'style="display:grid;gap:12px"' ) . '<input type="hidden" name="key" value="' . esc_attr( $k ) . '"><div class="field"><label for="ag-min-' . esc_attr( $k ) . '">' . esc_html__( 'What was said or decided', 'bdaci-portal-access' ) . '</label><textarea id="ag-min-' . esc_attr( $k ) . '" name="min" rows="9" maxlength="20000" placeholder="' . esc_attr__( 'e.g. The Chair welcomed the Board and called the meeting to order at 6:05 pm. Start a line with - for a bullet, wrap a line in **…** to make it a bold heading.', 'bdaci-portal-access' ) . '">' . esc_textarea( $it['min'] ) . '</textarea></div>' . self::foot( __( 'Save minutes', 'bdaci-portal-access' ), false ) . '</form>' .
				'<h3 style="margin:16px 0 6px">' . esc_html__( 'Motions under this item', 'bdaci-portal-access' ) . '</h3>' . ( $mlist ? '<ul class="list">' . $mlist . '</ul>' : '<p class="muted small">' . esc_html__( 'None yet.', 'bdaci-portal-access' ) . '</p>' ) .
				'<details class="ag-addmot"><summary>' . esc_html__( '+ Add a motion under this item', 'bdaci-portal-access' ) . '</summary>' . self::form_open( $m, 'motion_add', 'style="display:grid;gap:12px;margin:10px 0 16px"' ) . '<input type="hidden" name="agenda_key" value="' . esc_attr( $k ) . '">' . str_replace( 'id="rec-', 'id="ag-' . esc_attr( $k ) . '-', str_replace( 'for="rec-', 'for="ag-' . esc_attr( $k ) . '-', $motion_fields ) ) . '<div class="row-btns"><button class="btn">' . esc_html__( 'Add motion', 'bdaci-portal-access' ) . '</button></div></form></details>'
			);
		}

		// Add, paste, start, next meetings.
		$modals .= $P::modal(
			'ag-m-add',
			__( 'Add an agenda item', 'bdaci-portal-access' ),
			self::form_open( $m, 'ag_save', 'style="display:grid;gap:12px"' ) . self::item_fields( $m, array(), 'ag-new', 0 === $count ) . self::foot( __( 'Add item', 'bdaci-portal-access' ) ) . '</form>'
		);
		$modals .= $P::modal(
			'ag-m-paste',
			__( 'Paste an agenda', 'bdaci-portal-access' ),
			self::form_open( $m, 'ag_paste', 'style="display:grid;gap:12px"' ) .
			'<p class="small muted" style="margin:0">' . esc_html__( 'Copy the agenda from Word or a PDF and paste it here. Each numbered line ("4. Approval of agenda") becomes an item; a lower number after it ("1. Finance" under "9. Consent agenda") or "a)" becomes a sub-item. Bullets and other lines go into the item\'s notes. A name after a tab or two spaces becomes "Presented by". Check the items after.', 'bdaci-portal-access' ) . '</p>' .
			'<div class="field"><label for="ag-paste">' . esc_html__( 'Agenda text', 'bdaci-portal-access' ) . '</label><textarea id="ag-paste" name="text" rows="14" maxlength="60000" required placeholder="' . esc_attr( "1. Welcome\tChair\n2. Declarations of conflict\tAll\n3. Approval of agenda\tAll\n4. Consent agenda\n   1. Finance Committee\n   2. Executive Director's report\n5. New business\n   - Community event update" ) . '"></textarea></div>' .
			( $count ? '<div class="field"><span class="lbl">' . esc_html__( 'The agenda already has items', 'bdaci-portal-access' ) . '</span><label class="check" style="font-weight:400"><input type="radio" name="mode" value="append" checked> ' . esc_html__( 'Add the pasted items at the end', 'bdaci-portal-access' ) . '</label><label class="check" style="font-weight:400"><input type="radio" name="mode" value="replace"> ' . esc_html__( 'Replace the items (minutes written so far are lost)', 'bdaci-portal-access' ) . '</label></div>' : '' ) .
			self::foot( __( 'Make the items', 'bdaci-portal-access' ) ) . '</form>'
		);
		$prev    = self::previous( $m );
		$modals .= $P::modal(
			'ag-m-next',
			__( 'Next meetings', 'bdaci-portal-access' ),
			self::form_open( $m, 'ag_next', 'style="display:grid;gap:12px"' ) . '<p class="small muted" style="margin:0">' . esc_html__( 'Listed at the end of the agenda and minutes, one per line.', 'bdaci-portal-access' ) . '</p><div class="field"><label for="ag-next">' . esc_html__( 'Next meetings', 'bdaci-portal-access' ) . '</label><textarea id="ag-next" name="next" rows="4" maxlength="2000">' . esc_textarea( '' !== $a['next'] ? $a['next'] : self::suggest_next( $m ) ) . '</textarea></div>' . self::foot( __( 'Save', 'bdaci-portal-access' ) ) . '</form>'
		);

		$start = '';
		if ( ! $count ) {
			$start = '<div class="ag-start"><p>' . esc_html__( 'No agenda yet. Start one:', 'bdaci-portal-access' ) . '</p><div class="row-btns">' .
				( $prev ? self::form_open( $m, 'ag_start', 'class="inline-form"' ) . '<input type="hidden" name="from" value="last"><button class="btn btn-primary">' . self::e( sprintf( /* translators: %s: date */ __( 'Start from last meeting (%s)', 'bdaci-portal-access' ), BDACI_PA_Meetings::fmt_short( $prev->starts_at ) ) ) . '</button></form>' : '' ) .
				self::form_open( $m, 'ag_start', 'class="inline-form"' ) . '<input type="hidden" name="from" value="standard"><button class="btn' . ( $prev ? '' : ' btn-primary' ) . '">' . esc_html__( 'Use the standard agenda', 'bdaci-portal-access' ) . '</button></form>' .
				$P::modal_btn( 'ag-m-paste', __( 'Paste an agenda', 'bdaci-portal-access' ) ) . $P::modal_btn( 'ag-m-add', __( '+ Add agenda item', 'bdaci-portal-access' ) ) . '</div></div>';
		}

		// Documents.
		$docs = '';
		foreach ( array( 'agenda' => array( 'agenda_id', __( 'Agenda', 'bdaci-portal-access' ) ), 'minutes' => array( 'minutes_id', __( 'Minutes', 'bdaci-portal-access' ) ) ) as $kind => $x ) {
			$cur  = (int) $m->{$x[0]};
			$made = self::is_made( $cur, $m, $kind ) && get_post( $cur );
			$what = $cur && get_post( $cur ) ? '<a href="' . esc_url( BDACI_PA_Documents::link( $cur ) ) . '" target="_blank" rel="noopener">' . self::e( get_the_title( $cur ) ) . '</a> ' . ( 'minutes' === $kind ? BDACI_PA_Records::pill( $cur ) : '' ) . ' <span class="muted small">' . ( $made ? esc_html__( 'made in the portal', 'bdaci-portal-access' ) : esc_html__( 'uploaded file', 'bdaci-portal-access' ) ) . '</span>' : '<span class="muted">' . esc_html__( 'None yet', 'bdaci-portal-access' ) . '</span>';
			if ( 'agenda' === $kind ) {
				$btn = $made ? __( 'Update the agenda PDF', 'bdaci-portal-access' ) : __( 'Create the agenda PDF', 'bdaci-portal-access' );
			} else {
				$btn = $made ? __( 'Update the minutes PDF', 'bdaci-portal-access' ) : __( 'Create the draft minutes PDF', 'bdaci-portal-access' );
			}
			$warn = ( $cur && ! $made && get_post( $cur ) ) ? ' onsubmit="return confirm(\'' . esc_js( __( 'This meeting already has an uploaded file. The new PDF will be linked to the meeting instead; the uploaded file stays in Documents. Continue?', 'bdaci-portal-access' ) ) . '\')"' : '';
			$docs .= '<div class="ag-doc"><div><b>' . self::e( $x[1] ) . '</b><div>' . $what . '</div></div><div class="row-btns">' .
				self::form_open( $m, 'ag_pdf', 'class="inline-form" target="_blank"' ) . '<input type="hidden" name="kind" value="' . esc_attr( $kind ) . '"><input type="hidden" name="mode" value="preview"><button class="btn btn-sm"' . ( $count ? '' : ' disabled' ) . '>' . esc_html__( 'Preview', 'bdaci-portal-access' ) . '</button></form>' .
				self::form_open( $m, 'ag_pdf', 'class="inline-form"' ) . '<input type="hidden" name="kind" value="' . esc_attr( $kind ) . '"><input type="hidden" name="mode" value="word"><button class="btn btn-sm" title="' . esc_attr__( 'Download a Word file with the same content, for last edits. Upload the edited file from the meeting form if you want members to see it.', 'bdaci-portal-access' ) . '"' . ( $count ? '' : ' disabled' ) . '>' . esc_html__( 'Download Word', 'bdaci-portal-access' ) . '</button></form>' .
				self::form_open( $m, 'ag_pdf', 'class="inline-form"' . $warn ) . '<input type="hidden" name="kind" value="' . esc_attr( $kind ) . '"><input type="hidden" name="mode" value="save"><button class="btn btn-sm btn-primary"' . ( $count ? '' : ' disabled' ) . '>' . self::e( $btn ) . '</button></form></div></div>';
		}

		return '<section class="panel" id="rec-agenda"><div class="panel-h"><div><h2>' . esc_html__( 'Agenda & minutes', 'bdaci-portal-access' ) . '</h2><p class="small muted" style="margin:4px 0 0">' . esc_html__( 'Build the agenda here, write the minutes against each item, then create the PDFs (or download them as Word files for last edits). The PDFs are filed with this meeting in the Agenda and Minutes sections, so members open them from the meeting in Calendar and Meetings. Minutes start as a draft and are made again without "DRAFT" once a motion approves them.', 'bdaci-portal-access' ) . '</p></div>' .
			( $count ? '<div class="row-btns">' . $P::modal_btn( 'ag-m-add', __( '+ Add agenda item', 'bdaci-portal-access' ), 'btn-sm btn-primary' ) . $P::modal_btn( 'ag-m-paste', __( 'Paste', 'bdaci-portal-access' ), 'btn-sm' ) . '</div>' : '' ) . '</div>' .
			( $count ? '<ol class="list ag-list">' . $list . '</ol>' : $start ) .
			'<div class="ag-next"><span><b>' . esc_html__( 'Next meetings', 'bdaci-portal-access' ) . ':</b> ' . self::e( '' !== trim( $a['next'] ) ? str_replace( "\n", ' · ', trim( $a['next'] ) ) : __( 'not set', 'bdaci-portal-access' ) ) . '</span>' . $P::modal_btn( 'ag-m-next', __( 'Edit', 'bdaci-portal-access' ), 'btn-sm' ) . '</div>' .
			'<div class="ag-docs">' . $docs . '</div></section>';
	}

	/**
	 * Suggested "Next meetings": the next meeting of the same group.
	 *
	 * @param object $m Meeting.
	 * @return string
	 */
	private static function suggest_next( $m ) {
		foreach ( BDACI_PA_Meetings::all() as $x ) {
			if ( $x->starts_at > $m->starts_at && empty( $x->cancelled_at ) && ( $x->grp === $m->grp || 'other' === $x->grp ) ) {
				return $x->title . ' – ' . date_i18n( 'F jS', strtotime( $x->starts_at ) ) . ' ' . self::where_when( $x );
			}
		}
		return '';
	}

	/**
	 * Form posts for the panel. Returns [notice, type, anchor].
	 *
	 * @param string $op Operation.
	 * @param object $m  Meeting.
	 * @return array
	 */
	public static function handle( $op, $m ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in BDACI_PA_Records::handle_admin().
		$p   = static function ( $k ) {
			return isset( $_POST[ $k ] ) ? (string) wp_unslash( $_POST[ $k ] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cleaned in clean_item().
		};
		$a   = self::get( $m );
		$key = sanitize_key( $p( 'key' ) );
		$i   = '' !== $key ? self::find( $a, $key ) : -1;
		switch ( $op ) {
			case 'ag_save':
				if ( '' === trim( $p( 't' ) ) ) {
					return array( __( 'Write the agenda item.', 'bdaci-portal-access' ), 'error', '#rec-agenda' );
				}
				$wp = isset( $_POST['wp'] ) && is_array( $_POST['wp'] ) ? wp_unslash( $_POST['wp'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				$f  = array(
					't'    => $p( 't' ),
					'who'  => $p( 'who' ),
					'type' => $p( 'type' ),
					'note' => $p( 'note' ),
					'sub'  => '1' === $p( 'sub' ),
					'auto' => $p( 'auto' ),
					'wp'   => is_array( $wp ) ? $wp : array(),
				);
				if ( $i >= 0 ) {
					$a['items'][ $i ] = array_merge( $a['items'][ $i ], $f );
					$k                = $key;
					$msg              = __( 'Agenda item saved.', 'bdaci-portal-access' );
				} else {
					if ( count( $a['items'] ) >= 80 ) {
						return array( __( 'An agenda can have up to 80 items.', 'bdaci-portal-access' ), 'error', '#rec-agenda' );
					}
					$k            = self::key();
					$a['items'][] = array_merge( $f, array( 'k' => $k, 'min' => '' ) );
					$msg          = __( 'Agenda item added.', 'bdaci-portal-access' );
				}
				self::save( $m, $a );
				BDACI_PA_Log::add( 'agenda_item_saved', '', get_current_user_id(), $m->title . ' ' . $m->starts_at . ': ' . sanitize_text_field( $f['t'] ) );
				return array( $msg, 'success', '#ag-' . $k );
			case 'ag_min':
				if ( $i < 0 ) {
					return array( __( 'Agenda item not found.', 'bdaci-portal-access' ), 'error', '#rec-agenda' );
				}
				$a['items'][ $i ]['min'] = $p( 'min' );
				self::save( $m, $a );
				BDACI_PA_Log::add( 'minutes_written', '', get_current_user_id(), $m->title . ' ' . $m->starts_at . ': ' . $a['items'][ $i ]['t'] );
				return array( __( 'Minutes saved. Use "Update the minutes PDF" when you are ready to share them.', 'bdaci-portal-access' ), 'success', '#ag-' . $key );
			case 'ag_move':
				if ( $i < 0 ) {
					return array( __( 'Agenda item not found.', 'bdaci-portal-access' ), 'error', '#rec-agenda' );
				}
				$a['items'] = self::move( $a['items'], $i, 'up' === $p( 'dir' ) ? -1 : 1 );
				self::save( $m, $a );
				return array( __( 'Moved.', 'bdaci-portal-access' ), 'success', '#ag-' . $key );
			case 'ag_del':
				if ( $i < 0 ) {
					return array( __( 'Agenda item not found.', 'bdaci-portal-access' ), 'error', '#rec-agenda' );
				}
				$n = self::block_len( $a['items'], $i );
				array_splice( $a['items'], $i, $n );
				self::save( $m, $a );
				BDACI_PA_Log::add( 'agenda_item_removed', '', get_current_user_id(), $m->title . ' ' . $m->starts_at );
				return array( __( 'Removed from the agenda.', 'bdaci-portal-access' ), 'success', '#rec-agenda' );
			case 'ag_paste':
				$new = self::parse( $p( 'text' ) );
				if ( ! $new ) {
					return array( __( 'No numbered items were found. Each item should start with its number, e.g. "4. Approval of agenda".', 'bdaci-portal-access' ), 'error', '#rec-agenda' );
				}
				$a['items'] = 'replace' === $p( 'mode' ) ? $new : array_merge( $a['items'], $new );
				self::save( $m, $a );
				BDACI_PA_Log::add( 'agenda_pasted', '', get_current_user_id(), $m->title . ' ' . $m->starts_at . ': ' . count( $new ) . ' items' );
				/* translators: %d: items */
				return array( sprintf( _n( '%d agenda item made from the pasted text. Check it, and use Edit to fix anything.', '%d agenda items made from the pasted text. Check them, and use Edit to fix anything.', count( $new ), 'bdaci-portal-access' ), count( $new ) ), 'success', '#rec-agenda' );
			case 'ag_start':
				if ( $a['items'] ) {
					return array( __( 'This meeting already has an agenda.', 'bdaci-portal-access' ), 'error', '#rec-agenda' );
				}
				$prev = 'last' === $p( 'from' ) ? self::previous( $m ) : null;
				if ( $prev ) {
					$pa         = self::get( $prev );
					$a['items'] = self::copy_items( $pa['items'] );
					$a['next']  = '';
					$msg        = sprintf( /* translators: %s: date */ __( 'Agenda started from the meeting of %s, without its minutes. Edit what changes.', 'bdaci-portal-access' ), BDACI_PA_Meetings::fmt_short( $prev->starts_at ) );
				} else {
					$a['items'] = self::standard( $m->grp );
					$msg        = __( 'Standard agenda added. Edit, add or remove items to fit this meeting.', 'bdaci-portal-access' );
				}
				self::save( $m, $a );
				BDACI_PA_Log::add( 'agenda_started', '', get_current_user_id(), $m->title . ' ' . $m->starts_at );
				return array( $msg, 'success', '#rec-agenda' );
			case 'ag_next':
				$a['next'] = $p( 'next' );
				self::save( $m, $a );
				return array( __( 'Next meetings saved.', 'bdaci-portal-access' ), 'success', '#rec-agenda' );
			case 'ag_pdf':
				$kind = 'minutes' === $p( 'kind' ) ? 'minutes' : 'agenda';
				if ( ! $a['items'] ) {
					return array( __( 'Add agenda items first.', 'bdaci-portal-access' ), 'error', '#rec-agenda' );
				}
				$field = 'agenda' === $kind ? 'agenda_id' : 'minutes_id';
				$draft = 'minutes' === $kind && ( ! self::is_made( (int) $m->$field, $m, $kind ) || BDACI_PA_Records::is_draft( (int) $m->$field ) );
				if ( 'word' === $p( 'mode' ) ) {
					$bytes = self::docx( $m, $kind, $draft );
					if ( is_wp_error( $bytes ) ) {
						return array( $bytes->get_error_message(), 'error', '#rec-agenda' );
					}
					BDACI_PA_Log::add( 'word_downloaded', '', get_current_user_id(), self::doc_title( $m, $kind, $draft ) );
					nocache_headers();
					header( 'Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document' );
					header( 'Content-Disposition: attachment; filename="' . preg_replace( '/\.pdf$/', '.docx', self::file_name( $m, $kind ) ) . '"' );
					header( 'Content-Length: ' . strlen( $bytes ) );
					header( 'X-Content-Type-Options: nosniff' );
					echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- File bytes.
					exit;
				}
				if ( 'preview' === $p( 'mode' ) ) {
					$bytes = self::pdf( $m, $kind, $draft );
					nocache_headers();
					header( 'Content-Type: application/pdf' );
					header( 'Content-Disposition: inline; filename="' . self::file_name( $m, $kind ) . '"' );
					header( 'Content-Length: ' . strlen( $bytes ) );
					header( 'X-Content-Type-Options: nosniff' );
					echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PDF bytes.
					exit;
				}
				$id = self::file( $m, $kind );
				if ( is_wp_error( $id ) ) {
					return array( $id->get_error_message(), 'error', '#rec-agenda' );
				}
				if ( 'agenda' === $kind ) {
					return array( __( 'Agenda PDF saved and filed with this meeting (Agenda section). Members see it on the meeting.', 'bdaci-portal-access' ), 'success', '#rec-agenda' );
				}
				return array( BDACI_PA_Records::is_draft( $id ) ? __( 'Draft minutes PDF saved and filed with this meeting, labelled Draft. Once a motion at the next meeting approves them, they are made again as final minutes.', 'bdaci-portal-access' ) : __( 'Minutes PDF updated.', 'bdaci-portal-access' ), 'success', '#rec-agenda' );
		}
		// phpcs:enable
		return array( __( 'Nothing changed.', 'bdaci-portal-access' ), 'error', '#rec-agenda' );
	}

	/**
	 * Length of an item's block: the item plus its sub-items (1 for a sub-item).
	 *
	 * @param array $items Items.
	 * @param int   $i     Index.
	 * @return int
	 */
	private static function block_len( array $items, $i ) {
		if ( $items[ $i ]['sub'] ) {
			return 1;
		}
		$n = 1;
		while ( isset( $items[ $i + $n ] ) && $items[ $i + $n ]['sub'] ) {
			++$n;
		}
		return $n;
	}

	/**
	 * Move an item (a main item moves with its sub-items, past the next or previous main item;
	 * a sub-item moves among its siblings).
	 *
	 * @param array $items Items.
	 * @param int   $i     Index.
	 * @param int   $dir   -1 up, 1 down.
	 * @return array
	 */
	private static function move( array $items, $i, $dir ) {
		if ( $items[ $i ]['sub'] ) {
			$j = $i + $dir;
			if ( isset( $items[ $j ] ) && $items[ $j ]['sub'] ) {
				$t           = $items[ $i ];
				$items[ $i ] = $items[ $j ];
				$items[ $j ] = $t;
			}
			return $items;
		}
		$len   = self::block_len( $items, $i );
		$block = array_slice( $items, $i, $len );
		if ( $dir < 0 ) {
			$j = $i - 1;
			while ( $j > 0 && $items[ $j ]['sub'] ) {
				--$j;
			}
			if ( $j < 0 || $i === 0 ) {
				return $items;
			}
			array_splice( $items, $i, $len );
			array_splice( $items, $j, 0, $block );
			return $items;
		}
		$after = $i + $len;
		if ( ! isset( $items[ $after ] ) ) {
			return $items;
		}
		$nlen = self::block_len( $items, $after );
		$next = array_slice( $items, $after, $nlen );
		array_splice( $items, $i, $len + $nlen, array_merge( $next, $block ) );
		return $items;
	}
}
