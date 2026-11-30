<?php
/**
 * Incomplete scans must not delete or overwrite trusted data.
 *
 * @package KeepItPeace
 */

use KeepItPeace\Baseline\FileIndexRepository;
use KeepItPeace\Checks\Files\IntegrityCheck;
use KeepItPeace\Findings\Finding;
use KeepItPeace\Findings\FindingRepository;
use KeepItPeace\Remote\HttpClient;
use KeepItPeace\Rules\RuleRepository;
use KeepItPeace\Scan\FileInfo;
use KeepItPeace\Scan\FileWalker;
use KeepItPeace\Scan\Scan;
use KeepItPeace\Scan\ScanContext;
use KeepItPeace\Scan\ScanCoverage;
use KeepItPeace\Scan\ScanLock;
use KeepItPeace\Scan\Scanner;
use KeepItPeace\Scan\ScanTarget;
use KeepItPeace\Settings\Settings;
use PHPUnit\Framework\TestCase;

/**
 * File index stub: answers like the SQL in FileIndexRepository and records what it was asked.
 */
class KipStubFileIndex extends FileIndexRepository {
	/**
	 * Baseline rows not seen in the scan.
	 *
	 * @var string[]
	 */
	public $not_seen = array();
	/**
	 * Calls received.
	 *
	 * @var array
	 */
	public $calls = array();
	/**
	 * Scope state.
	 *
	 * @var bool[]
	 */
	public $initialized = true;
	/**
	 * Baseline complete.
	 *
	 * @var bool
	 */
	public $complete = true;

	public function is_scope_initialized( string $scope ): bool {
		return $this->initialized;
	}

	public function is_baseline_complete( string $scope ): bool {
		return $this->initialized && $this->complete;
	}

	public function mark_scope_initialized( string $scope, int $user_id = 0, bool $complete = true ): void {
		$this->calls['mark'] = $complete;
	}

	public function mark_baseline_complete( string $scope ): void {
		$this->calls['mark_complete'] = true;
	}

	public function record( string $scope, FileInfo $file, string $hash, int $scan_id ): array {
		return array(
			'baseline_hash'  => null,
			'baseline_size'  => null,
			'baseline_perms' => null,
		);
	}

	public function approve_file( string $scope, string $rel, int $user_id = 0 ): void {
		$this->calls['approve_file'][] = $rel;
	}

	public function purge_unbaselined_missing( string $scope, int $scan_id, array $exclude_dirs = array() ): void {
		$this->calls['purge'] = $exclude_dirs;
	}

	public function missing( string $scope, int $scan_id, int $limit, array $exclude_dirs = array() ): array {
		$this->calls['missing'] = $exclude_dirs;
		$rows                   = array();
		foreach ( $this->not_seen as $rel ) {
			if ( ! ScanCoverage::covers( $rel, $exclude_dirs ) ) {
				$rows[] = (object) array(
					'rel_path'      => $rel,
					'baseline_hash' => str_repeat( 'a', 64 ),
				);
			}
		}
		return $rows;
	}
}

/**
 * Minimal $wpdb: answers the scan lookups and records every write.
 */
class KipFakeWpdb {
	/**
	 * Prefix.
	 *
	 * @var string
	 */
	public $prefix = 'wp_';
	/**
	 * Queries run with query().
	 *
	 * @var string[]
	 */
	public $queries = array();
	/**
	 * Running scan ID (0 = none).
	 *
	 * @var int
	 */
	public $running = 0;
	/**
	 * Latest completed scan ID (0 = none).
	 *
	 * @var int
	 */
	public $completed = 0;

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		foreach ( $args as $arg ) {
			$query = preg_replace( '/%[sd]/', is_int( $arg ) ? (string) $arg : "'" . $arg . "'", $query, 1 );
		}
		return $query;
	}

	public function get_row( $query ) {
		foreach ( array( 'running' => $this->running, 'completed' => $this->completed ) as $status => $id ) {
			if ( false !== strpos( $query, "status = '$status'" ) ) {
				return $id ? (object) array(
					'id'              => $id,
					'status'          => $status,
					'trigger_type'    => 'cli',
					'started_at'      => '2026-11-30 00:00:00',
					'finished_at'     => null,
					'updated_at'      => '2026-11-30 00:00:00',
					'progress'        => 0,
					'ruleset_version' => '',
					'plugin_version'  => '',
					'user_id'         => 0,
					'state'           => '{}',
					'summary'         => '{}',
				) : null;
			}
		}
		return null;
	}

	public function query( $query ) {
		$this->queries[] = $query;
		return 1;
	}

	public function get_var( $query ) {
		return 42;
	}
}

