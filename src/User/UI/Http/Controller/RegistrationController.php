<?php

declare(strict_types=1);

namespace App\User\UI\Http\Controller;

use App\Shared\Application\Locale\LocaleResolver;
use App\Shared\Application\RateLimit\ClientRateLimit;
use App\Shared\Domain\DatabaseId;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\User\Application\Event\UserRegistered;
use App\User\Application\Registration\RegistrationEmailSuppressionLogger;
use App\User\Application\Registration\RegistrationEmailSuppressionPolicy;
use App\User\Application\Terms\TermsAcceptanceFactory;
use App\User\Domain\Entity\User;
use App\User\Infrastructure\Registration\ExistingAccountRegistrationNotifier;
use App\User\Infrastructure\Registration\RegistrationIdentityGuard;
use App\User\Infrastructure\Security\EmailVerifier;
use App\User\UI\Form\RegistrationFormType;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use SymfonyCasts\Bundle\VerifyEmail\Exception\VerifyEmailExceptionInterface;

final class RegistrationController extends AbstractController
{
    public function __construct(
        private readonly ClientRateLimit $clientRateLimit,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly EmailVerifier $emailVerifier,
        private readonly AuditContext $auditContext,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly LocaleResolver $localeResolver,
        private readonly RegistrationIdentityGuard $registrationIdentityChecker,
        private readonly RegistrationEmailSuppressionPolicy $registrationEmailSuppressionPolicy,
        private readonly RegistrationEmailSuppressionLogger $registrationEmailSuppressionLogger,
        private readonly TermsAcceptanceFactory $termsAcceptanceFactory,
        private readonly ExistingAccountRegistrationNotifier $existingAccountNotifier,
    ) {
    }

    #[Route('/register', name: 'app_register')]
    public function register(
        Request $request,
        #[Autowire(service: 'limiter.register')]
        RateLimiterFactory $registerLimiter,
    ): Response {
        if ($this->getUser() instanceof UserInterface) {
            return $this->redirectToRoute('app_default');
        }

        $form = $this->createForm(RegistrationFormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if (!$this->clientRateLimit->acceptIp($registerLimiter, 'register', $request)) {
                $this->addFlash('warning', new TranslatableMessage('flash.registration.rate_limited', domain: 'user'));

                return $this->render('@User/registration/register.html.twig', [
                    'registrationForm' => $form,
                ]);
            }

            /** @var array{username: string, email: string} $data */
            $data = $form->getData();
            $matchedSuffix = $this->registrationEmailSuppressionPolicy->matchedSuffix($data['email']);
            if (null !== $matchedSuffix) {
                $this->registrationEmailSuppressionLogger->log(
                    $data['email'],
                    $request->getClientIp(),
                    $matchedSuffix,
                );

                return $this->redirectToRoute('app_register_check_email');
            }

            $plainPassword = $form->get('plainPassword')->getData();
            if (!\is_string($plainPassword) || '' === $plainPassword) {
                throw new \LogicException('Registration form did not provide a password.');
            }

            $user = new User()
                ->setUsername($data['username'])
                ->setEmail($data['email'])
                ->setIsVerified(false)
                ->setLocale($this->localeResolver->resolve($request, null));

            // Hashed in both cases, so an existing address does not answer noticeably faster.
            $user->setPassword($this->passwordHasher->hashPassword($user, $plainPassword));

            // An address that already has an account gets the same answer as a new one (#936); its owner gets a mail.
            $existingAccount = $this->findAccountByEmail((string) $user->getEmail());
            if ($existingAccount instanceof User) {
                $this->existingAccountNotifier->notify($existingAccount);

                return $this->redirectToRoute('app_register_check_email');
            }

            $this->entityManager->persist($user);
            // The form requires the terms checkbox; store that acceptance with the account (#1564).
            $this->entityManager->persist($this->termsAcceptanceFactory->forCurrentTerms($user, $request->getLocale()));
            $this->auditContext->beginIntent(AuditEntry::INTENT_USER_REGISTERED, []);
            try {
                $this->entityManager->flush();
            } catch (UniqueConstraintViolationException) {
                // Another registration took the username or the email between the form check and the flush.
                $this->entityManager->clear();
                $existingAccount = $this->findAccountByEmail((string) $user->getEmail());
                if ($existingAccount instanceof User) {
                    $this->existingAccountNotifier->notify($existingAccount);

                    return $this->redirectToRoute('app_register_check_email');
                }

                $form->addError($this->registrationIdentityChecker->createUsernameTakenFormError());

                return $this->renderInvalidRegistrationForm($form);
            } finally {
                $this->auditContext->endIntent();
            }

            $userId = $user->getId();
            if (null !== $userId) {
                $this->eventDispatcher->dispatch(new UserRegistered($userId));
            }

            $this->emailVerifier->sendEmailConfirmation('app_verify_email', $user);

            return $this->redirectToRoute('app_register_check_email');
        }

        if ($form->isSubmitted() && !$form->isValid()) {
            return $this->renderInvalidRegistrationForm($form);
        }

        return $this->render('@User/registration/register.html.twig', [
            'registrationForm' => $form,
        ]);
    }

    #[Route('/register/check-email', name: 'app_register_check_email')]
    public function checkEmail(): Response
    {
        if ($this->getUser() instanceof UserInterface) {
            return $this->redirectToRoute('app_default');
        }

        return $this->render('@User/registration/check_email.html.twig');
    }

    #[Route('/verify/email', name: 'app_verify_email')]
    public function verifyUserEmail(
        Request $request,
    ): RedirectResponse {
        $id = DatabaseId::fromInput($request->query->get('id'));
        if (null === $id) {
            throw $this->createNotFoundException('flash.registration.verify.missing_id');
        }

        $user = $this->entityManager->getRepository(User::class)->find($id);
        if (!$user instanceof User) {
            throw $this->createNotFoundException('flash.registration.verify.user_not_found');
        }

        try {
            $this->emailVerifier->handleEmailConfirmation($request, $user);
        } catch (VerifyEmailExceptionInterface $exception) {
            $this->addFlash('danger', $exception->getReason());

            return $this->redirectToRoute('app_login');
        }

        $user->setIsVerified(true);
        $this->auditContext->beginIntent('user.email_verified', []);
        try {
            $this->entityManager->flush();
        } finally {
            $this->auditContext->endIntent();
        }

        $this->addFlash('success', new TranslatableMessage('flash.registration.verify.success', domain: 'user'));

        return $this->redirectToRoute('app_login');
    }

    /** `$email` is already normalised by User::setEmail(). */
    private function findAccountByEmail(string $email): ?User
    {
        return $this->entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
    }

    /**
     * @param FormInterface<array<string, mixed>> $form
     */
    private function renderInvalidRegistrationForm(FormInterface $form): Response
    {
        return $this->render(
            '@User/registration/register.html.twig',
            ['registrationForm' => $form],
            new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY),
        );
    }
}
