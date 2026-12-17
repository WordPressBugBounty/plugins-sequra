<?php
/**
 * Log Storage
 *
 * @package    SeQura/WC
 * @subpackage SeQura/WC/Services
 */

namespace SeQura\WC\Services\Log;

use Exception;
use SeQura\Core\BusinessLogic\Domain\Multistore\StoreContext;
use Throwable;

/**
 * Stores the log entries in a database table, written in one INSERT when the request ends.
 */
class Log_Storage implements Interface_Log_Storage {

	public const TABLE_NAME = 'sequra_log';

	public const MAX_ENTRY_BYTES = 16384;

	public const MAX_STORED_BYTES = 1800000;

	public const MAX_ROWS_PER_STORE = 15000;

	public const MAX_RESPONSE_BYTES = 2000000;

	public const PRUNE_EVERY_BYTES = 262144;

	private const PRUNE_MIN_ROWS = 4;

	private const PRUNE_MAX_ROWS = 1024;

	private const READ_BATCH_ROWS = 1000;

	private const PRUNE_READ_BATCH_ROWS = 5000;

	private const BUFFER_MAX_ROWS = 100;

	private const BUFFER_MAX_BYTES = 65536;

	private const BUFFER_MAX_SECONDS = 2;

	private const TRUNCATION_MARKER = "\t[truncated]\r\n";

	private const UTF8_CONTINUATION_BYTE = 0x80;

	private const VALID_UTF8_RUN_OR_BYTE = '/((?:[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})++)|(.)/s';

	/**
	 * Database instance.
	 *
	 * @var \wpdb
	 */
	protected $db;

	/**
	 * The store context.
	 *
	 * @var StoreContext
	 */
	private $store_context;

	/**
	 * Maximum number of rows kept per store.
	 *
	 * @var int
	 */
	protected $max_rows;

	/**
	 * Maximum number of stored bytes kept per store after a prune.
	 *
	 * @var int
	 */
	protected $max_bytes;

	/**
	 * Whether entries wait in memory until the request ends.
	 *
	 * @var bool
	 */
	private $buffered;

	/**
	 * Entries not written yet, per table, as [store id, content].
	 *
	 * @var array<string, array<int, array{0: string, 1: string}>>
	 */
	private $buffer = array();

	/**
	 * Entries in the buffer.
	 *
	 * @var int
	 */
	private $buffer_rows = 0;

	/**
	 * Bytes in the buffer.
	 *
	 * @var int
	 */
	private $buffer_bytes = 0;

	/**
	 * When the oldest buffered entry was added.
	 *
	 * @var float
	 */
	private $buffer_started = 0.0;

	/**
	 * Whether a shutdown function will write the buffer.
	 *
	 * @var bool
	 */
	private $shutdown_registered = false;

	/**
	 * Tables known to exist.
	 *
	 * @var array<string, true>
	 */
	private $existing_tables = array();

	/**
	 * Tables a write failed on, skipped until the request ends.
	 *
	 * @var array<string, true>
	 */
	private $failed_tables = array();

	/**
	 * Constructor.
	 *
	 * @param \wpdb        $wpdb          Database instance.
	 * @param StoreContext $store_context The store context.
	 * @param int          $max_rows      Maximum number of rows kept per store.
	 * @param int          $max_bytes     Maximum number of stored bytes kept per store after a prune.
	 * @param bool         $buffered      Whether entries wait in memory until the request ends.
	 */
	public function __construct(
		\wpdb $wpdb,
		StoreContext $store_context,
		int $max_rows = self::MAX_ROWS_PER_STORE,
		int $max_bytes = self::MAX_STORED_BYTES,
		bool $buffered = true
	) {
		$this->db            = $wpdb;
		$this->store_context = $store_context;
		$this->max_rows      = $max_rows;
		$this->max_bytes     = $max_bytes;
		$this->buffered      = $buffered;
	}

	/**
	 * Get the log table of a store's site, or of the current store's site when none is given.
	 *
	 * @param string|null $store_id The store ID.
	 */
	public function get_table_name( ?string $store_id = null ): string {
		$store_id = $store_id ?? $this->get_current_store_id();
		return $this->db->get_blog_prefix( (int) $store_id ) . self::TABLE_NAME;
	}

