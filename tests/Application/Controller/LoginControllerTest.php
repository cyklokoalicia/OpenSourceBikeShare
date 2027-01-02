<?php

declare(strict_types=1);

namespace BikeShare\Test\Application\Controller;

use BikeShare\App\Security\UserProvider;
use BikeShare\Db\DbInterface;
use BikeShare\Repository\UserSettingsRepository;
use BikeShare\Test\Application\BikeSharingWebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\HttpFoundation\Request;

class LoginControllerTest extends BikeSharingWebTestCase
{
    private const USER_PHONE_NUMBER = '421951555555';
    private const USER_PHONE_PASSWORD = 'password';
    private const OLD_HASH_USER_PHONE_NUMBER = '421951101010';
    private const REMEMBER_ME_COOKIE = 'REMEMBERME';

    private string $oldPasswordHash;

    protected function setUp(): void
    {
        parent::setUp();
        $user = $this->client->getContainer()->get(UserProvider::class)->loadUserByIdentifier(self::USER_PHONE_NUMBER);
        $this->client->getContainer()->get(UserSettingsRepository::class)->saveLocale($user->getUserId(), 'en');
        $this->oldPasswordHash = $this->readOldHashUserPassword();
    }

    protected function tearDown(): void
    {
        $user = $this->client->getContainer()->get(UserProvider::class)->loadUserByIdentifier(self::USER_PHONE_NUMBER);
        $this->client->getContainer()->get(UserSettingsRepository::class)->saveLocale($user->getUserId(), 'en');
        // the login upgrades the hash, the next test needs the old one again
        $this->client->getContainer()->get(DbInterface::class)->query(
            'UPDATE users SET password = :password WHERE number = :number',
            ['password' => $this->oldPasswordHash, 'number' => self::OLD_HASH_USER_PHONE_NUMBER]
        );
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

    public function testTheFirstLoginWithAnOldHashHolds(): void
    {
        $this->logInThroughTheForm(false);

        $this->assertPasswordHashIsModern();
        $this->client->request(Request::METHOD_GET, '/');
        $this->assertResponseIsSuccessful();
    }

    public function testTheFirstLoginWithAnOldHashHoldsWithRememberMe(): void
    {
        $this->logInThroughTheForm(true);

        $this->assertPasswordHashIsModern();
        $this->client->request(Request::METHOD_GET, '/');
        $this->assertResponseIsSuccessful();

        // Session gone, only the cookie of that first login left: still signed in.
        $cookie = $this->client->getCookieJar()->get(self::REMEMBER_ME_COOKIE);
        $this->assertNotNull($cookie);
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($cookie);
        $this->client->request(Request::METHOD_GET, '/');
        $this->assertResponseIsSuccessful();
    }

    private function logInThroughTheForm(bool $rememberMe): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/login');
        $form = $crawler->selectButton('Login')->form([
            'number' => self::OLD_HASH_USER_PHONE_NUMBER,
            'password' => self::USER_PHONE_PASSWORD,
        ]);
        $checkbox = $form['_remember_me'];
        $this->assertInstanceOf(ChoiceFormField::class, $checkbox);
        $rememberMe ? $checkbox->tick() : $checkbox->untick();

        $this->client->submit($form);
        $this->assertResponseRedirects();
    }

    private function assertPasswordHashIsModern(): void
    {
        $hash = $this->readOldHashUserPassword();
        $this->assertNotNull(password_get_info($hash)['algo']);
        $this->assertTrue(password_verify(self::USER_PHONE_PASSWORD, $hash));
    }

    private function readOldHashUserPassword(): string
    {
        return $this->client->getContainer()->get(UserProvider::class)
            ->loadUserByIdentifier(self::OLD_HASH_USER_PHONE_NUMBER)->getPassword();
    }
}
