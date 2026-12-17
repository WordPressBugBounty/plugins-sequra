<?php
/**
 * Log Storage Interface
 *
 * @package    SeQura/WC
 * @subpackage SeQura/WC/Services
 */

namespace SeQura\WC\Services\Log;

/**
 * Provides methods to perform read and write operations on the log storage.
 */
interface Interface_Log_Storage {

	/**
	 * Append a log entry for the current store. Never throws: a failed write is silently dropped.
	 *
	 * @param string $content The content to append.
	 */
	public function append_content( $content ): void;

	/**
	 * Write the entries that wait in memory. Never throws.
	 */
	public function flush(): void;

	/**
	 * Get the log entries of a store, oldest first.
	 *
	 * @param string $store_id The store ID.
	 * @throws \Exception If something goes wrong. The exception message will contain the error message.
	 *
	 * @return string[] Each element is a log entry.
	 */
	public function get_content( $store_id ): array;

	/**
	 * Delete the log entries of a store, or of the current store when none is given.
	 *
	 * @param string|null $store_id The store ID.
	 * @throws \Exception If something goes wrong. The exception message will contain the error message.
	 */
	public function clear( $store_id = null ): void;

	/**
	 * Check whether the log storage is ready to be used.
	 */
	public function setup(): bool;

	/**
	 * Create the log table when it does not exist, and tell whether it exists afterwards.
	 */
	public function create_table(): bool;
}
