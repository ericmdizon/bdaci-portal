<?php
/**
 * Word (.docx) version of the agenda and minutes, with the same content and table layout as
 * the PDF, for last edits in Word. Written as plain Office Open XML in a zip (needs ZipArchive).
 *
 * @package BDACI_Portal_Access
 */

defined( 'ABSPATH' ) || exit;

/**
 * Word writer for agendas and minutes.
 */
class BDACI_PA_Agenda_Docx {

	const WIDTH = 10512; // Letter, 0.6 inch margins, in twentieths of a point.
	const HEAD  = 'DDE8F4';
	const HEAD2 = 'ECF0F5';

	/**
	 * XML-escape.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function x( $s ) {
		$s = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $s );
		return htmlspecialchars( $s, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * A paragraph.
	 *
	 * @param string $text   Text.
	 * @param string $style  '', B, I.
	 * @param int    $indent Indent in mm (bullets hang).
	 * @param string $bullet Bullet.
	 * @param int    $size   Half-points.
	 * @param string $align  left|center|right.
	 * @return string
	 */
	private static function p( $text, $style = '', $indent = 0, $bullet = '', $size = 0, $align = '' ) {
		$ppr = '<w:spacing w:before="0" w:after="20"/>';
		if ( $indent || '' !== $bullet ) {
			$tw   = (int) round( max( 4, (float) $indent ) * 56.7 );
			$ppr .= '<w:ind w:left="' . $tw . '"' . ( '' !== $bullet ? ' w:hanging="227"' : '' ) . '/>';
		}
		if ( $align ) {
			$ppr .= '<w:jc w:val="' . self::x( $align ) . '"/>';
		}
		$rpr = ( false !== strpos( (string) $style, 'B' ) ? '<w:b/>' : '' ) . ( false !== strpos( (string) $style, 'I' ) ? '<w:i/>' : '' ) . ( $size ? '<w:sz w:val="' . (int) $size . '"/>' : '' );
		$t   = ( '' !== $bullet ? $bullet . "\t" : '' ) . $text;
		$run = '' === $t ? '' : '<w:r>' . ( $rpr ? '<w:rPr>' . $rpr . '</w:rPr>' : '' ) . str_replace( "\t", '</w:t><w:tab/><w:t xml:space="preserve">', '<w:t xml:space="preserve">' . self::x( $t ) . '</w:t>' ) . '</w:r>';
		return '<w:p><w:pPr>' . $ppr . '</w:pPr>' . $run . '</w:p>';
	}

	/**
	 * Paragraphs for [text, style, indent, bullet] lists.
	 *
	 * @param array $paras Paragraphs.
	 * @return string
	 */
	private static function ps( array $paras ) {
		$o = '';
		foreach ( $paras as $p ) {
			list( $t, $st, $in, $b ) = array_pad( (array) $p, 4, '' );
			$o .= self::p( (string) $t, (string) $st, (float) $in, (string) $b );
		}
		return '' !== $o ? $o : self::p( '' );
	}

	/**
	 * A table cell.
	 *
	 * @param int    $w     Width.
	 * @param string $inner Paragraphs (or a nested table followed by a paragraph).
	 * @param string $fill  Shading.
	 * @param int    $span  Grid columns spanned.
	 * @return string
	 */
	private static function tc( $w, $inner, $fill = '', $span = 1 ) {
		return '<w:tc><w:tcPr><w:tcW w:w="' . (int) $w . '" w:type="dxa"/>' . ( $span > 1 ? '<w:gridSpan w:val="' . (int) $span . '"/>' : '' ) . ( $fill ? '<w:shd w:val="clear" w:color="auto" w:fill="' . $fill . '"/>' : '' ) . '</w:tcPr>' . $inner . '</w:tc>';
	}

	/**
	 * A table.
	 *
	 * @param int[]  $ws      Column widths.
	 * @param string $rows    Rows XML.
	 * @param bool   $borders Borders.
	 * @return string
	 */
	private static function tbl( array $ws, $rows, $borders = true ) {
		$b    = $borders ? 'single' : 'nil';
		$grid = '';
		foreach ( $ws as $w ) {
			$grid .= '<w:gridCol w:w="' . (int) $w . '"/>';
		}
		$bd = '';
		foreach ( array( 'top', 'left', 'bottom', 'right', 'insideH', 'insideV' ) as $e ) {
			$bd .= '<w:' . $e . ' w:val="' . $b . '" w:sz="4" w:space="0" w:color="3C3C3C"/>';
		}
		return '<w:tbl><w:tblPr><w:tblW w:w="' . (int) array_sum( $ws ) . '" w:type="dxa"/><w:tblLayout w:type="fixed"/><w:tblBorders>' . $bd . '</w:tblBorders><w:tblCellMar><w:top w:w="40" w:type="dxa"/><w:left w:w="80" w:type="dxa"/><w:bottom w:w="40" w:type="dxa"/><w:right w:w="80" w:type="dxa"/></w:tblCellMar></w:tblPr><w:tblGrid>' . $grid . '</w:tblGrid>' . $rows . '</w:tbl>';
	}

