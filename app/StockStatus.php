<?php

namespace App;

enum StockStatus: string
{
    case Planned = 'planned';
    case NetsAssigned = 'nets_assigned';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
}
