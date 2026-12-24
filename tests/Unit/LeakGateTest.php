<?php
/**
 * Tests for the history scan in bin/leak-gate.sh.
 *
 * @package AISemanticInternalLinks
 */

namespace ILSEJ\Tests\Unit;

/**
 * Runs a copy of the gate inside a throwaway Git repository.
 *
 * The gate scans this file too: keep every trailer inside a string, never at the
 * start of a line.
 *
 * @coversNothing
 */
class LeakGateTest extends TestCase {

	private const SESSION = 'Claude-Session: x';

	private const CO_AUTHOR = 'Co-Authored-By: Claude <tool@example.com>';

	private const BOT = 'Co-Authored-By: dependabot[bot] <bot@example.com>';

	/**
	 * The throwaway repository.
	 *
	 * @var string
	 */
	private $repo = '';

	/**
	 * Create a repository with one clean commit and a copy of the gate.
	 *
	 * @return void
	 */
	protected function set_up(): void {
		parent::set_up();

		$this->repo = sys_get_temp_dir() . '/ilsej-leak-gate-' . uniqid( '', true );
		$this->shell( 'mkdir -p ' . escapeshellarg( $this->repo . '/bin' ), '/' );
		$this->shell( 'cp ' . escapeshellarg( dirname( __DIR__, 2 ) . '/bin/leak-gate.sh' ) . ' bin/' );
		$this->shell( 'git init -q . && echo clean > readme.md && git add readme.md && git commit -qm "Start"' );
	}

