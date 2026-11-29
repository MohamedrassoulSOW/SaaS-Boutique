<?php

namespace App\Controller;

use App\Entity\Merchant;
use App\Entity\Shop;
use App\Entity\Subscription;
use App\Entity\User;
use App\Form\PublicMerchantRegistrationType;
use App\Form\ResetPasswordRequestType;
use App\Form\ResetPasswordType;
use App\Repository\UserRepository;
use App\Service\ActivityLogger;
use App\Service\AppMailer;
use App\Service\PasswordResetMailer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

class SecurityController extends AbstractController
{
    private string $appSecret;

    public function __construct(
        #[Autowire('%env(APP_SECRET)%')]
        string $appSecret,
    ) {
        $this->appSecret = $appSecret;
    }

    #[Route('/login', name: 'app_login')]
    public function login(AuthenticationUtils $authenticationUtils): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_dashboard');
        }

        return $this->render('security/login.html.twig', [
            'last_username' => $authenticationUtils->getLastUsername(),
            'error' => $authenticationUtils->getLastAuthenticationError(),
        ]);
    }

    #[Route('/register', name: 'app_register')]
    public function register(
        Request $request,
        EntityManagerInterface $em,
        UserRepository $users,
        UserPasswordHasherInterface $passwordHasher,
        AppMailer $mailer,
    ): Response {
        $form = $this->createForm(PublicMerchantRegistrationType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            $email = strtolower(trim((string) ($data['email'] ?? '')));

            if ($users->findOneBy(['email' => $email])) {
                $this->addFlash('danger', 'Cet email est déjà utilisé.');
            } else {
                $user = new User();
                $user->setEmail($email);
                $user->setFirstName((string) ($data['firstName'] ?? ''));
                $user->setLastName((string) ($data['lastName'] ?? ''));
                $user->setPhone((string) ($data['phone'] ?? ''));
                $user->setRoles([User::ROLE_MERCHANT]);
                $user->setPassword($passwordHasher->hashPassword($user, (string) ($data['plainPassword'] ?? '')));

                $merchant = new Merchant();
                $merchant->setCompanyName((string) ($data['companyName'] ?? ''));
                $merchant->setLegalForm((string) ($data['legalForm'] ?? ''));
                $merchant->setTaxId((string) ($data['taxId'] ?? ''));
                $merchant->setRegistrationNumber((string) ($data['registrationNumber'] ?? ''));
                $merchant->setRepresentativeTitle((string) ($data['representativeTitle'] ?? ''));
                $merchant->setAddress((string) ($data['address'] ?? ''));
                $merchant->setCity((string) ($data['city'] ?? ''));
                $merchant->setCountry((string) ($data['country'] ?? 'Sénégal'));
                $merchant->setUser($user);
                $user->setMerchant($merchant);

                $addressParts = array_values(array_filter([
                    trim((string) ($data['address'] ?? '')),
                    trim((string) ($data['city'] ?? '')),
                    trim((string) ($data['country'] ?? '')),
                ], static fn (string $part): bool => $part !== ''));

                $shop = new Shop();
                $shop->setMerchant($merchant);
                $shop->setName((string) ($data['companyName'] ?? ''));
                $shop->setAddress($addressParts === [] ? null : implode(', ', $addressParts));
                $phone = trim((string) ($data['phone'] ?? ''));
                $shop->setPhone($phone !== '' ? $phone : null);
                $shop->setEmail($email);
                $shop->setCurrency('XOF');
                $user->setPreferredShop($shop);

                $plan = (string) ($data['plan'] ?? Subscription::PLAN_BASIC);
                $subscription = new Subscription();
                $subscription->setMerchant($merchant);
                $subscription->setPlan($plan);
                $subscription->setStatus(Subscription::STATUS_ACTIVE);
                $subscription->setPrice(Subscription::catalogPrice($plan));
                $merchant->setSubscription($subscription);

                $em->persist($user);
                $em->persist($merchant);
                $em->persist($subscription);
                $em->persist($shop);
                $em->flush();

                $mailer->sendWelcomeMerchant($user, null, $shop->getName());

                $this->addFlash('success', 'Compte et boutique créés. Connectez-vous avec le mot de passe choisi.');

                return $this->redirectToRoute('app_login');
            }
        }

        return $this->render('security/register.html.twig', [
            'app_name' => $this->getParameter('app.name') ?? 'NdamStore',
            'app_tagline' => $this->getParameter('app.tagline') ?? 'La réussite de votre commerce.',
            'form' => $form,
        ]);
    }

    #[Route('/logout', name: 'app_logout')]
    public function logout(): void
    {
        throw new \LogicException('Intercepted by firewall.');
    }

    #[Route('/reset-password', name: 'app_reset_password_request')]
    public function requestReset(
        Request $request,
        UserRepository $users,
        EntityManagerInterface $em,
        PasswordResetMailer $passwordResetMailer,
        ActivityLogger $activityLogger,
        #[Autowire(service: 'limiter.password_reset')]
        RateLimiterFactory $passwordResetLimiter,
    ): Response {
        $form = $this->createForm(ResetPasswordRequestType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $email = strtolower(trim((string) $form->get('email')->getData()));
            $limiter = $passwordResetLimiter->create($email);
            if (!$limiter->consume(1)->isAccepted()) {
                $this->addFlash('danger', 'Trop de demandes. Réessayez dans une heure.');

                return $this->render('security/reset_request.html.twig', ['form' => $form]);
            }

            $email = strtolower(trim((string) $form->get('email')->getData()));
            $user = $users->findOneBy(['email' => $email]);

            // Toujours le même message (évite l'énumération de comptes)
            $flashMessage = 'Si un compte existe pour cet email, un lien de réinitialisation vient d’être envoyé.';

            if ($user && $user->isActive() && !$user->isSuspended()) {
                $plainToken = bin2hex(random_bytes(32));
                $user->setPasswordResetToken(hash_hmac('sha256', $plainToken, $this->appSecret));
                $user->setPasswordResetRequestedAt(new \DateTimeImmutable());
                $em->flush();

                try {
                    $passwordResetMailer->sendResetLink($user, $plainToken);
                    $activityLogger->log('user.reset_request', 'Demande de reset MDP pour '.$user->getEmail(), $user);
                } catch (\Throwable $e) {
                    $activityLogger->log(
                        'user.reset_mail_fail',
                        'Échec envoi reset : '.$e->getMessage(),
                        $user
                    );
                    $this->addFlash(
                        'danger',
                        'Impossible d\'envoyer l\'email pour le moment. Veuillez réessayer plus tard.'
                    );

                    return $this->render('security/reset_request.html.twig', ['form' => $form]);
                }
            }

            $this->addFlash('success', $flashMessage);

            return $this->redirectToRoute('app_reset_password_request');
        }

        return $this->render('security/reset_request.html.twig', ['form' => $form]);
    }

    #[Route('/reset-password/{token}', name: 'app_reset_password')]
    public function resetPassword(
        string $token,
        Request $request,
        UserRepository $users,
        UserPasswordHasherInterface $passwordHasher,
        EntityManagerInterface $em,
        ActivityLogger $activityLogger,
    ): Response {
        $user = $users->findOneBy(['passwordResetToken' => hash_hmac('sha256', $token, $this->appSecret)]);
        if (!$user || !$user->getPasswordResetRequestedAt()
            || $user->getPasswordResetRequestedAt() < new \DateTimeImmutable('-30 minutes')) {
            $this->addFlash('danger', 'Lien invalide ou expiré. Merci de refaire une demande.');

            return $this->redirectToRoute('app_reset_password_request');
        }

        $form = $this->createForm(ResetPasswordType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $user->setPassword($passwordHasher->hashPassword($user, $form->get('plainPassword')->getData()));
            $user->setPasswordResetToken(null);
            $user->setPasswordResetRequestedAt(null);
            $user->setUpdatedAt(new \DateTimeImmutable());
            $em->flush();

            $session = $request->getSession();
            $session->invalidate();
            $session->migrate(true);

            $activityLogger->log('user.reset_done', 'Mot de passe réinitialisé pour '.$user->getEmail(), $user);
            $this->addFlash('success', 'Mot de passe mis à jour. Vous pouvez vous connecter.');

            return $this->redirectToRoute('app_login');
        }

        return $this->render('security/reset.html.twig', ['form' => $form]);
    }
}