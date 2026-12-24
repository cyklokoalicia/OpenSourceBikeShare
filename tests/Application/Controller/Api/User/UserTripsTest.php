<?php

declare(strict_types=1);

namespace BikeShare\Test\Application\Controller\Api\User;

use BikeShare\App\Security\UserProvider;
use BikeShare\Db\DbInterface;
use BikeShare\Enum\Action;
use BikeShare\Repository\StatsRepository;
use BikeShare\Test\Application\BikeSharingWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;

class UserTripsTest extends BikeSharingWebTestCase
{
    private const USER_PHONE_NUMBER = '421951111111';
    private const HOLDER_PHONE_NUMBER = '421951222222';
    private const BIKE_NUMBER = 999999;

    protected function tearDown(): void
    {
        $this->client->getContainer()->get(DbInterface::class)->query(
            'DELETE FROM history WHERE bikeNum = :bikeNum',
            ['bikeNum' => self::BIKE_NUMBER]
        );

        parent::tearDown();
    }

    public function testTripsReturnsArray(): void
    {
        $user = $this->client->getContainer()->get(UserProvider::class)->loadUserByIdentifier(self::USER_PHONE_NUMBER);
        $this->client->loginUser($user);

        $this->client->request(Request::METHOD_GET, '/api/v1/me/trips');
        $this->assertResponseIsSuccessful();
        $data = $this->decodeApiResponseData();
        $this->assertIsArray($data, 'Response data must be an array');
    }

    public function testTripsItemsHaveExpectedKeys(): void
    {
        $user = $this->client->getContainer()->get(UserProvider::class)->loadUserByIdentifier(self::USER_PHONE_NUMBER);
        $this->client->loginUser($user);

        $this->client->request(Request::METHOD_GET, '/api/v1/me/trips');
        $this->assertResponseIsSuccessful();
        $data = $this->decodeApiResponseData();
        $this->assertIsArray($data);
        if (count($data) > 0) {
            $first = $data[0];
            $this->assertArrayHasKey('rentTime', $first);
            $this->assertArrayHasKey('bikeNumber', $first);
            $this->assertArrayHasKey('returnTime', $first);
            $this->assertArrayHasKey('standName', $first);
            $this->assertArrayHasKey('fromStandName', $first);
        }
    }

    public function testTripsReturnsAtMostTen(): void
    {
        $user = $this->client->getContainer()->get(UserProvider::class)->loadUserByIdentifier(self::USER_PHONE_NUMBER);
        $this->client->loginUser($user);

        $this->client->request(Request::METHOD_GET, '/api/v1/me/trips');
        $this->assertResponseIsSuccessful();
        $data = $this->decodeApiResponseData();
        $this->assertLessThanOrEqual(10, count($data), 'API must return at most 10 trips');
    }

    public function testTripsRequiresAuthentication(): void
    {
        $this->client->request(Request::METHOD_GET, '/api/v1/me/trips');
        $this->assertResponseStatusCodeSame(401);
    }

    public function testAHandoverCompletionDoesNotEndTheNewHoldersTrip(): void
    {
        $time = $this->insertHandover();

        $trip = $this->requestTrip(self::HOLDER_PHONE_NUMBER);

        $this->assertSame($time->modify('+30 minutes')->format('Y-m-d H:i:s'), $trip['returnTime']);
        $this->assertSame('STAND2', $trip['standName']);
    }

    public function testATripClosedByAnAdminShowsItsRealEnd(): void
    {
        $time = $this->insertHandover();

        $trip = $this->requestTrip(self::USER_PHONE_NUMBER);

        $this->assertSame($time->format('Y-m-d H:i:s'), $trip['returnTime']);
        $this->assertSame('STAND1', $trip['standName']);
    }

    public function testAnUnpairedReturnEndsTheTripOnlyAfterTheHistoryIsMigrated(): void
    {
        $time = new \DateTimeImmutable('-1 day');
        $userId = $this->getUserId(self::USER_PHONE_NUMBER);
        $this->insertHistory($userId, Action::RENT, '1234', $time);
        $this->insertHistory($userId, Action::RETURN, '2', $time->modify('+10 minutes'));

        $trip = $this->requestTrip(self::USER_PHONE_NUMBER);
        $this->assertNull($trip['returnTime']);
        $this->assertNull($trip['standName']);

        $this->migrateBikeHistory();

        $trip = $this->requestTrip(self::USER_PHONE_NUMBER);
        $this->assertSame($time->modify('+10 minutes')->format('Y-m-d H:i:s'), $trip['returnTime']);
        $this->assertSame('STAND2', $trip['standName']);
    }

