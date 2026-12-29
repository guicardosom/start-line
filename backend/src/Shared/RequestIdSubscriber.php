<?php

namespace App\Shared;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Uid\Uuid;

/**
 * Purpose: Gives each request an ID, returned in X-Request-Id and added to its log lines.
 * Implements: NFR-12
 */
final class RequestIdSubscriber implements EventSubscriberInterface
{
    private ?string $requestId = null;

    public static function getSubscribedEvents(): array
    {
        return [
            // A high priority runs before routing, so routing's logs have the ID too.
            KernelEvents::REQUEST => ['onRequest', 4096],
            KernelEvents::RESPONSE => 'onResponse',
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        // Symfony can make internal "sub-requests", for example to render an error.
        if ($event->isMainRequest()) {
            $this->requestId = Uuid::v4()->toRfc4122();
        }
    }

    public function onResponse(ResponseEvent $event): void
    {
        if ($event->isMainRequest() && null !== $this->requestId) {
            $event->getResponse()->headers->set('X-Request-Id', $this->requestId);
        }
    }

    /** @return string|null Null if no request has started, as in console commands. */
    public function currentRequestId(): ?string
    {
        return $this->requestId;
    }
}
