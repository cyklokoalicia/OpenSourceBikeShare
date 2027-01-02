<?php

declare(strict_types=1);

namespace BikeShare\Test\Application\Controller\Api\Bike;

use BikeShare\App\Security\UserProvider;
use BikeShare\Db\DbInterface;
use BikeShare\Mail\MailSenderInterface;
use BikeShare\Rent\BikeCodeGenerator\BikeCodeGenerator;
use BikeShare\Rent\BikeCodeGenerator\BikeCodeGeneratorInterface;
use BikeShare\Rent\Enum\RentSystemType;
use BikeShare\Rent\RentSystemFactory;
use BikeShare\Rent\RentSystemInterface;
use BikeShare\Repository\BikeRepository;
use BikeShare\Repository\HistoryRepository;
use BikeShare\Repository\StandRepository;
use BikeShare\Sms\DebugSmsSender;
use BikeShare\Test\Application\BikeSharingWebTestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The competing request is injected into a service that runs between the check of the bike and the write.
 */
class ConcurrentRentalTest extends BikeSharingWebTestCase
{
    use ClockSensitiveTrait;

    private const BIKE_NUMBER = 8;
    private const STACK_TOP_BIKE = 9;
    private const USER_PHONE_NUMBER = '421951111111';
    private const USER_ID = 4;
    private const OTHER_USER_ID = 5;
    private const STAND_NAME = 'STAND1';
    private const STAND_ID = 1;
    private const NOTE = 'Note sent with the second return';

    private DbInterface $db;
    private ?array $originalCredit;
    private int $initialHistoryId;

    protected function setUp(): void
    {
        $this->setEnvVar('CREDIT_SYSTEM_ENABLED', 'true');
        $this->setEnvVar('WATCHES_NUMBER_TOO_MANY', '9999');
        $this->setEnvVar('WATCHES_STACK', '0');
        parent::setUp();
        $this->db = $this->client->getContainer()->get(DbInterface::class);

        $this->originalCredit = $this->db->query(
            'SELECT credit FROM credit WHERE userId = :userId',
            ['userId' => self::USER_ID],
        )->fetchAssoc();
        $this->db->query(
            'REPLACE INTO credit (userId, credit) VALUES (:userId, 100)',
            ['userId' => self::USER_ID],
        );
        $this->putOnStand(self::BIKE_NUMBER);
        $this->initialHistoryId = (int)$this->db->query('SELECT MAX(id) AS id FROM history')->fetchAssoc()['id'];
    }

    protected function tearDown(): void
    {
        $this->putOnStand(self::BIKE_NUMBER);
        $this->db->query('DELETE FROM credit WHERE userId = :userId', ['userId' => self::USER_ID]);
        if ($this->originalCredit !== null) {
            $this->db->query(
                'INSERT INTO credit (userId, credit) VALUES (:userId, :credit)',
                ['userId' => self::USER_ID, 'credit' => $this->originalCredit['credit']],
            );
        }
        $this->db->query('DELETE FROM history WHERE id > :id', ['id' => $this->initialHistoryId]);
        $this->db->query('DELETE FROM notes WHERE note = :note', ['note' => self::NOTE]);

        parent::tearDown();
    }

    public function testLosingTheRaceForABikeIsReportedAndLeavesNoTrace(): void
    {
        $this->rentWhileAssigning(self::OTHER_USER_ID, '4321');

        self::assertResponseStatusCodeSame(409);
        self::assertSame('bike.rent.error.already_rented', $this->decodeJsonResponse()['code']);
        self::assertSame([], $this->newHistory());
        $bike = $this->bike();
        self::assertSame(self::OTHER_USER_ID, (int)$bike['currentUser']);
        self::assertSame(4321, (int)$bike['currentCode']);
    }

    public function testADoubleTapOnRentShowsTheBikeAsMine(): void
    {
        $this->rentWhileAssigning(self::USER_ID, '7777');

        self::assertResponseStatusCodeSame(409);
        $response = $this->decodeJsonResponse();
        self::assertSame('bike.rent.error.already_rented_by_current_user', $response['code']);
        self::assertSame('7777', $response['params']['currentCode']);
        self::assertSame([], $this->newHistory());
    }

