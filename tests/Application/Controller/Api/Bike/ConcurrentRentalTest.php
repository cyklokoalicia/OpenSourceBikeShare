<?php

declare(strict_types=1);

namespace BikeShare\Test\Application\Controller\Api\Bike;

use BikeShare\App\Security\UserProvider;
use BikeShare\Db\DbInterface;
use BikeShare\Mail\MailSenderInterface;
use BikeShare\Rent\BikeCodeGenerator\BikeCodeGenerator;
use BikeShare\Rent\BikeCodeGenerator\BikeCodeGeneratorInterface;
use BikeShare\Repository\HistoryRepository;
use BikeShare\Repository\StandRepository;
use BikeShare\Sms\DebugSmsSender;
use BikeShare\Test\Application\BikeSharingWebTestCase;
use Symfony\Component\Clock\NativeClock;

/**
 * The competing request is injected into a service that runs between the check of the bike and the write.
 */
class ConcurrentRentalTest extends BikeSharingWebTestCase
{
    private const BIKE_NUMBER = 8;
    private const STACK_TOP_BIKE = 9;
    private const USER_PHONE_NUMBER = '421951111111';
    private const USER_ID = 4;
    private const OTHER_USER_ID = 5;
    private const STAND_NAME = 'STAND1';
    private const STAND_ID = 1;
    private const NOTE = 'Note sent with the second return';

    private DbInterface $db;
    private array $originalBike;
    private ?array $originalCredit;
    private int $initialHistoryId;

    protected function setUp(): void
    {
        $this->setEnvVar('CREDIT_SYSTEM_ENABLED', 'true');
        $this->setEnvVar('WATCHES_NUMBER_TOO_MANY', '9999');
        $this->setEnvVar('WATCHES_STACK', '0');
        parent::setUp();
        $this->db = $this->client->getContainer()->get(DbInterface::class);

        $this->originalBike = $this->bike();
        $this->originalCredit = $this->db->query(
            'SELECT credit FROM credit WHERE userId = :userId',
            ['userId' => self::USER_ID],
        )->fetchAssoc();
        $this->initialHistoryId = (int)$this->db->query('SELECT MAX(id) AS id FROM history')->fetchAssoc()['id'];

        $this->db->query(
            'REPLACE INTO credit (userId, credit) VALUES (:userId, 100)',
            ['userId' => self::USER_ID],
        );
        $this->db->query(
            'UPDATE bikes SET currentUser = NULL, currentStand = :standId, currentCode = 1111
             WHERE bikeNum = :bikeNum',
            ['standId' => self::STAND_ID, 'bikeNum' => self::BIKE_NUMBER],
        );
    }

    protected function tearDown(): void
    {
        $this->restoreBike(self::BIKE_NUMBER, $this->originalBike);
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
        $originalTopBike = $this->bike(self::STACK_TOP_BIKE);
        try {
            $this->putOnTopOfTheStack(self::STACK_TOP_BIKE);

            $this->rentWhileAssigning(self::OTHER_USER_ID, '4321');

            self::assertResponseStatusCodeSame(409);
            $container = $this->client->getContainer();
            self::assertSame([], $container->get(MailSenderInterface::class)->getSentMessages());
            self::assertSame([], $container->get(DebugSmsSender::class)->getSentMessages());
        } finally {
            $this->restoreBike(self::STACK_TOP_BIKE, $originalTopBike);
        }
    }

    public function testADoubleReturnIsChargedOnce(): void
    {
        $this->db->query(
            'UPDATE bikes SET currentUser = :userId, currentStand = NULL WHERE bikeNum = :bikeNum',
            ['userId' => self::USER_ID, 'bikeNum' => self::BIKE_NUMBER],
        );
        $this->db->query(
            "INSERT INTO history (userId, bikeNum, action, parameter, time)
             VALUES (:userId, :bikeNum, 'RENT', '1111', :time)",
            [
                'userId' => self::USER_ID,
                'bikeNum' => self::BIKE_NUMBER,
                'time' => (new \DateTimeImmutable('-2 hours'))->format('Y-m-d H:i:s'),
            ],
        );
        $history = $this->newHistory();

        $this->client->getContainer()->set(
            HistoryRepository::class,
            new class ($this->db, new NativeClock()) extends HistoryRepository {
                public function __construct(private readonly DbInterface $connection, NativeClock $clock)
                {
                    parent::__construct($connection, $clock);
                }

                public function findCurrentRentId(int $bikeNum, int $userId): ?int
                {
                    $this->connection->query(
                        'UPDATE bikes SET currentUser = NULL, currentStand = 2 WHERE bikeNum = :bikeNum',
                        ['bikeNum' => $bikeNum],
                    );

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
        $this->client->getContainer()->set(
            BikeCodeGenerator::class,
            new class ($this->db, self::BIKE_NUMBER, $winnerId, $winnerCode) implements BikeCodeGeneratorInterface {
                public function __construct(
                    private readonly DbInterface $db,
                    private readonly int $bikeNum,
                    private readonly int $winnerId,
                    private readonly string $winnerCode,
                ) {
                }

                public function generate(): string
                {
                    $this->db->query(
                        'UPDATE bikes SET currentUser = :userId, currentCode = :code, currentStand = NULL
                         WHERE bikeNum = :bikeNum',
                        ['userId' => $this->winnerId, 'code' => $this->winnerCode, 'bikeNum' => $this->bikeNum],
                    );

                    return '1234';
                }
            }
        );
        $this->login();
        $this->client->request('POST', '/api/v1/rentals', ['bikeNumber' => self::BIKE_NUMBER]);
    }

    private function putOnTopOfTheStack(int $bikeNumber): void
    {
        $this->db->query(
            'UPDATE bikes SET currentUser = NULL, currentStand = :standId WHERE bikeNum = :bikeNum',
            ['standId' => self::STAND_ID, 'bikeNum' => $bikeNumber],
        );
        $this->db->query(
            "INSERT INTO history (userId, bikeNum, action, parameter, time)
             VALUES (:userId, :bikeNum, 'FORCERETURN', :standId, :time)",
            [
                'userId' => self::OTHER_USER_ID,
                'bikeNum' => $bikeNumber,
                'standId' => self::STAND_ID,
                'time' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ],
        );
        self::assertSame(
            $bikeNumber,
            $this->client->getContainer()->get(StandRepository::class)->findLastReturnedBikeOnStand(self::STAND_ID),
        );
    }

    private function restoreBike(int $bikeNumber, array $bike): void
    {
        $this->db->query(
            'UPDATE bikes SET currentUser = :currentUser, currentStand = :currentStand, currentCode = :currentCode
             WHERE bikeNum = :bikeNum',
            $bike + ['bikeNum' => $bikeNumber],
        );
    }

    private function login(): void
    {
        $this->client->loginUser(
            $this->client->getContainer()->get(UserProvider::class)->loadUserByIdentifier(self::USER_PHONE_NUMBER)
        );
    }

    private function bike(int $bikeNumber = self::BIKE_NUMBER): array
    {
        return $this->db->query(
            'SELECT currentUser, currentStand, currentCode FROM bikes WHERE bikeNum = :bikeNum',
            ['bikeNum' => $bikeNumber],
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