/**
 * Tests.
 */
class ScanCoverageTest extends TestCase {

	/**
	 * Fixture root.
	 *
	 * @var string
	 */
	private $root;

	protected function setUp(): void {
		$GLOBALS['kip_test_options'] = array();
		$this->root                  = sys_get_temp_dir() . '/kip-coverage-' . uniqid();
		mkdir( $this->root . '/locked/deep', 0777, true );
		mkdir( $this->root . '/open', 0777, true );
		file_put_contents( $this->root . '/style.css', 'a' );
		file_put_contents( $this->root . '/open/a.php', '<?php' );
		file_put_contents( $this->root . '/locked/backdoor.php', '<?php' );
		file_put_contents( $this->root . '/locked/deep/b.php', '<?php' );
	}

	protected function tearDown(): void {
		if ( is_dir( $this->root . '/locked' ) ) {
			chmod( $this->root . '/locked', 0755 );
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $this->root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $file ) {
			$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
		}
		rmdir( $this->root );
		$GLOBALS['kip_test_options'] = array();
		unset( $GLOBALS['wpdb'] );
	}

	/**
	 * Makes "locked" unreadable, or skips when permissions are not enforced (root, some CI containers).
	 */
	private function lock(): void {
		chmod( $this->root . '/locked', 0000 );
		clearstatcache();
		if ( is_readable( $this->root . '/locked' ) ) {
			$this->markTestSkipped( 'Directory permissions are not enforced for this user (running as root?).' );
		}
	}

	/**
	 * Walks the fixture.
	 *
	 * @param int $files_per_slice Files per slice (0 = no limit).
	 * @param int $max_files       File limit (0 = none).
	 * @return array{result:array,files:string[],errors:string[]}
	 */
	private function walk( int $files_per_slice = 0, int $max_files = 0 ): array {
		$walker = new FileWalker( $this->root, array(), $max_files );
		$files  = array();
		$errors = array();
		$cursor = array();
		do {
			$budget = $files_per_slice;
			$result = $walker->walk(
				$cursor,
				static function ( $file ) use ( &$files ) {
					$files[] = $file->rel_path;
				},
				static function ( $rel, $reason ) use ( &$errors ) {
					$errors[] = $rel;
				},
				static function () use ( &$budget, $files_per_slice ) {
					return 0 === $files_per_slice || $budget-- > 0;
				}
			);
			// Simulates saving the cursor between requests.
			$cursor = json_decode( wp_json_encode( $result['cursor'] ), true );
		} while ( ! $result['done'] );
		sort( $files );
		return compact( 'result', 'files', 'errors' );
	}

	/**
	 * Runs IntegrityCheck::end_target() with the stub index.
	 *
	 * @param string[] $unreadable  Unreadable directories.
	 * @param bool     $limited     File limit reached.
	 * @param bool     $initialized Scope already has a baseline.
	 * @return array{0:Finding[],1:KipStubFileIndex}
	 */
	private function end_target( array $unreadable, bool $limited = false, bool $initialized = true ): array {
		$index              = new KipStubFileIndex();
		$index->initialized = $initialized;
		$index->not_seen    = array( 'locked/backdoor.php', 'locked/deep/b.php', 'removed.css' );
		$target             = new ScanTarget( 'theme:demo', 'theme', 'Demo', $this->root, 'theme' );

		$target->unreadable_dirs = $unreadable;
		$target->limited         = $limited;
		return array( ( new IntegrityCheck() )->end_target( $target, $this->context( $index ) ), $index );
	}

