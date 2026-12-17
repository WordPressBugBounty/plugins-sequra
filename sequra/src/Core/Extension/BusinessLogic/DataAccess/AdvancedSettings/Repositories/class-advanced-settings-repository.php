<?php
/**
 * Advanced settings repository
 *
 * @package SeQura\WC
 */

namespace SeQura\WC\Core\Extension\BusinessLogic\DataAccess\AdvancedSettings\Repositories;

use SeQura\Core\BusinessLogic\Domain\AdvancedSettings\Models\AdvancedSettings;
use SeQura\Core\BusinessLogic\Domain\AdvancedSettings\RepositoryContracts\AdvancedSettingsRepositoryInterface;
use SeQura\Core\BusinessLogic\Domain\Multistore\StoreContext;
use SeQura\Core\Infrastructure\Utility\TimeProvider;
use SeQura\WC\Services\Log\Interface_Log_Storage;
use Exception;

/**
 * Remembers when the debug mode was switched on, per store, so it can expire.
 */
class Advanced_Settings_Repository implements AdvancedSettingsRepositoryInterface {

	public const DEBUG_ENABLED_AT_OPTION = 'sequra_debug_enabled_at';

	public const DEBUG_TTL_SECONDS = 4 * HOUR_IN_SECONDS;

	/**
	 * The core repository.
	 *
	 * @var AdvancedSettingsRepositoryInterface
	 */
	private $repository;

	/**
	 * The store context.
	 *
	 * @var StoreContext
	 */
	private $store_context;

	/**
	 * The time provider.
	 *
	 * @var TimeProvider
	 */
	private $time_provider;

	/**
	 * The log storage.
	 *
	 * @var Interface_Log_Storage
	 */
	private $log_storage;

	/**
	 * Constructor.
	 */
	public function __construct(
		AdvancedSettingsRepositoryInterface $repository,
		StoreContext $store_context,
		TimeProvider $time_provider,
		Interface_Log_Storage $log_storage
	) {
		$this->repository    = $repository;
		$this->store_context = $store_context;
		$this->time_provider = $time_provider;
		$this->log_storage   = $log_storage;
	}

	/**
	 * Get the advanced settings of the current store.
	 */
	public function getAdvancedSettings(): ?AdvancedSettings {
		return $this->repository->getAdvancedSettings();
	}

	/**
	 * Save the advanced settings of the current store.
	 *
	 * @param AdvancedSettings $settings The settings.
	 * @throws Exception If the debug mode is switched on and the log table cannot be created.
	 */
	public function setAdvancedSettings( AdvancedSettings $settings ): void {
		$stored      = $this->repository->getAdvancedSettings();
		$was_enabled = null !== $stored && $stored->isEnabled();
		$switches_on = $settings->isEnabled() && ! $was_enabled;

		if ( $switches_on && ! $this->create_log_table() ) {
			throw new Exception( 'Could not create the seQura log table, so the debug mode stays off.' );
		}

		$this->repository->setAdvancedSettings( $settings );

		if ( ! $settings->isEnabled() ) {
			$this->delete_debug_timer();
		} elseif ( $switches_on ) {
			$this->start_debug_timer();
		}
	}

	/**
	 * Delete the advanced settings of the current store.
	 */
	public function deleteAdvancedSettings(): void {
		$this->repository->deleteAdvancedSettings();
		$this->delete_debug_timer();
	}

	/**
	 * When the debug mode of the current store was switched on, as a unix timestamp, or null when unknown.
	 */
	public function get_debug_enabled_at(): ?int {
		$enabled_at = $this->in_store_blog(
			function () {
				return get_option( self::DEBUG_ENABLED_AT_OPTION );
			}
		);
		return is_numeric( $enabled_at ) ? (int) $enabled_at : null;
	}

	/**
	 * Store the current time as the moment the debug mode of the current store was switched on.
	 */
	public function start_debug_timer(): void {
		$now = $this->now();
		$this->in_store_blog(
			function () use ( $now ) {
				return update_option( self::DEBUG_ENABLED_AT_OPTION, $now, true );
			}
		);
	}

	/**
	 * Forget when the debug mode was switched on.
	 */
	private function delete_debug_timer(): void {
		$this->in_store_blog(
			function () {
				return delete_option( self::DEBUG_ENABLED_AT_OPTION );
			}
		);
	}

	/**
	 * Create the log table of the current store when it does not exist.
	 */
	private function create_log_table(): bool {
		return (bool) $this->in_store_blog(
			function () {
				return $this->log_storage->create_table();
			}
		);
	}

	/**
	 * Current unix timestamp.
	 */
	private function now(): int {
		return $this->time_provider->getCurrentLocalTime()->getTimestamp();
	}

	/**
	 * Run a callback on the blog of the current store.
	 *
	 * @param callable $callback The callback.
	 * @return mixed
	 */
	private function in_store_blog( callable $callback ) {
		$blog_id = (int) $this->store_context->getStoreId();
		$switch  = is_multisite() && $blog_id > 0 && get_current_blog_id() !== $blog_id;
		if ( $switch ) {
			switch_to_blog( $blog_id ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog
		}
		try {
			return $callback();
		} finally {
			if ( $switch ) {
				restore_current_blog();
			}
		}
	}
}
