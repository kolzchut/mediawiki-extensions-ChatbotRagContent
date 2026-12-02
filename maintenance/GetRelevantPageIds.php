<?php

namespace MediaWiki\Extension\ChatbotRagContent\Maintenance;

use MediaWiki\Extension\ChatbotRagContent\ChatbotRagContent;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Rdbms\SelectQueryBuilder;
use Wikimedia\Timestamp\TimestampException;

$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false ) {
	$IP = __DIR__ . '/../../../..';
}
require_once "$IP/maintenance/Maintenance.php";

/**
 * Output the IDs of the pages that belong in the chatbot's RAG index: every
 * one of them, or, with --from, only those edited within a time window.
 *
 * Relevance is decided by ChatbotRagContent::isRelevantTitle(), the same test
 * that decides whether an edit pings the RAG service. The SQL query only
 * narrows the candidates; it is deliberately over-inclusive, and every row it
 * returns is still put through isRelevantTitle(). Four of that method's checks
 * cannot be expressed against the page table at all: the page's language, the
 * exclude_from_rag page property (pre-filtered here, but re-checked), the
 * configured title allowlist and the ArticleType blocklist.
 *
 * IDs go to stdout and everything else to stderr, so the output pipes straight
 * into a re-ingest run.
 *
 * Usage:
 *   php extensions/WikiRights/ChatbotRagContent/maintenance/GetRelevantPageIds.php
 *   php extensions/WikiRights/ChatbotRagContent/maintenance/GetRelevantPageIds.php --from=-14d
 *   php extensions/WikiRights/ChatbotRagContent/maintenance/GetRelevantPageIds.php --output=json
 */
class GetRelevantPageIds extends Maintenance {

	/** Shorthand duration suffixes accepted by --from/--to, mapped to strtotime units. */
	private const UNITS = [
		'min' => 'minutes',
		's' => 'seconds',
		'h' => 'hours',
		'd' => 'days',
		'w' => 'weeks',
		'm' => 'months',
		'y' => 'years',
	];

	public function __construct() {
		parent::__construct();
		$this->addDescription(
			'Output the IDs of pages relevant to the chatbot RAG index: all of them, '
			. 'or with --from only those edited within a time window. '
			. 'IDs go to stdout, counts to stderr.'
		);
		$this->addOption(
			'from',
			'List only pages edited at or after this time; without it, every relevant '
			. 'page is listed. Relative shorthand (-30d, -2m, -1y, -6h, -90min), anything '
			. 'strtotime() understands ("-2 months", "2026-06-01"), or a 14-digit '
			. 'MediaWiki timestamp. "m" is months and "min" minutes.',
			false, true
		);
		$this->addOption(
			'to',
			'End of the --from window, same formats. Default: now. Requires --from.',
			false, true
		);
		$this->addOption(
			'output',
			'Output format: "list" (one ID per line, default) or "json"',
			false, true
		);
		$this->addOption(
			'titles',
			'Include the prefixed page title with each ID: a tab-separated second '
			. 'column in list output, {"id","title"} objects in JSON.',
			false, false
		);
		$this->addOption(
			'with-titles',
			'Alias of --titles.',
			false, false
		);
		$this->addOption(
			'stats-only',
			'Report the candidate and relevant counts, but list no IDs.',
			false, false
		);
		$this->requireExtension( 'ChatbotRagContent' );
	}

