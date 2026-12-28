<?php

namespace MediaWiki\Extension\ChatbotRagContent\Tests\Integration;

use ApiMain;
use AutoLoader;
use ExtensionRegistry;
use JsonContent;
use MediaWiki\Context\RequestContext;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\ArticleType\ArticleType;
use MediaWiki\Extension\ChatbotRagContent\RestApiGetContent;
use MediaWiki\Extension\ChatbotRagContent\Tests\NotificationTestTrait;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Rest\HttpException;
use MediaWiki\Rest\RequestData;
use MediaWiki\Session\SessionManager;
use MediaWiki\Specials\SpecialPageLanguage;
use MediaWiki\Tests\Rest\Handler\HandlerTestTrait;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;
use Psr\Log\LogLevel;
use RefreshLinksJob;
use TestLogger;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\TestingAccessWrapper;
use Wikimedia\Timestamp\ConvertibleTimestamp;
use WikitextContent;

/**
 * The RAG service is told about an edit when the page belongs in the index
 * before it or after it, and only then. Covers the article type, redirects and
 * the content model; ExcludeSwitchNotificationTest covers the switch.
 *
 * @covers \MediaWiki\Extension\ChatbotRagContent\Hooks
 * @covers \MediaWiki\Extension\ChatbotRagContent\ChatbotRagContent
 * @covers \MediaWiki\Extension\ChatbotRagContent\RestApiGetContent::run
 * @group Database
 */
class IndexMembershipNotificationTest extends MediaWikiIntegrationTestCase {
	use NotificationTestTrait;
	use HandlerTestTrait;

	private const PLAIN = 'Some text.';
	private const RIGHT = 'Some text. {{#articletype:right}}';
	private const LAW = 'Some text. {{#articletype:law}}';
	private const EXCLUDED = "Some text.\n__EXCLUDE_FROM_RAG__";
	private const REDIRECT = '#REDIRECT [[Elsewhere]]';

	/** @var array|null ExtensionRegistry's list, when the stand-in changed it */
	private ?array $loadedExtensions = null;

	/** @var int|null The fake time, once a test has set one */
	private ?int $now = null;

	protected function setUp(): void {
		parent::setUp();

		$this->overrideConfigValues( [
			'ChatbotRagContentPingURL' => 'https://example.invalid/ping',
			'ChatbotRagContentNamespaces' => [ NS_MAIN ],
			'ChatbotRagContentArticleTypeBlocklist' => [ 'law' ],
			'ChatbotRagContentTitleAllowlist' => [ 'RagAllowlisted' ],
		] );
		if ( !ExtensionRegistry::getInstance()->isLoaded( 'ArticleType' ) ) {
			$this->standInForArticleType();
		}
	}

	protected function tearDown(): void {
		if ( $this->loadedExtensions !== null ) {
			TestingAccessWrapper::newFromObject( ExtensionRegistry::getInstance() )
				->loaded = $this->loadedExtensions;
		}
		parent::tearDown();
	}

	/**
	 * ArticleType is optional, and the wiki the suite usually runs in does not
	 * load it. Use its real class, which reads the stored type, and set the page
	 * property as its parser function does. Unparsed, {{#articletype:law}} is
	 * left in the text, which is where this finds the type.
	 */
	private function standInForArticleType(): void {
		$dir = dirname( __DIR__, 4 ) . '/WRArticleType/includes/';
		if ( !is_file( $dir . 'ArticleType.php' ) ) {
			$this->markTestSkipped( 'The ArticleType extension is neither loaded nor next to this one' );
		}
		AutoLoader::registerNamespaces( [ 'MediaWiki\\Extension\\ArticleType\\' => $dir ] );
		$registry = TestingAccessWrapper::newFromObject( ExtensionRegistry::getInstance() );
		$this->loadedExtensions = $registry->loaded;
		$registry->loaded = $this->loadedExtensions + [ 'ArticleType' => [ 'version' => '0' ] ];
		$this->setTemporaryHook( 'ParserAfterParse', static function ( $parser, $text ) {
			if ( preg_match( '/#articletype:(\w+)/', $text, $matches ) ) {
				$parser->getOutput()->setPageProperty( ArticleType::DATA_VAR, $matches[1] );
			}
		}, false );
	}

