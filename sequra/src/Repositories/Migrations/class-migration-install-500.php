<?php
/**
 * Post install migration for version 5.0.0 of the plugin.
 *
 * @package    SeQura/WC
 * @subpackage SeQura/WC/Repositories
 */

namespace SeQura\WC\Repositories\Migrations;

use SeQura\Core\BusinessLogic\Domain\AdvancedSettings\Models\AdvancedSettings;
use SeQura\Core\BusinessLogic\Domain\AdvancedSettings\Services\AdvancedSettingsService;
use SeQura\Core\BusinessLogic\Domain\Multistore\StoreContext;
use SeQura\Core\BusinessLogic\Domain\Stores\Services\StoreService;
use SeQura\Core\Infrastructure\ServiceRegister;
use SeQura\WC\Repositories\Interface_Cache_Repository;
use SeQura\WC\Services\Log\Interface_Log_Storage;
use Throwable;

/**
 * Post install migration for version 5.0.0 of the plugin.
 */
class Migration_Install_500 extends Migration {

	/**
	 * Plugin directory path.
	 *
	 * @var string
	 */
	private $plugin_dir_path;

	/**
	 * The log storage.
	 *
	 * @var Interface_Log_Storage
	 */
	private $log_storage;

	/**
	 * Store service.
	 *
	 * @var StoreService
	 */
	private $store_service;

	/**
	 * Get the plugin version when the changes were made.
	 */
	public function get_version(): string {
		return '5.0.0';
	}

	/**
	 * Constructor
	 *
	 * @param \wpdb                      $wpdb            Database instance.
	 * @param Interface_Cache_Repository $cache           Cache repository.
	 * @param string                     $plugin_dir_path Plugin directory path.
	 * @param Interface_Log_Storage      $log_storage     The log storage.
	 * @param StoreService               $store_service   Store service.
	 */
	public function __construct(
		\wpdb $wpdb,
		Interface_Cache_Repository $cache,
		string $plugin_dir_path,
		Interface_Log_Storage $log_storage,
		StoreService $store_service
	) {
		parent::__construct( $wpdb, $cache );
		$this->plugin_dir_path = $plugin_dir_path;
		$this->log_storage     = $log_storage;
		$this->store_service   = $store_service;
	}

	/**
	 * Execute the migration logic.
	 */
	protected function execute(): void {
		$this->create_log_table();
		$this->delete_log_files();
		$this->switch_debug_mode_off();
	}

	/**
	 * Create the log table.
	 */
	private function create_log_table(): void {
		if ( ! $this->log_storage->create_table() ) {
			error_log( 'Could not create the seQura log table.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * Delete the log files the plugin wrote in its directory.
	 */
	private function delete_log_files(): void {
		$files = glob( \trailingslashit( $this->plugin_dir_path ) . 'sequra.*.log' );
		foreach ( $files ? $files : array() as $file ) {
			\wp_delete_file( $file );
			if ( file_exists( $file ) && ! $this->empty_file( $file ) ) {
				error_log( "Could not delete or empty the legacy log file {$file}." ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
	}

	/**
	 * Empty a file that could not be deleted.
	 *
	 * @param string $file The file path.
	 */
	protected function empty_file( string $file ): bool {
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		$filesystem = new \WP_Filesystem_Direct( null );
		return $filesystem->is_file( $file ) && $filesystem->put_contents( $file, '', fileperms( $file ) & 0777 );
	}

	/**
	 * Switch the debug mode off in every connected store, keeping its log level.
	 */
	private function switch_debug_mode_off(): void {
		foreach ( $this->store_service->getConnectedStores() as $store_id ) {
			try {
				StoreContext::doWithStore(
					$store_id,
					function () {
						/**
						 * Advanced settings service.
						 *
						 * @var AdvancedSettingsService $service
						 */
						$service  = ServiceRegister::getService( AdvancedSettingsService::class );
						$settings = $service->getAdvancedSettings();
						if ( null !== $settings && $settings->isEnabled() ) {
							$service->setAdvancedSettings( new AdvancedSettings( false, $settings->getLevel() ) );
						}
					}
				);
			} catch ( Throwable $e ) {
				error_log( "Could not switch the debug mode off in store {$store_id}: {$e->getMessage()}" ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
	}
}