	/**
	 * Delete the repository.
	 *
	 * @return void
	 */
	protected function tear_down(): void {
		$files = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $this->repo, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $files as $file ) {
			if ( $file->isDir() && ! $file->isLink() ) {
				rmdir( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- WordPress is not loaded in unit tests.
			} else {
				unlink( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- WordPress is not loaded in unit tests.
			}
		}
		rmdir( $this->repo ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- WordPress is not loaded in unit tests.

		parent::tear_down();
	}

	/**
	 * A trailer in a file that was added and later deleted is only left in patch lines.
	 *
	 * @dataProvider provide_trailers
	 *
	 * @param string $line Line of the deleted file.
	 * @return void
	 */
	public function test_finds_a_trailer_in_a_deleted_file( string $line ): void {
		$this->add_file( $line, 'Add notes' );
		$this->shell( 'git rm -q notes.txt && git commit -qm "Delete notes"' );

		[ $code, $output ] = $this->gate();

		$this->assertSame( 1, $code, $output );
		// One hit for the line that was added, one for the line that was removed.
		$this->assertSame( 2, substr_count( $output, 'LEAK (history): git-log-p:' ), $output );
	}

	/**
	 * Trailers the gate has to find.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function provide_trailers(): array {
		return [
			'session line'            => [ self::SESSION ],
			'indented session line'   => [ "\t" . self::SESSION ],
			'co-author line'          => [ self::CO_AUTHOR ],
			'indented co-author line' => [ '  ' . self::CO_AUTHOR ],
			'dash list item'          => [ '- ' . self::SESSION ],
			'star list item'          => [ '* ' . self::CO_AUTHOR ],
			'plus list item'          => [ '+ ' . self::SESSION ],
			'numbered list item'      => [ '1. ' . self::SESSION ],
			'bracket numbered item'   => [ '12) ' . self::CO_AUTHOR ],
			'nested list item'        => [ '  - > ' . self::CO_AUTHOR ],
		];
	}

	/**
	 * A trailer that a commit message carries as a list item, as pasted notes can leave it.
	 *
	 * @return void
	 */
	public function test_finds_a_list_item_trailer_in_a_message(): void {
		$this->add_file( 'clean', "Add notes\n\n* " . self::SESSION . "\n- " . self::CO_AUTHOR );

		[ $code, $output ] = $this->gate();
		$this->assertSame( 1, $code, $output );
		$this->assertSame( 2, substr_count( $output, 'LEAK (history): git-log-p:' ), $output );

		$this->exempt_last_commit();
		[ $code, $output ] = $this->gate();
		$this->assertSame( 0, $code, 'The exemption covers the same forms: ' . $output );
	}

	/**
	 * A bot's co-author line, and a trailer quoted inside a sentence, are not leaks.
	 *
	 * @return void
	 */
	public function test_passes_a_clean_history(): void {
		$this->add_file( self::BOT, 'Add notes' );
		$this->add_file( 'The gate looks for ' . self::SESSION, 'Change notes' );
		$this->add_file( '- The gate looks for ' . self::SESSION, "Change notes again\n\n* " . self::BOT );

		[ $code, $output ] = $this->gate();

		$this->assertSame( 0, $code, $output );
	}

	/**
	 * The exemption covers the message of a listed commit and nothing in its patch.
	 *
	 * @return void
	 */
	public function test_exemption_covers_message_lines_only(): void {
		$message = "Add notes\n\n" . self::SESSION . "\n" . self::CO_AUTHOR;

		$this->add_file( 'clean', $message );
		[ $code, $output ] = $this->gate();
		$this->assertSame( 1, $code, 'A commit that is not listed: ' . $output );

		$this->exempt_last_commit();
		[ $code, $output ] = $this->gate();
		$this->assertSame( 0, $code, 'A listed commit with a clean patch: ' . $output );

		$this->add_file( self::SESSION, $message );
		$this->exempt_last_commit();
		$this->shell( 'git rm -q notes.txt && git commit -qm "Delete notes"' );
		[ $code, $output ] = $this->gate();
		$this->assertSame( 1, $code, 'A listed commit with a trailer in its patch: ' . $output );
		$this->assertSame( 2, substr_count( $output, 'LEAK (history): git-log-p:' ), $output );
	}

	/**
	 * Write one line to notes.txt and commit it.
	 *
	 * @param string $line    File content.
	 * @param string $message Commit message.
	 * @return void
	 */
	private function add_file( string $line, string $message ): void {
		$this->shell(
			"printf '%s\\n' " . escapeshellarg( $line ) . ' > notes.txt && git add notes.txt && git commit -qm ' . escapeshellarg( $message )
		);
	}

	/**
	 * Add the last commit to the exempt list of the copied gate.
	 *
	 * @return void
	 */
	private function exempt_last_commit(): void {
		$this->shell( 'sed "s/^TRAILER_EXEMPT=(/& $(git rev-parse HEAD)/" bin/leak-gate.sh > gate.tmp && mv gate.tmp bin/leak-gate.sh && grep -q "^TRAILER_EXEMPT=( $(git rev-parse HEAD)" bin/leak-gate.sh' );
	}

	/**
	 * Run the copied gate with its history scan.
	 *
	 * @return array{0: int, 1: string} Exit code and output.
	 */
	private function gate(): array {
		return $this->execute( 'LEAK_GATE_TERMS=fixture-only-term bash bin/leak-gate.sh --history', $this->repo );
	}

	/**
	 * Run a set-up command and fail the test if the command fails.
	 *
	 * @param string $command Shell command.
	 * @param string $dir     Folder to run it in; the repository by default.
	 * @return void
	 */
	private function shell( string $command, string $dir = '' ): void {
		[ $code, $output ] = $this->execute( $command, '' === $dir ? $this->repo : $dir );
		$this->assertSame( 0, $code, $command . "\n" . $output );
	}

	/**
	 * Run a command away from the caller's Git settings and from any repository a Git hook points at.
	 *
	 * @param string $command Shell command.
	 * @param string $dir     Folder to run it in.
	 * @return array{0: int, 1: string} Exit code and output.
	 */
	private function execute( string $command, string $dir ): array {
		$setup = 'unset GIT_DIR GIT_WORK_TREE GIT_INDEX_FILE; export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1'
			. ' GIT_AUTHOR_NAME=Test GIT_AUTHOR_EMAIL=test@example.com GIT_COMMITTER_NAME=Test GIT_COMMITTER_EMAIL=test@example.com; ';

		$output = [];
		$code   = 0;
		exec( $setup . 'cd ' . escapeshellarg( $dir ) . ' && { ' . $command . '; } 2>&1', $output, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- The gate is a shell script.

		return [ $code, implode( "\n", $output ) ];
	}
}
