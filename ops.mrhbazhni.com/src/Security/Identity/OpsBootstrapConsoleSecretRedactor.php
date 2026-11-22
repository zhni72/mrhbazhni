<?php

declare(strict_types=1);

namespace App\Security\Identity;

use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\{ConsoleCommandEvent, ConsoleErrorEvent, ConsoleEvent, ConsoleTerminateEvent};
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class OpsBootstrapConsoleSecretRedactor implements EventSubscriberInterface
{
    private const COMMAND = 'ops:identity:bootstrap';
    private const MESSAGE = 'Unsupported sensitive command-line input. Use the interactive hidden prompt.';
    private const OPTIONS = ['--password', '--password-file', '--password-env', '--pass', '--passwd'];

    public static function getSubscribedEvents(): array
    {
        return [
            ConsoleEvents::COMMAND => ['onCommand', 8192],
            ConsoleEvents::ERROR => ['onError', 8192],
            ConsoleEvents::TERMINATE => ['onTerminate', 8192],
        ];
    }

    public function onCommand(#[\SensitiveParameter] ConsoleCommandEvent $event): void
    {
        if (self::isSensitiveBootstrap($event)) {
            // Symfony ignores the preliminary binding error and dispatches COMMAND before running the command.
            throw new RuntimeException(self::MESSAGE);
        }
    }

    public function onError(#[\SensitiveParameter] ConsoleErrorEvent $event): void
    {
        if (self::isSensitiveBootstrap($event)) {
            $event->setError(new RuntimeException(self::MESSAGE));
            $event->setExitCode(1);
            // The input still contains raw argv. Do not let lower-priority listeners stringify it.
            $event->stopPropagation();
        }
    }

    public function onTerminate(#[\SensitiveParameter] ConsoleTerminateEvent $event): void
    {
        if (self::isSensitiveBootstrap($event)) {
            $event->setExitCode(1);
            $event->stopPropagation();
        }
    }

    private static function isSensitiveBootstrap(#[\SensitiveParameter] ConsoleEvent $event): bool
    {
        $input = $event->getInput();
        $command = $event->getCommand()?->getName();
        if (!$input instanceof ArgvInput || ($command !== self::COMMAND
            && (!in_array($command, [null, 'help'], true) || $input->getFirstArgument() !== self::COMMAND))) {
            return false;
        }

        foreach ($input->getRawTokens() as $token) {
            $option = substr($token, 0, strcspn($token, '='));
            if (in_array(strtolower($option), self::OPTIONS, true)) return true;
        }

        return false;
    }
}
