<?php

namespace App\Controller;

use App\Amavis\MessageStatus;
use App\Entity\Message;
use App\Entity\MessageRecipient;
use App\Entity\User;
use App\Entity\SenderRule;
use App\Exception\CannotUnsubscribeException;
use App\Form\ActionsFilterType;
use App\Model\LogAction;
use App\Repository\DomainRepository;
use App\Repository\MessageRecipientSearchRepository;
use App\Service;
use App\Service\HtmlSanitizerService;
use App\Service\ListUnsubscribeService;
use App\Service\LogService;
use App\Util\Email;
use Doctrine\ORM\EntityManagerInterface;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route(path: '/message')]
class MessageController extends AbstractController
{
    public function __construct(
        private TranslatorInterface $translator,
        private EntityManagerInterface $em,
        private Service\MessageService $messageService,
        private Service\Referrer $referrer,
        private DomainRepository $domainRepository,
        private HtmlSanitizerService $sanitizer,
        private LogService $logService,
        #[Autowire(param: 'app.message_preview_max_length')]
        private int $previewMaxLength,
    ) {
    }

    #[Route(path: '/{type}', name: 'message', methods: ['GET'])]
    public function index(
        Request $request,
        PaginatorInterface $paginator,
        MessageRecipientSearchRepository $messageRecipientSearchRepository,
        ListUnsubscribeService $listUnsubscribeService,
        ?string $type = null
    ): Response {
        $subTitle = '';
        $messageActions = [
            'Message.Actions.Delete' => 'delete'
        ];

        if ($type) {
            switch ($type) {
                case 'spam':
                    $subTitle = new TranslatableMessage('Entities.Message.spammedDetect');
                    $messageActions = [
                        'Message.Actions.Restore' => 'restore',
                        'Message.Actions.Autorized' => 'authorized',
                        'Message.Actions.Banned' => 'banned',
                        'Message.Actions.Delete' => 'delete',
                    ];
                    if ($this->isGranted('ROLE_ADMIN')) {
                        $messageActions['Message.Actions.MarkAsHam'] = 'mark as ham';
                    }
                    $messageStatus = MessageStatus::SPAMMED;
                    break;
                case 'virus':
                    $subTitle = new TranslatableMessage('Entities.Message.virus');
                    $messageStatus = MessageStatus::VIRUS;
                    $messageActions = [];
                    break;
                case 'banned':
                    $subTitle = new TranslatableMessage('Entities.Message.banned');
                    $messageStatus = MessageStatus::BANNED;
                    $messageActions = [
                        'Message.Actions.Restore' => 'restore',
                        'Message.Actions.Autorized' => 'authorized',
                        'Message.Actions.Delete' => 'delete',
                    ];
                    if ($this->isGranted('ROLE_ADMIN')) {
                        $messageActions['Message.Actions.MarkAsSpam'] = 'mark as spam';
                    }
                    break;
                case 'authorized':
                    $subTitle = new TranslatableMessage('Entities.Message.authorized');
                    $messageActions = [
                        'Message.Actions.Banned' => 'banned',
                        'Message.Actions.Delete' => 'delete',
                    ];
                    if ($this->isGranted('ROLE_ADMIN')) {
                        $messageActions['Message.Actions.MarkAsSpam'] = 'mark as spam';
                    }
                    $messageStatus = MessageStatus::AUTHORIZED;
                    break;
                case 'delete':
                    $subTitle = new TranslatableMessage('Entities.Message.deleted');
                    $messageActions = [
                        'Message.Actions.Restore' => 'restore',
                        'Message.Actions.Autorized' => 'authorized',
                        'Message.Actions.Banned' => 'banned',
                    ];
                    if ($this->isGranted('ROLE_ADMIN')) {
                        $messageActions['Message.Actions.MarkAsSpam'] = 'mark as spam';
                    }
                    $messageStatus = MessageStatus::DELETED;
                    break;
                case 'restored':
                    $subTitle = new TranslatableMessage('Entities.Message.restored');
                    $messageActions = [
                        'Message.Actions.Autorized' => 'authorized',
                        'Message.Actions.Banned' => 'banned',
                        'Message.Actions.Delete' => 'delete',
                    ];
                    if ($this->isGranted('ROLE_ADMIN')) {
                        $messageActions['Message.Actions.MarkAsSpam'] = 'mark as spam';
                        $messageActions['Message.Actions.MarkAsHam'] = 'mark as ham';
                    }
                    $messageStatus = MessageStatus::RESTORED;
                    break;

                default:
                    $subTitle = new TranslatableMessage('Entities.Message.untreated');
                    $messageActions = [
                        'Message.Actions.Restore' => 'restore',
                        'Message.Actions.Autorized' => 'authorized',
                        'Message.Actions.Banned' => 'banned',
                        'Message.Actions.Delete' => 'delete',
                    ];
                    if ($this->isGranted('ROLE_ADMIN')) {
                        $messageActions['Message.Actions.MarkAsSpam'] = 'mark as spam';
                    }

                    $messageStatus = MessageStatus::UNTREATED;
                    break;
            }
        } else {
            $messageActions = [
                'Message.Actions.Restore' => 'restore',
                'Message.Actions.Autorized' => 'authorized',
                'Message.Actions.Banned' => 'banned',
                'Message.Actions.Delete' => 'delete',
            ];
            if ($this->isGranted('ROLE_ADMIN')) {
                $messageActions['Message.Actions.MarkAsSpam'] = 'mark as spam';
            }

            $subTitle = 'Entities.Message.untreated';
            $messageStatus = MessageStatus::UNTREATED;
        }

        $filterForm = $this->createForm(ActionsFilterType::class, options: [
            'avalaibleActions' => $messageActions,
            'action' => $this->generateUrl('message_batch')
        ]);

        if ($messageStatus === MessageStatus::VIRUS) {
            $filterForm->remove('actions');
        }

        /** @var User $user */
        $user = $this->getUser();

        $sortParams = null;
        if ($request->query->has('sort') && $request->query->has('direction')) {
            $sortParams = [
                'sort' => $request->query->getString('sort'),
                'direction' => $request->query->getString('direction'),
            ];
        } else {
            $sortParams = [
                'sort' => 'm.timeNum',
                'direction' => 'desc',
            ];
        }

        $searchKey = trim($request->query->getString('search'));
        $messagesRecipientsQuery = $messageRecipientSearchRepository->getSearchQuery(
            $user,
            $messageStatus,
            $searchKey,
            $sortParams,
        );

        $perPage = (int) $this->getParameter('app.per_page_global');
        $perPage = $request->getSession()->has('perPage') ? $request->getSession()->get('perPage') : $perPage;


        $messagesRecipients = $paginator->paginate(
            $messagesRecipientsQuery,
            $request->query->getInt('page', 1),
            $perPage,
            [
                'wrap-queries' => true,
                'fetchJoinCollection' => false,
                'distinct' => false,
            ]
        );

        $unsubscribableRecipients = [];
        foreach ($messagesRecipients as $messageRecipient) {
            if ($this->isGranted('UNSUBSCRIBE_LIST', $messageRecipient)) {
                $unsubscribableRecipients[] = $messageRecipient;
            }
        }
        $unsubscribeStates = $listUnsubscribeService->getUnsubscribeStates($unsubscribableRecipients);

        return $this->render('message/index.html.twig', [
            'subTitle' => $subTitle,
            'messagesRecipients' => $messagesRecipients,
            'messageStatus' => $messageStatus,
            'unsubscribeStates' => $unsubscribeStates,
            'filter_form' => $filterForm->createView()
        ]);
    }

