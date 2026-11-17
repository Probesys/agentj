<?php

namespace App\Service;

use App\Amavis\MessageStatus;
use App\Entity\Domain;
use App\Entity\Message;
use App\Entity\MessageRecipient;
use App\Entity\SenderRule;
use App\Entity\User;
use App\Message\AmavisRelease;
use App\Repository\GroupRepository;
use App\Repository\MessageRecipientRepository;
use App\Repository\MessageRepository;
use App\Repository\RuleAddressRepository;
use App\Repository\SenderRuleRepository;
use App\Repository\UserRepository;
use App\Util\Email;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

class MessageService
{
    public function __construct(
        private MessageBusInterface $bus,
        private EntityManagerInterface $entityManager,
        private RuleAddressRepository $ruleAddressRepository,
        private MessageRecipientRepository $messageRecipientRepository,
        private MessageRepository $messageRepository,
        private UserRepository $userRepository,
        private SenderRuleRepository $senderRuleRepository,
        private GroupRepository $groupRepository,
        private CryptEncryptService $cryptEncryptService,
        private SpamassassinService $spamassassinService,
    ) {
    }

    /**
     * Authorize the message's sender for the given recipient and release the
     * messages that he sent to him.
     */
    public function authorizeSenderForRecipient(MessageRecipient $messageRecipient, int $validationSource): bool
    {
        $message = $messageRecipient->getMessage();

        $senderEmail = $message->getSenderEmail();

        if (!$senderEmail) {
            return false;
        }

        $senderRuleAddress = $this->ruleAddressRepository->findOneOrCreateByEmail($senderEmail);

        $recipient = $messageRecipient->getAddress();
        $userAndAliases = $this->userRepository->findUserAndAliasesByAddress($recipient);

        if (count($userAndAliases) === 0) {
            return true;
        }

        foreach ($userAndAliases as $user) {
            $this->senderRuleRepository->updateOrCreateRule(
                $user,
                $senderRuleAddress,
                wbRule: 'accept',
                type: $validationSource,
                priority: SenderRule::PRIORITY_USER,
            );
        }

        $this->reprocessMessagesForUser($userAndAliases[0], $message->getFromAddr());

        return true;
    }

    /**
     * Authorize the message's sender for the given recipient's domain and
     * release the messages that he sent to it.
     */
    public function authorizeSenderForDomain(MessageRecipient $messageRecipient, int $validationSource): bool
    {
        $message = $messageRecipient->getMessage();

        $senderEmail = $message->getSenderEmail();

        if (!$senderEmail) {
            return false;
        }

        $senderRuleAddress = $this->ruleAddressRepository->findOneOrCreateByEmail($senderEmail);

        $recipient = $messageRecipient->getAddress();
        $recipientDomainName = $recipient->getReverseDomain();

        $domainUser = $this->userRepository->findDomainUser($recipientDomainName);
        $domain = $domainUser->getDomain();

        $this->senderRuleRepository->updateOrCreateRule(
            $domainUser,
            $senderRuleAddress,
            wbRule: 'accept',
            type: $validationSource,
            priority: SenderRule::PRIORITY_DOMAIN,
        );

        $this->reprocessMessagesForDomain($domain, $message->getFromAddr());

        return true;
    }

    /**
     * Ban the message's sender for the given recipient and reject the messages
     * that he sent to him.
     */
    public function banSenderForRecipient(MessageRecipient $messageRecipient, int $validationSource): bool
    {
        $message = $messageRecipient->getMessage();

        $senderEmail = $message->getSenderEmail();

        if (!$senderEmail) {
            return false;
        }

        $senderRuleAddress = $this->ruleAddressRepository->findOneOrCreateByEmail($senderEmail);

        $recipient = $messageRecipient->getAddress();
        $userAndAliases = $this->userRepository->findUserAndAliasesByAddress($recipient);

        if (count($userAndAliases) === 0) {
            return true;
        }

        foreach ($userAndAliases as $user) {
            $this->senderRuleRepository->updateOrCreateRule(
                $user,
                $senderRuleAddress,
                wbRule: 'block',
                type: $validationSource,
                priority: SenderRule::PRIORITY_USER,
            );
        }

        $this->reprocessMessagesForUser($userAndAliases[0], $message->getFromAddr());

        return true;
    }

