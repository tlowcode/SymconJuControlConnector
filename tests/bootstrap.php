<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

if (!class_exists('IPSModule')) {
    class IPSModule
    {
        protected int $InstanceID;

        public function __construct(int $InstanceID = 0)
        {
            $this->InstanceID = $InstanceID;
        }

        protected function SendDebug(string $Message, string $Data, int $Format): void
        {
        }
    }
}

require_once __DIR__ . '/../libs/WebClient.php';
require_once __DIR__ . '/../JuControlDevice/module.php';
