<?php

declare(strict_types=1);

namespace BikeShare\Test\Unit\Sentry;

use BikeShare\Sentry\ResetTokenRedactor;
use PHPUnit\Framework\TestCase;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\Stacktrace;

class ResetTokenRedactorTest extends TestCase
{
    private const TOKEN = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
    private const URL = 'https://bikes.example/resetPassword/' . self::TOKEN;
    private const REDACTED_URL = 'https://bikes.example/resetPassword/[Filtered]';

    public function testTokenIsRemovedFromEveryPartOfAnErrorEvent(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'url' => self::URL . '?utm=1',
            'method' => 'POST',
            'headers' => ['Referer' => [self::URL]],
        ]);
        $event->setTransaction('/resetPassword/' . self::TOKEN);
        $event->setMessage('No route found for "PUT %s"', [self::URL], 'No route found for "PUT ' . self::URL . '"');
        $event->setContext('trace', ['data' => ['http.url' => self::URL]]);
        $event->setExtra(['monolog.context' => ['route_parameters' => ['token' => self::TOKEN]]]);
        $event->setTags(['url' => self::URL]);
        $exception = new ExceptionDataBag(new \RuntimeException('Failed on ' . self::URL));
        $exception->setStacktrace($this->stacktraceWithTheTokenAsArgument());
        $event->setExceptions([$exception]);
        $event->setStacktrace($this->stacktraceWithTheTokenAsArgument());

        $event = (new ResetTokenRedactor())($event);

        $this->assertSame(
            [
                'url' => self::REDACTED_URL . '?utm=1',
                'method' => 'POST',
                'headers' => ['Referer' => [self::REDACTED_URL]],
            ],
            $event->getRequest()
        );
        $this->assertSame('/resetPassword/[Filtered]', $event->getTransaction());
        $this->assertSame('No route found for "PUT %s"', $event->getMessage());
        $this->assertSame([self::REDACTED_URL], $event->getMessageParams());
        $this->assertSame('No route found for "PUT ' . self::REDACTED_URL . '"', $event->getMessageFormatted());
        $this->assertSame(['data' => ['http.url' => self::REDACTED_URL]], $event->getContexts()['trace']);
        $this->assertSame(
            ['monolog.context' => ['route_parameters' => ['token' => '[Filtered]']]],
            $event->getExtra()
        );
        $this->assertSame(['url' => self::REDACTED_URL], $event->getTags());
        $this->assertSame('Failed on ' . self::REDACTED_URL, $event->getExceptions()[0]->getValue());
        foreach ([$event->getExceptions()[0]->getStacktrace(), $event->getStacktrace()] as $stacktrace) {
            $this->assertSame(['token' => '[Filtered]', 'userId' => 4], $stacktrace->getFrames()[0]->getVars());
        }
    }

    public function testOtherEventsAreLeftAlone(): void
    {
        $event = Event::createEvent();
        $event->setRequest(['url' => 'https://bikes.example/resetPassword', 'method' => 'GET']);
        $event->setMessage('Rent failed');

        $event = (new ResetTokenRedactor())($event);

        $this->assertSame(['url' => 'https://bikes.example/resetPassword', 'method' => 'GET'], $event->getRequest());
        $this->assertSame('Rent failed', $event->getMessage());
        $this->assertNull($event->getMessageFormatted());
        $this->assertNull($event->getTransaction());
    }

    private function stacktraceWithTheTokenAsArgument(): Stacktrace
    {
        return new Stacktrace([
            new Frame('consume', 'PasswordResetRepository.php', 1, vars: ['token' => self::TOKEN, 'userId' => 4]),
        ]);
    }
}
