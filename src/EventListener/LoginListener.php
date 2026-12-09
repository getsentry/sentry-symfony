<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\EventListener;

use Sentry\Event;
use Sentry\SentryBundle\Sentry;
use Sentry\State\IsolationScope;
use Sentry\UserDataBag;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Event\AuthenticationSuccessEvent;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

final class LoginListener
{
    use KernelEventForwardCompatibilityTrait;

    /**
     * @var Sentry
     */
    private $sentry;

    /**
     * @var TokenStorageInterface|null The token storage
     */
    private $tokenStorage;

    /**
     * Constructor.
     *
     * @param Sentry                     $sentry
     * @param TokenStorageInterface|null $tokenStorage The token storage
     */
    public function __construct(Sentry $sentry, ?TokenStorageInterface $tokenStorage)
    {
        $this->sentry = $sentry;
        $this->tokenStorage = $tokenStorage;
    }

    /**
     * This method is called for each request handled by the framework and
     * fills the Sentry scope with information about the current user.
     */
    public function handleKernelRequestEvent(RequestEvent $event): void
    {
        if (
            null === $this->tokenStorage
            || !$this->isMainRequest($event)
            || $event->getRequest()->attributes->get('_stateless')
        ) {
            return;
        }

        $request = $event->getRequest();

        // with a lazy firewall, reading the token starts the session, which most
        // handlers then lock for the rest of the request: when the request didn't
        // start it, the token is read only once an event is captured
        if ($request->hasPreviousSession() && !$request->getSession()->isStarted()) {
            // the scope belongs to the runtime context of the request, which ends with it
            $session = $request->getSession();

            $this->sentry->configureIsolationScope(function (IsolationScope $scope) use ($session): void {
                $scope->addEventProcessor(function (Event $event): Event {
                    try {
                        return $this->addUserToEvent($event);
                    } catch (\Throwable $exception) {
                        return $event;
                    }
                });

                $tokenRead = false;

                // logs and metrics get the user once something else started the session
                $scope->setUserResolver(function () use ($session, &$tokenRead): ?UserDataBag {
                    // the session is not started anymore once it is saved, but
                    // reading the token again does not need it
                    if (!$tokenRead && !$session->isStarted()) {
                        return null;
                    }

                    $tokenRead = true;

                    return $this->getUserFromToken();
                });
            });

            return;
        }

        $token = $this->tokenStorage->getToken();

        if (null !== $token) {
            $this->updateUserContext($token);
        }
    }

    /**
     * This method is called after authentication was fully successful. It allows
     * to set information like the username of the currently authenticated user
     * and of the impersonator, if any, on the Sentry's context.
     */
    public function handleLoginSuccessEvent(LoginSuccessEvent $event): void
    {
        $this->updateUserContext($event->getAuthenticatedToken());
    }

    /**
     * This method is called when an authentication provider authenticates the
     * user. It is the event closest to {@see LoginSuccessEvent} in versions of
     * the framework where it doesn't exist.
     */
    public function handleAuthenticationSuccessEvent(AuthenticationSuccessEvent $event): void
    {
        $this->updateUserContext($event->getAuthenticationToken());
    }

    private function addUserToEvent(Event $event): Event
    {
        $user = $event->getUser();

        if (null !== $user && null !== $user->getId()) {
            return $event;
        }

        $tokenUser = $this->getUserFromToken();

        if (null === $tokenUser) {
            return $event;
        }

        // the user of the event can be the one of the scope, shared with the next events
        $user = null !== $user ? clone $user : new UserDataBag();
        $user->setId($tokenUser->getId());

        foreach ($tokenUser->getMetadata() as $name => $value) {
            $user->setMetadata($name, $value);
        }

        $event->setUser($user);

        return $event;
    }

    private function getUserFromToken(): ?UserDataBag
    {
        if (null === $this->tokenStorage || !$this->sentry->getClient()->getOptions()->getDataCollection()->shouldCollectUserInfo()) {
            return null;
        }

        $token = $this->tokenStorage->getToken();

        if (null === $token || !$this->isTokenAuthenticated($token)) {
            return null;
        }

        $user = new UserDataBag();
        $user->setId($this->getUserIdentifier($token->getUser()));

        $impersonatorUser = $this->getImpersonatorUser($token);

        if (null !== $impersonatorUser) {
            $user->setMetadata('impersonator_username', $impersonatorUser);
        }

        return $user;
    }

    private function updateUserContext(TokenInterface $token): void
    {
        if (!$this->isTokenAuthenticated($token)) {
            return;
        }

        if (!$this->sentry->getClient()->getOptions()->getDataCollection()->shouldCollectUserInfo()) {
            return;
        }

        $this->sentry->configureIsolationScope(function (IsolationScope $scope) use ($token): void {
            $user = $scope->getUser() ?? new UserDataBag();

            if (null === $user->getId()) {
                $user->setId($this->getUserIdentifier($token->getUser()));
            }

            $impersonatorUser = $this->getImpersonatorUser($token);

            if (null !== $impersonatorUser) {
                $user->setMetadata('impersonator_username', $impersonatorUser);
            }

            $scope->setUser($user);
        });
    }

    private function isTokenAuthenticated(TokenInterface $token): bool
    {
        if (method_exists($token, 'isAuthenticated') && !$token->isAuthenticated(false)) {
            return false;
        }

        return null !== $token->getUser();
    }

    /**
     * @param UserInterface|\Stringable|string|null $user
     */
    private function getUserIdentifier($user): ?string
    {
        if ($user instanceof UserInterface) {
            if (method_exists($user, 'getUserIdentifier')) {
                return $user->getUserIdentifier();
            }

            if (method_exists($user, 'getUsername')) {
                return $user->getUsername();
            }
        }

        if (\is_string($user)) {
            return $user;
        }

        if (\is_object($user) && method_exists($user, '__toString')) {
            return (string) $user;
        }

        return null;
    }

    private function getImpersonatorUser(TokenInterface $token): ?string
    {
        if ($token instanceof SwitchUserToken) {
            return $this->getUserIdentifier($token->getOriginalToken()->getUser());
        }

        return null;
    }
}