    #[Route(path: '/stats/counts', name: 'message_counts', methods: ['GET'])]
    public function countAll(MessageRecipientSearchRepository $messageRecipientSearchRepository): JsonResponse
    {
        /** @var User $user */
        $user = $this->getUser();

        return new JsonResponse([
            'untreated' => $messageRecipientSearchRepository->countByType($user, MessageStatus::UNTREATED),
            'spammed' => $messageRecipientSearchRepository->countByType($user, MessageStatus::SPAMMED),
            'virus' => $messageRecipientSearchRepository->countByType($user, MessageStatus::VIRUS),
            'authorized' => $messageRecipientSearchRepository->countByType($user, MessageStatus::AUTHORIZED),
            'banned' => $messageRecipientSearchRepository->countByType($user, MessageStatus::BANNED),
            'deleted' => $messageRecipientSearchRepository->countByType($user, MessageStatus::DELETED),
            'restored' => $messageRecipientSearchRepository->countByType($user, MessageStatus::RESTORED),
        ]);
    }

    #[Route(path: '/{partitionTag}/{mailId}/{rseqnum}/show/', name: 'message_show', methods: 'GET')]
    public function showAction(
        int $partitionTag,
        string $mailId,
        int $rseqnum,
        ListUnsubscribeService $listUnsubscribeService,
    ): Response {
        $messageRecipient = $this->em->getRepository(MessageRecipient::class)->findOneBy([
            'partitionTag' => $partitionTag,
            'mailId' => $mailId,
            'rseqnum' => $rseqnum,
        ]);

        if (!$messageRecipient) {
            throw $this->createNotFoundException('The message does not exist.');
        }

        $this->checkMailAccess($messageRecipient);

        $message = $this->em->getRepository(Message::class)->findOneBy([
            'partitionTag' => $partitionTag,
            'mailId' => $mailId,
        ]);

        $envelopeFromAddress = $message->getSenderAddress()->getEmail();

        $senderRuleRepository = $this->em->getRepository(SenderRule::class);

        $senderRules = [];
        $headerFromAddress = $message->getFrom();
        $recipientAddress = $messageRecipient->getAddress();
        if (
            !empty($headerFromAddress) &&
            $senderRuleRepository->isSenderInRecipientList($headerFromAddress, $recipientAddress)
        ) {
            $senderRules = $this->em->getRepository(SenderRule::class)->findBySenderEmailAndRecipient(
                $headerFromAddress,
                $recipientAddress,
            );
        } else {
            $senderRules = $this->em->getRepository(SenderRule::class)->findBySenderEmailAndRecipient(
                $envelopeFromAddress,
                $recipientAddress,
            );
        }

        $listMetadata = null;
        $unsubscribeMethods = null;
        $lastUnsubscribeRequest = null;
        if ($message->getIsMlist()) {
            $listMetadata = $listUnsubscribeService->getMetadata($messageRecipient);
            $unsubscribeMethods = $listUnsubscribeService->getUnsubscribeMethods($messageRecipient);
            $lastUnsubscribeRequest = $listUnsubscribeService->getLastRequest($messageRecipient);
        }

        return $this->render('message/show.html.twig', [
            'message' => $message,
            'messageRecipient' => $messageRecipient,
            'senderRules' => $senderRules,
            'listMetadata' => $listMetadata,
            'unsubscribeMethods' => $unsubscribeMethods,
            'lastUnsubscribeRequest' => $lastUnsubscribeRequest,
        ]);
    }