	/**
	 * A row.
	 *
	 * @param string $cells  Cells.
	 * @param bool   $header Repeat on each page.
	 * @return string
	 */
	private static function tr( $cells, $header = false ) {
		return '<w:tr><w:trPr><w:cantSplit w:val="false"/>' . ( $header ? '<w:tblHeader/>' : '' ) . '</w:trPr>' . $cells . '</w:tr>';
	}

	/**
	 * Simple table: header labels, width fractions, rows of texts.
	 *
	 * @param array $labels Labels.
	 * @param array $fr     Fractions.
	 * @param array $rows   Rows.
	 * @param int   $width  Total width.
	 * @return string
	 */
	private static function grid( array $labels, array $fr, array $rows, $width ) {
		$ws = array();
		foreach ( $fr as $f ) {
			$ws[] = (int) round( $width * $f );
		}
		$h = '';
		foreach ( $ws as $i => $w ) {
			$h .= self::tc( $w, self::p( (string) ( $labels[ $i ] ?? '' ), 'B', 0, '', 18 ), self::HEAD2 );
		}
		$body = self::tr( $h, true );
		foreach ( $rows as $r ) {
			$c = '';
			foreach ( $ws as $i => $w ) {
				$paras = array();
				foreach ( preg_split( '/\r\n|\r|\n/', (string) ( $r[ $i ] ?? '' ) ) as $l ) {
					$paras[] = array( $l, '', 0, '' );
				}
				$c .= self::tc( $w, self::ps( $paras ) );
			}
			$body .= self::tr( $c );
		}
		return self::tbl( $ws, $body );
	}

