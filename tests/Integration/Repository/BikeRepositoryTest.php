<?php

declare(strict_types=1);

namespace BikeShare\Test\Integration\Repository;

use BikeShare\Db\DbInterface;
use BikeShare\Repository\BikeRepository;
use BikeShare\Test\Integration\BikeSharingKernelTestCase;

class BikeRepositoryTest extends BikeSharingKernelTestCase
{
    private const BIKE_NUMBER = 8;
    private const USER_ID = 4;
    private const ADMIN_ID = 5;
    private const STAND_1 = 1;
    private const STAND_2 = 2;

    private DbInterface $db;
    private BikeRepository $bikeRepository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = self::getContainer()->get(DbInterface::class);
        $this->bikeRepository = self::getContainer()->get(BikeRepository::class);
        $this->bikeRepository->returnToStand(self::BIKE_NUMBER, self::STAND_1);
    }

    protected function tearDown(): void
    {
        $this->bikeRepository->returnToStand(self::BIKE_NUMBER, self::STAND_1);

        parent::tearDown();
    }

    public function testOnlyTheFirstOfTwoRidersGetsAFreeBike(): void
    {
        self::assertTrue($this->bikeRepository->assignToUser(self::BIKE_NUMBER, self::USER_ID, '1111', true));
        self::assertFalse($this->bikeRepository->assignToUser(self::BIKE_NUMBER, self::ADMIN_ID, '2222', true));

        $this->assertHolder(self::USER_ID, 1111);
    }

    public function testABikeWithUserZeroCountsAsFree(): void
    {
        // Old data: the code writes NULL.
        $this->db->query('UPDATE bikes SET currentUser = 0 WHERE bikeNum = :bikeNum', ['bikeNum' => self::BIKE_NUMBER]);

        self::assertTrue($this->bikeRepository->assignToUser(self::BIKE_NUMBER, self::USER_ID, '1111', true));
    }

    public function testAForcedAssignmentIgnoresTheHolder(): void
    {
        $this->bikeRepository->assignToUser(self::BIKE_NUMBER, self::USER_ID, '1111', true);

        self::assertTrue($this->bikeRepository->assignToUser(self::BIKE_NUMBER, self::ADMIN_ID, '2222'));

        $this->assertHolder(self::ADMIN_ID, 2222);
    }

    public function testASecondReturnChangesNothing(): void
    {
        $this->bikeRepository->assignToUser(self::BIKE_NUMBER, self::USER_ID, '1111', true);

        self::assertTrue($this->bikeRepository->returnToStand(self::BIKE_NUMBER, self::STAND_1, self::USER_ID));
        self::assertFalse($this->bikeRepository->returnToStand(self::BIKE_NUMBER, self::STAND_2, self::USER_ID));

        self::assertSame(self::STAND_1, (int)$this->bike()['currentStand']);
    }

    private function assertHolder(int $userId, int $code): void
    {
        $bike = $this->bike();
        self::assertSame($userId, (int)$bike['currentUser']);
        self::assertSame($code, (int)$bike['currentCode']);
    }

    private function bike(): array
    {
        return $this->db->query(
            'SELECT currentUser, currentStand, currentCode FROM bikes WHERE bikeNum = :bikeNum',
            ['bikeNum' => self::BIKE_NUMBER],
        )->fetchAssoc();
    }
}
