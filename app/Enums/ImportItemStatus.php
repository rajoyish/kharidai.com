<?php

namespace App\Enums;

enum ImportItemStatus: string
{
    case Pending = 'pending';
    case Applied = 'applied';
    case Skipped = 'skipped';
}
