<?php

namespace App\Registration;

use App\Accounts\AccountUser;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Purpose: HTTP endpoint for reading an order.
 * Access: Signed-in runners.
 */
#[IsGranted('ROLE_RUNNER')]
final class OrderController
{
    /**
     * Purpose: Receive the order reader.
     */
    public function __construct(private readonly OrderReader $orders)
    {
    }

    /**
     * Purpose: Show one order and its hold.
     * Access: Signed-in runner, own orders only; others get 404.
     * Implements: NFR-10
     *
     * @param int         $id   The order ID.
     * @param AccountUser $user The signed-in runner.
     *
     * @return JsonResponse 200 with the order.
     *
     * @throws NotFoundHttpException If the runner has no such order.
     */
    #[Route('/orders/{id}', methods: ['GET'], requirements: ['id' => '\d{1,18}'])]
    public function show(int $id, #[CurrentUser] AccountUser $user): JsonResponse
    {
        $order = $this->orders->findForAccount($id, $user->id) ?? throw new NotFoundHttpException();

        return new JsonResponse($order);
    }
}
