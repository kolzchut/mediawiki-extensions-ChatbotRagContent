<?php

namespace MediaWiki\Extension\ChatbotRagContent;

use ExtensionRegistry;
use Language;
use MediaWiki\Config\Config;
use MediaWiki\Extension\ArticleType\ArticleType;
use MediaWiki\Page\PageProps;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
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
		return self::isRelevantInAnyLanguage( $title, $pageProps, $config, $ignoreNamespaceCheck ) &&
			self::isInWikiLanguage( $title, $contentLanguage );
	}

	/**
	 * Every condition of isRelevantTitle() except the page's language.
	 *
	 * @param Title $title
	 * @param PageProps $pageProps
	 * @param Config $config
	 * @param bool $ignoreNamespaceCheck
	 * @return bool
	 */
	public static function isRelevantInAnyLanguage(
		Title $title,
		PageProps $pageProps,
		Config $config,
		bool $ignoreNamespaceCheck = false
	): bool {
		return $title->exists() &&
			!$title->isRedirect() &&
			$title->isWikitextPage() &&
			self::isInScope( $title, $config, $ignoreNamespaceCheck ) &&
			self::isAllowedByStoredProperties( $title, $pageProps, $config );
	}

	/**
	 * Whether the title is one the RAG index covers at all: in an allowed
	 * namespace, or on the allowlist. An edit cannot change this.
	 *
	 * @param Title $title
	 * @param Config $config
	 * @param bool $ignoreNamespaceCheck
	 * @return bool
	 */
	public static function isInScope( Title $title, Config $config, bool $ignoreNamespaceCheck = false ): bool {
		return $ignoreNamespaceCheck ||
			self::isAllowlisted( $title, $config ) ||
			self::isAllowedNamespace( $title->getNamespace(), $config );
	}

	/**
	 * Whether a revision holds wikitext that is not a redirect.
	 *
	 * @param RevisionRecord $revision
	 * @return bool
	 */
	public static function isArticleRevision( RevisionRecord $revision ): bool {
		$content = $revision->getContent( SlotRecord::MAIN, RevisionRecord::RAW );

		return $content !== null &&
			$content->getModel() === CONTENT_MODEL_WIKITEXT &&
			!$content->isRedirect();
	}

	/**
	 * Whether the properties a parse has just set (the __EXCLUDE_FROM_RAG__
	 * switch and the article type) allow the page into the index.
	 *
	 * @param Title $title
	 * @param ParserOutput $output
	 * @param Config $config
	 * @return bool
	 */
	public static function isAllowedByOutput( Title $title, ParserOutput $output, Config $config ): bool {
		return $output->getPageProperty( self::EXCLUDE_PROPERTY ) === null && (
			self::isAllowlisted( $title, $config ) ||
			!self::hasArticleTypes() ||
			self::isAllowedArticleType( $output->getPageProperty( ArticleType::DATA_VAR ), $config )
		);
	}

	/**
	 * The same, by the page_props table. While an edit's data updates are being
	 * collected this is still the state from before the edit.
	 *
	 * @param Title $title
	 * @param PageProps $pageProps
	 * @param Config $config
	 * @return bool
	 */
	public static function isAllowedByStoredProperties( Title $title, PageProps $pageProps, Config $config ): bool {
		return $pageProps->getProperties( $title, self::EXCLUDE_PROPERTY ) === [] && (
			self::isAllowlisted( $title, $config ) ||
			!self::hasArticleTypes() ||
			self::isAllowedArticleType( ArticleType::getArticleType( $title ), $config )
		);
	}

	private static function isAllowlisted( Title $title, Config $config ): bool {
		return in_array( $title->getFullText(), $config->get( 'ChatbotRagContentTitleAllowlist' ), true );
	}

	public static function isInWikiLanguage( Title $title, Language $contentLanguage ): bool {
		return ( $title->getPageLanguage()->getCode() === $contentLanguage->getCode() );
	}

	public static function isAllowedNamespace( int $namespaceId, Config $config ): bool {
		$allowedNamespaces = $config->get( 'ChatbotRagContentNamespaces' );
		return in_array( $namespaceId, $allowedNamespaces, true );
	}

	/** ArticleType is an optional dependency. */
	private static function hasArticleTypes(): bool {
		return ExtensionRegistry::getInstance()->isLoaded( 'ArticleType' );
	}

	/**
	 * @param mixed $articleType Null when the page sets none
	 * @param Config $config
	 * @return bool
	 */
	private static function isAllowedArticleType( $articleType, Config $config ): bool {
		return !in_array( $articleType, (array)$config->get( 'ChatbotRagContentArticleTypeBlocklist' ), true );
	}
}