    /**
     * Ban the message's sender for the given recipient's domain and reject the
     * messages that he sent to it.
     */
    public function banSenderForDomain(MessageRecipient $messageRecipient, int $validationSource): bool
    {
        $message = $messageRecipient->getMessage();

        $senderEmail = $message->getSenderEmail();

        if (!$senderEmail) {
            return false;
        }

        $senderRuleAddress = $this->ruleAddressRepository->findOneOrCreateByEmail($senderEmail);

        $recipient = $messageRecipient->getAddress();
        $recipientDomainName = $recipient->getReverseDomain();

        $domainUser = $this->userRepository->findDomainUser($recipientDomainName);

        $this->senderRuleRepository->updateOrCreateRule(
            $domainUser,
            $senderRuleAddress,
            wbRule: 'block',
            type: $validationSource,
            priority: SenderRule::PRIORITY_DOMAIN,
        );

        $this->reprocessMessagesForDomain($domainUser->getDomain(), $message->getFromAddr());

        return true;
    }

    /**
     * Reprocess all the messages sent by $senderEmailAddress to the domain's users.
     */
    public function reprocessMessagesForDomain(Domain $domain, string $senderEmailAddress): void
    {
        if (!$domain->getActive()) {
            return;
        }

        $messageRecipients = $this->messageRecipientRepository->findSentToDomainByEmail(
            $domain,
            $senderEmailAddress,
        );

        foreach ($messageRecipients as $messageRecipient) {
            $address = $messageRecipient->getAddress();
            $user = $this->userRepository->findOneByAddress($address);
            $message = $messageRecipient->getMessage();

            $this->reprocessMessagesForUser($user, $message->getFromAddr());
        }
    }

    /**
     * Reprocess all the messages sent by $senderEmailAddress to the groups' users.
     *
     * @param array<int> $groupIds
     */
    public function reprocessMessagesForGroups(array $groupIds): void
    {
        foreach ($groupIds as $groupId) {
            $group = $this->groupRepository->find($groupId);
            if (!$group || !$group->getActive()) {
                continue;
            }

            $users = $group->getUsers();

            foreach ($users as $user) {
                foreach ($group->getGroupRules() as $groupRule) {
                    $email = $groupRule->getRuleAddress()->getEmail();

                    if (!Email::validate($email)) {
                        continue;
                    }

                    $this->reprocessMessagesForUser($user, $email);
                }
            }
        }
    }

    /**
     * Reprocess all the messages sent by $senderEmailAddress to the user.
     */
    public function reprocessMessagesForUser(User $user, string $senderEmailAddress): void
    {
        $senderEmail = Email::parse($senderEmailAddress);
        $rule = $this->senderRuleRepository->getApplicableSenderRule($senderEmail, $user->getEmail());

        if (!in_array($rule, ['allow', 'accept', 'block'])) {
            return;
        }

        match ($rule) {
            'allow' => $this->releaseMessagesForRecipient(
                $user,
                $senderEmailAddress,
                checkSpam: false,
            ),
            'accept' => $this->releaseMessagesForRecipient(
                $user,
                $senderEmailAddress,
                checkSpam: true,
            ),
            'block' => $this->banMessagesForRecipient(
                $user,
                $senderEmailAddress,
            ),
            default => throw new \LogicException("{$rule} rule is invalid here."),
        };
    }

