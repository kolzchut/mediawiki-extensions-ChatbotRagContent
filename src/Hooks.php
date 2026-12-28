<?php
/**
 * @license GPL-2.0-or-later
 *
 * @file
 */

namespace MediaWiki\Extension\ChatbotRagContent;

use JobQueueGroup;
use Language;
use MediaWiki\Config\Config;
use MediaWiki\Deferred\DeferrableUpdate;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Deferred\LinksUpdate\LinksUpdate;
use MediaWiki\Deferred\MWCallableUpdate;
use MediaWiki\Hook\ArticleMergeCompleteHook;
use MediaWiki\Hook\GetDoubleUnderscoreIDsHook;
use MediaWiki\Hook\ManualLogEntryBeforePublishHook;
use MediaWiki\Hook\PageMoveCompleteHook;
use MediaWiki\Hook\ParserAfterParseHook;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\Page\Hook\PageDeletionDataUpdatesHook;
use MediaWiki\Page\Hook\RevisionUndeletedHook;
use MediaWiki\Page\PageProps;
use MediaWiki\Revision\RenderedRevision;
use MediaWiki\Revision\RevisionAccessException;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Storage\Hook\RevisionDataUpdatesHook;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDBAccessObject;

class Hooks implements
	RevisionDataUpdatesHook,
	PageDeletionDataUpdatesHook,
	PageMoveCompleteHook,
	RevisionUndeletedHook,
	ManualLogEntryBeforePublishHook,
	ArticleMergeCompleteHook,
	GetDoubleUnderscoreIDsHook,
	ParserAfterParseHook
{
	/**
	 * @var int[] For each revision this process has undeleted, by revision ID: the
	 *   page's current revision before that, or 0 if the page did not exist
	 */
	private array $currentBeforeUndeletion = [];

	public function __construct(
		private readonly Config $config,
		private readonly JobQueueGroup $jobQueueGroup,
		private readonly TitleFactory $titleFactory,
		private readonly PageProps $pageProps,
		private readonly Language $contentLanguage,
		private readonly RevisionLookup $revisionLookup,
		private readonly IConnectionProvider $connectionProvider
	) {
	}

	/** @inheritDoc */
	public function onRevisionDataUpdates( $title, $renderedRevision, &$updates ) {
		if ( !$this->config->get( 'ChatbotRagContentPingURL' ) ||
			!ChatbotRagContent::isInScope( $title, $this->config )
		) {
			return;
		}

		// The service has to hear about a page that enters the index, changes in it
		// or leaves it, so stay silent only if the page is out both before and after.
		if ( !$this->isRelevantAfter( $title, $renderedRevision ) &&
			!$this->isRelevantBefore( $title, $renderedRevision->getRevision(), $updates )
		) {
			return;
		}

		// Queue it behind LinksUpdate. The service responds by fetching the page
		// from our REST route, which goes by the stored switch; asked too early, it
		// would refuse a page that was just let back in, or serve one that was just
		// excluded.
		$updates[] = new MWCallableUpdate(
			function () use ( $title ) {
				$this->jobQueueGroup->push( new RagUpdateJob( $title ) );
			},
			__METHOD__
		);
	}

	/**
	 * Whether the page belongs in the index as this revision has it. The switch and
	 * the article type come from the parser output: LinksUpdate, which stores them,
	 * has not run yet. Core has already parsed the revision for LinksUpdate, so this
	 * does not parse it again.
	 *
	 * @param Title $title
	 * @param RenderedRevision $renderedRevision
	 * @return bool
	 */
	private function isRelevantAfter( Title $title, RenderedRevision $renderedRevision ): bool {
		return ChatbotRagContent::isArticleRevision( $renderedRevision->getRevision() ) &&
			ChatbotRagContent::isInWikiLanguage( $title, $this->contentLanguage ) &&
			ChatbotRagContent::isAllowedByOutput(
				$title,
				$renderedRevision->getRevisionParserOutput( [ 'generate-html' => false ] ),
				$this->config
			);
	}

	/**
	 * Whether the page belonged in the index before this revision. The stored
	 * properties are still the old ones, but the page row is not, so whether it was
	 * a wikitext article comes from the revision before. That is loaded last: most
	 * edits to a page outside the index are settled by its properties.
	 *
	 * If the revision before was not an article, its own updates may still be on
	 * their way, when two edits follow each other closely. By the time they run,
	 * this edit's properties are stored and hide what the page was. So go back until
	 * an article, or a revision whose updates have run. page_links_updated tells
	 * them apart to the second.
	 *
	 * If one of those revisions cannot be loaded, the page is taken to have belonged.
	 *
	 * @param Title $title
	 * @param RevisionRecord $revision
	 * @param DeferrableUpdate[] $updates
	 * @return bool
	 */
	private function isRelevantBefore( Title $title, RevisionRecord $revision, array $updates ): bool {
		if ( !$this->isAllowedAsArticle( $title ) ) {
			return false;
		}

		$revId = $revision->getId();
		$beforeUndeletion = $this->currentBeforeUndeletion[$revId] ?? null;
		unset( $this->currentBeforeUndeletion[$revId] );
		if ( $beforeUndeletion === 0 ) {
			// The deletion was notified, and dropped the stored properties. Judge the
			// restored page by what it holds, whatever its history.
			return ChatbotRagContent::isArticleRevision( $revision );
		}

		try {
			$previous = $revision;
			if ( $beforeUndeletion !== null || $this->isNewRevision( $updates ) ) {
				$previousId = $beforeUndeletion ?? $revision->getParentId();
				$previous = $previousId ? $this->revisionLookup->getRevisionById( $previousId ) : null;
			}

			return $this->isFromArticle( $previous, $revision->getPageId() );
		} catch ( RevisionAccessException $e ) {
			// Letting it out would drop all of the page's data updates, its links and
			// categories included. Nothing else kept the page out of the index, so have
			// the service told: if the page was not there, all it gets is a 404, but a
			// change it is not told about leaves it with the old text.
			LoggerFactory::getInstance( 'ChatbotRagContent' )->warning(
				'Notifying the RAG service about {page} without knowing whether it was in the index: ' .
					'an older revision could not be loaded',
				[ 'page' => $title->getPrefixedText(), 'exception' => $e ]
			);
			return true;
		}
	}

	/**
	 * Whether the page's language and stored properties would have it in the index,
	 * if it is, or was until now, a wikitext article.
	 *
	 * @param Title $title
	 * @return bool
	 */
	private function isAllowedAsArticle( Title $title ): bool {
		// Title::getPageLanguage() goes by the new content model, and is English for
		// JSON or CSS. Wikitext is in the wiki's language unless the page row says not.
		$language = $title->toPageRecord()->getLanguage();

		return ( $language === null || $language === $this->contentLanguage->getCode() ) &&
			ChatbotRagContent::isAllowedByStoredProperties( $title, $this->pageProps, $this->config );
	}

	/**
	 * Whether a revision is an article, or follows one with no updates run since.
	 *
	 * @param RevisionRecord|null $revision
	 * @param int $pageId
	 * @return bool
	 */
	private function isFromArticle( ?RevisionRecord $revision, int $pageId ): bool {
		$linksUpdated = null;
		while ( $revision !== null && !ChatbotRagContent::isArticleRevision( $revision ) ) {
			$linksUpdated ??= $this->getLinksUpdated( $pageId );
			if ( $revision->getTimestamp() <= $linksUpdated ) {
				return false;
			}
			$revision = $this->revisionLookup->getPreviousRevision( $revision );
		}

		return $revision !== null;
	}

	/**
	 * @param int $pageId
	 * @return string Timestamp of the last revision whose updates have run, or ''
	 */
	private function getLinksUpdated( int $pageId ): string {
		return (string)wfTimestampOrNull( TS_MW, $this->getPageField( $pageId, 'page_links_updated' ) );
	}

	/**
	 * Whether the updates are for a revision that has just been saved. They also run
	 * for a null edit, a purge and a changed template, where the page's own text
	 * stays as it was; core does not make LinksUpdate recursive for those, except for
	 * an API purge that asks for it. It does for a move, which saves a revision with
	 * its parent's text, so there either answer leads to the same result.
	 *
	 * @param DeferrableUpdate[] $updates
	 * @return bool
	 */
	private function isNewRevision( array $updates ): bool {
		foreach ( $updates as $update ) {
			if ( $update instanceof LinksUpdate ) {
				return $update->isRecursive();
			}
		}

		return true;
	}

	/**
	 * @param int $pageId
	 * @param string $field
	 * @return string|null|false False if there is no such page
	 */
	private function getPageField( int $pageId, string $field ) {
		return $this->connectionProvider->getPrimaryDatabase()->newSelectQueryBuilder()
			->select( $field )
			->from( 'page' )
			->where( [ 'page_id' => $pageId ] )
			->caller( __METHOD__ )
			->fetchField();
	}

	/** @inheritDoc */
	public function onRevisionUndeleted( $revisionRecord, $oldPageID ) {
		$title = $this->titleFactory->newFromLinkTarget( $revisionRecord->getPageAsLinkTarget() );
		if ( $this->config->get( 'ChatbotRagContentPingURL' ) &&
			ChatbotRagContent::isInScope( $title, $this->config )
		) {
			// Core points the page at its new current revision only after this hook.
			$this->currentBeforeUndeletion[$revisionRecord->getId()] =
				(int)$this->getPageField( $revisionRecord->getPageId(), 'page_latest' );
		}
	}

	/**
	 * Merging all of a page's history into another page, on Special:MergeHistory or in
	 * the API, leaves a redirect in its place without running its data updates. If the
	 * content model has no redirects, core deletes the page, which is notified as any
	 * deletion. The other page only gains older revisions, so its content stays.
	 *
	 * @inheritDoc
	 */
	public function onArticleMergeComplete( $targetTitle, $destTitle ) {
		if ( !$this->config->get( 'ChatbotRagContentPingURL' ) ||
			!ChatbotRagContent::isInScope( $targetTitle, $this->config )
		) {
			return;
		}

		try {
			if ( !$this->isTakenOutByMerge( $targetTitle ) ) {
				return;
			}
		} catch ( RevisionAccessException $e ) {
			// This runs inside the merge's transaction, so letting it out would undo
			// the merge. What the page was cannot be told, so say nothing to the service.
			LoggerFactory::getInstance( 'ChatbotRagContent' )->warning(
				'No RAG notification for the history merge of {page}: a revision could not be loaded',
				[ 'page' => $targetTitle->getPrefixedText(), 'exception' => $e ]
			);
			return;
		}

		// After the merge is committed, and not at all if it is rolled back.
		DeferredUpdates::addCallableUpdate(
			function () use ( $targetTitle ) {
				$this->jobQueueGroup->push( new RagUpdateJob( $targetTitle ) );
			},
			DeferredUpdates::POSTSEND,
			$this->connectionProvider->getPrimaryDatabase()
		);
	}

	/**
	 * Whether a history merge has just replaced an article in the index by a redirect.
	 *
	 * @param Title $title The page whose history was merged away
	 * @return bool
	 * @throws RevisionAccessException If the text of a revision cannot be loaded
	 */
	private function isTakenOutByMerge( Title $title ): bool {
		$pageId = $title->getArticleID();
		$latestId = (int)$this->getPageField( $pageId, 'page_latest' );
		$revision = $latestId ?
			$this->revisionLookup->getRevisionById( $latestId, IDBAccessObject::READ_LATEST ) :
			null;
		// The hook also runs when only older revisions were merged. The page is then
		// what it was: an article, or a redirect that is not alone in its history or
		// whose own updates have run.
		if ( $revision === null ||
			ChatbotRagContent::isArticleRevision( $revision ) ||
			$this->revisionLookup->getPreviousRevision( $revision, IDBAccessObject::READ_LATEST ) !== null ||
			$revision->getTimestamp() <= $this->getLinksUpdated( $pageId )
		) {
			return false;
		}

		// The parent of the new redirect is the page's last revision before the merge.
		// It is in the other page's history now.
		$parentId = $revision->getParentId();
		$previous = $parentId ? $this->revisionLookup->getRevisionById( $parentId ) : null;

		return $this->isAllowedAsArticle( $title ) && $this->isFromArticle( $previous, $pageId );
	}

	/**
	 * Changing a page's language saves no revision and runs no data updates, on
	 * Special:PageLanguage or in the API. Its log entry is the only sign of it.
	 *
	 * @inheritDoc
	 */
	public function onManualLogEntryBeforePublish( $logEntry ): void {
		if ( $logEntry->getFullType() !== 'pagelang/pagelang' ||
			!$this->config->get( 'ChatbotRagContentPingURL' )
		) {
			return;
		}

		// The wiki's own language is logged as "he[def]" when it is the default.
		$parameters = $logEntry->getParameters();
		$languages = str_replace(
			'[def]',
			'',
			[ $parameters['4::oldlanguage'], $parameters['5::newlanguage'] ]
		);
		$title = $this->titleFactory->newFromLinkTarget( $logEntry->getTarget() );
		if ( !in_array( $this->contentLanguage->getCode(), $languages, true ) ||
			!ChatbotRagContent::isRelevantInAnyLanguage( $title, $this->pageProps, $this->config )
		) {
			return;
		}

		// On its own, so that a failure to queue it cannot stop the log entry.
		DeferredUpdates::addCallableUpdate( function () use ( $title ) {
			$this->jobQueueGroup->push( new RagUpdateJob( $title ) );
		} );
	}

	/** @inheritDoc */
	public function onPageDeletionDataUpdates( $title, $revision, &$updates ) {
		$url = $this->config->get( 'ChatbotRagContentPingURL' );

		if ( !$url ) {
			return;
		}

		// For deletions, we can only reliably check namespace and allowlist.
		// We can't check exists(), redirects, language, magic words, or article type
		// since the page is being deleted. The RAG backend will handle spurious
		// notifications gracefully: when it fetches the page and gets a 404, it will
		// either remove it from the index (if indexed) or ignore it (if not).
		$allowlist = $this->config->get( 'ChatbotRagContentTitleAllowlist' );
		$inAllowlist = in_array( $title->getFullText(), $allowlist, true );
		$inAllowedNamespace = ChatbotRagContent::isAllowedNamespace(
			$title->getNamespace(),
			$this->config
		);

		if ( !$inAllowlist && !$inAllowedNamespace ) {
			return;
		}

		// Pass the revision data since we can't fetch it after deletion
		$params = [];
		if ( $revision ) {
			$params['page_id'] = $revision->getPageId();
			$params['revision_id'] = $revision->getId();
			$params['revision_date'] = $revision->getTimestamp();
		}

		// Create job directly without going through pushNewJob to avoid exists() check.
		$this->jobQueueGroup->push( new RagUpdateJob( $title, $params ) );
	}

	/** @inheritDoc */
	public function onPageMoveComplete( $old, $new, $user, $pageid, $redirid, $reason, $revision ) {
		$oldNamespaceAllowed = ChatbotRagContent::isAllowedNamespace( $old->getNamespace(), $this->config );
		$newNamespaceAllowed = ChatbotRagContent::isAllowedNamespace( $new->getNamespace(), $this->config );

		if ( $oldNamespaceAllowed || $newNamespaceAllowed ) {
			// Page moved in or out of an allowed namespace
			$this->pushNewJob( $this->titleFactory->newFromLinkTarget( $new ), true );
		}
	}

	/**
	 * Register the EXCLUDE_FROM_RAG magic word as a behavior switch
	 *
	 * @param string[] &$doubleUnderscoreIDs
	 */
	public function onGetDoubleUnderscoreIDs( &$doubleUnderscoreIDs ) {
		$doubleUnderscoreIDs[] = ChatbotRagContent::EXCLUDE_PROPERTY;
	}

	/** @inheritDoc */
	public function onParserAfterParse( $parser, &$text, $stripState ) {
		// ParserOutput::getPageProperty() returns null when the property is not set.
		// The behaviour switch stores an empty string, so test against null rather
		// than for truthiness.
		if ( $parser->getOutput()->getPageProperty( ChatbotRagContent::EXCLUDE_PROPERTY ) !== null ) {
			$parser->addTrackingCategory( 'chatbotragcontent-tracking-category-exclude-from-rag' );
		}
	}

	private function pushNewJob(
		Title $title,
		bool $ignoreNamespaceCheck = false,
		array $params = []
	): bool {
		$url = $this->config->get( 'ChatbotRagContentPingURL' );

		if ( !$url || !ChatbotRagContent::isRelevantTitle(
			$title,
			$this->pageProps,
			$this->config,
			$this->contentLanguage,
			$ignoreNamespaceCheck
		) ) {
			return false;
		}

		$this->jobQueueGroup->push( new RagUpdateJob( $title, $params ) );

		return true;
	}
}
