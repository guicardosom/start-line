<?php

namespace App\Registration;

use App\Accounts\AccountUser;
use App\Shared\JsonRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

// Like [Authorize(Roles = "...")]. Not signed in gives 401, another role 403.
#[IsGranted('ROLE_RUNNER')]
final class HoldController
{
    public function __construct(private readonly HoldService $holds)
    {
    }

    #[Route('/holds', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] AccountUser $user): JsonResponse
    {
        JsonRequest::requireJson($request);

        // A number too big for an int decodes as a float, so is_int() refuses it too.
        $distanceId = json_decode($request->getContent(), true)['distanceId'] ?? null;
        if (!\is_int($distanceId)) {
            throw new UnprocessableEntityHttpException();
        }

        $result = $this->holds->startHold($user->id, $distanceId);

        // "match" must cover every case, or it throws at run time.
        return match ($result->outcome) {
            HoldOutcome::Created => $this->hold($result->hold, 201),
            HoldOutcome::Existing => $this->hold($result->hold, 200),
            HoldOutcome::SoldOut => new JsonResponse(['error' => 'sold_out'], 409),
            HoldOutcome::RegistrationClosed => new JsonResponse(['error' => 'registration_closed'], 409),
            HoldOutcome::HoldExists => new JsonResponse(['error' => 'hold_exists'], 409),
            HoldOutcome::NotFound => throw new NotFoundHttpException(),
        };
    }

    #[Route('/holds/{id}', methods: ['DELETE'], requirements: ['id' => '\d{1,18}'])]
    public function release(int $id, #[CurrentUser] AccountUser $user): Response
    {
        return match ($this->holds->release($user->id, $id)) {
            ReleaseOutcome::Released => new Response(status: 204),
            ReleaseOutcome::NotActive => new JsonResponse(['error' => 'hold_not_active'], 409),
            ReleaseOutcome::NotFound => throw new NotFoundHttpException(),
        };
    }

    private function hold(HoldView $hold, int $status): JsonResponse
    {
        return new JsonResponse([
            'holdId' => $hold->holdId,
            'orderId' => $hold->orderId,
            'distanceId' => $hold->distanceId,
            'priceCents' => $hold->priceCents,
            'expiresAt' => $hold->expiresAt->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM),
        ], $status);
    }
}
