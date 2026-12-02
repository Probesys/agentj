<?php

namespace App\Repository;

use App\Entity\Address;
use App\Entity\Domain;
use App\Entity\RuleAddress;
use App\Entity\SenderRule;
use App\Entity\User;
use App\Util\Email;
use Doctrine\DBAL;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @phpstan-import-type WbRule from \App\Entity\RuleTrait
 *
 * @extends BaseRepository<SenderRule>
 */
class SenderRuleRepository extends BaseRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SenderRule::class);
    }

    /**
     * @param 'W'|'B'|'any' $type
     * @return Query<SenderRule>
     */
    public function getSearchQuery(
        string $type,
        User $user,
        string $query = '',
    ): Query {
        $dql = $this->createQueryBuilder('wb')
                ->select('wb', 'u', 's', 'g')
                ->innerJoin('wb.user', 'u')
                ->innerJoin('wb.senderRuleAddress', 's')
                ->leftJoin('wb.group', 'g');

        if (!$user->isAdmin()) {
            $dql->andWhere('wb.user = :user');
            $dql->setParameter('user', $user);
        }

        if ($user->isAdmin(false)) {
            $dql->andWhere('u.domain in (:domains)');
            $dql->setParameter('domains', $user->getDomains());
        }

        // The SenderRule.wb attribute can either be "W or Y / B or N / space / score".
        // Score can be positive (i.e. lean towards blacklisting) or negative
        // (i.e. lean towards whitelisting). Space is neutral.
        // In AgentJ, we use the space to represent an "accepted" sender, in
        // contrast to B for "blocked" senders, and W for "allowed" senders.
        // We don't use score (except "0" at the domain level, but we don't
        // care here). See RuleTrait for more details.
        if ($type === 'W') {
            $dql->andWhere("wb.wb = 'W' OR wb.wb = 'Y' OR wb.wb = ' '");
        } elseif ($type === 'B') {
            $dql->andWhere("wb.wb = 'B' OR wb.wb = 'N'");
        }

        if ($query) {
            $whereQuery = 'LOWER(s.email) LIKE LOWER(:query)';

            if ($user->isAdmin(false)) {
                $whereQuery .= ' OR LOWER(u.email) LIKE LOWER(:query)';
                $whereQuery .= ' OR LOWER(u.fullname) LIKE LOWER(:query)';
            }

            $dql->andWhere($whereQuery);
            $dql->setParameter('query', "%{$query}%");
        }

        return $dql->getQuery();
    }

    public function findOneByRecipientDomain(Domain $domain): ?SenderRule
    {
        $queryBuilder = $this->createQueryBuilder('wb');
        $queryBuilder->innerJoin('wb.user', 'r');
        $queryBuilder->innerJoin('wb.senderRuleAddress', 's');
        $queryBuilder->where("s.email = '@.'");
        $queryBuilder->andWhere('r.email = :domain');
        $queryBuilder->setParameter('domain', "@{$domain->getDomain()}");

        return $queryBuilder->getQuery()->getOneOrNullResult();
    }

    public function deleteFromGroup(): DBAL\Result
    {
        $conn = $this->getEntityManager()->getConnection();
        $sql = " DELETE FROM wblist "
                . " WHERE group_id  is not null";
        $stmt = $conn->prepare($sql);

        return $stmt->executeQuery();
    }

    public function delete(int $userId, int $senderRuleAddressId, int $priority): mixed
    {
        $qdl = $this->createQueryBuilder('wb')
                ->delete()
                ->where('wb.user =:userId')
                ->andWhere('wb.senderRuleAddress =:senderRuleAddressId')
                ->andWhere('wb.priority =:priority')
                ->setParameter('userId', $userId)
                ->setParameter('senderRuleAddressId', $senderRuleAddressId)
                ->setParameter('priority', $priority);

        return $qdl->getQuery()->execute();
    }

    public function insertFromGroup(): DBAL\Result
    {
        $conn = $this->getEntityManager()->getConnection();
        $sqlSelectGroupRule = "insert into wblist (rid, sid, group_id, wb, datemod, type, priority)
                                    select u.id ,gw.sid, ug.groups_id, gw.wb, NOW(),'2',
                                    CASE g.override_user WHEN 1 THEN "
                                        . SenderRule::PRIORITY_GROUP_OVERRIDE . " + g.priority" .
                                        " WHEN 0 THEN "
                                        . SenderRule::PRIORITY_GROUP . " + g.priority
                                    END as 'priority'  from users u
                                    inner join user_groups ug on ug.user_id =u.id
                                    inner join groups g on g.id =ug.groups_id
                                    inner join groups_wblist gw on gw.group_id =g.id
                                    where g.active = true and gw.wb != BINARY '' and g.priority is not null";

        return $conn->prepare($sqlSelectGroupRule)->executeQuery();
    }

    /**
     * Get the list of sender rules that apply to the two given addresses.
     *
     * The list is ordered by priority, meaning that its first element is the
     * one which applies to the addresses.
     *
     * @return SenderRule[]
     */
    public function findBySenderEmailAndRecipient(string $senderEmail, Address $recipient): array
    {
        $recipientAddresses = Email::getAddressLookups($recipient->getEmail());
        $senderAddresses = Email::getAddressLookups($senderEmail);

        $entityManager = $this->getEntityManager();
        $connection = $entityManager->getConnection();

        $sqlSelectUserIds = <<<SQL
            SELECT users.id
            FROM users
            WHERE users.email IN (:recipientAddresses)
            ORDER BY users.priority DESC
        SQL;

        $recipientUserIds = $connection->executeQuery($sqlSelectUserIds, [
            'recipientAddresses' => $recipientAddresses,
        ], [
            'recipientAddresses' => DBAL\ArrayParameterType::STRING,
        ])->fetchFirstColumn();

        $senderRules = [];

        foreach ($recipientUserIds as $recipientUserId) {
            $query = $entityManager->createQuery(<<<SQL
                SELECT sr
                FROM App\Entity\SenderRule sr
                JOIN sr.senderRuleAddress as s
                WHERE sr.user = :recipientId
                AND s.email IN (:senderAddresses)
                ORDER BY sr.priority DESC, s.priority DESC
            SQL);

            $query->setParameter('recipientId', $recipientUserId);
            $query->setParameter('senderAddresses', $senderAddresses);
            $query->setMaxResults(1);

            $senderRule = $query->getOneOrNullResult();

            if ($senderRule) {
                $senderRules[] = $senderRule;
            }
        }

        return $senderRules;
    }

    /**
     * Only fetch the authorization decision, without hydrating rules.
     * Preserve the Amavis order: recipient specificity (users.priority), then
     * rule priority, then sender address specificity.
     *
     * @param string $senderEmail Sender address to match against the rules.
     * @param Address $recipient Recipient address to match against the rules.
     * @return bool
     */
    public function isSenderAuthorizedByRecipient(string $senderEmail, Address $recipient): bool
    {
        $recipientAddresses = Email::getAddressLookups($recipient->getEmail());
        $senderAddresses = Email::getAddressLookups($senderEmail);

        if (!$recipientAddresses || !$senderAddresses) {
            return false;
        }

        $wb = $this->getEntityManager()->getConnection()->executeQuery(<<<SQL
            SELECT w.wb
            FROM users u
            INNER JOIN wblist w ON w.rid = u.id
            INNER JOIN mailaddr s ON s.id = w.sid
            WHERE u.email IN (:recipientAddresses)
            AND s.email IN (:senderAddresses)
            ORDER BY u.priority DESC, w.priority DESC, s.priority DESC
            LIMIT 1
        SQL, [
            'recipientAddresses' => $recipientAddresses,
            'senderAddresses' => $senderAddresses,
        ], [
            'recipientAddresses' => DBAL\ArrayParameterType::STRING,
            'senderAddresses' => DBAL\ArrayParameterType::STRING,
        ])->fetchOne();

        return $wb !== false && !in_array($wb, ['B', 'N', '0', ''], true);
    }

    /**
     * Return true if the sender is blocked by a rule of the recipient's domain
     * (e.g. "ban for domain"). Such a ban is an administrator's decision and
     * must win over the recipient's own rules.
     */
    public function isSenderBlockedByDomain(string $senderEmail, Address $recipient): bool
    {
        $senderRules = $this->findBySenderEmailAndRecipient($senderEmail, $recipient);

        foreach ($senderRules as $senderRule) {
            $ruleUserEmail = $senderRule->getUser()?->getEmail() ?? '';
            if (!str_starts_with($ruleUserEmail, '@')) {
                continue;
            }

            // The "@." rule is the domain's default policy, not a ban.
            $ruleSenderEmail = $senderRule->getSenderRuleAddress()->getEmail();
            if ($ruleSenderEmail === '@.') {
                return false;
            }

            return $senderRule->isWbRuleBlocked();
        }

        return false;
    }

    /**
     * Delete the rules that the users of the domain have for the banned
     * sender, whatever they are (accept, allow or block).
     *
     * Amavis stops at the first rule it finds for a recipient, so accept and
     * allow rules would otherwise shadow a ban set on the domain, and block
     * rules are redundant with it. Once they are deleted, amavis goes on to
     * the domain user and finds the ban.
     *
     * When the ban targets a domain ("@example.com", or "@.example.com" for
     * the subdomains too), the rules for the addresses of that domain are
     * deleted as well. Group rules are left untouched.
     */
    public function deleteDomainUsersRulesCoveredByBan(Domain $domain, RuleAddress $senderRuleAddress): int
    {
        $senderRules = $this->findDomainUsersRulesCoveredByBan($domain, $senderRuleAddress);

        if (count($senderRules) === 0) {
            return 0;
        }

        $senderRuleAddressIds = array_unique(array_map(
            fn (SenderRule $senderRule): int => $senderRule->getSenderRuleAddress()->getId(),
            $senderRules,
        ));
        $userIds = array_unique(array_filter(array_map(
            fn (SenderRule $senderRule): ?int => $senderRule->getUser()?->getId(),
            $senderRules,
        )));

        return $this->getEntityManager()->createQuery(<<<SQL
            DELETE FROM App\Entity\SenderRule sr
            WHERE sr.senderRuleAddress IN (:senderRuleAddressIds)
            AND sr.user IN (:userIds)
            AND sr.group IS NULL
        SQL)
            ->setParameter('senderRuleAddressIds', $senderRuleAddressIds)
            ->setParameter('userIds', $userIds)
            ->execute();
    }

    /**
     * Return the rules of the users of the domain that are covered by a ban
     * set on the domain for the given sender (see
     * deleteDomainUsersRulesCoveredByBan()).
     *
     * @return SenderRule[]
     */
    public function findDomainUsersRulesCoveredByBan(Domain $domain, RuleAddress $senderRuleAddress): array
    {
        $bannedEmail = strtolower($senderRuleAddress->getEmail());

        // The "@." rule is the domain's default policy, not a ban.
        if ($bannedEmail === '@.' || $bannedEmail === '') {
            return [];
        }

        $queryBuilder = $this->createQueryBuilder('sr')
            ->join('sr.user', 'u')
            ->join('sr.senderRuleAddress', 'ra')
            ->where('u.domain = :domain')
            ->andWhere("u.email NOT LIKE '@%'")
            ->andWhere('sr.group IS NULL')
            ->setParameter('domain', $domain);

        $addressConditions = ['ra.email = :bannedEmail'];
        $queryBuilder->setParameter('bannedEmail', $bannedEmail);

        if (str_starts_with($bannedEmail, '@.')) {
            // "@.example.com": example.com and all its subdomains
            $bannedDomain = $this->escapeLike(substr($bannedEmail, 2));
            $addressConditions[] = 'ra.email LIKE :bannedDomainAddresses';
            $addressConditions[] = 'ra.email LIKE :bannedSubdomains';
            $queryBuilder->setParameter('bannedDomainAddresses', '%@' . $bannedDomain);
            $queryBuilder->setParameter('bannedSubdomains', '%.' . $bannedDomain);
        } elseif (str_starts_with($bannedEmail, '@')) {
            // "@example.com": example.com only
            $bannedDomain = $this->escapeLike(substr($bannedEmail, 1));
            $addressConditions[] = 'ra.email LIKE :bannedDomainAddresses';
            $queryBuilder->setParameter('bannedDomainAddresses', '%@' . $bannedDomain);
        }

        $queryBuilder->andWhere($queryBuilder->expr()->orX(...$addressConditions));

        return $queryBuilder->getQuery()->getResult();
    }

    /**
     * Return the bans set on the domains (i.e. the "block" rules of the
     * domain users), the default policy rules excepted.
     *
     * @return SenderRule[]
     */
    public function findDomainBans(): array
    {
        return $this->createQueryBuilder('sr')
            ->join('sr.user', 'u')
            ->join('sr.senderRuleAddress', 'ra')
            ->where("u.email LIKE '@%'")
            ->andWhere("sr.wb = 'B'")
            ->andWhere("ra.email != '@.'")
            ->getQuery()
            ->getResult();
    }

    private function escapeLike(string $value): string
    {
        return addcslashes($value, '%_\\');
    }

    public function isSenderInRecipientList(string $senderEmail, Address $recipient): bool
    {
        $senderRules = $this->findBySenderEmailAndRecipient($senderEmail, $recipient);

        if (count($senderRules) === 0) {
            return false;
        }

        return $senderRules[0]->isWbRuleAuthorized() || $senderRules[0]->isWbRuleBlocked();
    }

    /**
     * Return the default Wb for a domain
     */
    public function getDefaultDomainSenderRule(Domain $domain): ?SenderRule
    {
        $senderRuleAddress = $this->getEntityManager()->getRepository(RuleAddress::class)->findOneBy(['email' => '@.']);
        $user = $this->getEntityManager()->getRepository(User::class)->findOneBy([
            'email' => '@' . $domain->getDomain(),
        ]);
        return $this->findOneBy(['user' => $user, 'senderRuleAddress' => $senderRuleAddress]);
    }

    /**
     * @param WbRule $wbRule
     */
    public function updateOrCreateRule(
        User $recipientUser,
        RuleAddress $senderRuleAddress,
        string $wbRule,
        int $type,
        int $priority,
        bool $flush = true,
    ): void {
        $senderRule = $this->findOneBy([
            'user' => $recipientUser,
            'senderRuleAddress' => $senderRuleAddress,
            'priority' => $priority,
        ]);

        if (!$senderRule) {
            $senderRule = new SenderRule($recipientUser, $senderRuleAddress);
        }

        $senderRule->setWbRule($wbRule);
        $senderRule->setType($type);
        $senderRule->setPriority($priority);

        $this->save($senderRule, $flush);
    }

    /**
     * Check if sender rule is overridden by anotherOne with higher priority
     *
     * @param SenderRule $senderRule
     */
    public function senderRuleIsOverridden(SenderRule $senderRule): bool
    {
        $dql = $this->createQueryBuilder('wb')
                ->select('wb')
                ->where('wb.user =:user')
                ->andWhere('wb.senderRuleAddress =:senderRuleAddress')
                ->andWhere('wb.priority > :priority')
                ->setParameter('user', $senderRule->getUser()->getId())
                ->setParameter('senderRuleAddress', $senderRule->getSenderRuleAddress()->getId())
                ->setParameter('priority', $senderRule->getPriority())
                ->setMaxResults(1);

        $query = $dql->getQuery();
        $result = $query->getOneOrNullResult();
        return !is_null($result);
    }

    /**
     * @return Query<SenderRule>
     */
    public function getDomainSearchQuery(User $domainUser, string $searchKey = ''): Query
    {
        $queryBuilder = $this->createQueryBuilder('wb')
            ->join('wb.senderRuleAddress', 'sender')
            ->where('wb.user =:user')
            ->setParameter('user', $domainUser);

        if ($searchKey !== '') {
            $queryBuilder->andWhere('sender.email LIKE :searchKey')
                ->setParameter('searchKey', '%' . $searchKey . '%');
        }

        return $queryBuilder->getQuery();
    }
}
