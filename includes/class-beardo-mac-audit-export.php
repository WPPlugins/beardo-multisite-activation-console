<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Serialize shaped audit entries (see Beardo_MAC_Audit::recent_entries()) as
 * a downloadable CSV or Excel workbook.
 *
 * The XLSX writer emits the minimal Office Open XML package by hand — one
 * sheet, inline strings, no shared-string table — so the plugin ships no
 * spreadsheet dependency. Every cell is written as text, so a value that
 * looks like a formula is stored as a string, never evaluated.
 */
class Beardo_MAC_Audit_Export {

	const FORMAT_CSV  = 'csv';
	const FORMAT_XLSX = 'xlsx';

	const MIME_CSV  = 'text/csv; charset=utf-8';
	const MIME_XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

	/**
	 * Formats the exporter can produce.
	 *
	 * @return string[]
	 */
	public static function formats() {
		return array( self::FORMAT_CSV, self::FORMAT_XLSX );
	}

	/**
	 * Entry key => column heading, in output order.
	 *
	 * @return array<string,string>
	 */
	public static function columns() {
		return array(
			'id'         => __( 'ID', 'beardo-multisite-activation-console' ),
			'created_at' => __( 'When', 'beardo-multisite-activation-console' ),
			'user'       => __( 'User', 'beardo-multisite-activation-console' ),
			'plugin'     => __( 'Plugin', 'beardo-multisite-activation-console' ),
			'action'     => __( 'Action', 'beardo-multisite-activation-console' ),
			'scope'      => __( 'Scope', 'beardo-multisite-activation-console' ),
			'blog_id'    => __( 'Site ID', 'beardo-multisite-activation-console' ),
			'site'       => __( 'Site', 'beardo-multisite-activation-console' ),
			'result'     => __( 'Result', 'beardo-multisite-activation-console' ),
			'message'    => __( 'Message', 'beardo-multisite-activation-console' ),
		);
	}

	/**
	 * Download filename for a format, stamped with the export time.
	 *
	 * @param string $format One of formats().
	 * @return string
	 */
	public static function filename( $format ) {
		$extension = self::FORMAT_XLSX === $format ? self::FORMAT_XLSX : self::FORMAT_CSV;
		return 'activation-audit-' . gmdate( 'Ymd-His' ) . '.' . $extension;
	}

	/**
	 * MIME type for a format.
	 *
	 * @param string $format One of formats().
	 * @return string
	 */
	public static function mime( $format ) {
		return self::FORMAT_XLSX === $format ? self::MIME_XLSX : self::MIME_CSV;
	}

	/**
	 * Whether the Excel writer can run on this server.
	 *
	 * @return bool
	 */
	public function supports_xlsx() {
		return class_exists( 'ZipArchive' );
	}

	/**
	 * Scratch file the workbook is assembled in. get_temp_dir() is always
	 * loaded; wp_tempnam() is admin-only and undefined during REST requests.
	 *
	 * @return string|false
	 */
	protected function temp_path() {
		return tempnam( get_temp_dir(), 'beardo-mac-audit' );
	}

	/**
	 * Render entries in the requested format.
	 *
	 * @param string $format  One of formats().
	 * @param array  $entries Shaped audit entries.
	 * @return string|WP_Error File body, or an error when the format can't be produced.
	 */
	public function render( $format, array $entries ) {
		if ( self::FORMAT_XLSX === $format ) {
			return $this->xlsx( $entries );
		}

		return $this->csv( $entries );
	}

	/**
	 * Flatten one entry into its column values, in columns() order.
	 *
	 * @param array $entry Shaped audit entry.
	 * @return string[]
	 */
	private function row_values( array $entry ) {
		$values = array();
		foreach ( array_keys( self::columns() ) as $key ) {
			$values[] = (string) ( $entry[ $key ] ?? '' );
		}
		return $values;
	}

	/**
	 * CSV body: UTF-8 BOM (so Excel detects the encoding), header row, then
	 * one line per entry. Cells that a spreadsheet would treat as a formula
	 * are prefixed with an apostrophe so they open as plain text.
	 *
	 * @param array $entries Shaped audit entries.
	 * @return string
	 */
	public function csv( array $entries ) {
		$lines = array( $this->csv_line( array_values( self::columns() ) ) );

		foreach ( $entries as $entry ) {
			$lines[] = $this->csv_line( array_map( array( $this, 'defuse_formula' ), $this->row_values( $entry ) ) );
		}

		return "\xEF\xBB\xBF" . implode( "\r\n", $lines ) . "\r\n";
	}

	/**
	 * RFC 4180 line: every field quoted, embedded quotes doubled.
	 *
	 * @param string[] $fields Cell values.
	 * @return string
	 */
	private function csv_line( array $fields ) {
		$quoted = array();
		foreach ( $fields as $field ) {
			$quoted[] = '"' . str_replace( '"', '""', (string) $field ) . '"';
		}
		return implode( ',', $quoted );
	}

