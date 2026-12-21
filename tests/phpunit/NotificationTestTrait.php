<?php

namespace MediaWiki\Extension\ChatbotRagContent\Tests;

use Content;
use JobQueue;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Permissions\UltimateAuthority;
use MediaWiki\Title\Title;
use WikiRevision;

/**
 * Makes real page events happen and counts the notifications they queue. For
 * use in a MediaWikiIntegrationTestCase in the Database group.
 */
trait NotificationTestTrait {

	private function ragQueue(): JobQueue {
		return $this->getServiceContainer()->getJobQueueGroup()->get( 'ragUpdate' );
	}

	private function countNotifications(): int {
		DeferredUpdates::doUpdates();
		$queue = $this->ragQueue();
		$queue->flushCaches();

		return $queue->getSize();
	}

	/**
	 * @param string $name
	 * @param string|Content $content
	 */
	private function save( string $name, $content ): void {
		$this->assertStatusGood( $this->editPage( $name, $content ) );
		DeferredUpdates::doUpdates();
	}

	/**
	 * Save a page, run its updates, and forget the notifications that caused.
	 *
	 * @param string $name
	 * @param string|Content $content
	 * @return Title
	 */
	private function givenPage( string $name, $content ): Title {
		$this->save( $name, $content );
		$this->ragQueue()->delete();

		return Title::newFromText( $name );
	}

	private function movePage( Title $from, string $to ): void {
		$this->assertStatusGood(
			$this->getServiceContainer()->getMovePageFactory()
				->newMovePage( $from, Title::newFromText( $to ) )
				->move( $this->getTestSysop()->getUser(), 'test', false )
		);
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

	/**
	 * Delete a page, then restore it.
	 *
	 * @param Title $title
	 * @return int[] Notifications queued by the deletion and by the undeletion
	 */
	private function deleteAndUndelete( Title $title ): array {
		$wikiPage = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $title );
		$this->deletePage( $wikiPage );
		$counts = [ $this->countNotifications() ];

		$this->runJobs( [ 'minJobs' => 0 ], [ 'type' => 'deleteLinks' ] );
		$this->ragQueue()->delete();
		$this->undelete( $title );
		$counts[] = $this->countNotifications();

		return $counts;
	}

	/**
	 * @param Title $title
	 * @param string[] $timestamps Of the revisions to restore; empty for all of them
	 */
	private function undelete( Title $title, array $timestamps = [] ): void {
		$services = $this->getServiceContainer();
		$this->assertStatusGood(
			$services->getUndeletePageFactory()
				->newUndeletePage(
					$services->getWikiPageFactory()->newFromTitle( $title ),
					new UltimateAuthority( $this->getTestSysop()->getUser() )
				)
				->setUndeleteOnlyTimestamps( $timestamps )
				->undeleteUnsafe( 'test' )
		);
		DeferredUpdates::doUpdates();
	}
}
