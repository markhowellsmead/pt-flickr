<?php

namespace PT\Flickr\Package;

/**
 * The older [pt-flickr] shortcode (with a hyphen). With an id, it shows the
 * featured image of the post whose slug is that ID; with tags, a grid of the
 * posts with those tags.
 *
 * No content used it when it moved here, but it's kept so that any page
 * which still does won't show the raw shortcode.
 */
class LegacyShortcode
{
	public function run(): void
	{
		add_shortcode('pt-flickr', [$this, 'render']);
	}

	/**
	 * @param array|string $atts The shortcode attributes: an empty string if there are none.
	 * @return string
	 */
	public function render(array|string $atts): string
	{
		$atts = shortcode_atts([
			'id' => '',
			'size' => 'medium',
			'caption' => '',
			'title' => '',
			'tags' => '',
			'number' => null,
		], $atts);

		if ((int) $atts['id']) {
			return $this->renderImage($atts);
		}

		if (! empty($atts['tags'])) {
			return $this->renderTagGrid($atts);
		}

		return '';
	}

	/**
	 * @param array $atts
	 * @return string
	 */
	private function renderImage(array $atts): string
	{
		$posts = get_posts([
			'post_type' => ['post', 'photo'],
			'name' => (int) $atts['id'],
			'post_status' => 'publish',
			'numberposts' => 1,
		]);

		if (count($posts) !== 1) {
			return '';
		}

		$thumbnail_id = get_post_thumbnail_id($posts[0]->ID);

		if (! $thumbnail_id) {
			return '';
		}

		$image = wp_get_attachment_image($thumbnail_id, $atts['size']);
		$caption = ! empty($atts['caption']) ? $atts['caption'] : wp_get_attachment_caption($thumbnail_id);

		if (empty($caption)) {
			$caption = $atts['title'];
		}

		return sprintf(
			'<figure id="attachment_%1$s" class="wp-caption alignnone">%2$s%3$s</figure>',
			$thumbnail_id,
			'<a href="' . get_permalink($posts[0]->ID) . '">' . $image . '</a>',
			! empty($caption) ? '<figcaption class="wp-caption-text">' . $caption . '</figcaption>' : ''
		);
	}

	/**
	 * @param array $atts
	 * @return string
	 */
	private function renderTagGrid(array $atts): string
	{
		$tags = explode(',', $atts['tags']);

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