    /**
     * Release all the pending emails sent by $senderEmailAddress to the $recipient user.
     */
    private function releaseMessagesForRecipient(
        User $recipient,
        string $senderEmailAddress,
        bool $checkSpam = true,
    ): void {
        $userAndAliases = $recipient->getUserAndAliases();

        foreach ($userAndAliases as $user) {
            $domain = $user->getDomain();
            $domainSpamLevel = $domain->getAuthorizedSendersSpamLevel();

            $messageRecipientsToRelease = $this->messageRecipientRepository->findSentToUserByEmail(
                $user,
                $senderEmailAddress,
            );

            foreach ($messageRecipientsToRelease as $messageRecipientToRelease) {
                $isSameSender = $this->hasSameSender($messageRecipientToRelease, $senderEmailAddress);
                $isSpam = $checkSpam && $messageRecipientToRelease->isSpamAtLevel($domainSpamLevel);

                if (!$isSameSender || $isSpam) {
                    continue;
                }

                $this->dispatchRelease($messageRecipientToRelease, MessageStatus::AUTHORIZED);

                $message = $messageRecipientToRelease->getMessage();
                $message->setStatus(MessageStatus::AUTHORIZED);
                $this->messageRepository->save($message, flush: false);
            }

            $this->entityManager->flush();
        }
    }

    /**
     * Ban all the pending emails sent by $senderEmailAddress to the $recipient user.
     */
    private function banMessagesForRecipient(User $recipient, string $senderEmailAddress): void
    {
        $userAndAliases = $recipient->getUserAndAliases();

        foreach ($userAndAliases as $user) {
            $messageRecipientsToBan = $this->messageRecipientRepository->findSentToUserByEmail(
                $user,
                $senderEmailAddress,
            );

            foreach ($messageRecipientsToBan as $messageRecipientToBan) {
                $isSameSender = $this->hasSameSender($messageRecipientToBan, $senderEmailAddress);
                if (
                    !$isSameSender ||
                    $messageRecipientToBan->isVirus() ||
                    $messageRecipientToBan->isAlreadyReleased()
                ) {
                    continue;
                }

                $messageRecipientToBan->setStatus(MessageStatus::BANNED);
                $this->messageRecipientRepository->save($messageRecipientToBan, flush: false);

                $message = $messageRecipientToBan->getMessage();
                $message->setStatus(MessageStatus::BANNED);
                $this->messageRepository->save($message, flush: false);
            }

            $this->entityManager->flush();
        }
    }

    private function hasSameSender(MessageRecipient $messageRecipient, string $senderEmailAddress): bool
    {
        $candidateSenderEmail = $messageRecipient->getMessage()->getSenderEmail();

        return $candidateSenderEmail !== null
            && Email::normalize($candidateSenderEmail) === Email::parse($senderEmailAddress);
    }

    /**
     * Restore (release) the message for the provided recipient.
     */
    public function dispatchRelease(
        MessageRecipient $messageRecipient,
        int $finalStatus = MessageStatus::RESTORED,
    ): void {
        if (
            $messageRecipient->isAlreadyReleased() ||
            $messageRecipient->isAmavisReleaseOngoing() ||
            $messageRecipient->isVirus()
        ) {
            return;
        }

        $messageRecipient->setAmavisReleaseStartedAt(new \DateTimeImmutable());
        $this->messageRecipientRepository->save($messageRecipient);

        $this->bus->dispatch(new AmavisRelease(
            mailId: $messageRecipient->getMailId(),
            partitionTag: $messageRecipient->getPartitionTag(),
            rseqnum: $messageRecipient->getRseqnum(),
            finalStatus: $finalStatus
        ));
    }

    public function restore(MessageRecipient $messageRecipient): void
    {
        $this->dispatchRelease($messageRecipient, MessageStatus::RESTORED);
    }

    /**
     * Mark a message and its recipient as deleted.
     */
    public function delete(Message $message, MessageRecipient $messageRecipient): bool
    {
        $this->messageRecipientRepository->changeStatus(
            $message->getPartitionTag(),
            $message->getMailId(),
            MessageStatus::DELETED,
            $messageRecipient->getAddress()->getId(),
        );

        return true;
    }

