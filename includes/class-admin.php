<?php
/**
 * Admin UI, tabs (Settings first, Optimization second), and authenticated AJAX endpoints.
 *
 * @package Optify
 */

declare(strict_types=1);

namespace Optify;

use WP_Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Admin
 */
class Admin {

	/**
	 * Processor service.
	 *
	 * @var Processor
	 */
	private Processor $processor;

	/**
	 * Settings service.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Compatibility validator.
	 *
	 * @var Compatibility
	 */
	private Compatibility $compatibility;

	/**
	 * Constructor.
	 *
	 * @param Processor     $processor     Processor instance.
	 * @param Settings      $settings      Settings instance.
	 * @param Compatibility $compatibility Compatibility instance.
	 */
	public function __construct( Processor $processor, Settings $settings, Compatibility $compatibility ) {
		$this->processor     = $processor;
		$this->settings      = $settings;
		$this->compatibility = $compatibility;
	}

	/**
	 * Register admin menus, assets, and AJAX endpoints.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		add_action( 'wp_ajax_optify_fetch_media', array( $this, 'ajax_fetch_media' ) );
		add_action( 'wp_ajax_optify_stage_item', array( $this, 'ajax_stage_item' ) );
		add_action( 'wp_ajax_optify_view_staged', array( $this, 'ajax_view_staged' ) );
		add_action( 'wp_ajax_optify_commit_batch', array( $this, 'ajax_commit_batch' ) );
		add_action( 'wp_ajax_optify_discard_staging', array( $this, 'ajax_discard_staging' ) );
	}

	/**
	 * Add submenu under Media.
	 *
	 * @return void
	 */
	public function register_menu(): void {
		add_media_page(
			__( 'Optify', 'optify-image-resize-and-optimisation' ),
			__( 'Optify', 'optify-image-resize-and-optimisation' ),
			'manage_options',
			'optify',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Enqueue styles and scripts strictly on the Optify admin screen.
	 *
	 * @param string $hook_suffix Current admin screen hook.
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( 'media_page_optify' !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style( 'optify-admin', OPTIFY_URL . 'assets/admin.css', array(), OPTIFY_VERSION );
		wp_enqueue_script( 'optify-admin', OPTIFY_URL . 'assets/admin.js', array(), OPTIFY_VERSION, true );

		wp_localize_script(
			'optify-admin',
			'optifyConfig',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'optify_ajax_nonce' ),
				'maxBatch' => OPTIFY_MAX_BATCH,
				'i18n'     => array(
					'selected'         => __( 'selected', 'optify-image-resize-and-optimisation' ),
					'loading'          => __( 'Loading...', 'optify-image-resize-and-optimisation' ),
					'loadFailed'       => __( 'Failed to load images.', 'optify-image-resize-and-optimisation' ),
					'noImages'         => __( 'No JPEG/PNG images found.', 'optify-image-resize-and-optimisation' ),
					'networkError'     => __( 'Network error loading images.', 'optify-image-resize-and-optimisation' ),
					'cropDimsRequired' => __( 'Cropped resize requires both Max Width and Max Height greater than 0.', 'optify-image-resize-and-optimisation' ),
					'saveBtn'          => __( 'Save Optimized', 'optify-image-resize-and-optimisation' ),
					'compareBtn'       => __( 'Compare', 'optify-image-resize-and-optimisation' ),
					'scaledNote'       => __( 'Redundant unscaled original will also be removed', 'optify-image-resize-and-optimisation' ),
					'discardedMsg'     => __( 'Staged previews discarded. Original files untouched.', 'optify-image-resize-and-optimisation' ),
					'commitError'      => __( 'Network error while saving.', 'optify-image-resize-and-optimisation' ),
				),
			)
		);
	}