	/**
	 * Add a log entry for the current store. Never throws.
	 *
	 * @param string $content The content to append.
	 */
	public function append_content( $content ): void {
		try {
			$store_id = $this->get_current_store_id();
			$table    = $this->get_table_name( $store_id );
			if ( isset( $this->failed_tables[ $table ] ) ) {
				return;
			}
			$content = $this->sanitize( (string) $content );
			if ( 0 === $this->buffer_rows ) {
				$this->buffer_started = microtime( true );
			}
			$this->buffer[ $table ][] = array( $store_id, $content );
			++$this->buffer_rows;
			$this->buffer_bytes += strlen( $content );

			if ( ! $this->buffered
				|| $this->buffer_rows >= self::BUFFER_MAX_ROWS
				|| $this->buffer_bytes >= self::BUFFER_MAX_BYTES
				|| microtime( true ) - $this->buffer_started >= self::BUFFER_MAX_SECONDS
			) {
				$this->flush();
				return;
			}
			$this->write_on_shutdown();
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
		}
	}

	/**
	 * Write the buffered entries. Never throws and never prints database errors.
	 */
	public function flush(): void {
		$buffer             = $this->buffer;
		$this->buffer       = array();
		$this->buffer_rows  = 0;
		$this->buffer_bytes = 0;

		foreach ( $buffer as $table => $rows ) {
			$this->quietly(
				function () use ( $table, $rows ) {
					$this->write( $table, $rows );
				}
			);
		}
	}

	/**
	 * Get the newest log entries of a store, oldest first, up to MAX_RESPONSE_BYTES once JSON-encoded.
	 *
	 * @param string $store_id The store ID.
	 * @throws \Exception If the log cannot be read.
	 *
	 * @return string[] Each element is a log entry.
	 */
	public function get_content( $store_id ): array {
		$table = $this->get_table_name( (string) $store_id );
		if ( ! $this->table_exists( $table ) ) {
			throw new Exception( 'Could not read the log.' );
		}
		$this->flush();

		$entries = array();
		$budget  = self::MAX_RESPONSE_BYTES - strlen( '[]' );
		$bound   = PHP_INT_MAX;
		do {
			/**
			 * Rows of the batch, newest first.
			 *
			 * @var array<int, array{id: string, content: string}>|null $rows
			 */
			$rows = $this->db->get_results(
				$this->prepare(
					"SELECT id, content FROM {$table} WHERE store_id = %s AND id < %d ORDER BY id DESC LIMIT %d",
					(string) $store_id,
					$bound,
					self::READ_BATCH_ROWS
				),
				ARRAY_A
			);
			if ( null === $rows || '' !== $this->db->last_error ) {
				throw new Exception( 'Could not read the log.' );
			}
			$this->db->flush();

			foreach ( $rows as $row ) {
				$size = $this->json_array_item_size( $row['content'] );
				if ( $size > $budget ) {
					break 2;
				}
				$budget   -= $size;
				$entries[] = $row['content'];
				$bound     = (int) $row['id'];
			}
			$is_last_batch = count( $rows ) < self::READ_BATCH_ROWS;
		} while ( ! $is_last_batch );

		return array_reverse( $entries );
	}

	/**
	 * Delete the log entries of a store, or of the current store when none is given.
	 *
	 * @param string|null $store_id The store ID.
	 * @throws \Exception If the log cannot be cleared.
	 */
	public function clear( $store_id = null ): void {
		$store_id = (string) ( $store_id ?? $this->get_current_store_id() );
		$table    = $this->get_table_name( $store_id );
		if ( ! $this->table_exists( $table ) ) {
			throw new Exception( 'Could not clear the log.' );
		}
		$this->flush();

		$deleted = $this->db->delete( $table, array( 'store_id' => $store_id ), array( '%s' ) );
		if ( false === $deleted ) {
			unset( $this->existing_tables[ $table ] );
			throw new Exception( 'Could not clear the log.' );
		}
	}

	/**
	 * Whether entries can be written. Runs no query: a missing table shows up as a failed write.
	 */
	public function setup(): bool {
		return ! isset( $this->failed_tables[ $this->get_table_name() ] );
	}

	/**
	 * Create the log table when it does not exist, and tell whether it exists afterwards.
	 */
	public function create_table(): bool {
		$table = $this->get_table_name();
		unset( $this->existing_tables[ $table ] );
		if ( $this->table_exists( $table ) ) {
			return true;
		}

		$charset_collate = $this->db->get_charset_collate();
		$sql             = "CREATE TABLE {$table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			store_id VARCHAR(127) NOT NULL,
			content LONGTEXT NOT NULL,
			PRIMARY KEY  (id),
			KEY store_id (store_id)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$this->quietly(
			function () use ( $sql ) {
				\dbDelta( $sql );
			}
		);

		if ( ! $this->table_exists( $table ) ) {
			return false;
		}
		unset( $this->failed_tables[ $table ] );
		return true;
	}

