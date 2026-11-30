<?php
/**
 * Baseline approval.
 *
 * @package KeepItPeace
 */

namespace KeepItPeace\Baseline;

use KeepItPeace\Checks\Files\IntegrityCheck;
use KeepItPeace\Plugin;
use KeepItPeace\Scan\ScanCoverage;

defined( 'ABSPATH' ) || exit;

/**
 * Approves the state recorded by the latest scan as the new baseline.
 */
final class BaselineActions {

	/**
	 * Why a target cannot be approved now, as a translated message ('' = it can).
	 *
	 * Approval is refused while a scan is running, and unless the latest completed scan saw every
	 * file of the target (no unreadable directories, file limit not reached): approving would
	 * otherwise drop the baseline rows of files that were not checked.
	 *
	 * @param string $scope Target ID.
	 * @return string
	 */
	public static function blocked_reason( string $scope ): string {
		$reason = ScanCoverage::approval_block( $scope );
		return '' === $reason ? '' : ScanCoverage::message( $reason, ScanCoverage::get( $scope ) );
	}

	/**
	 * Approves a scope.
	 *
	 * @param Plugin $plugin  Plugin.
	 * @param string $scope   Scope (target ID).
	 * @param int    $user_id User.
	 * @return int|\WP_Error Files in the baseline, or an error explaining why approval was refused.
	 */
	public static function approve( Plugin $plugin, string $scope, int $user_id ) {
		$files = $plugin->files();
		$count = $files->approve_scope( $scope, $user_id );
		if ( is_wp_error( $count ) ) {
			return $count;
		}

		if ( has_action( 'keepitpeace_baseline_file_recorded' ) ) {
			$root = $plugin->targets()->resolve_scope_root( $scope, $plugin->settings() );
			if ( null !== $root ) {
				$after = 0;
				do {
					$rows = $files->rows( $scope, $after, 500 );
					foreach ( $rows as $row ) {
						$after = (int) $row->id;
						IntegrityCheck::fire_recorded( $root . '/' . $row->rel_path, $scope, (string) $row->rel_path, (string) $row->baseline_hash );
					}
					$more = 500 === count( $rows );
				} while ( $more );
			}
		}

		$plugin->findings()->resolve_scope( 'files.integrity', $scope, $user_id );

		/**
		 * Fires after a baseline was approved.
		 *
		 * @param string $scope   Scope.
		 * @param int    $count   Files in the baseline.
		 * @param int    $user_id User.
		 */
		do_action( 'keepitpeace_baseline_approved', $scope, $count, $user_id );
		return $count;
	}
}