	/**
	 * Neutralise CSV formula injection: a leading =, +, -, @ or tab/CR makes
	 * Excel evaluate the cell, so prefix it with an apostrophe.
	 *
	 * @param string $value Cell value.
	 * @return string
	 */
	private function defuse_formula( $value ) {
		$value = (string) $value;
		if ( '' !== $value && false !== strpos( "=+-@\t\r", $value[0] ) ) {
			return "'" . $value;
		}
		return $value;
	}

	/**
	 * Excel workbook body (.xlsx) with one "Audit Log" sheet.
	 *
	 * @param array $entries Shaped audit entries.
	 * @return string|WP_Error Zip bytes, or an error when ZipArchive is unavailable.
	 */
	public function xlsx( array $entries ) {
		if ( ! $this->supports_xlsx() ) {
			return new WP_Error(
				'beardo_mac_xlsx_unsupported',
				__( 'Excel export needs the PHP zip extension on this server. Use CSV instead.', 'beardo-multisite-activation-console' ),
				array( 'status' => 501 )
			);
		}

		$path = $this->temp_path();
		$zip  = new ZipArchive();

		if ( false === $path || true !== $zip->open( $path, ZipArchive::OVERWRITE ) ) {
			wp_delete_file( $path );
			return new WP_Error(
				'beardo_mac_xlsx_failed',
				__( 'Could not build the Excel workbook.', 'beardo-multisite-activation-console' ),
				array( 'status' => 500 )
			);
		}

		foreach ( $this->xlsx_parts( $entries ) as $name => $xml ) {
			$zip->addFromString( $name, $xml );
		}
		$zip->close();

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading back a temp file this process just wrote.
		$bytes = (string) file_get_contents( $path );
		wp_delete_file( $path );

		return $bytes;
	}

	/**
	 * The package parts of a minimal single-sheet workbook, keyed by zip path.
	 *
	 * @param array $entries Shaped audit entries.
	 * @return array<string,string>
	 */
	private function xlsx_parts( array $entries ) {
		$ns_pkg = 'http://schemas.openxmlformats.org/package/2006';
		$ns_doc = 'http://schemas.openxmlformats.org/officeDocument/2006';
		$ns_sml = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
		$xml    = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

		return array(
			'[Content_Types].xml'         => $xml . '<Types xmlns="' . $ns_pkg . '/content-types">'
				. '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
				. '<Default Extension="xml" ContentType="application/xml"/>'
				. '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
				. '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
				. '</Types>',
			'_rels/.rels'                 => $xml . '<Relationships xmlns="' . $ns_pkg . '/relationships">'
				. '<Relationship Id="rId1" Type="' . $ns_doc . '/relationships/officeDocument" Target="xl/workbook.xml"/>'
				. '</Relationships>',
			'xl/workbook.xml'             => $xml . '<workbook xmlns="' . $ns_sml . '" xmlns:r="' . $ns_doc . '/relationships">'
				. '<sheets><sheet name="Audit Log" sheetId="1" r:id="rId1"/></sheets>'
				. '</workbook>',
			'xl/_rels/workbook.xml.rels'  => $xml . '<Relationships xmlns="' . $ns_pkg . '/relationships">'
				. '<Relationship Id="rId1" Type="' . $ns_doc . '/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
				. '</Relationships>',
			'xl/worksheets/sheet1.xml'    => $xml . '<worksheet xmlns="' . $ns_sml . '">'
				. '<sheetData>' . $this->sheet_rows( $entries ) . '</sheetData>'
				. '</worksheet>',
		);
	}

	/**
	 * Header row plus one <row> per entry, every cell an inline string.
	 *
	 * @param array $entries Shaped audit entries.
	 * @return string
	 */
	private function sheet_rows( array $entries ) {
		$rows = array( $this->sheet_row( 1, array_values( self::columns() ) ) );

		foreach ( array_values( $entries ) as $index => $entry ) {
			$rows[] = $this->sheet_row( $index + 2, $this->row_values( $entry ) );
		}

		return implode( '', $rows );
	}

	/**
	 * One SpreadsheetML row of inline-string cells.
	 *
	 * @param int      $number 1-based row number.
	 * @param string[] $values Cell values.
	 * @return string
	 */
	private function sheet_row( $number, array $values ) {
		$cells = '';
		foreach ( $values as $value ) {
			$cells .= '<c t="inlineStr"><is><t xml:space="preserve">' . $this->xml_text( $value ) . '</t></is></c>';
		}
		return '<row r="' . (int) $number . '">' . $cells . '</row>';
	}

	/**
	 * Escape a value for XML text content, dropping control characters XML 1.0
	 * cannot carry.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private function xml_text( $value ) {
		$value = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $value );
		return htmlspecialchars( $value, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}
}
