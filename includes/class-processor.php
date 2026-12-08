<?php
/**
 * Core native WP_Image_Editor processing, staging, and commit engine.
 *
 * @package Optify
 */

declare(strict_types=1);

namespace Optify;

use Throwable;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Processor
 */
class Processor {

	private const MAX_DIM       = 8000;
	private const MAX_PIXELS    = 40000000;
	private const ALLOWED_MIMES = array( 'image/jpeg', 'image/png' );
	private const ALLOWED_MODES = array( 'compress', 'resize', 'resize_crop' );

	/**
	 * Settings service.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings instance.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Register upload and cleanup hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_filter( 'wp_handle_upload', array( $this, 'handle_runtime_upload' ), 20, 1 );
		add_action( 'optify_cleanup_staging', array( $this, 'purge_stale_staging' ) );
	}

	/**
	 * Ensure and return the protected staging directory path.
	 *
	 * @return string
	 */
	public function get_staging_dir(): string {
		$upload = wp_upload_dir();
		$dir    = trailingslashit( $upload['basedir'] ) . 'optify-staging/';

		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			$this->protect_staging_dir( $dir );
		}

		return $dir;
	}

	/**
	 * Resolve a staged filename strictly within the staging directory.
	 *
	 * @param string $filename Staged filename.
	 * @return string|null
	 */
	public function get_valid_staged_path( string $filename ): ?string {
		$safe_name = basename( $filename );
		if ( '' === $safe_name || 0 !== strpos( $safe_name, 'optify-' ) ) {
			return null;
		}

		$staging_dir = $this->get_staging_dir();
		$candidate   = $staging_dir . $safe_name;

		if ( ! $this->is_within_dir( $candidate, $staging_dir ) || ! is_file( $candidate ) ) {
			return null;
		}

		$resolved = realpath( $candidate );
		return false !== $resolved ? $resolved : null;
	}

	/**
	 * Optimize newly uploaded JPEG/PNG files when Runtime Auto-Optimizer is enabled.
	 *
	 * @param array<string, mixed> $upload Upload payload from WordPress.
	 * @return array<string, mixed>
	 */
	public function handle_runtime_upload( $upload ) {
		if ( ! $this->is_eligible_runtime_upload( $upload ) ) {
			return $upload;
		}

		$file  = (string) $upload['file'];
		$guard = $this->check_dimensions_guard( $file );
		if ( is_wp_error( $guard ) ) {
			return $upload;
		}

		$opts = $this->settings->get_all();
		$mode = in_array( $opts['runtime_mode'], self::ALLOWED_MODES, true )
			? (string) $opts['runtime_mode']
			: 'compress';

		$args = array(
			'mode'    => $mode,
			'quality' => $this->clamp_quality( (int) $opts['runtime_quality'] ),
			'max_w'   => max( 0, (int) $opts['runtime_max_w'] ),
			'max_h'   => max( 0, (int) $opts['runtime_max_h'] ),
		);

		$saved = $this->process_file( $file, $file, (string) $upload['type'], $args );
		$this->finalize_runtime_file( $saved, $file );

		return $upload;
	}

	/**
	 * Process a single attachment into the staging folder without altering the original file.
	 *
	 * @param int                  $attachment_id Attachment post ID.
	 * @param array<string, mixed> $args          Optimization parameters.
	 * @return array<string, mixed>|WP_Error
	 */
	public function stage_attachment( int $attachment_id, array $args ) {
		$validated = $this->validate_attachment_source( $attachment_id );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		$source = (string) $validated['source'];
		$mime   = (string) $validated['mime'];
		$guard  = $validated['guard'];

		$mode         = in_array( $args['mode'] ?? '', self::ALLOWED_MODES, true ) ? (string) $args['mode'] : 'compress';
		$args['mode'] = $mode;

		clearstatcache( true, $source );
		$orig_size  = (int) filesize( $source );
		$orig_mtime = (int) filemtime( $source );

		$ext         = ( 'image/png' === $mime ) ? 'png' : 'jpg';
		$staged_name = sprintf( 'optify-%d-%s.%s', $attachment_id, $this->generate_token(), $ext );
		$staged_path = $this->get_staging_dir() . $staged_name;

		$result = $this->process_file( $source, $staged_path, $mime, $args );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $this->build_stage_payload(
			$attachment_id,
			$source,
			$mime,
			$mode,
			$guard,
			$orig_size,
			$orig_mtime,
			$staged_path,
			$result
		);
	}

	/**
	 * Commit a staged item in place and update WordPress attachment metadata.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param array<string, mixed> $entry         Staged session entry.
	 * @return true|WP_Error
	 */
	public function commit_staged_item( int $attachment_id, array $entry ) {
		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return new WP_Error( 'invalid_attachment', __( 'Invalid media attachment.', 'optify-image-resize-and-optimisation' ) );
		}

		$staged_path = $this->get_valid_staged_path( (string) ( $entry['staged_file'] ?? '' ) );
		if ( null === $staged_path ) {
			return new WP_Error( 'invalid_stage', __( 'Staged file is missing or expired.', 'optify-image-resize-and-optimisation' ) );
		}

		$attached_file = get_attached_file( $attachment_id );
		if ( ! $attached_file || ! file_exists( $attached_file ) || ! $this->is_within_uploads( $attached_file ) ) {
			wp_delete_file( $staged_path );
			return new WP_Error( 'missing_target', __( 'Original attachment file not found or outside uploads directory.', 'optify-image-resize-and-optimisation' ) );
		}

		return $this->commit_in_place( $attachment_id, $staged_path, $attached_file, $entry );
	}

	/**
	 * Delete a single file from the staging directory.
	 *
	 * @param string $filename Staged filename.
	 * @return void
	 */
	public function delete_staged_file( string $filename ): void {
		$target = $this->get_valid_staged_path( $filename );
		if ( null !== $target ) {
			wp_delete_file( $target );
		}
	}

	/**
	 * Remove abandoned staged files older than $max_age seconds.
	 *
	 * @param int $max_age Age threshold in seconds (0 removes all).
	 * @return void
	 */
	public function purge_stale_staging( int $max_age = 7200 ): void {
		$dir = $this->get_staging_dir();
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$cutoff = time() - $max_age;
		$files  = glob( $dir . 'optify-*' );

		if ( ! is_array( $files ) ) {
			return;
		}

		foreach ( $files as $file ) {
			if ( is_file( $file ) && $this->is_within_dir( $file, $dir ) && ( 0 === $max_age || filemtime( $file ) < $cutoff ) ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Validate eligibility for runtime upload optimization.
	 *
	 * @param mixed $upload Upload array.
	 * @return bool
	 */
	private function is_eligible_runtime_upload( $upload ): bool {
		if ( ! is_array( $upload ) || ! empty( $upload['error'] ) || empty( $upload['file'] ) || empty( $upload['type'] ) ) {
			return false;
		}

		if ( ! in_array( $upload['type'], self::ALLOWED_MIMES, true ) ) {
			return false;
		}

		$opts = $this->settings->get_all();
		if ( empty( $opts['runtime_enabled'] ) ) {
			return false;
		}

		$file = (string) $upload['file'];
		return is_readable( $file ) && wp_is_writable( $file ) && $this->is_within_uploads( $file );
	}

	/**
	 * Move/replace runtime output file safely if WP_Image_Editor saved to a derived path.
	 *
	 * @param array<string, mixed>|WP_Error $saved Result from process_file.
	 * @param string                        $file  Original upload path.
	 * @return void
	 */
	private function finalize_runtime_file( $saved, string $file ): void {
		if ( ! is_wp_error( $saved ) && ! empty( $saved['path'] ) && $saved['path'] !== $file && file_exists( $saved['path'] ) ) {
			clearstatcache( true, $saved['path'] );
			if ( (int) filesize( $saved['path'] ) > 0 ) {
				$this->replace_file_atomically( (string) $saved['path'], $file );
			} else {
				wp_delete_file( (string) $saved['path'] );
			}
		}

		clearstatcache( true, $file );
	}

	/**
	 * Validate attachment type, mime, disk path, and dimension guardrails.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, mixed>|WP_Error
	 */
	private function validate_attachment_source( int $attachment_id ) {
		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return new WP_Error( 'invalid_attachment', __( 'Invalid media attachment.', 'optify-image-resize-and-optimisation' ) );
		}

		$mime = get_post_mime_type( $attachment_id );
		if ( ! in_array( $mime, self::ALLOWED_MIMES, true ) ) {
			return new WP_Error( 'unsupported_mime', __( 'Only JPEG and PNG images are supported.', 'optify-image-resize-and-optimisation' ) );
		}

		$source = get_attached_file( $attachment_id );
		if ( ! $source || ! file_exists( $source ) || ! $this->is_within_uploads( $source ) ) {
			return new WP_Error( 'missing_file', __( 'Source file not found or outside uploads directory.', 'optify-image-resize-and-optimisation' ) );
		}

		$guard = $this->check_dimensions_guard( $source );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}

		return array(
			'source' => $source,
			'mime'   => $mime,
			'guard'  => $guard,
		);
	}

	/**
	 * Build normalized metadata array for a staged preview item.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param string               $source        Source file path.
	 * @param string               $mime          MIME type.
	 * @param string               $mode          Optimization mode.
	 * @param array<string, int>   $guard         Original width/height.
	 * @param int                  $orig_size     Original file bytes.
	 * @param int                  $orig_mtime    Original modified timestamp.
	 * @param string               $staged_path   Expected staged path.
	 * @param array<string, mixed> $result        WP_Image_Editor save result.
	 * @return array<string, mixed>
	 */
	private function build_stage_payload(
		int $attachment_id,
		string $source,
		string $mime,
		string $mode,
		array $guard,
		int $orig_size,
		int $orig_mtime,
		string $staged_path,
		array $result
	): array {
		$actual_path = ! empty( $result['path'] ) && file_exists( $result['path'] ) ? (string) $result['path'] : $staged_path;
		$staged_name = basename( $actual_path );

		clearstatcache( true, $actual_path );
		$new_size   = (int) filesize( $actual_path );
		$diff_bytes = $orig_size - $new_size;
		$diff_pct   = $orig_size > 0 ? round( ( $diff_bytes / $orig_size ) * 100, 1 ) : 0.0;

		$unscaled_backup = function_exists( 'wp_get_original_image_path' )
			? wp_get_original_image_path( $attachment_id )
			: false;
		$has_scaled_dup  = ( $unscaled_backup && $unscaled_backup !== $source && file_exists( $unscaled_backup ) );

		$orig_url = wp_get_attachment_url( $attachment_id );
		$orig_url = $orig_url ? add_query_arg( 'v', $orig_mtime, $orig_url ) : '';

		return array(
			'id'             => $attachment_id,
			'filename'       => basename( $source ),
			'thumb'          => wp_get_attachment_image_url( $attachment_id, 'thumbnail' ) ?: '',
			'orig_url'       => $orig_url,
			'staged_file'    => $staged_name,
			'mime'           => $mime,
			'mode'           => $mode,
			'orig_w'         => (int) $guard['width'],
			'orig_h'         => (int) $guard['height'],
			'orig_bytes'     => $orig_size,
			'new_w'          => (int) $result['width'],
			'new_h'          => (int) $result['height'],
			'new_bytes'      => $new_size,
			'diff_bytes'     => $diff_bytes,
			'diff_pct'       => $diff_pct,
			'has_scaled_dup' => $has_scaled_dup,
		);
	}

	/**
	 * Atomically overwrite original attachment file and sync WordPress metadata.
	 *
	 * @param int                  $attachment_id Attachment ID.
	 * @param string               $staged_path   Validated staged path.
	 * @param string               $attached_file Active attachment file path.
	 * @param array<string, mixed> $entry         Staged session data.
	 * @return true|WP_Error
	 */
	private function commit_in_place( int $attachment_id, string $staged_path, string $attached_file, array $entry ) {
		clearstatcache( true, $staged_path );
		if ( (int) filesize( $staged_path ) <= 0 ) {
			wp_delete_file( $staged_path );
			return new WP_Error( 'empty_stage', __( 'Staged file is empty; original preserved.', 'optify-image-resize-and-optimisation' ) );
		}

		if ( ! $this->replace_file_atomically( $staged_path, $attached_file ) ) {
			return new WP_Error( 'write_failed', __( 'Could not overwrite original file.', 'optify-image-resize-and-optimisation' ) );
		}

		$unscaled = function_exists( 'wp_get_original_image_path' )
			? wp_get_original_image_path( $attachment_id )
			: false;

		$meta = wp_get_attachment_metadata( $attachment_id );
		if ( ! is_array( $meta ) ) {
			$meta = array();
		}

		if ( $unscaled && $unscaled !== $attached_file && file_exists( $unscaled ) && $this->is_within_uploads( $unscaled ) ) {
			wp_delete_file( $unscaled );
			unset( $meta['original_image'] );
		}

		clearstatcache( true, $attached_file );
		$meta['width']    = (int) $entry['new_w'];
		$meta['height']   = (int) $entry['new_h'];
		$meta['filesize'] = (int) filesize( $attached_file );

		wp_update_attachment_metadata( $attachment_id, $meta );

		return true;
	}

	/**
	 * Replace destination file atomically when on the same filesystem.
	 *
	 * @param string $source_path Staged file path.
	 * @param string $dest_path   Destination file path.
	 * @return bool
	 */
	private function replace_file_atomically( string $source_path, string $dest_path ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic local file replacement within uploads directory.
		if ( rename( $source_path, $dest_path ) ) {
			return true;
		}

		if ( copy( $source_path, $dest_path ) ) {
			wp_delete_file( $source_path );
			return true;
		}

		return false;
	}

	/**
	 * Core WP_Image_Editor wrapper supporting compress, proportional resize, and cropped resize.
	 *
	 * @param string               $source      Source file path.
	 * @param string               $dest        Destination file path.
	 * @param string               $target_mime Target MIME type.
	 * @param array<string, mixed> $args        Processing arguments.
	 * @return array<string, mixed>|WP_Error
	 */
	private function process_file( string $source, string $dest, string $target_mime, array $args ) {
		$editor = wp_get_image_editor( $source );
		if ( is_wp_error( $editor ) ) {
			return $editor;
		}

		$mode    = (string) ( $args['mode'] ?? 'compress' );
		$quality = $this->clamp_quality( (int) ( $args['quality'] ?? 80 ) );

		add_filter( 'image_strip_meta', '__return_true', 99 );

		if ( 'resize' === $mode || 'resize_crop' === $mode ) {
			$resized = $this->apply_resize( $editor, $mode, $args );
			if ( is_wp_error( $resized ) ) {
				remove_filter( 'image_strip_meta', '__return_true', 99 );
				return $resized;
			}
		}

		$editor->set_quality( $quality );
		$saved = $editor->save( $dest, $target_mime );

		remove_filter( 'image_strip_meta', '__return_true', 99 );

		return $saved;
	}

	/**
	 * Apply proportional or center-cropped resize without upscaling.
	 *
	 * @param \WP_Image_Editor     $editor Active image editor.
	 * @param string               $mode   Resize mode.
	 * @param array<string, mixed> $args   Resize bounds.
	 * @return true|WP_Error
	 */
	private function apply_resize( $editor, string $mode, array $args ) {
		$size   = $editor->get_size();
		$orig_w = (int) $size['width'];
		$orig_h = (int) $size['height'];
		$max_w  = max( 0, (int) ( $args['max_w'] ?? 0 ) );
		$max_h  = max( 0, (int) ( $args['max_h'] ?? 0 ) );

		$needs_w = ( $max_w > 0 && $orig_w > $max_w );
		$needs_h = ( $max_h > 0 && $orig_h > $max_h );

		if ( ! $needs_w && ! $needs_h ) {
			return true;
		}

		$crop = ( 'resize_crop' === $mode && $max_w > 0 && $max_h > 0 );

		return $editor->resize(
			$max_w > 0 ? $max_w : null,
			$max_h > 0 ? $max_h : null,
			$crop
		);
	}

	/**
	 * Guard against decompression bombs and managed-host 8000px / 40MP memory limits.
	 *
	 * @param string $path File path.
	 * @return array<string, int>|WP_Error
	 */
	private function check_dimensions_guard( string $path ) {
		$info = function_exists( 'wp_getimagesize' ) ? wp_getimagesize( $path ) : false;
		if ( ! is_array( $info ) || empty( $info[0] ) || empty( $info[1] ) ) {
			return new WP_Error( 'invalid_image', __( 'Unable to read image dimensions.', 'optify-image-resize-and-optimisation' ) );
		}

		$width  = (int) $info[0];
		$height = (int) $info[1];

		if ( $width > self::MAX_DIM || $height > self::MAX_DIM || ( $width * $height ) > self::MAX_PIXELS ) {
			return new WP_Error(
				'exceeds_limit',
				sprintf(
					/* translators: 1: image width, 2: image height */
					__( 'Skipped (%1$dx%2$d exceeds 8000px / 40MP host limit).', 'optify-image-resize-and-optimisation' ),
					$width,
					$height
				)
			);
		}

		return array(
			'width'  => $width,
			'height' => $height,
		);
	}

	/**
	 * Write directory protection files into staging folder.
	 *
	 * @param string $dir Staging directory path.
	 * @return void
	 */
	private function protect_staging_dir( string $dir ): void {
		$index_file = $dir . 'index.php';
		if ( ! file_exists( $index_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Creating directory index guard inside plugin-owned staging folder.
			file_put_contents( $index_file, "<?php
// Silence is golden.
" );
		}

		$htaccess = $dir . '.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			$rules = "Options -Indexes
<IfModule mod_authz_core.c>
Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
Deny from all
</IfModule>
";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Creating Apache deny guard inside plugin-owned staging folder.
			file_put_contents( $htaccess, $rules );
		}
	}

	/**
	 * Verify a path resolves inside WordPress uploads directory.
	 *
	 * @param string $path Target path.
	 * @return bool
	 */
	private function is_within_uploads( string $path ): bool {
		$upload = wp_upload_dir();
		if ( empty( $upload['basedir'] ) ) {
			return false;
		}

		return $this->is_within_dir( $path, (string) $upload['basedir'] );
	}

	/**
	 * Verify $path resolves strictly inside $dir using realpath and trailing separator.
	 *
	 * @param string $path Target path.
	 * @param string $dir  Allowed parent directory.
	 * @return bool
	 */
	private function is_within_dir( string $path, string $dir ): bool {
		$real_dir  = realpath( $dir );
		$real_path = realpath( $path );

		if ( false === $real_dir || false === $real_path ) {
			return false;
		}

		$real_dir = rtrim( $real_dir, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;
		return 0 === strpos( $real_path, $real_dir );
	}

	/**
	 * Generate a cryptographically secure random token.
	 *
	 * @return string
	 */
	private function generate_token(): string {
		try {
			return bin2hex( random_bytes( 16 ) );
		} catch ( Throwable $exception ) {
			return wp_generate_password( 24, false, false );
		}
	}

	/**
	 * Clamp image quality to 10..100.
	 *
	 * @param int $quality Raw quality.
	 * @return int
	 */
	private function clamp_quality( int $quality ): int {
		return max( 10, min( 100, $quality ) );
	}
}
