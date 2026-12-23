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
            $this->loginIpLimiter->create($request->getClientIp()),
            $this->createNumberLimiter($request),
        ];
    }

    private function createNumberLimiter(Request $request): LimiterInterface
    {
        $number = (string)$request->attributes->get(SecurityRequestAttributes::LAST_USERNAME, '');
        // Every spelling of one phone number has to share its limit.
        if ($this->phonePurifier->isValid($number)) {
            $number = $this->phonePurifier->purify($number);
        }

        return $this->loginNumberLimiter->create($number . '|' . $request->getClientIp());
    }
}
