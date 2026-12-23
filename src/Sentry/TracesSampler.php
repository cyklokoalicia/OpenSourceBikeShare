<?php

declare(strict_types=1);

namespace BikeShare\Sentry;

use Sentry\Tracing\SamplingContext;
use Symfony\Component\HttpFoundation\RequestStack;

readonly class TracesSampler
{
    public function __construct(private RequestStack $requestStack)
    {
    }

    public function __invoke(SamplingContext $context): float
    {
        $path = $this->requestStack->getMainRequest()?->getPathInfo() ?? '';
        // The URL is a secret: whoever holds it can set the account's password.
        if (str_starts_with($path, '/resetPassword/')) {
            return 0.0;
        }

        return str_starts_with($path, '/gbfs') ? 0.01 : 1.0;
    }
}
