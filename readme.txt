=== Optify - Image resize and optimisation ===
Contributors: sumitsariket
Tags: image optimization, image resize, image compression, media library, disk space
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Optimize and resize JPEG/PNG images with crop or no-crop modes, side-by-side visual comparison, and in-place replacement to save server space.

== Description ==

**Optify - Image resize and optimisation** is the simplest way to optimize and resize images with crop or no-crop modes, pre-optimization visual comparison, and in-place replacement that saves server disk space without creating duplicate copies.

Built strictly on WordPress's native `WP_Image_Editor` (automatically using Imagick or GD), Optify requires zero external APIs, zero shell commands (`exec()`), and zero third-party cloud accounts—making it fast, private, and safe for managed WordPress hosts such as WP Engine.

= Key Features =

* **Three Optimization Modes:**
  * *Compress Only:* Reduces file size and strips EXIF/IPTC metadata while keeping exact pixel dimensions.
  * *Resize + Compress (no crop):* Proportionally scales images within your Max Width / Max Height without distortion or upscaling. Set either axis to `0` to constrain one side only.
  * *Resize + Compress (cropped):* Center-crops images to exact target dimensions without upscaling.
* **Staged Before & After Review (Up to 20 Images per Batch):** Original files remain untouched during preview. Inspect exact byte and percentage differences before committing.
* **Side-by-Side Visual Comparison Modal:** Open any staged image in a pop-up modal to compare Original vs. Optimized quality side-by-side before saving.
* **In-Place Space Reclamation:** Overwrites approved files in place so existing theme and page-builder URLs stay intact, and automatically removes redundant WordPress `-scaled` unscaled backups.
* **Opt-In Runtime Auto-Optimizer:** Disabled by default. When enabled in Settings, automatically optimizes newly uploaded JPEGs and PNGs before WordPress creates 2560px `-scaled` duplicates.
* **Built-In `big_image_size_threshold` Toggle:** Disable WordPress's default 2560px auto-scaling directly from the Settings tab—no `functions.php` edits required.
* **Built-In Compatibility Validator:** Automatically checks PHP version, WordPress version, active Imagick/GD support, and uploads writability, and flags upcoming WordPress/PHP version drift.

== Installation ==

1. Upload the `optify-image-resize-and-optimisation` folder to the `/wp-content/plugins/` directory, or upload the ZIP via **Plugins -> Add New -> Upload Plugin**.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Navigate to **Media -> Optify**.
4. Review your **System Compatibility** status and optional runtime settings on the **Settings** tab.
5. Switch to the **Optimization** tab to select up to 20 images, preview optimizations, compare before/after quality, and save approved files.

== Frequently Asked Questions ==

= Does Optify require an external API key or paid account? =

No. Optify runs 100% locally on your server using WordPress's native `WP_Image_Editor` (PHP Imagick or GD).

= Does Optify work with either Imagick or GD? =

Yes. WordPress automatically chooses Imagick when available and falls back to GD if Imagick is not installed. Optify works seamlessly with either engine.

= Will Optify overwrite my original images without my permission? =

No. During manual optimization, all previews are written to a protected staging folder and shown in a Before vs. After review table with a side-by-side comparison modal. Only the rows you keep checked are committed when you click **Save Optimized**. The Runtime Auto-Optimizer is also turned **OFF** by default.

= Is Optify compatible with WP Engine and managed hosts? =

Yes. Optify uses no shell commands (`exec()`), enforces an 8000px / 40MP host-safe dimension guard before decoding pixels, and processes staged previews one image per AJAX request to avoid PHP timeouts.

== Changelog ==

= 1.0.0 =
* Initial release.
* Added Settings tab with Runtime Auto-Optimizer, `big_image_size_threshold` toggle, and live System Compatibility validator.
* Added Optimization tab with Compress Only, Resize + Compress (no crop), and Resize + Compress (cropped) modes.
* Added 20-image staged batch workflow with Before vs. After review table and side-by-side visual comparison modal.
* Added authenticated staged-preview proxy and strict filesystem boundary checks.

== Upgrade Notice ==

= 1.0.0 =
Initial release of Optify - Image resize and optimisation.
