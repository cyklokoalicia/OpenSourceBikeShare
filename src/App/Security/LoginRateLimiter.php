<?php

declare(strict_types=1);

namespace BikeShare\App\Security;

use BikeShare\Purifier\PhonePurifierInterface;
use Symfony\Component\HttpFoundation\RateLimiter\AbstractRequestRateLimiter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

/**
 * Limits failed logins of the web form and of the API token endpoint, so that both draw on one allowance.
 * The number being tried is read from the LAST_USERNAME request attribute.
 * An IPv6 client usually holds a whole /64, so it is limited by that network and not by the single address.
 */
class LoginRateLimiter extends AbstractRequestRateLimiter
{
    public function __construct(
        private readonly RateLimiterFactory $loginIpLimiter,
        private readonly RateLimiterFactory $loginNumberLimiter,
        private readonly PhonePurifierInterface $phonePurifier,
    ) {
    }

    /**
     * Keeps the address limit: otherwise one valid account would let a client try other numbers without end.
     */
    public function reset(Request $request): void
    {
        $this->createNumberLimiter($request)->reset();
    }

    protected function getLimiters(Request $request): array
    {
        return [
            $this->loginIpLimiter->create($this->getClientKey($request)),
            $this->createNumberLimiter($request),
        ];
    }

    private function createNumberLimiter(Request $request): LimiterInterface
    {
        $number = (string)$request->attributes->get(SecurityRequestAttributes::LAST_USERNAME, '');
        // Every spelling of one phone number has to share its limit. Anything else is hashed: the key is stored
        // with the limiter state, and the text can be of any length.
        $number = $this->phonePurifier->isValid($number)
            ? $this->phonePurifier->purify($number)
            : hash('sha256', $number);

        return $this->loginNumberLimiter->create($number . '|' . $this->getClientKey($request));
    }

    /**
     * The IPv4 address, or the /64 network of an IPv6 address.
     */
    private function getClientKey(Request $request): string
    {
        $address = (string)$request->getClientIp();
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $address;
        }

        $packed = (string)inet_pton($address);
        // ::ffff:a.b.c.d is an IPv4 client; by its /64 all of IPv4 would be one client.
        if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return (string)inet_ntop(substr($packed, 12));
        }

        return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
}