	/**
	 * Scan context with the given file index.
	 *
	 * @param FileIndexRepository $index Index.
	 * @return ScanContext
	 */
	private function context( FileIndexRepository $index ): ScanContext {
		$settings = new Settings( array() );
		$scan     = new Scan();
		$scan->id = 7;
		return new ScanContext( $scan, $settings, new RuleRepository( array(), array() ), $index, new HttpClient( $settings ), microtime( true ) + 10 );
	}

	/**
	 * Target IDs of findings.
	 *
	 * @param Finding[] $findings Findings.
	 * @return string[]
	 */
	private static function targets( array $findings ): array {
		return array_map(
			static function ( Finding $f ) {
				return $f->target;
			},
			$findings
		);
	}

	// --- Walker and scanner ---------------------------------------------------------------

	public function test_walker_reports_unreadable_directories(): void {
		$this->lock();
		$walk = $this->walk();
		$this->assertSame( array( 'locked' ), $walk['result']['unreadable'] );
		$this->assertSame( array( 'locked' ), $walk['errors'] );
		$this->assertSame( array( 'open/a.php', 'style.css' ), $walk['files'] );
	}

	public function test_unreadable_list_survives_resumed_slices(): void {
		$this->lock();
		$walk = $this->walk( 1 );
		$this->assertSame( array( 'locked' ), $walk['result']['unreadable'] );
		$this->assertSame( array( 'open/a.php', 'style.css' ), $walk['files'] );
	}

	public function test_walker_reports_the_file_limit(): void {
		$walk = $this->walk( 0, 2 );
		$this->assertTrue( $walk['result']['limited'] );
		$this->assertCount( 2, $walk['files'] );
	}

	public function test_coverage_is_applied_and_recorded(): void {
		$target = new ScanTarget( 'theme:demo', 'theme', 'Demo', $this->root, 'theme' );
		$state  = array( 'keep_scopes' => array() );

		Scanner::apply_coverage( $target, array(), true, $state, 7, true );
		$this->assertSame( array( 'theme:demo' ), $state['keep_scopes'] );
		$this->assertTrue( $target->limited );
		$this->assertSame(
			array(
				'scan_id'    => 7,
				'unreadable' => array(),
				'limited'    => true,
			),
			ScanCoverage::get( 'theme:demo' )
		);

		$state = array( 'keep_scopes' => array() );
		Scanner::apply_coverage( $target, array( 'locked' ), false, $state, 8, true );
		$this->assertSame( array( 'theme:demo' ), $state['keep_scopes'] );
		$this->assertSame( array( 'locked' ), ScanCoverage::unreadable( 'theme:demo' ) );

		$state = array( 'keep_scopes' => array() );
		Scanner::apply_coverage( $target, array(), false, $state, 9, true );
		$this->assertSame( array(), $state['keep_scopes'] );
		$this->assertTrue( ScanCoverage::is_complete( ScanCoverage::get( 'theme:demo' ) ) );
	}

	public function test_coverage_is_not_recorded_without_the_integrity_check(): void {
		$target = new ScanTarget( 'theme:demo', 'theme', 'Demo', $this->root, 'theme' );
		$state  = array( 'keep_scopes' => array() );
		ScanCoverage::record( 'theme:demo', 5, array(), false );
		Scanner::apply_coverage( $target, array(), false, $state, 9, false );
		$this->assertSame( 5, ScanCoverage::get( 'theme:demo' )['scan_id'], 'The old record stays and no longer matches the latest scan' );
	}

	// --- Integrity check ------------------------------------------------------------------

	public function test_limited_target_reports_no_deletions_and_purges_nothing(): void {
		list( $findings, $index ) = $this->end_target( array(), true );
		$this->assertSame( array(), $findings );
		$this->assertArrayNotHasKey( 'purge', $index->calls );
		$this->assertArrayNotHasKey( 'missing', $index->calls );
		$this->assertArrayNotHasKey( 'mark_complete', $index->calls );
	}

