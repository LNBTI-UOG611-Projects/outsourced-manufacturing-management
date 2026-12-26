<?php

namespace App\Manufacturing;

enum ManufacturingDiscrepancyCategory: string
{
    case MissingItem = 'missing_item';
    case ManufacturingDefect = 'manufacturing_defect';
    case IncorrectItem = 'incorrect_item';
    case HandoverInconsistency = 'handover_inconsistency';
    case Other = 'other';

    /**
     * Historical enum cases remain readable; only these categories accept new reports.
     *
     * @return list<string>
     */
    public static function activeValues(): array
    {
        return [self::MissingItem->value, self::ManufacturingDefect->value];
    }
}
