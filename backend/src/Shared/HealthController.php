<?php

namespace App\Shared;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Purpose: Health check for the app and its database.
 */
final class HealthController
{
    /**
     * Purpose: Report whether the app can reach the database.
     * Access: Anyone.
     *
     * @param Connection $db Passed in by Symfony: controller methods can receive services.
     *
     * @return JsonResponse 200 {"status": "ok"}. If the database can't be reached the query
     *                      throws, which gives a 500.
     */
    #[Route('/health', methods: ['GET'])]
    public function __invoke(Connection $db): JsonResponse
    {
        // Throws, giving a 500, if the database can't be reached.
        $db->executeQuery('SELECT 1');

        return new JsonResponse(['status' => 'ok']);
    }
}
