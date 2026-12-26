<?php

namespace App;

enum StockItemStatus: string
{
    case Planned = 'planned';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case PartiallyCompleted = 'partially_completed';
    case NotManufactured = 'not_manufactured';
    case Cancelled = 'cancelled';
    case Verified = 'verified';
}
