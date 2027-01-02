<?php

declare(strict_types=1);

namespace BikeShare\Test\Application\Controller\Api\Bike;

use BikeShare\App\Security\UserProvider;
use BikeShare\Db\DbInterface;
use BikeShare\Enum\Action;
use BikeShare\Test\Application\BikeSharingWebTestCase;
use Symfony\Component\HttpFoundation\Request;

class BikeRentTimeTest extends BikeSharingWebTestCase
{
    private const ADMIN_PHONE_NUMBER = '421951222222';
    private const ADMIN_ID = 5;
    private const BIKE_NUMBER = 8;

    private DbInterface $db;
    private array $originalBike;
    private int $initialHistoryId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->client->getContainer()->get(DbInterface::class);
        $this->originalBike = $this->db->query(
            'SELECT currentUser, currentStand FROM bikes WHERE bikeNum = :bikeNum',
            ['bikeNum' => self::BIKE_NUMBER],
        )->fetchAssoc();
        $this->initialHistoryId = (int)$this->db->query('SELECT MAX(id) AS id FROM history')->fetchAssoc()['id'];

        $this->db->query(
            'UPDATE bikes SET currentUser = :userId, currentStand = NULL WHERE bikeNum = :bikeNum',
            ['userId' => self::ADMIN_ID, 'bikeNum' => self::BIKE_NUMBER],
        );
        $this->client->loginUser(
            $this->client->getContainer()->get(UserProvider::class)->loadUserByIdentifier(self::ADMIN_PHONE_NUMBER)
        );
    }

    protected function tearDown(): void
    {
        $this->db->query(
            'UPDATE bikes SET currentUser = :currentUser, currentStand = :currentStand WHERE bikeNum = :bikeNum',
            $this->originalBike + ['bikeNum' => self::BIKE_NUMBER],
        );
        $this->db->query('DELETE FROM history WHERE id > :id', ['id' => $this->initialHistoryId]);

        parent::tearDown();
    }

    public function testForcedRentalShowsItsOwnTime(): void
    {
        $this->addHistory(Action::RENT, '2035-03-04 05:06:00');
        $this->addHistory(Action::FORCE_RENT, '2035-07-08 09:10:00');

        $this->assertSame('08/07 09:10', $this->rentTimeInList());
        $this->assertSame('08/07 09:10', $this->rentTimeOfBike());
    }

    public function testRentedBikeWithoutARentalRecordHasNoTime(): void
    {
        $recorded = $this->db->query(
            'SELECT COUNT(*) AS number FROM history
             WHERE bikeNum = :bikeNum AND userId = :userId AND action IN (\'RENT\', \'FORCERENT\')',
            ['bikeNum' => self::BIKE_NUMBER, 'userId' => self::ADMIN_ID],
        )->fetchAssoc();
        $this->assertSame(0, (int)$recorded['number']);

        $this->assertNull($this->rentTimeInList());
        $this->assertNull($this->rentTimeOfBike());
    }

    private function addHistory(Action $action, string $time): void
    {
        $this->db->query(
            'INSERT INTO history (userId, bikeNum, time, action, parameter)
             VALUES (:userId, :bikeNum, :time, :action, :parameter)',
            [
                'userId' => self::ADMIN_ID,
                'bikeNum' => self::BIKE_NUMBER,
                'time' => $time,
                'action' => $action->value,
                'parameter' => '1234',
            ],
        );
    }

    private function rentTimeInList(): ?string
    {
        $this->client->request(Request::METHOD_GET, '/api/v1/admin/bikes');
        $this->assertResponseIsSuccessful();

        return array_column($this->decodeApiResponseData(), 'rentTime', 'bikeNum')[self::BIKE_NUMBER];
    }

    private function rentTimeOfBike(): ?string
    {
        $this->client->request(Request::METHOD_GET, '/api/v1/admin/bikes/' . self::BIKE_NUMBER);
        $this->assertResponseIsSuccessful();

        return $this->decodeApiResponseData()['rentTime'];
    }
}
