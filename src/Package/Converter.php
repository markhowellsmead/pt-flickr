<?php

namespace PT\Flickr\Package;

use PT\Flickr\Plugin;
use WP_Error;

/**
 * Replaces [pt_flickr] shortcodes with image blocks, adding each image to the
 * media library unless it's already there. Used by the Tools page (through
 * the REST API) and by the WP-CLI commands.
 *
 * Only a shortcode which is the whole content of a block is converted.
 * Shortcodes in posts which don't contain any blocks yet, tag lists and
 * shortcodes with an invalid image ID are skipped.
 */
class Converter
{
	public const STATUS_READY = 'ready';
	public const STATUS_CLASSIC = 'classic';
	public const STATUS_NOT_STANDALONE = 'not_standalone';
	public const STATUS_TAGS = 'tags';
	public const STATUS_INVALID = 'invalid';

	public const STATUSES = [
		self::STATUS_READY,
		self::STATUS_CLASSIC,
		self::STATUS_NOT_STANDALONE,
		self::STATUS_TAGS,
		self::STATUS_INVALID,
	];

	/**
	 * Every [pt_flickr] shortcode in posts which aren't revisions or in the bin,
	 * with whether it can be converted to an image block automatically.
	 *
	 * @param int[] $post_ids Only look in these posts. All posts if empty.
	 * @param bool $check_capability Leave out posts the current user can't edit.
	 *                               WP-CLI runs without a user, so it passes false.
	 * @return array[] Each with the post, the shortcode, its normalised attributes and its status.
	 */
	public function findShortcodes(array $post_ids = [], bool $check_capability = true): array
	{
		global $wpdb;

		$posts = $wpdb->get_results($wpdb->prepare(
			"SELECT ID, post_title, post_status, post_content FROM {$wpdb->posts}
			WHERE post_content LIKE %s
			AND post_type NOT IN ('revision', 'oembed_cache', 'customize_changeset')
			AND post_status NOT IN ('trash', 'auto-draft', 'inherit')
			ORDER BY post_date DESC",
			'%' . $wpdb->esc_like('[' . Plugin::SHORTCODE) . '%'
		));

		if ($post_ids) {
			$post_ids = array_map('intval', $post_ids);
			$posts = array_filter($posts, fn($post) => in_array((int) $post->ID, $post_ids, true));
		}

		$shortcode_pattern = '/' . get_shortcode_regex([Plugin::SHORTCODE]) . '/';
		$rows = [];

		foreach ($posts as $post) {
			if ($check_capability && ! current_user_can('edit_post', $post->ID)) {
				continue;
			}

			preg_match_all($shortcode_pattern, $post->post_content, $matches, PREG_SET_ORDER);

			if (empty($matches)) {
				continue;
			}

			$blocks = parse_blocks($post->post_content);
			$post_has_blocks = has_blocks($post->post_content);

			foreach ($matches as $match) {
				// Skip escaped shortcodes like [[pt_flickr]].
				if ($match[1] === '[' && $match[6] === ']') {
					continue;
				}

				$atts = Plugin::normaliseAtts(shortcode_parse_atts($match[3]) ?: []);

				if (! $post_has_blocks) {
					$status = self::STATUS_CLASSIC;
				} elseif (! $atts['id']) {
					$status = self::STATUS_TAGS;
				} elseif (! $this->isValidId((string) $atts['id'])) {
					$status = self::STATUS_INVALID;
				} elseif (! $this->hasStandaloneShortcodeBlock($blocks, $atts)) {
					$status = self::STATUS_NOT_STANDALONE;
				} else {
					$status = self::STATUS_READY;
				}

				$rows[] = [
					'post' => $post,
					'shortcode' => $match[0],
					'atts' => $atts,
					'status' => $status,
				];
			}
		}

		return $rows;
	}

