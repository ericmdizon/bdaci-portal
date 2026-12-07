<?php
/**
 * The agenda and minutes PDF layout (US Letter): logo and heading on top, a boxed table with
 * item number, item, presenter and details, rows that flow across pages, workplan tables.
 *
 * @package BDACI_Portal_Access
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'BDACI_PA_FPDF', false ) ) {
	if ( ! defined( 'BDACI_PA_FPDF_FONTPATH' ) ) {
		define( 'BDACI_PA_FPDF_FONTPATH', BDACI_PA_DIR . 'includes/lib/fpdf/font/' );
	}
	require_once BDACI_PA_DIR . 'includes/lib/fpdf/fpdf.php';
}

/**
 * PDF writer for agendas and minutes.
 */
class BDACI_PA_Agenda_PDF extends BDACI_PA_FPDF {

	const LEFT  = 15;
	const WIDTH = 185.9; // 215.9 - 2 × 15.
	const LH    = 4.6;   // Line height at 10 pt.
	const PAD   = 1.6;

	/**
	 * Heading lines.
	 *
	 * @var string[]
	 */
	private $head;

	/**
	 * Draft?
	 *
	 * @var bool
	 */
	private $draft;

	/**
	 * Table header to repeat on new pages: [labels, widths] or null.
	 *
	 * @var array|null
	 */
	private $th = null;

	/**
	 * Column widths of the item table.
	 *
	 * @var float[]
	 */
	private $cols = array();

	/**
	 * Set up.
	 *
	 * @param string $heading "Board Meeting DRAFT AGENDA".
	 * @param string $date    "Monday October 26th, 2026".
	 * @param string $when    "6:00 pm Zoom".
	 * @param bool   $draft   Draft label in the footer.
	 */
	public function __construct( $heading, $date, $when, $draft ) {
		parent::__construct( 'P', 'mm', 'Letter' );
		$this->head  = array( $heading, $date, $when );
		$this->draft = (bool) $draft;
		$this->SetMargins( self::LEFT, 12, self::LEFT );
		$this->SetAutoPageBreak( false );
		$this->AliasNbPages();
		$this->SetCreator( 'BDACI Portal', true );
	}

	/**
	 * UTF-8 to the core fonts' Windows-1252.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	public static function t( $s ) {
		$s = str_replace( array( "\u{2011}", "\u{00A0}" ), array( '-', ' ' ), (string) $s );
		if ( function_exists( 'iconv' ) ) {
			$r = @iconv( 'UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false !== $r ) {
				return $r;
			}
		}
		return function_exists( 'mb_convert_encoding' ) ? mb_convert_encoding( $s, 'Windows-1252', 'UTF-8' ) : $s;
	}

	/**
	 * Page bottom limit.
	 *
	 * @return float
	 */
	private function bottom() {
		return $this->GetPageHeight() - 16;
	}

