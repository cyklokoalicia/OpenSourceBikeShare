<?php

declare(strict_types=1);

namespace BikeShare\Test\Integration\Repository;

use BikeShare\Db\DbInterface;
use BikeShare\Repository\PasswordResetRepository;
use BikeShare\Test\Integration\BikeSharingKernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

class PasswordResetRepositoryTest extends BikeSharingKernelTestCase
{
    use ClockSensitiveTrait;

    private const USER_ID = 4;
    private const EXPIRED_USER_ID = 5;
    private const PENDING_USER_ID = 6;

    protected function tearDown(): void
    {
        $repository = self::getContainer()->get(PasswordResetRepository::class);
        foreach ([self::USER_ID, self::EXPIRED_USER_ID, self::PENDING_USER_ID] as $userId) {
            $repository->deleteByUserId($userId);
        }

        parent::tearDown();
    }

    public function testATokenIsConsumedOnlyOnce(): void
    {
        $repository = self::getContainer()->get(PasswordResetRepository::class);
        $repository->save(self::USER_ID, 'token', 60);

        $this->assertFalse($repository->consume('other'), 'Another token');
        $this->assertTrue($repository->consume('token'));
        $this->assertFalse($repository->consume('token'), 'The second use');
        $this->assertNull($repository->findUserIdByToken('token'));
    }

    public function testAnExpiredTokenCannotBeConsumed(): void
    {
        $repository = self::getContainer()->get(PasswordResetRepository::class);
        $repository->save(self::USER_ID, 'token', 60);
        static::mockTime('+61 minutes');

        $this->assertFalse($repository->consume('token'));
    }

    public function testANewRequestDeletesExpiredResets(): void
    {
        $repository = self::getContainer()->get(PasswordResetRepository::class);
        $repository->save(self::EXPIRED_USER_ID, 'expired', 10);
        $repository->save(self::PENDING_USER_ID, 'pending', 60);
        static::mockTime('+11 minutes');

        $repository->save(self::USER_ID, 'token', 60);

        $rows = self::getContainer()->get(DbInterface::class)->query(
            'SELECT userId FROM passwordReset WHERE userId IN (:userId, :expired, :pending) ORDER BY userId',
            [
                'userId' => self::USER_ID,
                'expired' => self::EXPIRED_USER_ID,
                'pending' => self::PENDING_USER_ID,
            ]
        )->fetchAllAssoc();

        $this->assertEquals([self::USER_ID, self::PENDING_USER_ID], array_column($rows, 'userId'));
    }
}
