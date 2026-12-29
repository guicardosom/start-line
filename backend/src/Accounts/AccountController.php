<?php

namespace App\Accounts;

use App\Shared\JsonRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Purpose: HTTP endpoints for creating accounts, signing in and signing out.
 * Implements: SYS-1, D-4
 */
final class AccountController
{
    private const MIN_PASSWORD_LENGTH = 12;
    private const MAX_EMAIL_LENGTH = 254;

    /**
     * Purpose: Receive the account storage, password hashers and validator.
     */
    public function __construct(
        private readonly AccountRepository $accounts,
        private readonly PasswordHasherFactoryInterface $hashers,
        private readonly ValidatorInterface $validator,
    ) {
    }

    /**
     * Purpose: Create a runner or organizer account.
     * Access: Anyone, for either role.
     * Changes: Adds one account.
     *
     * @param Request $request JSON body with email (at most 254 bytes), password (at least 12
     *                          characters) and role ("runner" or "organizer").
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
     * Purpose: Answer a successful sign-in. json_login in security.yaml checks the email and
     * password before this runs, and answers a failure itself (401 invalid_credentials,
     * 429 too_many_attempts).
     * Access: Anyone.
     * Changes: json_login starts a signed-in session under a new ID.
     * Implements: SYS-1, NFR-16, D-15
     *
     * @param Request $request JSON body with email and password.
     *
     * @return Response 204 with no body.
     *
     * @throws UnprocessableEntityHttpException If the body isn't sent as JSON.
     */
    #[Route('/sessions', name: 'session_create', methods: ['POST'])]
    public function signIn(Request $request): Response
    {
        // json_login ignores other content types and lets them through to here.
        JsonRequest::requireJson($request);

        return new Response(status: 204);
    }

    /**
     * Purpose: Sign the caller out.
     * Access: Anyone; without a session there is nothing to end.
     * Changes: Deletes the session row.
     *
     * @param Request               $request Carries the session cookie, if there is one.
     * @param TokenStorageInterface $tokens  Holds the signed-in user for this request.
     *
     * @return Response 204 with no body, whether or not the caller was signed in.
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
