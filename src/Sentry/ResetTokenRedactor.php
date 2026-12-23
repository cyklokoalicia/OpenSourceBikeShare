<?php

declare(strict_types=1);

namespace BikeShare\Sentry;

use Sentry\Event;
use Sentry\Stacktrace;

/**
 * Removes password reset tokens from an error event: in the link URL, and on their own
 * as a logged route parameter or a function argument in a stack trace.
 */
class ResetTokenRedactor
{
    private const PATTERNS = [
        '~(/resetPassword/)[^/?#\s"\']+~',
        '~^()[0-9a-f]{64}$~',
    ];

    public function __invoke(Event $event): Event
    {
        $event->setRequest($this->redact($event->getRequest()));
        $event->setTransaction($this->redact($event->getTransaction()));
        $event->setExtra($this->redact($event->getExtra()));
        $event->setTags($this->redact($event->getTags()));
        foreach ($event->getContexts() as $name => $context) {
            $event->setContext($name, $this->redact($context));
        }

        if ($event->getMessage() !== null) {
            $event->setMessage(
                $this->redact($event->getMessage()),
                $this->redact($event->getMessageParams()),
                $this->redact($event->getMessageFormatted())
            );
        }

        $this->redactStacktrace($event->getStacktrace());
        foreach ($event->getExceptions() as $exception) {
            $exception->setValue($this->redact($exception->getValue()));
            $this->redactStacktrace($exception->getStacktrace());
        }

        return $event;
    }

    private function redactStacktrace(?Stacktrace $stacktrace): void
    {
        foreach ($stacktrace?->getFrames() ?? [] as $frame) {
            $frame->setVars($this->redact($frame->getVars()));
        }
    }

    /**
     * Strings are redacted, arrays are walked, anything else is returned as is.
     */
    private function redact(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map($this->redact(...), $value);
        }

        return is_string($value) ? preg_replace(self::PATTERNS, '$1[Filtered]', $value) : $value;
    }
}
