<?php

declare(strict_types=1);

namespace App\Security\Identity;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, StreamableInputInterface};
use Symfony\Component\Console\Output\{ConsoleOutputInterface, ConsoleSectionOutput, OutputInterface};
use Symfony\Component\Console\Question\Question;

#[AsCommand(name: 'ops:identity:bootstrap', description: 'Create the first OPS authentication identity interactively.')]
final class OpsIdentityBootstrapCommand extends Command
{
    public function __construct(private readonly OpsIdentityBootstrapService $bootstrap)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $promptOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        if (!$input->isInteractive() || \PHP_OS_FAMILY === 'Windows' || $promptOutput instanceof ConsoleSectionOutput
            || !stream_isatty(\STDIN) || !stream_isatty(\STDERR)
            || ($input instanceof StreamableInputInterface && $input->getStream() !== null && $input->getStream() !== \STDIN)) {
            $output->writeln('An interactive terminal with hidden input is required.');
            return self::FAILURE;
        }

        $password = $confirmation = null;
        try {
            $helper = $this->getHelper('question');
            $email = $helper->ask($input, $output, self::line('Email: '));
            $name = $helper->ask($input, $output, self::line('Display name: '));
            if (!is_string($email) || !is_string($name)) throw new \RuntimeException();

            $saved = self::stty('-g');
            if (preg_match('/\A[0-9a-f]+(?::[0-9a-f]+)+\z/iD', $saved) !== 1) throw new \RuntimeException();
            try {
                // Ensure echo is already off before Symfony writes either password prompt.
                self::stty('-echo');
                $password = $helper->ask($input, $output, self::line('Password: ', true));
                self::stty('-echo');
                $confirmation = $helper->ask($input, $output, self::line('Confirm password: ', true));
            } finally {
                self::stty($saved);
            }
            if (!is_string($password) || !is_string($confirmation) || !hash_equals($password, $confirmation)) {
                $output->writeln('Passwords did not match.');
                return self::FAILURE;
            }
            $this->bootstrap->bootstrap($email, $name, $password);
        } catch (\Throwable) {
            $output->writeln('Initial OPS identity bootstrap unavailable.');
            return self::FAILURE;
        } finally {
            if (is_string($password)) sodium_memzero($password);
            if (is_string($confirmation)) sodium_memzero($confirmation);
        }

        $output->writeln('Initial OPS identity created successfully.');
        $output->writeln('Complete normal OPS authentication and MFA enrollment through the web flow.');
        return self::SUCCESS;
    }

    private static function line(string $prompt, bool $hidden = false): Question
    {
        return (new Question($prompt))->setHidden($hidden)->setHiddenFallback(false)->setTrimmable(false)
            ->setNormalizer(static function (#[\SensitiveParameter] ?string $line): ?string {
                // Remove the terminal's line delimiter, not any user-entered whitespace.
                return $line !== null && str_ends_with($line, "\n") ? substr($line, 0, -1) : null;
            });
    }

    private static function stty(string $argument): string
    {
        $process = @proc_open(['stty', $argument], [\STDIN, ['pipe', 'w'], ['file', '/dev/null', 'a']], $pipes);
        if (!is_resource($process)) throw new \RuntimeException();
        $value = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0 || $value === false) throw new \RuntimeException();
        return rtrim($value, "\r\n");
    }
}