	public static function provideEdits(): array {
		return [
			'excluded type to allowed type' => [ self::LAW, self::RIGHT, 1 ],
			'excluded type to no type' => [ self::LAW, self::PLAIN, 1 ],
			'allowed type to excluded type' => [ self::RIGHT, self::LAW, 1 ],
			'no type to excluded type' => [ self::PLAIN, self::LAW, 1 ],
			'allowed type kept' => [ self::RIGHT, 'More. ' . self::RIGHT, 1 ],
			'excluded type kept' => [ self::LAW, 'More. ' . self::LAW, 0 ],
			'excluded type, null edit' => [ self::LAW, self::LAW, 0 ],
			'article to redirect' => [ self::PLAIN, self::REDIRECT, 1 ],
			'redirect to article' => [ self::REDIRECT, self::PLAIN, 1 ],
			'redirect to another redirect' => [ self::REDIRECT, '#REDIRECT [[Third]]', 0 ],
			'redirect, null edit' => [ self::REDIRECT, self::REDIRECT, 0 ],
			'redirect to excluded type' => [ self::REDIRECT, self::LAW, 0 ],
			'excluded type to redirect' => [ self::LAW, self::REDIRECT, 0 ],
			'switched-off page to redirect' => [ self::EXCLUDED, self::REDIRECT, 0 ],
			'switched-off page to excluded type' => [ self::EXCLUDED, self::LAW, 0 ],
			'excluded type to switched-off page' => [ self::LAW, self::EXCLUDED, 0 ],
		];
	}

	/**
	 * @dataProvider provideEdits
	 */
	public function testEdit( string $before, string $after, int $expected ) {
		$this->givenPage( 'RagMember', $before );

		$this->editPage( 'RagMember', $after );

		$this->assertSame( $expected, $this->countNotifications() );
	}

	public static function provideNewPages(): array {
		return [
			'article' => [ self::PLAIN, 1 ],
			'excluded type' => [ self::LAW, 0 ],
			'redirect' => [ self::REDIRECT, 0 ],
			'switched-off page' => [ self::EXCLUDED, 0 ],
		];
	}

	/**
	 * @dataProvider provideNewPages
	 */
	public function testCreation( string $wikitext, int $expected ) {
		$this->editPage( 'RagMemberNew', $wikitext );

		$this->assertSame( $expected, $this->countNotifications() );
	}

	public function testContentModelChange() {
		$this->givenPage( 'RagMemberModel', self::PLAIN );

		$this->editPage( 'RagMemberModel', new JsonContent( '{}' ) );
		$this->assertSame( 1, $this->countNotifications(), 'Wikitext to JSON' );

		$this->ragQueue()->delete();
		$this->editPage( 'RagMemberModel', new JsonContent( '{ "a": 1 }' ) );
		$this->assertSame( 0, $this->countNotifications(), 'JSON edited' );

		$this->editPage( 'RagMemberModel', new JsonContent( '{ "a": 1 }' ) );
		$this->assertSame( 0, $this->countNotifications(), 'JSON, null edit' );

		$this->editPage( 'RagMemberModel', new WikitextContent( self::PLAIN ) );
		$this->assertSame( 1, $this->countNotifications(), 'JSON to wikitext' );
	}

	public function testContentModelChangeOfAnExcludedTypeIsSilent() {
		$this->givenPage( 'RagMemberModelLaw', self::LAW );

		$this->editPage( 'RagMemberModelLaw', new JsonContent( '{}' ) );

		$this->assertSame( 0, $this->countNotifications() );
	}

	private function changeLanguage( Title $title, string $language ): void {
		// Special:PageLanguage and the API module both go through this method.
		$this->assertStatusGood( SpecialPageLanguage::changePageLanguage(
			RequestContext::getMain(), $title, $language, '', [], $this->getDb()
		) );
		DeferredUpdates::doUpdates();
		// Another request would start without these.
		$this->getServiceContainer()->getLinkCache()->clear();
		Title::clearCaches();
	}

