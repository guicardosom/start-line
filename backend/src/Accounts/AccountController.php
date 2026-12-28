<?php

namespace App\Accounts;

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

    #[Route('/accounts', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $this->requireJson($request);

        // PHP has no request binding here: decode into an array and check each field.
        // Broken JSON gives null.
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

    // The password is checked before this runs, by json_login in security.yaml.
    // A JSON request only gets here if it succeeded.
    #[Route('/sessions', name: 'session_create', methods: ['POST'])]
    public function signIn(Request $request): Response
    {
        // json_login ignores other content types and lets them through to here.
        $this->requireJson($request);

        return new Response(status: 204);
    }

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

    private function requireJson(Request $request): void
    {
        // The same test json_login uses. It also stops plain HTML forms on other sites.
        if (!str_contains($request->getContentTypeFormat() ?? '', 'json')) {
            throw new UnprocessableEntityHttpException();
        }
    }
}
