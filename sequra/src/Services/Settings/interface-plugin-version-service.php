<?php
/**
 * Plugin Version Service Interface
 *
 * @package    SeQura/WC
 * @subpackage SeQura/WC/Services
 */

namespace SeQura\WC\Services\Settings;

/**
 * Plugin Version Service Interface
 */
interface Interface_Plugin_Version_Service {

	/**
	 * Get the installed plugin version, the latest one WordPress knows and the update URL.
	 *
	 * @return array{current: string, latest?: string, updateUrl?: string}
	 */
	public function get_plugin_version(): array;
}