    /**
     * Delete a Message entity.
     */
    #[Route(path: '/{partitionTag}/{mailId}/{rseqnum}/delete/', name: 'message_delete', methods: 'POST')]
    public function deleteAction(
        int $partitionTag,
        string $mailId,
        int $rseqnum,
        Service\LogService $logService,
        Request $request,
    ): Response {
        if (!$this->isCsrfTokenValid('message_delete', $request->request->getString('_token'))) {
            $this->addFlash('error', $this->translator->trans('Generics.flash.invalidCsrfToken'));
            return new RedirectResponse($this->referrer->get());
        }

        $message = $this->em->getRepository(Message::class)->findOneByMailId($partitionTag, $mailId);

        if (!$message) {
            throw $this->createNotFoundException('Message does not exist');
        }

        $messageRecipient = $this->em
            ->getRepository(MessageRecipient::class)
            ->findOneBy([
                'partitionTag' => $message->getPartitionTag(),
                'mailId' => $message->getMailId(),
                'rseqnum' => $rseqnum,
            ]);

        if (!$messageRecipient) {
            throw $this->createNotFoundException('Message recipient does not exist');
        }

        $this->checkMailAccess($messageRecipient);

        if ($this->messageService->delete($message, $messageRecipient)) {
            $this->addFlash('success', $this->translator->trans('Message.Flash.messageDeleted'));
            $logService->addLogForRecipient(LogAction::Delete, $messageRecipient);
        }

        return new RedirectResponse($this->referrer->get());
    }

