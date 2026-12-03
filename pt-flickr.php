<?php

/**
 * Plugin Name:       Permanent Tourist: Flickr shortcodes
 * Description:       Shows images from the old Flickr archive with the [pt_flickr] shortcode, and converts those shortcodes to image blocks from Tools > Flickr shortcodes or with WP-CLI.
 * Author:            Say Hello GmbH
 * Author URI:        https://sayhello.ch/
 * Text Domain:       pt-flickr
 * Domain Path:       /languages
 * Version:           1.0.0
 * Requires at least: 6.9
 * Requires PHP:      8.3
 * Tested up to:      7.1
 */

if (! defined('ABSPATH')) {
	exit; // Exit if accessed directly.
}

/**
 * Autoload PHP classes on demand
 */
spl_autoload_register(function ($class) {

	// project-specific namespace prefix
	$prefix = 'PT\\Flickr\\';

	// base directory for the namespace prefix
	$base_dir = __DIR__ . '/src/';

	// does the class use the namespace prefix?
	$len = strlen($prefix);

	if (strncmp($prefix, $class, $len) !== 0) {
		// no, move to the next registered autoloader
		return;
	}

	// get the relative class name
	$relative_class = substr($class, $len);

	// replace the namespace prefix with the base directory, replace namespace
	// separators with directory separators in the relative class name, append
	// with .php
	$file = $base_dir . str_replace('\\', '/', $relative_class) . '.php';

	// if the file exists, require it
	if (file_exists($file)) {
		require $file;
	}
});

$pt_flickr = new PT\Flickr\Plugin();
$pt_flickr->run(__FILE__);
