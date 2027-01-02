<?php

declare(strict_types=1);

namespace BikeShare\Test\Application\Controller\Api\Bike;

use BikeShare\App\Security\UserProvider;
use BikeShare\Db\DbInterface;
use BikeShare\Rent\Enum\RentSystemType;
use BikeShare\Rent\RentSystemFactory;
use BikeShare\Rent\RentSystemInterface;
use BikeShare\Repository\BikeRepository;
use BikeShare\Test\Application\BikeSharingWebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;

class BikeRentTimeTest extends BikeSharingWebTestCase
{
    use ClockSensitiveTrait;

    private const ADMIN_PHONE_NUMBER = '421951222222';
    private const BIKE_NUMBER = 8;
    private const STAND_NAME = 'STAND1';

    private DbInterface $db;
    private RentSystemInterface $rentSystem;
    private int $adminId;
    private int $initialHistoryId;

    protected function setUp(): void
    {
        $this->setEnvVar('FORCE_STACK', 'false');
        $this->setEnvVar('WATCHES_STACK', '0');
        parent::setUp();
        $container = $this->client->getContainer();
        $this->db = $container->get(DbInterface::class);
        $this->rentSystem = $container->get(RentSystemFactory::class)->getRentSystem(RentSystemType::WEB);
        $this->initialHistoryId = (int)$this->db->query('SELECT MAX(id) AS id FROM history')->fetchAssoc()['id'];

        $admin = $container->get(UserProvider::class)->loadUserByIdentifier(self::ADMIN_PHONE_NUMBER);
        $this->adminId = $admin->getUserId();
        $this->rentSystem->returnBike($this->adminId, self::BIKE_NUMBER, self::STAND_NAME, '', true);
        $this->client->loginUser($admin);
    }

    protected function tearDown(): void
    {
        $this->rentSystem->returnBike($this->adminId, self::BIKE_NUMBER, self::STAND_NAME, '', true);
        $this->db->query('DELETE FROM history WHERE id > :id', ['id' => $this->initialHistoryId]);

        parent::tearDown();
    }

    public function testForcedRentalShowsItsOwnTime(): void
    {
        static::mockTime('2001-03-04 05:06:00');
        $this->assertFalse($this->rentSystem->rentBike($this->adminId, self::BIKE_NUMBER)->isError());
        static::mockTime('2001-03-04 05:16:00');
        $this->assertFalse(
            $this->rentSystem->returnBike($this->adminId, self::BIKE_NUMBER, self::STAND_NAME)->isError()
        );
        static::mockTime('2001-07-08 09:10:00');
        $this->assertFalse($this->rentSystem->rentBike($this->adminId, self::BIKE_NUMBER, true)->isError());

        $this->assertSame('08/07 09:10', $this->rentTimeInList());
        $this->assertSame('08/07 09:10', $this->rentTimeOfBike());
    }

    public function testRentedBikeWithoutARentalRecordHasNoTime(): void
    {
        // The state in the middle of a rent: the bike is assigned, the history row is not written yet.
        $this->client->getContainer()->get(BikeRepository::class)
            ->assignToUser(self::BIKE_NUMBER, $this->adminId, '1234');

        $this->assertNull($this->rentTimeInList());
        $this->assertNull($this->rentTimeOfBike());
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