	/**
	 * Build the file.
	 *
	 * @param object $m     Meeting.
	 * @param string $kind  agenda|minutes.
	 * @param bool   $draft Draft.
	 * @return string|WP_Error
	 */
	public static function make( $m, $kind, $draft ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'bdaci_docx', __( 'This server cannot make Word files (the PHP zip extension is missing). Ask your host to turn on "zip", or use the PDF.', 'bdaci-portal-access' ) );
		}
		$agenda = 'agenda' === $kind;
		$logo   = BDACI_PA_DIR . 'assets/logo-full.png';
		$has    = file_exists( $logo );
		$b      = '';

		// Logo and heading.
		$img = '';
		if ( $has ) {
			$cx  = 2232000; // 6.2 cm.
			$cy  = (int) round( $cx * 174 / 640 );
			$img = '<w:p><w:r><w:drawing><wp:inline distT="0" distB="0" distL="0" distR="0"><wp:extent cx="' . $cx . '" cy="' . $cy . '"/><wp:docPr id="1" name="Logo"/><a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:nvPicPr><pic:cNvPr id="1" name="logo.png"/><pic:cNvPicPr/></pic:nvPicPr><pic:blipFill><a:blip r:embed="rIdLogo"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill><pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr></pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r></w:p>';
		}
		$head = self::p( BDACI_PA_Agenda::heading( $m, $kind, $draft ), 'B', 0, '', 24 ) . self::p( BDACI_PA_Agenda::long_date( $m ), 'B', 0, '', 24 ) . self::p( BDACI_PA_Agenda::where_when( $m ), 'B', 0, '', 24 );
		$b   .= self::tbl( array( 5600, 4912 ), self::tr( self::tc( 5600, $img ? $img : self::p( '' ) ) . self::tc( 4912, $head ) ), false ) . self::p( '' );

		// Attendance.
		if ( ! $agenda ) {
			$att = BDACI_PA_Agenda::attendance_rows( $m );
			if ( $att ) {
				$paras = array();
				foreach ( $att as $label => $names ) {
					$paras[] = array( $label . ': ' . $names, 'B', 0, '' );
				}
				$b .= self::tbl( array( self::WIDTH ), self::tr( self::tc( self::WIDTH, self::ps( $paras ), self::HEAD ) ) ) . self::p( '' );
			}
		}

		// Items.
		$ws   = $agenda ? array( 567, 3118, 2154, self::WIDTH - 5839 ) : array( 567, 3118, self::WIDTH - 3685 );
		$lab  = $agenda ? array( '', __( 'ITEM', 'bdaci-portal-access' ), __( 'PRESENTED BY', 'bdaci-portal-access' ), __( 'INFO / DISCUSSION / DECISION', 'bdaci-portal-access' ) ) : array( '', __( 'ITEM', 'bdaci-portal-access' ), __( 'MINUTES', 'bdaci-portal-access' ) );
		$h    = '';
		foreach ( $ws as $i => $w ) {
			$h .= self::tc( $w, self::p( $lab[ $i ], 'B', 0, '', 18, 'center' ), self::HEAD );
		}
		$rows = self::tr( $h, true );
		$rest = array_sum( $ws ) - $ws[0];
		foreach ( BDACI_PA_Agenda::rows( $m, $kind ) as $r ) {
			list( $num, $title, $who, $paras, $wide, $wp, $sub ) = $r;
			$ind = $sub ? 4 : 0;
			if ( $wide ) {
				$inner = self::p( $title . ( '' !== $who ? ' – ' . $who : '' ), 'B', $ind ) . ( $paras ? self::p( '' ) . self::ps( $paras ) : '' );
				$rows .= self::tr( self::tc( $ws[0], self::p( $num ) ) . self::tc( $rest, $inner, '', count( $ws ) - 1 ) );
			} else {
				$c = self::tc( $ws[0], self::p( $num ) ) . self::tc( $ws[1], self::p( $title, '', $ind ) );
				if ( $agenda ) {
					$c .= self::tc( $ws[2], self::p( $who ) ) . self::tc( $ws[3], self::ps( $paras ) );
				} else {
					$c .= self::tc( $ws[2], self::ps( $paras ) );
				}
				$rows .= self::tr( $c );
			}
			if ( $wp ) {
				$inner = self::grid( BDACI_PA_Agenda::wp_cols(), array( 0.17, 0.25, 0.22, 0.14, 0.22 ), $wp, $rest - 200 ) . self::p( '' );
				$rows .= self::tr( self::tc( $ws[0], self::p( '' ) ) . self::tc( $rest, $inner, '', count( $ws ) - 1 ) );
			}
		}
		$b .= self::tbl( $ws, $rows );

		$acts = $agenda ? array() : BDACI_PA_Agenda::action_rows( $m );
		if ( $acts ) {
			$b .= self::p( '' ) . self::p( __( 'Action items', 'bdaci-portal-access' ), 'B', 0, '', 22 ) . self::grid( array( __( 'Task', 'bdaci-portal-access' ), __( 'Who', 'bdaci-portal-access' ), __( 'When', 'bdaci-portal-access' ), __( 'Status', 'bdaci-portal-access' ) ), array( 0.5, 0.2, 0.15, 0.15 ), $acts, self::WIDTH );
		}
		$next = BDACI_PA_Agenda::next_lines( $m );
		if ( $next ) {
			$b .= self::p( '' ) . self::p( __( 'Next meetings:', 'bdaci-portal-access' ), 'B', 0, '', 22 );
			foreach ( $next as $n => $l ) {
				$b .= self::p( ( $n + 1 ) . '. ' . $l, '', 6 );
			}
		}

		$foot = $draft ? '<w:p><w:pPr><w:jc w:val="left"/></w:pPr><w:r><w:rPr><w:color w:val="6E6E6E"/><w:sz w:val="16"/></w:rPr><w:t>' . self::x( __( 'Draft: not yet approved', 'bdaci-portal-access' ) ) . '</w:t></w:r></w:p>' : '<w:p/>';
		$doc  = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"><w:body>' . $b .
			'<w:sectPr><w:footerReference w:type="default" r:id="rIdFoot"/><w:pgSz w:w="12240" w:h="15840"/><w:pgMar w:top="720" w:right="864" w:bottom="864" w:left="864" w:header="432" w:footer="432" w:gutter="0"/></w:sectPr></w:body></w:document>';
		$ftr  = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:ftr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">' . $foot . '</w:ftr>';
		$sty  = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Arial" w:hAnsi="Arial" w:eastAsia="Arial" w:cs="Arial"/><w:sz w:val="20"/><w:szCs w:val="20"/><w:lang w:val="en-CA"/></w:rPr></w:rPrDefault><w:pPrDefault><w:pPr><w:spacing w:after="0" w:line="252" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults><w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/></w:style></w:styles>';
		$rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rIdStyles" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/><Relationship Id="rIdFoot" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer" Target="footer1.xml"/>' . ( $has ? '<Relationship Id="rIdLogo" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/logo.png"/>' : '' ) . '</Relationships>';
		$ct   = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Default Extension="png" ContentType="image/png"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/><Override PartName="/word/footer1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/><Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/></Types>';
		$root = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/></Relationships>';
		$core = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><dc:title>' . self::x( BDACI_PA_Agenda::heading( $m, $kind, $draft ) . ' ' . BDACI_PA_Agenda::long_date( $m ) ) . '</dc:title><dc:creator>BDACI Portal</dc:creator><dcterms:created xsi:type="dcterms:W3CDTF">' . gmdate( 'Y-m-d\TH:i:s\Z' ) . '</dcterms:created></cp:coreProperties>';

		require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = wp_tempnam( 'bdaci-docx' );
		$zip = new ZipArchive();
		if ( true !== $zip->open( $tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'bdaci_docx', __( 'The Word file could not be made.', 'bdaci-portal-access' ) );
		}
		$zip->addFromString( '[Content_Types].xml', $ct );
		$zip->addFromString( '_rels/.rels', $root );
		$zip->addFromString( 'docProps/core.xml', $core );
		$zip->addFromString( 'word/document.xml', $doc );
		$zip->addFromString( 'word/styles.xml', $sty );
		$zip->addFromString( 'word/footer1.xml', $ftr );
		$zip->addFromString( 'word/_rels/document.xml.rels', $rels );
		if ( $has ) {
			$zip->addFile( $logo, 'word/media/logo.png' );
		}
		$zip->close();
		$bytes = (string) file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		wp_delete_file( $tmp );
		return $bytes;
	}
}