	public function execute() {
		$format = $this->getOption( 'output', 'list' );
		if ( $format !== 'list' && $format !== 'json' ) {
			$this->fatalError( "Refusing to run: --output must be \"list\" or \"json\", got '$format'" );
		}
		if ( $this->hasOption( 'to' ) && !$this->hasOption( 'from' ) ) {
			$this->fatalError( 'Refusing to run: --to needs --from. Without --from every relevant page is listed.' );
		}

		$services = $this->getServiceContainer();
		$dbr = $services->getConnectionProvider()->getReplicaDatabase();
		$config = $services->getMainConfig();

		$queryBuilder = $this->newCandidateQuery( $dbr );

		if ( $this->hasOption( 'from' ) ) {
			$fromUnix = $this->parseTime( $this->getOption( 'from' ), 'from', $dbr );
			$toUnix = $this->parseTime( $this->getOption( 'to', 'now' ), 'to', $dbr );
			if ( $fromUnix >= $toUnix ) {
				$this->fatalError(
					'Refusing to run: --from (' . wfTimestamp( TS_ISO_8601, $fromUnix )
					. ') is not before --to (' . wfTimestamp( TS_ISO_8601, $toUnix ) . ').'
				);
			}
			$this->error(
				'Window: ' . wfTimestamp( TS_ISO_8601, $fromUnix )
				. ' .. ' . wfTimestamp( TS_ISO_8601, $toUnix )
			);
			// A page counts as changed if any of its revisions falls in the
			// window. rev_timestamp is indexed, so the window does the narrowing.
			$queryBuilder
				->join( 'revision', null, 'rev_page = page_id' )
				->where( [
					$dbr->expr( 'rev_timestamp', '>=', $dbr->timestamp( $fromUnix ) ),
					$dbr->expr( 'rev_timestamp', '<=', $dbr->timestamp( $toUnix ) ),
				] )
				->distinct();
		} else {
			$this->error( 'Window: none, listing every relevant page' );
		}

		$res = $queryBuilder->caller( __METHOD__ )->fetchResultSet();
		$this->error( 'Candidates after the SQL pre-filter: ' . $res->numRows() );

		$pageProps = $services->getPageProps();
		$contentLanguage = $services->getContentLanguage();
		$withTitles = $this->hasOption( 'titles' ) || $this->hasOption( 'with-titles' );
		$statsOnly = $this->hasOption( 'stats-only' );

		$relevantCount = 0;
		$relevant = [];
		foreach ( $res as $row ) {
			// newFromRow() keeps the page fields already fetched, so the existence,
			// redirect and content-model checks cost no further query.
			$title = Title::newFromRow( $row );
			if ( !ChatbotRagContent::isRelevantTitle( $title, $pageProps, $config, $contentLanguage ) ) {
				continue;
			}
			$relevantCount++;
			if ( $statsOnly ) {
				continue;
			}
			$relevant[] = $withTitles
				? [ 'id' => (int)$row->page_id, 'title' => $title->getPrefixedText() ]
				: (int)$row->page_id;
		}

		if ( !$statsOnly ) {
			if ( $format === 'json' ) {
				$this->output( json_encode( $relevant, JSON_UNESCAPED_UNICODE ) . "\n" );
			} else {
				foreach ( $relevant as $entry ) {
					$this->output(
						$withTitles ? $entry['id'] . "\t" . $entry['title'] . "\n" : $entry . "\n"
					);
				}
			}
		}

		$this->error( "Relevant: $relevantCount" );
	}

