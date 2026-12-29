<?php

namespace App\Shared;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final class HealthController
{
    #[Route('/health', methods: ['GET'])]
    public function __invoke(Connection $db): JsonResponse
    {
        // Throws, giving a 500, if the database can't be reached.
        $db->executeQuery('SELECT 1');

        return new JsonResponse(['status' => 'ok']);
    }
}
