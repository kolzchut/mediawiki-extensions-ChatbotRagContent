<?php

namespace MediaWiki\Extension\ChatbotRagContent\Tests\Integration;

use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\ChatbotRagContent\Maintenance\GetRelevantPageIds;
use MediaWiki\Tests\Maintenance\MaintenanceBaseTestCase;
use Wikimedia\Timestamp\ConvertibleTimestamp;

require_once __DIR__ . '/../../../maintenance/GetRelevantPageIds.php';

/**
 * The script must list exactly what isRelevantTitle() accepts: every such
 * page without --from, and only the ones edited in the window with it.
 *
 * @covers \MediaWiki\Extension\ChatbotRagContent\Maintenance\GetRelevantPageIds
 * @group Database
 */
class GetRelevantPageIdsTest extends MaintenanceBaseTestCase {

	private const OLD_EDIT = '20200101000000';
	private const NEW_EDIT = '20250101000000';

	/** @var int[] Page IDs keyed by a short label. */
	private array $ids = [];

	protected function getMaintenanceClass() {
		return GetRelevantPageIds::class;
	}

	protected function setUp(): void {
		parent::setUp();

		// The allowlist matches the localised full title, e.g. "כל-זכות:..." on he.
		$allowedTitle = $this->getServiceContainer()->getTitleFactory()
			->makeTitle( NS_PROJECT, 'GetRelevantPageIdsTest allowed' )->getFullText();
		$this->overrideConfigValues( [
			// No pingback jobs from the edits below.
			'ChatbotRagContentPingURL' => '',
			'ChatbotRagContentNamespaces' => [ NS_MAIN ],
			'ChatbotRagContentTitleAllowlist' => [ $allowedTitle ],
			'ChatbotRagContentArticleTypeBlocklist' => [],
		] );

		ConvertibleTimestamp::setFakeTime( self::OLD_EDIT );
		$this->ids['old'] = $this->createPage( 'GetRelevantPageIdsTest old', 'Old content.' );

		ConvertibleTimestamp::setFakeTime( self::NEW_EDIT );
		$this->ids['new'] = $this->createPage( 'GetRelevantPageIdsTest new', 'New content.' );
		$this->ids['allowed'] = $this->createPage(
			$allowedTitle, 'Allowlisted outside the RAG namespaces.'
		);
		$this->ids['redirect'] = $this->createPage(
			'GetRelevantPageIdsTest redirect', '#REDIRECT [[GetRelevantPageIdsTest new]]'
		);
		$this->ids['excluded'] = $this->createPage(
			'GetRelevantPageIdsTest excluded', "Opted out.\n__EXCLUDE_FROM_RAG__"
		);
		$this->ids['talk'] = $this->createPage( 'Talk:GetRelevantPageIdsTest new', 'Wrong namespace.' );
		ConvertibleTimestamp::setFakeTime( false );

		DeferredUpdates::doUpdates();
	}

	private function createPage( string $titleText, string $text ): int {
		return $this->editPage( $titleText, $text )->getNewRevision()->getPageId();
	}

	/**
	 * @param array $options
	 * @return string What the script wrote. Under PHPUnit Maintenance::error()
	 *   prints to the same buffer as output(), so the stderr counts are in it too.
	 */
	private function runScript( array $options = [] ): string {
		foreach ( $options as $name => $value ) {
			$this->maintenance->setOption( $name, $value );
		}
		$this->maintenance->execute();
		return $this->getActualOutputForAssertion();
	}

	/**
	 * Only this test's own pages, so that other rows in the test DB do not matter.
	 *
	 * @param string $output
	 * @return int[]
	 */
	private function ownIds( string $output ): array {
		$listed = array_map( 'intval', array_filter( explode( "\n", $output ), 'strlen' ) );
		return array_values( array_intersect( $listed, $this->ids ) );
	}

	public function testWithoutFromListsEveryRelevantPage() {
		$this->assertSame(
			[ $this->ids['old'], $this->ids['new'], $this->ids['allowed'] ],
			$this->ownIds( $this->runScript() )
		);
	}

	public function testFromNarrowsToPagesEditedInTheWindow() {
		$this->assertSame(
			[ $this->ids['new'], $this->ids['allowed'] ],
			$this->ownIds( $this->runScript( [ 'from' => '20240101000000' ] ) )
		);
	}

	public function testToClosesTheWindow() {
		$this->assertSame(
			[ $this->ids['old'] ],
			$this->ownIds( $this->runScript( [ 'from' => '2019-06-01', 'to' => '2021-01-01' ] ) )
		);
	}

	public function testTitlesAddsATabSeparatedColumn() {
		$output = $this->runScript( [ 'from' => '20240101000000', 'titles' => true ] );
		$this->assertStringContainsString(
			$this->ids['new'] . "\tGetRelevantPageIdsTest new\n", $output
		);
	}

	public function testJsonOutputWithTitles() {
		$output = $this->runScript( [ 'from' => '20240101000000', 'output' => 'json', 'with-titles' => true ] );
		// Under PHPUnit the stderr counts land in the same buffer; take the JSON line.
		$this->assertSame( 1, preg_match( '/^\[.*\]$/m', $output, $m ), 'One JSON line' );
		$decoded = json_decode( $m[0], true );
		$this->assertContains(
			[ 'id' => $this->ids['new'], 'title' => 'GetRelevantPageIdsTest new' ],
			$decoded
		);
		$this->assertNotContains( $this->ids['old'], array_column( $decoded, 'id' ) );
	}

	public function testStatsOnlyListsNoIds() {
		$output = $this->runScript( [ 'stats-only' => true ] );
		$this->assertDoesNotMatchRegularExpression( '/^\d+$/m', $output );
		$this->assertStringContainsString( 'Relevant: ', $output );
	}

	public function testToWithoutFromIsRefused() {
		$this->expectCallToFatalError();
		$this->runScript( [ 'to' => '2021-01-01' ] );
	}

	public function testUnknownOutputFormatIsRefused() {
		$this->expectCallToFatalError();
		$this->runScript( [ 'output' => 'xml' ] );
	}

	public function testEmptyWindowIsRefused() {
		$this->expectCallToFatalError();
		$this->runScript( [ 'from' => '2021-01-01', 'to' => '2020-01-01' ] );
	}
}
