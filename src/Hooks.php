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
use MediaWiki\Deferred\LinksUpdate\LinksUpdate;
use MediaWiki\Deferred\MWCallableUpdate;
use MediaWiki\Hook\GetDoubleUnderscoreIDsHook;
use MediaWiki\Hook\PageMoveCompleteHook;
use MediaWiki\Hook\ParserAfterParseHook;
use MediaWiki\Page\Hook\PageDeletionDataUpdatesHook;
use MediaWiki\Page\Hook\RevisionUndeletedHook;
use MediaWiki\Page\PageProps;
use MediaWiki\Revision\RenderedRevision;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Storage\Hook\RevisionDataUpdatesHook;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;

class Hooks implements
	RevisionDataUpdatesHook,
	PageDeletionDataUpdatesHook,
	PageMoveCompleteHook,
	RevisionUndeletedHook,
	GetDoubleUnderscoreIDsHook,
	ParserAfterParseHook
{
	/** @var true[] Revisions this process has undeleted, by revision ID */
	private array $undeletedRevisions = [];

	public function __construct(
		private readonly Config $config,
		private readonly JobQueueGroup $jobQueueGroup,
		private readonly TitleFactory $titleFactory,
		private readonly PageProps $pageProps,
		private readonly Language $contentLanguage,
		private readonly RevisionLookup $revisionLookup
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
	 * a wikitext article comes from the parent revision. That is loaded last: most
	 * edits to a page outside the index are settled by its properties.
	 *
	 * @param Title $title
	 * @param RevisionRecord $revision
	 * @param DeferrableUpdate[] $updates
	 * @return bool
	 */
	private function isRelevantBefore( Title $title, RevisionRecord $revision, array $updates ): bool {
		// Title::getPageLanguage() goes by the new content model, and is English for
		// JSON or CSS. Wikitext is in the wiki's language unless the page row says not.
		$language = $title->toPageRecord()->getLanguage();
		if ( ( $language !== null && $language !== $this->contentLanguage->getCode() ) ||
			!ChatbotRagContent::isAllowedByStoredProperties( $title, $this->pageProps, $this->config )
		) {
			return false;
		}

		$previous = $revision;
		if ( $this->isNewRevision( $revision, $updates ) ) {
			$parentId = $revision->getParentId();
			$previous = $parentId ? $this->revisionLookup->getRevisionById( $parentId ) : null;
		}

		return $previous !== null && ChatbotRagContent::isArticleRevision( $previous );
	}

	/**
	 * Whether the updates are for a revision that has just been saved. They also run
	 * for a null edit, a purge, a changed template and a move, where the text stays
	 * as it was; core makes LinksUpdate recursive only when it did change. An undeleted
	 * revision is not new either, and a restored page may have no parent revision.
	 *
	 * @param RevisionRecord $revision
	 * @param DeferrableUpdate[] $updates
	 * @return bool
	 */
	private function isNewRevision( RevisionRecord $revision, array $updates ): bool {
		if ( isset( $this->undeletedRevisions[$revision->getId()] ) ) {
			return false;
		}
		foreach ( $updates as $update ) {
			if ( $update instanceof LinksUpdate ) {
				return $update->isRecursive();
			}
		}

		return true;
	}

	/** @inheritDoc */
	public function onRevisionUndeleted( $revisionRecord, $oldPageID ) {
		$this->undeletedRevisions[$revisionRecord->getId()] = true;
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