	/**
	 * A language change saves no revision, so no edit hook sees it.
	 */
	public function testLanguageChange() {
		$this->overrideConfigValue( 'PageLanguageUseDB', true );
		$name = 'RagMemberLanguage';
		$steps = [
			// The new language, and the notifications it should queue
			[ 'fr', 1 ],
			[ 'de', 0 ],
			[ 'default', 1 ],
			[ 'fr', 1 ],
			[ $this->getServiceContainer()->getContentLanguage()->getCode(), 1 ],
		];
		$this->givenPage( $name, self::PLAIN );
		foreach ( $steps as $i => [ $language, $expected ] ) {
			$this->changeLanguage( Title::newFromText( $name ), $language );
			$this->assertSame( $expected, $this->countNotifications(), "Step $i, to $language" );
			$this->ragQueue()->delete();
		}
	}

	/**
	 * @dataProvider provideOutsideContent
	 */
	public function testLanguageChangeOutsideTheIndexIsSilent( string $name, $content ) {
		$this->overrideConfigValue( 'PageLanguageUseDB', true );
		$this->givenPage( $name, $content );

		$this->changeLanguage( Title::newFromText( $name ), 'fr' );

		$this->assertSame( 0, $this->countNotifications() );
	}

	public static function provideOutsideContent(): array {
		return [
			'excluded type' => [ 'RagMemberLanguage', self::LAW ],
			'switched-off page' => [ 'RagMemberLanguage', self::EXCLUDED ],
			'redirect' => [ 'RagMemberLanguage', self::REDIRECT ],
			'JSON' => [ 'RagMemberLanguage', new JsonContent( '{}' ) ],
			'other namespace' => [ 'Template:RagMemberLanguage', self::PLAIN ],
		];
	}

	/**
	 * A page in another language is not in the index, so an edit cannot take it out.
	 */
	public function testPageInAnotherLanguageStaysSilent() {
		$this->overrideConfigValue( 'PageLanguageUseDB', true );
		$title = $this->givenPage( 'RagMemberForeign', self::PLAIN );
		$this->changeLanguage( $title, 'fr' );
		$this->ragQueue()->delete();
		$this->assertSame( 404, $this->getRestStatus( Title::newFromText( 'RagMemberForeign' ) ) );

		$this->editPage( 'RagMemberForeign', 'More.' );
		$this->assertSame( 0, $this->countNotifications(), 'Edited' );

		$this->editPage( 'RagMemberForeign', new JsonContent( '{}' ) );
		$this->assertSame( 0, $this->countNotifications(), 'Turned into JSON' );
	}

	public static function provideOtherNamespaces(): array {
		return [ [ 'Template:RagOther' ], [ 'File:RagOther.png' ], [ 'Category:RagOther' ], [ 'Talk:RagOther' ] ];
	}

	/**
	 * @dataProvider provideOtherNamespaces
	 */
	public function testOtherNamespacesStaySilent( string $name ) {
		foreach ( [ self::PLAIN, self::LAW, self::RIGHT, self::REDIRECT, self::PLAIN, self::EXCLUDED ] as $text ) {
			$this->save( $name, $text );
		}

		$this->assertSame( 0, $this->countNotifications() );
	}

	public function testAllowlistOverridesTheArticleType() {
		$this->givenPage( 'RagAllowlisted', self::LAW );

		$this->save( 'RagAllowlisted', 'More. ' . self::LAW );
		$this->assertSame( 1, $this->countNotifications(), 'Edited' );

		$this->ragQueue()->delete();
		$this->save( 'RagAllowlisted', self::REDIRECT );
		$this->assertSame( 1, $this->countNotifications(), 'Turned into a redirect' );
	}

	public function testArticleTypeChangedInATemplateNotifiesAboutThePage() {
		$this->save( 'Template:RagType', self::LAW );
		$this->givenPage( 'RagTypeTranscluder', '{{RagType}}' );

		$this->save( 'Template:RagType', self::RIGHT );
		$this->runJobs( [ 'minJobs' => 1 ], [ 'type' => 'refreshLinks' ] );

		$this->assertSame( 1, $this->countNotifications() );
	}

	/**
	 * When an update of a saved edit fails, core queues a refreshLinks job that
	 * asks for a recursive update, as the edit did. Any other refreshLinks job
	 * finds the page as the edit left it.
	 */
	public function testRefreshingARedirectIsSilentUnlessItRetriesTheEdit() {
		$this->save( 'RagMemberRetry', self::PLAIN );
		$title = $this->givenPage( 'RagMemberRetry', self::REDIRECT );

		( new RefreshLinksJob( $title, [] ) )->run();
		$this->assertSame( 0, $this->countNotifications(), 'Refresh' );

		( new RefreshLinksJob( $title, [ 'useRecursiveLinksUpdate' => true ] ) )->run();
		$this->assertSame( 1, $this->countNotifications(), 'Retry' );
	}

