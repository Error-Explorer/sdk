<?php

declare(strict_types=1);

namespace ErrorExplorer\Symfony\EventSubscriber;

use ErrorExplorer\ErrorExplorer;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

/**
 * Ce que seul Symfony sait. Les exceptions HTTP de 400 à 499 (page introuvable, accès refusé…) ne sont pas des erreurs :
 * elles deviennent des signaux de sécurité par le statut de la réponse.
 */
final class ErrorExplorerSubscriber implements EventSubscriberInterface
{
    /**
     * @param list<string> $ignored classes d'exceptions à ne jamais remonter
     */
    public function __construct(
        private readonly array $ignored = [],
        private readonly bool $sendPii = false,
        private readonly ?TokenStorageInterface $tokens = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        $events = [
            // Avant les écouteurs qui transforment l'exception en réponse.
            KernelEvents::EXCEPTION => ['onException', 128],
            // Après le pare-feu (8) : la personne connectée est connue.
            KernelEvents::REQUEST => ['onRequest', 7],
            KernelEvents::RESPONSE => ['onResponse', -1024],
        ];
        if (class_exists(ConsoleEvents::class)) {
            $events[ConsoleEvents::ERROR] = ['onConsoleError', 128];
        }
        if (class_exists(WorkerMessageFailedEvent::class)) {
            $events[WorkerMessageFailedEvent::class] = ['onMessageFailed', -1024];
            $events[WorkerMessageHandledEvent::class] = ['onMessageHandled', -1024];
        }
        if (class_exists(LoginFailureEvent::class)) {
            $events[LoginFailureEvent::class] = ['onLoginFailure', 0];
        }

        return $events;
    }

    public function onException(ExceptionEvent $event): void
    {
        $e = $event->getThrowable();
        if (($e instanceof HttpExceptionInterface && $e->getStatusCode() < 500) || $this->isIgnored($e)) {
            return;
        }
        ErrorExplorer::client()?->captureException($e, 'kernel.exception', false);
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $route = $event->getRequest()->attributes->get('_route');
        if (\is_string($route) && '' !== $route) {
            ErrorExplorer::setTag('route', $route);
        }
        $user = $this->tokens?->getToken()?->getUser();
        if (null === $user) {
            return;
        }
        // L'identifiant de connexion est souvent l'adresse e-mail : envoyé seulement avec send_pii.
        $id = method_exists($user, 'getId') ? $user->getId() : null;
        $found = array_filter([
            'id' => \is_scalar($id) ? (string) $id : null,
            'username' => $this->sendPii ? $user->getUserIdentifier() : null,
        ], static fn (?string $v): bool => null !== $v && '' !== $v);
        if ([] !== $found) {
            ErrorExplorer::setUser($found);
        }
    }

    /** Le statut que l'application a décidé : une 404 servie par une page personnalisée reste une 404. */
    public function onResponse(ResponseEvent $event): void
    {
        if ($event->isMainRequest()) {
            ErrorExplorer::setResponseStatus($event->getResponse()->getStatusCode());
        }
    }

    public function onConsoleError(ConsoleErrorEvent $event): void
    {
        $e = $event->getError();
        if (!$this->isIgnored($e)) {
            if (null !== $event->getCommand()) {
                ErrorExplorer::setTag('command', (string) $event->getCommand()->getName());
            }
            ErrorExplorer::client()?->captureException($e, 'console', false);
        }
    }

    /** Un message n'est remonté qu'à son échec définitif (plus de nouvel essai prévu). */
    public function onMessageFailed(WorkerMessageFailedEvent $event): void
    {
        if (!$event->willRetry()) {
            $e = $event->getThrowable();
            if ($e instanceof HandlerFailedException) {
                $e = $e->getPrevious() ?? $e;
            }
            if (!$this->isIgnored($e)) {
                ErrorExplorer::client()?->captureException($e, 'messenger', false);
            }
        }
        $this->afterMessage();
    }

    public function onMessageHandled(WorkerMessageHandledEvent $event): void
    {
        $this->afterMessage();
    }

    /** Échec d'authentification (formulaire, API…) : le compte visé sert seulement à compter, jamais envoyé. */
    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $account = null;
        $passport = $event->getPassport();
        if (null !== $passport && $passport->hasBadge(UserBadge::class)) {
            $badge = $passport->getBadge(UserBadge::class);
            $account = $badge instanceof UserBadge ? $badge->getUserIdentifier() : null;
        }
        ErrorExplorer::authFailure($account);
    }

    /** Dans un worker, chaque message repart d'un contexte vide, et ce qu'il a produit part aussitôt. */
    private function afterMessage(): void
    {
        $client = ErrorExplorer::client();
        if (null !== $client) {
            $client->flush();
            $client->scope()->clear();
        }
    }

    private function isIgnored(\Throwable $e): bool
    {
        foreach ($this->ignored as $class) {
            if ($e instanceof $class) {
                return true;
            }
        }

        return false;
    }
}
