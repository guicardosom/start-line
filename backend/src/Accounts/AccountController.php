<?php

namespace App\Accounts;

use App\Shared\JsonRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class AccountController
{
    private const MIN_PASSWORD_LENGTH = 12;
    private const MAX_EMAIL_LENGTH = 254;

    public function __construct(
        private readonly AccountRepository $accounts,
        private readonly PasswordHasherFactoryInterface $hashers,
        private readonly ValidatorInterface $validator,
    ) {
    }

    /**
     * Creates a runner or organizer account. Anyone may, for either role.
     *
     * @return JsonResponse 201 with id, email and role, or 409 email_taken (ignoring case).
     *
     * @throws UnprocessableEntityHttpException If the body isn't JSON, or a field is missing or invalid.
     */
    #[Route('/accounts', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        JsonRequest::requireJson($request);

        // Symfony can map a body onto an object (#[MapRequestPayload]); we check the three
        // fields by hand instead. json_decode() returns null for broken JSON, it doesn't throw.
        $data = json_decode($request->getContent(), true);
        $email = $data['email'] ?? null;
        $password = $data['password'] ?? null;
        $role = $data['role'] ?? null;

        if (!\is_string($email)
            || \strlen($email) > self::MAX_EMAIL_LENGTH
            || \count($this->validator->validate($email, new Email())) > 0
            // The validator accepts an empty value, so that is checked separately.
            || '' === $email
            || !$this->mailerAccepts($email)
            || !\is_string($password)
            || mb_strlen($password) < self::MIN_PASSWORD_LENGTH
            // Longer than this and the hasher throws.
            || \strlen($password) > PasswordHasherInterface::MAX_PASSWORD_LENGTH
            || !\in_array($role, ['runner', 'organizer'], true)
        ) {
            throw new UnprocessableEntityHttpException();
        }

        $hash = $this->hashers->getPasswordHasher(AccountUser::class)->hash($password);
        $id = $this->accounts->create($email, $hash, $role);

        if (null === $id) {
            return new JsonResponse(['error' => 'email_taken'], 409);
        }

        return new JsonResponse(['id' => $id, 'email' => $email, 'role' => $role], 201);
    }

    /**
     * The validator lets through some addresses that the mailer rejects, such as one with two dots
     * in a row. Confirmations to those could never be sent.
     */
    private function mailerAccepts(string $email): bool
    {
        try {
            new Address($email);

            return true;
        } catch (RfcComplianceException) {
            return false;
        }
    }

    /**
     * Answers a successful sign-in (SYS-1, NFR-16, D-15).
     *
     * json_login in security.yaml checks the email and password before this runs, and answers a
     * failure itself: 401 invalid_credentials or 429 too_many_attempts.
     */
    #[Route('/sessions', name: 'session_create', methods: ['POST'])]
    public function signIn(Request $request): Response
    {
        // json_login ignores other content types and lets them through to here.
        JsonRequest::requireJson($request);

        return new Response(status: 204);
    }

    /**
     * Deletes the session. Answers 204 whether or not the caller was signed in.
     */
    #[Route('/sessions', methods: ['DELETE'])]
    public function signOut(Request $request, TokenStorageInterface $tokens): Response
    {
        if ($request->hasPreviousSession()) {
            $session = $request->getSession();
            // Start it first: nothing has read the session yet on this request, and
            // PHP ignores "destroy" for a session that isn't started. The row would
            // stay, and the old cookie would still work.
            $session->start();
            // Deletes the session row.
            $session->invalidate();
        }
        $tokens->setToken(null);

        return new Response(status: 204);
    }
}