	public static function provideOutsidePages(): array {
		return [
			'excluded type' => [ self::LAW, 1 ],
			'redirect' => [ self::REDIRECT, 0 ],
		];
	}

	/**
	 * @dataProvider provideOutsidePages
	 */
	public function testMoveAndImportOutsideTheIndexStaySilent( string $wikitext ) {
		$this->save( 'RagMemberEvents', self::PLAIN );
		$title = $this->givenPage( 'RagMemberEvents', $wikitext );

		$this->movePage( $title, 'RagMemberEvents2' );
		$this->assertSame( 0, $this->countNotifications(), 'Move' );

		$this->importRevision( Title::newFromText( 'RagMemberEvents2' ), $wikitext . ' More.' );
		$this->assertSame( 0, $this->countNotifications(), 'Import' );
	}

	/**
	 * A deletion notifies whatever the page held, and drops its stored article type.
	 *
	 * @dataProvider provideOutsidePages
	 */
	public function testDeleteAndUndelete( string $wikitext, int $onUndelete ) {
		$this->save( 'RagMemberDelete', self::PLAIN );
		$title = $this->givenPage( 'RagMemberDelete', $wikitext );

		$this->assertSame( [ 1, $onUndelete ], $this->deleteAndUndelete( $title ) );
	}

	public function testImportThatTurnsAnArticleIntoARedirectNotifies() {
		$title = $this->givenPage( 'RagMemberImport', self::PLAIN );

		$this->importRevision( $title, self::REDIRECT );

		$this->assertSame( 1, $this->countNotifications() );
	}

	public static function provideRestStatus(): array {
		return [
			// The control: refused only because anonymous users cannot read here.
			'article' => [ self::PLAIN, 403 ],
			'redirect' => [ self::REDIRECT, 404 ],
			'JSON' => [ new JsonContent( '{}' ), 404 ],
			'excluded type' => [ self::LAW, 404 ],
			'switched-off page' => [ self::EXCLUDED, 404 ],
		];
	}

	/**
	 * What the service gets when it follows up on a notification about a page
	 * that has just left the index.
	 *
	 * @dataProvider provideRestStatus
	 */
	public function testRestRouteAnswersNotFoundForAPageThatLeft( $content, int $expected ) {
		$this->save( 'RagMemberRest', 'An article.' );
		$title = $this->givenPage( 'RagMemberRest', $content );
		$this->setGroupPermissions( '*', 'read', false );

		$this->assertSame( $expected, $this->getRestStatus( $title ) );
	}

	private function getRestStatus( Title $title ): int {
		$services = $this->getServiceContainer();
		$id = $title->getArticleID();
		try {
			$this->executeHandler(
				new RestApiGetContent(
					$services->getPermissionManager(),
					$services->getRevisionRenderer(),
					$services->getTitleFactory(),
					$services->getWikiPageFactory(),
					$services->getPageProps(),
					$services->getMainConfig(),
					$services->getContentLanguage()
				),
				new RequestData( [ 'pathParams' => [ 'identifier' => (string)$id ] ] ),
				[],
				[],
				[ 'identifier' => $id ],
				[],
				$services->getUserFactory()->newAnonymous()
			);
		} catch ( HttpException $e ) {
			return $e->getCode();
		}

		return 200;
	}

	/**
	 * Save revisions a minute apart, so that their order shows in their timestamps.
	 *
	 * @param string $name
	 * @param array $contents
	 * @return string[] Their timestamps
	 */
	private function saveHistory( string $name, array $contents ): array {
		$timestamps = [];
		foreach ( $contents as $content ) {
			$timestamps[] = $this->tick();
			// Text alone would be read as the page's current content model.
			$this->save( $name, is_string( $content ) ? new WikitextContent( $content ) : $content );
		}

		return $timestamps;
	}

	private function tick(): string {
		$this->now = ( $this->now ?? time() ) + 60;
		ConvertibleTimestamp::setFakeTime( $this->now );

		return wfTimestamp( TS_MW, $this->now );
	}