    public function testARentalCancelledByARevertHasNoEnd(): void
    {
        $time = new \DateTimeImmutable('-1 day');
        $userId = $this->getUserId(self::USER_PHONE_NUMBER);
        $adminId = $this->getUserId(self::HOLDER_PHONE_NUMBER);
        $this->insertHistory($userId, Action::RENT, '1234', $time);
        $this->insertHistory($adminId, Action::REVERT, '1|1234', $time->modify('+10 minutes'));
        $this->insertHistory($adminId, Action::RENT, '1234', $time->modify('+10 minutes'));
        $this->insertHistory($adminId, Action::RETURN, '1', $time->modify('+10 minutes'));
        $this->insertHistory($userId, Action::RETURN, '2', $time->modify('+1 hour'));

        $trip = $this->requestTrip(self::USER_PHONE_NUMBER);

        $this->assertNull($trip['returnTime']);
        $this->assertNull($trip['standName']);
    }

    public function testARevertAddsNoTripToTheAdminWhoMadeIt(): void
    {
        $time = new \DateTimeImmutable('-1 day');
        $userId = $this->getUserId(self::USER_PHONE_NUMBER);
        $adminId = $this->getUserId(self::HOLDER_PHONE_NUMBER);
        $adminRentId = $this->insertHistory($adminId, Action::RENT, '1111', $time->modify('-1 hour'));
        $this->insertHistory($adminId, Action::RETURN, '1', $time->modify('-30 minutes'), $adminRentId);
        $rentId = $this->insertHistory($userId, Action::RENT, '1234', $time);
        $this->insertRevert($adminId, $rentId, $time->modify('+10 minutes'));

        $trip = $this->requestTrip(self::HOLDER_PHONE_NUMBER);

        $this->assertSame($time->modify('-1 hour')->format('Y-m-d H:i:s'), $trip['rentTime']);
        $this->assertSame($time->modify('-30 minutes')->format('Y-m-d H:i:s'), $trip['returnTime']);
    }

    public function testARentalCancelledByItsOwnUserIsListedOnce(): void
    {
        $time = new \DateTimeImmutable('-1 day');
        $adminId = $this->getUserId(self::HOLDER_PHONE_NUMBER);
        $rentId = $this->insertHistory($adminId, Action::RENT, '1234', $time);
        $this->insertRevert($adminId, $rentId, $time->modify('+10 minutes'));

        $trip = $this->requestTrip(self::HOLDER_PHONE_NUMBER);

        $this->assertSame($time->format('Y-m-d H:i:s'), $trip['rentTime']);
        $this->assertNull($trip['returnTime']);
    }

    public function testTheAdminsOwnTripStaysWhenTheMigrationCompletesTheRidersRental(): void
    {
        // noon keeps every event of the scenario within one year of the statistics
        $time = new \DateTimeImmutable('yesterday 12:00');
        $handover = $time->format('Y-m-d H:i:s');
        $riderId = $this->getUserId(self::USER_PHONE_NUMBER);
        $holderId = $this->getUserId(self::HOLDER_PHONE_NUMBER);
        $stats = self::getContainer()->get(StatsRepository::class);
        $before = $stats->getUserStatsForYear($holderId, (int)$time->modify('+1 hour')->format('Y'));

        // The rider never returned the bike: the admin force-rented it and returned it an hour later.
        $riderRentId = $this->insertHistory($riderId, Action::RENT, '1234', $time->modify('-1 hour'));
        $this->client->getContainer()->get(DbInterface::class)->query(
            'UPDATE history SET standId = 1 WHERE id = :id',
            ['id' => $riderRentId]
        );
        $holderRentId = $this->insertHistory($holderId, Action::FORCE_RENT, '1234', $time);
        $this->insertHistory($holderId, Action::RETURN, '2', $time->modify('+1 hour'), $holderRentId);

        $this->migrateBikeHistory();

        $inserted = $this->client->getContainer()->get(DbInterface::class)->query(
            'SELECT userId, time FROM history WHERE pairActionId = :id AND action = :action',
            ['id' => $riderRentId, 'action' => Action::FORCE_RETURN->value]
        )->fetchAssoc();
        $this->assertSame(['userId' => $holderId, 'time' => $handover], $inserted);

        $trip = $this->requestTrip(self::HOLDER_PHONE_NUMBER);
        $this->assertSame($handover, $trip['rentTime']);
        $this->assertSame($time->modify('+1 hour')->format('Y-m-d H:i:s'), $trip['returnTime']);
        $this->assertSame('STAND2', $trip['standName']);

        $after = $stats->getUserStatsForYear($holderId, (int)$time->modify('+1 hour')->format('Y'));
        $this->assertSame($before['rental_count'] + 1, $after['rental_count']);
        $this->assertSame($before['total_rental_duration'] + 3600, $after['total_rental_duration']);
    }

