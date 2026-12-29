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

/**
 * Purpose: HTTP endpoints for holding a spot and releasing it.
 * Access: Signed-in runners. Not signed in gives 401, another role 403; #[IsGranted] is
 * Symfony's [Authorize(Roles = "...")].
 * Implements: RUN-2, RUN-9
 */
#[IsGranted('ROLE_RUNNER')]
final class HoldController
{
    /**
     * Purpose: Receive the hold service.
     */
    public function __construct(private readonly HoldService $holds)
    {
    }

    /**
     * Purpose: Hold a spot in a distance for the signed-in runner.
     * Security: The account always comes from the session, never from the body.
     * Changes: As HoldService::startHold().
     * Concurrency: A repeat returns the same hold while it lasts.
     * Implements: RUN-2, RUN-3, RUN-8, SYS-2
     *
     * @param Request     $request JSON body with distanceId, an integer.
     * @param AccountUser $user    The signed-in runner.
     *
     * @return JsonResponse 201 with the new hold, 200 with the existing one, or 409 sold_out,
     *                      registration_closed or hold_exists.
     *
     * @throws NotFoundHttpException            If the distance is missing or not published.
     * @throws UnprocessableEntityHttpException If the body isn't JSON with an integer distanceId.
     */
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

    /**
     * Purpose: Give up the runner's own hold.
     * Access: Signed-in runner, own holds only; others get 404.
     * Changes: As HoldService::release().
     * Implements: RUN-9, D-16
     *
     * @param int         $id   The hold ID.
     * @param AccountUser $user The signed-in runner.
     *
     * @return Response 204, or 409 hold_not_active if the hold already ended.
     *
     * @throws NotFoundHttpException If the runner has no such hold.
     */
    #[Route('/holds/{id}', methods: ['DELETE'], requirements: ['id' => '\d{1,18}'])]
    public function release(int $id, #[CurrentUser] AccountUser $user): Response
    {
        return match ($this->holds->release($user->id, $id)) {
            ReleaseOutcome::Released => new Response(status: 204),
            ReleaseOutcome::NotActive => new JsonResponse(['error' => 'hold_not_active'], 409),
            ReleaseOutcome::NotFound => throw new NotFoundHttpException(),
        };
    }

    /**
     * Purpose: The hold as the API shows it, with the expiry in UTC.
     */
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