	/**
	 * Whether to prune after a batch, at random about once per PRUNE_EVERY_BYTES written, whatever ids the rows got.
	 *
	 * @param int $rows  Number of inserted entries.
	 * @param int $bytes Bytes of the inserted entries.
	 */
	protected function should_prune( int $rows, int $bytes ): bool {
		$every = intdiv( self::PRUNE_EVERY_BYTES * $rows, max( 1, $bytes ) );
		$every = $this->round_down_to_power_of_two( max( self::PRUNE_MIN_ROWS, min( self::PRUNE_MAX_ROWS, $every ) ) );
		return $this->random_int( 1, $every ) <= $rows;
	}

	/**
	 * Random integer between $min and $max, both included.
	 *
	 * @param int $min Lowest value.
	 * @param int $max Highest value.
	 */
	protected function random_int( int $min, int $max ): int {
		return \wp_rand( $min, $max );
	}

	/**
	 * Delete the oldest rows of a store over the row or byte limit.
	 *
	 * @param string $table    The table.
	 * @param string $store_id The store ID.
	 */
	protected function prune( string $table, string $store_id ): void {
		$newest_id = (int) $this->db->get_var( $this->prepare( "SELECT MAX(id) FROM {$table} WHERE store_id = %s", $store_id ) );
		if ( 0 === $newest_id ) {
			return;
		}
		$row_cutoff = $newest_id - $this->max_rows;
		$cutoff     = max( $row_cutoff, $this->byte_cutoff( $table, $store_id, $newest_id, $row_cutoff ) );
		if ( $cutoff > 0 ) {
			$this->db->query( $this->prepare( "DELETE FROM {$table} WHERE store_id = %s AND id <= %d", $store_id, $cutoff ) );
		}
	}

	/**
	 * Id of the newest row past the byte limit, walking back from the newest row, or 0 when every row fits.
	 *
	 * @param string $table      The table.
	 * @param string $store_id   The store ID.
	 * @param int    $newest_id  Id of the newest row.
	 * @param int    $row_cutoff Id up to which rows are deleted anyway.
	 */
	private function byte_cutoff( string $table, string $store_id, int $newest_id, int $row_cutoff ): int {
		$kept_bytes = 0;
		$bound      = $newest_id + 1;
		do {
			/**
			 * Newest rows and their sizes.
			 *
			 * @var array<int, array{id: string, bytes: string}>|null $rows
			 */
			$rows = $this->db->get_results(
				$this->prepare(
					"SELECT id, LENGTH(content) AS bytes FROM {$table} WHERE store_id = %s AND id > %d AND id < %d ORDER BY id DESC LIMIT %d",
					$store_id,
					$row_cutoff,
					$bound,
					self::PRUNE_READ_BATCH_ROWS
				),
				ARRAY_A
			);
			$rows = (array) $rows;
			foreach ( $rows as $row ) {
				$kept_bytes += (int) $row['bytes'];
				if ( $kept_bytes > $this->max_bytes ) {
					return (int) $row['id'];
				}
				$bound = (int) $row['id'];
			}
			$is_last_batch = count( $rows ) < self::PRUNE_READ_BATCH_ROWS;
		} while ( ! $is_last_batch );
		return 0;
	}

	/**
	 * Insert rows into a table and sometimes prune it.
	 *
	 * @param string                                  $table The table.
	 * @param array<int, array{0: string, 1: string}> $rows  The rows, as [store id, content].
	 */
	private function write( string $table, array $rows ): void {
		$values = implode( ',', array_fill( 0, count( $rows ), '(%s,%s)' ) );
		$args   = array();
		$bytes  = 0;
		foreach ( $rows as $row ) {
			$args[] = $row[0];
			$args[] = $row[1];
			$bytes += strlen( $row[1] );
		}
		if ( false === $this->db->query( $this->prepare( "INSERT INTO {$table} (store_id, content) VALUES {$values}", ...$args ) ) ) {
			$this->failed_tables[ $table ] = true;
			return;
		}

		if ( $this->should_prune( count( $rows ), $bytes ) ) {
			foreach ( array_unique( array_column( $rows, 0 ) ) as $store_id ) {
				$this->prune( $table, (string) $store_id );
			}
		}
	}

