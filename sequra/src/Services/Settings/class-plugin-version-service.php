<?php
/**
 * Plugin Version Service
 *
 * @package    SeQura/WC
 * @subpackage SeQura/WC/Services
 */

namespace SeQura\WC\Services\Settings;

/**
 * Plugin Version Service
 */
class Plugin_Version_Service implements Interface_Plugin_Version_Service {

	/**
	 * Installed plugin version
	 *
	 * @var string
	 */
	private $current_version;

	/**
	 * Plugin basename
	 *
	 * @var string
	 */
	private $plugin_basename;

	/**
	 * Constructor
	 */
	public function __construct( string $current_version, string $plugin_basename ) {
		$this->current_version = $current_version;
		$this->plugin_basename = $plugin_basename;
	}

	/**
	 * Get the installed plugin version, the latest one WordPress knows and the update URL.
	 *
	 * @return array{current: string, latest?: string, updateUrl?: string}
	 */
	public function get_plugin_version(): array {
		$plugin_version = array( 'current' => $this->current_version );

		$latest = $this->get_latest_version();
		if ( null !== $latest ) {
			$plugin_version['latest'] = $latest;
		}

		if ( \current_user_can( 'update_plugins' ) ) {
			$plugin_version['updateUrl'] = \self_admin_url( 'update-core.php' );
		}

		return $plugin_version;
	}

	/**
	 * Read the latest version from the update_plugins site transient.
	 */
	private function get_latest_version(): ?string {
		$transient = \get_site_transient( 'update_plugins' );
		if ( ! is_object( $transient ) ) {
			return null;
		}

		foreach ( array( 'response', 'no_update' ) as $property ) {
			$version = $this->get_new_version( $transient->$property ?? null );
			if ( null !== $version ) {
				return $version;
			}
		}
		return null;
	}

	/**
	 * Get the new_version of the plugin entry in a transient list.
	 *
	 * @param mixed $entries Transient list keyed by plugin basename.
	 */
	private function get_new_version( $entries ): ?string {
		if ( ! is_array( $entries ) || ! isset( $entries[ $this->plugin_basename ] ) ) {
			return null;
		}

		$entry = $entries[ $this->plugin_basename ];
		if ( is_object( $entry ) ) {
			$entry = get_object_vars( $entry );
		}
		if ( ! is_array( $entry ) || ! isset( $entry['new_version'] ) || ! is_string( $entry['new_version'] ) ) {
			return null;
		}

		return '' === trim( $entry['new_version'] ) ? null : $entry['new_version'];
	}
}
