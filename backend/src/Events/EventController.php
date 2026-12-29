<?php

namespace App\Events;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The public event endpoints: anyone can browse.
 */
final class EventController
{
    public function __construct(private readonly EventCatalog $catalog)
    {
    }

    #[Route('/events', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse($this->catalog->listPublished());
    }

    /**
     * Shows one published event; a draft is a 404.
     *
     * The route accepts at most 18 digits, which always fits in an int.
     */
    #[Route('/events/{id}', methods: ['GET'], requirements: ['id' => '\d{1,18}'])]
    public function show(int $id): JsonResponse
    {
        $event = $this->catalog->findPublished($id) ?? throw new NotFoundHttpException();

        return new JsonResponse($event);
    }
}