	public static function provideRestoredHistories(): array {
		$json = new JsonContent( '{}' );

		return [
			// The revision kept, those restored over it, and the notifications
			'redirect over an article' => [ [ self::PLAIN, self::REDIRECT ], 1 ],
			'JSON over an article' => [ [ self::PLAIN, $json ], 1 ],
			'two redirects over an article' => [ [ self::PLAIN, self::REDIRECT, '#REDIRECT [[Third]]' ], 1 ],
			'article over a redirect' => [ [ self::REDIRECT, self::PLAIN ], 1 ],
			'redirect over a redirect' => [ [ self::REDIRECT, '#REDIRECT [[Third]]' ], 0 ],
			'article and redirect over a redirect' => [ [ self::REDIRECT, self::PLAIN, '#REDIRECT [[Third]]' ], 0 ],
			'redirect over an excluded type' => [ [ self::LAW, self::REDIRECT ], 0 ],
		];
	}

	/**
	 * Restoring newer revisions onto an existing page changes it like an edit, from
	 * the revision that was current, which need not be the parent of the new one.
	 *
	 * @dataProvider provideRestoredHistories
	 */
	public function testRestoreOverAnExistingPage( array $contents, int $expected ) {
		$name = 'RagMemberRestore';
		$timestamps = $this->saveHistory( $name, $contents );
		$title = Title::newFromText( $name );
		$this->tick();
		$this->deletePage( $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $title ) );
		DeferredUpdates::doUpdates();
		$this->tick();
		$this->undelete( $title, [ $timestamps[0] ] );
		$this->ragQueue()->delete();

		$this->tick();
		$this->undelete( Title::newFromText( $name ) );

