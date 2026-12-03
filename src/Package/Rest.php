<?php

namespace PT\Flickr\Package;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The REST endpoint which the Tools page calls to convert one shortcode.
 */
class Rest
{
	public const NAMESPACE = 'pt-flickr/v1';

	public const ROUTE = '/convert';

	private Converter $converter;

	public function __construct(Converter $converter)
	{
		$this->converter = $converter;
	}

	public function run(): void
	{
		add_action('rest_api_init', [$this, 'registerRoutes']);
	}

	/**
	 * The URL the Tools page posts to.
	 *
	 * @return string
	 */
	public static function convertUrl(): string
	{
		return rest_url(self::NAMESPACE . self::ROUTE);
	}

	/**
	 * @return void
	 */
	public function registerRoutes(): void
	{
		register_rest_route(self::NAMESPACE, self::ROUTE, [
			'methods' => 'POST',
			'callback' => [$this, 'convert'],
			'permission_callback' => function (WP_REST_Request $request): bool {
				$post_id = absint($request->get_param('post_id'));

				return $post_id
					&& current_user_can('edit_post', $post_id)
					&& current_user_can('upload_files');
			},
		]);
	}

	/**
	 * Convert the shortcode with the given attributes in the given post.
	 *
	 * @param WP_REST_Request $request With post_id and the shortcode's attributes.
	 * @return WP_REST_Response|WP_Error The media library entry and its thumbnail URL.
	 */
	public function convert(WP_REST_Request $request): WP_REST_Response|WP_Error
	{
		$post_id = absint($request->get_param('post_id'));
		$attributes = $request->get_param('attributes');

		if (
			! $post_id
			|| ! is_array($attributes)
			|| ! isset($attributes['id'])
			|| ! is_scalar($attributes['id'])
		) {
			return new WP_Error('invalid_flickr_request', __('A post and shortcode attributes are required.', 'pt-flickr'), ['status' => 400]);
		}

		foreach ($attributes as $attribute) {
			if (! is_scalar($attribute) && $attribute !== null) {
				return new WP_Error('invalid_flickr_request', __('Shortcode attributes must be scalar values.', 'pt-flickr'), ['status' => 400]);
			}
		}

		$result = $this->converter->convertShortcode($post_id, $attributes);

		if (is_wp_error($result)) {
			return $result;
		}

		return rest_ensure_response([
			'attachment_id' => $result['attachment_id'],
			'thumbnail_url' => wp_get_attachment_image_url($result['attachment_id'], 'thumbnail') ?: $result['image_url'],
		]);
	}
}
