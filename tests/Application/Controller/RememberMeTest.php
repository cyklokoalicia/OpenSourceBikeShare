<?php

declare(strict_types=1);

namespace BikeShare\Test\Application\Controller;

use BikeShare\Db\DbInterface;
use BikeShare\Test\Application\BikeSharingWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Request;

class RememberMeTest extends BikeSharingWebTestCase
{
    private const USER_ID = 13;
    private const USER_PHONE_NUMBER = '421951999999';
    private const USER_PASSWORD = 'password';
    private const REMEMBER_ME_COOKIE = 'REMEMBERME';
    private const PROTECTED_PAGE = '/user/profile';
    private const MINUTE = 60;
    private const DAY = 86400;
    private const WEEK = 604800;

    private string $originalPasswordHash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalPasswordHash = $this->db()->query(
            'SELECT password FROM users WHERE userId = :userId',
            ['userId' => self::USER_ID]
        )->fetchAssoc()['password'];
    }

    protected function tearDown(): void
    {
        $this->db()->query(
            'UPDATE users SET password = :password WHERE userId = :userId',
            ['password' => $this->originalPasswordHash, 'userId' => self::USER_ID]
        );
        $this->db()->query(
            'DELETE FROM remember_me_token WHERE username = :username',
            ['username' => self::USER_PHONE_NUMBER]
        );
        parent::tearDown();
    }

    public function testUserComesBackByTheCookieAgainAndAgain(): void
    {
        $cookie = $this->logIn();

        for ($visit = 1; $visit <= 3; $visit++) {
            $this->ageTokens(self::DAY);
            $renewedCookie = $this->comeBackWith($cookie);

            $this->assertResponseIsSuccessful('Visit ' . $visit);
            $this->assertNotSame($cookie->getValue(), $renewedCookie->getValue(), 'Visit ' . $visit);
            $cookie = $renewedCookie;
        }
    }

    public function testCookieNotUsedForAWeekIsRefused(): void
    {
        $cookie = $this->logIn();
        $this->ageTokens(self::DAY);
        $cookie = $this->comeBackWith($cookie);
        $this->assertResponseIsSuccessful();

        $this->ageTokens(self::WEEK + self::MINUTE);
        $this->comeBackWith($cookie);
        $this->assertResponseRedirects('/login');
    }

    public function testParallelRequestWithThePreviousCookieIsAccepted(): void
    {
        $previousCookie = $this->logIn();
        $this->ageTokens(self::DAY);
        $renewedCookie = $this->comeBackWith($previousCookie);
        $this->assertResponseIsSuccessful();

        $this->comeBackWith($previousCookie);
        $this->assertResponseIsSuccessful();

        // the late request did not spoil the renewed cookie
        $this->comeBackWith($renewedCookie);
        $this->assertResponseIsSuccessful();
    }

    public function testCookieWithAMadeUpValueIsRefused(): void
    {
        $cookie = $this->logIn();
        $this->ageTokens(self::DAY);
        $cookie = $this->comeBackWith($cookie);
        $this->assertResponseIsSuccessful();

        // the digest of the password is kept, so only the random part is wrong
        [, $digest] = explode('.', $this->tokenValue($cookie), 2);
        $madeUpValue = str_repeat('A', 44) . '.' . $digest;
        $this->comeBackWith($this->withTokenValue($cookie, $madeUpValue));
        $this->assertResponseRedirects('/login');
    }

    #[DataProvider('cookiesHeldAtLogoutProvider')]
    public function testLogoutEndsBothCookies(bool $isPreviousCookie): void
    {
        $previousCookie = $this->logIn();
        $this->ageTokens(self::DAY);
        $renewedCookie = $this->comeBackWith($previousCookie);
        $this->assertResponseIsSuccessful();

        $this->client->request(Request::METHOD_GET, '/logout');
        $this->assertResponseRedirects();
        $this->assertSame(0, $this->countTokens());

        $this->comeBackWith($isPreviousCookie ? $previousCookie : $renewedCookie);
        $this->assertResponseRedirects('/login');
    }

    public static function cookiesHeldAtLogoutProvider(): iterable
    {
        yield 'previous cookie' => [true];
        yield 'renewed cookie' => [false];
    }

    public function testPreviousCookieIsRefusedRightAfterAPasswordChange(): void
    {
        $previousCookie = $this->logIn();
        $this->ageTokens(self::DAY);
        $this->comeBackWith($previousCookie);
        $this->assertResponseIsSuccessful();
        $this->comeBackWith($previousCookie);
        $this->assertResponseIsSuccessful();

        // the password is changed on another device, so the tokens of this one stay in the table
        $this->client->getCookieJar()->clear();
        $this->logIn();
        $crawler = $this->client->request(Request::METHOD_GET, self::PROTECTED_PAGE);
        $this->client->submit($crawler->selectButton('Change Password')->form([
            'change_password_form[currentPassword]' => self::USER_PASSWORD,
            'change_password_form[plainPassword][first]' => 'new-password',
            'change_password_form[plainPassword][second]' => 'new-password',
        ]));
        $this->assertResponseRedirects(self::PROTECTED_PAGE);

        $this->comeBackWith($previousCookie);
        $this->assertResponseRedirects('/login');
    }

    private function logIn(): Cookie
    {
        $this->client->request(Request::METHOD_GET, '/login');
        $this->client->submitForm('Login', [
            'number' => self::USER_PHONE_NUMBER,
            'password' => self::USER_PASSWORD,
        ]);
        $this->assertResponseRedirects();
        $cookie = $this->client->getCookieJar()->get(self::REMEMBER_ME_COOKIE);
        $this->assertNotNull($cookie);

        return $cookie;
    }

    /**
     * Opens a protected page without a session, only with the given cookie.
     *
     * @return Cookie|null the cookie the browser holds afterwards
     */
    private function comeBackWith(Cookie $cookie): ?Cookie
    {
        $cookieJar = $this->client->getCookieJar();
        $cookieJar->clear();
        $cookieJar->set($cookie);
        $this->client->request(Request::METHOD_GET, self::PROTECTED_PAGE);

        return $cookieJar->get(self::REMEMBER_ME_COOKIE);
    }

    /**
     * The remember-me handler reads the system clock, so the stored rows are moved into the past instead.
     */
    private function ageTokens(int $seconds): void
    {
        $this->db()->query(
            'UPDATE remember_me_token SET lastUsed = lastUsed - INTERVAL :seconds SECOND WHERE username = :username',
            ['seconds' => $seconds, 'username' => self::USER_PHONE_NUMBER]
        );
    }

    private function countTokens(): int
    {
        return $this->db()->query(
            'SELECT series FROM remember_me_token WHERE username = :username',
            ['username' => self::USER_PHONE_NUMBER]
        )->rowCount();
    }

    private function tokenValue(Cookie $cookie): string
    {
        return explode(':', $cookie->getValue())[4];
    }

    private function withTokenValue(Cookie $cookie, string $tokenValue): Cookie
    {
        $parts = explode(':', $cookie->getValue());
        $parts[4] = $tokenValue;

        return new Cookie(self::REMEMBER_ME_COOKIE, implode(':', $parts), $cookie->getExpiresTime());
    }

    private function db(): DbInterface
    {
        return $this->client->getContainer()->get(DbInterface::class);
    }
}