	/**
	 * Page header: logo (first page), heading on the right.
	 */
	public function Header() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		$logo = BDACI_PA_DIR . 'assets/logo-full.png';
		if ( 1 === $this->PageNo() && file_exists( $logo ) ) {
			$this->Image( $logo, self::LEFT, 11, 62 );
		}
		$this->SetTextColor( 0 );
		$x = 118;
		$this->SetXY( $x, 11 );
		$this->SetFont( 'Helvetica', 'B', 12 );
		$this->Cell( self::LEFT + self::WIDTH - $x, 5.6, self::t( $this->head[0] ), 0, 2 );
		$this->Cell( self::LEFT + self::WIDTH - $x, 5.6, self::t( $this->head[1] ), 0, 2 );
		$this->Cell( self::LEFT + self::WIDTH - $x, 5.6, self::t( $this->head[2] ), 0, 2 );
		$this->SetY( 34 );
		if ( $this->th && $this->PageNo() > 1 ) {
			$this->draw_head();
		}
	}

	/**
	 * Footer: page numbers, and "Draft" while it is one.
	 */
	public function Footer() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		$this->SetY( -12 );
		$this->SetFont( 'Helvetica', '', 8 );
		$this->SetTextColor( 110 );
		$this->Cell( self::WIDTH / 2, 4, $this->draft ? self::t( __( 'Draft: not yet approved', 'bdaci-portal-access' ) ) : '', 0, 0, 'L' );
		/* translators: 1: page, 2: pages */
		$this->Cell( self::WIDTH / 2, 4, self::t( sprintf( __( 'Page %1$s of %2$s', 'bdaci-portal-access' ), $this->PageNo(), '{nb}' ) ), 0, 0, 'R' );
		$this->SetTextColor( 0 );
	}

	/**
	 * Set the font for a style.
	 *
	 * @param string $style '', B, I.
	 * @param float  $size  Size.
	 */
	private function font( $style, $size = 10 ) {
		$this->SetFont( 'Helvetica', $style, $size );
	}

	/**
	 * Wrap paragraphs to a width: lines of [text, style, x offset].
	 *
	 * @param array $paras [text, style, indent, bullet].
	 * @param float $w     Width.
	 * @return array
	 */
	private function wrap( array $paras, $w ) {
		$out = array();
		foreach ( $paras as $p ) {
			list( $text, $style, $indent, $bullet ) = array_pad( (array) $p, 4, '' );
			$indent = (float) $indent;
			$this->font( (string) $style );
			$text = self::t( $text );
			if ( '' === trim( $text ) && '' === $bullet ) {
				$out[] = array( '', $style, 0, '' );
				continue;
			}
			$avail = max( 10, $w - $indent );
			$words = preg_split( '/ +/', $text );
			$line  = '';
			$first = true;
			foreach ( $words as $word ) {
				$try = '' === $line ? $word : $line . ' ' . $word;
				if ( $this->GetStringWidth( $try ) <= $avail ) {
					$line = $try;
					continue;
				}
				if ( '' !== $line ) {
					$out[] = array( $line, $style, $indent, $first ? $bullet : '' );
					$first = false;
				}
				// A word longer than the line: cut it.
				while ( $this->GetStringWidth( $word ) > $avail ) {
					$n = strlen( $word );
					while ( $n > 1 && $this->GetStringWidth( substr( $word, 0, $n ) ) > $avail ) {
						--$n;
					}
					$out[] = array( substr( $word, 0, $n ), $style, $indent, $first ? $bullet : '' );
					$first = false;
					$word  = substr( $word, $n );
				}
				$line = $word;
			}
			$out[] = array( $line, $style, $indent, $first ? $bullet : '' );
		}
		return $out;
	}

	/**
	 * Draw a row of cells that can run across pages.
	 *
	 * @param array $cells [x, w, lines] (lines from wrap()).
	 * @param array $fill  RGB fill, or null.
	 */
	private function row( array $cells, $fill = null ) {
		$n = 1;
		foreach ( $cells as $c ) {
			$n = max( $n, count( $c[2] ) );
		}
		$x0 = $cells[0][0];
		$x1 = $cells[ count( $cells ) - 1 ][0] + $cells[ count( $cells ) - 1 ][1];
		// Keep short rows together; start a long one on a new page only if little room is left.
		$need = min( $n * self::LH + 2 * self::PAD, 5 * self::LH );
		if ( $this->GetY() + $need > $this->bottom() ) {
			$this->AddPage();
		}
		$top = $this->GetY();
		$y   = $top + self::PAD;
		if ( $fill ) {
			$this->SetFillColor( $fill[0], $fill[1], $fill[2] );
		}
		$seg_start = $top;
		$i         = 0;
		$fills     = array();
		while ( $i < $n ) {
			if ( $y + self::LH > $this->bottom() ) {
				$this->frame( $cells, $seg_start, $y + self::PAD, $fill );
				$this->AddPage();
				$seg_start = $this->GetY();
				$y         = $seg_start + self::PAD;
			}
			if ( $fill && $y === $seg_start + self::PAD ) {
				$this->SetFillColor( $fill[0], $fill[1], $fill[2] );
				$this->Rect( $x0, $seg_start, $x1 - $x0, $this->bottom() - $seg_start, 'F' );
				$fills[] = $seg_start;
			}
			foreach ( $cells as $c ) {
				if ( ! isset( $c[2][ $i ] ) ) {
					continue;
				}
				list( $text, $style, $off, $bullet ) = array_pad( $c[2][ $i ], 4, '' );
				$this->font( (string) $style );
				if ( '' !== $bullet ) {
					$this->Text( $c[0] + self::PAD + max( 0, (float) $off - 4 ), $y + 3.4, self::t( $bullet ) );
				}
				if ( '' !== $text ) {
					$this->Text( $c[0] + self::PAD + (float) $off, $y + 3.4, $text );
				}
			}
			$y += self::LH;
			++$i;
		}
		$end = $y + self::PAD;
		if ( $fill ) {
			// Cover the fill past the end of the row with white on the last segment.
			$this->SetFillColor( 255, 255, 255 );
			$this->Rect( $x0 - 0.2, $end, $x1 - $x0 + 0.4, $this->bottom() - $end + 0.2, 'F' );
		}
		$this->frame( $cells, $seg_start, $end, $fill );
		$this->SetY( $end );
	}

	/**
	 * Borders of a row segment.
	 *
	 * @param array $cells Cells.
	 * @param float $y0    Top.
	 * @param float $y1    Bottom.
	 * @param array $fill  Fill.
	 */
	private function frame( array $cells, $y0, $y1, $fill ) {
		$this->SetDrawColor( 60 );
		$this->SetLineWidth( 0.2 );
		foreach ( $cells as $c ) {
			$this->Rect( $c[0], $y0, $c[1], $y1 - $y0 );
		}
		unset( $fill );
	}

	/**
	 * Table header of the item table.
	 *
	 * @param array $labels Labels.
	 * @param bool  $agenda Agenda (4 columns) or minutes (3).
	 */
	public function table_head( array $labels, $agenda ) {
		$this->cols = $agenda ? array( 10, 55, 38, self::WIDTH - 103 ) : array( 10, 55, self::WIDTH - 65 );
		$this->th   = $labels;
		$this->draw_head();
	}

	/**
	 * Draw the item table header.
	 */
	private function draw_head() {
		$cells = array();
		$x     = self::LEFT;
		foreach ( $this->cols as $i => $w ) {
			$this->font( 'B', 9 );
			$label = self::t( $this->th[ $i ] ?? '' );
			$cells[] = array( $x, $w, array( array( $label, 'B', max( 0, ( $w - 2 * self::PAD - $this->GetStringWidth( $label ) ) / 2 ), '' ) ) );
			$x      += $w;
		}
		$this->row( $cells, array( 221, 232, 244 ) );
	}

	/**
	 * One agenda item row: [num, title, who, detail paras, wide, workplan, sub, kind].
	 *
	 * @param array $r      Row.
	 * @param bool  $agenda Agenda layout.
	 */
	public function item_row( array $r, $agenda ) {
		list( $num, $title, $who, $paras, $wide, $wp, $sub ) = $r;
		$c   = $this->cols;
		$pad = 2 * self::PAD;
		$ind = $sub ? 4 : 0;
		if ( $wide ) {
			$head  = array( array( $title . ( '' !== $who ? ' – ' . $who : '' ), 'B', $ind, '' ) );
			$lines = $this->wrap( array_merge( $head, $paras ? array( array( '', '', 0, '' ) ) : array(), $paras ), self::WIDTH - $c[0] - $pad );
			$this->row( array( array( self::LEFT, $c[0], $this->wrap( array( array( $num, '', 0, '' ) ), $c[0] - $pad ) ), array( self::LEFT + $c[0], self::WIDTH - $c[0], $lines ) ) );
		} else {
			$x     = self::LEFT;
			$cells = array( array( $x, $c[0], $this->wrap( array( array( $num, '', 0, '' ) ), $c[0] - $pad ) ) );
			$x    += $c[0];
			$cells[] = array( $x, $c[1], $this->wrap( array( array( $title, '', $ind, '' ) ), $c[1] - $pad ) );
			$x    += $c[1];
			if ( $agenda ) {
				$cells[] = array( $x, $c[2], $this->wrap( array( array( $who, '', 0, '' ) ), $c[2] - $pad ) );
				$x      += $c[2];
				$cells[] = array( $x, $c[3], $this->wrap( $paras, $c[3] - $pad ) );
			} else {
				$cells[] = array( $x, $c[2], $this->wrap( $paras, $c[2] - $pad ) );
			}
			$this->row( $cells );
		}
		if ( $wp ) {
			$this->workplan( $wp );
		}
	}

	/**
	 * Workplan table under an item.
	 *
	 * @param array $rows Rows of 5 cells.
	 */
	private function workplan( array $rows ) {
		$this->grid( BDACI_PA_Agenda::wp_cols(), array( 0.17, 0.25, 0.22, 0.14, 0.22 ), $rows, $this->cols[0] );
	}

	/**
	 * A simple table.
	 *
	 * @param array $labels  Header labels.
	 * @param array $fr      Column fractions.
	 * @param array $rows    Rows of cell texts.
	 * @param float $indent  Start after this many mm.
	 */
	public function grid( array $labels, array $fr, array $rows, $indent = 0 ) {
		$w0  = self::WIDTH - $indent;
		$pad = 2 * self::PAD;
		$ws  = array();
		foreach ( $fr as $f ) {
			$ws[] = $w0 * $f;
		}
		$mk = function ( $texts, $style ) use ( $ws, $indent, $pad ) {
			$cells = array();
			$x     = self::LEFT + $indent;
			foreach ( $ws as $i => $w ) {
				$paras = array();
				foreach ( preg_split( '/\r\n|\r|\n/', (string) ( $texts[ $i ] ?? '' ) ) as $l ) {
					$paras[] = array( $l, $style, 0, '' );
				}
				$cells[] = array( $x, $w, $this->wrap( $paras, $w - $pad ) );
				$x      += $w;
			}
			return $cells;
		};
		$this->font( 'B', 9 );
		$this->row( $mk( $labels, 'B' ), array( 236, 240, 245 ) );
		foreach ( $rows as $r ) {
			$this->row( $mk( $r, '' ) );
		}
	}

	/**
	 * Attendance box at the top of the minutes.
	 *
	 * @param array $rows label => names.
	 */
	public function attendance( array $rows ) {
		if ( ! $rows ) {
			return;
		}
		$paras = array();
		foreach ( $rows as $label => $names ) {
			$paras[] = array( $label . ': ' . $names, 'B', 0, '' );
		}
		$this->row( array( array( self::LEFT, self::WIDTH, $this->wrap( $paras, self::WIDTH - 2 * self::PAD ) ) ), array( 221, 232, 244 ) );
		$this->SetY( $this->GetY() + 3 );
	}

	/**
	 * A bold heading between tables.
	 *
	 * @param string $text Text.
	 */
	public function subhead( $text ) {
		if ( $this->GetY() + 16 > $this->bottom() ) {
			$this->th = null;
			$this->AddPage();
		}
		$this->th = null; // Tables after this point have their own headers.
		$this->SetY( $this->GetY() + 5 );
		$this->font( 'B', 11 );
		$this->Cell( self::WIDTH, 6, self::t( $text ), 0, 1 );
		$this->SetY( $this->GetY() + 1 );
	}

	/**
	 * A line of text outside the tables.
	 *
	 * @param string $text   Text.
	 * @param float  $indent Indent.
	 */
	public function note( $text, $indent = 0 ) {
		foreach ( $this->wrap( array( array( $text, '', $indent, '' ) ), self::WIDTH ) as $l ) {
			if ( $this->GetY() + self::LH > $this->bottom() ) {
				$this->th = null;
				$this->AddPage();
			}
			$this->font( '' );
			$this->Text( self::LEFT + (float) $l[2], $this->GetY() + 3.4, $l[0] );
			$this->SetY( $this->GetY() + self::LH );
		}
	}
}
