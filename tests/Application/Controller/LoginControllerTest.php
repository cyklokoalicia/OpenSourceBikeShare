<?php

declare(strict_types=1);

namespace BikeShare\Test\Application\Controller;

use BikeShare\App\Security\UserProvider;
use BikeShare\Repository\UserSettingsRepository;
use BikeShare\Test\Application\BikeSharingWebTestCase;
use Symfony\Component\HttpFoundation\Request;

class LoginControllerTest extends BikeSharingWebTestCase
{
    private const USER_PHONE_NUMBER = '421951555555';
    private const USER_PHONE_PASSWORD = 'password';

    protected function setUp(): void
    {
        parent::setUp();
        $user = $this->client->getContainer()->get(UserProvider::class)->loadUserByIdentifier(self::USER_PHONE_NUMBER);
        $this->client->getContainer()->get(UserSettingsRepository::class)->saveLocale($user->getUserId(), 'en');
    }

    protected function tearDown(): void
    {
        $user = $this->client->getContainer()->get(UserProvider::class)->loadUserByIdentifier(self::USER_PHONE_NUMBER);
        $this->client->getContainer()->get(UserSettingsRepository::class)->saveLocale($user->getUserId(), 'en');
        parent::tearDown();
    }

    public function testLocaleSettingsOnLogin(): void
    {
        $user = $this->client->getContainer()->get(UserProvider::class)->loadUserByIdentifier(self::USER_PHONE_NUMBER);
        $this->client->request(
            Request::METHOD_POST,
            '/login',
            ['number' => self::USER_PHONE_NUMBER, 'password' => self::USER_PHONE_PASSWORD]
        );
        $this->assertSame('en', $this->client->getRequest()->getSession()->get('_locale'));

        $userSettingsRepository = $this->client->getContainer()->get(UserSettingsRepository::class);
        $userSettings = $userSettingsRepository->findByUserId($user->getUserId());
        $this->assertSame('en', $userSettings['locale']);

        $this->client->request(Request::METHOD_GET, '/switchLanguage/de');
        $this->assertSame('de', $this->client->getRequest()->getSession()->get('_locale'));

        $userSettings = $userSettingsRepository->findByUserId($user->getUserId());
        $this->assertSame('de', $userSettings['locale']);

        $this->client->request(Request::METHOD_GET, '/logout');

        $this->client->request(
            Request::METHOD_POST,
            '/login',
            ['number' => self::USER_PHONE_NUMBER, 'password' => self::USER_PHONE_PASSWORD]
        );
        $this->assertSame('de', $this->client->getRequest()->getSession()->get('_locale'));
    }

    public function testAuthenticatedUserVisitingLoginPageIsRedirectedHome(): void
    {
        $user = $this->client->getContainer()->get(UserProvider::class)
            ->loadUserByIdentifier(self::USER_PHONE_NUMBER);
        $this->client->loginUser($user);

        $this->client->request(Request::METHOD_GET, '/login');

        $this->assertResponseRedirects('/');
    }

    public function testFormsAskForAPhoneNumberWhenSmsIsOff(): void
    {
        $this->setEnvVar('SMS_CONNECTOR', 'disabled');
        // setUp has already booted a container, which keeps the env values it resolved.
        $this->client->getKernel()->shutdown();

        foreach (['/login', '/resetPassword'] as $url) {
            $this->client->request(Request::METHOD_GET, $url);

            $this->assertResponseIsSuccessful();
            $this->assertSelectorTextContains('form', 'Phone number:');
            $this->assertSelectorTextNotContains('form', 'User number:');
        }
    }
}
