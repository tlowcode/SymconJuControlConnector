<?php

declare(strict_types=1);

namespace JuControl\Domain;

enum DeviceFamily: string
{
    case SoftenerSafe = 'softener_safe';
    case SoftenerKSafe = 'softener_k_safe';
    case SoftenerBasic = 'softener_basic';
    case SoftenerProCloud = 'softener_pro_cloud';
    case OptiSoftPlus = 'optisoft_plus';
    case Softwell = 'softwell';
    case LeakageZewa = 'leakage_zewa';
    case DosingPump = 'dosing_pump';
    case Specialty = 'specialty';
    case Unknown = 'unknown';
}
