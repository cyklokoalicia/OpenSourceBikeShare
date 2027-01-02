<?php

declare(strict_types=1);

namespace BikeShare\Repository;

use BikeShare\Db\DbInterface;
use BikeShare\Enum\Action;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

class StatsRepository
{
    public function __construct(
        private readonly DbInterface $db,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
    ) {
    }

    public function getUserStatsForYear(int $userId, int $year): array
    {
        $currentYear = (int)$this->clock->now()->format('Y');
        if ($year > $currentYear || $year < 2000) {
            throw new \InvalidArgumentException('Invalid year provided');
        }

        $stats = [
            'rental_count' => 0,
            'longest_rental_duration' => 0,
            'shortest_rental_duration' => PHP_INT_MAX,
            'total_rental_duration' => 0,
            'average_rental_duration' => 0,
            'bikes_rented' => [],
            'rent_station' => [],
            'return_station' => [],
            'rent_period' => [
                'part_of_day' => [],
                'day_of_week' => [],
                'month' => [],
            ],
        ];

        $query = 'SELECT
                h.id,
                h.userId,
                h.bikeNum,
                h.time,
                h.action,
                h.parameter,
                p.id AS pairedRentId,
                p.userId AS pairedUserId,
                p.time AS pairedTime,
                p.parameter AS pairedParameter
              FROM history h
              LEFT JOIN history p ON p.id = h.pairActionId
              WHERE h.userId = :userId
                AND h.bikeNum != 0
                AND
                  ( h.action LIKE \'%RENT%\' OR h.action LIKE \'%RETURN%\' ) 
                AND YEAR(h.time) = :year
              ORDER BY h.time ASC, h.id ASC';
        $history = $this->db->query($query, ['userId' => $userId, 'year' => $year])->fetchAllAssoc();

        $rentHistory = [];
        $returnHistory = [];
        foreach ($history as $item) {
            $date = new \DateTimeImmutable($item['time']);
            if ($item['action'] === Action::RENT->value || $item['action'] === Action::FORCE_RENT->value) {
                $rentHistory[$item['bikeNum']] = $item;
                $stats['rental_count']++;
                if (isset($returnHistory[$item['bikeNum']])) {
                    $stats['rent_station'][$returnHistory[$item['bikeNum']]['parameter']] =
                        ($stats['rent_station'][$returnHistory[$item['bikeNum']]['parameter']] ?? 0) + 1;
                }

                $stats['bikes_rented'][$item['bikeNum']] = ($stats['bikes_rented'][$item['bikeNum']] ?? 0) + 1;
                $partOfDay = $date->format('H') < 6 ? 'Night' : ($date->format('H') < 12 ?
                    'Morning' : ($date->format('H') < 18 ? 'Day' : 'Evening'));
                $stats['rent_period']['part_of_day'][$partOfDay] =
                    ($stats['rent_period']['part_of_day'][$partOfDay] ?? 0) + 1;
                $stats['rent_period']['day_of_week'][$date->format('l')] =
                    ($stats['rent_period']['day_of_week'][$date->format('l')] ?? 0) + 1;
                $stats['rent_period']['month'][$date->format('F')] =
                    ($stats['rent_period']['month'][$date->format('F')] ?? 0) + 1;
            } elseif ($item['action'] === Action::RETURN->value || $item['action'] === Action::FORCE_RETURN->value) {
                $isPaired = $item['pairedRentId'] !== null;
                // e.g. an admin's completion of the rental they took the bike over from: not this user's trip
                if ($isPaired && (int)$item['pairedUserId'] !== $userId) {
                    continue;
                }

                $openRent = $rentHistory[$item['bikeNum']] ?? null;
                $rent = $isPaired
                    ? [
                        'id' => $item['pairedRentId'],
                        'time' => $item['pairedTime'],
                        'parameter' => $item['pairedParameter'],
                    ]
                    : $openRent;

                $returnHistory[$item['bikeNum']] = $item;
                $stats['return_station'][$item['parameter']] = ($stats['return_station'][$item['parameter']] ?? 0) + 1;

                $startRent = new \DateTimeImmutable((string)($rent['time'] ?? $item['time']));
                $endRent = new \DateTimeImmutable((string)$item['time']);
                $rentDuration = $endRent->getTimestamp() - $startRent->getTimestamp();
                if ($rentDuration > 3600 * 24 * 7) {
                    $this->logger->warning(
                        'Too long rental duration',
                        [
                            'rentDuration' => $rentDuration,
                            'rentHistory' => $rent,
                            'returnHistory' => $item
                        ]
                    );
                }

                $stats['total_rental_duration'] += $rentDuration;
                $stats['longest_rental_duration'] = max($stats['longest_rental_duration'], $rentDuration);
                $stats['shortest_rental_duration'] = min($stats['shortest_rental_duration'], $rentDuration);
                if (!empty($rent)) {
                    $stats['return_station'][$rent['parameter']] =
                        ($stats['return_station'][$rent['parameter']] ?? 0) + 1;
                }

                // a later rental of the same bike stays open when this return closes an earlier one
                if (!$isPaired || (int)($openRent['id'] ?? 0) === (int)$rent['id']) {
                    unset($rentHistory[$item['bikeNum']]);
                }
            } elseif ($item['action'] === Action::REVERT->value) {
                unset($rentHistory[$item['bikeNum']]);
                unset($returnHistory[$item['bikeNum']]);
            } else {
                $this->logger->warning('Unknown action', ['action' => $item['action'], 'item' => $item]);
            }
        }

        if ($stats['rental_count'] > 1) {
            $stats['average_rental_duration'] = $stats['total_rental_duration'] / $stats['rental_count'];
        }

        $stats['unique_bikes_rented'] = count($stats['bikes_rented']);
        arsort($stats['bikes_rented']);
        $stats['most_popular_bike'] = array_key_first($stats['bikes_rented']);
        arsort($stats['return_station']);
        $stats['most_popular_return_station'] = array_key_first($stats['return_station']);
        arsort($stats['rent_station']);
        $stats['most_popular_rent_station'] = array_key_first($stats['rent_station']);
        arsort($stats['rent_period']['part_of_day']);
        $stats['most_popular_part_of_day'] = array_key_first($stats['rent_period']['part_of_day']);
        arsort($stats['rent_period']['day_of_week']);
        $stats['most_popular_day_of_week'] = array_key_first($stats['rent_period']['day_of_week']);
        arsort($stats['rent_period']['month']);
        $stats['most_popular_month'] = array_key_first($stats['rent_period']['month']);

        if ($stats['shortest_rental_duration'] === PHP_INT_MAX) {
            $stats['shortest_rental_duration'] = 0;
        }

        return $stats;
    }
}
