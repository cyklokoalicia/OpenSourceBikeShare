<?php

declare(strict_types=1);

namespace BikeShare\Test\Application\Controller;

use BikeShare\Test\Application\BikeSharingWebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;

class LoginThrottlingTest extends BikeSharingWebTestCase
{
    private const USER_PHONE_NUMBER = '421951555555';
    private const USER_PHONE_PASSWORD = 'password';
    private const SPELLED_NUMBER = '421951111111';
    private const UNUSED_NUMBER = '421951222222';
    private const CLIENT_IP = '127.0.0.1';
    private const FORWARDED_IP = '203.0.113.7';
    private const OTHER_FORWARDED_IP = '203.0.113.8';
    private const NUMBER_LIMIT = 10;
    private const IP_LIMIT = 100;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetLimiters();
    }

    protected function tearDown(): void
    {
        // Trusted proxies are static state of Request and would leak into the following tests.
        Request::setTrustedProxies([], 0);
        $this->resetLimiters();
        parent::tearDown();
    }

    public function testTheApiBlocksANumberAfterTenFailures(): void
    {
        $this->failOnTheApi(self::USER_PHONE_NUMBER, self::NUMBER_LIMIT);

        $this->requestToken(self::USER_PHONE_NUMBER, self::USER_PHONE_PASSWORD);

        $this->assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        $this->assertResponseHeaderSame('Content-Type', 'application/problem+json');
        $this->assertResponseHasHeader('Retry-After');
        $retryAfter = (int)$this->client->getResponse()->headers->get('Retry-After');
        $this->assertGreaterThan(0, $retryAfter);
        $this->assertLessThanOrEqual(15 * 60, $retryAfter);
        $this->assertSame(
            'Too many failed login attempts, please try again later.',
            $this->decodeJsonResponse()['detail']
        );
    }

    public function testTheWebFormSharesTheLimitWithTheApi(): void
    {
        $this->failOnTheApi(self::USER_PHONE_NUMBER, self::NUMBER_LIMIT);

        $this->submitLoginForm(self::USER_PHONE_NUMBER, self::USER_PHONE_PASSWORD);

        $this->assertResponseRedirects();
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.alert-danger', 'Too many failed login attempts');
        $this->client->request(Request::METHOD_GET, '/');
        $this->assertResponseRedirects();
        $this->assertStringEndsWith('/login', (string)$this->client->getResponse()->headers->get('Location'));
    }

    public function testFailuresOnTheWebFormCountForTheApi(): void
    {
        for ($i = 0; $i < self::NUMBER_LIMIT; $i++) {
            $this->submitLoginForm(self::USER_PHONE_NUMBER, 'wrong');
        }

        $this->requestToken(self::USER_PHONE_NUMBER, self::USER_PHONE_PASSWORD);

        $this->assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
    }

    public function testDifferentSpellingsOfOneNumberShareALimit(): void
    {
        $this->failOnTheApi(self::SPELLED_NUMBER, 5);
        $this->failOnTheApi('+421 951 111 111', 5);

        $this->requestToken(self::SPELLED_NUMBER, 'wrong');

        $this->assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
    }

    public function testASuccessfulLoginClearsTheNumberLimit(): void
    {
        $this->failOnTheApi(self::USER_PHONE_NUMBER, self::NUMBER_LIMIT - 1);
        $this->requestToken(self::USER_PHONE_NUMBER, self::USER_PHONE_PASSWORD);
        $this->assertResponseIsSuccessful();

        $this->failOnTheApi(self::USER_PHONE_NUMBER, self::NUMBER_LIMIT - 1);
    }

    public function testASuccessfulLoginKeepsTheAddressLimit(): void
    {
        $this->useUpIpLimit(self::CLIENT_IP, self::IP_LIMIT - 1);
        $this->requestToken(self::USER_PHONE_NUMBER, self::USER_PHONE_PASSWORD);
        $this->assertResponseIsSuccessful();
        $this->failOnTheApi(self::UNUSED_NUMBER, 1);

        $this->requestToken(self::UNUSED_NUMBER, 'wrong');

        $this->assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
    }

    public function testAnAddressIsLimitedAcrossNumbers(): void
    {
        $this->useUpIpLimit(self::CLIENT_IP);

        $this->requestToken(self::UNUSED_NUMBER, 'wrong');

        $this->assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
    }

    public function testAForwardedAddressIsIgnoredByDefault(): void
    {
        $this->useUpIpLimit(self::CLIENT_IP);

        $this->requestToken(self::UNUSED_NUMBER, 'wrong', self::FORWARDED_IP);

        $this->assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
    }

    public function testATrustedProxyPassesTheRealAddress(): void
    {
        $this->setEnvVar('TRUSTED_PROXIES', self::CLIENT_IP);
        self::ensureKernelShutdown();
        $this->client = self::createClient();
        $this->useUpIpLimit(self::FORWARDED_IP);

        $this->requestToken(self::UNUSED_NUMBER, 'wrong', self::FORWARDED_IP);
        $this->assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);

        $this->requestToken(self::UNUSED_NUMBER, 'wrong', self::OTHER_FORWARDED_IP);
        $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    private function failOnTheApi(string $number, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->requestToken($number, 'wrong');
            $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        }
    }

    private function requestToken(string $number, string $password, ?string $forwardedFor = null): void
    {
        $this->client->jsonRequest(
            Request::METHOD_POST,
            '/api/v1/auth/token',
            ['number' => $number, 'password' => $password],
            $forwardedFor === null ? [] : ['HTTP_X_FORWARDED_FOR' => $forwardedFor]
        );
    }

    private function submitLoginForm(string $number, string $password): void
    {
        $this->client->request(Request::METHOD_POST, '/login', ['number' => $number, 'password' => $password]);
    }

    private function useUpIpLimit(string $ip, int $tokens = self::IP_LIMIT): void
    {
        $this->limiter('login_ip')->create($ip)->consume($tokens);
    }

    private function resetLimiters(): void
    {
        foreach ([self::CLIENT_IP, self::FORWARDED_IP, self::OTHER_FORWARDED_IP] as $ip) {
            $this->limiter('login_ip')->create($ip)->reset();
            foreach ([self::USER_PHONE_NUMBER, self::SPELLED_NUMBER, self::UNUSED_NUMBER] as $number) {
                $this->limiter('login_number')->create($number . '|' . $ip)->reset();
            }
        }
    }

    private function limiter(string $name): RateLimiterFactory
    {
        $limiter = $this->client->getContainer()->get('limiter.' . $name);
        $this->assertInstanceOf(RateLimiterFactory::class, $limiter);

        return $limiter;
    }
}
