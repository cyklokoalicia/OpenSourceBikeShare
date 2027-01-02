<?php

declare(strict_types=1);

namespace BikeShare\Test\Unit\App\Security;

use BikeShare\App\Security\LoginRateLimiter;
use BikeShare\Purifier\PhonePurifier;
use libphonenumber\PhoneNumberUtil;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\LimiterStateInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\RateLimiter\Storage\StorageInterface;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

class LoginRateLimiterTest extends TestCase
{
    private const NUMBER = '421951111111';
    private const NUMBER_LIMIT = 2;
    private const IP_LIMIT = 3;

    private StorageInterface $storage;
    /** @var string[] */
    private array $savedIds;
    private LoginRateLimiter $limiter;

    protected function setUp(): void
    {
        $storage = new InMemoryStorage();
        $this->savedIds = [];
        $this->storage = $this->createStub(StorageInterface::class);
        $this->storage->method('save')->willReturnCallback(
            function (LimiterStateInterface $state) use ($storage): void {
                $this->savedIds[] = $state->getId();
                $storage->save($state);
            }
        );
        $this->storage->method('fetch')->willReturnCallback($storage->fetch(...));
        $this->limiter = new LoginRateLimiter(
            $this->createFactory('login_ip', self::IP_LIMIT),
            $this->createFactory('login_number', self::NUMBER_LIMIT),
            new PhonePurifier(PhoneNumberUtil::getInstance(), ['SK']),
        );
    }

    public function testAddressesOfOneIpv6NetworkShareTheNumberLimit(): void
    {
        $this->failLogin('2001:db8:1:1::1', self::NUMBER, self::NUMBER_LIMIT);

        $this->assertSame(0, $this->remaining('2001:db8:1:1:ffff:ffff:ffff:ffff', self::NUMBER));
    }

    public function testAddressesOfOneIpv6NetworkShareTheAddressLimit(): void
    {
        foreach (['421951000001', '421951000002', '421951000003'] as $number) {
            $this->failLogin('2001:db8:1:1::1', $number);
        }

        $this->assertSame(0, $this->remaining('2001:db8:1:1:aaaa::2', self::NUMBER));
    }

    public function testAnotherIpv6NetworkHasItsOwnLimits(): void
    {
        $this->failLogin('2001:db8:1:1::1', self::NUMBER, self::IP_LIMIT);

        $this->assertSame(self::NUMBER_LIMIT, $this->remaining('2001:db8:1:2::1', self::NUMBER));
    }

    public function testNeighbouringIpv4AddressesHaveTheirOwnLimits(): void
    {
        $this->failLogin('203.0.113.7', self::NUMBER, self::IP_LIMIT);

        $this->assertSame(self::NUMBER_LIMIT, $this->remaining('203.0.113.8', self::NUMBER));
    }

    public function testAnIpv4MappedAddressCountsAsItsIpv4Address(): void
    {
        $this->failLogin('::ffff:203.0.113.7', self::NUMBER, self::NUMBER_LIMIT);

        $this->assertSame(0, $this->remaining('203.0.113.7', self::NUMBER));
        $this->assertSame(self::NUMBER_LIMIT, $this->remaining('::ffff:203.0.113.8', self::NUMBER));
    }

    public function testALongTextThatIsNoPhoneNumberIsNotStoredAsItIs(): void
    {
        $text = str_repeat('a', 100000);

        $this->failLogin('203.0.113.7', $text, self::NUMBER_LIMIT);

        $this->assertLessThan(200, max(array_map('strlen', $this->savedIds)));
        $this->assertSame(0, $this->remaining('203.0.113.7', $text));
        $this->assertSame(1, $this->remaining('203.0.113.7', $text . 'b'), 'Only the address limit is shared');
    }

    private function createFactory(string $id, int $limit): RateLimiterFactory
    {
        return new RateLimiterFactory(
            ['id' => $id, 'policy' => 'fixed_window', 'limit' => $limit, 'interval' => '15 minutes'],
            $this->storage
        );
    }

    private function failLogin(string $ip, string $number, int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->limiter->consume($this->createRequest($ip, $number));
        }
    }

    private function remaining(string $ip, string $number): int
    {
        return $this->limiter->peek($this->createRequest($ip, $number))->getRemainingTokens();
    }

    private function createRequest(string $ip, string $number): Request
    {
        $request = Request::create('/login', Request::METHOD_POST, server: ['REMOTE_ADDR' => $ip]);
        $request->attributes->set(SecurityRequestAttributes::LAST_USERNAME, $number);

        return $request;
    }
}