    #[Route(path: '/batch/{action}', name: 'message_batch', methods: 'POST', options: ['expose' => true])]
    public function batchMessageAction(
        Request $request,
        Service\LogService $logService,
        ?string $action = null,
    ): Response {
        $submittedToken = $request->request->getString('_token');
        if (!$this->isCsrfTokenValid('batch', $submittedToken)) {
            $this->addFlash('error', $this->translator->trans('Generics.flash.invalidCsrfToken'));
            return new RedirectResponse($this->referrer->get());
        }

        if ($action) {
            /** @var User $user */
            $user = $this->getUser();
            $allowedDomains = $this->domainRepository->findAllowedForUser($user);
            $someSendersBlockedByDomain = false;

            foreach ($request->request->all('id') as $obj) {
                list($message, $messageRecipient) = $this->fetchMessageFromBatchId($obj);
                $mailId = $message->getMailId();

                $this->checkMailAccess($messageRecipient);

                if (
                    in_array($action, ['authorized', 'restore']) &&
                    $this->messageService->isSenderBlockedByDomain($messageRecipient)
                ) {
                    $someSendersBlockedByDomain = true;
                    $this->messageService->logBlockedByDomain($messageRecipient, "{$action} batch");
                    continue;
                }

                switch ($action) {
                    case 'authorized':
                        $this->messageService->authorizeSenderForRecipient(
                            $messageRecipient,
                            SenderRule::TYPE_USER,
                        );
                        $logService->addLogForRecipient(LogAction::AuthorizedBatch, $messageRecipient);
                        break;
                    case 'banned':
                        $this->messageService->banSenderForRecipient(
                            $messageRecipient,
                            SenderRule::TYPE_USER,
                        );
                        $logService->addLogForRecipient(LogAction::BannedBatch, $messageRecipient);
                        break;
                    case 'delete':
                        $this->messageService->delete($message, $messageRecipient);
                        $logService->addLogForRecipient(LogAction::DeleteBatch, $messageRecipient);
                        break;
                    case 'restore':
                        $this->messageService->restore($messageRecipient);
                        $logService->addLogForRecipient(LogAction::RestoreBatch, $messageRecipient);
                        break;
                    case 'mark as spam':
                        $this->denyAccessUnlessGranted('ROLE_ADMIN');
                        $message = $messageRecipient->getMessage();
                        $this->messageService->markMessageAsSpam($message, $allowedDomains);
                        $logService->addLogForRecipient(LogAction::MarkedAsSpamBatch, $messageRecipient);
                        break;
                    case 'mark as ham':
                        $this->denyAccessUnlessGranted('ROLE_ADMIN');
                        $message = $messageRecipient->getMessage();
                        $this->messageService->markMessageAsHam($message, $allowedDomains);
                        $logService->addLogForRecipient(LogAction::MarkedAsHamBatch, $messageRecipient);
                        break;
                }
            }

            if ($someSendersBlockedByDomain) {
                $this->addFlash('danger', $this->translator->trans('Message.Flash.senderBlockedByDomain'));
            }
        }

        return new RedirectResponse($this->referrer->get());
    }

    #[Route(path: '/{partitionTag}/{mailId}/{rseqnum}/authorized', name: 'message_authorized', methods: 'POST')]
    public function authorized(
        MessageRecipient $messageRecipient,
        Service\LogService $logService,
        Request $request,
    ): Response {
        if (!$this->isCsrfTokenValid('message_authorize', $request->request->getString('_token'))) {
            $this->addFlash('error', $this->translator->trans('Generics.flash.invalidCsrfToken'));
            return new RedirectResponse($this->referrer->get());
        }

        $this->checkMailAccess($messageRecipient);

        if ($this->messageService->isSenderBlockedByDomain($messageRecipient)) {
            $this->messageService->logBlockedByDomain($messageRecipient, 'authorized');
            $this->addFlash('danger', $this->translator->trans('Message.Flash.senderBlockedByDomain'));
            return new RedirectResponse($this->referrer->get());
        }

        $result = $this->messageService->authorizeSenderForRecipient(
            $messageRecipient,
            SenderRule::TYPE_USER,
        );

        if ($result) {
            $this->addFlash('success', $this->translator->trans('Message.Flash.senderAuthorized'));
            $logService->addLogForRecipient(LogAction::Authorized, $messageRecipient);
        }

        return new RedirectResponse($this->referrer->get());
    }