	/**
	 * Render main Optify admin page (Settings tab first, Optimization tab second).
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'optify-image-resize-and-optimisation' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation tab switch.
		$requested_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings';
		$tab           = ( 'optimization' === $requested_tab ) ? 'optimization' : 'settings';
		?>
		<div class="wrap optify-wrap">
			<h1><?php esc_html_e( 'Optify — Image Resize & Optimisation', 'optify-image-resize-and-optimisation' ); ?></h1>

			<nav class="nav-tab-wrapper">
				<a href="<?php echo esc_url( admin_url( 'upload.php?page=optify&tab=settings' ) ); ?>"
				   class="nav-tab <?php echo 'settings' === $tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Settings', 'optify-image-resize-and-optimisation' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'upload.php?page=optify&tab=optimization' ) ); ?>"
				   class="nav-tab <?php echo 'optimization' === $tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Optimization', 'optify-image-resize-and-optimisation' ); ?>
				</a>
			</nav>

			<?php
			if ( 'optimization' === $tab ) {
				$this->render_optimization_tab();
			} else {
				$this->render_settings_tab();
			}
			?>
		</div>
		<?php
	}

	/**
	 * Render Settings tab with Runtime options, big_image_size_threshold toggle, and Compatibility card.
	 *
	 * @return void
	 */
	private function render_settings_tab(): void {
		$opts   = $this->settings->get_all();
		$report = $this->compatibility->evaluate();
		?>
		<div class="optify-settings-layout">
			<form method="post" action="options.php" class="optify-settings-form">
				<?php settings_fields( 'optify_settings_group' ); ?>
				<h2><?php esc_html_e( 'Runtime & Upload Settings', 'optify-image-resize-and-optimisation' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Runtime Auto-Optimizer', 'optify-image-resize-and-optimisation' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( OPTIFY_OPTION ); ?>[runtime_enabled]" value="1" <?php checked( (int) $opts['runtime_enabled'], 1 ); ?>>
								<?php esc_html_e( 'Optimize new JPEG/PNG uploads automatically', 'optify-image-resize-and-optimisation' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'Off by default. Preserves original file format and runs before WordPress generates 2560px -scaled copies.', 'optify-image-resize-and-optimisation' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Disable WordPress Auto-Scaling', 'optify-image-resize-and-optimisation' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( OPTIFY_OPTION ); ?>[disable_wp_big_scaled]" value="1" <?php checked( (int) $opts['disable_wp_big_scaled'], 1 ); ?>>
								<?php esc_html_e( 'Disable native 2560px big_image_size_threshold (-scaled copies)', 'optify-image-resize-and-optimisation' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'Applies the big_image_size_threshold filter directly from Optify so you do not need to edit your theme functions.php.', 'optify-image-resize-and-optimisation' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Runtime Mode', 'optify-image-resize-and-optimisation' ); ?></th>
						<td>
							<select name="<?php echo esc_attr( OPTIFY_OPTION ); ?>[runtime_mode]">
								<option value="compress" <?php selected( (string) $opts['runtime_mode'], 'compress' ); ?>><?php esc_html_e( 'Compress Only (keep dimensions)', 'optify-image-resize-and-optimisation' ); ?></option>
								<option value="resize" <?php selected( (string) $opts['runtime_mode'], 'resize' ); ?>><?php esc_html_e( 'Resize + Compress (no crop)', 'optify-image-resize-and-optimisation' ); ?></option>
								<option value="resize_crop" <?php selected( (string) $opts['runtime_mode'], 'resize_crop' ); ?>><?php esc_html_e( 'Resize + Compress (cropped)', 'optify-image-resize-and-optimisation' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Compression Quality', 'optify-image-resize-and-optimisation' ); ?></th>
						<td>
							<input type="number" name="<?php echo esc_attr( OPTIFY_OPTION ); ?>[runtime_quality]" value="<?php echo esc_attr( (string) $opts['runtime_quality'] ); ?>" min="10" max="100" class="small-text"> %
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Max Dimensions (Resize modes)', 'optify-image-resize-and-optimisation' ); ?></th>
						<td>
							<input type="number" name="<?php echo esc_attr( OPTIFY_OPTION ); ?>[runtime_max_w]" value="<?php echo esc_attr( (string) $opts['runtime_max_w'] ); ?>" min="0" class="small-text">
							<?php esc_html_e( 'px (Width)', 'optify-image-resize-and-optimisation' ); ?> &times;
							<input type="number" name="<?php echo esc_attr( OPTIFY_OPTION ); ?>[runtime_max_h]" value="<?php echo esc_attr( (string) $opts['runtime_max_h'] ); ?>" min="0" class="small-text">
							<?php esc_html_e( 'px (Height)', 'optify-image-resize-and-optimisation' ); ?>
							<p class="description">
								<?php esc_html_e( 'Use 0 on either side to constrain only one axis (no-crop mode). Cropped mode requires both values > 0. Images are never upscaled.', 'optify-image-resize-and-optimisation' ); ?>
							</p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save Settings', 'optify-image-resize-and-optimisation' ) ); ?>
			</form>

			<?php $this->render_compatibility_card( $report ); ?>
		</div>
		<?php
	}

	/**
	 * Render live System Compatibility status card.
	 *
	 * @param array<string, mixed> $report Evaluated compatibility data.
	 * @return void
	 */
	private function render_compatibility_card( array $report ): void {
		$status_class = ! empty( $report['compatible'] ) ? 'optify-badge-ok' : 'optify-badge-fail';
		$status_label = ! empty( $report['compatible'] )
			? __( 'Compatible', 'optify-image-resize-and-optimisation' )
			: __( 'Action Required', 'optify-image-resize-and-optimisation' );
		?>
		<div class="optify-compat-card">
			<div class="optify-compat-header">
				<h2><?php esc_html_e( 'System Compatibility', 'optify-image-resize-and-optimisation' ); ?></h2>
				<span class="optify-badge <?php echo esc_attr( $status_class ); ?>"><?php echo esc_html( $status_label ); ?></span>
			</div>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Requirement', 'optify-image-resize-and-optimisation' ); ?></th>
						<th><?php esc_html_e( 'Detected', 'optify-image-resize-and-optimisation' ); ?></th>
						<th><?php esc_html_e( 'Minimum', 'optify-image-resize-and-optimisation' ); ?></th>
						<th><?php esc_html_e( 'Status', 'optify-image-resize-and-optimisation' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $report['checks'] as $check ) : ?>
						<tr>
							<td><?php echo esc_html( (string) $check['label'] ); ?></td>
							<td><?php echo esc_html( (string) $check['current'] ); ?></td>
							<td><?php echo esc_html( (string) $check['req'] ); ?></td>
							<td>
								<span class="<?php echo ! empty( $check['ok'] ) ? 'optify-diff-saved' : 'optify-diff-larger'; ?>">
									<?php echo ! empty( $check['ok'] ) ? esc_html__( 'Pass', 'optify-image-resize-and-optimisation' ) : esc_html__( 'Fail', 'optify-image-resize-and-optimisation' ); ?>
								</span>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<?php if ( ! empty( $report['warnings'] ) ) : ?>
				<div class="notice notice-warning inline optify-compat-warning">
					<?php foreach ( $report['warnings'] as $warning ) : ?>
						<p><?php echo esc_html( (string) $warning ); ?></p>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render Optimization tab (staged 20-image review & side-by-side comparison modal).
	 *
	 * @return void
	 */
	private function render_optimization_tab(): void {
		?>
		<div class="optify-panel">
			<div class="optify-controls">
				<div class="optify-field">
					<label for="optify-mode"><?php esc_html_e( 'Action', 'optify-image-resize-and-optimisation' ); ?></label>
					<select id="optify-mode">
						<option value="compress"><?php esc_html_e( 'Compress Only (keep dimensions)', 'optify-image-resize-and-optimisation' ); ?></option>
						<option value="resize"><?php esc_html_e( 'Resize + Compress (no crop)', 'optify-image-resize-and-optimisation' ); ?></option>
						<option value="resize_crop"><?php esc_html_e( 'Resize + Compress (cropped)', 'optify-image-resize-and-optimisation' ); ?></option>
					</select>
				</div>

				<div class="optify-field">
					<label for="optify-quality"><?php esc_html_e( 'Quality (%)', 'optify-image-resize-and-optimisation' ); ?></label>
					<input type="number" id="optify-quality" value="80" min="10" max="100" class="small-text">
				</div>

				<div class="optify-field optify-resize-only" hidden>
					<label for="optify-max-w"><?php esc_html_e( 'Max Width (px)', 'optify-image-resize-and-optimisation' ); ?></label>
					<input type="number" id="optify-max-w" value="1600" min="0" class="small-text">
				</div>

				<div class="optify-field optify-resize-only" hidden>
					<label for="optify-max-h"><?php esc_html_e( 'Max Height (px)', 'optify-image-resize-and-optimisation' ); ?></label>
					<input type="number" id="optify-max-h" value="1600" min="0" class="small-text">
				</div>
			</div>

			<div class="optify-toolbar">
				<div>
					<input type="search" id="optify-search" placeholder="<?php esc_attr_e( 'Search filename...', 'optify-image-resize-and-optimisation' ); ?>" class="regular-text">
					<button type="button" id="optify-search-btn" class="button"><?php esc_html_e( 'Filter', 'optify-image-resize-and-optimisation' ); ?></button>
				</div>
				<div class="optify-selection-bar">
					<span id="optify-selected-count">0 / <?php echo (int) OPTIFY_MAX_BATCH; ?> <?php esc_html_e( 'selected', 'optify-image-resize-and-optimisation' ); ?></span>
					<button type="button" id="optify-clear-sel" class="button" disabled><?php esc_html_e( 'Clear', 'optify-image-resize-and-optimisation' ); ?></button>
					<button type="button" id="optify-preview-btn" class="button button-primary" disabled><?php esc_html_e( 'Preview Optimization', 'optify-image-resize-and-optimisation' ); ?></button>
				</div>
			</div>
		</div>

		<div id="optify-notice" class="notice" hidden><p></p></div>

		<div id="optify-progress" class="optify-progress" hidden>
			<div class="optify-progress-bar"><span id="optify-progress-fill"></span></div>
			<span id="optify-progress-text"></span>
		</div>

		<div id="optify-review-section" class="optify-review" hidden>
			<div class="optify-review-header">
				<h2><?php esc_html_e( 'Before vs. After Review', 'optify-image-resize-and-optimisation' ); ?></h2>
				<div>
					<button type="button" id="optify-discard-btn" class="button"><?php esc_html_e( 'Discard All', 'optify-image-resize-and-optimisation' ); ?></button>
					<button type="button" id="optify-commit-btn" class="button button-primary"><?php esc_html_e( 'Save Optimized', 'optify-image-resize-and-optimisation' ); ?></button>
				</div>
			</div>
			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<td class="check-column"><input type="checkbox" id="optify-review-all" checked></td>
						<th class="optify-col-thumb"><?php esc_html_e( 'Image', 'optify-image-resize-and-optimisation' ); ?></th>
						<th><?php esc_html_e( 'File', 'optify-image-resize-and-optimisation' ); ?></th>
						<th><?php esc_html_e( 'Before', 'optify-image-resize-and-optimisation' ); ?></th>
						<th><?php esc_html_e( 'After', 'optify-image-resize-and-optimisation' ); ?></th>
						<th><?php esc_html_e( 'Difference', 'optify-image-resize-and-optimisation' ); ?></th>
						<th class="optify-col-compare"><?php esc_html_e( 'Compare', 'optify-image-resize-and-optimisation' ); ?></th>
					</tr>
				</thead>
				<tbody id="optify-review-body"></tbody>
			</table>
		</div>

		<div id="optify-library-section">
			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<td class="check-column"></td>
						<th class="optify-col-thumb"><?php esc_html_e( 'Preview', 'optify-image-resize-and-optimisation' ); ?></th>
						<th><?php esc_html_e( 'Filename', 'optify-image-resize-and-optimisation' ); ?></th>
						<th><?php esc_html_e( 'Dimensions', 'optify-image-resize-and-optimisation' ); ?></th>
						<th><?php esc_html_e( 'File Size', 'optify-image-resize-and-optimisation' ); ?></th>
						<th><?php esc_html_e( 'Type', 'optify-image-resize-and-optimisation' ); ?></th>
					</tr>
				</thead>
				<tbody id="optify-media-body">
					<tr><td colspan="6"><?php esc_html_e( 'Loading images...', 'optify-image-resize-and-optimisation' ); ?></td></tr>
				</tbody>
			</table>
			<div class="tablenav bottom">
				<div class="tablenav-pages" id="optify-pagination"></div>
			</div>
		</div>

		<?php $this->render_compare_modal(); ?>
		<?php
	}

	/**
	 * Render side-by-side comparison modal markup.
	 *
	 * @return void
	 */
	private function render_compare_modal(): void {
		?>
		<div id="optify-compare-modal" class="optify-modal" role="dialog" aria-modal="true" aria-labelledby="optify-modal-title" hidden>
			<div class="optify-modal-backdrop" data-close="1"></div>
			<div class="optify-modal-dialog">
				<div class="optify-modal-header">
					<div>
						<h2 id="optify-modal-title"></h2>
						<span id="optify-modal-diff" class="optify-modal-diff"></span>
					</div>
					<button type="button" id="optify-modal-close" class="optify-modal-close" aria-label="<?php esc_attr_e( 'Close', 'optify-image-resize-and-optimisation' ); ?>">&times;</button>
				</div>
				<div class="optify-modal-body">
					<div class="optify-compare-pane">
						<div class="optify-compare-meta">
							<strong><?php esc_html_e( 'Before (Original)', 'optify-image-resize-and-optimisation' ); ?></strong>
							<span id="optify-modal-before-meta"></span>
						</div>
						<div class="optify-compare-stage">
							<img id="optify-modal-before-img" src="" alt="<?php esc_attr_e( 'Original image', 'optify-image-resize-and-optimisation' ); ?>">
						</div>
					</div>
					<div class="optify-compare-pane">
						<div class="optify-compare-meta">
							<strong><?php esc_html_e( 'After (Optimized)', 'optify-image-resize-and-optimisation' ); ?></strong>
							<span id="optify-modal-after-meta"></span>
						</div>
						<div class="optify-compare-stage">
							<img id="optify-modal-after-img" src="" alt="<?php esc_attr_e( 'Optimized image', 'optify-image-resize-and-optimisation' ); ?>">
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * AJAX: Fetch paginated JPEG/PNG media attachments.
	 *
	 * @return void
	 */
	public function ajax_fetch_media(): void {
		$this->verify_ajax();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_ajax().
		$page = max( 1, (int) ( $_POST['paged'] ?? 1 ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_ajax().
		$search = sanitize_text_field( wp_unslash( $_POST['search'] ?? '' ) );

		$query = new WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => array( 'image/jpeg', 'image/png' ),
				'posts_per_page' => 30,
				'paged'          => $page,
				's'              => $search,
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);

		$items = array();
		foreach ( $query->posts as $post ) {
			$file = get_attached_file( $post->ID );
			if ( ! $file || ! file_exists( $file ) ) {
				continue;
			}

			$meta  = wp_get_attachment_metadata( $post->ID );
			$width = isset( $meta['width'] ) ? (int) $meta['width'] : 0;
			$height = isset( $meta['height'] ) ? (int) $meta['height'] : 0;
			$bytes = (int) filesize( $file );

			$items[] = array(
				'id'       => $post->ID,
				'filename' => basename( $file ),
				'thumb'    => wp_get_attachment_image_url( $post->ID, 'thumbnail' ) ?: '',
				'dims'     => ( $width && $height ) ? "{$width} x {$height}" : '—',
				'bytes'    => $bytes,
				'size_str' => size_format( $bytes, 1 ),
				'mime'     => strtoupper( str_replace( 'image/', '', (string) $post->post_mime_type ) ),
			);
		}

		wp_send_json_success(
			array(
				'items'       => $items,
				'total_pages' => (int) $query->max_num_pages,
				'page'        => $page,
			)
		);
	}

	/**
	 * AJAX: Stage a single attachment for Before/After review.
	 *
	 * @return void
	 */
	public function ajax_stage_item(): void {
		$this->verify_ajax();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_ajax().
		$attachment_id = (int) ( $_POST['id'] ?? 0 );
		$reset_session = ! empty( $_POST['reset'] );
		$args          = array(
			'mode'    => sanitize_key( wp_unslash( $_POST['mode'] ?? 'compress' ) ),
			'quality' => (int) ( $_POST['quality'] ?? 80 ),
			'max_w'   => (int) ( $_POST['max_w'] ?? 0 ),
			'max_h'   => (int) ( $_POST['max_h'] ?? 0 ),
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( $reset_session ) {
			$this->clear_user_staging();
		}

		$stage_key = $this->staging_transient_key();
		$session   = get_transient( $stage_key );
		$session   = is_array( $session ) ? $session : array();

		if ( count( $session ) >= OPTIFY_MAX_BATCH ) {
			wp_send_json_error( array( 'message' => __( 'Maximum batch size of 20 reached.', 'optify-image-resize-and-optimisation' ) ) );
		}

		$result = $this->processor->stage_attachment( $attachment_id, $args );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'id'      => $attachment_id,
					'message' => $result->get_error_message(),
				)
			);
		}

		$session[ $attachment_id ] = $result;
		set_transient( $stage_key, $session, 2 * HOUR_IN_SECONDS );

		$response               = $result;
		$response['orig_str']   = size_format( (int) $result['orig_bytes'], 1 );
		$response['new_str']    = size_format( (int) $result['new_bytes'], 1 );
		$response['diff_str']   = size_format( abs( (int) $result['diff_bytes'] ), 1 );
		$response['staged_url'] = add_query_arg(
			array(
				'action' => 'optify_view_staged',
				'id'     => $attachment_id,
				'nonce'  => wp_create_nonce( 'optify_ajax_nonce' ),
				'v'      => time(),
			),
			admin_url( 'admin-ajax.php' )
		);
		unset( $response['staged_file'] );

		wp_send_json_success( $response );
	}

	/**
	 * AJAX: Stream a staged preview image exclusively to the authenticated admin who staged it.
	 *
	 * @return void
	 */
	public function ajax_view_staged(): void {
		$this->verify_ajax();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verified in verify_ajax().
		$attachment_id = (int) ( $_GET['id'] ?? 0 );
		$session       = get_transient( $this->staging_transient_key() );

		if ( ! is_array( $session ) || empty( $session[ $attachment_id ]['staged_file'] ) ) {
			status_header( 404 );
			exit;
		}

		$entry = $session[ $attachment_id ];
		$path  = $this->processor->get_valid_staged_path( (string) $entry['staged_file'] );

		if ( null === $path ) {
			status_header( 404 );
			exit;
		}

		$mime = ( 'image/png' === ( $entry['mime'] ?? '' ) ) ? 'image/png' : 'image/jpeg';

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: private, no-store, max-age=0' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streaming authenticated binary image preview.
		readfile( $path );
		exit;
	}

	/**
	 * AJAX: Commit checked staged items and discard unchecked ones.
	 *
	 * @return void
	 */
	public function ajax_commit_batch(): void {
		$this->verify_ajax();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_ajax().
		$raw_ids  = isset( $_POST['ids'] ) && is_array( $_POST['ids'] ) ? wp_unslash( $_POST['ids'] ) : array();
		$approved = array_map( 'intval', $raw_ids );

		$stage_key = $this->staging_transient_key();
		$session   = get_transient( $stage_key );

		if ( ! is_array( $session ) || empty( $session ) ) {
			wp_send_json_error( array( 'message' => __( 'No staged items found or session expired.', 'optify-image-resize-and-optimisation' ) ) );
		}

		$saved  = 0;
		$errors = array();

		foreach ( $session as $id => $entry ) {
			if ( in_array( (int) $id, $approved, true ) ) {
				$res = $this->processor->commit_staged_item( (int) $id, $entry );
				if ( is_wp_error( $res ) ) {
					$errors[] = $entry['filename'] . ': ' . $res->get_error_message();
				} else {
					++$saved;
				}
			} else {
				$this->processor->delete_staged_file( (string) ( $entry['staged_file'] ?? '' ) );
			}
		}

		delete_transient( $stage_key );

		wp_send_json_success(
			array(
				'saved'  => $saved,
				'errors' => $errors,
			)
		);
	}

	/**
	 * AJAX: Discard all staged previews for the current user.
	 *
	 * @return void
	 */
	public function ajax_discard_staging(): void {
		$this->verify_ajax();
		$this->clear_user_staging();
		wp_send_json_success();
	}

	/**
	 * Delete staged files and transient for the active admin user.
	 *
	 * @return void
	 */
	private function clear_user_staging(): void {
		$stage_key = $this->staging_transient_key();
		$session   = get_transient( $stage_key );

		if ( is_array( $session ) ) {
			foreach ( $session as $entry ) {
				if ( ! empty( $entry['staged_file'] ) ) {
					$this->processor->delete_staged_file( (string) $entry['staged_file'] );
				}
			}
		}

		delete_transient( $stage_key );
	}

	/**
	 * Per-user staging transient key.
	 *
	 * @return string
	 */
	private function staging_transient_key(): string {
		return 'optify_stage_' . get_current_user_id();
	}

	/**
	 * Verify AJAX nonce and administrator capability.
	 *
	 * @return void
	 */
	private function verify_ajax(): void {
		check_ajax_referer( 'optify_ajax_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'optify-image-resize-and-optimisation' ) ), 403 );
		}
	}
}
