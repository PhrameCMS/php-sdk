<?php

declare(strict_types=1);

namespace PhrameCms\Sdk\Contract;

use PhrameCms\Sdk\ClientConfig;

interface PhrameClientInterface
{
    public function config(): ClientConfig;

    public function transport(): HttpTransportInterface;
}
