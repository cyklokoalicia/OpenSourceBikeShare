<?php

declare(strict_types=1);

namespace BikeShare\Test\Application\Controller;

use BikeShare\App\Security\UserProvider;
use BikeShare\Db\DbInterface;
use BikeShare\Repository\UserSettingsRepository;
use BikeShare\Test\Application\BikeSharingWebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

class LoginControllerTest extends BikeSharingWebTestCase
{
    private const USER_PHONE_NUMBER = '421951555555';
    private const USER_PHONE_PASSWORD = 'password';
    private const REMEMBER_ME_COOKIE = 'REMEMBERME';

    private string $originalPasswordHash;

    protected function setUp(): void
    {
        parent::setUp();
        $user = $this->client->getContainer()->get(UserProvider::class)->loadUserByIdentifier(self::USER_PHONE_NUMBER);
        $this->client->getContainer()->get(UserSettingsRepository::class)->saveLocale($user->getUserId(), 'en');
        $this->originalPasswordHash = $user->getPassword();
    }

    protected function tearDown(): void
    {
        $user = $this->client->getContainer()->get(UserProvider::class)->loadUserByIdentifier(self::USER_PHONE_NUMBER);
        $this->client->getContainer()->get(UserSettingsRepository::class)->saveLocale($user->getUserId(), 'en');
        $this->storePasswordHash($this->originalPasswordHash);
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

    public function testTheFirstLoginWithAnOldHashHolds(): void
    {
        $this->storeLegacyPasswordHash();

        $this->logInThroughTheForm(false);

        $this->assertPasswordHashIsModern();
        $this->client->request(Request::METHOD_GET, '/');
        $this->assertResponseIsSuccessful();
    }

    public function testTheFirstLoginWithAnOldHashHoldsWithRememberMe(): void
    {
        $this->storeLegacyPasswordHash();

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
            'number' => self::USER_PHONE_NUMBER,
            'password' => self::USER_PHONE_PASSWORD,
        ]);
        $checkbox = $form['_remember_me'];
        $this->assertInstanceOf(ChoiceFormField::class, $checkbox);
        $rememberMe ? $checkbox->tick() : $checkbox->untick();

        $this->client->submit($form);
        $this->assertResponseRedirects();
    }

    private function storeLegacyPasswordHash(): void
    {
        $hasher = $this->client->getContainer()->get(PasswordHasherFactoryInterface::class)
            ->getPasswordHasher('legacy_sha512');
        $this->storePasswordHash($hasher->hash(self::USER_PHONE_PASSWORD));
    }

    private function storePasswordHash(string $hash): void
    {
        $this->client->getContainer()->get(DbInterface::class)->query(
            'UPDATE users SET password = :password WHERE number = :number',
            ['password' => $hash, 'number' => self::USER_PHONE_NUMBER]
        );
    }

    private function assertPasswordHashIsModern(): void
    {
        $hash = $this->client->getContainer()->get(UserProvider::class)
            ->loadUserByIdentifier(self::USER_PHONE_NUMBER)->getPassword();
        $this->assertNotNull(password_get_info($hash)['algo']);
        $this->assertTrue(password_verify(self::USER_PHONE_PASSWORD, $hash));
    }
}
