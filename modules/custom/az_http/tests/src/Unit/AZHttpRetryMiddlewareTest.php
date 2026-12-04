<?php

namespace Drupal\Tests\az_http\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\az_http\AZHttpRetryMiddleware;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Test coverage for AZHttpRetryMiddleware.
 */
#[CoversClass(AZHttpRetryMiddleware::class)]
#[Group('az_http')]
class AZHttpRetryMiddlewareTest extends UnitTestCase {

  /**
   * The middleware under test.
   *
   * @var \Drupal\az_http\AZHttpRetryMiddleware
   */
  protected $middleware;

  /**
   * A request to pass to the decider.
   *
   * @var \GuzzleHttp\Psr7\Request
   */
  protected $request;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->middleware = new AZHttpRetryMiddleware(3);
    $this->request = new Request('GET', 'https://example.com');
  }

  /**
   * Tests that connection failures are retried rather than causing errors.
   */
  public function testRetriesConnectException(): void {
    $exception = new ConnectException('Connection refused', $this->request);
    $this->assertTrue($this->middleware->decideRetry(0, $this->request, NULL, $exception));
    // The retry limit still applies to connection failures.
    $this->assertFalse($this->middleware->decideRetry(3, $this->request, NULL, $exception));
  }

  /**
   * Tests that request exceptions are retried.
   */
  public function testRetriesRequestException(): void {
    $exception = new RequestException('Error', $this->request);
    $this->assertTrue($this->middleware->decideRetry(0, $this->request, NULL, $exception));
  }

  /**
   * Tests retry decisions based on response status codes.
   */
  public function testResponseStatus(): void {
    $this->assertTrue($this->middleware->decideRetry(0, $this->request, new Response(503)));
    $this->assertFalse($this->middleware->decideRetry(0, $this->request, new Response(200)));
    $this->assertFalse($this->middleware->decideRetry(0, $this->request, new Response(404)));
    $this->assertFalse($this->middleware->decideRetry(3, $this->request, new Response(503)));
  }

}