    #[Route(path: '/{partitionTag}/{mailId}/{rseqnum}/banned', name: 'message_banned', methods: 'POST')]
    public function banned(
        MessageRecipient $messageRecipient,
        Service\LogService $logService,
        Request $request,
    ): Response {
        if (!$this->isCsrfTokenValid('message_ban', $request->request->getString('_token'))) {
            $this->addFlash('error', $this->translator->trans('Generics.flash.invalidCsrfToken'));
            return new RedirectResponse($this->referrer->get());
        }

        $this->checkMailAccess($messageRecipient);

        $result = $this->messageService->banSenderForRecipient(
            $messageRecipient,
            SenderRule::TYPE_USER,
        );

        if ($result) {
            $this->addFlash('success', $this->translator->trans('Message.Flash.senderBanned'));
            $logService->addLogForRecipient(LogAction::Banned, $messageRecipient);
        }

        return new RedirectResponse($this->referrer->get());
    }

    /**
     * Only release the message for all recipients. Does not add entries in sender rule.
     */
    #[Route(path: '/{partitionTag}/{mailId}/{rseqnum}/restore', name: 'message_restore', methods: 'POST')]
    public function restore(
        int $partitionTag,
        string $mailId,
        int $rseqnum,
        Service\LogService $logService,
        Request $request,
    ): Response {
        if (!$this->isCsrfTokenValid('message_restore', $request->request->getString('_token'))) {
            $this->addFlash('error', $this->translator->trans('Generics.flash.invalidCsrfToken'));
            return new RedirectResponse($this->referrer->get());
        }

        $message = $this->em->getRepository(Message::class)->findOneByMailId($partitionTag, $mailId);

        if (!$message) {
            throw $this->createNotFoundException('Message does not exist');
        }

        $messageRecipient = $this->em
            ->getRepository(MessageRecipient::class)
            ->findOneBy([
                'partitionTag' => $message->getPartitionTag(),
                'mailId' => $message->getMailId(),
                'rseqnum' => $rseqnum,
            ]);

        if (!$messageRecipient) {
            throw $this->createNotFoundException('Message recipient does not exist');
        }

        $this->checkMailAccess($messageRecipient);

        if (!$this->messageService->restore($messageRecipient)) {
            $this->messageService->logBlockedByDomain($messageRecipient, 'restore');
            $this->addFlash('danger', $this->translator->trans('Message.Flash.senderBlockedByDomain'));
            return new RedirectResponse($this->referrer->get());
        }

        $this->addFlash('success', $this->translator->trans('Message.Flash.messagePendingRelease'));
        $logService->addLogForRecipient(LogAction::Restore, $messageRecipient);

        return new RedirectResponse($this->referrer->get());
    }