	/**
	 * Replace one [pt_flickr] shortcode in a post with an image block, adding
	 * the image to the media library unless it's already there.
	 *
	 * With $dry_run, every check is made but nothing is saved.
	 *
	 * @param int $post_id
	 * @param array $atts The shortcode's attributes.
	 * @param bool $dry_run
	 * @return array|WP_Error What was done (or would be done), or why it can't be.
	 */
	public function convertShortcode(int $post_id, array $atts, bool $dry_run = false): array|WP_Error
	{
		$atts = Plugin::normaliseAtts($atts);
		$atts['id'] = (string) $atts['id'];

		// Invalid IDs are skipped, not tidied up: the shortcode must be fixed by hand.
		if (! $this->isValidId($atts['id'])) {
			return new WP_Error('flickr_invalid_id', __('The shortcode image ID is invalid.', 'pt-flickr'), ['status' => 400]);
		}

		$post = get_post($post_id);

		if (! $post || ! has_shortcode($post->post_content, Plugin::SHORTCODE)) {
			return new WP_Error('flickr_shortcode_not_found', __('The post no longer contains this shortcode.', 'pt-flickr'), ['status' => 404]);
		}

		if (! has_blocks($post->post_content)) {
			return new WP_Error('flickr_post_has_no_blocks', __('The post has no blocks yet, so its shortcodes are skipped.', 'pt-flickr'), ['status' => 400]);
		}

		if (! $this->hasStandaloneShortcodeBlock(parse_blocks($post->post_content), $atts)) {
			return new WP_Error('flickr_shortcode_block_not_found', __('The matching shortcode must be in a standalone block.', 'pt-flickr'), ['status' => 400]);
		}

		$file_path = Plugin::findImagePath($atts['id']);

		if (! $file_path) {
			return new WP_Error('flickr_image_not_found', __('No matching image file was found.', 'pt-flickr'), ['status' => 404]);
		}

		$filetype = wp_check_filetype(basename($file_path));

		if (empty($filetype['type'])) {
			return new WP_Error('flickr_image_type_invalid', __('The image file type is not supported.', 'pt-flickr'), ['status' => 400]);
		}

		$attachment_id = $this->findAttachmentForFile($file_path);
		$attachment_created = ! $attachment_id;

		if ($dry_run) {
			$upload_dir = wp_upload_dir();
			$image_url = $attachment_id
				? (string) wp_get_attachment_url($attachment_id)
				: str_replace($upload_dir['basedir'], $upload_dir['baseurl'], $file_path);

			// Check that the shortcode can be replaced, without saving anything.
			$image_block = $this->createImageBlock($attachment_id, $image_url, $atts);
			$updated_content = $this->replaceShortcodeBlock($post->post_content, $atts, $image_block);

			if (is_wp_error($updated_content)) {
				return $updated_content;
			}

			return $this->result($attachment_id ?: null, $attachment_created, $file_path, $image_url, $atts);
		}

		require_once ABSPATH . 'wp-admin/includes/image.php';

		if ($attachment_created) {
			$attachment_id = wp_insert_attachment([
				'post_mime_type' => $filetype['type'],
				'post_title' => sanitize_text_field($atts['title'] ?: pathinfo($file_path, PATHINFO_FILENAME)),
				'post_content' => sanitize_text_field($atts['caption']),
				'post_excerpt' => sanitize_text_field($this->captionText($atts)),
				'post_status' => 'inherit',
			], $file_path, $post_id, true);

			if (is_wp_error($attachment_id)) {
				return $attachment_id;
			}

			// wp_generate_attachment_metadata() also saves the metadata, so
			// there is no need to call wp_update_attachment_metadata() after it.
			$metadata = wp_generate_attachment_metadata($attachment_id, $file_path);

			if (! is_array($metadata) || empty($metadata)) {
				wp_delete_attachment($attachment_id, true);
				return new WP_Error('flickr_attachment_metadata_failed', __('The media library entry could not be generated.', 'pt-flickr'), ['status' => 500]);
			}
		}

		$image_url = wp_get_attachment_url($attachment_id);

		if (! $image_url) {
			return new WP_Error('flickr_attachment_url_missing', __('The media library entry has no image URL.', 'pt-flickr'), ['status' => 500]);
		}

		$image_block = $this->createImageBlock($attachment_id, $image_url, $atts);
		$updated_content = $this->replaceShortcodeBlock($post->post_content, $atts, $image_block);

		if (is_wp_error($updated_content)) {
			return $updated_content;
		}

		$updated_post_id = wp_update_post([
			'ID' => $post_id,
			'post_content' => $updated_content,
		], true);

		if (is_wp_error($updated_post_id)) {
			return $updated_post_id;
		}

		return $this->result($attachment_id, $attachment_created, $file_path, $image_url, $atts);
	}

	/**
	 * What convertShortcode() did or would do.
	 *
	 * @return array
	 */
	private function result(?int $attachment_id, bool $attachment_created, string $file_path, string $image_url, array $atts): array
	{
		return [
			'attachment_id' => $attachment_id,
			'attachment_created' => $attachment_created,
			'file_path' => $file_path,
			'image_url' => $image_url,
			'caption' => $this->captionText($atts),
			'align' => $this->alignment($atts),
		];
	}

	/**
	 * Whether the image ID is one which can be converted.
	 *
	 * @param string $id
	 * @return bool
	 */
	private function isValidId(string $id): bool
	{
		return (bool) preg_match('/^[A-Za-z0-9_-]+$/', $id);
	}

	/**
	 * The ID of an existing media library entry for this file, if any, so
	 * that converting the same image twice doesn't create a duplicate.
	 *
	 * @param string $file_path
	 * @return int The attachment ID, or 0.
	 */
	private function findAttachmentForFile(string $file_path): int
	{
		$attachment_ids = get_posts([
			'post_type' => 'attachment',
			'post_status' => 'inherit',
			'numberposts' => 1,
			'fields' => 'ids',
			'meta_key' => '_wp_attached_file',
			'meta_value' => _wp_relative_upload_path($file_path),
		]);

		return $attachment_ids ? (int) $attachment_ids[0] : 0;
	}

	/**
	 * The text to show under the image: the shortcode's caption, label or
	 * title, whichever is the first to be set.
	 *
	 * @param array $atts
	 * @return string
	 */
	private function captionText(array $atts): string
	{
		foreach (['caption', 'label', 'title'] as $key) {
			$text = trim(wp_strip_all_tags((string) ($atts[$key] ?? '')));

			if ($text !== '') {
				return $text;
			}
		}

		return '';
	}

