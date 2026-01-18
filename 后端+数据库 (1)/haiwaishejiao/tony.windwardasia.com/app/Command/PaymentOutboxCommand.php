<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\PaymentOutboxService;
use Hyperf\Command\Command as HyperfCommand;
use Psr\Container\ContainerInterface;

class PaymentOutboxCommand extends HyperfCommand
{
    protected ?string $name = 'payment:outbox';

    public function __construct(
        protected ContainerInterface $container,
        private PaymentOutboxService $outbox
    ) {
        parent::__construct($this->name);
    }

    public function configure()
    {
        parent::configure();
        $this->setDescription('Retry pending payment side-effect tasks');
    }

    public function handle()
    {
        $result = $this->outbox->dispatch(null, 200);
        $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'info');
        return 0;
    }
}