    /**
     * Mark a message as spam.
     *
     * Marking a message as spam put the message in a "spams" folder so
     * Spamassassin will learn with Bayes classifier. It also moves the message
     * to the "spam" menu for each recipient that would have it in "untreated"
     * menu.
     *
     * When $allowedDomains is given, only the recipients belonging to one of
     * these domains are moved; the others are left untouched.
     *
     * It returns false if the message couldn't be put in the spams folder.
     *
     * @param ?Domain[] $allowedDomains
     */
    public function markMessageAsSpam(Message $message, ?array $allowedDomains = null): bool
    {
        $result = $this->spamassassinService->marksAsSpam($message);

        $allowedDomainNames = $this->domainNames($allowedDomains);

        foreach ($message->getMessageRecipients() as $messageRecipient) {
            if (!$messageRecipient->isUntreated()) {
                continue;
            }

            if (!$this->isRecipientInDomains($messageRecipient, $allowedDomainNames)) {
                continue;
            }

            $messageRecipient->setStatus(MessageStatus::SPAMMED);
            $this->messageRecipientRepository->save($messageRecipient);
        }

        return $result;
    }

    /**
     * Mark a message as ham.
     *
     * Marking a message as ham put the message in a "hams" folder so
     * Spamassassin will learn with Bayes classifier. It also restores the
     * message for each recipient that would have it in "spam" menu.
     *
     * When $allowedDomains is given, only the recipients belonging to one of
     * these domains are restored; the others are left untouched.
     *
     * It returns false if the message couldn't be put in the hams folder.
     *
     * @param ?Domain[] $allowedDomains
     */
    public function markMessageAsHam(Message $message, ?array $allowedDomains = null): bool
    {
        $result = $this->spamassassinService->marksAsHam($message);

        $allowedDomainNames = $this->domainNames($allowedDomains);

        foreach ($message->getMessageRecipients() as $messageRecipient) {
            if (!$messageRecipient->isSpam()) {
                continue;
            }

            if (!$this->isRecipientInDomains($messageRecipient, $allowedDomainNames)) {
                continue;
            }

            $this->restore($messageRecipient);
        }

        return $result;
    }

    /**
     * @param ?Domain[] $domains
     * @return ?string[]
     */
    private function domainNames(?array $domains): ?array
    {
        if ($domains === null) {
            return null;
        }

        return array_map(
            fn (Domain $domain) => Email::normalize((string) $domain->getDomain()),
            $domains,
        );
    }

    /**
     * A null list of domains means "no restriction".
     *
     * @param ?string[] $domainNames
     */
    private function isRecipientInDomains(MessageRecipient $messageRecipient, ?array $domainNames): bool
    {
        if ($domainNames === null) {
            return true;
        }

        $recipientDomain = Email::normalize($messageRecipient->getAddress()->getReverseDomain());

        return in_array($recipientDomain, $domainNames, true);
    }

    /**
     * Return a secure token containing the id of the user and of the message.
     * The token is valid for 7 days.
     */
    public function getReleaseToken(Message $message, User $user): string
    {
        $data = $user->getId() . '%%%' . $message->getMailId();
        return $this->cryptEncryptService->encrypt($data, lifetime: 7 * 24 * 3600);
    }

    /**
     * Extract the data from a token (i.e. a user and a mail id).
     *
     * If the token is invalid or expired, it returns null.
     *
     * @return ?array{User, ?string}
     */
    public function decryptReleaseToken(string $token): ?array
    {
        try {
            list($expiry, $decryptedToken) = $this->cryptEncryptService->decrypt($token);
        } catch (\Exception) {
            return null;
        }

        if ($expiry < time()) {
            return null;
        }

        if ($decryptedToken === false) {
            return null;
        }

        $tokenParts = explode('%%%', $decryptedToken);

        if (count($tokenParts) !== 2) {
            return null;
        }

        $userId = (int) $tokenParts[0];
        $mailId = $tokenParts[1];

        $user = $this->userRepository->find($userId);

        if (!$user) {
            return null;
        }

        return [$user, $mailId];
    }
}
