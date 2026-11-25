<?php
/**
 * Several labels, one file.
 *
 * @package Estonian_Shipping_Methods_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Puts a batch of carrier labels into one PDF.
 *
 * A shopkeeper printing a screen of orders should press print once, not once
 * per carrier, so the labels are stitched together before they are streamed.
 *
 * This is the one part of the plugin that needs a library from composer. A
 * shop that installed from the wordpress.org zip and never ran composer
 * install still prints one carrier's labels perfectly well - they come back
 * as a finished PDF - and only the stitching is unavailable. So the absence
 * is reported, not fatal.
 */
class WC_ESM_Pdf_Merger {

	/**
	 * Whether the library is here.
	 *
	 * @return bool
	 */
	public static function is_available() {
		return class_exists( '\setasign\Fpdi\Fpdi' );
	}

	/**
	 * What to tell a shop that has not got it.
	 *
	 * @return string
	 */
	public static function missing_notice() {
		return __(
			'Estonian Shipping Methods: labels that come in more than one file cannot be merged into a single PDF until the PDF library is installed. Run composer install in the plugin directory. Until then only the first file prints, and the rest are named as not printed.',
			'wc-estonian-shipping-methods'
		);
	}

	/**
	 * Merge PDFs into one, and say which did not make it in.
	 *
	 * A document left out is reported rather than lost quietly: the labels
	 * in it were never printed, and the caller must not mark them so.
	 *
	 * @param array $pdfs PDF documents, as bytes, keyed however the caller
	 *                    likes.
	 *
	 * @return array pdf: the merged document, '' when nothing made it in;
	 *               dropped: the keys of the documents left out.
	 */
	public static function merge( $pdfs ) {
		$pdfs    = (array) $pdfs;
		$usable  = array_filter( $pdfs, 'strlen' );
		$dropped = array_keys( array_diff_key( $pdfs, $usable ) );

		if ( ! $usable ) {
			return array(
				'pdf'     => '',
				'dropped' => $dropped,
			);
		}

		// One label is handed back as it came. Re-encoding a carrier's own
		// PDF risks losing something for no gain, and this is the common
		// case: most orders are one parcel with one carrier.
		if ( 1 === count( $usable ) || ! self::is_available() ) {
			$first = array_key_first( $usable );

			return array(
				'pdf'     => $usable[ $first ],
				'dropped' => array_merge( $dropped, array_values( array_diff( array_keys( $usable ), array( $first ) ) ) ),
			);
		}

		$merged = new \setasign\Fpdi\Fpdi();
		$added  = 0;

		foreach ( $usable as $key => $pdf ) {
			$pages = self::append( $merged, $pdf );

			if ( 0 === $pages ) {
				$dropped[] = $key;
			}

			$added += $pages;
		}

		return array(
			'pdf'     => $added ? $merged->Output( 'S' ) : '',
			'dropped' => $dropped,
		);
	}

	/**
	 * Append one document's pages to the merged one.
	 *
	 * A file that will not open is skipped rather than taken as fatal: one
	 * carrier answering with an error page must not stop the other carriers'
	 * labels from printing.
	 *
	 * @param \setasign\Fpdi\Fpdi $merged Document being built.
	 * @param string              $pdf    One document's bytes.
	 *
	 * @return int How many pages were added.
	 */
	protected static function append( $merged, $pdf ) {
		$file = wp_tempnam( 'wc-esm-label' );

		if ( ! $file ) {
			return 0;
		}

		$added = 0;

		try {
			file_put_contents( $file, $pdf ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

			$pages = $merged->setSourceFile( $file );

			for ( $page = 1; $page <= $pages; $page++ ) {
				$template = $merged->importPage( $page );
				$size     = $merged->getTemplateSize( $template );

				$merged->AddPage( $size['orientation'], array( $size['width'], $size['height'] ) );
				$merged->useTemplate( $template );

				$added++;
			}
		} catch ( \Throwable $e ) {
			// Not a PDF, or one this library cannot read. Skip it.
			$added = 0;
		}

		unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink

		return $added;
	}
}