    /**
     * Unsubscribe the recipient from the mailing list of the message.
     */
    #[Route(path: '/{partitionTag}/{mailId}/{rseqnum}/unsubscribe', name: 'message_unsubscribe', methods: 'POST')]
    public function unsubscribe(
        MessageRecipient $messageRecipient,
        Request $request,
        ListUnsubscribeService $listUnsubscribeService,
    ): Response {
        if (!$this->isCsrfTokenValid('message_unsubscribe', $request->request->getString('_token'))) {
            $this->addFlash('error', $this->translator->trans('Generics.flash.invalidCsrfToken'));
            return new RedirectResponse($this->referrer->get());
        }

        if (!$this->isGranted('UNSUBSCRIBE_LIST', $messageRecipient)) {
            $this->addFlash('error', $this->translator->trans('Message.Flash.unsubscribeImpossible'));
            return new RedirectResponse($this->referrer->get());
        }

        try {
            $unsubscribeRequest = $listUnsubscribeService->unsubscribe($messageRecipient);
        } catch (CannotUnsubscribeException) {
            $this->addFlash('error', $this->translator->trans('Message.Flash.unsubscribeImpossible'));
            return new RedirectResponse($this->referrer->get());
        }

        $this->logService->addLogForRecipient(LogAction::UnsubscribeList, $messageRecipient);

        if ($unsubscribeRequest->isPending()) {
            $this->addFlash('success', $this->translator->trans('Message.Flash.unsubscribePending'));
        } else {
            $this->addFlash('success', $this->translator->trans('Message.Flash.unsubscribeInitiated'));
        }

        return new RedirectResponse($this->referrer->get());
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route(
        path: '/{partitionTag}/{mailId}/{rseqnum}/authorizedDomain',
        name: 'message_authorized_domain',
        methods: 'POST'
    )]
    public function authorizedDomain(
        MessageRecipient $messageRecipient,
        Service\LogService $logService,
        Request $request,
    ): RedirectResponse {
        if (!$this->isCsrfTokenValid('message_authorize_domain', $request->request->getString('_token'))) {
            $this->addFlash('error', $this->translator->trans('Generics.flash.invalidCsrfToken'));
            return new RedirectResponse($this->referrer->get());
        }

        $this->checkMailAccess($messageRecipient);

        $result = $this->messageService->authorizeSenderForDomain(
            $messageRecipient,
            SenderRule::TYPE_USER,
        );

        if ($result) {
            $this->addFlash('success', $this->translator->trans('Message.Flash.senderAuthorized'));
            $logService->addLogForRecipient(LogAction::AuthorizedForDomain, $messageRecipient);
        }

        return new RedirectResponse($this->referrer->get());
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route(path: '/{partitionTag}/{mailId}/{rseqnum}/bannedDomain', name: 'message_banned_domain', methods: 'POST')]
    public function bannedDomain(
        MessageRecipient $messageRecipient,
        Service\LogService $logService,
        Request $request,
    ): RedirectResponse {
        if (!$this->isCsrfTokenValid('message_ban_domain', $request->request->getString('_token'))) {
            $this->addFlash('error', $this->translator->trans('Generics.flash.invalidCsrfToken'));
            return new RedirectResponse($this->referrer->get());
        }

        $this->checkMailAccess($messageRecipient);

        $result = $this->messageService->banSenderForDomain(
            $messageRecipient,
            SenderRule::TYPE_USER,
        );

        if ($result) {
            $this->addFlash('success', $this->translator->trans('Message.Flash.senderBanned'));
            $logService->addLogForRecipient(LogAction::BannedForDomain, $messageRecipient);
        }

        return new RedirectResponse($this->referrer->get());
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route(path: '/{partitionTag}/{mailId}/{rseqnum}/markAsSpam', name: 'message_mark_as_spam', methods: 'POST')]
    public function markAsSpam(
        MessageRecipient $messageRecipient,
        Request $request,
        Service\LogService $logService,
    ): RedirectResponse {
        if (!$this->isCsrfTokenValid('message_mark_as_spam', $request->request->getString('_token'))) {
            $this->addFlash('error', $this->translator->trans('Generics.flash.invalidCsrfToken'));
            return new RedirectResponse($this->referrer->get());
        }

        $this->checkMailAccess($messageRecipient);

        /** @var User $user */
        $user = $this->getUser();

        $message = $messageRecipient->getMessage();
        $allowedDomains = $this->domainRepository->findAllowedForUser($user);
        $result = $this->messageService->markMessageAsSpam($message, $allowedDomains);

        if ($result) {
            $this->addFlash('success', $this->translator->trans('Message.Flash.messageMarkedAsSpam'));
            $logService->addLogForRecipient(LogAction::MarkedAsSpam, $messageRecipient);
        }

        return new RedirectResponse($this->referrer->get());
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route(path: '/{partitionTag}/{mailId}/{rseqnum}/markAsHam', name: 'message_mark_as_ham', methods: 'POST')]
    public function markAsHam(
        MessageRecipient $messageRecipient,
        Request $request,
        Service\LogService $logService,
    ): Response {
        if (!$this->isCsrfTokenValid('message_mark_as_ham', $request->request->getString('_token'))) {
            $this->addFlash('error', $this->translator->trans('Generics.flash.invalidCsrfToken'));
            return new RedirectResponse($this->referrer->get());
        }

        $this->checkMailAccess($messageRecipient);

        /** @var User $user */
        $user = $this->getUser();

        $message = $messageRecipient->getMessage();
        $allowedDomains = $this->domainRepository->findAllowedForUser($user);
        $result = $this->messageService->markMessageAsHam($message, $allowedDomains);

        if ($result) {
            $this->addFlash('success', $this->translator->trans('Message.Flash.messageMarkedAsHam'));
            $logService->addLogForRecipient(LogAction::MarkedAsHam, $messageRecipient);
        }

        return new RedirectResponse($this->referrer->get());
    }

