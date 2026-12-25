<?php

declare(strict_types=1);

namespace BikeShare\Test\Application\Controller\Api\Bike;

use BikeShare\App\Security\UserProvider;
use BikeShare\Db\DbInterface;
use BikeShare\Test\Application\BikeSharingWebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The stand status is enforced even with both stack checks off.
 */
class RentFromClosedStandTest extends BikeSharingWebTestCase
{
    private const BIKE_NUMBER = 12;
    private const USER_PHONE_NUMBER = '421951111111';
    private const ADMIN_PHONE_NUMBER = '421951222222';
    private const SERVICE_STAND_ID = 6;
    private const INACTIVE_STAND_ID = 8;

    private DbInterface $db;
    private array $originalBike;
    private int $initialHistoryId;

    protected function setUp(): void
    {
        $this->setEnvVar('WATCHES_STACK', '0');
        $this->setEnvVar('FORCE_STACK', '0');
        $this->setEnvVar('WATCHES_NUMBER_TOO_MANY', '9999');
        parent::setUp();
        $this->db = $this->client->getContainer()->get(DbInterface::class);

        $this->originalBike = $this->db->query(
            'SELECT currentUser, currentStand, currentCode FROM bikes WHERE bikeNum = :bikeNum',
            ['bikeNum' => self::BIKE_NUMBER],
        )->fetchAssoc();
        $this->initialHistoryId = (int)$this->db->query('SELECT MAX(id) AS id FROM history')->fetchAssoc()['id'];
    }

    protected function tearDown(): void
    {
        $this->db->query(
            'UPDATE bikes SET currentUser = :currentUser, currentStand = :currentStand, currentCode = :currentCode
             WHERE bikeNum = :bikeNum',
            $this->originalBike + ['bikeNum' => self::BIKE_NUMBER],
        );
        $this->db->query('DELETE FROM history WHERE id > :id', ['id' => $this->initialHistoryId]);

        parent::tearDown();
    }

    public function testARiderCannotRentFromAnInactiveStand(): void
    {
        $this->putBikeOnStand(self::INACTIVE_STAND_ID);

        $this->rent(self::USER_PHONE_NUMBER, '/api/v1/rentals');

        $this->assertResponseStatusCodeSame(409);
        $this->assertSame('bike.rent.error.inactive_stand', $this->decodeJsonResponse()['code']);
    }

    public function testARiderCannotRentFromAServiceStand(): void
    {
        $this->putBikeOnStand(self::SERVICE_STAND_ID);

        $this->rent(self::USER_PHONE_NUMBER, '/api/v1/rentals');

        $this->assertResponseStatusCodeSame(409);
        $this->assertSame('bike.rent.error.service_stand', $this->decodeJsonResponse()['code']);
    }

    public function testAnAdminCanRentFromAServiceStand(): void
    {
        $this->putBikeOnStand(self::SERVICE_STAND_ID);

        $this->rent(self::ADMIN_PHONE_NUMBER, '/api/v1/rentals');

        $this->assertResponseIsSuccessful();
        $this->assertSame('bike.rent.success', $this->decodeApiResponseData()['code']);
    }

    public function testAForcedRentIgnoresTheStandStatus(): void
    {
        $this->putBikeOnStand(self::INACTIVE_STAND_ID);

        $this->rent(self::ADMIN_PHONE_NUMBER, '/api/v1/admin/rentals/force');

        $this->assertResponseIsSuccessful();
        $this->assertSame('bike.rent.success', $this->decodeApiResponseData()['code']);
    }

    private function putBikeOnStand(int $standId): void
    {
        $this->db->query(
            'UPDATE bikes SET currentUser = NULL, currentStand = :standId WHERE bikeNum = :bikeNum',
            ['standId' => $standId, 'bikeNum' => self::BIKE_NUMBER],
        );
    }

    private function rent(string $phoneNumber, string $uri): void
    {
        $user = $this->client->getContainer()->get(UserProvider::class)->loadUserByIdentifier($phoneNumber);
        $this->client->loginUser($user);
        $this->client->request(Request::METHOD_POST, $uri, ['bikeNumber' => self::BIKE_NUMBER]);
    }
}
