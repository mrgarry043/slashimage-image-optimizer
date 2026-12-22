<?php
/**
 * Repairs for images that earlier versions left in a bad state. Nothing here
 * runs on its own: the user starts it from the Tools tab or with WP-CLI.
 *
 * - Partly optimized (1.2.1 on WordPress 7.1): the worker could start before the
 *   browser had finished an upload, so only one file was optimized. Repairing
 *   sends the missing files to the API, which uses credits.
 * - Renamed thumbnails (Smart restore before 1.2.3): photo-1024x683.jpg became
 *   photo-scaled-1024x683.jpg, so posts with the old address show a broken
 *   image. Repairing copies the file back to the old name; no credits.
 *
 * @package SlashImage
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Slash_Image_Repair {

	const MIME_TYPES = array( 'image/jpeg', 'image/png', 'image/webp', 'image/avif' );

	const BATCH_SIZE = 200;

	/** Seconds per batch, checked between attachments. */
	const TIME_BUDGET_SEC = 10;

	/**
	 * Whether an image is only partly optimized, and what completing it costs.
	 *
	 * 'original': the optimized file is the one WordPress now keeps as
	 * original_image, so the attached file and every sub-size are untouched.
	 * 'sizes': the main image is done and its sub-sizes are not.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{type:string,credits:int}|null Null when there is nothing to repair.
	 */
	public static function diagnose_partial( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		$full_key      = Slash_Image_Media_Handler::FULL_SIZE_KEY;
		$data          = get_post_meta( $attachment_id, Slash_Image_Media_Handler::META_DATA_KEY, true );
		if ( ! is_array( $data ) || empty( $data['optimized'] ) || empty( $data['per_size'][ $full_key ] )
			|| ! in_array( get_post_mime_type( $attachment_id ), self::MIME_TYPES, true )
			|| '' !== (string) get_post_meta( $attachment_id, Slash_Image_Migrate::META_MIGRATED_FROM, true )
			|| '' !== Slash_Image_Media_Handler::awaiting_finalize_status( $attachment_id ) ) {
			return null;
		}

		$processed = isset( $data['processed_sizes'] ) ? (array) $data['processed_sizes'] : array();
		$targets   = Slash_Image_Media_Handler::targets_for( $attachment_id );
		$missing   = array_diff_key( $targets, array_flip( $processed ) );
		if ( array( $full_key ) !== $processed ) {
			// A repair that stopped half-way because the credits or the key ran out.
			// Any other gap is not this bug: a size added later, or one that failed.
			$failed  = isset( $data['failed_sizes'] ) ? (array) $data['failed_sizes'] : array();
			$missing = array_filter(
				$missing,
				static function ( $size_key ) use ( $failed ) {
					return isset( $failed[ $size_key ]['code'] )
						&& in_array( $failed[ $size_key ]['code'], Slash_Image_Media_Handler::FATAL_ATTACHMENT_CODES, true );
				},
				ARRAY_FILTER_USE_KEY
			);
		}

		$attached = (string) get_attached_file( $attachment_id );
		$original = (string) wp_get_original_image_path( $attachment_id );
		$source   = self::processed_file( $data['per_size'][ $full_key ] );
		if ( '' === $source ) {
			// The record does not name the file. Only safe with one candidate.
			if ( $attached !== $original ) {
				return null;
			}
			$source = $attached;
		}

		// Same rule Restore uses to decide where a backup belongs.
		$target = Slash_Image_Restore::decide_restore_target( $source, $attached, $original );
		if ( 'original_image' === $target && ! empty( $targets ) ) {
			return array(
				'type'    => 'original',
				'credits' => count( $targets ),
			);
		}
		if ( 'attached' === $target && ! empty( $missing ) ) {
			return array(
				'type'    => 'sizes',
				'credits' => count( $missing ),
			);
		}
		return null;
	}

	/**
	 * The file an optimize record says it processed, or '' when it does not say.
	 *
	 * @param array $entry A per_size entry.
	 * @return string
	 */
	private static function processed_file( array $entry ) {
		$wrote = isset( $entry['wrote'] ) && is_array( $entry['wrote'] ) ? $entry['wrote'] : array();
		if ( isset( $wrote['original_format'] ) && 'skipped_pre_optimized' !== $wrote['original_format'] ) {
			return (string) $wrote['original_format'];
		}
		foreach ( array( 'webp', 'avif' ) as $variant ) {
			if ( ! empty( $wrote[ $variant ] ) ) {
				return substr( (string) $wrote[ $variant ], 0, -5 );
			}
		}
		return '';
	}

	/**
	 * Complete a partly optimized image. Calls the API.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array Same shape as Slash_Image_Media_Handler::reprocess_attachment().
	 */
	public static function repair_partial( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		$found         = self::diagnose_partial( $attachment_id );

		if ( null !== $found && 'sizes' === $found['type'] ) {
			return Slash_Image_Media_Handler::complete_missing_sizes( $attachment_id );
		}

		if ( null !== $found ) {
			$restored = Slash_Image_Restore::restore_attachment( $attachment_id );
			if ( empty( $restored['ok'] ) ) {
				if ( 'no_backup' !== $restored['code'] ) {
					return $restored;
				}
				// The original stays compressed: nothing kept a copy of it. The
				// attached file and the sub-sizes were never touched, so they can be
				// optimized normally.
				Slash_Image_Restore::discard_optimization( $attachment_id );
			}
		}

		// Also reached by a retried row whose first try removed the old record and
		// then failed. An image that needs nothing returns 'already_optimized'.
		return Slash_Image_Media_Handler::reprocess_attachment( $attachment_id );
	}

	/**
	 * Thumbnail names a Smart restore before 1.2.3 took away.
	 *
	 * WordPress names every sub-size after the original upload, so an image whose
	 * sub-sizes are ALL named after the attached -scaled file went through that
	 * restore. One size in the normal form means it did not: some shop plugins
	 * add their own sizes named after the -scaled file.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string,string> Missing file name => absolute path to copy from.
	 */
	public static function renamed_thumbnails( $attachment_id ) {
		$meta     = wp_get_attachment_metadata( (int) $attachment_id );
		$attached = (string) get_attached_file( (int) $attachment_id );
		if ( ! is_array( $meta ) || empty( $meta['original_image'] ) || empty( $meta['sizes'] ) || ! is_array( $meta['sizes'] ) || '' === $attached ) {
			return array();
		}

		$dir      = trailingslashit( dirname( $attached ) );
		$original = pathinfo( wp_basename( (string) $meta['original_image'] ), PATHINFO_FILENAME );
		$renamed  = pathinfo( $attached, PATHINFO_FILENAME );
		if ( 0 !== strpos( $renamed, $original . '-' ) ) {
			return array();
		}

		$found = array();
		foreach ( $meta['sizes'] as $size ) {
			$file = wp_basename( (string) ( $size['file'] ?? '' ) );
			if ( ! preg_match( '/^' . preg_quote( $renamed, '/' ) . '(-\d+x\d+\.[a-z0-9]+)$/i', $file, $m ) ) {
				return array();
			}
			$old = $original . $m[1];
			if ( ! file_exists( $dir . $old ) && is_readable( $dir . $file ) ) {
				$found[ $old ] = $dir . $file;
			}
		}
		return $found;
	}

	/**
	 * Copy renamed thumbnails back to their old names. Copies rather than moves:
	 * posts written since the restore use the new names.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return int Files created.
	 */
	public static function repair_names( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		$created       = array();
		foreach ( self::renamed_thumbnails( $attachment_id ) as $name => $source ) {
			if ( @copy( $source, trailingslashit( dirname( $source ) ) . $name ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed copy is not counted, and the next check finds it again.
				$created[] = $name;
			}
		}
		if ( ! empty( $created ) ) {
			$known = get_post_meta( $attachment_id, Slash_Image_Restore::REPAIRED_NAMES_META_KEY, true );
			update_post_meta( $attachment_id, Slash_Image_Restore::REPAIRED_NAMES_META_KEY, array_values( array_unique( array_merge( is_array( $known ) ? $known : array(), $created ) ) ) );
		}
		return count( $created );
	}

	/**
	 * Check, or repair, one page of attachments after $after in ID order.
	 *
	 * @param int    $after  Cursor: only IDs above this are read.
	 * @param string $action 'scan' to count, 'names' to put thumbnail names back,
	 *                       'partial' to queue partly optimized images.
	 * @return array{cursor:int,done:bool,partial:int,credits:int,names:int}
	 */
	public static function run_batch( $after, $action ) {
		$ids    = self::next_ids( (int) $after, self::BATCH_SIZE );
		$start  = microtime( true );
		$result = array(
			'cursor'  => (int) $after,
			'done'    => false,
			'partial' => 0,
			'credits' => 0,
			'names'   => 0,
		);
		$read   = 0;

		if ( ! empty( $ids ) ) {
			update_meta_cache( 'post', $ids );
		}
		foreach ( $ids as $id ) {
			if ( $read > 0 && microtime( true ) - $start >= self::TIME_BUDGET_SEC ) {
				break;
			}
			if ( 'partial' !== $action ) {
				$names            = 'names' === $action ? self::repair_names( $id ) : count( self::renamed_thumbnails( $id ) );
				$result['names'] += $names > 0 ? 1 : 0;
			}
			if ( 'names' !== $action ) {
				$found = self::diagnose_partial( $id );
				if ( null !== $found ) {
					++$result['partial'];
					$result['credits'] += $found['credits'];
					if ( 'partial' === $action ) {
						self::enqueue( $id );
					}
				}
			}
			$result['cursor'] = $id;
			++$read;
		}

		$result['done'] = count( $ids ) === $read && $read < self::BATCH_SIZE;
		return $result;
	}

	/**
	 * Queue one image for the background worker.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	private static function enqueue( $attachment_id ) {
		Slash_Image_Bulk_Processor::clear_failed_for( array( $attachment_id ) );
		if ( Slash_Image_Queue::enqueue( $attachment_id, Slash_Image_Queue::SOURCE_REPAIR, Slash_Image_Queue::PRIORITY_MANUAL ) > 0 ) {
			update_post_meta( $attachment_id, Slash_Image_Bulk_Processor::STATUS_META_KEY, Slash_Image_Bulk_Processor::STATUS_QUEUED );
		}
	}

	/**
	 * @param int $after Cursor.
	 * @param int $limit Page size.
	 * @return int[] Image attachment IDs above $after, ascending.
	 */
	public static function next_ids( $after, $limit ) {
		global $wpdb;

		return array_map(
			'intval',
			$wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts}
					  WHERE post_type = 'attachment'
					    AND post_mime_type IN ( %s, %s, %s, %s )
					    AND ID > %d
					  ORDER BY ID ASC
					  LIMIT %d",
					self::MIME_TYPES[0],
					self::MIME_TYPES[1],
					self::MIME_TYPES[2],
					self::MIME_TYPES[3],
					(int) $after,
					(int) $limit
				)
			)
		);
	}
}