    #[Route(path: '/{partitionTag}/{mailId}/{rseqnum}/content', name: 'message_show_content')]
    public function showMessageDetail(Request $request, int $partitionTag, string $mailId, int $rseqnum): Response
    {
        $messageRecipient = $this->em->getRepository(MessageRecipient::class)->findOneBy([
            'partitionTag' => $partitionTag,
            'mailId' => $mailId,
            'rseqnum' => $rseqnum,
        ]);

        if (!$messageRecipient) {
            throw $this->createNotFoundException('The message does not exist.');
        }

        if (!$this->isAddressedToUserOrItsAliases($messageRecipient)) {
            $this->checkMailAccess($messageRecipient);

            if (!$request->query->getBoolean('warned', false)) {
                return $this->render('message/content_warning.html.twig', [
                    'messageRecipient' => $messageRecipient,
                ]);
            }
        }

        return $this->render('message/content.html.twig', [
            'messageRecipient' => $messageRecipient,
        ]);
    }

    #[Route(path: '/{partitionTag}/{mailId}/{rseqnum}/iframe-content', name: 'message_show_iframe_content')]
    public function showIframeDetailMsgs(int $partitionTag, string $mailId, int $rseqnum): Response
    {
        $messageRecipient = $this->em->getRepository(MessageRecipient::class)->findOneBy([
            'partitionTag' => $partitionTag,
            'mailId' => $mailId,
            'rseqnum' => $rseqnum,
        ]);

        if (!$messageRecipient) {
            throw $this->createNotFoundException('The message does not exist.');
        }

        $this->checkMailAccess($messageRecipient);

        $message = $messageRecipient->getMessage();

        if (!$message->isInQuarantine()) {
            throw $this->createNotFoundException('The message is not in quarantine.');
        }

        $email = $message->getQuarantineEmail();
        $subject = $email->getSubject();
        $subject = mb_decode_mimeheader($subject);

        //get attachments
        $attachmentNames = $email->getAttachments()->filter(function ($attachment) {
            return $attachment->disposition !== 'inline';
        })->map(function ($attachment) {
            return mb_decode_mimeheader($attachment->getName());
        });

        $from = $email->getFrom();
        $from = mb_decode_mimeheader($from);
        $textBody = $email->getTextBody();
        $htmlBody = $email->getHtmlBody();
        $htmlTooLarge = $this->sanitizer->isTooLarge($htmlBody);
        if ($htmlTooLarge) {
            // Never render an HTML that cannot be sanitized: display it as escaped text instead.
            if ($textBody === '') {
                $textBody = $htmlBody;
            }
            $htmlBody = '';
        } else {
            $htmlBody = $this->sanitizer->sanitize($htmlBody);
        }

        // Do not overload the browser with a huge text: only display its beginning.
        $textTruncated = $htmlBody === '' && strlen($textBody) > $this->previewMaxLength;
        if ($textTruncated) {
            $textBody = mb_strcut($textBody, 0, $this->previewMaxLength, 'UTF-8');
        }

        if (!$this->isAddressedToUserOrItsAliases($messageRecipient)) {
            /** @var User $user */
            $user = $this->getUser();

            $logContent = sprintf(
                "recipient=%s user=%s (%d)",
                $messageRecipient->getAddress()->getEmail(),
                $user->getUserIdentifier(),
                $user->getId(),
            );

            $this->logService->addLogForRecipient(
                LogAction::MessageContentDisplayed,
                $messageRecipient,
                $logContent,
            );
        }

        $response = $this->render('message/iframe_content.html.twig', [
            'textBody' => $textBody,
            'htmlBody' => $htmlBody,
            'htmlTooLarge' => $htmlTooLarge,
            'textTruncated' => $textTruncated,
            'from' => $from,
            'subject' => $subject,
            'attachments' => $attachmentNames,
            'messageRecipient' => $messageRecipient
        ]);

        // The message content must not load or execute anything, whatever
        // the sanitizer lets through.
        $response->headers->set(
            'Content-Security-Policy',
            "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'self'",
        );

        return $response;
    }

