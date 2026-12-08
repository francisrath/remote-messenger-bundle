<?php

declare(strict_types=1);

namespace RemoteMessenger\Command;

use RemoteMessenger\Client\RemoteClientManagerInterface;
use RemoteMessenger\Message\RemoteMessageRegistryInterface;
use RemoteMessenger\Stamp\ExpiresAfterStamp;
use RemoteMessenger\Stamp\ToClientStamp;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

#[AsCommand('remote-messenger:send', 'Sends a message to a remote client, for testing')]
final class SendCommand extends Command
{
    public function __construct(
        private readonly RemoteClientManagerInterface $clients,
        private readonly RemoteMessageRegistryInterface $registry,
        private readonly DenormalizerInterface $denormalizer,
        private readonly MessageBusInterface $bus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('client', InputArgument::REQUIRED, 'The client UUID')
            ->addArgument('type', InputArgument::REQUIRED, 'The message type (wire name)')
            ->addArgument('body', InputArgument::OPTIONAL, 'The message body as JSON, as the client will see it', '{}')
            ->addOption('expires-after', null, InputOption::VALUE_REQUIRED, 'Seconds until the message expires');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $uuid = (string) $input->getArgument('client'); // @phpstan-ignore cast.string
        $type = (string) $input->getArgument('type'); // @phpstan-ignore cast.string
        $class = $this->registry->getClass($type);
        if (null === $class) {
            $io->error(\sprintf('Unknown message type "%s". Known: %s', $type, implode(', ', array_keys($this->registry->all()))));

            return Command::FAILURE;
        }

        $clients = $this->clients->findByUuid($uuid);
        if (1 !== \count($clients)) {
            $io->error(\sprintf('%d clients have the UUID %s; this command needs exactly one.', \count($clients), $uuid));

            return Command::FAILURE;
        }
        $client = $clients[0];

        $body = json_decode((string) $input->getArgument('body'), true, 64, \JSON_THROW_ON_ERROR); // @phpstan-ignore cast.string
        $message = $this->denormalizer->denormalize($body, $class, 'json');
        \assert(\is_object($message));
        $stamps = [new ToClientStamp($client)];
        $expiresAfter = $input->getOption('expires-after');
        if (is_numeric($expiresAfter)) {
            $stamps[] = new ExpiresAfterStamp((int) $expiresAfter);
        }

        $id = $this->bus->dispatch($message, $stamps)->last(TransportMessageIdStamp::class)?->getId();
        $io->success(\sprintf('Queued message %s.', \is_scalar($id) ? (string) $id : '?'));

        return Command::SUCCESS;
    }
}
