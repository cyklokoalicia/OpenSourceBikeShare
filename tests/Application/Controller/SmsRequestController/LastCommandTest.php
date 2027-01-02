<?php

declare(strict_types=1);

namespace BikeShare\Test\Application\Controller\SmsRequestController;

use BikeShare\Db\DbInterface;
use BikeShare\Rent\Enum\RentSystemType;
use BikeShare\Rent\RentSystemFactory;
use BikeShare\Repository\UserRepository;
use BikeShare\Sms\DebugSmsSender;
use BikeShare\Test\Application\BikeSharingWebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Translation\TranslatableMessage;

class LastCommandTest extends BikeSharingWebTestCase
{
    private const ADMIN_PHONE_NUMBER = '421951222222';
    private const BIKE_NUMBER = 1;

    public function testLastCommand(): void
    {
        $admin = $this->client->getContainer()->get(UserRepository::class)
            ->findItemByPhoneNumber(self::ADMIN_PHONE_NUMBER);
        $rentSystem = $this->client->getContainer()->get(RentSystemFactory::class)
            ->getRentSystem(RentSystemType::SMS);
        $rentSystem->returnBike($admin['userId'], self::BIKE_NUMBER, 'STAND1', '', true);
        $rentSystem->rentBike($admin['userId'], self::BIKE_NUMBER);
        $code = $this->client->getContainer()->get(DbInterface::class)->query(
            'SELECT parameter FROM history WHERE bikeNum = :bikeNum ORDER BY id DESC LIMIT 1',
            ['bikeNum' => self::BIKE_NUMBER],
        )->fetchAssoc()['parameter'];
        $rentSystem->returnBike($admin['userId'], self::BIKE_NUMBER, 'STAND1');
        $this->client->getContainer()->get(DebugSmsSender::class)->reset();

        // A PHP warning does not fail the run by itself, so collect the warnings of the request.
        $warnings = [];
        set_error_handler(
            static function (int $level, string $message) use (&$warnings): bool {
                $warnings[] = $message;

                return true;
            },
            E_WARNING
        );
        try {
            $this->client->request(
                Request::METHOD_GET,
                '/receive.php',
                [
                    'number' => self::ADMIN_PHONE_NUMBER,
                    'message' => 'LAST ' . self::BIKE_NUMBER,
                    'uuid' => md5((string)microtime(true)),
                    'time' => time(),
                ]
            );
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $warnings);
        $this->assertResponseIsSuccessful();
        $this->assertSame('', $this->client->getResponse()->getContent());

        $smsSender = $this->client->getContainer()->get(DebugSmsSender::class);

        $this->assertCount(1, $smsSender->getSentMessages(), 'Invalid number of sent messages');
        $sentMessage = $smsSender->getSentMessages()[0];

        $this->assertSame(self::ADMIN_PHONE_NUMBER, $sentMessage['number'], 'Invalid response sms number');
        $this->assertInstanceOf(TranslatableMessage::class, $sentMessage['message']);
        $this->assertSame('command.last.message', $sentMessage['message']->getMessage());
        $params = $sentMessage['message']->getParameters();
        $this->assertSame(self::BIKE_NUMBER, $params['bikeNumber']);
        $this->assertStringStartsWith(
            'STAND1,' . $admin['userName'] . '(' . str_pad((string)$code, 4, '0', STR_PAD_LEFT) . ')',
            $params['history']
        );
    }
}
