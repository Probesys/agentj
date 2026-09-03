<?php

namespace App\Service;

use App\Entity\MessageRecipient;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;

final class AmavisProcess implements AmavisProcessInterface
{
    public function __construct(
        #[Autowire(param: 'app.amavisd-release')]
        private string $amavisdReleaseCommand,
    ) {
    }

    public function run(MessageRecipient $messageRecipient): bool
    {
        $process = new Process([
            $this->amavisdReleaseCommand,
            $messageRecipient->getMessage()->getQuarLoc(),
            $messageRecipient->getMessage()->getSecretId(),
            $messageRecipient->getAddress()->getEmail(),
        ]);

        // Both stdout and stderr are collected, as amavisd-release writes the
        // replies and the errors to stderr.
        $amavisOutput = '';
        $process->run(function ($type, $buffer) use (&$amavisOutput): void {
            $amavisOutput .= $buffer;
        });

        // The database column is limited to 255 characters.
        $messageRecipient->setAmavisOutput(mb_substr($amavisOutput, 0, 255));

        // amavisd-release can exits successfully even when the downstream
        // MTA rejects the actual re-injection (e.g. a temporary "452 4.3.1
        // Insufficient system storage"). The real outcome is the SMTP-style
        // reply amavisd forwards to us in its output.
        // @see https://gitlab.com/amavis/amavis/-/blob/master/README_FILES/README.protocol
        // @see https://www.rfc-editor.org/info/rfc5321/#section-4.2.1
        $mtaAccepted = preg_match('/^\s*2\d\d[\s.]/', $amavisOutput) === 1;

        return $process->isSuccessful() && $mtaAccepted;
    }
}
