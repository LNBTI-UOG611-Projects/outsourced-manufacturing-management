<?php

namespace App;

enum StockItemStatus: string
{
    case Planned = 'planned';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Verified = 'verified';
}
