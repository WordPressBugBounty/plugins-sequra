<?php
/**
 * Default Logger
 *
 * @package SeQura\WC
 */

namespace SeQura\WC\Core\Implementation\Infrastructure\Logger\Interfaces;

use SeQura\Core\BusinessLogic\Domain\AdvancedSettings\Models\AdvancedSettings;
use SeQura\Core\BusinessLogic\Domain\AdvancedSettings\Services\AdvancedSettingsService;
use SeQura\Core\BusinessLogic\Domain\Multistore\StoreContext;
use SeQura\Core\Infrastructure\Logger\Interfaces\DefaultLoggerAdapter;
use SeQura\Core\Infrastructure\Logger\LogData;
use SeQura\Core\Infrastructure\Logger\Logger;
use SeQura\Core\Infrastructure\Logger\LoggerConfiguration;
use SeQura\Core\Infrastructure\ServiceRegister;
use SeQura\Core\Infrastructure\Utility\TimeProvider;
use SeQura\WC\Core\Extension\BusinessLogic\DataAccess\AdvancedSettings\Repositories\Advanced_Settings_Repository;
use SeQura\WC\Services\Log\Interface_Log_Storage;
use Throwable;

/**
 * Default Logger
 */
class Default_Logger_Adapter implements DefaultLoggerAdapter {

	/**
	 * The log storage.
	 *
	 * @var Interface_Log_Storage
	 */
	private $log_storage;

	/**
	 * The time provider.
	 *
	 * @var TimeProvider
	 */
	private $time_provider;

	/**
	 * The advanced settings repository.
	 *
	 * @var Advanced_Settings_Repository
	 */
	private $advanced_settings_repository;

	/**
	 * The store context.
	 *
	 * @var StoreContext
	 */
	private $store_context;

	/**
	 * Whether the debug mode expired, per store id, checked on the first entry of the request.
	 *
	 * @var array<string, bool>
	 */
	private $debug_mode_expired = array();

	/**
	 * Constructor.
	 */
	public function __construct(
		Interface_Log_Storage $log_storage,
		TimeProvider $time_provider,
		Advanced_Settings_Repository $advanced_settings_repository,
		StoreContext $store_context
	) {
		$this->log_storage                  = $log_storage;
		$this->time_provider                = $time_provider;
		$this->advanced_settings_repository = $advanced_settings_repository;
		$this->store_context                = $store_context;
	}

	/**
	 * Get the level name.
	 * 
	 * @param int $level The level.
	 */
	private function get_level_name( int $level ): string {
		switch ( $level ) {
			case Logger::DEBUG:
				return 'DEBUG';
			case Logger::INFO:
				return 'INFO';
			case Logger::WARNING:
				return 'WARNING';
			case Logger::ERROR:
				return 'ERROR';
			default:
				return '';
		}
	}

	/**
	 * Log message in system.
	 *
	 * @param LogData $data Log data.
	 * @return void
	 */
	public function logMessage( LogData $data ): void {
		try {
			if ( $this->has_debug_mode_expired() ) {
				return;
			}
			if ( $this->log_storage->setup() ) {
				$datetime = $this->time_provider->getDateTime( (int) ( $data->getTimestamp() / 1000 ) ); // Original timestamp is in milliseconds.
				$ctx_data = '';

				if ( ! empty( $data->getContext() ) ) {
					$ctx = array();
					foreach ( $data->getContext() as $log_context_data ) {
						$arr = $log_context_data->toArray();
						if ( isset( $arr['value'] ) && is_string( $arr['value'] ) ) {
							$decoded_value = json_decode( $arr['value'], true );
							if ( null !== $decoded_value ) {
								$arr['value'] = $decoded_value;
							}
						}
						$ctx[] = $arr;
					}
					$ctx_data .= ' ' . \wp_json_encode( $ctx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS );
				}

				$formatted_message = sprintf(
					"%s\t%s\t%s\t%s\r\n",// phpcs:ignore
					$this->get_level_name( $data->getLogLevel() ),
					$this->time_provider->serializeDate( $datetime, 'Y-m-d H:i:s' ),
					$data->getMessage(),
					$ctx_data
				);
				
				$this->log_storage->append_content( $formatted_message );
			}
		} catch ( Throwable $e ) { // phpcs:ignore
			// Do nothing.
		}
	}

	/**
	 * Whether the debug mode of the current store expired, switching it off the first time.
	 */
	private function has_debug_mode_expired(): bool {
		$store_id = $this->store_context->getStoreId();
		if ( ! isset( $this->debug_mode_expired[ $store_id ] ) ) {
			$this->debug_mode_expired[ $store_id ] = false;
			if ( $this->is_debug_mode_expired() ) {
				$this->debug_mode_expired[ $store_id ] = true;
				$this->switch_debug_mode_off( $store_id );
			}
		}
		return $this->debug_mode_expired[ $store_id ];
	}

	/**
	 * Whether the debug mode of the current store has been on for DEBUG_TTL_SECONDS, starting the timer only when its settings say on.
	 */
	private function is_debug_mode_expired(): bool {
		$enabled_at = $this->advanced_settings_repository->get_debug_enabled_at();
		if ( null !== $enabled_at ) {
			$now = $this->time_provider->getCurrentLocalTime()->getTimestamp();
			return $now - $enabled_at >= Advanced_Settings_Repository::DEBUG_TTL_SECONDS;
		}
		$settings = $this->advanced_settings_repository->getAdvancedSettings();
		if ( null !== $settings && $settings->isEnabled() ) {
			$this->advanced_settings_repository->start_debug_timer();
		}
		return false;
	}

	/**
	 * Switch the debug mode of a store off, keeping its log level.
	 *
	 * @param string $store_id The store ID.
	 */
	private function switch_debug_mode_off( string $store_id ): void {
		StoreContext::doWithStore(
			$store_id,
			function () {
				$service  = ServiceRegister::getService( AdvancedSettingsService::class );
				$settings = $service->getAdvancedSettings();
				$level    = null !== $settings ? $settings->getLevel() : LoggerConfiguration::getInstance()->getMinLogLevel();
				$service->setAdvancedSettings( new AdvancedSettings( false, $level ) );
			}
		);
	}
}
