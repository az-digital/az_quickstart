<?php

namespace Drupal\Tests\az_seo\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the update that points the global canonical URL at the current page.
 */
#[Group('az_seo')]
#[RunTestsInSeparateProcesses]
class GlobalCanonicalUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'field',
    'token',
    'metatag',
    'metatag_open_graph',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $path = $this->container->get('extension.list.module')->getPath('az_seo');
    require_once $this->root . '/' . $path . '/az_seo.install';
  }

  /**
   * Tests that the shipped value is replaced.
   */
  public function testShippedValueIsReplaced(): void {
    $this->writeGlobalTags([
      'canonical_url' => '[site:url]',
      'og_url' => '[site:url]',
      'title' => '[current-page:title] | [site:name]',
    ]);
    az_seo_update_1130801();
    $tags = $this->config('metatag.metatag_defaults.global')->get('tags');
    $this->assertSame('[current-page:az-canonical-url]', $tags['canonical_url']);
    $this->assertSame('[current-page:az-canonical-url]', $tags['og_url']);
    $this->assertSame('[current-page:title] | [site:name]', $tags['title']);
  }

  /**
   * Tests that a customized value is left alone.
   */
  public function testCustomizedValueIsKept(): void {
    $this->writeGlobalTags([
      'canonical_url' => 'https://example.com/[current-page:url:path]',
      'og_url' => '[site:url]',
    ]);
    az_seo_update_1130801();
    $tags = $this->config('metatag.metatag_defaults.global')->get('tags');
    $this->assertSame('https://example.com/[current-page:url:path]', $tags['canonical_url']);
    $this->assertSame('[current-page:az-canonical-url]', $tags['og_url']);
  }

  /**
   * Tests that a missing tag is not added.
   */
  public function testMissingTagIsNotAdded(): void {
    $this->writeGlobalTags(['canonical_url' => '[site:url]']);
    az_seo_update_1130801();
    $tags = $this->config('metatag.metatag_defaults.global')->get('tags');
    $this->assertSame('[current-page:az-canonical-url]', $tags['canonical_url']);
    $this->assertArrayNotHasKey('og_url', $tags);
  }

  /**
   * Tests that missing global defaults are not created.
   */
  public function testMissingConfigIsNotCreated(): void {
    $this->config('metatag.metatag_defaults.global')->delete();
    az_seo_update_1130801();
    $this->assertTrue($this->config('metatag.metatag_defaults.global')->isNew());
  }

  /**
   * Writes the tags of the global metatag defaults.
   *
   * @param array $tags
   *   The tags to store.
   */
  protected function writeGlobalTags(array $tags): void {
    $this->config('metatag.metatag_defaults.global')
      ->setData([
        'langcode' => 'en',
        'status' => TRUE,
        'dependencies' => [],
        'id' => 'global',
        'label' => 'Global',
        'tags' => $tags,
      ])
      ->save();
  }

}
