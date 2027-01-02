<?php

namespace App\Registration;

use App\Accounts\AccountUser;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_RUNNER')]
final class RegistrationController
{
    public function __construct(private readonly RegistrationReader $registrations)
    {
    }

    /**
     * Lists the signed-in runner's registrations, newest first; never anyone else's (RUN-7, NFR-10).
     */
    #[Route('/registrations', methods: ['GET'])]
    public function list(#[CurrentUser] AccountUser $user): JsonResponse
    {
        return new JsonResponse($this->registrations->listForAccount($user->id));
    }
}
