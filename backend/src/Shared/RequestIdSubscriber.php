<?php

namespace App\Shared;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Uid\Uuid;

/**
 * Gives each request an ID, returned in X-Request-Id and added to its log lines (NFR-12).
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

    /**
     * Runs $work as part of the request with this ID, so that log lines and queued emails carry
     * it. For workers, which finish what a request started.
     *
     * @template T
     *
     * @param string|null    $requestId Null if no request started the work.
     * @param \Closure(): T $work
     *
     * @return T What $work returns.
     */
    public function runAs(?string $requestId, \Closure $work): mixed
    {
        $previous = $this->requestId;
        $this->requestId = $requestId;
        try {
            return $work();
        } finally {
            // A worker is one long process, so the ID would otherwise stay for the next item.
            $this->requestId = $previous;
        }
    }

    /** @return string|null Null if there is no request, as in most console commands. */
    public function currentRequestId(): ?string
    {
        return $this->requestId;
    }
}
