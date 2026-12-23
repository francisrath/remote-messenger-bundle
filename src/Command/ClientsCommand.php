<?php

declare(strict_types=1);

namespace RemoteMessenger\Command;

use RemoteMessenger\Client\RemoteClientManagerInterface;
use RemoteMessenger\Delivery\MessageDelivery;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('remote-messenger:clients', 'Lists the remote clients')]
final class ClientsCommand extends Command
{
    public function __construct(private readonly RemoteClientManagerInterface $clients)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $clients = $this->clients->findAll();

        $rows = [];
        foreach ($clients as $client) {
            $lastSeen = $client->getLastSeenAt();
            $rows[] = [
                $client->getUuid(),
                $client->getDisplayName(),
                trim($client->getSoftwareName().' '.$client->getSoftwareVersion()),
                implode(', ', $client->getCapabilities()),
                $client->isApproved() ? 'yes' : 'no',
                $this->clients->isOnline($client) ? 'online' : 'offline',
                null !== $lastSeen ? MessageDelivery::formatTime($lastSeen) : 'never',
                $this->clients->countPending($client),
            ];
        }

        (new SymfonyStyle($input, $output))->table(
            ['UUID', 'Name', 'Software', 'Handles', 'Approved', 'State', 'Last seen', 'Pending'],
            $rows,
        );

        return Command::SUCCESS;
    }
}
