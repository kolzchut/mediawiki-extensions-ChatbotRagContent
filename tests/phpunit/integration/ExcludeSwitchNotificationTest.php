<?php

namespace MediaWiki\Extension\ChatbotRagContent\Tests\Integration;

use JobQueue;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Permissions\UltimateAuthority;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;
use WikiRevision;

/**
 * Which page events notify the RAG service, for a page that carries
 * __EXCLUDE_FROM_RAG__ and for one that does not. The events are real ones,
 * so the hooks run where core runs them: before the edit's own page_props
 * row is written.
 *
 * @covers \MediaWiki\Extension\ChatbotRagContent\Hooks
 * @covers \MediaWiki\Extension\ChatbotRagContent\ChatbotRagContent
 * @group Database
 */
class ExcludeSwitchNotificationTest extends MediaWikiIntegrationTestCase {

	private const PLAIN = 'Some text.';
	private const EXCLUDED = "Some text.\n__EXCLUDE_FROM_RAG__";

	protected function setUp(): void {
		parent::setUp();

		$this->overrideConfigValues( [
			'ChatbotRagContentPingURL' => 'https://example.invalid/ping',
			'ChatbotRagContentNamespaces' => [ NS_MAIN ],
			'ChatbotRagContentArticleTypeBlocklist' => [],
			'ChatbotRagContentTitleAllowlist' => [],
		] );
	}

	private function ragQueue(): JobQueue {
		return $this->getServiceContainer()->getJobQueueGroup()->get( 'ragUpdate' );
	}

	/**
	 * Save a page, run its updates, and forget the notifications that caused.
	 *
	 * @param string $name
	 * @param string $wikitext
	 * @return Title
	 */
	private function givenPage( string $name, string $wikitext ): Title {
		$this->save( $name, $wikitext );
		$this->ragQueue()->delete();

		return Title::newFromText( $name );
	}

	private function save( string $name, string $wikitext ): void {
		$this->assertStatusGood( $this->editPage( $name, $wikitext ) );
		DeferredUpdates::doUpdates();
	}

	private function countNotifications(): int {
		DeferredUpdates::doUpdates();
		$queue = $this->ragQueue();
		$queue->flushCaches();

		return $queue->getSize();
	}

	private function isStoredAsExcluded( Title $title ): bool {
		return (bool)$this->getDb()->newSelectQueryBuilder()
			->select( 'pp_page' )
			->from( 'page_props' )
			->where( [ 'pp_page' => $title->getArticleID(), 'pp_propname' => 'exclude_from_rag' ] )
			->caller( __METHOD__ )
			->fetchRowCount();
	}

	public static function provideEdits(): array {
		return [
			'the switch is removed' => [ self::EXCLUDED, self::PLAIN, 1 ],
			'the switch is added' => [ self::PLAIN, self::EXCLUDED, 1 ],
			'an excluded page is edited' => [ self::EXCLUDED, 'More. ' . self::EXCLUDED, 0 ],
			'an ordinary page is edited' => [ self::PLAIN, 'More. ' . self::PLAIN, 1 ],
			'an excluded page gets a null edit' => [ self::EXCLUDED, self::EXCLUDED, 0 ],
			'an ordinary page gets a null edit' => [ self::PLAIN, self::PLAIN, 1 ],
		];
	}

	/**
	 * @dataProvider provideEdits
	 */
	public function testEdit( string $before, string $after, int $expected ) {
		$this->givenPage( 'RagSwitchEdit', $before );

		$this->editPage( 'RagSwitchEdit', $after );

		$this->assertSame( $expected, $this->countNotifications() );
	}

	/**
	 * The switch can also come from a template. Its removal there reaches the
	 * page through a refreshLinks job, not through an edit of the page.
	 */
	public function testSwitchRemovedFromATemplateNotifiesAboutThePage() {
		$this->save( 'Template:RagSwitch', '__EXCLUDE_FROM_RAG__' );
		$page = $this->givenPage( 'RagSwitchTranscluder', 'Text. {{RagSwitch}}' );
		$this->assertTrue( $this->isStoredAsExcluded( $page ), 'The template should exclude the page' );

		$this->save( 'Template:RagSwitch', 'Nothing.' );
		$this->assertSame( 0, $this->countNotifications(), 'The template itself is not RAG content' );
		$this->runJobs( [ 'minJobs' => 1 ], [ 'type' => 'refreshLinks' ] );

		$this->assertFalse( $this->isStoredAsExcluded( $page ), 'The page should be back in' );
		$this->assertSame( 1, $this->countNotifications() );
	}

