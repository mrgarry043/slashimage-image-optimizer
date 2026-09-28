<?php
/**
 * One-time recompute of _slash_image_best_format_bytes for WebP and AVIF
 * attachments optimized before 1.2.2.
 *
 * 1.2.2 made the best-format figure delivery-aware
 * (Slash_Image_Media_Handler::best_format_bytes()): a variant that is never
 * served no longer counts. The only stored rows that change are WebP and AVIF
 * attachments. In practice that is an AVIF optimized with AVIF off, which
 * counted a WebP nobody receives. Every value is recomputed from the stored
 * per_size figures, with no API access, and written only when it differs.
 *
 * One filesystem step, for WebP uploads only: 1.2.1 wrote an AVIF beside every
 * size and never served it, while 1.2.2 serves it. Any such AVIF that is not
 * smaller than its WebP is deleted under the strict conditions in
 * prune_oversized_webp_avif(), and the stats are recomputed after.
 *
 * Runs off the request path as a self-chaining single WP-Cron event, one
 * ID-paged batch per run under a time budget. The marker option holds the
 * resume cursor while in progress and DONE once the walk has finished, so a
 * finished site pays one autoloaded option read per request and nothing else.
 *
 * @package SlashImage
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Slash_Image_Stats_Recompute {

	/** Marker option: the ID cursor (int) while running, DONE when finished. Autoloaded. */
	const OPTION = 'slash_image_best_format_recompute';

	const DONE = 'done';

	const CRON_HOOK = 'slash_image_best_format_recompute';

	const BATCH_SIZE = 200;

	/** Seconds per run (filter: slash_image_best_format_recompute_budget), checked between attachments. */
	const TIME_BUDGET_SEC = 10;

	/** Delay before the next batch, in seconds. */
	const CHAIN_DELAY_SEC = 30;

	const MIME_TYPES = array( 'image/webp', 'image/avif' );

	public function __construct() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_batch' ) );
	}

	/**
	 * Schedule the next batch unless the recompute has finished. Called on every
	 * load, so it must stay cheap: one autoloaded option read once DONE.
	 *
	 * The option is created on first sight (cursor 0, autoloaded) so that a
	 * missing option does not cost a query on every request until the first run.
	 *
	 * @return void
	 */
	public static function maybe_schedule() {
		$state = get_option( self::OPTION, null );
		if ( self::DONE === $state ) {
			return;
		}
		if ( null === $state ) {
			add_option( self::OPTION, 0, '', true );
		}
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + self::CHAIN_DELAY_SEC, self::CRON_HOOK );
		}
	}

	/**
	 * Cron handler: process one batch from the stored cursor, record progress,
	 * and chain the next batch until the walk is done.
	 *
	 * @return array|null The batch result, or null when already done.
	 */
	public static function run_batch() {
		$state = get_option( self::OPTION, 0 );
		if ( self::DONE === $state ) {
			return null;
		}

		$budget = max( 1, (int) apply_filters( 'slash_image_best_format_recompute_budget', self::TIME_BUDGET_SEC ) );
		$result = self::process( (int) $state, self::BATCH_SIZE, $budget );

		update_option( self::OPTION, $result['done'] ? self::DONE : (int) $result['cursor'], true );

		if ( $result['written'] > 0 ) {
			// The library totals are a short-TTL cache; show the new figures now.
			delete_transient( Slash_Image_Bulk_Processor::STATS_CACHE_TRANSIENT );
		}

		if ( ! $result['done'] ) {
			wp_schedule_single_event( time() + self::CHAIN_DELAY_SEC, self::CRON_HOOK );
		}

		return $result;
	}

	/**
	 * Recompute one page of candidates after $after.
	 *
	 * Same cursor contract as the migration batches: the cursor is the highest ID
	 * actually processed ($after when none was), and done means every fetched ID
	 * was processed AND the page came back short. A budget stop therefore never
	 * skips an ID. The first ID of a page is always processed, so a run never
	 * makes zero progress.
	 *
	 * @param int   $after      Process IDs strictly greater than this.
	 * @param int   $limit      Page size.
	 * @param float $budget_sec Wall-time budget, checked between attachments.
	 * @return array{cursor:int,done:bool,processed:int,written:int}
	 */
	public static function process( $after, $limit, $budget_sec ) {
		$after = (int) $after;
		$limit = max( 1, (int) $limit );
		$page  = self::next_candidates( $after, $limit );
		$start = microtime( true );

		if ( ! empty( $page ) ) {
			update_meta_cache( 'post', array_keys( $page ) );
		}

		$cursor    = $after;
		$processed = 0;
		$written   = 0;
		foreach ( $page as $id => $mime ) {
			if ( $processed > 0 && ( microtime( true ) - $start ) >= (float) $budget_sec ) {
				break;
			}
			if ( self::recompute_one( $id, $mime ) ) {
				++$written;
			}
			$cursor = (int) $id;
			++$processed;
		}

		return array(
			'cursor'    => $cursor,
			'done'      => ( count( $page ) === $processed ) && ( count( $page ) < $limit ),
			'processed' => $processed,
			'written'   => $written,
		);
	}

	/**
	 * Recompute one attachment's best-format bytes from its stored per_size and
	 * write it only when the value changed.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $mime          Its post_mime_type.
	 * @return bool Whether a new value was written.
	 */
	public static function recompute_one( $attachment_id, $mime ) {
		$attachment_id = (int) $attachment_id;
		$data          = get_post_meta( $attachment_id, Slash_Image_Media_Handler::META_DATA_KEY, true );
		if ( ! is_array( $data ) || empty( $data['per_size'] ) || ! is_array( $data['per_size'] ) ) {
			return false;
		}

		$format  = Slash_Image_Media_Handler::format_of_mime( $mime );
		$written = false;

		// 1.2.1 wrote an AVIF beside every WebP upload's sizes and never served
		// it. 1.2.2 serves it, so remove the ones a visitor would pay for.
		if ( 'webp' === $format ) {
			$pruned = self::prune_oversized_webp_avif( $data );
			if ( $pruned !== $data ) {
				$data = $pruned;
				update_post_meta( $attachment_id, Slash_Image_Media_Handler::META_DATA_KEY, $data );
				$written = true;
			}
		}

		$new = Slash_Image_Media_Handler::best_format_bytes( $data['per_size'], $format );
		$old = get_post_meta( $attachment_id, Slash_Image_Media_Handler::META_BEST_FORMAT_BYTES_KEY, true );
		if ( (string) $new !== (string) $old ) {
			update_post_meta( $attachment_id, Slash_Image_Media_Handler::META_BEST_FORMAT_BYTES_KEY, $new );
			$written = true;
		}
		return $written;
	}

	/**
	 * Delete the 1.2.1-era AVIF siblings of a WebP upload that are not smaller
	 * than the WebP they would be served instead of, and record that in the
	 * optimize data.
	 *
	 * 1.2.1 never served a WebP upload's AVIF, so these cost nothing until
	 * 1.2.2's resolver started serving them; an oversized one would make AVIF
	 * browsers download more than the WebP they got before. A file is deleted
	 * only when ALL of these hold:
	 *   - the per_size entry records that the plugin wrote this exact file;
	 *   - it is a double-extension name (photo.webp.avif) of a .webp file, so it
	 *     is ours and never another plugin's single-extension photo.avif;
	 *   - it sits inside the uploads directory;
	 *   - its size is at least that of the .webp served for the same size.
	 *
	 * @param array $data The _slash_image_data blob of a WebP attachment.
	 * @return array The blob, updated for every deleted file.
	 */
	public static function prune_oversized_webp_avif( array $data ) {
		$uploads = wp_get_upload_dir();
		$base    = ( ! empty( $uploads['basedir'] ) ) ? realpath( $uploads['basedir'] ) : false;
		if ( false === $base || empty( $data['per_size'] ) || ! is_array( $data['per_size'] ) ) {
			return $data;
		}
		$base = trailingslashit( wp_normalize_path( $base ) );

		$changed = false;
		foreach ( $data['per_size'] as $size_key => $entry ) {
			if ( ! is_array( $entry ) || 'webp' !== Slash_Image_Media_Handler::per_size_format( $entry, 'webp' ) ) {
				continue;
			}
			$avif = isset( $entry['wrote']['avif'] ) && is_string( $entry['wrote']['avif'] ) ? $entry['wrote']['avif'] : '';
			if ( '' === $avif || ! preg_match( '/\.webp\.avif$/i', $avif ) ) {
				continue;
			}
			$webp      = substr( $avif, 0, -5 );
			$real_avif = realpath( $avif );
			$real_webp = realpath( $webp );
			if ( false === $real_avif || false === $real_webp
				|| 0 !== strpos( wp_normalize_path( $real_avif ), $base )
				|| wp_normalize_path( $real_webp ) . '.avif' !== wp_normalize_path( $real_avif ) ) {
				continue;
			}
			clearstatcache( true, $real_avif );
			if ( filesize( $real_avif ) < filesize( $real_webp ) ) {
				continue;
			}

			wp_delete_file( $real_avif );
			clearstatcache( true, $real_avif );
			if ( file_exists( $real_avif ) ) {
				continue;
			}
			unset( $data['per_size'][ $size_key ]['wrote']['avif'] );
			$data['per_size'][ $size_key ]['avif_kb']                  = 0;
			$data['per_size'][ $size_key ]['variants_dropped']['avif'] = 'not_smaller_than_optimized';
			$changed = true;
		}

		if ( $changed ) {
			$count = 0;
			$total = 0;
			foreach ( $data['per_size'] as $entry ) {
				$kb = is_array( $entry ) ? (int) ( $entry['avif_kb'] ?? 0 ) : 0;
				if ( $kb > 0 ) {
					++$count;
					$total += $kb;
				}
			}
			$data['avif_count']    = $count;
			$data['avif_total_kb'] = $total;
			$data['avif_size_kb']  = $total;
		}
		return $data;
	}

	/**
	 * The next page of WebP/AVIF attachments that carry a best-format figure,
	 * after $after in ID order. Same shape as
	 * Slash_Image_Restore::next_backed_up_ids(): primary-key range, joined to the
	 * indexed postmeta key.
	 *
	 * @param int $after Cursor.
	 * @param int $limit Page size.
	 * @return array<int,string> attachment ID => post_mime_type, ascending by ID.
	 */
	private static function next_candidates( $after, $limit ) {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT DISTINCT p.ID, p.post_mime_type
				   FROM {$wpdb->posts} p
				   INNER JOIN {$wpdb->postmeta} m
				     ON m.post_id = p.ID AND m.meta_key = %s
				  WHERE p.post_type = 'attachment'
				    AND p.post_mime_type IN ( %s, %s )
				    AND p.ID > %d
				  ORDER BY p.ID ASC
				  LIMIT %d",
				Slash_Image_Media_Handler::META_BEST_FORMAT_BYTES_KEY,
				self::MIME_TYPES[0],
				self::MIME_TYPES[1],
				(int) $after,
				(int) $limit
			),
			ARRAY_A
		);

		$page = array();
		foreach ( (array) $rows as $row ) {
			$page[ (int) $row['ID'] ] = (string) $row['post_mime_type'];
		}
		return $page;
	}
}
