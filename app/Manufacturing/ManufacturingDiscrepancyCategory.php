<?php

namespace App\Manufacturing;

enum ManufacturingDiscrepancyCategory: string
{
    case MissingItem = 'missing_item';
    case ManufacturingDefect = 'manufacturing_defect';
    case IncorrectItem = 'incorrect_item';
    case HandoverInconsistency = 'handover_inconsistency';
    case Other = 'other';
}