    private function isAddressedToUserOrItsAliases(MessageRecipient $messageRecipient): bool
    {
        /** @var User $user */
        $user = $this->getUser();
        $listAliases = $user->getAliases()->toArray();

        $accessibleRecipientEmails = array_map(function ($item) {
            return $item->getEmail();
        }, $listAliases);

        $accessibleRecipientEmails = array_merge([$user->getEmail()], $accessibleRecipientEmails);

        $recipientEmail = $messageRecipient->getAddress()->getEmail();

        if (in_array($recipientEmail, $accessibleRecipientEmails, true)) {
            return true;
        }

        return false;
    }

    private function checkMailAccess(MessageRecipient $messageRecipient): void
    {
        if ($this->isAddressedToUserOrItsAliases($messageRecipient)) {
            return;
        }

        $recipientEmail = $messageRecipient->getAddress()->getEmail();

        // Admins may access mails outside their own mailbox, but only for
        // recipients that belong to a domain they actually manage.
        if ($this->isGranted('ROLE_ADMIN')) {
            $recipientDomainName = Email::extractDomain($recipientEmail);
            $recipientDomain = $this->domainRepository->findOneBy(['domain' => $recipientDomainName]);

            if ($recipientDomain !== null && $this->isGranted('DOMAIN_ACCESS', $recipientDomain)) {
                return;
            }
        }

        throw new AccessDeniedException();
    }

    /**
     * @return array{Message, MessageRecipient}
     */
    private function fetchMessageFromBatchId(string $id): array
    {
        $decodedId = json_decode($id);

        if (!is_array($decodedId) || count($decodedId) !== 3) {
            throw $this->createNotFoundException('Invalid batch id');
        }

        list($partitionTag, $mailId, $addressId) = $decodedId;

        $message = $this->em->getRepository(Message::class)->findOneByMailId($partitionTag, $mailId);

        if (!$message) {
            throw $this->createNotFoundException('Message does not exist');
        }

        $messageRecipient = $this->em
            ->getRepository(MessageRecipient::class)
            ->findOneByMessageAndRecipientAddressId($message, $addressId);

        if (!$messageRecipient) {
            throw $this->createNotFoundException('Message recipient does not exist');
        }

        return [$message, $messageRecipient];
    }


    #[Route(
        path: '/{partitionTag}/{mailId}/{rseqnum}/release-status',
        name: 'message_release_status',
        methods: ['GET'],
    )]
    public function checkReleaseStatus(int $partitionTag, string $mailId, int $rseqnum): JsonResponse
    {
        $messageRecipient = $this->em->getRepository(MessageRecipient::class)->findOneBy([
            'partitionTag' => $partitionTag,
            'mailId' => $mailId,
            'rseqnum' => $rseqnum,
        ]);

        if (!$messageRecipient) {
            return new JsonResponse(['error' => 'Message recipient not found'], 404);
        }

        $this->checkMailAccess($messageRecipient);

        return new JsonResponse([
            'released' => $messageRecipient->isAlreadyReleased(),
            'releaseStartedAt' => $messageRecipient->getAmavisReleaseStartedAt(),
            'releaseEndedAt' => $messageRecipient->getAmavisReleaseEndedAt(),
        ]);
    }
}
