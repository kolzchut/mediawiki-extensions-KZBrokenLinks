<?php

namespace MediaWiki\Extension\KZBrokenLinks\Tests\Unit;

use HealthCheckLinks;
use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\KZBrokenLinks\SheetsClient;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\Status\Status;
use MediaWikiUnitTestCase;
use MWHttpRequest;

/**
 * @covers \HealthCheckLinks
 */
class HealthCheckLinksTest extends MediaWikiUnitTestCase {
	private const URL = 'https://site.example/page';

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		require_once __DIR__ . '/../../../maintenance/HealthCheckLinks.php';
	}

	/**
	 * A NEXT_CHECK row (columns A-F; F is the previous check's status code), how
	 * the site answers each method, the requests the check should make, and the
	 * status code it should record. 0 stands for no response at all.
	 *
	 * @return array[]
	 */
	public static function provideChecks(): array {
		return [
			'last check passed, HEAD works' => [
				[ '2', self::URL, '', '', '', '200' ], [ 'HEAD' => 200, 'GET' => 200 ], [ 'HEAD' ], 200,
			],
			'never checked, HEAD works' => [
				[ '2', self::URL ], [ 'HEAD' => 200, 'GET' => 200 ], [ 'HEAD' ], 200,
			],
			'last check passed, HEAD refused but GET works' => [
				[ '2', self::URL, '', '', '', '200' ], [ 'HEAD' => 405, 'GET' => 200 ], [ 'HEAD', 'GET' ], 200,
			],
			'last check passed, HEAD 404 only' => [
				[ '2', self::URL, '', '', '', '200' ], [ 'HEAD' => 404, 'GET' => 200 ], [ 'HEAD', 'GET' ], 200,
			],
			'last check passed, HEAD gets no response but GET works' => [
				[ '2', self::URL, '', '', '', '200' ], [ 'HEAD' => 0, 'GET' => 200 ], [ 'HEAD', 'GET' ], 200,
			],
			'last check passed, now broken for both' => [
				[ '2', self::URL, '', '', '', '200' ], [ 'HEAD' => 404, 'GET' => 404 ], [ 'HEAD', 'GET' ], 404,
			],
			'last check failed, still broken' => [
				[ '2', self::URL, '', '', '', '404' ], [ 'HEAD' => 404, 'GET' => 404 ], [ 'GET' ], 404,
			],
			'last check failed, fixed now' => [
				[ '2', self::URL, '', '', '', '404' ], [ 'HEAD' => 200, 'GET' => 200 ], [ 'GET' ], 200,
			],
			'last check redirected' => [
				[ '2', self::URL, '', '', '', '301' ], [ 'HEAD' => 200, 'GET' => 200 ], [ 'GET' ], 200,
			],
			'last check could not connect' => [
				[ '2', self::URL, '', '', '', '999' ], [ 'HEAD' => 0, 'GET' => 0 ], [ 'GET' ], 999,
			],
		];
	}

	/**
	 * @dataProvider provideChecks
	 */
	public function testCheck( array $row, array $answers, array $expectedMethods, int $expectedCode ) {
		[ $methods, $codes ] = $this->runCheck( [ $row ], $answers );

		$this->assertSame( [ self::URL => $expectedMethods ], $methods );
		$this->assertSame( [ '2' => $expectedCode ], $codes );
	}

	/**
	 * A site that refuses HEAD must not flip between failed and passed from run
	 * to run: each run feeds the status it recorded into the next one.
	 */
	public function testHeadRefusingSiteStaysHealthyAcrossRuns() {
		$lastStatus = '200';
		for ( $run = 1; $run <= 3; $run++ ) {
			[ $methods, $codes ] = $this->runCheck(
				[ [ '2', self::URL, '', '', '', $lastStatus ] ],
				[ 'HEAD' => 405, 'GET' => 200 ]
			);
			$this->assertSame( [ self::URL => [ 'HEAD', 'GET' ] ], $methods, "run $run" );
			$this->assertSame( [ '2' => 200 ], $codes, "run $run" );
			$lastStatus = (string)$codes['2'];
		}
	}

	public function testEachRowUsesItsOwnLastCheckResult() {
		$rows = [
			[ '2', 'https://good.example/a', '', '', '', '200' ],
			[ '3', 'https://broken.example/b', '', '', '', '404' ],
			[ '4', 'https://new.example/c' ],
		];

		[ $methods, $codes ] = $this->runCheck( $rows, [ 'HEAD' => 200, 'GET' => 200 ] );

		$this->assertSame( [
			'https://good.example/a' => [ 'HEAD' ],
			'https://broken.example/b' => [ 'GET' ],
			'https://new.example/c' => [ 'HEAD' ],
		], $methods );
		$this->assertSame( [ '2' => 200, '3' => 200, '4' => 200 ], $codes );
	}

	/**
	 * Run the health check over the given NEXT_CHECK rows, with the sheet and the
	 * HTTP client both stubbed.
	 *
	 * @param array[] $rows
	 * @param int[] $answers HTTP method => status code the site answers with (0: no response)
	 * @return array [ URL => methods requested in order, LINKS_STATUS row => recorded code ]
	 */
	private function runCheck( array $rows, array $answers ): array {
		$codes = [];
		$sheets = $this->createMock( SheetsClient::class );
		$sheets->method( 'getValues' )->willReturnOnConsecutiveCalls( $rows, [] );
		$sheets->expects( $this->once() )->method( 'batchUpdateValues' )->willReturnCallback(
			static function ( string $spreadsheetId, array $data ) use ( &$codes ) {
				foreach ( $data as $update ) {
					preg_match( '/^LINKS_STATUS!E(\d+):H\1$/', $update['range'], $m );
					$codes[$m[1]] = $update['values'][0][1];
				}
				return [];
			}
		);

		$methods = [];
		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->method( 'create' )->willReturnCallback(
			function ( string $url, array $options ) use ( &$methods, $answers ) {
				$methods[$url][] = $options['method'];
				$code = $answers[$options['method']];
				$request = $this->createMock( MWHttpRequest::class );
				$request->method( 'execute' )->willReturn(
					$code > 0 && $code < 400 ? Status::newGood() : Status::newFatal( 'http-request-error' )
				);
				$request->method( 'getStatus' )->willReturn( $code );
				$request->method( 'getFinalUrl' )->willReturn( $url );
				return $request;
			}
		);

		$script = $this->getMockBuilder( HealthCheckLinks::class )
			->onlyMethods( [ 'getSheetsClient', 'getHttpRequestFactory' ] )
			->getMock();
		$script->method( 'getSheetsClient' )->willReturn( $sheets );
		$script->method( 'getHttpRequestFactory' )->willReturn( $factory );
		$script->setConfig( new HashConfig( [
			'KZBrokenLinksGoogleConfig' => [
				'keyPath' => '',
				'sheetId' => 'test-spreadsheet',
				'rateLimit' => '',
			],
			'KZBrokenLinksHttpConfig' => [
				'proxy' => '',
				'timeout' => '',
				'agent' => '',
				'excludedProtocols' => [],
				'followRedirects' => true,
			],
		] ) );
		$script->loadParamsAndArgs( 'HealthCheckLinks', [ 'quiet' => true ], [] );

		$script->execute();

		return [ $methods, $codes ];
	}
}
