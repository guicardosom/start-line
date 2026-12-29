<?php

namespace App\Events;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Purpose: HTTP endpoints for browsing events.
 * Access: Public: anyone can browse.
 * Implements: RUN-1
 */
final class EventController
{
    /**
     * Purpose: Receive the event reader.
     */
    public function __construct(private readonly EventCatalog $catalog)
    {
    }

    /**
     * Purpose: List the published events.
     *
     * @return JsonResponse 200 with the events, soonest first.
     */
    #[Route('/events', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse($this->catalog->listPublished());
    }

    /**
     * Purpose: Show one published event.
     *
     * @param int $id Event ID. The URL is text; the route accepts at most 18 digits, which always
     *                fits in an int, and anything else is a 404.
     *
     * @return JsonResponse 200 with the event and its distances.
     *
     * @throws NotFoundHttpException If the event is missing or a draft.
     */
    #[Route('/events/{id}', methods: ['GET'], requirements: ['id' => '\d{1,18}'])]
    public function show(int $id): JsonResponse
    {
        $event = $this->catalog->findPublished($id) ?? throw new NotFoundHttpException();

        return new JsonResponse($event);
    }
}
