<?php

namespace Forcada\Bandit;

enum VariantStatus: string
{
    case Active = 'active';
    case Retired = 'retired';
    case Winner = 'winner';
}
