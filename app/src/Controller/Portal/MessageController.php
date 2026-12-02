<?php

namespace App\Controller\Portal;

use App\Entity;
use App\Entity\MessageRecipient;
use App\Exception\CannotUnsubscribeException;
use App\Model\LogAction;
use App\Repository;
use App\Service;
use App\Service\ListUnsubscribeService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;

class MessageController extends AbstractController
{
    public function __construct(
        private Service\LogService $logService,
        private Service\MessageService $messageService,
        private Repository\MessageRecipientRepository $messageRecipientRepository,
        private Repository\MessageRepository $messageRepository,
    ) {
    }

    #[Route(
        path: '/portal/{token}/message/{partitionTag}/{mailId}/{rseqnum}/authorized',
        name: 'portal_message_authorized',
        methods: ['GET', 'POST'],
    )]
    public function authorized(
        string $token,
        int $partitionTag,
        string $mailId,
        int $rseqnum,
        Request $request,
    ): Response {
        $result = $this->messageService->decryptReleaseToken($token);

        if (!$result) {
            throw $this->createNotFoundException('The token is invalid.');
        }

        $user = $result[0];
        $tokenMailId = $result[1];

        if ($tokenMailId !== null && $tokenMailId !== $mailId) {
            throw $this->createNotFoundException('The token is invalid.');
        }

        if (!$request->query->has('new')) {
            // Here, we call route with rid, but stored in rseqnum (retrocompatibility of URL)
            $messageRecipient = $this->messageRecipientRepository->findOneBy([
                'partitionTag' => $partitionTag,
                'mailId' => $mailId,
                'address' => $rseqnum,
            ]);
        } else {
            $messageRecipient = $this->messageRecipientRepository->findOneBy([
                'partitionTag' => $partitionTag,
                'mailId' => $mailId,
                'rseqnum' => $rseqnum,
            ]);
        }

        if (!$messageRecipient) {
            throw $this->createNotFoundException('Message recipient does not exist');
        }

        $this->checkMailAccess($user, $messageRecipient);

        if ($request->isMethod(Request::METHOD_POST)) {
            if ($this->messageService->isSenderBlockedByDomain($messageRecipient)) {
                $this->messageService->logBlockedByDomain($messageRecipient, 'portal authorized');
                return $this->render('portal/messages/blocked_by_domain.html.twig');
            }

            $result = $this->messageService->authorizeSenderForRecipient(
                $messageRecipient,
                Entity\SenderRule::TYPE_USER,
            );

            if ($result) {
                $this->logService->addLogForRecipient(LogAction::Authorized, $messageRecipient);
            }

            return $this->render('portal/messages/authorized.html.twig');
        }

        return $this->render('portal/messages/confirm.html.twig', [
            'action' => 'authorized',
            'token' => $token,
            'messageRecipient' => $messageRecipient,
        ]);
    }

    #[Route(
        path: '/portal/{token}/message/{partitionTag}/{mailId}/{rseqnum}/banned',
        name: 'portal_message_banned',
        methods: ['GET', 'POST']
    )]
    public function banned(
        string $token,
        int $partitionTag,
        string $mailId,
        int $rseqnum,
        Request $request,
    ): Response {
        $result = $this->messageService->decryptReleaseToken($token);

        if (!$result) {
            throw $this->createNotFoundException('The token is invalid.');
        }

        $user = $result[0];
        $tokenMailId = $result[1];

        if ($tokenMailId !== null && $tokenMailId !== $mailId) {
            throw $this->createNotFoundException('The token is invalid.');
        }

        if (!$request->query->has('new')) {
            // Here, we call route with rid, but stored in rseqnum (retrocompatibility of URL)
            $messageRecipient = $this->messageRecipientRepository->findOneBy([
                'partitionTag' => $partitionTag,
                'mailId' => $mailId,
                'address' => $rseqnum,
            ]);
        } else {
            $messageRecipient = $this->messageRecipientRepository->findOneBy([
                'partitionTag' => $partitionTag,
                'mailId' => $mailId,
                'rseqnum' => $rseqnum,
            ]);
        }

        if (!$messageRecipient) {
            throw $this->createNotFoundException('Message recipient does not exist');
        }

        $this->checkMailAccess($user, $messageRecipient);

        if ($request->isMethod(Request::METHOD_POST)) {
            $result = $this->messageService->banSenderForRecipient(
                $messageRecipient,
                Entity\SenderRule::TYPE_USER,
            );

            if ($result) {
                $this->logService->addLogForRecipient(LogAction::Banned, $messageRecipient);
            }

            return $this->render('portal/messages/banned.html.twig');
        }

        return $this->render('portal/messages/confirm.html.twig', [
            'action' => 'banned',
            'token' => $token,
            'messageRecipient' => $messageRecipient,
        ]);
    }

    #[Route(
        path: '/portal/{token}/message/{partitionTag}/{mailId}/{rseqnum}/restore',
        name: 'portal_message_restore',
        methods: ['GET', 'POST']
    )]
    public function restore(
        string $token,
        int $partitionTag,
        string $mailId,
        int $rseqnum,
        Request $request,
    ): Response {
        $result = $this->messageService->decryptReleaseToken($token);

        if (!$result) {
            throw $this->createNotFoundException('The token is invalid.');
        }

        $user = $result[0];
        $tokenMailId = $result[1];

        if ($tokenMailId !== null && $tokenMailId !== $mailId) {
            throw $this->createNotFoundException('The token is invalid.');
        }

        $message = $this->messageRepository->findOneByMailId($partitionTag, $mailId);

        if (!$message) {
            throw $this->createNotFoundException('Message does not exist');
        }

        if (!$request->query->has('new')) {
            $messageRecipient = $this->messageRecipientRepository
                // Here, we call route with rid, but stored in rseqnum (retrocompatibility of URL)
                ->findOneByMessageAndRecipientAddressId($message, $rseqnum);
        } else {
            $messageRecipient = $this->messageRecipientRepository->findOneBy([
                'partitionTag' => $partitionTag,
                'mailId' => $mailId,
                'rseqnum' => $rseqnum,
            ]);
        }

        if (!$messageRecipient) {
            throw $this->createNotFoundException('Message recipient does not exist');
        }

        $this->checkMailAccess($user, $messageRecipient);

        if ($request->isMethod(Request::METHOD_POST)) {
            if (!$this->messageService->restore($messageRecipient)) {
                $this->messageService->logBlockedByDomain($messageRecipient, 'portal restore');
                return $this->render('portal/messages/blocked_by_domain.html.twig');
            }

            $this->logService->addLogForRecipient(LogAction::Restore, $messageRecipient);

            return $this->render('portal/messages/restore.html.twig');
        }

        return $this->render('portal/messages/confirm.html.twig', [
            'action' => 'restore',
            'token' => $token,
            'messageRecipient' => $messageRecipient,
        ]);
    }

    #[Route(
        path: '/portal/{token}/message/{partitionTag}/{mailId}/{rseqnum}/unsubscribe',
        name: 'portal_message_unsubscribe',
        methods: ['GET', 'POST']
    )]
    public function unsubscribe(
        string $token,
        MessageRecipient $messageRecipient,
        ListUnsubscribeService $listUnsubscribeService,
        Request $request,
    ): Response {
        $result = $this->messageService->decryptReleaseToken($token);

        if (!$result) {
            throw $this->createNotFoundException('The token is invalid.');
        }

        $user = $result[0];
        $tokenMailId = $result[1];

        if ($tokenMailId !== null && $tokenMailId !== $messageRecipient->getMailId()) {
            throw $this->createNotFoundException('The token is invalid.');
        }

        if (!$listUnsubscribeService->isUnsubscribeable($messageRecipient)) {
            throw $this->createNotFoundException('Cannot unsubscribe from the message list.');
        }

        $this->checkMailAccess($user, $messageRecipient);

        if ($request->isMethod(Request::METHOD_POST)) {
            try {
                $unsubscribeRequest = $listUnsubscribeService->unsubscribe($messageRecipient);
                $this->logService->addLogForRecipient(LogAction::UnsubscribeList, $messageRecipient);

                return $this->render('portal/messages/unsubscribe.html.twig', [
                    'unsubscribeRequest' => $unsubscribeRequest,
                ]);
            } catch (CannotUnsubscribeException) {
                // This cannot happen as we tested above that we can
                // unsubscribe from the message list.
                throw $this->createNotFoundException('Cannot unsubscribe from the message list.');
            }
        }

        $unsubscribeState = $listUnsubscribeService->getUnsubscribeState($messageRecipient);

        return $this->render('portal/messages/confirm.html.twig', [
            'action' => 'unsubscribe',
            'token' => $token,
            'messageRecipient' => $messageRecipient,
            'unsubscribeState' => $unsubscribeState,
        ]);
    }

    private function checkMailAccess(Entity\User $user, Entity\MessageRecipient $messageRecipient): void
    {
        $listAliases = $user->getAliases();
        $accessibleRecipientEmails = array_map(function ($item) {
            return $item->getEmail();
        }, $listAliases->toArray());
        $accessibleRecipientEmails = array_merge([$user->getEmail()], $accessibleRecipientEmails);

        if (!in_array($messageRecipient->getAddress()->getEmail(), $accessibleRecipientEmails)) {
            throw new AccessDeniedHttpException('This token cannot be used to access this message recipient.');
        }
    }
}
