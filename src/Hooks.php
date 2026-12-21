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
use MediaWiki\Deferred\MWCallableUpdate;
use MediaWiki\Hook\GetDoubleUnderscoreIDsHook;
use MediaWiki\Hook\PageMoveCompleteHook;
use MediaWiki\Hook\ParserAfterParseHook;
use MediaWiki\Page\Hook\PageDeletionDataUpdatesHook;
use MediaWiki\Page\PageProps;
use MediaWiki\Storage\Hook\RevisionDataUpdatesHook;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;

class Hooks implements
	RevisionDataUpdatesHook,
	PageDeletionDataUpdatesHook,
	PageMoveCompleteHook,
	GetDoubleUnderscoreIDsHook,
	ParserAfterParseHook
{
	public function __construct(
		private readonly Config $config,
		private readonly JobQueueGroup $jobQueueGroup,
		private readonly TitleFactory $titleFactory,
		private readonly PageProps $pageProps,
		private readonly Language $contentLanguage
	) {
	}

	/** @inheritDoc */
	public function onRevisionDataUpdates( $title, $renderedRevision, &$updates ) {
		if ( !$this->config->get( 'ChatbotRagContentPingURL' ) ||
			!ChatbotRagContent::isEligibleTitle( $title, $this->config, $this->contentLanguage )
		) {
			return;
		}

		// LinksUpdate, which writes this revision's page properties, is itself in
		// $updates and has not run yet: the stored switch is the one from before
		// this revision, and the parser output has the new one. The service has to
		// hear about a change either way, so stay silent only if both exclude the
		// page. Core has already parsed the revision for LinksUpdate, so this does
		// not parse it again.
		$output = $renderedRevision->getRevisionParserOutput( [ 'generate-html' => false ] );
		if ( $output->getPageProperty( ChatbotRagContent::EXCLUDE_PROPERTY ) !== null &&
			ChatbotRagContent::isStoredAsExcluded( $title, $this->pageProps )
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