    private function migrateBikeHistory(): void
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:migrate_rental_history'));
        $tester->execute(['--bike' => self::BIKE_NUMBER]);
        $tester->assertCommandIsSuccessful();
    }

    /**
     * A rider's rental ended by an admin taking the bike over, with the missing completion added afterwards.
     *
     * @return \DateTimeImmutable the moment of the handover
     */
    private function insertHandover(): \DateTimeImmutable
    {
        $time = new \DateTimeImmutable('-1 day');
        $riderId = $this->getUserId(self::USER_PHONE_NUMBER);
        $holderId = $this->getUserId(self::HOLDER_PHONE_NUMBER);

        $riderRentId = $this->insertHistory($riderId, Action::RENT, '1234', $time->modify('-1 hour'));
        $holderRentId = $this->insertHistory($holderId, Action::FORCE_RENT, '1234', $time);
        $this->insertHistory($holderId, Action::FORCE_RETURN, '1', $time, $riderRentId);
        $this->insertHistory($holderId, Action::RETURN, '2', $time->modify('+30 minutes'), $holderRentId);

        return $time;
    }

    /** The three rows AbstractRentSystem::revertBike() writes. */
    private function insertRevert(int $userId, int $cancelledRentId, \DateTimeImmutable $time): void
    {
        $this->insertHistory($userId, Action::REVERT, '1|1234', $time, $cancelledRentId);
        $this->insertHistory($userId, Action::RENT, '1234', $time);
        $this->insertHistory($userId, Action::RETURN, '1', $time);
    }

    private function insertHistory(
        int $userId,
        Action $action,
        string $parameter,
        \DateTimeImmutable $time,
        ?int $pairActionId = null,
    ): int {
        $db = $this->client->getContainer()->get(DbInterface::class);
        $db->query(
            'INSERT INTO history (userId, bikeNum, action, parameter, time, pairActionId)
             VALUES (:userId, :bikeNum, :action, :parameter, :time, :pairActionId)',
            [
                'userId' => $userId,
                'bikeNum' => self::BIKE_NUMBER,
                'action' => $action->value,
                'parameter' => $parameter,
                'time' => $time->format('Y-m-d H:i:s'),
                'pairActionId' => $pairActionId,
            ]
        );

        return (int)$db->getLastInsertId();
    }

    private function getUserId(string $phoneNumber): int
    {
        return $this->client->getContainer()->get(UserProvider::class)->loadUserByIdentifier($phoneNumber)->getUserId();
    }

    /** @return array<string, mixed> the only trip the user made on the test bike */
    private function requestTrip(string $phoneNumber): array
    {
        $user = $this->client->getContainer()->get(UserProvider::class)->loadUserByIdentifier($phoneNumber);
        $this->client->loginUser($user);

        $this->client->request(Request::METHOD_GET, '/api/v1/me/trips');
        $this->assertResponseIsSuccessful();
        $trips = array_values(array_filter(
            $this->decodeApiResponseData(),
            static fn(array $trip): bool => (int)$trip['bikeNumber'] === self::BIKE_NUMBER
        ));
        $this->assertCount(1, $trips);

        return $trips[0];
    }
}
