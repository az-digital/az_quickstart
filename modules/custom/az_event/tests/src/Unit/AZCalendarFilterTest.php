<?php

namespace Drupal\Tests\az_event\Unit;

use Drupal\az_event\Plugin\views\filter\AZCalendarFilter;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\views\Plugin\views\query\Sql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Tests the inclusive overlap condition used by the full calendar.
 */
#[Group('az_event')]
class AZCalendarFilterTest extends TestCase {

  /**
   * Tests the query with a fixed request time and Drupal's active timezone.
   */
  #[DataProvider('calendarRanges')]
  public function testOverlap(string $zone, int $now, string $min, string $max, int $start, int $end): void {
    $time = $this->createStub(TimeInterface::class);
    $time->method('getRequestTime')->willReturn($now);
    $container = new ContainerBuilder();
    $container->set('datetime.time', $time);
    $container->set('current_route_match', $this->createStub(RouteMatchInterface::class));
    $filter = AZCalendarFilter::create($container, [], 'az_calendar_filter', []);
    $filter->tableAlias = 'events';
    $filter->realField = 'date';
    $filter->options['group'] = 1;
    $filter->value = ['min' => $min, 'max' => $max];
    $query = $this->createMock(Sql::class);
    $query->expects($this->once())->method('addWhereExpression')
      ->with(1, "events.date_value <= $end AND events.date_end_value >= $start");
    $filter->query = $query;

    $previous = date_default_timezone_get();
    try {
      date_default_timezone_set($zone);
      $method = new \ReflectionMethod($filter, 'opOverlap');
      $method->invoke($filter, 'events.date_value');
    }
    finally {
      date_default_timezone_set($previous);
    }
  }

  /**
   * Provides request times and expected inclusive local day boundaries.
   */
  public static function calendarRanges(): array {
    return [
      // The May 1 all-day event ends at 1683010740, before local midnight.
      'Phoenix default range' => ['America/Phoenix', 1683046800, 'today', '+3 years', 1683010800, 1777791599],
      'Phoenix after UTC midnight' => ['America/Phoenix', 1683086400, 'today', 'today', 1683010800, 1683097199],
      'selected dates' => ['America/Phoenix', 1683064800, '2023-5-1', '2023-5-2', 1682924400, 1683097199],
      'spring forward' => ['America/New_York', 1678644000, 'today', 'today', 1678597200, 1678679999],
      'fall back' => ['America/New_York', 1699200000, 'today', 'today', 1699156800, 1699246799],
      'invalid upper bound' => ['America/Phoenix', 1683046800, 'today', 'not-a-date', 1683010800, 0],
      'invalid dates' => ['UTC', 1683064800, 'not-a-date', 'not-a-date', 0, 0],
      'empty dates' => ['UTC', 1683064800, '', '', 0, 86399],
    ];
  }

}
