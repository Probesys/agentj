<?php

namespace App\Tests\Mock;

use App\Entity\MessageRecipient;
use App\Service\AmavisProcessInterface;

final class AmavisProcessMock implements AmavisProcessInterface
{
    public function run(MessageRecipient $messageRecipient): bool
    {
        $messageRecipient->setAmavisOutput('250 2.0.0 Ok');

        return true;
    }
}
