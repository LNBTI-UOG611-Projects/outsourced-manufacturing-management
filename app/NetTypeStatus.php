<?php

namespace App;

enum NetTypeStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
    case Discontinued = 'discontinued';

    /**
     * @return list<string>
     */
    public function allowedSources(): array
    {
        return match ($this) {
            self::Active => [self::Inactive->value],
            self::Inactive => [self::Active->value],
            self::Discontinued => [self::Active->value, self::Inactive->value],
        };
    }
}
