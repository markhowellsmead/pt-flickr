<?php

namespace PT\Flickr\Package;

use PT\Flickr\Plugin;
use WP_Post;

/**
 * The [pt_flickr] shortcode. With an id, it shows the image file from the
 * old Flickr archive in the uploads folder; with tags, a grid of the posts
 * with those tags.
 *
 * The HTML for an image is cached in a transient for a year, because finding
 * the file means searching the uploads folder. Saving a post clears the cache
 * for its shortcodes.
 */
class Shortcode
{
	public function run(): void
	{
		add_shortcode(Plugin::SHORTCODE, [$this, 'render']);
		add_action('save_post', [$this, 'clearTransients'], 10, 2);
	}

	/**
	 * The transient which caches the HTML for a shortcode.
	 *
	 * @param array $atts The normalised shortcode attributes.
	 * @return string
	 */
	private function transientKey(array $atts): string
	{
		return 'pt_flickr_v2_' . md5(json_encode($atts));
	}

	/**
	 * Delete the cached HTML of every pt_flickr shortcode in the saved post.
	 *
	 * @param int $post_id
	 * @param WP_Post $post
	 * @return void
	 */
	public function clearTransients(int $post_id, WP_Post $post): void
	{
		if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id) || empty($post->post_content)) {
			return;
		}

		if (! has_shortcode($post->post_content, Plugin::SHORTCODE)) {
			return;
		}

		preg_match_all('/' . get_shortcode_regex([Plugin::SHORTCODE]) . '/', $post->post_content, $matches, PREG_SET_ORDER);

		foreach ($matches as $match) {
			$atts = Plugin::normaliseAtts(shortcode_parse_atts($match[3]) ?: []);

			if ((int) $atts['id']) {
				delete_transient($this->transientKey($atts));
			}
		}
	}

	/**
	 * @param array|string $atts The shortcode attributes: an empty string if there are none.
	 * @return string
	 */
	public function render(array|string $atts): string
	{
		$atts = Plugin::normaliseAtts($atts);

		if ((int) $atts['id']) {
			return $this->renderImage($atts);
		}

		if (! empty($atts['tags'])) {
			return $this->renderTagGrid($atts);
		}

		return '';
	}

	/**
	 * @param array $atts The normalised shortcode attributes.
	 * @return string
	 */
	private function renderImage(array $atts): string
	{
		$transient_key = $this->transientKey($atts);
		$html = get_transient($transient_key);

		if (! empty($html) && (! is_user_logged_in() || ! is_admin())) {
			return $html;
		}

		$file_path = Plugin::findImagePath((string) $atts['id']);

		if (! $file_path) {
			return PHP_EOL . '<!-- pt_flickr: No matching file found for the ID ' . esc_html($atts['id']) . ' -->' . PHP_EOL;
		}

		$upload_dir = wp_upload_dir();
		$file_url = str_replace($upload_dir['basedir'], $upload_dir['baseurl'], $file_path);
		$align = ! empty($atts['align']) ? ' align' . sanitize_html_class($atts['align']) : '';

		$html = sprintf(
			'<figure class="pt_flickr__figure%1$s"><img class="pt_flickr__image" src="%2$s" alt="%3$s" />%4$s</figure>',
			$align,
			esc_url($file_url),
			esc_attr($atts['caption']),
			! empty($atts['caption']) ? '<figcaption class="pt_flickr__caption">' . esc_html($atts['caption']) . '</figcaption>' : ''
		);

		// Only reached when a matching file was found. Same key as the lookup above.
		set_transient($transient_key, $html, YEAR_IN_SECONDS);

		return $html;
	}

	/**
	 * A grid of the published posts with any of the given tags, using the
	 * theme's partials/grid500 template part.
	 *
	 * @param array $atts The normalised shortcode attributes.
	 * @return string
	 */
	private function renderTagGrid(array $atts): string
	{
		$tags = array_map('trim', explode(',', $atts['tags']));

		$post_ids = get_posts([
			'post_type' => ['post', 'photo'],
			'post_status' => 'publish',
			'numberposts' => $atts['number'] ?: -1,
			'orderby' => 'modified',
			'order' => 'DESC',
			'fields' => 'ids',
			'meta_query' => [
				[
					'key' => '_thumbnail_id',
					'compare' => 'IS NOT EMPTY',
				],
			],
			'tax_query' => [
				[
					'taxonomy' => 'post_tag',
					'field' => 'slug',
					'terms' => $tags,
				],
			],
		]);

		if (count($post_ids) < 1) {
			return '';
		}

		ob_start();
		get_template_part('partials/grid500', null, ['post_ids' => $post_ids]);

		return (string) ob_get_clean();
	}
}
