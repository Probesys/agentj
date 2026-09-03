<?php

namespace App\Service;

use App\Entity\MessageRecipient;

interface AmavisProcessInterface
{
    /**
     * Release the message of the given recipient from the Amavis quarantine.
     *
     * The output of Amavis is set on the message recipient.
     *
     * @return bool True if the message has been accepted by the MTA, false otherwise.
     */
    public function run(MessageRecipient $messageRecipient): bool;
}