	public function test_files_below_unreadable_dirs_are_not_reported_deleted(): void {
		list( $findings, $index ) = $this->end_target( array( 'locked' ) );
		$this->assertSame( array( 'removed.css' ), self::targets( $findings ) );
		$this->assertSame( array( 'locked' ), $index->calls['missing'] );
		$this->assertSame( array( 'locked' ), $index->calls['purge'] );
	}

	public function test_complete_scan_reports_deletions(): void {
		list( $findings, $index ) = $this->end_target( array() );
		$this->assertCount( 3, $findings );
		$this->assertSame( 'integrity.deleted', $findings[0]->rule_id );
		$this->assertSame( array(), $index->calls['purge'] );
	}

	public function test_first_scan_with_file_limit_marks_baseline_incomplete(): void {
		list( $findings, $index ) = $this->end_target( array(), true, false );
		$this->assertSame( array(), $findings );
		$this->assertFalse( $index->calls['mark'] );
		$this->assertArrayNotHasKey( 'purge', $index->calls );

		list( , $index ) = $this->end_target( array(), false, false );
		$this->assertTrue( $index->calls['mark'] );
	}

	public function test_incomplete_baseline_adds_unseen_files_silently(): void {
		$index              = new KipStubFileIndex();
		$index->initialized = true;
		$index->complete    = false;
		$target             = new ScanTarget( 'theme:demo', 'theme', 'Demo', $this->root, 'theme' );
		$file               = FileInfo::from_path( $this->root . '/open/a.php', 'open/a.php' );
		$check              = new IntegrityCheck();

		$this->assertSame( array(), $check->analyze_file( $file, $target, $this->context( $index ) ) );
		$this->assertSame( array( 'open/a.php' ), $index->calls['approve_file'] );

		// A complete scan of the incomplete baseline marks it complete; later new files are reported.
		list( , $complete_index ) = $this->end_target( array() );
		$this->assertArrayNotHasKey( 'mark_complete', $complete_index->calls, 'Already complete' );
		$index->calls = array();
		$check->end_target( $target, $this->context( $index ) );
		$this->assertTrue( $index->calls['mark_complete'] );

		$index->complete = true;
		$findings        = $check->analyze_file( $file, $target, $this->context( $index ) );
		$this->assertSame( 'integrity.added', $findings[0]->rule_id );
	}

	// --- Approval -------------------------------------------------------------------------

	public function test_block_reasons(): void {
		$complete = array(
			'scan_id'    => 9,
			'unreadable' => array(),
			'limited'    => false,
		);
		$this->assertSame( '', ScanCoverage::block_reason( $complete, 9, false ) );
		$this->assertSame( ScanCoverage::BLOCK_RUNNING, ScanCoverage::block_reason( $complete, 9, true ) );
		$this->assertSame( ScanCoverage::BLOCK_STALE, ScanCoverage::block_reason( $complete, 10, false ) );
		$this->assertSame( ScanCoverage::BLOCK_NOT_SCANNED, ScanCoverage::block_reason( null, 9, false ) );
		$this->assertSame( ScanCoverage::BLOCK_NOT_SCANNED, ScanCoverage::block_reason( $complete, 0, false ) );
		$this->assertSame( ScanCoverage::BLOCK_LIMITED, ScanCoverage::block_reason( array_merge( $complete, array( 'limited' => true ) ), 9, false ) );
		$this->assertSame( ScanCoverage::BLOCK_UNREADABLE, ScanCoverage::block_reason( array_merge( $complete, array( 'unreadable' => array( 'inc' ) ) ), 9, false ) );
		$this->assertStringContainsString( 'file limit', ScanCoverage::message( ScanCoverage::BLOCK_LIMITED ) );
	}

