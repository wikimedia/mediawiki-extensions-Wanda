<?php

namespace MediaWiki\Extension\Wanda\Tests\Integration;

use ApprovedRevs;
use JobQueueGroup;
use MediaWiki\Extension\Wanda\Hooks\PageIndexUpdater;
use MediaWiki\Extension\Wanda\WandaIndexPageJob;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Wanda\Hooks\PageIndexUpdater
 * @group Wanda
 * @group Database
 */
class PageIndexUpdaterTest extends MediaWikiIntegrationTestCase {

	/** @var resource|null */
	private $searchEngine;

	protected function tearDown(): void {
		if ( $this->searchEngine ) {
			proc_terminate( $this->searchEngine );
			proc_close( $this->searchEngine );
			$this->searchEngine = null;
		}
		parent::tearDown();
	}

	/**
	 * @dataProvider provideConfiguredIndex
	 */
	public function testUpdateWithConfiguredIndex( string $indexName, bool $expected ) {
		$this->overrideConfigValues( [
			'WandaSearchEngineUrl' => $this->startFakeSearchEngine(),
			'WandaSearchEngineIndex' => $indexName,
		] );
		$page = $this->getNonexistingTestPage();

		$this->assertSame( $expected, PageIndexUpdater::updateIndex( $page->getTitle(), $page ) );
	}

	public static function provideConfiguredIndex() {
		yield 'index exists' => [ 'existing', true ];
		yield 'index is created' => [ 'missing', true ];
		yield 'index is created by another job first' => [ 'raced', true ];
		yield 'index cannot be created' => [ 'rejected', false ];
		yield 'index cannot be checked' => [ 'forbidden', false ];
	}

	/**
	 * @dataProvider provideSearchEngineLogin
	 */
	public function testUpdateWithSecuredSearchEngine( ?string $username, ?string $password, bool $expected ) {
		$this->overrideConfigValues( [
			'WandaSearchEngineUrl' => $this->startFakeSearchEngine(),
			'WandaSearchEngineIndex' => 'secured',
			'WandaSearchEngineUsername' => $username,
			'WandaSearchEnginePassword' => $password,
		] );
		$page = $this->getNonexistingTestPage();

		$this->assertSame( $expected, PageIndexUpdater::updateIndex( $page->getTitle(), $page ) );
	}

	public static function provideSearchEngineLogin() {
		yield 'correct login' => [ 'wanda', 's3cret:pass', true ];
		yield 'wrong password' => [ 'wanda', 'wrong', false ];
		yield 'no login' => [ null, null, false ];
	}

	/**
	 * @dataProvider provideUnreachableSearchEngine
	 */
	public function testUpdateFailsWhenSearchEngineIsUnreachable( ?string $indexName ) {
		$this->overrideConfigValues( [
			'WandaSearchEngineUrl' => 'http://127.0.0.1:1',
			'WandaSearchEngineIndex' => $indexName,
		] );
		$page = $this->getNonexistingTestPage();

		$this->assertFalse( PageIndexUpdater::updateIndex( $page->getTitle(), $page ) );
	}

	public static function provideUnreachableSearchEngine() {
		yield 'configured index' => [ 'my_wiki_content' ];
		yield 'automatic index' => [ null ];
	}

	/**
	 * @return string Base URL of the server
	 */
	private function startFakeSearchEngine(): string {
		$socket = stream_socket_server( 'tcp://127.0.0.1:0' );
		$address = stream_socket_get_name( $socket, false );
		fclose( $socket );

		// phpcs:ignore MediaWiki.Usage.ForbiddenFunctions.proc_open
		$this->searchEngine = proc_open(
			[ PHP_BINARY, '-S', $address, __DIR__ . '/fakeSearchEngine.php' ],
			[ 1 => [ 'file', '/dev/null', 'w' ], 2 => [ 'file', '/dev/null', 'w' ] ],
			$pipes
		);

		for ( $attempt = 0; $attempt < 100; $attempt++ ) {
			// phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
			$connection = @stream_socket_client( "tcp://$address" );
			if ( $connection ) {
				fclose( $connection );
				return "http://$address";
			}
			usleep( 50000 );
		}
		$this->fail( 'The fake search engine did not start' );
	}

	public function testIndexesLatestContentByDefault() {
		$page = $this->getExistingTestPage();

		$content = PageIndexUpdater::resolveIndexableContent( $page->getTitle(), $page );

		$this->assertTrue( $page->getContent()->equals( $content ) );
	}

	public function testSkipsRedirects() {
		$title = $this->getExistingTestPage()->getTitle();
		$this->editPage( $title, '#REDIRECT [[Target]]' );
		$page = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $title );

		$this->assertNull( PageIndexUpdater::resolveIndexableContent( $title, $page ) );
	}

	public function testSkipsDeletedPages() {
		$page = $this->getNonexistingTestPage();

		$this->assertNull( PageIndexUpdater::resolveIndexableContent( $page->getTitle(), $page ) );
	}

	public function testPageSaveQueuesIndexJob() {
		$page = $this->getExistingTestPage();
		$queued = $this->captureQueuedTitles();

		PageIndexUpdater::onPageSaveComplete( $page, null, '', 0, null, null );

		$this->assertSame( [ $page->getTitle()->getPrefixedText() ], $queued->titles );
	}

	public function testPageMoveQueuesIndexJobsForBothTitles() {
		$old = Title::makeTitle( NS_MAIN, 'Wanda old' );
		$new = Title::makeTitle( NS_MAIN, 'Wanda new' );
		$queued = $this->captureQueuedTitles();

		PageIndexUpdater::onPageMoveComplete( $old, $new, null, 1, 0, '', null );

		$this->assertSame( [ 'Wanda old', 'Wanda new' ], $queued->titles );
	}

	private function captureQueuedTitles(): object {
		$queued = (object)[ 'titles' => [] ];
		$group = $this->createMock( JobQueueGroup::class );
		$group->method( 'lazyPush' )->willReturnCallback( function ( $job ) use ( $queued ) {
			$this->assertInstanceOf( WandaIndexPageJob::class, $job );
			$queued->titles[] = $job->getTitle()->getPrefixedText();
		} );
		$this->setService( 'JobQueueGroup', $group );
		return $queued;
	}

	public function testSkipsApprovablePageWithoutApprovedRevision() {
		$this->markTestSkippedIfExtensionNotLoaded( 'Approved Revs' );
		$this->overrideConfigValue( 'WandaIndexApprovedOnly', true );
		$page = $this->getNonexistingTestPage();
		$this->editPage( $page, 'Unreviewed text', '', NS_MAIN, $this->getTestUser()->getAuthority() );

		$this->assertNull( PageIndexUpdater::resolveIndexableContent( $page->getTitle(), $page ) );
	}

	public function testIndexesApprovedRevisionInsteadOfLatest() {
		$this->markTestSkippedIfExtensionNotLoaded( 'Approved Revs' );
		$this->overrideConfigValue( 'WandaIndexApprovedOnly', true );
		$page = $this->getNonexistingTestPage();
		$author = $this->getTestUser()->getAuthority();
		$approvedRevId = $this->editPage( $page, 'Reviewed text', '', NS_MAIN, $author )->getNewRevision()->getId();
		$this->editPage( $page, 'Unreviewed text', '', NS_MAIN, $author );
		$approver = $this->getTestSysop()->getUser();
		ApprovedRevs::saveApprovedRevIDInDB( $page->getTitle(), $approvedRevId, $approver, false );

		$content = PageIndexUpdater::resolveIndexableContent( $page->getTitle(), $page );

		$this->assertSame( 'Reviewed text', $content->getText() );
	}
}