	/**
	 * Check whether a log table exists.
	 *
	 * @param string $table The table.
	 */
	private function table_exists( string $table ): bool {
		if ( isset( $this->existing_tables[ $table ] ) ) {
			return true;
		}

		$exists = false;
		$this->quietly(
			function () use ( $table, &$exists ) {
				$query  = $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $table ) );
				$exists = $this->db->get_var( (string) $query ) === $table;
			}
		);
		if ( $exists ) {
			$this->existing_tables[ $table ] = true;
		}
		return $exists;
	}

	/**
	 * Cut an entry to MAX_ENTRY_BYTES and replace invalid UTF-8.
	 *
	 * @param string $content The entry.
	 */
	private function sanitize( string $content ): string {
		if ( strlen( $content ) > self::MAX_ENTRY_BYTES ) {
			$content = $this->cut_at_character_boundary( $content, self::MAX_ENTRY_BYTES - strlen( self::TRUNCATION_MARKER ) ) . self::TRUNCATION_MARKER;
		}
		if ( '' !== $content && '' === \wp_check_invalid_utf8( $content ) ) {
			$content = $this->replace_invalid_utf8( $content );
		}
		return $content;
	}

	/**
	 * Cut an entry to at most $length bytes without splitting a UTF-8 character.
	 *
	 * @param string $content The entry.
	 * @param int    $length  Maximum length in bytes.
	 */
	private function cut_at_character_boundary( string $content, int $length ): string {
		$shortest = max( 0, $length - 3 );
		while ( $length > $shortest && self::UTF8_CONTINUATION_BYTE === ( ord( $content[ $length ] ) & 0xC0 ) ) {
			--$length;
		}
		return substr( $content, 0, $length );
	}

	/**
	 * Replace each byte that is not part of a valid UTF-8 character with a question mark.
	 *
	 * @param string $content The entry.
	 */
	private function replace_invalid_utf8( string $content ): string {
		return (string) preg_replace_callback(
			self::VALID_UTF8_RUN_OR_BYTE,
			function ( array $groups ): string {
				return '' !== $groups[1] ? $groups[1] : '?';
			},
			$content
		);
	}

	/**
	 * Size of an entry inside the JSON array the webhook sends, comma included.
	 *
	 * @param string $content The entry.
	 */
	private function json_array_item_size( string $content ): int {
		return strlen( (string) \wp_json_encode( $content ) ) + strlen( ',' );
	}

	/**
	 * Round a positive number down to a power of two.
	 *
	 * @param int $number The number.
	 */
	private function round_down_to_power_of_two( int $number ): int {
		while ( $number & ( $number - 1 ) ) {
			$number &= $number - 1;
		}
		return $number;
	}

	/**
	 * Write the buffer when the request ends, also after a fatal error since WordPress' handler does not exit.
	 */
	private function write_on_shutdown(): void {
		if ( $this->shutdown_registered ) {
			return;
		}
		$this->shutdown_registered = true;
		$this->on_shutdown(
			function () {
				$this->shutdown_registered = false;
				$this->flush();
			}
		);
	}

	/**
	 * Run a callback when the request ends.
	 *
	 * @param callable $callback The callback.
	 */
	protected function on_shutdown( callable $callback ): void {
		register_shutdown_function( $callback );
	}

	/**
	 * Run database calls without printing errors, and leave the shared $wpdb state and $EZSQL_ERROR as they were.
	 *
	 * @param callable $calls The database calls.
	 */
	private function quietly( callable $calls ): void {
		global $EZSQL_ERROR;
		$suppressed = $this->db->suppress_errors( true );
		$errors     = is_array( $EZSQL_ERROR ) ? count( $EZSQL_ERROR ) : 0;
		$state      = array(
			$this->db->insert_id,
			$this->db->last_error,
			$this->db->last_query,
			$this->db->last_result,
			$this->db->num_rows,
			$this->db->rows_affected,
		);
		try {
			$calls();
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
		} finally {
			list(
				$this->db->insert_id,
				$this->db->last_error,
				$this->db->last_query,
				$this->db->last_result,
				$this->db->num_rows,
				$this->db->rows_affected
			) = $state;
			$this->db->suppress_errors( $suppressed );
			if ( is_array( $EZSQL_ERROR ) ) {
				array_splice( $EZSQL_ERROR, $errors );
			}
		}
	}

	/**
	 * Prepare a query that targets the log table.
	 *
	 * @param string $sql     The query, with the table name already in place.
	 * @param mixed  ...$args The query arguments.
	 */
	private function prepare( string $sql, ...$args ): string {
		/**
		 * Query whose only interpolated value is the table name.
		 *
		 * @var literal-string $query
		 */
		$query = $sql;
		return (string) $this->db->prepare( $query, ...$args );
	}

	/**
	 * Get the current store ID.
	 */
	private function get_current_store_id(): string {
		return (string) $this->store_context->getStoreId();
	}
}