	/**
	 * The shortcode's align attribute as an image block alignment, or an
	 * empty string if it isn't one.
	 *
	 * @param array $atts
	 * @return string
	 */
	private function alignment(array $atts): string
	{
		$align = strtolower(trim((string) ($atts['align'] ?? '')));

		if ($align === 'centre') {
			$align = 'center';
		}

		return in_array($align, ['left', 'center', 'right', 'wide', 'full'], true) ? $align : '';
	}

	/**
	 * The image block which replaces the shortcode. An image aligned left or
	 * right is wrapped in a group block.
	 *
	 * @param int $attachment_id
	 * @param string $image_url
	 * @param array $atts
	 * @return array A parsed block.
	 */
	private function createImageBlock(int $attachment_id, string $image_url, array $atts): array
	{
		$caption_text = $this->captionText($atts);
		$align = $this->alignment($atts);
		$figure_class = 'wp-block-image';

		if ($align) {
			$figure_class .= ' align' . $align;
		}

		$figure_class .= ' size-full';
		$caption = $caption_text !== ''
			? '<figcaption class="wp-element-caption">' . esc_html($caption_text) . '</figcaption>'
			: '';
		$html = sprintf(
			'<figure class="%1$s"><a href="%2$s"><img src="%2$s" alt="%3$s" class="wp-image-%4$d"/></a>%5$s</figure>',
			$figure_class,
			esc_url($image_url),
			esc_attr($caption_text),
			$attachment_id,
			$caption
		);
		$attributes = [
			'id' => $attachment_id,
			'sizeSlug' => 'full',
			'linkDestination' => 'media',
			'href' => esc_url($image_url),
			'alt' => $caption_text,
		];

		if ($align) {
			$attributes['align'] = $align;
		}

		$image_block = [
			'blockName' => 'core/image',
			'attrs' => $attributes,
			'innerBlocks' => [],
			'innerHTML' => $html,
			'innerContent' => [$html],
		];

		if (! in_array($align, ['left', 'right'], true)) {
			return $image_block;
		}

		// Wrap a floated image in a group so that it floats within the
		// content width rather than out at the edge of the page.
		return [
			'blockName' => 'core/group',
			'attrs' => ['layout' => ['type' => 'constrained']],
			'innerBlocks' => [$image_block],
			'innerHTML' => '<div class="wp-block-group"></div>',
			'innerContent' => ['<div class="wp-block-group">', null, '</div>'],
		];
	}

	/**
	 * The post content with the first block holding just this shortcode
	 * replaced by the image block.
	 *
	 * @return string|WP_Error
	 */
	private function replaceShortcodeBlock(string $content, array $atts, array $image_block): string|WP_Error
	{
		$blocks = parse_blocks($content);
		$replaced = false;
		$blocks = $this->replaceShortcodeInBlocks($blocks, $atts, $image_block, $replaced);

		if (! $replaced) {
			return new WP_Error('flickr_shortcode_block_not_found', __('The matching shortcode must be in a standalone block.', 'pt-flickr'), ['status' => 400]);
		}

		return serialize_blocks($blocks);
	}

	private function hasStandaloneShortcodeBlock(array $blocks, array $atts): bool
	{
		foreach ($blocks as $block) {
			if (isset($block['innerHTML']) && $this->isStandaloneShortcodeBlock($block, $atts)) {
				return true;
			}

			if (! empty($block['innerBlocks']) && $this->hasStandaloneShortcodeBlock($block['innerBlocks'], $atts)) {
				return true;
			}
		}

		return false;
	}

	private function replaceShortcodeInBlocks(array $blocks, array $atts, array $image_block, bool &$replaced): array
	{
		foreach ($blocks as &$block) {
			if ($replaced) {
				break;
			}

			if (! empty($block['innerBlocks'])) {
				$block['innerBlocks'] = $this->replaceShortcodeInBlocks($block['innerBlocks'], $atts, $image_block, $replaced);
			}

			if ($replaced || ! isset($block['innerHTML']) || ! $this->isStandaloneShortcodeBlock($block, $atts)) {
				continue;
			}

			$block = $image_block;
			$replaced = true;
		}

		unset($block);

		return $blocks;
	}

	/**
	 * Whether the block's content is just this shortcode, with the same
	 * attributes, and nothing else apart from HTML tags and whitespace.
	 */
	private function isStandaloneShortcodeBlock(array $block, array $atts): bool
	{
		$shortcode_pattern = '/' . get_shortcode_regex([Plugin::SHORTCODE]) . '/';

		if (! preg_match_all($shortcode_pattern, $block['innerHTML'], $matches, PREG_SET_ORDER) || count($matches) !== 1) {
			return false;
		}

		$candidate_atts = Plugin::normaliseAtts(shortcode_parse_atts($matches[0][3]) ?: []);

		if ($candidate_atts !== $atts) {
			return false;
		}

		$remainder = trim(str_replace($matches[0][0], '', $block['innerHTML']));

		return trim(strip_tags($remainder)) === '';
	}
}
