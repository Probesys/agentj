<?php

namespace App\EventSubscriber;

use App\Entity\User;
use App\Model\LogAction;
use App\Service\LogService;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Event\SwitchUserEvent;
use Symfony\Component\Security\Http\SecurityEvents;

class SwitchUserSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private Security $security,
        private LogService $logService,
    ) {
    }

    public function onSwitchUser(SwitchUserEvent $event): void
    {
        /** @var User $previousUser */
        $previousUser = $this->security->getUser();
        /** @var User $user */
        $user = $event->getTargetUser();

        $details = sprintf(
            "%s (id: %d) impersonated as %s (id: %d).",
            $previousUser->getUsername(),
            $previousUser->getId(),
            $user->getUsername(),
            $user->getId(),
        );

        $this->logService->addLog(
            LogAction::Impersonationg,
            mailId: null,
            details: $details,
            domain: $user->getDomain(),
        );
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // constant for security.switch_user
            SecurityEvents::SWITCH_USER => 'onSwitchUser',
        ];
    }
}
