<?php

namespace App\Registration;

use App\Accounts\AccountUser;
use App\Shared\JsonRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionUtils;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_RUNNER')]
final class PaymentController
{
    public function __construct(private readonly CheckoutService $checkout)
    {
    }

    /**
     * Pays for the signed-in runner's held spot and registers the participant (RUN-4, RUN-5).
     *
     * The Idempotency-Key header is chosen by the browser, once per attempt. Sending it again
     * returns the first payment instead of charging twice (NFR-2).
     *
     * Security: The account always comes from the session, never from the body.
     *
     * The session is closed before the payment starts, so nothing after that point may use
     * it (D-37).
     *
     * @see \App\Tests\Registration\PaymentSessionTest::testSigningOutWhilePayingStaysSignedOut()
     * @see \App\Tests\Registration\PaymentSessionTest::testSigningInAgainWhilePayingKeepsTheNewSession()
     *
     * @return JsonResponse 200 when registered, 202 while the result is unknown, 402
     *                      payment_failed, or 409 refunded, hold_not_active,
     *                      already_registered, registration_in_progress or key_reused.
     *
     * @throws NotFoundHttpException            If the order is missing or someone else's.
     * @throws UnprocessableEntityHttpException If the header or the body is missing or invalid.
     */
    #[Route('/orders/{id}/payments', methods: ['POST'], requirements: ['id' => '\d{1,18}'])]
    public function pay(int $id, Request $request, #[CurrentUser] AccountUser $user): JsonResponse
    {
        JsonRequest::requireJson($request);

        // \z and not $, which would also accept a line break at the end.
        $requestKey = $request->headers->get('Idempotency-Key', '');
        $data = json_decode($request->getContent(), true);
        $participant = \is_array($data) ? ParticipantDetails::fromArray($data) : null;
        $token = $data['paymentToken'] ?? null;
        if (1 !== preg_match('/\A[A-Za-z0-9-]{16,64}\z/', $requestKey) || null === $participant || !\is_string($token) || '' === $token) {
            throw new UnprocessableEntityHttpException();
        }

        // A payment can wait seconds for the provider, and the session has a database connection
        // of its own. Closing it here also extends the sign-in by 2 hours, as on every request.
        $session = $request->getSession();
        $session->save();
        // PHP queued a session cookie when the session started, and Symfony takes it out of the
        // answer only while the session is open. Left in, this late answer would replace the
        // cookie of a newer sign-in. popSessionCookie() is internal to Symfony (D-37).
        SessionUtils::popSessionCookie($session->getName(), $session->getId());
        // Symfony would write the signed-in user to the session again with the response. If the
        // runner signed out meanwhile, that would make a new session and sign them back in. It
        // skips the write without this attribute, which is internal to Symfony (D-37).
        $request->attributes->remove('_security_firewall_run');

        $result = $this->checkout->pay($user->id, $id, $participant, $requestKey, $token);

        return match ($result->outcome) {
            PayOutcome::Confirmed => new JsonResponse(['status' => 'confirmed', 'registrationId' => $result->registrationId]),
            PayOutcome::Pending => new JsonResponse(['status' => 'pending'], 202),
            PayOutcome::Failed => new JsonResponse(['error' => 'payment_failed'], 402),
            PayOutcome::Refunded => new JsonResponse(['error' => 'refunded'], 409),
            PayOutcome::HoldNotActive => new JsonResponse(['error' => 'hold_not_active'], 409),
            PayOutcome::AlreadyRegistered => new JsonResponse(['error' => 'already_registered'], 409),
            PayOutcome::RegistrationInProgress => new JsonResponse(['error' => 'registration_in_progress'], 409),
            PayOutcome::KeyReused => new JsonResponse(['error' => 'key_reused'], 409),
            PayOutcome::NotFound => throw new NotFoundHttpException(),
        };
    }
}
