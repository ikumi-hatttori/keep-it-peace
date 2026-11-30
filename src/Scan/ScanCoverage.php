<?php
/**
 * How much of each target the last scan could see.
 *
 * @package KeepItPeace
 */

namespace KeepItPeace\Scan;

use KeepItPeace\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Records, per target, whether the last file scan saw every file: which directories could not be
 * read and whether the file limit stopped the walk, together with the scan ID.
 *
 * Data from an incomplete scan must never delete or overwrite trusted data: files that were not
 * seen are not reported as deleted, their findings are not resolved and the baseline cannot be
 * approved. Approval also requires that no scan is running and that the record belongs to the
 * latest completed scan.
 */
final class ScanCoverage {

	const OPTION = 'keepitpeace_scan_coverage';

	const BLOCK_RUNNING     = 'running';
	const BLOCK_NOT_SCANNED = 'not_scanned';
	const BLOCK_STALE       = 'stale';
	const BLOCK_LIMITED     = 'limited';
	const BLOCK_UNREADABLE  = 'unreadable';

	/**
	 * Records the coverage of a target in a scan. Only call this when the baseline rows of the
	 * target were updated in that scan (the integrity check ran for it).
	 *
	 * @param string   $scope      Target ID.
	 * @param int      $scan_id    Scan ID.
	 * @param string[] $unreadable Directories that could not be listed ('.' = the root).
	 * @param bool     $limited    The file limit stopped the walk.
	 */
	public static function record( string $scope, int $scan_id, array $unreadable, bool $limited ): void {
		$all           = self::all();
		$all[ $scope ] = array(
			'scan_id'    => $scan_id,
			'unreadable' => array_values( array_unique( array_map( 'strval', $unreadable ) ) ),
			'limited'    => $limited,
		);
		update_option( self::OPTION, $all, false );
	}

	/**
	 * Coverage of a target in its last recorded scan.
	 *
	 * @param string $scope Target ID.
	 * @return array{scan_id:int,unreadable:string[],limited:bool}|null
	 */
	public static function get( string $scope ): ?array {
		$all = self::all();
		if ( ! isset( $all[ $scope ] ) || ! is_array( $all[ $scope ] ) ) {
			return null;
		}
		return array(
			'scan_id'    => (int) ( $all[ $scope ]['scan_id'] ?? 0 ),
			'unreadable' => array_map( 'strval', (array) ( $all[ $scope ]['unreadable'] ?? array() ) ),
			'limited'    => ! empty( $all[ $scope ]['limited'] ),
		);
	}

	/**
	 * Unreadable directories of a target in its last recorded scan.
	 *
	 * @param string $scope Target ID.
	 * @return string[]
	 */
	public static function unreadable( string $scope ): array {
		$record = self::get( $scope );
		return $record ? $record['unreadable'] : array();
	}

	/**
	 * Whether a record shows that every file was seen.
	 *
	 * @param array|null $record Record from get().
	 * @return bool
	 */
	public static function is_complete( ?array $record ): bool {
		return null !== $record && empty( $record['limited'] ) && empty( $record['unreadable'] );
	}

	/**
	 * Why the baseline of a target cannot be approved now ('' = it can).
	 *
	 * @param array|null $record           Coverage record of the target.
	 * @param int        $latest_completed ID of the latest completed scan (0 = none).
	 * @param bool       $running          A scan is running or holds the lock.
	 * @return string One of the BLOCK_* constants, or ''.
	 */
	public static function block_reason( ?array $record, int $latest_completed, bool $running ): string {
		if ( $running ) {
			return self::BLOCK_RUNNING;
		}
		if ( null === $record || $latest_completed <= 0 ) {
			return self::BLOCK_NOT_SCANNED;
		}
		if ( (int) $record['scan_id'] !== $latest_completed ) {
			return self::BLOCK_STALE;
		}
		if ( ! empty( $record['limited'] ) ) {
			return self::BLOCK_LIMITED;
		}
		if ( ! empty( $record['unreadable'] ) ) {
			return self::BLOCK_UNREADABLE;
		}
		return '';
	}

	/**
	 * Why the baseline of a target cannot be approved now, from the current site state.
	 *
	 * @param string $scope Target ID.
	 * @return string One of the BLOCK_* constants, or ''.
	 */
	public static function approval_block( string $scope ): string {
		$plugin  = Plugin::instance();
		$running = ScanLock::is_locked() || null !== $plugin->scans()->get_running();
		$latest  = $plugin->scans()->latest_completed();
		return self::block_reason( self::get( $scope ), $latest ? $latest->id : 0, $running );
	}

	/**
	 * Translated explanation of a block reason.
	 *
	 * @param string     $reason BLOCK_* constant.
	 * @param array|null $record Coverage record (for the directory list).
	 * @return string
	 */
	public static function message( string $reason, ?array $record = null ): string {
		switch ( $reason ) {
			case self::BLOCK_RUNNING:
				return __( 'A scan is running. Wait until it has finished, then approve.', 'keep-it-peace' );
			case self::BLOCK_NOT_SCANNED:
			case self::BLOCK_STALE:
				return __( 'The latest completed scan did not check the files of this target. Run a full scan with the file integrity check enabled, then approve.', 'keep-it-peace' );
			case self::BLOCK_LIMITED:
				return __( 'The file limit was reached, so not all files could be checked. Add exclude patterns or raise the file limit in Settings → Checks, scan again, then approve.', 'keep-it-peace' );
			case self::BLOCK_UNREADABLE:
				$dirs = $record ? (array) $record['unreadable'] : array();
				/* translators: %s: directories. */
				return sprintf( __( 'The last scan could not read %s. Fix the permissions, scan again, then approve.', 'keep-it-peace' ), implode( ', ', array_slice( $dirs, 0, 5 ) ) . ( count( $dirs ) > 5 ? ', …' : '' ) );
		}
		return '';
	}

	/**
	 * Whether a relative path is inside one of the directories.
	 *
	 * @param string   $rel_path Path relative to the target root.
	 * @param string[] $dirs     Directories ('.' = everything).
	 * @return bool
	 */
	public static function covers( string $rel_path, array $dirs ): bool {
		foreach ( $dirs as $dir ) {
			$dir = trim( (string) $dir, '/' );
			if ( '.' === $dir || '' === $dir || $rel_path === $dir || 0 === strpos( $rel_path, $dir . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * All records.
	 *
	 * @return array
	 */
	private static function all(): array {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) ? $all : array();
	}
}
