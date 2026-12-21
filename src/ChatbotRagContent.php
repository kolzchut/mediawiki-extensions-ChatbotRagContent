<?php

namespace MediaWiki\Extension\ChatbotRagContent;

use Language;
use MediaWiki\Config\Config;
use MediaWiki\Page\PageProps;
use MediaWiki\Title\Title;

class ChatbotRagContent {
	/** Page property that __EXCLUDE_FROM_RAG__ sets; the switch's magic word ID */
	public const EXCLUDE_PROPERTY = 'exclude_from_rag';

	/**
	 * Whether the page, as it is stored now, belongs in the RAG index.
	 *
	 * @param Title $title
	 * @param PageProps $pageProps
	 * @param Config $config
	 * @param Language $contentLanguage
	 * @param bool $ignoreNamespaceCheck
	 * @return bool
	 */
	public static function isRelevantTitle(
		Title $title,
		PageProps $pageProps,
		Config $config,
		Language $contentLanguage,
		bool $ignoreNamespaceCheck = false
	): bool {
		return self::isEligibleTitle( $title, $config, $contentLanguage, $ignoreNamespaceCheck ) &&
			!self::isStoredAsExcluded( $title, $pageProps );
	}

	/**
	 * Whether the page_props table says the page carries __EXCLUDE_FROM_RAG__.
	 * While an edit's data updates are being collected this is still the state
	 * from before the edit.
	 *
	 * @param Title $title
	 * @param PageProps $pageProps
	 * @return bool
	 */
	public static function isStoredAsExcluded( Title $title, PageProps $pageProps ): bool {
		return $pageProps->getProperties( $title, self::EXCLUDE_PROPERTY ) !== [];
	}

	/**
	 * Every condition for the RAG index except the __EXCLUDE_FROM_RAG__ switch.
	 *
	 * @param Title $title
	 * @param Config $config
	 * @param Language $contentLanguage
	 * @param bool $ignoreNamespaceCheck
	 * @return bool
	 */
	public static function isEligibleTitle(
		Title $title,
		Config $config,
		Language $contentLanguage,
		bool $ignoreNamespaceCheck = false
	): bool {
		if ( !$title->exists() ||
			$title->isRedirect() ||
			!self::isInWikiLanguage( $title, $contentLanguage ) ||
			!$title->isWikitextPage()
		) {
			return false;
		}

		$allowlist = $config->get( 'ChatbotRagContentTitleAllowlist' );
		if ( in_array( $title->getFullText(), $allowlist, true ) ) {
			return true;
		}

		if ( !$ignoreNamespaceCheck &&
			!self::isAllowedNamespace( $title->getNamespace(), $config )
		) {
			return false;
		}

		return self::isTitleAllowedArticleType( $title, $config );
	}

	public static function isInWikiLanguage( Title $title, Language $contentLanguage ): bool {
		return ( $title->getPageLanguage()->getCode() === $contentLanguage->getCode() );
	}

	public static function isAllowedNamespace( int $namespaceId, Config $config ): bool {
		$allowedNamespaces = $config->get( 'ChatbotRagContentNamespaces' );
		return in_array( $namespaceId, $allowedNamespaces, true );
	}

	public static function isTitleAllowedArticleType( Title $title, Config $config ): bool {
		if ( !\ExtensionRegistry::getInstance()->isLoaded( 'ArticleType' ) ) {
			return true;
		}

		$articleType = \MediaWiki\Extension\ArticleType\ArticleType::getArticleType( $title );
		$blocklist = $config->get( 'ChatbotRagContentArticleTypeBlocklist' );
		return !in_array( $articleType, (array)$blocklist, true );
	}
}
