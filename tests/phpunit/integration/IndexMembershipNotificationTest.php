<?php

namespace MediaWiki\Extension\ChatbotRagContent\Tests\Integration;

use AutoLoader;
use ExtensionRegistry;
use JsonContent;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\ArticleType\ArticleType;
use MediaWiki\Extension\ChatbotRagContent\RestApiGetContent;
use MediaWiki\Extension\ChatbotRagContent\Tests\NotificationTestTrait;
use MediaWiki\Rest\HttpException;
use MediaWiki\Rest\RequestData;
use MediaWiki\Specials\SpecialPageLanguage;
use MediaWiki\Tests\Rest\Handler\HandlerTestTrait;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;
use RefreshLinksJob;
use Wikimedia\TestingAccessWrapper;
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

	/**
	 * A page in another language is not in the index, so it cannot leave it.
	 */
	public function testPageInAnotherLanguageStaysSilent() {
		$this->overrideConfigValue( 'PageLanguageUseDB', true );
		$title = $this->givenPage( 'RagMemberForeign', self::PLAIN );
		$this->assertStatusGood( SpecialPageLanguage::changePageLanguage(
			RequestContext::getMain(), $title, 'fr', '', [], $this->getDb()
		) );
		$this->getServiceContainer()->getLinkCache()->clear();
		Title::clearCaches();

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
			$this->fail( 'The route should have refused' );
		} catch ( HttpException $e ) {
			$this->assertSame( $expected, $e->getCode() );
		}
	}
}
