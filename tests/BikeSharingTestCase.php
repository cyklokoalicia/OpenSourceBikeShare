<?php

declare(strict_types=1);

namespace BikeShare\Test;

use BikeShare\Rent\DTO\RentSystemResult;
use BikeShare\Rent\Enum\RentSystemType;
use BikeShare\Rent\RentSystemFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Rents and returns that prepare or restore a test. They must succeed: a test that expects a refusal
 * calls the rent system itself.
 */
abstract class BikeSharingTestCase extends WebTestCase
{
    protected function rentBike(int $userId, int $bikeNumber, bool $force = false): RentSystemResult
    {
        $result = static::getContainer()->get(RentSystemFactory::class)->getRentSystem(RentSystemType::WEB)
            ->rentBike($userId, $bikeNumber, $force);
        self::assertFalse($result->isError(), sprintf('Bike %d not rented: %s', $bikeNumber, $result->getCode()));

        return $result;
    }

    protected function returnBike(
        int $userId,
        int $bikeNumber,
        string $standName,
        ?string $note = null,
        bool $force = false
    ): RentSystemResult {
        $result = static::getContainer()->get(RentSystemFactory::class)->getRentSystem(RentSystemType::WEB)
            ->returnBike($userId, $bikeNumber, $standName, $note, $force);
        self::assertFalse($result->isError(), sprintf('Bike %d not returned: %s', $bikeNumber, $result->getCode()));

        return $result;
    }
}