		$this->assertSame( $expected, $this->countNotifications() );
	}

	public static function provideOvertakenEdits(): array {
		$json = new JsonContent( '{}' );

		return [
			// What the page was, the edits still waiting, the edit that overtakes them
			'redirect, then excluded type' => [ self::PLAIN, [ self::REDIRECT ], self::LAW, 1 ],
			'redirect, then switched off' => [ self::PLAIN, [ self::REDIRECT ], self::EXCLUDED, 1 ],
			'JSON, then excluded type' => [ self::PLAIN, [ $json ], self::LAW, 1 ],
			'JSON, then switched off' => [ self::PLAIN, [ $json ], self::EXCLUDED, 1 ],
			'two edits overtaken' => [ self::PLAIN, [ self::REDIRECT, $json ], self::LAW, 1 ],
			'redirect all along' => [ self::REDIRECT, [ '#REDIRECT [[Third]]' ], self::LAW, 0 ],
			'excluded type all along' => [ self::LAW, [ self::REDIRECT ], self::LAW, 0 ],
		];
	}

	/**
	 * Two quick edits can have their updates run in the wrong order. The one that
	 * runs first stores its properties, so it has to notify for both.
	 *
	 * @dataProvider provideOvertakenEdits
	 */
	public function testEditWhoseUpdatesOvertakeEarlierOnes(
		string $before, array $overtaken, string $after, int $expected
	) {
		$holdUpdates = false;
		// Runs after this extension's own handler, so it holds back its job as well.
		$this->setTemporaryHook(
			'RevisionDataUpdates',
			static function ( $title, $renderedRevision, &$updates ) use ( &$holdUpdates ) {
				if ( $holdUpdates ) {
					$updates = [];
				}
			},
			false
		);
		$this->saveHistory( 'RagMemberRace', [ $before ] );
		$holdUpdates = true;
		$this->saveHistory( 'RagMemberRace', $overtaken );
		$holdUpdates = false;
		$this->ragQueue()->delete();

		$this->saveHistory( 'RagMemberRace', [ $after ] );

		$this->assertSame( $expected, $this->countNotifications() );
	}

	/**
	 * Protecting a page adds a revision without running any updates for it.
	 */
	public function testEditToAProtectedRedirectIsSilent() {
		$this->saveHistory( 'RagMemberProtected', [ self::PLAIN, self::REDIRECT ] );
		$this->ragQueue()->delete();
		$this->tick();
		$cascade = false;
		$this->assertStatusGood(
			$this->getServiceContainer()->getWikiPageFactory()
				->newFromTitle( Title::newFromText( 'RagMemberProtected' ) )
				->doUpdateRestrictions(
					[ 'edit' => 'sysop' ], [], $cascade, 'test', $this->getTestSysop()->getUser()
				)
		);

		$this->saveHistory( 'RagMemberProtected', [ '#REDIRECT [[Third]]' ] );

		$this->assertSame( 0, $this->countNotifications() );
	}

	/**
	 * @param string $source
	 * @param string $destination Its first revision has to be later than what is merged
	 * @param string $timestamp Of the last revision to merge; empty for all of them
	 */
	private function mergeHistory( string $source, string $destination, string $timestamp = '' ): void {
		$this->assertStatusGood(
			$this->getServiceContainer()->getMergeHistoryFactory()
				->newMergeHistory(
					Title::newFromText( $source ),
					Title::newFromText( $destination ),
					$timestamp
				)
				->merge( $this->getTestSysop()->getAuthority(), 'test' )
		);
	}

	/**
	 * Core leaves a redirect, or no page at all if the content model has no
	 * redirects. It runs data updates only for the second.
	 *
	 * @dataProvider provideMerges
	 */
	public function testMergeOfAWholeHistory( string $name, array $contents, int $expected ) {
		$this->saveHistory( $name, $contents );
		$this->saveHistory( 'RagMergeDestination', [ self::PLAIN ] );
		$this->ragQueue()->delete();
		$this->tick();

		$this->mergeHistory( $name, 'RagMergeDestination' );

		$this->assertSame( $expected, $this->countNotifications() );
	}

	public static function provideMerges(): array {
		return [
			'article' => [ 'RagMerged', [ self::PLAIN ], 1 ],
			'article with a history' => [ 'RagMerged', [ self::REDIRECT, self::LAW, self::PLAIN ], 1 ],
			'allowlisted' => [ 'RagAllowlisted', [ self::PLAIN ], 1 ],
			'excluded type' => [ 'RagMerged', [ self::PLAIN, self::LAW ], 0 ],
			'switched-off page' => [ 'RagMerged', [ self::PLAIN, self::EXCLUDED ], 0 ],
			'redirect' => [ 'RagMerged', [ self::PLAIN, self::REDIRECT ], 0 ],
			'other namespace' => [ 'Project:RagMerged', [ self::PLAIN ], 0 ],
			// Notified by the deletion hook, which cannot tell what the page was
			'JSON, which core deletes' => [ 'RagMerged', [ new JsonContent( '{}' ) ], 1 ],
		];
	}

	public function testMergeOfAPageInAnotherLanguageIsSilent() {
		$this->overrideConfigValue( 'PageLanguageUseDB', true );
		$this->saveHistory( 'RagMergedLanguage', [ self::PLAIN ] );
		$this->saveHistory( 'RagMergeDestination', [ self::PLAIN ] );
		$this->changeLanguage( Title::newFromText( 'RagMergedLanguage' ), 'fr' );
		$this->ragQueue()->delete();
		$this->tick();

		$this->mergeHistory( 'RagMergedLanguage', 'RagMergeDestination' );

		$this->assertSame( 0, $this->countNotifications() );
	}

	/**
	 * @dataProvider provideKeptRevisions
	 */
	public function testMergeOfOlderRevisionsIsSilent( array $kept ) {
		[ $first ] = $this->saveHistory( 'RagMergedPartly', [ self::PLAIN ] );
		$this->saveHistory( 'RagMergeDestination', [ self::PLAIN ] );
		$this->saveHistory( 'RagMergedPartly', $kept );
		$this->ragQueue()->delete();
		$this->tick();

		$this->mergeHistory( 'RagMergedPartly', 'RagMergeDestination', $first );

		$this->assertSame( 0, $this->countNotifications() );
	}

	public static function provideKeptRevisions(): array {
		return [
			'article' => [ [ 'More. ' . self::PLAIN ] ],
			'redirect' => [ [ self::REDIRECT ] ],
			'article and redirect' => [ [ 'More. ' . self::PLAIN, self::REDIRECT ] ],
		];
	}

	/**
	 * The updates of an edit can still be on their way when a merge takes place.
	 */
	public function testMergeOfOlderRevisionsUnderANewRedirectIsSilent() {
		[ $first ] = $this->saveHistory( 'RagMergedUnder', [ self::PLAIN ] );
		$this->saveHistory( 'RagMergeDestination', [ self::PLAIN ] );
		$this->saveHistory( 'RagMergedUnder', [ 'More. ' . self::PLAIN, self::REDIRECT ] );
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'page' )
			->set( [ 'page_links_updated' => $this->getDb()->timestamp( $first ) ] )
			->where( [ 'page_title' => 'RagMergedUnder' ] )
			->caller( __METHOD__ )->execute();
		$this->ragQueue()->delete();
		$this->tick();

		$this->mergeHistory( 'RagMergedUnder', 'RagMergeDestination', $first );

		$this->assertSame( 0, $this->countNotifications() );
	}

	/**
	 * Make the text of a revision impossible to load.
	 */
	private function loseText( int $revisionId ): void {
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'content' )
			->set( [ 'content_address' => 'tt:999999999' ] )
			->where( [ 'content_id' => $this->getDb()->newSelectQueryBuilder()
				->select( 'slot_content_id' )
				->from( 'slots' )
				->where( [ 'slot_revision_id' => $revisionId ] )
				->caller( __METHOD__ )->fetchField() ] )
			->caller( __METHOD__ )->execute();
	}

	/**
	 * The text of a revision can be missing from storage. The merge has to go through.
	 *
	 * @dataProvider provideUnloadableHistories
	 */
	public function testMergeOfAnUnloadableRevisionCompletes( array $kept ) {
		[ $first ] = $this->saveHistory( 'RagMergedUnloadable', [ self::PLAIN ] );
		$firstId = Title::newFromText( 'RagMergedUnloadable' )->getLatestRevID( IDBAccessObject::READ_LATEST );
		$this->saveHistory( 'RagMergeDestination', [ self::PLAIN ] );
		$this->saveHistory( 'RagMergedUnloadable', $kept );
		$this->loseText(
			Title::newFromText( 'RagMergedUnloadable' )->getLatestRevID( IDBAccessObject::READ_LATEST )
		);
		$this->ragQueue()->delete();
		$this->tick();
		$logger = new TestLogger( true, null, true );
		$this->setLogger( 'ChatbotRagContent', $logger );

		$this->mergeHistory( 'RagMergedUnloadable', 'RagMergeDestination', $kept ? $first : '' );

		$this->assertSame( 0, $this->countNotifications() );
		$this->assertSame(
			Title::newFromText( 'RagMergeDestination' )->getArticleID(),
			(int)$this->getDb()->newSelectQueryBuilder()
				->select( 'rev_page' )
				->from( 'revision' )
				->where( [ 'rev_id' => $firstId ] )
				->caller( __METHOD__ )->fetchField()
		);
		$this->assertCount( 1, $logger->getBuffer() );
		[ $level, , $context ] = $logger->getBuffer()[0];
		$this->assertSame( LogLevel::WARNING, $level );
		$this->assertSame( 'RagMergedUnloadable', $context['page'] );
	}

	public static function provideUnloadableHistories(): array {
		return [
			'whole history, last revision unloadable' => [ [] ],
			'older revisions, kept revision unloadable' => [ [ 'More. ' . self::PLAIN ] ],
		];
	}

	/**
	 * What the page was cannot be told then. The service is notified all the same if
	 * nothing else kept the page out of the index, and the page's other updates run.
	 *
	 * @dataProvider provideUnloadableOlderRevisions
	 */
	public function testUnloadableOlderRevisionKeepsTheOtherUpdates(
		string $event, string $before, string $after, int $expected, int $warnings
	) {
		$name = 'RagMemberUnloadable';
		$after .= ' [[Category:RagFollowUp]]';
		$holdUpdates = false;
		$this->setTemporaryHook(
			'RevisionDataUpdates',
			static function ( $title, $renderedRevision, &$updates ) use ( &$holdUpdates ) {
				if ( $holdUpdates ) {
					$updates = [];
				}
			},
			false
		);
		$timestamps = $this->saveHistory( $name, [ $before ] );
		$olderId = Title::newFromText( $name )->getLatestRevID( IDBAccessObject::READ_LATEST );
		if ( $event !== 'import' ) {
			// Core reads the current revision itself in an edit or an undeletion. An older
			// one is reached past a redirect whose updates have not run yet.
			$holdUpdates = true;
			array_push( $timestamps, ...$this->saveHistory( $name, [ self::REDIRECT ] ) );
		}
		if ( $event === 'undelete' ) {
			$this->saveHistory( $name, [ $after ] );
			$this->tick();
			$this->deletePage( $this->getServiceContainer()->getWikiPageFactory()
				->newFromTitle( Title::newFromText( $name ) ) );
			DeferredUpdates::doUpdates();
			$this->tick();
			$this->undelete( Title::newFromText( $name ), $timestamps );
		}
		$holdUpdates = false;
		$this->loseText( $olderId );
		$this->ragQueue()->delete();
		$logger = new TestLogger( true, null, true );
		$this->setLogger( 'ChatbotRagContent', $logger );
		$this->tick();

		$title = Title::newFromText( $name );
		if ( $event === 'undelete' ) {
			$this->undelete( $title );
		} elseif ( $event === 'import' ) {
			$this->importRevision( $title, $after );
		} else {
			$this->save( $name, $after );
		}

		$this->assertSame( $expected, $this->countNotifications() );
		$this->assertSame(
			[ Title::makeTitle( NS_CATEGORY, 'RagFollowUp' )->getPrefixedDBkey() ],
			array_keys( $title->getParentCategories() )
		);
		$this->assertCount( $warnings, $logger->getBuffer() );
		foreach ( $logger->getBuffer() as [ $level, , $context ] ) {
			$this->assertSame( LogLevel::WARNING, $level );
			$this->assertSame( $name, $context['page'] );
		}
	}

	public static function provideUnloadableOlderRevisions(): array {
		return [
			// The event, the lost text, the new text, the notifications and the warnings
			'import of a redirect' => [ 'import', self::PLAIN, self::REDIRECT, 1, 1 ],
			'undeletion straight after a redirect' => [ 'undelete', self::PLAIN, self::REDIRECT, 1, 1 ],
			'edit straight after a redirect' => [ 'edit', self::PLAIN, self::LAW, 1, 1 ],
			// The lost text does not matter, so it is not read
			'import of an article' => [ 'import', self::PLAIN, 'More. ' . self::PLAIN, 1, 0 ],
			'import over an excluded type' => [ 'import', self::LAW, self::REDIRECT, 0, 0 ],
		];
	}

	/**
	 * @dataProvider provideMergeRequests
	 */
	public function testMergeRequest( bool $isApi ) {
		$this->saveHistory( 'RagMergedRequest', [ self::PLAIN ] );
		$this->saveHistory( 'RagMergeDestination', [ self::PLAIN ] );
		$this->ragQueue()->delete();
		$this->tick();
		$source = Title::newFromText( 'RagMergedRequest' );
		$destination = Title::newFromText( 'RagMergeDestination' );
		$context = new RequestContext();
		$user = $this->getTestSysop()->getUser();
		$session = SessionManager::singleton()->getEmptySession();
		$session->setUser( $user );
		$context->setUser( $user );
		$context->setTitle( $source );
		$request = new FauxRequest( $isApi ? [
			'action' => 'mergehistory',
			'from' => $source->getPrefixedText(),
			'to' => $destination->getPrefixedText(),
		] : [
			'action' => 'submit',
			'targetID' => $source->getArticleID(),
			'destID' => $destination->getArticleID(),
		], true, $session );
		$context->setRequest( $request );
		$request->setVal( $isApi ? 'token' : 'wpEditToken', $session->getToken()->toString() );

		if ( $isApi ) {
			( new ApiMain( $context, true ) )->execute();
		} else {
			$page = $this->getServiceContainer()->getSpecialPageFactory()->getPage( 'MergeHistory' );
			$page->setContext( $context );
			$page->execute( null );
		}

		$this->assertSame( 1, $this->countNotifications() );
		$job = $this->ragQueue()->pop();
		$this->assertSame( 'RagMergedRequest', $job->getTitle()->getPrefixedText() );
		$this->assertSame( 404, $this->getRestStatus( $source ) );
	}

	public static function provideMergeRequests(): array {
		return [
			'Special:MergeHistory' => [ false ],
			'API' => [ true ],
		];
	}
}
