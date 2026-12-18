<?php

declare(strict_types=1);

namespace JuControl\Domain;

enum TransportType: string
{
    case CloudKnm = 'cloud_knm';
    case CloudOptisoft = 'cloud_optisoft';
    case LocalRest = 'local_rest';
}
