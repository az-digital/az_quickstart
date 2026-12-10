<?php

namespace Drupal\Tests\az_seo\Functional;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Url;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the canonical URL and og:url of listing pages.
 */
#[Group('az_seo')]
#[RunTestsInSeparateProcesses]
class ListingCanonicalTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected $profile = 'az_quickstart';

  /**
   * {@inheritdoc}
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'az_barrio';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'az_news',
    'az_person',
    'az_seo',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The news listing shows ten items per page, so this fills two pages.
    for ($i = 1; $i <= 12; $i++) {
      $this->createNode([
        'type' => 'az_news',
        'title' => 'News story ' . $i,
      ]);
    }
    // The people listing shows everyone on one page.
    for ($i = 1; $i <= 3; $i++) {
      $this->createNode([
        'type' => 'az_person',
        'title' => 'Person ' . $i,
      ]);
    }
  }

  /**
   * Tests that a listing page is its own canonical URL.
   */
  public function testListingCanonical(): void {
    $news = $this->buildUrl('news');
    $news_page_2 = $this->buildUrl('news', ['query' => ['page' => 1]]);

    $this->assertCanonical('news', [], $news);
    // Each page of a paged listing is its own canonical URL.
    $this->assertCanonical('news', ['page' => 1], $news_page_2);
    // Tracking and other query arguments are left out.
    $this->assertCanonical('news', ['page' => 1, 'utm_source' => 'test'], $news_page_2);
    $this->assertCanonical('news', ['utm_source' => 'test'], $news);
    // The first page keeps the bare URL, and so does an invalid page.
    $this->assertCanonical('news', ['page' => 0], $news);
    $this->assertCanonical('news', ['page' => 'abc'], $news);
    $this->assertCanonical('news', ['page' => '1,2'], $news);
    $this->assertCanonical('news', ['page' => '-1'], $news);
  }

  /**
   * Tests that the result does not depend on the state of the caches.
   */
  public function testListingCanonicalCacheState(): void {
    $news_page_2 = $this->buildUrl('news', ['query' => ['page' => 1]]);

    // Cold caches, then the page cache.
    $this->assertCanonical('news', ['page' => 1], $news_page_2);
    $this->assertCanonical('news', ['page' => 1], $news_page_2);

    // The page is rebuilt while the listing still comes from the render
    // cache, as happens after site settings or a block are saved.
    Cache::invalidateTags(['config:system.site', 'block_list']);
    $this->assertCanonical('news', ['page' => 1], $news_page_2);

    $this->container->get('cache.page')->deleteAll();
    $this->container->get('cache.dynamic_page_cache')->deleteAll();
    $this->assertCanonical('news', ['page' => 1], $news_page_2);
  }

  /**
   * Tests a listing that shows all of its items on one page.
   */
  public function testShowAllListingCanonical(): void {
    $people = $this->buildUrl('people');
    $this->assertCanonical('people', [], $people);
    // Every "page" is a copy of the first, so it points at the bare URL.
    $this->assertCanonical('people', ['page' => 1], $people);
  }

  /**
   * Tests that the page argument is ignored away from listing pages.
   */
  public function testNodeCanonical(): void {
    $node = $this->createNode([
      'type' => 'az_flexible_page',
      'title' => 'A page',
    ]);
    $expected = $node->toUrl('canonical', ['absolute' => TRUE])->toString();
    $this->assertCanonical($node->toUrl()->getInternalPath(), ['page' => 3], $expected);
  }

  /**
   * Tests a page argument that is an array instead of a number.
   *
   * Reading such an argument the wrong way makes Drupal answer with
   * "400 Bad Request", so pages away from listings must still load with
   * their usual canonical URL.
   */
  public function testArrayPageArgument(): void {
    $home = $this->createNode([
      'type' => 'az_flexible_page',
      'title' => 'Home',
    ]);
    $this->config('system.site')->set('page.front', '/node/' . $home->id())->save();
    $node = $this->createNode([
      'type' => 'az_flexible_page',
      'title' => 'A page',
    ]);
    $front = Url::fromRoute('<front>', [], ['absolute' => TRUE])->toString();
    $node_url = $node->toUrl('canonical', ['absolute' => TRUE])->toString();

    $this->assertCanonical('<front>', [], $front);
    $this->assertCanonical('<front>', ['page' => [1]], $front);
    $this->assertCanonical($node->toUrl()->getInternalPath(), ['page' => [1]], $node_url);
    // Views listings answer such a URL with "400 Bad Request" on their own,
    // before any of this module's code runs, so they are not checked here.
  }

  /**
   * Tests that og:url matches the canonical URL on a translated front page.
   *
   * The front page node is not translated, so on /es/ its own URL is the
   * English one, which differs from both the current URL and the canonical.
   */
  public function testTranslatedFrontPage(): void {
    $this->container->get('module_installer')->install(['language']);
    ConfigurableLanguage::createFromLangcode('es')->save();
    $this->rebuildContainer();
    $node = $this->createNode([
      'type' => 'az_flexible_page',
      'title' => 'Home',
      'path' => ['alias' => '/home', 'pathauto' => FALSE],
    ]);
    $this->config('system.site')->set('page.front', '/node/' . $node->id())->save();

    foreach (['<front>', 'es'] as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
      $canonical = $this->xpath('//head/link[@rel="canonical"]');
      $og_url = $this->xpath('//head/meta[@property="og:url"]');
      $this->assertCount(1, $canonical, "$path has one canonical link.");
      $this->assertCount(1, $og_url, "$path has one og:url tag.");
      $this->assertSame($canonical[0]->getAttribute('href'), $og_url[0]->getAttribute('content'), "$path og:url matches the canonical URL.");
    }
  }

  /**
   * Asserts the canonical URL and og:url of a page.
   *
   * @param string $path
   *   The path to visit.
   * @param array $query
   *   The query arguments to visit it with.
   * @param string $expected
   *   The expected absolute URL.
   */
  protected function assertCanonical(string $path, array $query, string $expected): void {
    $this->drupalGet($path, ['query' => $query]);
    $this->assertSession()->statusCodeEquals(200);
    $label = $path . ($query ? '?' . http_build_query($query) : '');

    $canonical = $this->xpath('//head/link[@rel="canonical"]');
    $this->assertCount(1, $canonical, "$label has one canonical link.");
    $this->assertSame($expected, $canonical[0]->getAttribute('href'), "$label canonical URL.");

    $og_url = $this->xpath('//head/meta[@property="og:url"]');
    $this->assertCount(1, $og_url, "$label has one og:url tag.");
    $this->assertSame($expected, $og_url[0]->getAttribute('content'), "$label og:url.");
  }

}
