<?php

namespace PT\Flickr\Package;

/**
 * Tools > Flickr shortcodes: lists every [pt_flickr] shortcode and converts
 * the selected ones to image blocks, one at a time, through the REST API.
 */
class ToolsPage
{
	public const SLUG = 'pt-flickr-convert';

	private string $url;
	private string $path;
	private Converter $converter;

	public function __construct(string $file, Converter $converter)
	{
		$this->url = plugin_dir_url($file);
		$this->path = plugin_dir_path($file);
		$this->converter = $converter;
	}

	public function run(): void
	{
		add_action('admin_menu', [$this, 'addPage']);
	}

	/**
	 * @return void
	 */
	public function addPage(): void
	{
		$hook_suffix = add_management_page(
			__('Convert Flickr shortcodes', 'pt-flickr'),
			__('Flickr shortcodes', 'pt-flickr'),
			'edit_others_posts',
			self::SLUG,
			[$this, 'render']
		);

		if ($hook_suffix) {
			add_action("admin_print_scripts-{$hook_suffix}", [$this, 'enqueueScript']);
		}
	}

	/**
	 * @return void
	 */
	public function enqueueScript(): void
	{
		$relative_path = 'assets/scripts/tools.js';
		$script_path = $this->path . $relative_path;

		if (! file_exists($script_path)) {
			return;
		}

		wp_enqueue_script('pt-flickr-tools', $this->url . $relative_path, [], (string) filemtime($script_path), ['in_footer' => true]);
		wp_localize_script('pt-flickr-tools', 'ptFlickrTools', [
			'endpoint' => esc_url_raw(Rest::convertUrl()),
			'nonce' => wp_create_nonce('wp_rest'),
		]);
	}

	/**
	 * @return void
	 */
	public function render(): void
	{
		$rows = $this->converter->findShortcodes();
		$ready_count = count(array_filter($rows, fn($row) => $row['status'] === Converter::STATUS_READY));
		$post_count = count(array_unique(array_map(fn($row) => $row['post']->ID, $rows)));
		$status_labels = [
			Converter::STATUS_READY => __('Ready', 'pt-flickr'),
			Converter::STATUS_CLASSIC => __('Post has no blocks yet: skipped', 'pt-flickr'),
			Converter::STATUS_NOT_STANDALONE => __('Not in a block of its own: convert by hand', 'pt-flickr'),
			Converter::STATUS_TAGS => __('Tag list: not converted', 'pt-flickr'),
			Converter::STATUS_INVALID => __('Image ID is not valid: skipped', 'pt-flickr'),
		];
?>
		<div class="wrap">
			<h1><?php esc_html_e('Convert Flickr shortcodes', 'pt-flickr'); ?></h1>
			<p>
				<?php echo wp_kses(__('Replaces each <code>[pt_flickr]</code> shortcode with an image block, adding the image to the media library if it isn’t there already. Only shortcodes which are in a block of their own can be converted here. Shortcodes in posts which don’t contain any blocks yet, and shortcodes with an invalid image ID, are skipped.', 'pt-flickr'), ['code' => []]); ?>
			</p>
			<p>
				<?php echo esc_html(sprintf(
					/* translators: 1: number of shortcodes, 2: number of posts, 3: number which can be converted */
					__('%1$d shortcodes in %2$d posts. %3$d can be converted.', 'pt-flickr'),
					count($rows),
					$post_count,
					$ready_count
				)); ?>
			</p>

			<?php if ($ready_count) { ?>
				<p>
					<button type="button" class="button button-primary" data-pt-flickr-start disabled><?php esc_html_e('Convert selected shortcodes', 'pt-flickr'); ?></button>
					<button type="button" class="button" data-pt-flickr-stop hidden><?php esc_html_e('Stop', 'pt-flickr'); ?></button>
					<span data-pt-flickr-progress aria-live="polite"></span>
				</p>
			<?php } ?>

			<?php if ($rows) { ?>
				<table class="wp-list-table widefat striped">
					<thead>
						<tr>
							<td class="manage-column check-column">
								<?php if ($ready_count) { ?>
									<input type="checkbox" id="pt-flickr-select-all" data-pt-flickr-select-all>
									<label for="pt-flickr-select-all" class="screen-reader-text"><?php esc_html_e('Select all ready shortcodes', 'pt-flickr'); ?></label>
								<?php } ?>
							</td>
							<th scope="col"><?php esc_html_e('Post', 'pt-flickr'); ?></th>
							<th scope="col"><?php esc_html_e('Shortcode', 'pt-flickr'); ?></th>
							<th scope="col"><?php esc_html_e('Status', 'pt-flickr'); ?></th>
							<th scope="col" style="width: 160px"><?php esc_html_e('Preview', 'pt-flickr'); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ($rows as $index => $row) {
							$post = $row['post'];
							$title = $post->post_title !== '' ? $post->post_title : __('(no title)', 'pt-flickr');
							$checkbox_id = "pt-flickr-select-{$index}";
							$is_ready = $row['status'] === Converter::STATUS_READY;
						?>
							<tr
								<?php if ($is_ready) { ?>
									data-pt-flickr-row
									data-post-id="<?php echo (int) $post->ID; ?>"
									data-attributes="<?php echo esc_attr(wp_json_encode($row['atts'])); ?>"
								<?php } ?>>
								<th scope="row" class="check-column">
									<?php if ($is_ready) { ?>
										<input type="checkbox" id="<?php echo esc_attr($checkbox_id); ?>" data-pt-flickr-select>
										<label for="<?php echo esc_attr($checkbox_id); ?>" class="screen-reader-text">
											<?php echo esc_html(sprintf(
												/* translators: 1: the shortcode, 2: the post title */
												__('Select %1$s in “%2$s”', 'pt-flickr'),
												$row['shortcode'],
												$title
											)); ?>
										</label>
									<?php } ?>
								</th>
								<td>
									<a href="<?php echo esc_url(get_edit_post_link($post->ID)); ?>"><?php echo esc_html($title); ?></a>
									<?php if ($post->post_status !== 'publish') { ?>
										— <?php echo esc_html($post->post_status); ?>
									<?php } ?>
									<br><a href="<?php echo esc_url(get_permalink($post->ID)); ?>"><?php esc_html_e('View', 'pt-flickr'); ?></a>
								</td>
								<td><code><?php echo esc_html($row['shortcode']); ?></code></td>
								<td data-pt-flickr-status><?php echo esc_html($status_labels[$row['status']]); ?></td>
								<td data-pt-flickr-preview></td>
							</tr>
						<?php } ?>
					</tbody>
				</table>
			<?php } else { ?>
				<p><?php esc_html_e('No posts contain the shortcode.', 'pt-flickr'); ?></p>
			<?php } ?>
		</div>
<?php
	}
}