    public function testALostRentIsNotReportedAsAStackViolation(): void
    {
        $this->setEnvVar('WATCHES_STACK', '1');
        $this->putOnStand(self::STACK_TOP_BIKE);
        self::assertSame(
            self::STACK_TOP_BIKE,
            $this->client->getContainer()->get(StandRepository::class)->findLastReturnedBikeOnStand(self::STAND_ID),
        );

        $this->rentWhileAssigning(self::OTHER_USER_ID, '4321');

        self::assertResponseStatusCodeSame(409);
        $container = $this->client->getContainer();
        self::assertSame([], $container->get(MailSenderInterface::class)->getSentMessages());
        self::assertSame([], $container->get(DebugSmsSender::class)->getSentMessages());
    }

    public function testADoubleReturnIsChargedOnce(): void
    {
        static::mockTime('-2 hours');
        self::assertFalse($this->rentSystem()->rentBike(self::USER_ID, self::BIKE_NUMBER)->isError());
        static::mockTime(false);
        $history = $this->newHistory();

        $container = $this->freshContainer();
        $container->set(
            HistoryRepository::class,
            new class ($this->db, $container->get(BikeRepository::class)) extends HistoryRepository {
                public function __construct(DbInterface $db, private readonly BikeRepository $bikeRepository)
                {
                    parent::__construct($db, new NativeClock());
                }

                public function findCurrentRentId(int $bikeNum, int $userId): ?int
                {
                    $this->bikeRepository->returnToStand($bikeNum, 2, $userId);

                    return parent::findCurrentRentId($bikeNum, $userId);
                }
            }
        );
        $this->login();
        $this->client->request('POST', '/api/v1/returns', [
            'bikeNumber' => self::BIKE_NUMBER, 'standName' => self::STAND_NAME, 'note' => self::NOTE,
        ]);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('bike.return.error.no_rented_bikes', $this->decodeJsonResponse()['code']);
        self::assertSame($history, $this->newHistory());
        $credit = $this->db->query(
            'SELECT credit FROM credit WHERE userId = :userId',
            ['userId' => self::USER_ID],
        )->fetchAssoc();
        self::assertSame(100.0, (float)$credit['credit']);
        self::assertSame([], $this->db->query(
            'SELECT noteId FROM notes WHERE note = :note',
            ['note' => self::NOTE],
        )->fetchAllAssoc());
    }

    private function rentWhileAssigning(int $winnerId, string $winnerCode): void
    {
        $container = $this->freshContainer();
        $bikes = $container->get(BikeRepository::class);
        $container->set(
            BikeCodeGenerator::class,
            new class ($bikes, self::BIKE_NUMBER, $winnerId, $winnerCode) implements BikeCodeGeneratorInterface {
                public function __construct(
                    private readonly BikeRepository $bikes,
                    private readonly int $bikeNum,
                    private readonly int $winnerId,
                    private readonly string $winnerCode,
                ) {
                }

                public function generate(): string
                {
                    $this->bikes->assignToUser($this->bikeNum, $this->winnerId, $this->winnerCode, true);

                    return '1234';
                }
            }
        );
        $this->login();
        $this->client->request('POST', '/api/v1/rentals', ['bikeNumber' => self::BIKE_NUMBER]);
    }

    private function putOnStand(int $bikeNumber): void
    {
        $result = $this->rentSystem()->returnBike(self::OTHER_USER_ID, $bikeNumber, self::STAND_NAME, '', true);
        self::assertFalse($result->isError());
    }

    private function rentSystem(): RentSystemInterface
    {
        return $this->client->getContainer()->get(RentSystemFactory::class)->getRentSystem(RentSystemType::WEB);
    }

    /**
     * A service can be replaced only before its first use, and preparing the bikes has already used them.
     */
    private function freshContainer(): ContainerInterface
    {
        $this->client->getKernel()->shutdown();
        $this->client->getKernel()->boot();

        return $this->client->getContainer();
    }

    private function login(): void
    {
        $this->client->loginUser(
            $this->client->getContainer()->get(UserProvider::class)->loadUserByIdentifier(self::USER_PHONE_NUMBER)
        );
    }

    private function bike(): array
    {
        return $this->db->query(
            'SELECT currentUser, currentCode FROM bikes WHERE bikeNum = :bikeNum',
            ['bikeNum' => self::BIKE_NUMBER],
        )->fetchAssoc();
    }

    private function newHistory(): array
    {
        return $this->db->query(
            'SELECT * FROM history WHERE id > :id ORDER BY id',
            ['id' => $this->initialHistoryId],
        )->fetchAllAssoc();
    }
}
