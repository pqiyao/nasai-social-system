<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\ChatOutboxService;
use Hyperf\Command\Command as HyperfCommand;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Input\InputOption;

class ChatOutboxCommand extends HyperfCommand
{
    protected ?string $name = 'chat:outbox';
    protected ContainerInterface $container;
    private ChatOutboxService $outbox;

    public function __construct(ContainerInterface $container, ChatOutboxService $outbox)
    {
        $this->container = $container;
        $this->outbox = $outbox;
        parent::__construct($this->name);
    }

    public function configure()
    {
        parent::configure();
        $this->setDescription('Queue pending chat outbox delivery tasks');
        $this->addOption('stats', null, InputOption::VALUE_NONE, 'Show chat outbox status counts');
        $this->addOption('dead', null, InputOption::VALUE_OPTIONAL, 'List dead letters', '50');
        $this->addOption('replay', null, InputOption::VALUE_REQUIRED, 'Replay one failed/dead outbox id');
    }

    public function handle()
    {
        if ((bool)$this->input->getOption('stats')) {
            $this->line($this->encode($this->outbox->stats()), 'info');
            return 0;
        }
        $replayId = (int)($this->input->getOption('replay') ?? 0);
        if ($replayId > 0) {
            $replayed = $this->outbox->replay($replayId);
            $this->line($this->encode(['id' => $replayId, 'replayed' => $replayed]), $replayed ? 'info' : 'error');
            return $replayed ? 0 : 1;
        }
        if ($this->input->hasParameterOption('--dead')) {
            $limit = max(1, min((int)$this->input->getOption('dead'), 200));
            $this->line($this->encode(['dead_letters' => $this->outbox->deadLetters($limit)]), 'info');
            return 0;
        }
        $result = $this->outbox->dispatchPending(200);
        $this->line($this->encode($result), 'info');
        return 0;
    }

    private function encode(array $value): string
    {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return is_string($encoded) ? $encoded : '{}';
    }
}
