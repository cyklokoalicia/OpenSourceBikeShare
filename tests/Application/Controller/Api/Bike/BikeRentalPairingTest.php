<?php

declare(strict_types=1);

namespace BikeShare\Test\Application\Controller\Api\Bike;

use BikeShare\App\Security\UserProvider;
use BikeShare\Db\DbInterface;
use BikeShare\Enum\Action;
use BikeShare\Repository\HistoryRepository;
use BikeShare\Test\Application\BikeSharingWebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

class BikeRentalPairingTest extends BikeSharingWebTestCase
{
    use ClockSensitiveTrait;

    private const BIKE_NUMBER = 6;
    private const USER_PHONE_NUMBER = '421951111111';
    private const ADMIN_PHONE_NUMBER = '421951222222';
    private const STAND_NAME = 'STAND1';
    private DbInterface $db;
    private int $userId;
    private int $initialHistoryId;

    protected function setUp(): void
    {
        static::mockTime('2026-09-11 12:00:00');
        $this->setEnvVar('WATCHES_NUMBER_TOO_MANY', '9999');
        parent::setUp();
        $this->db = $this->client->getContainer()->get(DbInterface::class);
        $this->login(self::ADMIN_PHONE_NUMBER);
        $this->returnByApi(true);
        $this->initialHistoryId = (int)$this->db->query(
            'SELECT id FROM history WHERE bikeNum = :bikeNum ORDER BY id DESC LIMIT 1',
            ['bikeNum' => self::BIKE_NUMBER],
        )->fetchAssoc()['id'];
        $this->userId = $this->login(self::USER_PHONE_NUMBER);
    }

    protected function tearDown(): void
    {
        $this->db->query(
            'UPDATE bikes SET currentUser = NULL,
             currentStand = (SELECT standId FROM stands WHERE standName = :standName)
             WHERE bikeNum = :bikeNum',
            ['standName' => self::STAND_NAME, 'bikeNum' => self::BIKE_NUMBER],
        );
        $this->db->query(
            'DELETE FROM history WHERE bikeNum = :bikeNum AND id > :initialHistoryId',
            ['bikeNum' => self::BIKE_NUMBER, 'initialHistoryId' => $this->initialHistoryId],
        );
        parent::tearDown();
    }

    public function testNewCyclesAtTheSameTimeHaveSeparatePairsAndLeaveStartsUnchanged(): void
    {
        $rentIds = [];
        for ($cycle = 0; $cycle < 2; ++$cycle) {
            $this->client->request('POST', '/api/v1/rentals', ['bikeNumber' => self::BIKE_NUMBER]);
            self::assertResponseIsSuccessful();
            $start = $this->history()[$cycle * 2];
            $rentIds[] = $start['id'];
            $this->returnByApi();
            self::assertSame($start, $this->history()[$cycle * 2]);
        }
        $rows = $this->history();
        self::assertSame(['RENT', 'RETURN', 'RENT', 'RETURN'], array_column($rows, 'action'));
        self::assertSame([null, $rentIds[0], null, $rentIds[1]], array_column($rows, 'pairActionId'));
        self::assertCount(1, array_unique(array_column($rows, 'time')));
    }

    public function testAdminReturnLinksTheRidersStartAndRepeatedForceReturnStaysUnpaired(): void
    {
        $this->client->request('POST', '/api/v1/rentals', ['bikeNumber' => self::BIKE_NUMBER]);
        self::assertResponseIsSuccessful();
        $start = $this->history()[0];
        $adminId = $this->login(self::ADMIN_PHONE_NUMBER);
        $this->returnByApi(true);
        $this->returnByApi(true);
        $rows = $this->history();
        self::assertSame($start, $rows[0]);
        self::assertSame(['RENT', 'FORCERETURN', 'FORCERETURN'], array_column($rows, 'action'));
        self::assertSame([null, $start['id'], null], array_column($rows, 'pairActionId'));
        self::assertSame($this->userId, $rows[0]['userId']);
        self::assertSame($adminId, $rows[1]['userId']);
    }

    public function testOrdinaryReturnCanCloseAForcedRent(): void
    {
        $this->login(self::ADMIN_PHONE_NUMBER);
        $this->client->request('POST', '/api/v1/admin/rentals/force', ['bikeNumber' => self::BIKE_NUMBER]);
        self::assertResponseIsSuccessful();
        $this->returnByApi();
        $rows = $this->history();
        self::assertSame(['FORCERENT', 'RETURN'], array_column($rows, 'action'));
        self::assertSame([null, $rows[0]['id']], array_column($rows, 'pairActionId'));
    }

    public function testForceReturnOfParkedBikeDoesNotInventAStart(): void
    {
        $this->login(self::ADMIN_PHONE_NUMBER);
        $this->returnByApi(true);
        $rows = $this->history();
        self::assertSame(['FORCERETURN'], array_column($rows, 'action'));
        self::assertNull($rows[0]['pairActionId']);
    }

