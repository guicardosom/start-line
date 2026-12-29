<?php

namespace App\Registration;

use App\Accounts\AccountUser;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_RUNNER')]
final class OrderController
{
    public function __construct(private readonly OrderReader $orders)
    {
    }

    /**
     * Shows the signed-in runner one of their orders; anyone else's is a 404 (NFR-10).
     */
    #[Route('/orders/{id}', methods: ['GET'], requirements: ['id' => '\d{1,18}'])]
    public function show(int $id, #[CurrentUser] AccountUser $user): JsonResponse
    {
        $order = $this->orders->findForAccount($id, $user->id) ?? throw new NotFoundHttpException();

        return new JsonResponse($order);
    }
}
