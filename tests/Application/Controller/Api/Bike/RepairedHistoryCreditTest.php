<?php

declare(strict_types=1);

namespace BikeShare\Test\Application\Controller\Api\Bike;

use BikeShare\App\Security\UserProvider;
use BikeShare\Credit\CreditSystemInterface;
use BikeShare\Db\DbInterface;
use BikeShare\Enum\CreditChangeType;
use BikeShare\Test\Application\BikeSharingWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;

class RepairedHistoryCreditTest extends BikeSharingWebTestCase
{
    use ClockSensitiveTrait;

    private const BIKE_NUMBER = 6;
    private const USER_PHONE_NUMBER = '421951111111';
    private const ADMIN_PHONE_NUMBER = '421951222222';
    private const STAND_NAME = 'STAND1';
    private const CREDIT = 100.0;
    private const RENTAL_FEE = 2.0;

    private int $holderId;

    protected function setUp(): void
    {
        $this->setEnvVar('CREDIT_SYSTEM_ENABLED', '1');
        $this->setEnvVar('CREDIT_SYSTEM_RENTAL_FEE', (string)self::RENTAL_FEE);
        $this->setEnvVar('WATCHES_FREE_TIME', '30');
        $this->setEnvVar('WATCHES_NUMBER_TOO_MANY', '9999');
        parent::setUp();
        static::mockTime('2026-09-11 08:00:00');
        $this->login(self::ADMIN_PHONE_NUMBER);
        $this->returnBike($this->holderId, self::BIKE_NUMBER, self::STAND_NAME, force: true);
        $this->db()->query('DELETE FROM history WHERE bikeNum = :bikeNum', ['bikeNum' => self::BIKE_NUMBER]);
        $this->returnBike($this->holderId, self::BIKE_NUMBER, self::STAND_NAME, force: true);
    }

    protected function tearDown(): void
    {
        $this->login(self::ADMIN_PHONE_NUMBER);
        $this->returnBike($this->holderId, self::BIKE_NUMBER, self::STAND_NAME, force: true);
        foreach ([self::USER_PHONE_NUMBER, self::ADMIN_PHONE_NUMBER] as $phone) {
            $this->login($phone);
            $this->setCredit(0.0);
        }
        parent::tearDown();
    }

    public function testForcedReturnInsertedForThePreviousHolderIsNotAQuickRerent(): void
    {
        static::mockTime('2026-09-11 10:00:00');
        $this->login(self::USER_PHONE_NUMBER);
        $this->setCredit(self::CREDIT);
        $this->post('/api/v1/rentals');
        static::mockTime('2026-09-11 12:00:00');
        $this->login(self::ADMIN_PHONE_NUMBER);
        $this->setCredit(self::CREDIT);
        $this->post('/api/v1/admin/rentals/force');
        $this->repair('FORCERETURN', $this->holderId);

        static::mockTime('2026-09-11 12:06:00');
        $this->returnByApi();
        self::assertSame(self::CREDIT, $this->credit());
    }

    public function testReturnInsertedForTheSameHolderIsNotAQuickRerent(): void
    {
        $this->rentAgainWithoutReturn();
        $this->repair('RETURN', $this->holderId);

        static::mockTime('2026-09-11 12:06:00');
        $this->returnByApi();
        self::assertSame(self::CREDIT, $this->credit());
    }

    public function testQuickRerentIsStillCharged(): void
    {
        static::mockTime('2026-09-11 10:00:00');
        $this->login(self::USER_PHONE_NUMBER);
        $this->setCredit(self::CREDIT);
        $this->post('/api/v1/rentals');
        static::mockTime('2026-09-11 10:01:00');
        $this->returnByApi();
        static::mockTime('2026-09-11 10:10:59');
        $this->post('/api/v1/rentals');
        static::mockTime('2026-09-11 10:17:00');
        $this->returnByApi();
        self::assertSame(self::CREDIT - self::RENTAL_FEE, $this->credit());
    }

    public function testInsertedReturnDoesNotHideARealReturnShortlyBeforeTheRental(): void
    {
        $this->rentAgainWithoutReturn();
        $this->repair('RETURN', $this->holderId);
        $this->db()->query(
            "INSERT INTO history (userId, bikeNum, time, action, parameter)
             VALUES (:userId, :bikeNum, '2026-09-11 11:55:00', 'RETURN', '1')",
            ['userId' => $this->holderId, 'bikeNum' => self::BIKE_NUMBER],
        );

        static::mockTime('2026-09-11 12:06:00');
        $this->returnByApi();
        self::assertSame(self::CREDIT - self::RENTAL_FEE, $this->credit());
    }

    /** The runtime no longer allows a second RENT of a rented bike, so its row is written directly. */
    private function rentAgainWithoutReturn(): void
    {
        static::mockTime('2026-09-11 10:00:00');
        $this->login(self::USER_PHONE_NUMBER);
        $this->setCredit(self::CREDIT);
        $this->post('/api/v1/rentals');
        $this->db()->query(
            "INSERT INTO history (userId, bikeNum, time, action, parameter, standId)
             VALUES (:userId, :bikeNum, '2026-09-11 12:00:00', 'RENT', '1234', 1)",
            ['userId' => $this->holderId, 'bikeNum' => self::BIKE_NUMBER],
        );
    }

    private function repair(string $action, int $userId): void
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:migrate_rental_history'));
        $tester->execute(['--bike' => self::BIKE_NUMBER]);
        $tester->assertCommandIsSuccessful();
        $row = $this->db()->query(
            'SELECT action, userId, time FROM history WHERE bikeNum = :bikeNum ORDER BY id DESC LIMIT 1',
            ['bikeNum' => self::BIKE_NUMBER],
        )->fetchAssoc();
        self::assertSame(['action' => $action, 'userId' => $userId, 'time' => '2026-09-11 12:00:00'], $row);
    }

    private function returnByApi(): void
    {
        $this->post('/api/v1/returns', ['standName' => self::STAND_NAME]);
    }

    private function post(string $url, array $data = []): void
    {
        $this->client->request('POST', $url, $data + ['bikeNumber' => self::BIKE_NUMBER]);
        self::assertResponseIsSuccessful();
    }

    private function login(string $phone): void
    {
        $user = $this->client->getContainer()->get(UserProvider::class)->loadUserByIdentifier($phone);
        $this->client->loginUser($user);
        $this->holderId = $user->getUserId();
    }

    private function setCredit(float $amount): void
    {
        $creditSystem = $this->client->getContainer()->get(CreditSystemInterface::class);
        $difference = $amount - $this->credit();
        if ($difference > 0) {
            $creditSystem->increaseCredit($this->holderId, $difference, CreditChangeType::CREDIT_ADD);
        } elseif ($difference < 0) {
            $creditSystem->decreaseCredit($this->holderId, -$difference, CreditChangeType::BALANCE_ADJUSTMENT);
        }
    }

    private function credit(): float
    {
        return $this->client->getContainer()->get(CreditSystemInterface::class)->getUserCredit($this->holderId);
    }

    private function db(): DbInterface
    {
        return $this->client->getContainer()->get(DbInterface::class);
    }
}