    public function testBackfilledClosingOfOlderRentDoesNotHideCurrentForcedRentAtTheSameTime(): void
    {
        $this->client->request('POST', '/api/v1/rentals', ['bikeNumber' => self::BIKE_NUMBER]);
        self::assertResponseIsSuccessful();
        $old = $this->history()[0];
        $adminId = $this->login(self::ADMIN_PHONE_NUMBER);
        $this->client->request('POST', '/api/v1/admin/rentals/force', ['bikeNumber' => self::BIKE_NUMBER]);
        self::assertResponseIsSuccessful();
        $current = $this->history()[1];
        $repository = $this->client->getContainer()->get(HistoryRepository::class);
        $repository->addItem($adminId, self::BIKE_NUMBER, Action::FORCE_RETURN, '1', (int)$old['id']);
        self::assertSame((int)$current['id'], $repository->findCurrentRentId(self::BIKE_NUMBER, $adminId));
        $this->returnByApi();
        self::assertSame($current['id'], $this->history()[3]['pairActionId']);
    }

    public function testAlreadyLinkedClosingAndUnpairedTerminalEventBlockAnotherPair(): void
    {
        $this->client->request('POST', '/api/v1/rentals', ['bikeNumber' => self::BIKE_NUMBER]);
        self::assertResponseIsSuccessful();
        $start = $this->history()[0];
        $repository = $this->client->getContainer()->get(HistoryRepository::class);
        $repository->addItem($this->userId, self::BIKE_NUMBER, Action::RETURN, '1', (int)$start['id']);
        self::assertNull($repository->findCurrentRentId(self::BIKE_NUMBER, $this->userId));
        $adminId = $this->login(self::ADMIN_PHONE_NUMBER);
        $this->client->request('POST', '/api/v1/admin/rentals/force', ['bikeNumber' => self::BIKE_NUMBER]);
        self::assertResponseIsSuccessful();
        $repository = $this->client->getContainer()->get(HistoryRepository::class);
        $repository->addItem($adminId, self::BIKE_NUMBER, Action::FORCE_RETURN, '1');
        self::assertNull($repository->findCurrentRentId(self::BIKE_NUMBER, $adminId));
    }

    public function testRevertLinksTheCancelledRentAndTheNextRentalPairsNormally(): void
    {
        $this->client->request('POST', '/api/v1/rentals', ['bikeNumber' => self::BIKE_NUMBER]);
        self::assertResponseIsSuccessful();
        $this->revertBike();
        $this->login(self::USER_PHONE_NUMBER);
        $this->client->request('POST', '/api/v1/rentals', ['bikeNumber' => self::BIKE_NUMBER]);
        self::assertResponseIsSuccessful();
        $this->returnByApi();
        $rows = $this->history();
        self::assertSame(['RENT', 'REVERT', 'RENT', 'RETURN', 'RENT', 'RETURN'], array_column($rows, 'action'));
        self::assertSame(
            [null, $rows[0]['id'], null, null, null, $rows[4]['id']],
            array_column($rows, 'pairActionId')
        );
    }

    public function testRevertLinksAForcedRent(): void
    {
        $this->login(self::ADMIN_PHONE_NUMBER);
        $this->client->request('POST', '/api/v1/admin/rentals/force', ['bikeNumber' => self::BIKE_NUMBER]);
        self::assertResponseIsSuccessful();
        $this->revertBike();
        $rows = $this->history();
        self::assertSame(['FORCERENT', 'REVERT', 'RENT', 'RETURN'], array_column($rows, 'action'));
        self::assertSame([null, $rows[0]['id'], null, null], array_column($rows, 'pairActionId'));
    }

    public function testRevertWithoutARecordedRentStaysUnlinked(): void
    {
        // A completed rental gives the revert a lock code, but it must not be linked again.
        $this->client->request('POST', '/api/v1/rentals', ['bikeNumber' => self::BIKE_NUMBER]);
        self::assertResponseIsSuccessful();
        $this->returnByApi();
        $this->db->query(
            'UPDATE bikes SET currentUser = :userId, currentStand = NULL WHERE bikeNum = :bikeNum',
            ['userId' => $this->userId, 'bikeNum' => self::BIKE_NUMBER],
        );
        $this->revertBike();
        $rows = $this->history();
        self::assertSame(['RENT', 'RETURN', 'REVERT', 'RENT', 'RETURN'], array_column($rows, 'action'));
        self::assertNull($rows[2]['pairActionId']);
    }

    private function revertBike(): void
    {
        $this->login(self::ADMIN_PHONE_NUMBER);
        $this->client->request('POST', '/api/v1/admin/reverts', ['bikeNumber' => self::BIKE_NUMBER]);
        self::assertResponseIsSuccessful();
        $response = json_decode($this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('bike.revert.success', $response['data']['code']);
    }

    private function returnByApi(bool $force = false): void
    {
        $this->client->request('POST', $force ? '/api/v1/admin/returns/force' : '/api/v1/returns', [
            'bikeNumber' => self::BIKE_NUMBER, 'standName' => self::STAND_NAME,
        ]);
        self::assertResponseIsSuccessful();
    }

    private function login(string $phone): int
    {
        $user = $this->client->getContainer()->get(UserProvider::class)->loadUserByIdentifier($phone);
        $this->client->loginUser($user);

        return $user->getUserId();
    }

    private function history(): array
    {
        return $this->db->query(
            'SELECT * FROM history WHERE bikeNum = :bikeNum AND id > :initialHistoryId ORDER BY id',
            ['bikeNum' => self::BIKE_NUMBER, 'initialHistoryId' => $this->initialHistoryId],
        )->fetchAllAssoc();
    }
}
