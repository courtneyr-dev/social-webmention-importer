<?php
/**
 * Stand-in for the Webmention plugin's gate class.
 *
 * Plugin::dependency_active() only checks that \Webmention\Receiver exists,
 * and this plugin never calls into it (docs/architecture.md). Loaded by
 * tests/bootstrap.php when SWI_WEBMENTION_PLUGIN does not name the real
 * plugin, so Plugin::init() runs on plugins_loaded exactly as it does on a
 * site with Webmention active.
 *
 * @package CourtneyRDev\SocialWebmentionImporter
 */

namespace Webmention;

if ( ! class_exists( Receiver::class, false ) ) {
	/**
	 * Empty gate class.
	 */
	class Receiver {}
}
