<?php

namespace PT\Flickr;

use PT\Flickr\CLI\Commands;
use PT\Flickr\Package\Converter;
use PT\Flickr\Package\LegacyShortcode;
use PT\Flickr\Package\Rest;
use PT\Flickr\Package\Shortcode;
use PT\Flickr\Package\ToolsPage;

/**
 * Starts the plugin's packages, and holds the logic which the shortcode and
 * the conversion both need: reading the shortcode's attributes and finding
 * its image file.
 */
class Plugin
{
	public const TEXT_DOMAIN = 'pt-flickr';

	public const SHORTCODE = 'pt_flickr';

	private string $file = '';

	/**
	 * Initialises the plugin and its packages.
	 *
	 * @param string $file The main plugin file.
	 * @return void
	 */
	public function run(string $file): void
	{
		$this->file = $file;

		add_action('init', [$this, 'loadTranslations']);

		$converter = new Converter();

		(new Shortcode())->run();
		(new LegacyShortcode())->run();
		(new Rest($converter))->run();
		(new ToolsPage($file, $converter))->run();

		if (defined('WP_CLI') && WP_CLI) {
			\WP_CLI::add_command('mhm flickr', new Commands($converter));
		}
	}

	/**
	 * Load plugin textdomain for translations
	 *
	 * @return void
	 */
	public function loadTranslations(): void
	{
		load_plugin_textdomain(self::TEXT_DOMAIN, false, dirname(plugin_basename($this->file)) . '/languages');
	}

	/**
	 * The shortcode's attributes, with a default for each one it supports.
	 *
	 * @param array|string $atts The attributes as WordPress passes them: an
	 *                           empty string if the shortcode has none.
	 * @return array
	 */
	public static function normaliseAtts(array|string $atts): array
	{
		return shortcode_atts([
			'id' => '',
			'size' => 'medium',
			'align' => '',
			'caption' => '',
			'title' => '',
			'label' => '',
			'tags' => '',
			'number' => null,
		], $atts);
	}

	/**
	 * The path of the image file for a Flickr image ID. Of several files of
	 * the same width, the last one in alphabetical order is used.
	 *
	 * @param string $filename The Flickr image ID, which the file name starts with.
	 * @return string|false The full path, or false if there is no such image.
	 */
	public static function findImagePath(string $filename): string|false
	{
		$upload_dir = wp_upload_dir();
		$directory = $upload_dir['basedir'];

		if (! is_dir($directory)) {
			return false;
		}

		$filename = trim($filename);

		// The name goes into a glob pattern, so it mustn't contain wildcards.
		if (! preg_match('/^[A-Za-z0-9_-]+$/', $filename)) {
			return false;
		}

		// Walking the whole uploads folder (over 250,000 files) takes longer
		// than PHP's time limit. The Flickr images are all in folders like
		// flickr/2068/ or 2019/01/, so only look up to two folders deep.
		$candidates = glob("{$directory}/{,*/,*/*/}{$filename}*", GLOB_BRACE) ?: [];
		$filepaths = [];

		foreach ($candidates as $candidate) {
			$basename = basename($candidate);

			if (
				! is_file($candidate)
				|| ! preg_match('/\.(jpg|jpeg|png|gif|webp)$/i', $basename)
				|| preg_match('/[0-9]+x[0-9]+/i', $basename)
			) {
				continue;
			}

			$image_size = getimagesize($candidate);

			if ($image_size) {
				$filepaths["w{$image_size[0]}"] = $candidate;
			}
		}

		if (empty($filepaths)) {
			return false;
		}

		ksort($filepaths);

		return array_values($filepaths)[0];
	}
}