	/**
	 * Calls approve_scope() against the fake $wpdb.
	 *
	 * @param int         $completed Latest completed scan.
	 * @param int         $running   Running scan.
	 * @param array|null  $coverage  Coverage record args (scan_id, unreadable, limited), null = none.
	 * @return array{0:int|WP_Error,1:KipFakeWpdb}
	 */
	private function approve( int $completed, int $running, ?array $coverage ): array {
		$wpdb            = new KipFakeWpdb();
		$wpdb->completed = $completed;
		$wpdb->running   = $running;
		$GLOBALS['wpdb'] = $wpdb;
		if ( $coverage ) {
			ScanCoverage::record( 'theme:demo', $coverage[0], $coverage[1], $coverage[2] );
		}
		return array( ( new FileIndexRepository() )->approve_scope( 'theme:demo', 1 ), $wpdb );
	}

	public function test_approve_scope_refuses_limited_scan_and_changes_nothing(): void {
		list( $result, $wpdb ) = $this->approve( 9, 0, array( 9, array(), true ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( array( 'reason' => ScanCoverage::BLOCK_LIMITED ), $result->get_error_data() );
		$this->assertSame( array(), $wpdb->queries, 'No DELETE or UPDATE' );
	}

	public function test_approve_scope_refuses_while_a_scan_is_running(): void {
		list( $result, $wpdb ) = $this->approve( 9, 10, array( 9, array(), false ) );
		$this->assertSame( array( 'reason' => ScanCoverage::BLOCK_RUNNING ), $result->get_error_data() );
		$this->assertSame( array(), $wpdb->queries );

		// The lock alone (a slice in progress) also blocks.
		$GLOBALS['kip_test_options'][ ScanLock::OPTION ] = time() + 60;
		list( $result ) = $this->approve( 9, 0, array( 9, array(), false ) );
		$this->assertSame( array( 'reason' => ScanCoverage::BLOCK_RUNNING ), $result->get_error_data() );
	}

	public function test_approve_scope_refuses_coverage_from_an_older_scan(): void {
		list( $result, $wpdb ) = $this->approve( 10, 0, array( 9, array(), false ) );
		$this->assertSame( array( 'reason' => ScanCoverage::BLOCK_STALE ), $result->get_error_data() );
		$this->assertSame( array(), $wpdb->queries );

		list( $result ) = $this->approve( 10, 0, null );
		$this->assertInstanceOf( WP_Error::class, $result );
	}

	public function test_approve_scope_uses_the_completed_scan_as_reference(): void {
		list( $result, $wpdb ) = $this->approve( 9, 0, array( 9, array(), false ) );
		$this->assertSame( 42, $result );
		$this->assertCount( 2, $wpdb->queries );
		$this->assertStringContainsString( "WHERE scope = 'theme:demo' AND last_seen_scan_id < 9", $wpdb->queries[0] );
		$this->assertStringStartsWith( 'UPDATE', $wpdb->queries[1] );
	}

	// --- Helpers --------------------------------------------------------------------------

	public function test_covers(): void {
		$this->assertTrue( ScanCoverage::covers( 'locked/a.php', array( 'locked' ) ) );
		$this->assertTrue( ScanCoverage::covers( 'locked/deep/b.php', array( 'locked' ) ) );
		$this->assertTrue( ScanCoverage::covers( 'anything.php', array( '.' ) ) );
		$this->assertFalse( ScanCoverage::covers( 'locked-not/a.php', array( 'locked' ) ) );
		$this->assertFalse( ScanCoverage::covers( 'a.php', array() ) );
	}

	public function test_keep_entries_for_one_target(): void {
		$finding = Finding::create(
			array(
				'check_id'     => 'files.code_pattern',
				'rule_id'      => 'php.eval',
				'target_scope' => 'theme:demo',
				'target'       => 'big.php',
			)
		);
		$this->assertTrue( FindingRepository::is_kept( $finding, array( array( 'files.code_pattern', '*', 'theme:demo', 'big.php' ) ) ) );
		$this->assertFalse( FindingRepository::is_kept( $finding, array( array( 'files.code_pattern', '*', 'theme:demo', 'other.php' ) ) ) );
		$this->assertFalse( FindingRepository::is_kept( $finding, array( array( 'files.integrity', '*', 'theme:demo', 'big.php' ) ) ) );
		$this->assertTrue( FindingRepository::is_kept( $finding, array( array( 'files.code_pattern', 'php.eval' ) ) ) );
	}
}