	/**
	 * The service answers a notification by fetching the page from our REST
	 * route, which decides by the stored property. A notification sent before
	 * that row is written would be answered from the old state.
	 */
	public function testNotificationIsQueuedOnlyOnceThePropertyIsStored() {
		$this->givenPage( 'RagSwitchOrder', self::PLAIN );
		$queuedBeforeWrite = null;
		// LinksUpdate runs just before the link tables, page_props included.
		$this->setTemporaryHook( 'LinksUpdate', function () use ( &$queuedBeforeWrite ) {
			$queue = $this->ragQueue();
			$queue->flushCaches();
			$queuedBeforeWrite = $queue->getSize();
		} );

		$this->editPage( 'RagSwitchOrder', self::EXCLUDED );

		$this->assertSame( 1, $this->countNotifications() );
		$this->assertSame( 0, $queuedBeforeWrite );
	}

	public static function providePageStates(): array {
		return [
			'ordinary page' => [ self::PLAIN, 1 ],
			'excluded page' => [ self::EXCLUDED, 0 ],
		];
	}

	/**
	 * @dataProvider providePageStates
	 */
	public function testMove( string $wikitext, int $expected ) {
		$old = $this->givenPage( 'RagSwitchMoveFrom', $wikitext );

		$this->assertStatusGood(
			$this->getServiceContainer()->getMovePageFactory()
				->newMovePage( $old, Title::newFromText( 'RagSwitchMoveTo' ) )
				->move( $this->getTestSysop()->getUser(), 'test', false )
		);

		$this->assertSame( $expected, $this->countNotifications() );
	}

	/**
	 * @dataProvider providePageStates
	 */
	public function testImportOntoAnExistingPage( string $wikitext, int $expected ) {
		$page = $this->givenPage( 'RagSwitchImport', $wikitext );

		$this->importRevision( $page, 'Imported. ' . $wikitext );

		$this->assertSame( $expected, $this->countNotifications() );
	}

	public function testImportThatRemovesTheSwitchNotifies() {
		$page = $this->givenPage( 'RagSwitchImportRemoves', self::EXCLUDED );

		$this->importRevision( $page, self::PLAIN );

		$this->assertSame( 1, $this->countNotifications() );
	}

	private function importRevision( Title $title, string $wikitext ): void {
		$revision = new WikiRevision();
		$revision->setTitle( $title );
		$revision->setContent(
			'main',
			$this->getServiceContainer()->getContentHandlerFactory()
				->getContentHandler( CONTENT_MODEL_WIKITEXT )->unserializeContent( $wikitext )
		);
		$revision->setUsername( 'imported>Importer' );
		$revision->setTimestamp( wfTimestamp( TS_MW, time() + 60 ) );
		$this->assertTrue( $revision->importOldRevision() );
	}

	public static function provideDeletablePages(): array {
		return [
			'ordinary page' => [ self::PLAIN ],
			'excluded page' => [ self::EXCLUDED ],
		];
	}

	/**
	 * A deletion notifies whatever the page held (see onPageDeletionDataUpdates).
	 * It also drops the page's stored properties, so an undeletion is judged
	 * like a new page: it notifies, and the REST route answers for the switch.
	 *
	 * @dataProvider provideDeletablePages
	 */
	public function testDeleteAndUndelete( string $wikitext ) {
		$page = $this->givenPage( 'RagSwitchDelete', $wikitext );
		$wikiPage = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $page );

		$this->deletePage( $wikiPage );
		$this->assertSame( 1, $this->countNotifications(), 'Deletion' );

		$this->runJobs( [ 'minJobs' => 0 ], [ 'type' => 'deleteLinks' ] );
		$this->ragQueue()->delete();
		$this->assertStatusGood(
			$this->getServiceContainer()->getUndeletePageFactory()
				->newUndeletePage( $wikiPage, new UltimateAuthority( $this->getTestSysop()->getUser() ) )
				->undeleteUnsafe( 'test' )
		);
		$this->assertSame( 1, $this->countNotifications(), 'Undeletion' );
	}
}