	/**
	 * Build the candidate query: existing, non-redirect wikitext pages in a RAG
	 * namespace or on the title allowlist, without the exclude_from_rag property.
	 *
	 * This must stay a superset of what isRelevantTitle() accepts. If that
	 * method gains a check, correctness is kept, because every candidate goes
	 * through it; at worst this lets through rows that are then dropped. If it
	 * loosens one, this query must loosen with it, or pages go missing silently.
	 *
	 * @param IReadableDatabase $dbr
	 * @return SelectQueryBuilder
	 */
	private function newCandidateQuery( IReadableDatabase $dbr ): SelectQueryBuilder {
		$config = $this->getServiceContainer()->getMainConfig();
		$allowedNamespaces = $config->get( 'ChatbotRagContentNamespaces' );
		$titleAllowlist = $config->get( 'ChatbotRagContentTitleAllowlist' );

		$nsOrAllowlistConds = [];
		if ( $allowedNamespaces ) {
			$nsOrAllowlistConds[] = $dbr->expr( 'page_namespace', '=', $allowedNamespaces );
		}
		foreach ( $titleAllowlist as $titleText ) {
			$t = Title::newFromText( $titleText );
			if ( $t !== null ) {
				$nsOrAllowlistConds[] = $dbr->expr( 'page_namespace', '=', $t->getNamespace() )
					->and( 'page_title', '=', $t->getDBkey() );
			}
		}

		$queryBuilder = $dbr->newSelectQueryBuilder()
			->select( [
				'page_id', 'page_namespace', 'page_title', 'page_is_redirect',
				'page_latest', 'page_len', 'page_content_model', 'page_lang',
			] )
			->from( 'page' )
			// Pages carrying the exclude_from_rag property are dropped by the
			// IS NULL condition below; isRelevantTitle() checks it again.
			->leftJoin( 'page_props', null, [
				'pp_page = page_id',
				'pp_propname' => 'exclude_from_rag',
			] )
			->where( [
				'page_is_redirect' => 0,
				// NULL means the namespace's default model; isRelevantTitle()'s
				// isWikitextPage() is the authoritative content-model check.
				$dbr->expr( 'page_content_model', '=', CONTENT_MODEL_WIKITEXT )
					->or( 'page_content_model', '=', null ),
				'pp_propname' => null,
			] )
			->orderBy( 'page_id', SelectQueryBuilder::SORT_ASC );

		if ( $nsOrAllowlistConds ) {
			$queryBuilder->where( $dbr->orExpr( $nsOrAllowlistConds ) );
		}

		return $queryBuilder;
	}

	/**
	 * Resolve a --from/--to value to a Unix timestamp.
	 *
	 * Accepts relative shorthand (-30d), a 14-digit MediaWiki timestamp, or
	 * anything strtotime() parses. Note that "m" means months and "min" minutes,
	 * matching how these windows are usually spoken about here.
	 *
	 * @param string $value
	 * @param string $optionName Used only for the error message.
	 * @param IReadableDatabase $dbr Whose timestamp formatter the result must satisfy.
	 * @return int
	 */
	private function parseTime( string $value, string $optionName, IReadableDatabase $dbr ): int {
		$value = trim( $value );
		$unix = false;

		if ( preg_match( '/^\d{14}$/', $value ) ) {
			$mw = wfTimestampOrNull( TS_UNIX, $value );
			// A failed parse returns false, not null; let it fall through to strtotime().
			if ( is_string( $mw ) ) {
				$unix = (int)$mw;
			}
		}

		if ( $unix === false ) {
			// -30d / +2w / -90min — strtotime rejects the bare suffixes, so expand them.
			if ( preg_match( '/^([+-]?\d+)\s*([a-z]+)$/i', $value, $m )
				&& isset( self::UNITS[strtolower( $m[2] )] )
			) {
				$value = $m[1] . ' ' . self::UNITS[strtolower( $m[2] )];
			}
			$unix = strtotime( $value );
		}

		// A successful parse can still be a time the window query cannot use.
		// Overflowing 14-digit input normalises instead of failing:
		// 00000000000000 becomes year -1 and 99999999999999 year 10007, and the
		// DB formatter throws TimestampException on both. It also reads 0 as
		// "now", so the epoch would silently become the current time. No
		// revision predates the epoch, so refuse it and anything earlier, and
		// let the formatter itself decide the upper end.
		if ( $unix !== false && $unix > 0 ) {
			try {
				$dbr->timestamp( $unix );
				return $unix;
			} catch ( TimestampException ) {
				// Fall through to the error path.
			}
		}

		$this->fatalError( "Could not parse --$optionName value: '$value'" );
	}
}

$maintClass = GetRelevantPageIds::class;
require_once RUN_MAINTENANCE_IF_MAIN;
