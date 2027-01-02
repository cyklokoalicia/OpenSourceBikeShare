<?php

declare(strict_types=1);

namespace BikeShare\Test\Integration\Repository;

use BikeShare\Db\DbInterface;
use BikeShare\Enum\Action;
use BikeShare\Repository\StatsRepository;
use BikeShare\Test\Integration\BikeSharingKernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

class StatsRepositoryTest extends BikeSharingKernelTestCase
{
    use ClockSensitiveTrait;

    private const HOLDER_ID = 999001;
    private const RIDER_ID = 999002;
    private const BIKE_NUMBER = 999999;
    private const YEAR = 2015;

    protected function tearDown(): void
    {
        self::getContainer()->get(DbInterface::class)->query(
            'DELETE FROM history WHERE bikeNum = :bikeNum',
            ['bikeNum' => self::BIKE_NUMBER]
        );

        parent::tearDown();
    }

    public function testAHandoverCompletionIsNotCountedAsARental(): void
    {
        $riderRentId = $this->insertHistory(self::RIDER_ID, Action::RENT, '1234', '09:00:00');
        $holderRentId = $this->insertHistory(self::HOLDER_ID, Action::FORCE_RENT, '1234', '10:00:00');
        $this->insertHistory(self::HOLDER_ID, Action::FORCE_RETURN, '1', '10:00:00', $riderRentId);
        $this->insertHistory(self::HOLDER_ID, Action::RETURN, '2', '10:30:00', $holderRentId);

        $stats = $this->getHolderStats();

        $this->assertSame(1, $stats['rental_count']);
        $this->assertSame(1800, $stats['total_rental_duration']);
        $this->assertSame(1800, $stats['shortest_rental_duration']);
        $this->assertArrayNotHasKey('1', $stats['return_station']);
        $this->assertSame(1, $stats['return_station']['2']);
    }

    public function testAPairedReturnTakesItsDurationFromItsOwnRental(): void
    {
        $firstRentId = $this->insertHistory(self::HOLDER_ID, Action::RENT, '1234', '10:00:00');
        $this->insertHistory(self::HOLDER_ID, Action::FORCE_RENT, '1234', '10:20:00');
        $this->insertHistory(self::HOLDER_ID, Action::FORCE_RETURN, '1', '10:30:00', $firstRentId);

        $stats = $this->getHolderStats();

        $this->assertSame(1800, $stats['total_rental_duration']);
    }

    public function testEqualTimestampsAreReadInInsertionOrder(): void
    {
        $rentId = $this->insertHistory(self::HOLDER_ID, Action::RENT, '1234', '10:00:00');
        $this->insertHistory(self::HOLDER_ID, Action::RETURN, '2', '10:00:00', $rentId);

        $stats = $this->getHolderStats();

        $this->assertSame(1, $stats['rental_count']);
        $this->assertSame(0, $stats['total_rental_duration']);
        $this->assertSame(1, $stats['return_station']['2']);
    }

    public function testLegacyUnpairedRowsAreCountedAsBefore(): void
    {
        $this->insertHistory(self::HOLDER_ID, Action::RENT, '1234', '10:00:00');
        $this->insertHistory(self::HOLDER_ID, Action::RETURN, '2', '10:10:00');

        $stats = $this->getHolderStats();

        $this->assertSame(1, $stats['rental_count']);
        $this->assertSame(600, $stats['total_rental_duration']);
        $this->assertSame(1, $stats['return_station']['2']);
    }

    public function testTheCurrentYearIsTakenFromTheClock(): void
    {
        static::mockTime(self::YEAR . '-12-31 23:00:00');
        $stats = self::getContainer()->get(StatsRepository::class);

        $this->assertSame(0, $stats->getUserStatsForYear(self::HOLDER_ID, self::YEAR)['rental_count']);

        $this->expectException(\InvalidArgumentException::class);
        $stats->getUserStatsForYear(self::HOLDER_ID, self::YEAR + 1);
    }

    /** @return array<string, mixed> */
    private function getHolderStats(): array
    {
        return self::getContainer()->get(StatsRepository::class)->getUserStatsForYear(self::HOLDER_ID, self::YEAR);
    }

    private function insertHistory(
        int $userId,
        Action $action,
        string $parameter,
        string $time,
        ?int $pairActionId = null,
    ): int {
        $db = self::getContainer()->get(DbInterface::class);
        $db->query(
            'INSERT INTO history (userId, bikeNum, action, parameter, time, pairActionId)
             VALUES (:userId, :bikeNum, :action, :parameter, :time, :pairActionId)',
            [
                'userId' => $userId,
                'bikeNum' => self::BIKE_NUMBER,
                'action' => $action->value,
                'parameter' => $parameter,
                'time' => self::YEAR . '-06-15 ' . $time,
                'pairActionId' => $pairActionId,
            ]
        );

        return (int)$db->getLastInsertId();
    }
}
